<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Models\auth\tbluserModel;
use App\Services\Events\EventRecorder;
use App\Services\TaskManagement\DutyLinks;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsRolePermissionsWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * TASKS AND THE JOB-ROLE DUTIES THEY ARE INSTANCES OF (S1, 30 Dec 2026, item B): suggestions while a task is made, the "Duty links" list for a manager, and the two things a person can say to it: yes (one
 * task, one duty, one audit entry) and no. The requests go through the real routes and middleware; the audit store is the real one.
 *
 * Organisation 9701 (the people of BuildsRolePermissionsWorld): a1 administrator, h1 HR manager, e1 and e2 plain employees, and rm, a reporting manager whose one report is e1. Two roles with duties:
 * Teacher (e1 holds it through `allocated_standards`) and Accountant (e2). Organisation 9702 has a person, a task and a duty of its own.
 *
 * What is proved: a suggestion comes from the assignee's own roles and nobody else's; the list and the suggestions write NOTHING; a link needs a person's POST and writes +1 link and +1 audit entry, a second
 * approval writes +0; a plain employee, a manager of somebody else and another organisation each get a refusal and the task stays as it was; a skip changes nothing but the audit log and takes the task off the list.
 */
class DutyLinksTest extends TestCase
{
    use BuildsRolePermissionsWorld;
    use CreatesEventStore;

    /** @var array<string,string> */
    private array $tokens = [];

    /** @var array<int,array<string,mixed>> */
    private array $events = [];

    private const TEACHER = 501;

    private const ACCOUNTANT = 502;

    private const OTHER_ROLE = 591;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRolePermissionsWorld();

        // the world stubs the event recorder; this test wants the real store, to see what was written and what a skip leaves behind
        $this->app->forgetInstance(EventRecorder::class);
        $this->createEventStoreTable();
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        Schema::create('s_user_jobrole_task', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('jobrole')->nullable();
            $t->string('task')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('task', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('task_title')->nullable();
            $t->text('task_description')->nullable();
            $t->date('task_date')->nullable();
            $t->date('planned_start_date')->nullable();
            $t->string('time_start')->nullable();
            $t->string('time_end')->nullable();
            $t->string('task_type')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('task_allocated')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->text('kra')->nullable();
            $t->text('kpa')->nullable();
            $t->text('required_skills')->nullable();
            $t->string('skill_id')->nullable();
            $t->unsignedBigInteger('jobrole_task_id')->nullable();
            $t->text('observation_point')->nullable();
            $t->string('SYEAR')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        // a reporting manager, whose one report is e1
        DB::table('tbluserprofilemaster')->insert(['id' => 808, 'sub_institute_id' => self::T, 'client_id' => self::T, 'name' => 'Line manager', 'role_key' => 'reporting_manager', 'is_system' => 1, 'status' => 1, 'sort_order' => 808]);
        DB::table('tbluser')->insert(['id' => 30, 'user_name' => 'rm', 'email' => 'rm@example.test', 'password' => 'x', 'first_name' => 'Rm', 'last_name' => 'Test', 'user_profile_id' => 808, 'sub_institute_id' => self::T, 'status' => 1]);
        $this->tokens['rm'] = tbluserModel::findOrFail(30)->createToken('test')->plainTextToken;
        DB::table('tbluser')->where('id', 4)->update(['reporting_manager_id' => 30, 'allocated_standards' => (string) self::TEACHER]);
        DB::table('tbluser')->where('id', 5)->update(['allocated_standards' => (string) self::ACCOUNTANT]);

        foreach ([[self::TEACHER, self::T, 'Teacher'], [self::ACCOUNTANT, self::T, 'Accountant'], [self::OTHER_ROLE, self::OTHER, 'Teacher']] as [$id, $tenant, $name]) {
            DB::table('s_user_jobrole')->insert(['id' => $id, 'jobrole' => $name, 'sub_institute_id' => $tenant]);
        }
        foreach ([
            [701, 'Teacher', 'Prepare lesson plans for the week', self::TEACHER, self::T],
            [702, 'Teacher', 'Mark student answer sheets', self::TEACHER, self::T],
            [703, 'Accountant', 'Reconcile the bank statement every month', self::ACCOUNTANT, self::T],
            [704, 'Accountant', 'Collect fee payments at the counter', self::ACCOUNTANT, self::T],
            [791, 'Teacher', 'Prepare lesson plans for the week', self::OTHER_ROLE, self::OTHER],
        ] as [$id, $role, $text, $roleId, $tenant]) {
            DB::table('s_user_jobrole_task')->insert(['id' => $id, 'jobrole' => $role, 'task' => $text, 'jobrole_id' => $roleId, 'sub_institute_id' => $tenant]);
        }

        // tasks of organisation 9701: 100 and 101 are e1's and look like a duty of a Teacher; 102 is e2's and looks like an Accountant's; 103 looks like nothing; 104 has a duty; 106 is deleted
        foreach ([
            [100, 'Prepare the lesson plans for next week', 4, null, null],
            [101, 'Mark the answer sheets of class 7', 4, null, null],
            [102, 'Reconcile the bank statement for December', 5, null, null],
            [103, 'Organise the annual picnic', 4, null, null],
            [104, 'Mark the answer sheets of class 8', 4, 702, null],
            [106, 'Prepare the lesson plans for next month', 4, null, '2026-12-01 10:00:00'],
            [200, 'Prepare the lesson plans for next week', 12, null, null],   // organisation 9702
        ] as [$id, $title, $to, $duty, $deleted]) {
            DB::table('task')->insert([
                'id' => $id, 'task_title' => $title, 'task_allocated_to' => $to, 'task_allocated' => 1, 'jobrole_task_id' => $duty, 'status' => 'PENDING', 'task_date' => '2026-12-20',
                'sub_institute_id' => $id === 200 ? self::OTHER : self::T, 'SYEAR' => '2026', 'created_by' => 1, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => $deleted,
            ]);
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────────────

    /** @return array<int, ?int> every task's duty, by id: what "nothing was written" is compared with */
    private function duties(): array
    {
        return DB::table('task')->orderBy('id')->pluck('jobrole_task_id', 'id')->map(fn ($v) => $v === null ? null : (int) $v)->all();
    }

    private function entries(string $type): int
    {
        return DB::table('g2g_event')->where('type', $type)->count();
    }

    private function proposalsOf(string $who): array
    {
        return collect($this->asPerson($who, 'GET', '/api/task-management/duty-link-proposals')->assertOk()->json('data'))->keyBy('task_id')->sortKeys()->all();
    }

    private function approve(string $who, array $items): \Illuminate\Testing\TestResponse
    {
        return $this->asPerson($who, 'POST', '/api/task-management/duty-link-proposals/approve', ['items' => $items]);
    }

    // ── suggestions (reads only) ──────────────────────────────────────────────────

    public function test_a_suggestion_comes_from_the_assignees_own_role_and_nothing_is_written(): void
    {
        $before = $this->duties();

        $teacher = $this->asPerson('e1', 'GET', '/api/task-management/duty-suggestions', ['title' => 'Prepare the lesson plans for next week', 'assignee_id' => 4])->assertOk()->json('data');
        $this->assertSame(701, $teacher[0]['id'], 'the duty of the Teacher role looks like it');
        $this->assertSame('Teacher', $teacher[0]['jobrole']);
        $this->assertLessThanOrEqual(DutyLinks::LIMIT, count($teacher));
        $this->assertGreaterThanOrEqual(DutyLinks::SUGGEST_THRESHOLD, $teacher[0]['score']);

        // the same sentence for an Accountant finds no duty of a Teacher
        $accountant = $this->asPerson('e1', 'GET', '/api/task-management/duty-suggestions', ['title' => 'Prepare the lesson plans for next week', 'assignee_id' => 5])->assertOk()->json('data');
        $this->assertNotContains(701, array_column($accountant, 'id'));

        $this->assertSame($before, $this->duties(), 'a suggestion links nothing');
        $this->assertSame(0, $this->entries('task.duty_linked'));
    }

    public function test_suggestions_need_a_login_a_person_of_the_organisation_and_a_title(): void
    {
        $this->getJson('/api/task-management/duty-suggestions?title=Prepare+lesson+plans&assignee_id=4')->assertStatus(401);
        $this->asPerson('e1', 'GET', '/api/task-management/duty-suggestions', ['title' => 'Prepare lesson plans for the week', 'assignee_id' => 12])->assertStatus(404);
        $this->assertSame([], $this->asPerson('e1', 'GET', '/api/task-management/duty-suggestions', ['title' => '   ', 'assignee_id' => 4])->assertOk()->json('data'), 'still typing');
        $this->assertSame([], $this->asPerson('e1', 'GET', '/api/task-management/duty-suggestions', ['title' => 'Organise the annual picnic', 'assignee_id' => 4])->assertOk()->json('data'), 'nothing looks like it: nothing is proposed');
    }

    // ── the list a manager goes through ──────────────────────────────────────────

    public function test_the_list_holds_the_tasks_with_no_duty_that_look_like_one_and_writes_nothing(): void
    {
        $before = $this->duties();

        $list = $this->proposalsOf('h1');

        $this->assertSame([100, 101, 102], array_keys($list), 'a linked task, a deleted one, one that looks like nothing and another organisation\'s are not on it');
        $this->assertSame(701, $list[100]['duty_id']);
        $this->assertSame(702, $list[101]['duty_id']);
        $this->assertSame(703, $list[102]['duty_id']);
        $this->assertSame('Teacher', $list[100]['jobrole']);
        $this->assertSame('E1 Tester', $list[100]['assignee']);
        $this->assertSame($before, $this->duties(), 'looking at the list links nothing');
        $this->assertSame(0, $this->entries('task.duty_linked'));
    }

    public function test_a_line_manager_sees_only_their_own_team_and_an_employee_sees_nothing_at_all(): void
    {
        $this->assertSame([100, 101], array_keys($this->proposalsOf('rm')), 'the manager\'s one report is e1');

        $this->asPerson('e1', 'GET', '/api/task-management/duty-link-proposals')->assertStatus(403)->assertJsonPath('message', 'Duty links are for managers and HR.');
        $this->asPerson('e2', 'POST', '/api/task-management/duty-link-proposals/approve', ['items' => [['task_id' => 100, 'duty_id' => 701]]])->assertStatus(403);
        $this->flushHeaders();   // the helper's headers stay on the test client
        $this->getJson('/api/task-management/duty-link-proposals')->assertStatus(401);
    }

    // ── a person says yes ────────────────────────────────────────────────────────

    public function test_an_approval_writes_one_link_and_one_audit_entry_and_a_second_approval_writes_nothing(): void
    {
        $before = $this->duties();

        $this->approve('h1', [['task_id' => 100, 'duty_id' => 701]])->assertOk()->assertJsonPath('data.0.status', 'linked');

        $after = $this->duties();
        $this->assertSame(701, $after[100]);
        $this->assertSame([100], array_keys(array_diff_assoc($after, $before)), 'exactly one task changed');
        $this->assertSame(1, $this->entries('task.duty_linked'), '+1 audit entry');
        $entry = DB::table('g2g_event')->where('type', 'task.duty_linked')->first();
        $this->assertSame(100, (int) $entry->entity_id);
        $this->assertSame(2, (int) $entry->actor_id, 'who said yes comes from the token');

        // again, and then with another duty: nothing moves
        $this->approve('h1', [['task_id' => 100, 'duty_id' => 701]])->assertOk()->assertJsonPath('data.0.status', 'already');
        $this->approve('h1', [['task_id' => 100, 'duty_id' => 702]])->assertOk()->assertJsonPath('data.0.status', 'already');
        $this->assertSame(701, $this->duties()[100], 'the first yes is not overwritten');
        $this->assertSame(1, $this->entries('task.duty_linked'), '+0');

        $this->assertArrayNotHasKey(100, $this->proposalsOf('h1'), 'a linked task leaves the list');
    }

    public function test_a_duty_of_another_organisation_a_task_of_another_organisation_and_a_task_of_somebody_else_are_refused(): void
    {
        $before = $this->duties();

        $this->approve('h1', [['task_id' => 100, 'duty_id' => 791]])->assertStatus(422)->assertJsonPath('message', 'That duty is not on your organisation\'s list.');
        $this->approve('h1', [['task_id' => 200, 'duty_id' => 701]])->assertStatus(404);
        $this->approve('h1', [['task_id' => 106, 'duty_id' => 701]])->assertStatus(404);   // deleted
        $this->approve('rm', [['task_id' => 102, 'duty_id' => 703]])->assertStatus(403)->assertJsonPath('message', 'That task belongs to somebody you do not manage.');
        $this->approve('e1', [['task_id' => 100, 'duty_id' => 701]])->assertStatus(403);

        $this->assertSame($before, $this->duties(), 'no refusal wrote anything');
        $this->assertSame(0, $this->entries('task.duty_linked'));
    }

    public function test_a_line_manager_may_approve_for_their_own_team_and_a_batch_answers_for_each_task(): void
    {
        $this->approve('rm', [['task_id' => 101, 'duty_id' => 702]])->assertOk()->assertJsonPath('data.0.status', 'linked');

        $batch = $this->approve('h1', [['task_id' => 100, 'duty_id' => 701], ['task_id' => 102, 'duty_id' => 703], ['task_id' => 200, 'duty_id' => 701]])->assertOk()->json('data');
        $this->assertSame(['linked', 'linked', 'not_found'], array_column($batch, 'status'), 'a batch is a 200 with an answer for each');
        $this->assertSame([100 => 701, 101 => 702, 102 => 703], array_intersect_key($this->duties(), [100 => 1, 101 => 1, 102 => 1]));
        $this->assertSame(3, $this->entries('task.duty_linked'));

        $this->asPerson('h1', 'POST', '/api/task-management/duty-link-proposals/approve', ['items' => []])->assertStatus(422);
    }

    // ── a person says no ─────────────────────────────────────────────────────────

    public function test_a_skip_changes_nothing_but_the_audit_log_and_takes_the_task_off_the_list(): void
    {
        $before = $this->duties();

        $this->asPerson('h1', 'POST', '/api/task-management/duty-link-proposals/skip', ['items' => [['task_id' => 101]]])->assertOk()->assertJsonPath('data.0.status', 'skipped');

        $this->assertSame($before, $this->duties());
        $this->assertSame(1, $this->entries('task.duty_link_skipped'));
        $this->assertSame([100, 102], array_keys($this->proposalsOf('h1')), 'the skipped task is not offered again');
        $this->asPerson('e1', 'POST', '/api/task-management/duty-link-proposals/skip', ['items' => [['task_id' => 100]]])->assertStatus(403);
        $this->asPerson('rm', 'POST', '/api/task-management/duty-link-proposals/skip', ['items' => [['task_id' => 102]]])->assertStatus(403);
    }

    // ── the Edit Task form ───────────────────────────────────────────────────────

    private function editTask(array $more = []): \Illuminate\Testing\TestResponse
    {
        // the form is a full replace of the other fields: it sends them all, and `jobrole_task_id` only when somebody changed the duty
        return $this->asPerson('a1', 'PUT', '/api/task-management/legacy-tasks/104', $more + ['title' => 'Mark the answer sheets of class 8', 'assignee_id' => 4, 'owner_id' => 1, 'priority' => 'Medium', 'syear' => '2026']);
    }

    public function test_saving_the_edit_form_leaves_the_duty_alone_unless_the_duty_is_sent(): void
    {
        $this->editTask(['title' => 'Mark the answer sheets of class 8 again'])->assertOk();

        $this->assertSame(702, $this->duties()[104], 'the form never sends the key, so the link stays');
        $this->assertSame(0, $this->entries('task.duty_linked') + $this->entries('task.duty_unlinked'));
    }

    public function test_the_duty_can_be_changed_and_removed_from_the_edit_form_and_each_change_is_audited(): void
    {
        $this->editTask(['jobrole_task_id' => 701])->assertOk();
        $this->assertSame(701, $this->duties()[104]);
        $this->assertSame(1, $this->entries('task.duty_linked'));

        $this->editTask(['jobrole_task_id' => 701])->assertOk();   // the same duty again: no change, no entry
        $this->assertSame(1, $this->entries('task.duty_linked'));

        $this->editTask(['jobrole_task_id' => null])->assertOk();
        $this->assertNull($this->duties()[104]);
        $this->assertSame(1, $this->entries('task.duty_unlinked'));
    }

    public function test_a_duty_of_another_organisation_is_refused_by_the_edit_form_and_the_task_is_not_saved(): void
    {
        $this->editTask(['jobrole_task_id' => 791, 'title' => 'A different title'])->assertStatus(422)->assertJsonPath('message', "That duty is not on your organisation's list.");

        $this->assertSame(702, $this->duties()[104]);
        $this->assertSame('Mark the answer sheets of class 8', DB::table('task')->where('id', 104)->value('task_title'), 'nothing of the form was saved either');
    }

    // ── the dry-run command ──────────────────────────────────────────────────────

    public function test_the_command_only_counts_and_never_writes(): void
    {
        $before = $this->duties();
        $csv = tempnam(sys_get_temp_dir(), 'duty');

        $this->assertSame(0, Artisan::call('tasks:duty-link-proposals', ['--org' => self::T, '--csv' => $csv]));
        $out = Artisan::output();

        $this->assertStringContainsString('3 with a proposal', $out);
        $this->assertStringContainsString('Nothing was written', $out);
        $this->assertSame(['task_id,assignee_id,duty_id,score'], array_slice(file($csv, FILE_IGNORE_NEW_LINES), 0, 1));
        $this->assertCount(4, file($csv, FILE_IGNORE_NEW_LINES), 'a header and the three proposals: ids and scores only');
        $this->assertStringNotContainsString('lesson', (string) file_get_contents($csv), 'no text of a task or a duty in the file');
        $this->assertSame($before, $this->duties());
        $this->assertSame(0, $this->entries('task.duty_linked'));
        $this->assertSame(1, Artisan::call('tasks:duty-link-proposals'), 'an organisation is required');
        @unlink($csv);
    }
}
