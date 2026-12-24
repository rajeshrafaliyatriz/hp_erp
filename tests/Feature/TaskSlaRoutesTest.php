<?php

namespace Tests\Feature;

use App\Domain\MasterSetup\Areas\TaskPrioritySlaArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\TaskManagement\TaskOptionSetService;
use App\Services\TaskManagement\TaskSla;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\SupportProjects\SupportProjectsWorld;
use Tests\TestCase;

/**
 * Task priorities and deadlines through the REAL task routes with real Sanctum tokens (in-memory sqlite): both ways a person makes a task (`POST legacy-tasks`, the Create Task modal's route,
 * and `POST my-tasks/quick`, My Tasks and the calendar), the read the Create Task modal pre-fills the due date from (`GET sla-default`), the four controllers that used to hold a literal
 * list of priorities, and the reserved names.
 *
 * THE CALENDAR (Mon 4 Jan 2027 is "today": the test clock is 10:30 UTC, which is 16:00 on Kolkata's clock, the organisation's own; weekdays checked with a calendar function):
 *   Mon 4 Jan, Tue 5, Wed 6, Thu 7, Fri 8, Sat 9, Sun 10, Mon 11 January 2027.
 *   Organisation 1 works Monday to Friday 09:00 to 18:00 (what it saves), Saturday is a half day (09:00 to 13:30), Sunday is off.
 *   Department 5 (Ann) has a holiday on Tue 5 Jan, department 9 (Bob) on Wed 6 Jan, the whole organisation on Fri 8 Jan.
 * An Urgent task is given 4 working hours, a High one 8, a Medium one 24, Low none. So an Urgent task made by Ann's department today: 2 hours of Monday, Tue 5 Jan is her holiday, Wed 6 Jan
 * 09:00 + 2 hours = 11:00; for Bob's department: Tue 5 Jan 09:00 + 2 hours = 11:00.
 */
class TaskSlaRoutesTest extends TestCase
{
    use SupportProjectsWorld;

    private const NOW = '2027-01-04 10:30:00';

    private int $annDepartment = 5;

    private int $bobDepartment = 9;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true]);
        Carbon::setTestNow(self::NOW);

        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('FIND_IN_SET', fn ($needle, $list) => $list === null ? null : (($i = array_search((string) $needle, explode(',', (string) $list), true)) === false ? 0 : $i + 1), 2);

        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        foreach (['2026_08_05_100000_create_task_option_sets', '2026_11_09_090000_add_color_to_task_management_priorities', '2026_09_02_120000_create_task_management_backlog_items'] as $file) {
            (include base_path("database/migrations/{$file}.php"))->up();
        }
        Schema::table('task', function (Blueprint $t) {
            $t->unsignedBigInteger('jobrole_task_id')->nullable();
        });
        Schema::create('s_user_jobrole_task', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->string('task', 255)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        // the notifications, the idempotency keys and the deadline extensions the task routes write and read (the real file; it skips the tables the world already has)
        (include base_path('database/migrations/2026_08_04_140000_create_task_management_support_tables.php'))->up();
        Schema::create('hrms_weekdays', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('day', 50)->nullable();
            $t->string('day_type', 50)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_holidays', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('holiday_name', 191)->nullable();
            $t->string('department', 191)->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $day) {
            DB::table('hrms_weekdays')->insert(['sub_institute_id' => $this->T, 'day' => $day, 'day_type' => 'full']);
        }
        DB::table('hrms_weekdays')->insert([['sub_institute_id' => $this->T, 'day' => 'Saturday', 'day_type' => 'half'], ['sub_institute_id' => $this->T, 'day' => 'Sunday', 'day_type' => 'weekend']]);
        DB::table('hrms_holidays')->insert([
            ['sub_institute_id' => $this->T, 'holiday_name' => 'Sales day', 'department' => '5', 'from_date' => '2027-01-05', 'to_date' => '2027-01-05'],
            ['sub_institute_id' => $this->T, 'holiday_name' => 'Accounts day', 'department' => '9', 'from_date' => '2027-01-06', 'to_date' => '2027-01-06'],
            ['sub_institute_id' => $this->T, 'holiday_name' => 'Everyone', 'department' => '', 'from_date' => '2027-01-08', 'to_date' => '2027-01-08'],
        ]);
        DB::table('tbluser')->where('id', $this->ann)->update(['department_id' => $this->annDepartment]);
        DB::table('tbluser')->where('id', $this->bob)->update(['department_id' => $this->bobDepartment]);
    }

    protected function tearDown(): void
    {
        foreach ([
            's_user_jobrole_task', 'task_management_notifications', 'task_management_idempotency_keys', 'task_management_audit_logs', 'task_management_time_entries', 'task_management_templates',
            'task_management_recurrences', 'task_management_attachment_versions', 'hrms_weekdays', 'hrms_holidays', 'task_management_priorities', 'task_management_statuses', PolicyStore::TABLE,
        ] as $table) {
            Schema::dropIfExists($table);
        }
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    // ── helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The organisation's version: Urgent 4, High 8, Medium 24, Low none (or what is given), 09:00 to 18:00. */
    private function writePolicy(array $hours = ['urgent' => 4, 'high' => 8, 'medium' => 24, 'low' => null], string $scope = Scope::ORGANISATION, string $id = '', string $start = '09:00', string $end = '18:00'): void
    {
        $levels = [];
        foreach ($hours as $level => $n) {
            $levels[$level] = ['sla_hours' => $n];
        }
        $clean = (new TaskPrioritySlaArea())->normalise($this->T, ['work_start' => $start, 'work_end' => $end, 'levels' => $levels]);
        (new PolicyStore())->append($this->T, TaskSla::AREA, $scope, $id, Version::SET, $clean, '2027-01-01', '2027-01-01', null, $this->admin);
    }

    private function customPriority(string $name, ?int $hours, bool $active = true, int $tenant = 0): int
    {
        return (int) DB::table('task_management_priorities')->insertGetId(['sub_institute_id' => $tenant ?: $this->T, 'name' => $name, 'sort_order' => 50, 'sla_hours' => $hours, 'color' => null, 'active' => $active ? 1 : 0]);
    }

    /** @return array<string, mixed> */
    private function lastTask(): array
    {
        return (array) DB::table('task')->orderByDesc('id')->first();
    }

    // ── My Tasks quick add (also the calendar's Add Task) ──────────────────────────────────────────────────────────────────────────

    public function test_a_quick_task_with_no_due_date_gets_the_deadline_of_its_priority_on_the_assignees_own_calendar(): void
    {
        $this->writePolicy();

        // Ann (department 5): Mon 4 Jan 16:00 + 4 hours: 2 hours of Monday, Tue 5 Jan is her department's holiday, Wed 6 Jan 09:00 + 2 hours
        $this->api('POST', 'task-management/my-tasks/quick', $this->ann, ['title' => 'Fix the printer', 'priority' => 'Urgent'])->assertCreated();
        $ann = $this->lastTask();
        $this->assertSame(['2027-01-06', '11:00', 'Urgent', null], [substr((string) $ann['task_date'], 0, 10), $ann['time_end'], $ann['task_type'], $ann['time_start']]);

        // Bob (department 9): Tue 5 Jan 09:00 + 2 hours, his holiday is Wed 6 Jan
        $this->api('POST', 'task-management/my-tasks/quick', $this->bob, ['title' => 'Fix the lights', 'priority' => 'Urgent'])->assertCreated();
        $bob = $this->lastTask();
        $this->assertSame(['2027-01-05', '11:00'], [substr((string) $bob['task_date'], 0, 10), $bob['time_end']]);
    }

    public function test_a_typed_due_date_is_never_replaced_and_a_typed_time_is_never_replaced(): void
    {
        $this->writePolicy();

        $this->api('POST', 'task-management/my-tasks/quick', $this->ann, ['title' => 'Dated', 'priority' => 'Urgent', 'due_date' => '2027-03-15'])->assertCreated();
        $dated = $this->lastTask();
        $this->assertSame(['2027-03-15', null], [substr((string) $dated['task_date'], 0, 10), $dated['time_end']], 'the typed day wins and no time is made up for it');

        $this->api('POST', 'task-management/my-tasks/quick', $this->ann, ['title' => 'Timed', 'priority' => 'Urgent', 'time_start' => '14:00', 'time_end' => '15:30'])->assertCreated();
        $timed = $this->lastTask();
        $this->assertSame(['2027-01-06', '14:00', '15:30'], [substr((string) $timed['task_date'], 0, 10), $timed['time_start'], $timed['time_end']], 'the day is filled in, the typed times stay');
    }

    public function test_a_priority_with_no_hours_and_an_organisation_with_no_policy_make_the_task_exactly_as_before(): void
    {
        // no policy at all: every priority, Urgent included, gets today and no time (My Tasks has always dated an undated task today)
        foreach (['Urgent', 'High', 'Medium', 'Low'] as $priority) {
            $this->api('POST', 'task-management/my-tasks/quick', $this->ann, ['title' => 'Plain ' . $priority, 'priority' => $priority])->assertCreated();
            $task = $this->lastTask();
            $this->assertSame(['2027-01-04', null, $priority], [substr((string) $task['task_date'], 0, 10), $task['time_end'], $task['task_type']], $priority);
        }

        // a policy that leaves Low empty: Low is still today
        $this->writePolicy();
        $this->api('POST', 'task-management/my-tasks/quick', $this->ann, ['title' => 'Low again', 'priority' => 'Low'])->assertCreated();
        $this->assertSame(['2027-01-04', null], [substr((string) $this->lastTask()['task_date'], 0, 10), $this->lastTask()['time_end']]);

        // and no priority at all is Medium, which has 24 hours here: Mon 16:00 + 24 hours for Ann is 2 + (Wed 9) + (Thu 9) = 20, Fri 8 Jan is a holiday, Sat 9 Jan 09:00 + 4 hours = 13:00
        $this->api('POST', 'task-management/my-tasks/quick', $this->ann, ['title' => 'Medium by default'])->assertCreated();
        $this->assertSame(['2027-01-09', '13:00', 'Medium'], [substr((string) $this->lastTask()['task_date'], 0, 10), $this->lastTask()['time_end'], $this->lastTask()['task_type']]);
    }

    public function test_urgent_is_a_legal_priority_in_any_capitals_and_a_made_up_one_is_not(): void
    {
        $this->api('POST', 'task-management/my-tasks/quick', $this->ann, ['title' => 'Lower case', 'priority' => 'urgent'])->assertCreated();
        $this->assertSame('Urgent', $this->lastTask()['task_type'], 'stored with its own capitals');

        $before = DB::table('task')->count();
        $this->api('POST', 'task-management/my-tasks/quick', $this->ann, ['title' => 'Nonsense', 'priority' => 'Whenever'])
            ->assertStatus(422)->assertJsonPath('message', 'Unknown priority for this organisation.');
        $this->assertSame($before, DB::table('task')->count());
    }

    public function test_a_custom_priority_makes_its_own_deadline_from_its_own_hours(): void
    {
        $this->writePolicy();
        $this->customPriority('Critical', 12);
        $this->customPriority('Retired', 12, false);

        // Bob (department 9), Mon 16:00 + 12 hours: Monday 2 hours, Tue 5 Jan 9 hours (1 left), Wed 6 Jan is his holiday, Thu 7 Jan 09:00 + 1 hour
        $this->api('POST', 'task-management/my-tasks/quick', $this->bob, ['title' => 'Custom', 'priority' => 'critical'])->assertCreated();
        $task = $this->lastTask();
        $this->assertSame(['2027-01-07', '10:00', 'Critical'], [substr((string) $task['task_date'], 0, 10), $task['time_end'], $task['task_type']]);

        $this->api('POST', 'task-management/my-tasks/quick', $this->bob, ['title' => 'Retired one', 'priority' => 'Retired'])->assertStatus(422);
    }

    // ── the Create Task modal's route ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_create_task_route_fills_in_the_due_date_from_the_assignees_calendar_and_never_over_a_typed_one(): void
    {
        $this->writePolicy();

        // the caller is the administrator, who has no department; the task is FOR Ann: her calendar, her department's holiday
        $this->api('POST', 'task-management/legacy-tasks', $this->admin, ['title' => 'For Ann', 'priority' => 'Urgent', 'assignee_id' => $this->ann])->assertCreated();
        $forAnn = $this->lastTask();
        $this->assertSame(['2027-01-06', '11:00', 'Urgent', $this->ann], [substr((string) $forAnn['task_date'], 0, 10), $forAnn['time_end'], $forAnn['task_type'], (int) $forAnn['task_allocated_to']]);

        $this->api('POST', 'task-management/legacy-tasks', $this->admin, ['title' => 'For Bob', 'priority' => 'Urgent', 'assignee_id' => $this->bob])->assertCreated();
        $forBob = $this->lastTask();
        $this->assertSame(['2027-01-05', '11:00'], [substr((string) $forBob['task_date'], 0, 10), $forBob['time_end']]);

        $this->api('POST', 'task-management/legacy-tasks', $this->admin, ['title' => 'Typed', 'priority' => 'Urgent', 'assignee_id' => $this->ann, 'due_date' => '2027-02-02', 'time_end' => '16:45'])->assertCreated();
        $typed = $this->lastTask();
        $this->assertSame(['2027-02-02', '16:45'], [substr((string) $typed['task_date'], 0, 10), $typed['time_end']]);
    }

    public function test_the_create_task_route_with_no_hours_leaves_a_task_with_no_due_date_as_it_was(): void
    {
        $this->writePolicy();
        $this->api('POST', 'task-management/legacy-tasks', $this->admin, ['title' => 'Low', 'priority' => 'Low', 'assignee_id' => $this->ann])->assertCreated();
        $this->assertNull($this->lastTask()['task_date'], 'Legacy has always stored an undated task with no date');

        DB::table(PolicyStore::TABLE)->delete();
        $this->api('POST', 'task-management/legacy-tasks', $this->admin, ['title' => 'Urgent without a policy', 'priority' => 'Urgent', 'assignee_id' => $this->ann])->assertCreated();
        $task = $this->lastTask();
        $this->assertSame([null, null, 'Urgent'], [$task['task_date'], $task['time_end'], $task['task_type']]);
    }

    public function test_the_idempotent_create_route_fills_in_the_same_date_and_a_retry_returns_the_same_task(): void
    {
        $this->writePolicy();
        $body = ['title' => 'Once', 'priority' => 'Urgent', 'assignee_id' => $this->ann, 'idempotency_key' => 'k-1'];

        $first = $this->api('POST', 'task-management/legacy-tasks/idempotent', $this->admin, $body)->assertCreated();
        $this->assertSame(['2027-01-06', '11:00'], [substr((string) $this->lastTask()['task_date'], 0, 10), $this->lastTask()['time_end']]);
        $this->api('POST', 'task-management/legacy-tasks/idempotent', $this->admin, $body)->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertSame(1, DB::table('task')->count());
    }

    public function test_an_edit_never_invents_a_due_date(): void
    {
        $this->writePolicy();
        $this->api('POST', 'task-management/legacy-tasks', $this->admin, ['title' => 'Low', 'priority' => 'Low', 'assignee_id' => $this->ann])->assertCreated();
        $id = (int) $this->lastTask()['id'];

        $this->api('PUT', "task-management/legacy-tasks/{$id}", $this->admin, ['title' => 'Low, now Urgent', 'priority' => 'Urgent', 'assignee_id' => $this->ann])->assertOk();
        $row = (array) DB::table('task')->where('id', $id)->first();
        $this->assertSame(['Urgent', null], [$row['task_type'], $row['task_date']], 'only a NEW task is given a deadline; a task already made is not changed');
    }

    // ── the read the Create Task modal pre-fills from ──────────────────────────────────────────────────────────────────────────────

    public function test_the_route_is_registered_in_master_setups_route_file_with_the_task_read_middleware(): void
    {
        $route = Route::getRoutes()->getByName('task-management.sla-default');

        $this->assertNotNull($route);
        $this->assertSame('api/task-management/sla-default', $route->uri());
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertContains('task.sanitize', $route->gatherMiddleware());
        $this->assertStringEndsWith('TaskManagement\SlaDefaultController@show', $route->getActionName());
    }

    public function test_the_answer_for_the_caller_is_hours_a_due_date_a_time_and_where_it_came_from(): void
    {
        $this->writePolicy();

        // Ann asks about herself (no assignee_id): department 5, so Wed 6 Jan 11:00
        $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Urgent'])->assertOk()
            ->assertExactJson(['status' => 1, 'message' => 'Default due time.', 'data' => ['hours' => 4, 'due_date' => '2027-01-06', 'time_end' => '11:00', 'source' => 'organisation', 'label' => 'Urgent']]);
    }

    public function test_the_person_is_the_assignee_and_their_departments_holiday_is_the_one_that_counts(): void
    {
        $this->writePolicy();

        $forBob = $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'urgent', 'assignee_id' => $this->bob])->assertOk();
        $this->assertSame(['hours' => 4, 'due_date' => '2027-01-05', 'time_end' => '11:00', 'source' => 'organisation', 'label' => 'Urgent'], $forBob->json('data'), 'Bob works Tuesday: his holiday is Wednesday');

        $forAnn = $this->api('GET', 'task-management/sla-default', $this->bob, ['priority' => 'Urgent', 'assignee_id' => $this->ann])->assertOk();
        $this->assertSame(['hours' => 4, 'due_date' => '2027-01-06', 'time_end' => '11:00', 'source' => 'organisation', 'label' => 'Urgent'], $forAnn->json('data'), 'asked by Bob, about Ann: her calendar');
    }

    public function test_a_typed_from_moment_moves_the_clock(): void
    {
        $this->writePolicy();

        // Bob, made Thu 7 Jan 17:00 + 4 hours: 1 hour of Thursday, Fri 8 Jan is everyone's holiday, Sat 9 Jan 09:00 + 3 hours = 12:00 (the half day runs to 13:30)
        $this->api('GET', 'task-management/sla-default', $this->bob, ['priority' => 'Urgent', 'from' => '2027-01-07 17:00'])->assertOk()
            ->assertJsonPath('data.due_date', '2027-01-09')->assertJsonPath('data.time_end', '12:00');
        // the way a time box sends it, with a T
        $this->api('GET', 'task-management/sla-default', $this->bob, ['priority' => 'Urgent', 'from' => '2027-01-07T17:00'])->assertOk()
            ->assertJsonPath('data.due_date', '2027-01-09')->assertJsonPath('data.time_end', '12:00');
        // made before opening counts from opening: Bob, Tue 5 Jan 06:30 + 4 hours = 13:00 the same day
        $this->api('GET', 'task-management/sla-default', $this->bob, ['priority' => 'Urgent', 'from' => '2027-01-05 06:30'])->assertOk()
            ->assertJsonPath('data.due_date', '2027-01-05')->assertJsonPath('data.time_end', '13:00');
    }

    public function test_a_custom_priority_answers_with_its_own_hours_and_the_source_custom(): void
    {
        $this->writePolicy();
        $this->customPriority('Critical', 12);
        $this->customPriority('Whenever', null);

        // Bob, Mon 16:00 + 12 hours: see the quick add above, Thu 7 Jan 10:00
        $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Critical', 'assignee_id' => $this->bob])->assertOk()
            ->assertExactJson(['status' => 1, 'message' => 'Default due time.', 'data' => ['hours' => 12, 'due_date' => '2027-01-07', 'time_end' => '10:00', 'source' => 'custom', 'label' => 'Critical']]);
        $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Whenever'])->assertOk()
            ->assertJsonPath('data', ['hours' => null, 'due_date' => null, 'time_end' => null, 'source' => 'custom', 'label' => 'Whenever']);
    }

    public function test_a_priority_with_no_clock_says_so_and_names_the_level_that_said_it(): void
    {
        $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Urgent'])->assertOk()
            ->assertJsonPath('data', ['hours' => null, 'due_date' => null, 'time_end' => null, 'source' => 'default', 'label' => 'Urgent']);

        $this->writePolicy();
        $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Low'])->assertOk()
            ->assertJsonPath('data', ['hours' => null, 'due_date' => null, 'time_end' => null, 'source' => 'organisation', 'label' => 'Low']);
    }

    public function test_the_source_is_the_narrowest_level_that_holds_a_version_for_the_person(): void
    {
        $this->writePolicy();
        $this->writePolicy(['urgent' => 2, 'high' => null, 'medium' => null, 'low' => null], Scope::DEPARTMENT, (string) $this->annDepartment);
        $this->writePolicy(['urgent' => 1, 'high' => null, 'medium' => null, 'low' => null], Scope::EMPLOYEE, (string) $this->bob);

        $this->assertSame('department', $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Urgent'])->json('data.source'));
        $this->assertSame(2, $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Urgent'])->json('data.hours'));
        $this->assertSame('employee', $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Urgent', 'assignee_id' => $this->bob])->json('data.source'));
        $this->assertSame('organisation', $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Urgent', 'assignee_id' => $this->cat])->json('data.source'));
    }

    public function test_the_read_and_the_create_give_the_same_answer(): void
    {
        $this->writePolicy();

        $read = $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'High'])->assertOk()->json('data');
        $this->api('POST', 'task-management/my-tasks/quick', $this->ann, ['title' => 'Same answer', 'priority' => 'High'])->assertCreated();
        $task = $this->lastTask();

        $this->assertSame([$read['due_date'], $read['time_end']], [substr((string) $task['task_date'], 0, 10), $task['time_end']], 'the date the screen shows before is the date the task gets');
        $this->assertNotNull($read['due_date']);
    }

    public function test_a_person_of_another_organisation_or_no_one_is_not_found_and_nothing_else_is_said(): void
    {
        $this->writePolicy();

        $foreign = $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Urgent', 'assignee_id' => $this->olive])->assertNotFound();
        $nobody = $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Urgent', 'assignee_id' => 99999])->assertNotFound();
        $this->assertSame($foreign->json(), $nobody->json(), 'the two answers are the same, so ids cannot be probed');
        $this->assertSame(['status' => 0, 'message' => 'That person was not found.'], $foreign->json());
    }

    public function test_an_unknown_priority_a_missing_one_a_bad_person_and_a_bad_moment_are_refused_with_the_field(): void
    {
        $this->writePolicy();
        $this->customPriority('Retired', 5, false);
        $this->customPriority('Theirs', 5, true, $this->OTHER_T);

        foreach (['Whenever', 'Retired', 'Theirs'] as $unknown) {
            $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => $unknown])->assertStatus(422)
                ->assertJsonPath('message', 'Unknown priority for this organisation.')->assertJsonPath('errors.priority', 'Unknown priority for this organisation.');
        }
        $this->api('GET', 'task-management/sla-default', $this->ann)->assertStatus(422)->assertJsonPath('errors.priority', 'Choose a priority.');
        $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Urgent', 'assignee_id' => 'abc'])->assertStatus(422)->assertJsonPath('errors.assignee_id', 'Choose the person the task is for.');
        foreach (['tomorrow', '2027-01-04', '2027-01-04 25:00', '2027-02-30 10:00', '2027-01-04 9:00'] as $from) {
            $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Urgent', 'from' => $from])->assertStatus(422)
                ->assertJsonPath('errors.from', 'Write the time as year-month-day hours:minutes, like 2027-01-04 16:00.');
        }
    }

    public function test_without_a_token_nothing_is_answered_and_the_organisation_comes_from_the_token_only(): void
    {
        $this->writePolicy();
        $this->json('GET', '/api/task-management/sla-default?syear=2025&priority=Urgent')->assertStatus(401);

        // another organisation's administrator asking with this organisation's id in the request gets their own organisation's answer: no policy there, the defaults
        $this->withHeaders($this->as($this->olive))->json('GET', '/api/task-management/sla-default?syear=2025&priority=Urgent&sub_institute_id=' . $this->T)
            ->assertOk()->assertJsonPath('data', ['hours' => null, 'due_date' => null, 'time_end' => null, 'source' => 'default', 'label' => 'Urgent']);
    }

    // ── the priority lists ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_priority_list_has_four_system_levels_urgent_first_with_the_hours_of_the_policy_and_each_custom_one_with_its_own(): void
    {
        $this->customPriority('Critical', 12);
        $this->customPriority('Retired', 6, false);

        $before = (new TaskOptionSetService())->priorities($this->T);
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical'], array_column($before, 'name'), 'sorted: Urgent 5, High 10, Medium 20, Low 30, custom 50; the inactive one is not listed');
        $this->assertSame([null, null, null, null, 12], array_column($before, 'sla_hours'), 'no policy yet: the system levels have no hours');
        $this->assertSame(['#7E22CE', '#EB1414', '#F59F0A', '#21C45D'], array_slice(array_column($before, 'color'), 0, 4), 'High, Medium and Low keep the colours they always had');
        $this->assertSame([5, 10, 20, 30], array_slice(array_column($before, 'sort_order'), 0, 4));
        $this->assertSame([true, true, true, true, false], array_column($before, 'is_system'));

        $this->writePolicy(['urgent' => 4, 'high' => 8, 'medium' => null, 'low' => 72]);
        $after = (new TaskOptionSetService())->priorities($this->T);
        $this->assertSame([4, 8, null, 72, 12], array_column($after, 'sla_hours'));
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical', 'Retired'], array_column((new TaskOptionSetService())->priorities($this->T, false), 'name'), 'the management list shows the inactive one too');
    }

    public function test_a_custom_priority_made_before_urgent_was_a_level_is_not_listed_twice(): void
    {
        $this->customPriority('Urgent', 12);

        $names = array_column((new TaskOptionSetService())->priorities($this->T), 'name');
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low'], $names);
        $this->assertSame('Urgent', (new TaskOptionSetService())->resolvePriority($this->T, 'URGENT'));
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low'], (new TaskOptionSetService())->priorityNames($this->T));
    }

    public function test_the_legal_names_are_the_four_levels_and_the_active_custom_priorities_in_order(): void
    {
        $service = new TaskOptionSetService();
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low'], $service->priorityNames($this->T));

        $this->customPriority('Critical', 12);
        $this->customPriority('Retired', 6, false);
        $this->customPriority('Theirs', 6, true, $this->OTHER_T);
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical'], $service->priorityNames($this->T));
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low'], TaskOptionSetService::systemPriorityNames());
    }

    public function test_a_host_without_the_custom_priorities_table_still_has_the_four_names(): void
    {
        Schema::drop('task_management_priorities');

        $this->assertSame(['Urgent', 'High', 'Medium', 'Low'], (new TaskOptionSetService())->priorityNames($this->T));
    }

    public function test_the_four_levels_stay_tied_to_the_reader_that_gives_them_hours(): void
    {
        $this->assertSame(array_map('strtolower', TaskOptionSetService::systemPriorityNames()), TaskSla::LEVELS, 'one list in two places: the names the screens list and the keys the policy writes');
    }

    // ── the controllers that held a literal list ────────────────────────────────────────────────────────────────────────────────────

    public function test_my_tasks_and_the_dashboard_list_the_tenants_priorities_not_a_literal_three(): void
    {
        $this->customPriority('Critical', 12);
        $this->writePolicy();

        foreach (['task-management/my-tasks', 'task-management/workspace'] as $uri) {
            $filters = $this->api('GET', $uri, $this->admin)->assertOk()->json('data.filters');
            $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical'], $filters['priorities'], $uri);
            $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical'], array_column($filters['priority_options'], 'name'), $uri);
            $this->assertSame([4, 8, 24, null, 12], array_column($filters['priority_options'], 'sla_hours'), $uri . ': the options carry the hours the screens show');
        }
    }

    public function test_the_backlog_lists_urgent_and_accepts_it_and_a_custom_priority_and_refuses_a_made_up_one_or_an_inactive_one(): void
    {
        $this->customPriority('Critical', 12);
        $this->customPriority('Retired', 6, false);

        $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical'], $this->api('GET', 'task-management/backlog', $this->ann)->assertOk()->json('data.options.priorities'));

        $this->api('POST', 'task-management/backlog', $this->ann, ['title' => 'Urgent idea', 'priority' => 'Urgent'])->assertCreated();
        $this->api('POST', 'task-management/backlog', $this->ann, ['title' => 'Custom idea', 'priority' => 'Critical'])->assertCreated();
        $this->api('POST', 'task-management/backlog', $this->ann, ['title' => 'No priority'])->assertCreated();
        // CHANGED ON PURPOSE (Track 20, the words of the four levels): `urgent` was refused here (the rule compared the exact text); a typed word is now read as the My Tasks quick add has always
        // read it, in any capitals, and stored as its key. It is no longer in the refused list, and the next lines say what is stored.
        foreach (['Whenever', 'Retired'] as $refused) {
            $this->api('POST', 'task-management/backlog', $this->ann, ['title' => 'Refused ' . $refused, 'priority' => $refused])->assertStatus(422)->assertJsonStructure(['errors' => ['priority']]);
        }
        $this->api('POST', 'task-management/backlog', $this->ann, ['title' => 'Lower case', 'priority' => 'urgent'])->assertCreated();
        $this->assertSame('Urgent', DB::table('task_management_backlog_items')->where('title', 'Lower case')->value('priority'), 'stored as the key, with its own capitals');
        $this->assertSame(4, DB::table('task_management_backlog_items')->count());
    }

    public function test_a_project_lists_urgent_and_accepts_it_and_refuses_a_made_up_priority(): void
    {
        $this->customPriority('Critical', 12);
        $this->customPriority('Retired', 6, false);

        $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical'], $this->api('GET', 'task-management/projects/options', $this->admin)->assertOk()->json('data.priorities'));
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical'], $this->api('GET', 'task-management/projects', $this->admin)->assertOk()->json('data.filters.priorities'));

        // the rest of the form is deliberately left out: only the priority's own message is looked at
        foreach (['Urgent', 'High', 'Critical'] as $accepted) {
            $errors = $this->api('POST', 'task-management/projects', $this->admin, ['priority' => $accepted])->assertStatus(422)->json('errors') ?? [];
            $this->assertArrayNotHasKey('priority', $errors, $accepted . ' is a legal priority for a project');
        }
        foreach (['Whenever', 'Retired', 'urgent!'] as $refused) {
            $errors = $this->api('POST', 'task-management/projects', $this->admin, ['priority' => $refused])->assertStatus(422)->json('errors') ?? [];
            $this->assertArrayHasKey('priority', $errors, $refused . ' is not');
        }
    }

    // ── the reserved names ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_custom_priority_cannot_take_the_name_of_a_system_level_urgent_included(): void
    {
        foreach (['Urgent', 'urgent', ' URGENT ', 'High', 'low'] as $name) {
            $this->api('POST', 'task-management/priorities', $this->admin, ['name' => $name, 'sla_hours' => 5])->assertStatus(409)
                ->assertJsonPath('message', 'A priority with this name already exists.');
        }
        $this->assertSame(0, DB::table('task_management_priorities')->count());

        $this->api('POST', 'task-management/priorities', $this->admin, ['name' => 'Critical', 'sla_hours' => 12])->assertCreated();
        $this->api('POST', 'task-management/priorities', $this->admin, ['name' => 'critical'])->assertStatus(409);
        $this->assertSame(1, DB::table('task_management_priorities')->count());
    }

    public function test_renaming_a_custom_priority_to_urgent_is_refused_and_the_management_list_leads_with_urgent(): void
    {
        $id = (int) $this->api('POST', 'task-management/priorities', $this->admin, ['name' => 'Critical', 'sla_hours' => 12])->assertCreated()->json('data.id');

        $this->api('PUT', "task-management/priorities/{$id}", $this->admin, ['name' => 'Urgent'])->assertStatus(409);

        $this->writePolicy();
        $list = $this->api('GET', 'task-management/priorities', $this->admin)->assertOk()->json('data.priorities');
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical'], array_column($list, 'name'));
        $this->assertSame([4, 8, 24, null, 12], array_column($list, 'sla_hours'), 'the system levels show the hours Master Setup wrote');
        $this->assertSame([true, true, true, true, false], array_column($list, 'is_system'));
    }
}
