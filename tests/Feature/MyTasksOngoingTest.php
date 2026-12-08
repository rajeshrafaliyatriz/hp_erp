<?php

namespace Tests\Feature;

use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * My Tasks and the organization owner's ONGOING responsibility (Docs/task-integration/CONTRACT.md C9, C10.1-C10.3, C10.8; audit AU1 A01-A04, AU3 D1 and D2).
 *
 * What must hold, through the real routes with real tokens:
 *  - `group=ongoing` lists my open responsibilities and nobody else's; `all` still lists them, last; `today`, `due_today`, `upcoming` and `recent` never do, not even when a start date
 *    is set by mistake; `subordinates` is untouched;
 *  - the four tiles leave them out and a fifth number, `ongoing`, counts them; a tile and the list it opens agree (`due_today` leaves out the finished, `IN-PROGRESS` means the three
 *    spellings, `completed_since` is the "finished this month" list);
 *  - every row and the detail carry `source` with its `kind`; `can` says an ongoing task cannot be completed, dated or extended, and every task has the two new keys;
 *  - completing an ongoing task answers 422 with the sentence and writes NOTHING (not the status, not the remark, not an event); putting it on hold is still allowed;
 *  - with linked tasks switched off every reader behaves exactly as it did.
 */
class MyTasksOngoingTest extends TestCase
{
    use TaskReadersWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReadersWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownReadersWorld();
        parent::tearDown();
    }

    private function list(string $query, ?int $as = null)
    {
        return $this->api('GET', 'my-tasks?' . $query, $as ?? $this->ann);
    }

    // ── the ongoing group ────────────────────────────────────────────────────────

    public function test_the_ongoing_group_lists_my_open_responsibilities_and_nobody_elses(): void
    {
        $mine = $this->ongoingTask();
        $myEnded = $this->ongoingTask(['status' => 'COMPLETED']);
        $bobs = $this->ongoingTask(['task_allocated_to' => $this->bob]);
        $action = $this->crmTask('lead');
        $plain = $this->task();

        $response = $this->list('group=ongoing');

        $response->assertOk();
        $this->assertSame([(string) $mine], $this->ids($response), 'mine, open, of the ongoing kind: not an ended one, not Bob\'s, not an action, not a plain task');
        $this->assertSame('ongoing', $response->json('data.tasks.0.source.kind'));
    }

    public function test_all_still_lists_them_after_the_dated_work(): void
    {
        $ongoing = $this->ongoingTask();
        $dated = $this->task(['task_date' => '2026-12-20']);
        $earlier = $this->task(['task_date' => '2026-12-09']);

        $ids = $this->ids($this->list('group=all'));

        $this->assertSame([(string) $earlier, (string) $dated, (string) $ongoing], $ids, 'All adds up, and an undated row sorts last as it always did');
    }

    public function test_today_due_today_upcoming_and_recent_never_include_one_even_with_a_start_date(): void
    {
        // A start date should never exist on one; if a screen writes one by mistake it must not turn the responsibility into a task for a day.
        $ongoing = $this->ongoingTask(['planned_start_date' => '2026-12-08', 'task_date' => '2026-12-08', 'updated_at' => now()]);
        $running = $this->task(['planned_start_date' => '2026-12-07', 'task_date' => '2026-12-12']);
        $dueToday = $this->task(['task_date' => '2026-12-08']);
        $upcoming = $this->task(['planned_start_date' => '2026-12-15', 'task_date' => '2026-12-18']);

        $this->assertSame($this->sorted([$running, $dueToday]), $this->sorted($this->ids($this->list('group=today'))));
        $this->assertSame([(string) $dueToday], $this->ids($this->list('group=due_today')));
        $this->assertSame([(string) $upcoming], $this->ids($this->list('group=upcoming')));
        $recent = $this->ids($this->list('group=recent'));
        $this->assertNotContains((string) $ongoing, $recent);
        $this->assertContains((string) $dueToday, $recent);
    }

    public function test_subordinates_is_unchanged_and_still_shows_a_reports_responsibility(): void
    {
        $annsOngoing = $this->ongoingTask();

        $this->assertSame([(string) $annsOngoing], $this->ids($this->list('group=subordinates', $this->cat)), "Cat is Ann's manager");
    }

    // ── the tiles ────────────────────────────────────────────────────────────────

    public function test_the_four_tiles_leave_ongoing_out_and_a_fifth_number_counts_it(): void
    {
        // Real work.
        $this->task(['task_date' => '2026-12-08']);                                              // due today
        $this->task(['task_date' => '2026-12-08', 'status' => 'COMPLETED']);                     // finished this month, not due today
        $this->task(['status' => 'ON HOLD']);
        $this->task(['status' => 'IN-PROGRESS']);
        $this->task(['status' => 'IN PROGRESS']);
        $this->task(['status' => 'IN-PROGRES']);
        // Responsibilities: a stray date, on hold, in progress, and one that ended this month.
        $this->ongoingTask(['task_date' => '2026-12-08']);
        $this->ongoingTask(['status' => 'ON HOLD']);
        $this->ongoingTask(['status' => 'IN-PROGRESS']);
        $this->ongoingTask(['status' => 'COMPLETED']);

        $summary = $this->list('group=all')->json('data.summary');

        $this->assertSame(1, $summary['due_today']);
        $this->assertSame(1, $summary['on_hold']);
        $this->assertSame(3, $summary['in_progress'], 'the three spellings, and not the responsibility in progress');
        $this->assertSame(1, $summary['completed_this_month'], 'not the responsibility that ended');
        $this->assertSame(3, $summary['ongoing'], 'the three that are still held; the ended one is not a responsibility any more');
    }

    public function test_the_due_today_list_leaves_out_the_finished_exactly_like_its_tile(): void
    {
        $open = $this->task(['task_date' => '2026-12-08']);
        $this->task(['task_date' => '2026-12-08', 'status' => 'COMPLETED']);
        $this->task(['task_date' => '2026-12-08', 'status' => null]);

        $response = $this->list('group=due_today');

        $this->assertSame($this->sorted([$open, DB::table('task')->where('status', null)->value('id')]), $this->sorted($this->ids($response)), 'a blank status is PENDING, as everywhere');
        $this->assertSame(count($this->ids($response)), $response->json('data.summary.due_today'), 'the card and the list it opens agree');
    }

    public function test_the_in_progress_filter_matches_the_three_spellings_the_tile_counts(): void
    {
        $one = $this->task(['status' => 'IN-PROGRESS']);
        $two = $this->task(['status' => 'IN PROGRESS']);
        $three = $this->task(['status' => 'IN-PROGRES']);
        $this->task(['status' => 'PENDING']);

        $response = $this->list('group=all&status=IN-PROGRESS');

        $this->assertSame($this->sorted([$one, $two, $three]), $this->sorted($this->ids($response)));
        $this->assertSame(3, $response->json('data.summary.in_progress'));
    }

    public function test_completed_since_is_the_list_behind_the_finished_this_month_card(): void
    {
        $recent = $this->task(['status' => 'COMPLETED', 'updated_at' => '2026-12-02 10:00:00']);
        $onTheDay = $this->task(['status' => 'COMPLETED', 'updated_at' => '2026-12-01 00:00:00']);
        $this->task(['status' => 'COMPLETED', 'updated_at' => '2026-11-20 10:00:00']);
        $this->task(['status' => 'PENDING', 'updated_at' => '2026-12-05 10:00:00']);
        $this->ongoingTask(['status' => 'COMPLETED', 'updated_at' => '2026-12-03 10:00:00']);
        $this->task(['status' => 'COMPLETED', 'updated_at' => '2026-12-04 10:00:00', 'task_allocated_to' => $this->bob]);

        $response = $this->list('group=all&completed_since=2026-12-01');

        $this->assertSame($this->sorted([$recent, $onTheDay]), $this->sorted($this->ids($response)), 'finished, on or after that day, mine, and not a responsibility that ended');
        $this->assertSame(2, $response->json('data.summary.completed_this_month'), 'the card counts exactly these');
        $this->list('completed_since=yesterday')->assertStatus(422);
    }

    // ── what a row says about where it came from ─────────────────────────────────

    public function test_every_row_and_the_detail_carry_source_with_its_kind(): void
    {
        $ongoing = $this->ongoingTask();
        $action = $this->crmTask('lead');
        $plain = $this->task();

        $rows = collect($this->list('group=all')->json('data.tasks'))->keyBy('id');

        $this->assertSame(['type' => 'organization', 'label' => 'Organization', 'kind' => 'ongoing'], array_intersect_key($rows[(string) $ongoing]['source'], array_flip(['type', 'label', 'kind'])));
        $this->assertStringStartsWith('/module/crm/marketing/organizations/', $rows[(string) $ongoing]['source']['url']);
        $this->assertSame('action', $rows[(string) $action]['source']['kind']);
        $this->assertNull($rows[(string) $plain]['source'], 'a task made by hand has no source');

        $detail = $this->api('GET', "my-tasks/{$ongoing}", $this->ann);
        $this->assertSame('ongoing', $detail->json('data.source.kind'));
        $this->assertNull($detail->json('data.due_date'), 'a responsibility has no due date');
        $this->assertSame('action', $this->api('GET', "my-tasks/{$action}", $this->ann)->json('data.source.kind'));
    }

    public function test_an_ongoing_task_cannot_be_completed_dated_or_extended_but_can_still_be_moved(): void
    {
        $ongoing = $this->ongoingTask();
        $can = $this->api('GET', "my-tasks/{$ongoing}", $this->ann)->json('data.can');

        $this->assertFalse($can['complete']);
        $this->assertFalse($can['set_due_date']);
        $this->assertFalse($can['request_extension']);
        $this->assertTrue($can['update_status'], 'putting it on hold or back in progress stays allowed');
        $this->assertTrue($can['manage']);
    }

    public function test_every_other_task_has_the_two_new_keys_and_they_follow_the_old_ones(): void
    {
        $plain = $this->task();
        $lead = $this->crmTask('lead', ['task_allocated_to' => $this->ann]);

        foreach ([$plain, $lead] as $id) {
            $asAssignee = $this->api('GET', "my-tasks/{$id}", $this->ann)->json('data.can');
            $this->assertTrue($asAssignee['complete'], 'complete follows update_status');
            $this->assertSame($asAssignee['update_status'], $asAssignee['complete']);
            $this->assertSame($asAssignee['manage'], $asAssignee['set_due_date'], 'set_due_date follows manage');
        }

        // An administrator who is not the assignee may manage the task but may not change its status: the two keys are not the same flag.
        $asAdmin = $this->api('GET', "my-tasks/{$plain}", $this->admin)->json('data.can');
        $this->assertFalse($asAdmin['complete']);
        $this->assertTrue($asAdmin['set_due_date']);

        // The assignee's manager can open it (it is a report's task) but neither manages it nor may complete or date it.
        $asManager = $this->api('GET', "my-tasks/{$plain}", $this->cat)->assertOk()->json('data.can');
        $this->assertFalse($asManager['manage']);
        $this->assertFalse($asManager['set_due_date']);
        $this->assertFalse($asManager['complete']);
    }

    // ── completing ───────────────────────────────────────────────────────────────

    public function test_completing_an_ongoing_task_is_refused_before_anything_is_written(): void
    {
        $ongoing = $this->ongoingTask();

        $response = $this->api('PATCH', "my-tasks/{$ongoing}/status", $this->ann, ['status' => 'COMPLETED', 'remarks' => 'All done here']);

        $response->assertStatus(422);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame('This is an ongoing responsibility. It ends when the organization has a different owner, or none.', $response->json('message'));
        $row = DB::table('task')->where('id', $ongoing)->first();
        $this->assertSame('PENDING', $row->status);
        $this->assertNull($row->reply, 'the remark is not written on a refusal');
        $this->assertSame(0, DB::table('g2g_event')->count(), 'no status change was recorded');
    }

    public function test_an_ongoing_task_can_be_put_on_hold_and_back(): void
    {
        $ongoing = $this->ongoingTask();

        $this->api('PATCH', "my-tasks/{$ongoing}/status", $this->ann, ['status' => 'ON HOLD', 'remarks' => 'Waiting for the new contract'])->assertOk();
        $this->assertSame('ON HOLD', DB::table('task')->where('id', $ongoing)->value('status'));
        $this->api('PATCH', "my-tasks/{$ongoing}/status", $this->ann, ['status' => 'IN-PROGRESS', 'remarks' => 'Back on it'])->assertOk();
        $this->assertSame('IN-PROGRESS', DB::table('task')->where('id', $ongoing)->value('status'));
    }

    public function test_an_action_task_is_still_completed_normally(): void
    {
        $action = $this->crmTask('lead');

        $this->api('PATCH', "my-tasks/{$action}/status", $this->ann, ['status' => 'COMPLETED', 'remarks' => 'Called him'])->assertOk();

        $row = DB::table('task')->where('id', $action)->first();
        $this->assertSame('COMPLETED', $row->status);
        $this->assertSame('Called him', $row->reply);
    }

    // ── the switch ───────────────────────────────────────────────────────────────

    public function test_with_linked_tasks_off_every_reader_is_what_it_always_was(): void
    {
        $ongoing = $this->ongoingTask(['task_date' => '2026-12-08', 'status' => 'IN-PROGRESS']);
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();

        $this->assertSame([], $this->ids($this->list('group=ongoing')), 'nothing is an ongoing responsibility while the switch is off');
        $all = $this->list('group=all');
        $this->assertSame([(string) $ongoing], $this->ids($all));
        $this->assertNull($all->json('data.tasks.0.source'));
        $this->assertSame([(string) $ongoing], $this->ids($this->list('group=due_today')), 'a task is a task');
        $this->assertSame(['due_today' => 1, 'on_hold' => 0, 'in_progress' => 1, 'completed_this_month' => 0, 'ongoing' => 0], $all->json('data.summary'));
    }
}
