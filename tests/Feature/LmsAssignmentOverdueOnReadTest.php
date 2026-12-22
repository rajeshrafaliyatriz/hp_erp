<?php

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * S1 (9 Dec 2026), owner decision D7, register LMS-035 / LMS-036: "Overdue" is worked out when the Assignments screen is read, from the due date, and nothing is rewritten.
 *
 * 40 of 60 assignments on live were past their due date and not completed, and only 4 said Overdue: the daily sweep that was meant to write it had no visible effect. Now the list, the
 * KPI count and the enrolments tab all say the same thing on every read, and the stored status is whatever the completion door or an audited override last wrote.
 * In-memory SQLite only; the HTTP routes are called with real tokens (the same scaffolding as LmsAssignmentSecurityTest).
 */
class LmsAssignmentOverdueOnReadTest extends TestCase
{
    private int $admin;

    private int $alice;

    private int $carol;

    protected function setUp(): void
    {
        parent::setUp();

        // RoleKey remembers profile id -> role for the whole PHP process; these profile ids mean something else in other tests.
        RoleKey::flushCache();

        // MariaDB's CONCAT_WS, which the controller's queries use and SQLite does not have.
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT_WS', fn (...$parts) => implode((string) array_shift($parts), array_filter($parts, fn ($p) => $p !== null)), -1);

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
            $t->softDeletes();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('sub_std_map', function ($t) {
            $t->id();
            $t->string('display_name')->nullable();
            $t->string('subject_code')->nullable();
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_assignments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('assignment_type')->nullable();
            $t->date('due_date')->nullable();
            $t->string('status')->nullable();
            $t->string('approval_status')->default('approved');
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note')->nullable();
            $t->integer('progress')->default(0);
            $t->string('assigned_by')->nullable();
            $t->timestamp('assigned_on')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('development_plan_id')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->string('source')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_course_enroll', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->default(0);
            $t->unsignedBigInteger('course_id')->default(0);
            $t->string('status')->default('enrolled');
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 1],
            ['id' => 2, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 1],
            ['id' => 4, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 2],
        ]);
        $person = fn (string $first, int $tenant, int $profile) => DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($first), 'first_name' => $first, 'last_name' => 'Test', 'sub_institute_id' => $tenant, 'user_profile_id' => $profile,
        ]);
        $this->admin = $person('Ada', 1, 2);
        $this->alice = $person('Alice', 1, 1);
        $this->carol = $person('Carol', 2, 4);
        foreach ([50 => 1, 51 => 1, 52 => 1, 53 => 1, 54 => 1, 60 => 2] as $id => $tenant) {
            DB::table('sub_std_map')->insert(['id' => $id, 'display_name' => 'Course ' . $id, 'sub_institute_id' => $tenant]);
        }
    }

    protected function tearDown(): void
    {
        RoleKey::flushCache();

        parent::tearDown();
    }

    private function send(string $uri, int $userId)
    {
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();   // G-HARNESS-01: controllers cache the caller's identity for the life of the test application
        }

        return $this->json('GET', $uri, [], ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken, 'Accept' => 'application/json']);
    }

    private function assign(int $user, int $course, string $status, ?string $due, array $over = []): int
    {
        return DB::table('lms_assignments')->insertGetId($over + [
            'user_id' => $user, 'course_id' => $course, 'assignment_type' => 'Mandatory', 'status' => $status, 'progress' => 0, 'due_date' => $due,
            'approval_status' => 'approved', 'sub_institute_id' => 1,
        ]);
    }

    private function listed(int $userId = 0): array
    {
        $rows = $this->send('/api/lmsAssignment', $userId ?: $this->admin)->json('data');

        return collect($rows)->keyBy('course_name')->all();
    }

    public function test_a_past_due_assignment_that_is_not_completed_reads_as_overdue_without_the_stored_row_changing(): void
    {
        $yesterday = now()->subDay()->toDateString();
        $this->assign($this->alice, 50, 'In Progress', $yesterday);
        $this->assign($this->alice, 51, 'Not Started', $yesterday);
        $this->assign($this->alice, 52, 'Completed', $yesterday);
        $this->assign($this->alice, 53, 'In Progress', now()->addDays(3)->toDateString());
        $this->assign($this->alice, 54, 'In Progress', null);

        $rows = $this->listed();

        $this->assertSame('Overdue', $rows['Course 50']['status']);
        $this->assertSame('In Progress', $rows['Course 50']['stored_status'], 'what is really stored is still on offer');
        $this->assertSame('Overdue', $rows['Course 51']['status']);
        $this->assertSame('Completed', $rows['Course 52']['status'], 'a completed learner is never overdue');
        $this->assertSame('In Progress', $rows['Course 53']['status'], 'not due yet');
        $this->assertSame('In Progress', $rows['Course 54']['status'], 'no due date, nothing to be late for');
        $this->assertSame(['In Progress', 'Not Started', 'Completed', 'In Progress', 'In Progress'], DB::table('lms_assignments')->orderBy('id')->pluck('status')->all(), 'the read rewrote nothing');
    }

    public function test_a_due_date_of_today_is_not_overdue_until_tomorrow(): void
    {
        $this->assign($this->alice, 50, 'In Progress', now()->toDateString());

        $this->assertSame('In Progress', $this->listed()['Course 50']['status']);
    }

    public function test_a_request_that_was_never_approved_is_not_a_due_assignment(): void
    {
        $yesterday = now()->subDay()->toDateString();
        $this->assign($this->alice, 50, 'Not Started', $yesterday, ['approval_status' => 'pending']);

        $rows = collect($this->send('/api/lmsAssignment?approval_status=all', $this->admin)->json('data'))->keyBy('course_name');

        $this->assertSame('Not Started', $rows['Course 50']['status']);
    }

    public function test_the_overdue_card_counts_the_same_rows_the_list_calls_overdue(): void
    {
        $yesterday = now()->subDay()->toDateString();
        $this->assign($this->alice, 50, 'In Progress', $yesterday);
        $this->assign($this->alice, 51, 'Not Started', $yesterday);
        $this->assign($this->alice, 52, 'Completed', $yesterday);
        $this->assign($this->alice, 53, 'In Progress', now()->toDateString());
        $this->assign($this->alice, 54, 'Overdue', null);   // one somebody set by hand before

        $listedOverdue = collect($this->listed())->where('status', 'Overdue')->count();
        $card = $this->send('/api/lmsAssignment/stats', $this->admin)->json('data.overdue');

        $this->assertSame(3, $listedOverdue);
        $this->assertSame($listedOverdue, $card, 'before: "due today" counted as overdue on the card and not in the list');
    }

    public function test_another_organisations_rows_are_not_in_the_list_or_the_count(): void
    {
        $yesterday = now()->subDay()->toDateString();
        $this->assign($this->carol, 60, 'In Progress', $yesterday, ['sub_institute_id' => 2]);

        $this->assertSame([], $this->listed());
        $this->assertSame(0, $this->send('/api/lmsAssignment/stats', $this->admin)->json('data.overdue'));
    }

    public function test_an_open_enrolment_past_its_deadline_reads_as_overdue_and_a_completed_one_never_does(): void
    {
        $yesterday = now()->subDay()->toDateString();
        $row = fn (int $course, string $status, ?string $end) => DB::table('lms_course_enroll')->insert([
            'user_id' => $this->alice, 'course_id' => $course, 'sub_institute_id' => 1, 'status' => $status, 'start_date' => '2026-11-01', 'end_date' => $end,
        ]);
        $row(50, 'enrolled', $yesterday);
        $row(51, 'in-progress', $yesterday);
        $row(52, 'completed', $yesterday);   // end_date of a completed learner is the day they finished, not a deadline
        $row(53, 'in-progress', now()->addDay()->toDateString());
        $row(54, 'pending', $yesterday);

        $rows = collect($this->send('/api/lmsAssignment/enrollments', $this->admin)->json('data'))->keyBy('course_id');

        $this->assertSame(['Overdue', 'Overdue', 'completed', 'in-progress', 'pending'], [$rows[50]['status'], $rows[51]['status'], $rows[52]['status'], $rows[53]['status'], $rows[54]['status']]);
        $this->assertSame('enrolled', $rows[50]['stored_status']);
        $this->assertSame(['enrolled', 'in-progress', 'completed', 'in-progress', 'pending'], DB::table('lms_course_enroll')->orderBy('id')->pluck('status')->all(), 'nothing was rewritten');
    }

    public function test_an_employee_sees_their_own_overdue_row_in_the_same_way(): void
    {
        $yesterday = now()->subDay()->toDateString();
        $this->assign($this->alice, 50, 'In Progress', $yesterday);

        $this->assertSame('Overdue', $this->listed($this->alice)['Course 50']['status']);
    }
}
