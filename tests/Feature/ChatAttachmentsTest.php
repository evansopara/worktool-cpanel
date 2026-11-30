<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTaskTables;
use Tests\TestCase;

/** Files on chat messages and SOPs, and notifications for new messages. */
class ChatAttachmentsTest extends TestCase
{
    use CreatesTaskTables;

    private User $ops;
    private User $staff;
    private User $intern;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        config(['services.webpush.public_key' => null, 'services.webpush.private_key' => null]);
        $this->createTaskTables();
        Schema::create('direct_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sender_id');
            $t->unsignedBigInteger('receiver_id');
            $t->text('content');
            $t->boolean('read')->default(false);
            $t->timestamps();
        });
        Schema::create('general_channel_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sender_id');
            $t->text('content');
            $t->json('reactions')->nullable();
            $t->timestamps();
        });
        Schema::create('project_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('sender_id');
            $t->text('content');
            $t->timestamps();
        });
        Schema::create('project_members', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('user_id');
        });
        Schema::create('sops', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->text('description')->nullable();
            $t->string('category')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
        });
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_30_000002_add_uploads_and_attachments.php']);

        $make = fn (string $name, string $role) => User::forceCreate(['username' => $name, 'first_name' => ucfirst($name), 'last_name' => 'X', 'password' => 'x', 'role' => $role]);
        $this->ops = $make('ops', 'operations_manager');
        $this->staff = $make('victor', 'staff');
        $this->intern = $make('godwin', 'intern');
    }

    private function upload(string $name = 'brief.pdf', string $mime = 'application/pdf'): array
    {
        return $this->postJson('/api/uploads', ['file' => UploadedFile::fake()->create($name, 20, $mime)])->assertCreated()->json();
    }

    public function test_a_direct_message_can_be_only_a_file_and_notifies_the_other_person(): void
    {
        Sanctum::actingAs($this->staff);
        $file = $this->upload();
        $this->assertSame('brief.pdf', $file['name']);

        $this->postJson("/api/messages/direct/{$this->intern->id}", ['content' => '', 'attachments' => [$file['id']]])
            ->assertCreated()
            ->assertJsonPath('attachments.0.name', 'brief.pdf')
            ->assertJsonPath('content', '');
        $this->postJson("/api/messages/direct/{$this->intern->id}", ['content' => ''])->assertStatus(422);

        $n = Notification::where('user_id', $this->intern->id)->sole();
        $this->assertSame('Victor X', $n->title);
        $this->assertSame('📎 brief.pdf', $n->message);
        $this->assertSame('chat_direct', $n->reference_type);
        $this->assertSame(0, Notification::where('user_id', $this->staff->id)->count());

        // The list previews the file; opening the chat clears the notification.
        Sanctum::actingAs($this->intern);
        $this->getJson('/api/messages/inbox')->assertJsonPath('direct.0.last.content', '📎 brief.pdf');
        $this->getJson("/api/messages/direct/{$this->staff->id}")->assertOk();
        $this->assertTrue($n->fresh()->read);
    }

    public function test_files_are_served_by_their_random_link(): void
    {
        Sanctum::actingAs($this->staff);
        $file = $this->upload('notes.html', 'text/html');
        $pdf = $this->upload('brief.pdf');
        $this->assertSame("/api/files/{$file['id']}", $file['url']);
        $this->postJson('/api/uploads', ['file' => UploadedFile::fake()->create('evil.php', 1)])->assertStatus(422);
        $this->postJson('/api/uploads', ['file' => UploadedFile::fake()->create('huge.zip', 11 * 1024)])->assertStatus(422);

        // Not logged in, by its link. Anything but images and PDFs downloads.
        $this->app['auth']->forgetGuards();
        $res = $this->get($file['url'])->assertOk();
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));
        $this->assertSame('application/octet-stream', $res->headers->get('Content-Type'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('inline', $this->get($pdf['url'])->headers->get('Content-Disposition'));
        $this->get('/api/files/' . '00000000-0000-4000-8000-000000000000')->assertNotFound();
        $this->postJson('/api/uploads', ['file' => UploadedFile::fake()->create('a.pdf', 1)])->assertUnauthorized();
    }

    public function test_project_and_general_messages_notify_the_people_in_them(): void
    {
        $project = DB::table('projects')->insertGetId(['name' => 'TopMart', 'manager_id' => $this->ops->id]);
        DB::table('project_members')->insert(['project_id' => $project, 'user_id' => $this->staff->id]);

        Sanctum::actingAs($this->staff);
        $file = $this->upload('logo.pdf');
        $this->postJson("/api/projects/{$project}/messages", ['content' => 'New logo', 'attachments' => [$file['id']]])->assertCreated();
        // The manager is told; the intern isn't on the project.
        $this->assertSame('Victor in TopMart', Notification::where('user_id', $this->ops->id)->sole()->title);
        $this->assertSame('📎 logo.pdf · New logo', Notification::where('user_id', $this->ops->id)->sole()->message);
        $this->assertSame(0, Notification::where('user_id', $this->intern->id)->count());

        $this->postJson('/api/messages/general', ['content' => "> Replying to Ops X:\n> hi\n\nMorning all"])->assertCreated();
        $general = Notification::where('reference_type', 'chat_general')->get();
        $this->assertEqualsCanonicalizing([$this->ops->id, $this->intern->id], $general->pluck('user_id')->all());
        $this->assertSame('Morning all', $general->first()->message);
    }

    public function test_mark_all_as_read_clears_messages_and_their_notifications(): void
    {
        Sanctum::actingAs($this->staff);
        $this->postJson("/api/messages/direct/{$this->intern->id}", ['content' => 'One'])->assertCreated();
        $this->postJson('/api/messages/general', ['content' => 'Two'])->assertCreated();
        $this->assertSame(2, Notification::where('user_id', $this->intern->id)->where('read', false)->count());

        Sanctum::actingAs($this->intern);
        $this->postJson('/api/messages/read-all')->assertOk()->assertJsonPath('marked', 1);
        $this->assertSame(0, Notification::where('user_id', $this->intern->id)->where('read', false)->count());
        $this->getJson('/api/messages/inbox')->assertJsonPath('direct.0.unread', 0);
    }

    public function test_sops_keep_a_list_of_files(): void
    {
        Sanctum::actingAs($this->ops);
        $sop = $this->postJson('/api/sops', ['title' => 'Website delivery'])->assertCreated()->json('id');
        $a = $this->upload('checklist.pdf');
        $b = $this->upload('template.pdf');

        $this->putJson("/api/sops/{$sop}", ['attachments' => [$a['id'], $b['id']]])->assertOk()->assertJsonCount(2, 'attachments');
        $this->putJson("/api/sops/{$sop}", ['attachments' => [$b['id']]])->assertOk()->assertJsonPath('attachments.0.name', 'template.pdf');
        $this->putJson("/api/sops/{$sop}", ['title' => 'Website delivery v2'])->assertOk()->assertJsonCount(1, 'attachments');
    }
}
