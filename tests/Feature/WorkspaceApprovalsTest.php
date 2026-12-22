<?php

namespace Tests\Feature;

use App\Services\TaskManagement\TaskExecutionApprovalWorkflow;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Approvals tab's back end (APPROVALS-CONTRACT.md, 9 Dec 2026): the department filter, `with=approvals`, `viewer.can_approve`, the signed line (`approved_by_name`), `approval.can_decide`,
 * the row and `outcome` every approval answers with, the no-op on a task that is already approved, and the bulk approve. All through the REAL routes with REAL tokens.
 *
 * Every decision is read back from the table (who, when, how many events), not only from the answer, and every count is compared with the number of rows the same request lists.
 *
 * People: Ada (admin) and Zed (a second admin) may decide; Ann (Finance, assignee), Bob (Sales), Cat (no department) are employees; Olive belongs to another organisation. Departments carry ids that
 * no user has, so a department-only task (the department's id sits in task_allocated_to) really is one.
 */
class WorkspaceApprovalsTest extends TestCase
{
    use TaskReadersWorld;

    private const FINANCE = 101;

    private const SALES = 102;

    private const ELSEWHERE = 103;

    private int $zed;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReadersWorld();
        $this->zed = $this->person('Zed', 'Second', 9652, $this->T);
        DB::table('hrms_departments')->insert([
            ['id' => self::FINANCE, 'department' => 'Finance', 'sub_institute_id' => $this->T],
            ['id' => self::SALES, 'department' => 'Sales', 'sub_institute_id' => $this->T],
            ['id' => self::ELSEWHERE, 'department' => 'Elsewhere', 'sub_institute_id' => $this->OTHER_T],
        ]);
        DB::table('tbluser')->where('id', $this->ann)->update(['department_id' => self::FINANCE]);
        DB::table('tbluser')->where('id', $this->bob)->update(['department_id' => self::SALES]);
        DB::table('tbluser')->where('id', $this->olive)->update(['department_id' => self::ELSEWHERE]);
    }

    protected function tearDown(): void
    {
        $this->tearDownReadersWorld();
        parent::tearDown();
    }

    private function list(string $query = '', ?int $as = null)
    {
        return $this->api('GET', 'workspace?' . $query, $as ?? $this->admin);
    }

    private function decide(int $taskId, string $decision = 'approve', ?int $as = null, array $extra = [])
    {
        return $this->api('PATCH', "workspace/{$taskId}/approval", $as ?? $this->admin, ['decision' => $decision] + $extra);
    }

    /** A finished task waiting for approval (Ann's unless said otherwise). */
    private function done(array $over = []): int
    {
        return $this->task($over + ['status' => 'COMPLETED', 'task_title' => 'Ledger ' . ++$this->n]);
    }

    /** What the table holds for a task, to compare before and after a decision. */
    private function stamp(int $taskId): array
    {
        return (array) DB::table('task')->where('id', $taskId)->first(['status', 'approve_status', 'approved_by', 'approved_on', 'approve_remarks', 'updated_by', 'updated_at']);
    }

    private function approvedEvents(int $taskId): int
    {
        return DB::table('g2g_event')->where('type', 'task.approved')->where('entity_id', $taskId)->count();
    }

    /** The approval chain is a mock in these tests (it has its own); one open step, and what the engine answers. */
    private function chain(?array $current, bool $mayDecide = true, array $progress = [], int $steps = 2): void
    {
        $this->mock(TaskExecutionApprovalWorkflow::class, function ($m) use ($current, $mayDecide, $progress, $steps) {
            $m->shouldReceive('openFor')->andReturn([]);
            $m->shouldReceive('stepsFor')->andReturn($steps > 0 ? array_fill(0, $steps, ['step_order' => 1]) : []);
            $m->shouldReceive('currentStep')->andReturn($current);
            $m->shouldReceive('roleMayDecide')->andReturn($mayDecide);
            $m->shouldReceive('recordDecision')->andReturn($progress);
        });
    }

    /** @return array<string,int> */
    private function seedLedger(): array
    {
        $ids = [];
        $ids['ann_a'] = $this->done(['task_title' => 'Budget review Q4']);
        $ids['ann_b'] = $this->done(['task_title' => 'Payroll check']);
        $ids['ann_resubmitted'] = $this->done(['task_title' => 'Budget redo', 'approve_status' => 'rejected', 'approve_remarks' => 'Redo the totals']);
        $ids['ann_approved'] = $this->done(['approve_status' => 'approved', 'approved_by' => $this->admin, 'approved_on' => '2026-12-05 10:00:00']);
        $ids['ann_sent_back'] = $this->task(['status' => 'ON HOLD', 'approve_status' => 'rejected', 'approve_remarks' => 'Not yet', 'task_title' => 'Ledger sent back']);
        $ids['ann_open'] = $this->task(['status' => 'IN-PROGRESS', 'task_title' => 'Ledger still open']);
        $ids['bob_a'] = $this->done(['task_allocated_to' => $this->bob, 'task_title' => 'Budget approvals']);
        $ids['bob_approved'] = $this->done(['task_allocated_to' => $this->bob, 'approve_status' => 'approved', 'approved_by' => $this->zed, 'approved_on' => '2026-12-06 10:00:00']);
        $ids['cat_a'] = $this->done(['task_allocated_to' => $this->cat]);
        $ids['dept_only'] = $this->done(['task_allocated_to' => self::FINANCE, 'task_title' => 'Budget for the whole department']);
        $ids['olive'] = $this->done(['task_allocated_to' => $this->olive, 'sub_institute_id' => $this->OTHER_T, 'task_allocated' => $this->olive, 'created_by' => $this->olive]);
        // A task that stands for a CRM record: the people who may not see it are not told it is waiting, and it is not in their numbers.
        $ids['lead'] = $this->crmTask('lead', ['status' => 'COMPLETED', 'task_allocated_to' => $this->ann]);

        return $ids;
    }

    // ── the department filter ────────────────────────────────────────────────────

    public function test_the_department_filter_lists_the_assignees_department_and_a_department_only_task_under_its_department(): void
    {
        $ids = $this->seedLedger();

        $finance = $this->list('department_id=' . self::FINANCE);
        $sales = $this->list('department_id=' . self::SALES);

        $this->assertSame($this->sorted([$ids['ann_a'], $ids['ann_b'], $ids['ann_resubmitted'], $ids['ann_approved'], $ids['ann_sent_back'], $ids['ann_open'], $ids['lead'], $ids['dept_only']]), $this->sorted($this->ids($finance)));
        $this->assertSame($this->sorted([$ids['bob_a'], $ids['bob_approved']]), $this->sorted($this->ids($sales)));
        $this->assertNotContains((string) $ids['cat_a'], $this->ids($finance), 'an assignee with no department matches no department');
        $this->assertNotContains((string) $ids['cat_a'], $this->ids($sales));
        $this->assertContains((string) $ids['cat_a'], $this->ids($this->list()), 'and is still there with no department filter');

        $row = collect($finance->json('data.tasks'))->firstWhere('id', (string) $ids['dept_only']);
        $this->assertSame('Finance', $row['department']);
        $this->assertNull($row['assignee_id'], 'a department-only task is unassigned: it is listed under its department, never under an employee');
        foreach ([$this->ann, $this->bob, $this->cat, $this->admin] as $employee) {
            $this->assertNotContains((string) $ids['dept_only'], $this->ids($this->list("assignee_id={$employee}")), 'not under any employee of this organisation');
        }
    }

    public function test_the_department_filter_combines_with_the_employee_and_never_reaches_another_organisation(): void
    {
        $ids = $this->seedLedger();

        $this->assertSame([], $this->ids($this->list('assignee_id=' . $this->ann . '&department_id=' . self::SALES)), 'Ann is in Finance');
        $this->assertSame($this->sorted([$ids['ann_a'], $ids['ann_b'], $ids['ann_resubmitted'], $ids['ann_approved'], $ids['ann_sent_back'], $ids['ann_open'], $ids['lead']]), $this->sorted($this->ids($this->list('assignee_id=' . $this->ann . '&department_id=' . self::FINANCE))));
        $this->assertSame([], $this->ids($this->list('department_id=' . self::ELSEWHERE)), 'another organisation\'s department lists nothing here, and its task is not listed');
        $this->assertNotContains((string) $ids['olive'], $this->ids($this->list('department_id=' . self::FINANCE)));
        $this->assertSame([(string) $ids['olive']], $this->ids($this->list('department_id=' . self::ELSEWHERE, $this->olive)), 'it is listed to its own organisation');
        $this->list('department_id=abc')->assertStatus(422);
        $this->list('with=sideways')->assertStatus(422);
    }

    public function test_the_search_still_finds_by_title_and_by_the_assignees_name_through_the_shared_filter(): void
    {
        $ids = $this->seedLedger();

        $this->assertSame($this->sorted([$ids['ann_a'], $ids['ann_resubmitted'], $ids['bob_a'], $ids['dept_only']]), $this->sorted($this->ids($this->list('search=budget'))));
        $this->assertSame($this->sorted([$ids['ann_a'], $ids['ann_b'], $ids['ann_resubmitted'], $ids['ann_approved'], $ids['ann_sent_back'], $ids['ann_open'], $ids['lead']]), $this->sorted($this->ids($this->list('search=Assignee'))), 'by the person\'s name');
        $this->assertSame($this->sorted([$ids['ann_a'], $ids['ann_resubmitted']]), $this->sorted($this->ids($this->list('search=budget&assignee_id=' . $this->ann))), 'search and employee together');
    }

    // ── with=approvals ───────────────────────────────────────────────────────────

    public function test_with_approvals_counts_each_sub_tab_and_each_number_is_what_that_sub_tab_lists(): void
    {
        $this->seedLedger();
        $ann = '&assignee_id=' . $this->ann;
        $finance = '&department_id=' . self::FINANCE;

        $everyone = $this->list('with=approvals')->json('data.summary.approvals');
        $this->assertSame(['needs_review' => 7, 'approved_review' => 2, 'sent_back' => 2], $everyone, 'seven wait (one of them already sent back once), two are approved, two were sent back');

        $combos = [
            '' => [7, 2, 2],
            ltrim($ann, '&') => [4, 1, 2],
            ltrim($finance, '&') => [5, 1, 2],
            ltrim($ann . $finance, '&') => [4, 1, 2],
            'assignee_id=' . $this->bob . $finance => [0, 0, 0],
            'search=budget' => [4, 0, 1],
            'search=budget' . $finance => [3, 0, 1],
            'search=budget' . $ann . $finance => [2, 0, 1],
            'search=nothing-like-this' => [0, 0, 0],
        ];
        foreach ($combos as $filters => [$needs, $approved, $sentBack]) {
            $summary = $this->list(ltrim($filters . '&with=approvals', '&'))->json('data.summary.approvals');
            $this->assertSame(['needs_review' => $needs, 'approved_review' => $approved, 'sent_back' => $sentBack], $summary, "numbers under [{$filters}]");
            foreach (['needs_review', 'approved_review', 'sent_back'] as $quick) {
                $listed = $this->list(ltrim($filters . "&quick={$quick}", '&'));
                $this->assertSame($summary[$quick], $listed->json('data.pagination.total'), "{$quick} under [{$filters}] equals what that sub-tab lists");
                $this->assertCount(min($summary[$quick], 50), $listed->json('data.tasks'));
            }
        }
    }

    public function test_the_numbers_are_the_viewers_own_and_leave_out_the_sub_tab_and_the_page(): void
    {
        $ids = $this->seedLedger();

        // Bob may not see the lead's task (it carries a record's text): not listed, not counted.
        $asBob = $this->list('with=approvals', $this->bob);
        $this->assertSame(6, $asBob->json('data.summary.approvals.needs_review'));
        $this->assertSame($asBob->json('data.summary.approvals.needs_review'), $this->list('quick=needs_review', $this->bob)->json('data.pagination.total'));
        $this->assertNotContains((string) $ids['lead'], $this->ids($this->list('quick=needs_review', $this->bob)));

        // A sub-tab and a page do not change the three numbers.
        $plain = $this->list('with=approvals')->json('data.summary.approvals');
        $this->assertSame($plain, $this->list('with=approvals&quick=sent_back')->json('data.summary.approvals'));
        $this->assertSame($plain, $this->list('with=approvals&quick=approved_review&per_page=1&page=3')->json('data.summary.approvals'));
    }

    public function test_without_with_approvals_nothing_new_is_computed_and_the_summary_is_unchanged(): void
    {
        $this->seedLedger();

        $summary = $this->list()->json('data.summary');

        $this->assertArrayNotHasKey('approvals', $summary);
        $this->assertSame(7, $summary['pending_review']);
        $this->assertSame(2, $summary['quick']['approved_review']);
        $this->assertSame(2, $summary['quick']['sent_back']);
        $this->assertArrayNotHasKey('approvals', $this->list('with=')->json('data.summary'), 'an empty value asks for nothing');
    }

    // ── what a row and the viewer carry ──────────────────────────────────────────

    public function test_every_list_answer_says_whether_the_viewer_may_approve(): void
    {
        $this->task();

        foreach ([[$this->admin, true], [$this->zed, true], [$this->ann, false], [$this->bob, false], [$this->cat, false]] as [$viewer, $may]) {
            $this->assertSame($may, $this->list('', $viewer)->json('data.viewer.can_approve'), "viewer {$viewer}");
            $this->assertSame($may, $this->list('quick=needs_review&with=approvals', $viewer)->json('data.viewer.can_approve'));
        }
    }

    public function test_a_decided_row_carries_who_decided_it_and_the_time_as_stored(): void
    {
        $ids = $this->seedLedger();
        $rows = collect($this->list('per_page=100')->json('data.tasks'))->keyBy('id');

        $approved = $rows[(string) $ids['ann_approved']];
        $this->assertSame((string) $this->admin, $approved['approved_by']);
        $this->assertSame('Ada Admin', $approved['approved_by_name']);
        $this->assertSame('2026-12-05 10:00:00', $approved['approved_on'], 'the time stays raw');
        $this->assertSame('Zed Second', $rows[(string) $ids['bob_approved']]['approved_by_name']);

        $waiting = $rows[(string) $ids['ann_a']];
        $this->assertNull($waiting['approved_by']);
        $this->assertNull($waiting['approved_by_name']);
        $this->assertNull($waiting['approved_on']);
        $this->assertNull($waiting['approval'], 'no chain, so no approval block, and so no can_decide');
    }

    public function test_an_approver_from_another_organisation_is_never_named(): void
    {
        $task = $this->done(['approve_status' => 'approved', 'approved_by' => $this->olive, 'approved_on' => '2026-12-05 10:00:00']);

        $row = collect($this->list()->json('data.tasks'))->firstWhere('id', (string) $task);

        $this->assertSame((string) $this->olive, $row['approved_by']);
        $this->assertNull($row['approved_by_name'], 'a person of this organisation or nobody');
    }

    public function test_a_row_says_whether_this_viewer_may_decide_the_open_step_and_only_while_one_is_open(): void
    {
        $waiting = $this->done();
        $step = ['step_order' => 2, 'step_name' => 'Finance head', 'approver_role' => 'finance_head'];

        $this->chain($step, true);
        $mine = collect($this->list()->json('data.tasks'))->firstWhere('id', (string) $waiting)['approval'];
        $this->assertSame(['pending' => true, 'step_name' => 'Finance head', 'approver_role' => 'finance_head', 'step' => 2, 'of' => 2, 'can_decide' => true], $mine);

        $this->chain($step, false);
        $this->assertFalse(collect($this->list()->json('data.tasks'))->firstWhere('id', (string) $waiting)['approval']['can_decide'], 'a step the viewer cannot decide');
        $this->assertFalse($this->api('GET', "workspace/{$waiting}", $this->admin)->json('data.approval.can_decide'), 'the drawer reads the same answer');

        $this->chain(null, true);   // the chain reached its decision: steps exist, none is open
        $closed = collect($this->list()->json('data.tasks'))->firstWhere('id', (string) $waiting)['approval'];
        $this->assertFalse($closed['pending']);
        $this->assertArrayNotHasKey('can_decide', $closed);
    }

    // ── approving and sending back: the answer carries the row ───────────────────

    public function test_approving_answers_with_the_outcome_and_the_row_as_it_now_stands(): void
    {
        $task = $this->done(['task_title' => 'Ledger one']);

        $response = $this->decide($task, 'approve', $this->admin, ['remarks' => 'Good work']);

        $response->assertOk();
        $this->assertSame(1, $response->json('status'));
        $this->assertSame('Task approved.', $response->json('message'));
        $this->assertSame('approved', $response->json('data.outcome'));
        $row = $response->json('data.task');
        $this->assertSame((string) $task, $row['id']);
        $this->assertSame('COMPLETED', $row['status']);
        $this->assertTrue($row['approved']);
        $this->assertSame('approved', $row['approve_status']);
        $this->assertSame((string) $this->admin, $row['approved_by']);
        $this->assertSame('Ada Admin', $row['approved_by_name']);
        $this->assertSame('Ann Assignee', $row['assignee']);
        $this->assertSame('Finance', $row['department'], 'the same list-row shape');
        $this->assertArrayHasKey('source', $row, 'the same shape as a list row, source included');
        $this->assertSame('approved', DB::table('task')->where('id', $task)->value('approve_status'));
        $this->assertSame($this->admin, (int) DB::table('task')->where('id', $task)->value('approved_by'));
        $this->assertSame(1, $this->approvedEvents($task));
    }

    public function test_sending_back_answers_with_the_outcome_and_the_row_on_hold(): void
    {
        $task = $this->done();

        $response = $this->decide($task, 'reject', $this->admin, ['remarks' => 'Redo the totals']);

        $response->assertOk();
        $this->assertSame('Task sent back for rework.', $response->json('message'));
        $this->assertSame('sent_back', $response->json('data.outcome'));
        $this->assertSame('ON HOLD', $response->json('data.task.status'));
        $this->assertSame('rejected', $response->json('data.task.approve_status'));
        $this->assertSame('Redo the totals', $response->json('data.task.approve_remarks'));
        $this->assertFalse($response->json('data.task.approved'));
        $this->assertSame('ON HOLD', DB::table('task')->where('id', $task)->value('status'));
    }

    public function test_every_refusal_keeps_its_code_and_its_words(): void
    {
        $open = $this->task(['status' => 'IN-PROGRESS']);
        $foreign = $this->done(['sub_institute_id' => $this->OTHER_T, 'task_allocated_to' => $this->olive]);

        $notCompleted = $this->decide($open);
        $notCompleted->assertStatus(422);
        $this->assertSame(['status' => 0, 'message' => 'Only completed tasks can be reviewed.'], $notCompleted->json());
        $this->assertSame(0, $this->approvedEvents($open));

        $missing = $this->decide(999999);
        $missing->assertStatus(404);
        $this->assertSame(['status' => 0, 'message' => 'Task not found.'], $missing->json());
        $this->decide($foreign)->assertStatus(404);
        $this->assertNull(DB::table('task')->where('id', $foreign)->value('approve_status'));

        $this->decide($this->done(), 'maybe')->assertStatus(422);
        $mine = $this->done();
        $this->api('PATCH', "workspace/{$mine}/approval", $this->ann, ['decision' => 'approve'])->assertStatus(403);
        $this->assertNull(DB::table('task')->where('id', $mine)->value('approve_status'), 'an employee is stopped at the route');
    }

    public function test_a_step_that_is_not_the_last_is_recorded_and_the_row_stays_pending(): void
    {
        $task = $this->done();
        $before = $this->stamp($task);
        $this->chain(['step_order' => 1, 'step_name' => 'Team lead', 'approver_role' => 'administrator'], true, ['final' => false, 'step' => 1, 'of' => 2, 'next' => 'the director']);

        $response = $this->decide($task);

        $response->assertOk();
        $this->assertSame('Step 1 of 2 decided. Now awaiting the director.', $response->json('message'));
        $this->assertSame('step_recorded', $response->json('data.outcome'));
        $row = $response->json('data.task');
        $this->assertSame((string) $task, $row['id']);
        $this->assertFalse($row['approved']);
        $this->assertNull($row['approve_status'], 'still waiting');
        $this->assertTrue($row['approval']['pending']);
        $this->assertTrue($row['approval']['can_decide']);
        $this->assertSame($before, $this->stamp($task), 'the task row itself is not touched by a step');
        $this->assertSame(0, $this->approvedEvents($task));
    }

    public function test_the_last_step_approves_and_a_person_who_may_not_decide_the_step_is_refused(): void
    {
        $step = ['step_order' => 2, 'step_name' => 'Director', 'approver_role' => 'director'];
        $last = $this->done();
        $this->chain($step, true, ['final' => true, 'step' => 2, 'of' => 2, 'next' => null]);

        $this->decide($last)->assertOk()->assertJsonPath('data.outcome', 'approved');
        $this->assertSame('approved', DB::table('task')->where('id', $last)->value('approve_status'));

        $refused = $this->done();
        $before = $this->stamp($refused);
        $this->chain($step, false);
        $answer = $this->decide($refused);
        $answer->assertStatus(403);
        $this->assertSame(['status' => 0, 'message' => 'You are not the approver for this step.'], $answer->json());
        $this->assertSame($before, $this->stamp($refused));

        $raced = $this->done();
        $this->chain($step, true, ['conflict' => true]);
        $conflict = $this->decide($raced);
        $conflict->assertStatus(409);
        $this->assertSame('Somebody else just decided this step. Refresh and try again.', $conflict->json('message'));
    }

    // ── already approved: a second approval writes nothing ───────────────────────

    public function test_approving_a_task_that_is_already_approved_writes_nothing_and_says_so(): void
    {
        $task = $this->done();
        $this->decide($task, 'approve', $this->admin)->assertOk();
        $first = $this->stamp($task);
        $events = $this->approvedEvents($task);
        Carbon::setTestNow('2026-12-08 11:30:00');

        $second = $this->decide($task, 'approve', $this->zed, ['remarks' => 'Me too']);

        $second->assertOk();
        $this->assertSame(1, $second->json('status'));
        $this->assertSame('already_approved', $second->json('data.outcome'));
        $this->assertSame((string) $task, $second->json('data.task.id'));
        $this->assertSame('Ada Admin', $second->json('data.task.approved_by_name'), 'the first approver stays the signature');
        $this->assertSame($first, $this->stamp($task), 'approver, time, remarks and updated_at are all as the first approval left them');
        $this->assertSame($events, $this->approvedEvents($task), 'no second event');
    }

    public function test_sending_back_a_task_that_is_already_approved_still_works(): void
    {
        $task = $this->done(['approve_status' => 'approved', 'approved_by' => $this->admin, 'approved_on' => '2026-12-05 10:00:00']);

        $response = $this->decide($task, 'reject', $this->zed, ['remarks' => 'On reflection, no']);

        $response->assertOk();
        $this->assertSame('sent_back', $response->json('data.outcome'));
        $row = DB::table('task')->where('id', $task)->first();
        $this->assertSame('rejected', $row->approve_status);
        $this->assertSame('ON HOLD', $row->status);
        $this->assertSame($this->zed, (int) $row->approved_by);
    }

    public function test_an_open_chain_step_is_decided_even_when_the_task_row_already_says_approved(): void
    {
        $task = $this->done(['approve_status' => 'approved', 'approved_by' => $this->admin]);
        $this->chain(['step_order' => 1, 'step_name' => 'Re-check', 'approver_role' => 'administrator'], true, ['final' => false, 'step' => 1, 'of' => 2, 'next' => 'the director']);

        $response = $this->decide($task);

        $response->assertOk();
        $this->assertSame('step_recorded', $response->json('data.outcome'), 'the no-op never hides a step that is open');
    }

    // ── bulk approve ─────────────────────────────────────────────────────────────

    private function bulk(array $ids, ?int $as = null, array $extra = [])
    {
        return $this->api('POST', 'workspace/bulk/approve', $as ?? $this->admin, ['task_ids' => $ids] + $extra);
    }

    public function test_an_employee_cannot_bulk_approve_and_nothing_is_written(): void
    {
        $task = $this->done();

        $response = $this->bulk([$task], $this->ann);

        $response->assertStatus(403);
        $this->assertNull(DB::table('task')->where('id', $task)->value('approve_status'));
        $this->bulk([$task], $this->cat)->assertStatus(403);
        $this->assertSame(0, $this->approvedEvents($task));
    }

    public function test_a_bulk_approve_answers_every_row_by_itself_and_one_failure_stops_nobody(): void
    {
        $fine = $this->done();
        $again = $this->done(['approve_status' => 'approved', 'approved_by' => $this->zed, 'approved_on' => '2026-12-05 10:00:00']);
        $notDone = $this->task(['status' => 'IN-PROGRESS']);
        $foreign = $this->done(['sub_institute_id' => $this->OTHER_T, 'task_allocated_to' => $this->olive]);
        $chained = $this->done();
        $last = $this->done(['task_title' => 'Ledger last']);
        $beforeAgain = $this->stamp($again);

        $this->mock(TaskExecutionApprovalWorkflow::class, function ($m) use ($chained) {
            $m->shouldReceive('openFor')->andReturn([]);
            $m->shouldReceive('stepsFor')->andReturn([]);
            $m->shouldReceive('currentStep')->andReturnUsing(fn ($id) => (int) $id === $chained ? ['step_order' => 1, 'step_name' => 'Director', 'approver_role' => 'director'] : null);
            $m->shouldReceive('roleMayDecide')->andReturn(false);
        });

        $response = $this->bulk([$fine, $again, $notDone, $foreign, $chained, 999999, $fine, (string) $last]);

        $response->assertOk();
        $this->assertSame(1, $response->json('status'));
        $results = collect($response->json('data.results'))->keyBy('task_id');
        $this->assertCount(7, $results, 'the id sent twice is decided once');
        $this->assertSame(7, count($response->json('data.results')));

        $this->assertSame(['ok' => true, 'outcome' => 'approved', 'reason' => null], collect($results[(string) $fine])->only(['ok', 'outcome', 'reason'])->all());
        $this->assertSame('approved', $results[(string) $fine]['task']['approve_status']);
        $this->assertSame('Ada Admin', $results[(string) $fine]['task']['approved_by_name']);
        $this->assertSame(['ok' => true, 'outcome' => 'already_approved', 'reason' => null], collect($results[(string) $again])->only(['ok', 'outcome', 'reason'])->all());
        $this->assertSame('Zed Second', $results[(string) $again]['task']['approved_by_name']);
        $this->assertSame(['ok' => true, 'outcome' => 'approved', 'reason' => null], collect($results[(string) $last])->only(['ok', 'outcome', 'reason'])->all(), 'a string id is read as a number');

        $this->assertSame(['ok' => false, 'outcome' => 'failed', 'reason' => 'Only completed tasks can be reviewed.'], collect($results[(string) $notDone])->only(['ok', 'outcome', 'reason'])->all());
        $this->assertSame(['ok' => false, 'outcome' => 'failed', 'reason' => 'Task not found.'], collect($results[(string) $foreign])->only(['ok', 'outcome', 'reason'])->all(), 'another organisation\'s id');
        $this->assertSame(['ok' => false, 'outcome' => 'failed', 'reason' => 'Task not found.'], collect($results['999999'])->only(['ok', 'outcome', 'reason'])->all());
        $this->assertSame(['ok' => false, 'outcome' => 'failed', 'reason' => 'You are not the approver for this step.'], collect($results[(string) $chained])->only(['ok', 'outcome', 'reason'])->all());
        $this->assertArrayNotHasKey('task', $results[(string) $notDone]);

        $this->assertSame(['succeeded' => 3, 'failed' => 4], $response->json('data.summary'));

        // What the table holds: only the three that could be decided changed, and the second approval of one wrote nothing.
        $this->assertSame($this->admin, (int) DB::table('task')->where('id', $fine)->value('approved_by'));
        $this->assertSame($this->admin, (int) DB::table('task')->where('id', $last)->value('approved_by'));
        $this->assertSame($beforeAgain, $this->stamp($again));
        $this->assertNull(DB::table('task')->where('id', $foreign)->value('approve_status'));
        $this->assertNull(DB::table('task')->where('id', $chained)->value('approve_status'));
        $this->assertNull(DB::table('task')->where('id', $notDone)->value('approve_status'));
        $this->assertSame(1, $this->approvedEvents($fine));
        $this->assertSame(0, $this->approvedEvents($again));
    }

    public function test_a_bulk_approve_records_a_step_and_leaves_the_row_waiting(): void
    {
        $task = $this->done();
        $before = $this->stamp($task);
        $this->chain(['step_order' => 1, 'step_name' => 'Team lead', 'approver_role' => 'administrator'], true, ['final' => false, 'step' => 1, 'of' => 2, 'next' => 'the director']);

        $response = $this->bulk([$task]);

        $response->assertOk();
        $this->assertSame('step_recorded', $response->json('data.results.0.outcome'));
        $this->assertTrue($response->json('data.results.0.ok'));
        $this->assertNull($response->json('data.results.0.task.approve_status'));
        $this->assertSame(['succeeded' => 1, 'failed' => 0], $response->json('data.summary'));
        $this->assertSame($before, $this->stamp($task));
    }

    public function test_a_bulk_approve_can_only_approve(): void
    {
        $task = $this->done();

        $this->bulk([$task], null, ['decision' => 'reject', 'remarks' => 'Send them all back'])->assertOk();

        $row = DB::table('task')->where('id', $task)->first();
        $this->assertSame('approved', $row->approve_status);
        $this->assertSame('COMPLETED', $row->status);
        $this->assertNull($row->approve_remarks, 'no remarks are taken in bulk');
    }

    public function test_a_bulk_approve_takes_one_to_fifty_ids(): void
    {
        $task = $this->done();

        $this->bulk(range(1, 51))->assertStatus(422);
        $this->bulk([])->assertStatus(422);
        $this->api('POST', 'workspace/bulk/approve', $this->admin, [])->assertStatus(422);
        $this->bulk(['abc'])->assertStatus(422);
        $this->bulk([0])->assertStatus(422);
        $this->assertNull(DB::table('task')->where('id', $task)->value('approve_status'));

        $fifty = $this->bulk(array_merge([$task], range(900001, 900049)));
        $fifty->assertOk();
        $this->assertSame(['succeeded' => 1, 'failed' => 49], $fifty->json('data.summary'));
        $this->assertSame(50, count($fifty->json('data.results')));
        $this->assertSame('approved', DB::table('task')->where('id', $task)->value('approve_status'));
    }
}
