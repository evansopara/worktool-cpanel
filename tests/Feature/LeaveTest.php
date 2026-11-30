<?php

namespace Tests\Feature;

use App\Models\LeaveApplication;
use App\Models\User;
use App\Services\Attendance;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTaskTables;
use Tests\TestCase;

/** Leave types, chosen days, and who decides an Operations Manager's leave. */
class LeaveTest extends TestCase
{
    use CreatesTaskTables;

    private User $ops;
    private User $lead;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['services.webpush.public_key' => null, 'services.webpush.private_key' => null]);
        $this->createTaskTables();
        Schema::create('leave_applications', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('leave_type');
            $t->text('reason')->nullable();
            $t->dateTime('start_date');
            $t->dateTime('end_date');
            $t->unsignedInteger('total_days')->nullable();
            $t->string('proof_image_url')->nullable();
            $t->string('status')->default('pending');
            $t->dateTime('reviewed_at')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->text('review_comment')->nullable();
            $t->timestamps();
        });
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_30_000001_add_dates_to_leave_applications.php']);

        $make = fn (string $name, string $role) => User::forceCreate(['username' => $name, 'first_name' => ucfirst($name), 'password' => 'x', 'role' => $role]);
        $this->ops = $make('ops', 'operations_manager');
        $this->lead = $make('lead', 'team_lead');
        $this->staff = $make('victor', 'staff');
    }

    public function test_chosen_days_count_only_those_days(): void
    {
        Sanctum::actingAs($this->staff);
        // Mon 23, Thu 26 and Sat 28 Nov 2026 → the Saturday is refused.
        $this->postJson('/api/leave', ['leave_type' => 'exam_leave', 'dates' => ['2026-11-23', '2026-11-26', '2026-11-28']])
            ->assertStatus(422);

        $this->postJson('/api/leave', ['leave_type' => 'exam_leave', 'dates' => ['2026-11-27', '2026-11-23', '2026-11-26']])
            ->assertCreated()
            ->assertJsonPath('total_days', 3)
            ->assertJsonPath('dates', ['2026-11-23', '2026-11-26', '2026-11-27']);
        // The JSON gives UTC times; the stored days are the app's local days.
        $leave = LeaveApplication::first();
        $this->assertSame('2026-11-23', $leave->start_date->toDateString());
        $this->assertSame('2026-11-27', $leave->end_date->toDateString());

        LeaveApplication::query()->update(['status' => 'approved']);
        $this->assertTrue(Attendance::onLeave('2026-11-26')->contains($this->staff->id));
        // The days between chosen days are working days.
        $this->assertFalse(Attendance::onLeave('2026-11-24')->contains($this->staff->id));
    }

    public function test_new_types_and_ranges_still_work(): void
    {
        Sanctum::actingAs($this->staff);
        $this->postJson('/api/leave', ['leave_type' => 'compassionate_leave', 'start_date' => '2026-11-23', 'end_date' => '2026-11-30'])
            ->assertCreated()
            ->assertJsonPath('total_days', 6)
            ->assertJsonPath('dates', null);
        $this->postJson('/api/leave', ['leave_type' => 'annual', 'start_date' => '2026-11-23', 'end_date' => '2026-11-23'])->assertStatus(422);
        $this->postJson('/api/leave', ['leave_type' => 'day_off'])->assertStatus(422);

        LeaveApplication::query()->update(['status' => 'approved']);
        $this->assertTrue(Attendance::onLeave('2026-11-25')->contains($this->staff->id));
    }

    public function test_leave_of_absence_cap_counts_chosen_days(): void
    {
        Sanctum::actingAs($this->staff);
        // 2 + 12 = 14 days: at the cap.
        $this->postJson('/api/leave', ['leave_type' => 'leave_of_absence', 'dates' => ['2026-11-23', '2026-11-25']])->assertCreated();
        $this->postJson('/api/leave', ['leave_type' => 'leave_of_absence', 'start_date' => '2026-12-01', 'end_date' => '2026-12-16'])->assertCreated();
        $this->postJson('/api/leave', ['leave_type' => 'leave_of_absence', 'dates' => ['2026-12-21']])->assertStatus(422);
    }

    public function test_operations_managers_apply_and_someone_else_decides(): void
    {
        Sanctum::actingAs($this->ops);
        $id = $this->postJson('/api/leave', ['leave_type' => 'day_off', 'dates' => ['2026-11-24']])->assertCreated()->json('id');
        $this->putJson("/api/leave/{$id}/decide", ['status' => 'approved'])->assertForbidden();

        Sanctum::actingAs($this->lead);
        $this->putJson("/api/leave/{$id}/decide", ['status' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');
    }
}
