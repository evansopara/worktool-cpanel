<?php

namespace Tests\Feature;

use App\Mail\AppNotification;
use App\Models\AttendanceCheck;
use App\Models\AttendanceClosure;
use App\Models\AttendanceDay;
use App\Models\Notification;
use App\Models\Task;
use App\Models\TaskEvent;
use App\Models\User;
use App\Services\Attendance;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTaskTables;
use Tests\TestCase;

/** Performance page: daily attendance check and leaderboard scores. */
class PerformanceTest extends TestCase
{
    use CreatesTaskTables;

    private User $ops;
    private User $lead;
    private User $staff;
    private User $intern;
    private User $onLeave;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['services.webpush.public_key' => null, 'services.webpush.private_key' => null]);
        // Monday
        Carbon::setTestNow(Carbon::parse('2026-10-26 08:00:00'));
        $this->createTaskTables();
        Schema::table('projects', function (Blueprint $t) {
            $t->string('status')->default('active');
            $t->unsignedTinyInteger('progress')->default(0);
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
        });
        Schema::create('leave_applications', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->dateTime('start_date');
            $t->dateTime('end_date');
            $t->string('status')->default('pending');
            $t->timestamps();
        });
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_06_000001_create_attendance_tables.php']);
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_12_25_000001_create_attendance_closures_table.php']);

        $make = fn (string $name, string $role) => User::forceCreate(['username' => $name, 'first_name' => ucfirst($name), 'password' => 'x', 'role' => $role]);
        $this->ops = $make('ops', 'operations_manager');
        $this->lead = $make('lead', 'team_lead');
        $this->staff = $make('victor', 'staff');
        $this->intern = $make('godwin', 'intern');
        $this->onLeave = $make('linda', 'staff');
        DB::table('leave_applications')->insert([
            'user_id' => $this->onLeave->id, 'status' => 'approved',
            'start_date' => '2026-10-26 00:00:00', 'end_date' => '2026-10-27 00:00:00',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Fire today's check at 2:12 PM. */
    private function fireAt(string $time = '14:12'): AttendanceDay
    {
        AttendanceDay::create(['date' => '2026-10-26', 'send_at' => "2026-10-26 {$time}:00"]);
        Carbon::setTestNow(Carbon::parse("2026-10-26 {$time}:00"));
        Attendance::tick();
        return AttendanceDay::first();
    }

    private function check(User $u): AttendanceCheck
    {
        return AttendanceCheck::where('user_id', $u->id)->firstOrFail();
    }

    public function test_send_time_is_in_the_window_and_outside_lunch(): void
    {
        for ($i = 0; $i < 25; $i++) {
            AttendanceDay::query()->delete();
            $at = Attendance::pickDay(Carbon::parse('2026-10-26 00:05'))->send_at;
            $this->assertTrue($at->format('H:i') >= '10:00' && $at->format('H:i') <= '16:30');
            $this->assertFalse($at->format('H') === '13');
        }
        $this->assertNull(Attendance::pickDay(Carbon::parse('2026-10-31 00:05')), 'no check on Saturday');
    }

    public function test_send_time_stays_hidden_until_it_fires(): void
    {
        Attendance::tick(Carbon::parse('2026-10-26 08:00'));
        Sanctum::actingAs($this->staff);
        $this->getJson('/api/attendance/me')->assertOk()->assertJson(['check' => null]);
        Sanctum::actingAs($this->ops);
        $this->getJson('/api/performance/attendance/today')->assertOk()->assertJson(['sent_at' => null]);
    }

    public function test_managers_see_the_send_time_once_it_has_fired(): void
    {
        $this->fireAt();
        Sanctum::actingAs($this->ops);
        $today = $this->getJson('/api/performance/attendance/today')->assertOk();
        $this->assertNotNull($today->json('sent_at'));
        $this->assertSame(4, $today->json('expected') + $today->json('skipped'));
        $this->assertNotNull($this->getJson('/api/performance/overview')->assertOk()->json('today.sent_at'));
    }

    public function test_everyone_but_team_leads_gets_the_same_check_and_leave_is_skipped(): void
    {
        $this->staff->forceFill(['email' => 'victor@example.com'])->save();
        $this->onLeave->forceFill(['email' => 'linda@example.com'])->save();
        $this->fireAt();
        // Each person checked gets it by email and in the bell too.
        Mail::assertSent(AppNotification::class, fn ($m) => $m->hasTo('victor@example.com'));
        Mail::assertNotSent(AppNotification::class, fn ($m) => $m->hasTo('linda@example.com'));
        $this->assertStringContainsString('between 2:12 PM and 2:42 PM',
            Notification::where('user_id', $this->staff->id)->where('type', 'attendance_check')->firstOrFail()->message);
        $this->assertFalse(Notification::where('user_id', $this->lead->id)->exists());
        $this->assertSame(AttendanceCheck::PENDING, $this->check($this->staff)->status);
        $this->assertSame(AttendanceCheck::PENDING, $this->check($this->ops)->status);
        $this->assertSame(AttendanceCheck::SKIPPED, $this->check($this->onLeave)->status);
        $this->assertFalse(AttendanceCheck::where('user_id', $this->lead->id)->exists());

        // A second tick never sends again.
        Attendance::tick(Carbon::parse('2026-10-26 14:13'));
        $this->assertSame(4, AttendanceCheck::count());
    }

    public function test_answer_windows(): void
    {
        $this->fireAt();

        Carbon::setTestNow(Carbon::parse('2026-10-26 14:41:00')); // 29 min
        Sanctum::actingAs($this->staff);
        $this->postJson("/api/attendance/checks/{$this->check($this->staff)->id}/respond")->assertOk()->assertJson(['status' => 'answered']);

        Carbon::setTestNow(Carbon::parse('2026-10-26 14:43:00')); // 31 min: too late
        Sanctum::actingAs($this->intern);
        $this->postJson("/api/attendance/checks/{$this->check($this->intern)->id}/respond")->assertStatus(422);
        $this->assertSame(AttendanceCheck::MISSED, $this->check($this->intern)->status);
    }

    public function test_cannot_answer_someone_elses_check(): void
    {
        $this->fireAt();
        Sanctum::actingAs($this->intern);
        $this->postJson("/api/attendance/checks/{$this->check($this->staff)->id}/respond")->assertForbidden();
    }

    public function test_unanswered_checks_become_missed_without_notifying_anyone(): void
    {
        $this->fireAt();
        Attendance::tick(Carbon::parse('2026-10-26 14:41'));
        $this->assertSame(AttendanceCheck::PENDING, $this->check($this->staff)->status);
        Carbon::setTestNow(Carbon::parse('2026-10-26 14:42'));
        Attendance::tick();
        $this->assertSame(AttendanceCheck::MISSED, $this->check($this->staff)->status);
        $this->assertFalse(Notification::where('type', 'attendance_missed')->exists());

        Sanctum::actingAs($this->lead);
        $people = collect($this->getJson('/api/performance/attendance?from=2026-10-26&to=2026-11-01')->assertOk()->json('people'));
        $this->assertSame(AttendanceCheck::MISSED, $people->firstWhere('user.id', $this->staff->id)['cells']['2026-10-26']['status']);
        $this->assertSame(AttendanceCheck::where('status', AttendanceCheck::MISSED)->count(), $this->getJson('/api/performance/overview?from=2026-10-26&to=2026-11-01')->json('missed_checks'));
    }

    /** A closed task due today at 4 PM, submitted at $submitAt (null = never). */
    private function task(User $u, ?string $submitAt, int $estimate = 60, int $logged = 3600, bool $sentBack = false): Task
    {
        $t = Task::create([
            'title' => 'Task', 'assignee_id' => $u->id, 'status' => $submitAt ? 'completed' : 'deadline_missed',
            'start_date' => '2026-10-26 09:00:00', 'deadline' => '2026-10-26 16:00:00',
            'working_hours' => intdiv($estimate, 60), 'working_minutes' => $estimate % 60, 'time_spent' => $logged,
        ]);
        if ($submitAt) {
            TaskEvent::forceCreate(['task_id' => $t->id, 'type' => TaskEvent::SUBMITTED, 'created_at' => $submitAt]);
            if ($sentBack) {
                TaskEvent::forceCreate(['task_id' => $t->id, 'type' => TaskEvent::SENT_BACK, 'created_at' => $submitAt]);
            }
            TaskEvent::forceCreate(['task_id' => $t->id, 'type' => TaskEvent::APPROVED, 'created_at' => $submitAt]);
        }
        return $t;
    }

    public function test_staff_score_uses_the_weights_and_ranks_everyone(): void
    {
        // Victor: 3 completed + 1 in review of 5 assigned (80), attendance 1 of 1 (100).
        foreach (range(1, 3) as $_) {
            $this->task($this->staff, '2026-10-26 15:00:00');
        }
        $this->task($this->staff, '2026-10-26 15:00:00')->update(['status' => 'review']);
        $this->task($this->staff, null);
        // Godwin: 4 tasks, all completed, but missed his check (100*.80 + 0 = 80).
        foreach (range(1, 4) as $_) {
            $this->task($this->intern, '2026-10-26 15:00:00');
        }
        $this->fireAt();
        Carbon::setTestNow(Carbon::parse('2026-10-26 14:20:00'));
        AttendanceCheck::where('user_id', $this->staff->id)->update(['status' => 'answered', 'responded_at' => now()]);
        AttendanceCheck::where('user_id', $this->intern->id)->update(['status' => 'missed']);
        Carbon::setTestNow(Carbon::parse('2026-10-27 09:00:00'));

        Sanctum::actingAs($this->staff);
        $res = $this->getJson('/api/performance/leaderboard?board=staff&from=2026-10-26&to=2026-11-01')->assertOk();
        $rows = collect($res->json('rows'))->keyBy('user.id');

        $victor = $rows[$this->staff->id];
        $this->assertSame(80, $victor['measures']['completed']['value']);
        $this->assertSame(100, $victor['measures']['attendance']['value']);
        // Completed tasks 80% + attendance 20%: 80*.80 + 100*.20 = 64 + 20 = 84
        $this->assertSame(84, $victor['score']);
        $this->assertSame(['completed' => 80, 'attendance' => 20], $res->json('weights'));
        // The table shows each part's points, which add up to the score.
        $this->assertEquals([64, 80], [$victor['measures']['completed']['points'], $victor['measures']['completed']['out_of']]);
        $this->assertEquals([20, 20], [$victor['measures']['attendance']['points'], $victor['measures']['attendance']['out_of']]);
        $this->assertSame(1, $victor['rank']);

        // No 5-task minimum: 4 tasks is ranked like anyone else.
        $godwin = $rows[$this->intern->id];
        $this->assertSame(4, $godwin['tasks']);
        $this->assertSame(80, $godwin['score']);
        $this->assertSame(2, $godwin['rank']);
        $this->assertArrayNotHasKey('min_tasks', $res->json());

        // Staff see their own row and the measure that would lift them most.
        $this->assertSame($this->staff->id, $res->json('me.user.id'));
        $this->assertSame('completed', $res->json('me.lift'));
    }

    public function test_completed_counts_every_task_assigned_in_the_period(): void
    {
        // Three tasks start this week: one completed, two still in progress
        // and not due until next week. A fourth starts next week: not counted.
        $make = fn (string $status, string $start, string $deadline) => Task::create([
            'title' => 'Task', 'assignee_id' => $this->staff->id, 'status' => $status,
            'start_date' => $start, 'deadline' => $deadline,
        ]);
        $make('completed', '2026-10-26 09:00:00', '2026-10-26 16:00:00');
        $make('in_progress', '2026-10-27 09:00:00', '2026-11-05 16:00:00');
        $make('todo', '2026-10-28 09:00:00', '2026-11-06 16:00:00');
        $make('todo', '2026-11-03 09:00:00', '2026-11-04 16:00:00');
        $this->fireAt();
        Carbon::setTestNow(Carbon::parse('2026-10-26 14:20:00'));
        AttendanceCheck::where('user_id', $this->staff->id)->update(['status' => 'answered', 'responded_at' => now()]);
        Carbon::setTestNow(Carbon::parse('2026-10-29 09:00:00'));

        Sanctum::actingAs($this->ops);
        $victor = collect($this->getJson('/api/performance/leaderboard?board=staff&from=2026-10-26&to=2026-11-01')->json('rows'))->firstWhere('user.id', $this->staff->id);
        $this->assertSame(3, $victor['tasks']);
        $this->assertSame(1, $victor['measures']['completed']['ok']);
        $this->assertSame(33, $victor['measures']['completed']['value']);
        // 1/3 × 80 = 26.67, + attendance 100% × 20 = 46.67 → 47
        $this->assertSame(47, $victor['score']);
        $this->assertEquals(26.7, $victor['measures']['completed']['points']);
    }

    public function test_no_tasks_scores_zero_for_completed_tasks_not_full_marks(): void
    {
        // Victor has no tasks but answered every check: attendance's 20 only.
        $this->fireAt();
        Carbon::setTestNow(Carbon::parse('2026-10-26 14:20:00'));
        AttendanceCheck::where('user_id', $this->staff->id)->update(['status' => 'answered', 'responded_at' => now()]);
        Carbon::setTestNow(Carbon::parse('2026-10-27 09:00:00'));

        Sanctum::actingAs($this->ops);
        $victor = collect($this->getJson('/api/performance/leaderboard?board=staff&from=2026-10-26&to=2026-11-01')->json('rows'))->firstWhere('user.id', $this->staff->id);
        $this->assertSame(0, $victor['tasks']);
        $this->assertNull($victor['measures']['completed']['value']);
        $this->assertSame(100, $victor['measures']['attendance']['value']);
        $this->assertSame(20, $victor['score']);
    }

    public function test_approved_leave_days_are_excluded(): void
    {
        $this->task($this->onLeave, null);
        Carbon::setTestNow(Carbon::parse('2026-10-27 09:00:00'));
        Sanctum::actingAs($this->ops);
        $rows = collect($this->getJson('/api/performance/leaderboard?board=staff&from=2026-10-26&to=2026-11-01')->json('rows'))->keyBy('user.id');
        $this->assertSame(0, $rows[$this->onLeave->id]['tasks']);
    }

    public function test_staff_cannot_see_other_people_or_the_attendance_tab(): void
    {
        Sanctum::actingAs($this->staff);
        $this->getJson("/api/performance/people/{$this->intern->id}")->assertForbidden();
        $this->getJson('/api/performance/attendance')->assertForbidden();
        $this->getJson('/api/performance/attendance/today')->assertForbidden();
        $this->getJson('/api/performance/overview')->assertForbidden();
        $this->getJson("/api/performance/people/{$this->staff->id}")->assertOk();

        Sanctum::actingAs($this->lead);
        $this->getJson("/api/performance/people/{$this->staff->id}")->assertOk()->assertJsonCount(6, 'history');
        $this->getJson('/api/performance/overview')->assertOk();
    }

    public function test_a_holiday_closure_sends_no_check_that_day(): void
    {
        Attendance::close('Public holiday', '2026-10-26', '2026-10-26', $this->ops->id);
        $this->assertNull(Attendance::pickDay(Carbon::parse('2026-10-26 08:00')), 'no check picked on a closed day');
        $this->assertNotNull(Attendance::pickDay(Carbon::parse('2026-10-27 08:00')), 'the next day is unaffected');
    }

    public function test_a_day_picked_before_the_closure_is_not_sent(): void
    {
        Attendance::tick(Carbon::parse('2026-10-26 08:00'));
        $this->assertNotNull(AttendanceDay::first());
        Attendance::close('Year closed', '2026-10-26', null, $this->ops->id);
        Attendance::tick(Carbon::parse('2026-10-26 14:12'));
        $this->assertNull(AttendanceDay::first()->fired_at);
        $this->assertSame(0, AttendanceCheck::count());
    }

    public function test_stopping_checks_skips_waiting_ones_and_resuming_restarts_them(): void
    {
        $this->fireAt();
        $this->assertSame(AttendanceCheck::PENDING, $this->check($this->staff)->status);

        Sanctum::actingAs($this->ops);
        $this->postJson('/api/performance/attendance/closures', ['reason' => 'Year closed', 'start_date' => '2026-10-26'])
            ->assertCreated()->assertJsonPath('closure.open_ended', true);
        $this->assertSame(AttendanceCheck::SKIPPED, $this->check($this->staff)->status);

        // The staff member can no longer answer it.
        Sanctum::actingAs($this->staff);
        $this->postJson("/api/attendance/checks/{$this->check($this->staff)->id}/respond")->assertStatus(422);

        // The stopped day shows its reason to managers.
        Sanctum::actingAs($this->ops);
        $this->getJson('/api/performance/attendance/today')->assertOk()->assertJsonPath('closed.reason', 'Year closed');

        $closure = AttendanceClosure::firstOrFail();
        $this->postJson("/api/performance/attendance/closures/{$closure->id}/resume")->assertOk();
        $this->assertNull(AttendanceClosure::find($closure->id), 'a closure that starts today is removed on resume');
        $this->assertTrue(Attendance::isCheckDay(Carbon::parse('2026-10-26 09:00')));
    }

    public function test_only_operations_manager_and_team_lead_can_change_closures(): void
    {
        $pm = User::forceCreate(['username' => 'pm', 'first_name' => 'Pm', 'password' => 'x', 'role' => 'project_manager']);
        $body = ['reason' => 'Public holiday', 'start_date' => '2026-12-25', 'end_date' => '2026-12-25'];

        Sanctum::actingAs($this->staff);
        $this->postJson('/api/performance/attendance/closures', $body)->assertForbidden();
        $this->getJson('/api/performance/attendance/closures')->assertForbidden();

        Sanctum::actingAs($pm);
        $this->postJson('/api/performance/attendance/closures', $body)->assertForbidden();

        Sanctum::actingAs($this->lead);
        $this->postJson('/api/performance/attendance/closures', $body)->assertCreated();
        $this->getJson('/api/performance/attendance/closures')->assertOk()->assertJsonCount(1, 'closures');
    }

    public function test_a_closed_day_does_not_count_against_anyone(): void
    {
        Attendance::close('Public holiday', '2026-10-26', '2026-10-26', $this->ops->id);
        Attendance::tick(Carbon::parse('2026-10-26 14:12'));
        Attendance::tick(Carbon::parse('2026-10-26 17:00'));
        $this->assertSame(0, AttendanceCheck::where('status', AttendanceCheck::MISSED)->count());
    }
}
