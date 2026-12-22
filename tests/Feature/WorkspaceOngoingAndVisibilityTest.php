<?php

namespace Tests\Feature;

use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Task Management Dashboard (WorkspaceController) and the organization owner's ONGOING responsibility, and who may see a task that stands for a CRM record or a ticket
 * (Docs/task-integration/CONTRACT.md C9, C10.1-C10.4; audit AU1 A05-A12 and F6, AU3 F1).
 *
 * What must hold, through the real routes with real tokens:
 *  - every row and the detail carry `source` with its `kind`; the list takes `kind=ongoing|action`, and a responsibility is found without a date window;
 *  - the cards, the chips and the analytics leave a responsibility out of every figure that means "work", `ongoing` counts it, and each chip's number is the number of rows it lists;
 *  - an edit that would date or complete a responsibility is refused BEFORE anything is saved, and so is archiving it; a normal task is unaffected;
 *  - rejecting a completed ticket's task puts the ticket back (it must not stay Closed beside a task that is on hold);
 *  - a LINKED task is shown only to the people who may see it (assignee, the person who gave it, the assignee's manager, anyone when it is on a project, a privileged viewer; a PRIVATE one
 *    only to the assignee and a privileged viewer), counts included; a task made by hand is shown to everybody as it always was; with linked tasks off nothing changes.
 */
class WorkspaceOngoingAndVisibilityTest extends TestCase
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

    private function list(string $query = '', ?int $as = null)
    {
        return $this->api('GET', 'workspace?' . $query, $as ?? $this->admin);
    }

    // ── source and kind ──────────────────────────────────────────────────────────

    public function test_every_row_and_the_detail_carry_source_with_its_kind(): void
    {
        $ongoing = $this->ongoingTask();
        $lead = $this->crmTask('lead');
        $plain = $this->task();

        $rows = collect($this->list()->json('data.tasks'))->keyBy('id');

        $this->assertSame('ongoing', $rows[(string) $ongoing]['source']['kind']);
        $this->assertSame('organization', $rows[(string) $ongoing]['source']['type']);
        $this->assertSame('action', $rows[(string) $lead]['source']['kind']);
        $this->assertNull($rows[(string) $plain]['source']);
        $this->assertNull($rows[(string) $ongoing]['due_date'], 'a responsibility is listed with no due date');

        $this->assertSame('ongoing', $this->api('GET', "workspace/{$ongoing}", $this->admin)->json('data.source.kind'));
        $this->assertNull($this->api('GET', "workspace/{$plain}", $this->admin)->json('data.source'));
    }

    public function test_the_list_takes_a_kind_and_a_responsibility_ignores_the_date_window(): void
    {
        $ongoing = $this->ongoingTask();
        $ended = $this->ongoingTask(['status' => 'COMPLETED']);
        $lead = $this->crmTask('lead', ['task_date' => '2026-12-10']);
        $plain = $this->task(['task_date' => '2026-12-11']);
        $outside = $this->task(['task_date' => '2027-02-01']);
        $window = 'from=2026-12-01&to=2026-12-31';

        $this->assertSame([(string) $ongoing], $this->ids($this->list("kind=ongoing&{$window}")), 'no date, so the window cannot apply; an ended responsibility is not one any more');
        $this->assertSame($this->sorted([$lead, $plain]), $this->sorted($this->ids($this->list("kind=action&{$window}"))));
        $this->assertSame($this->sorted([$lead, $plain, $outside]), $this->sorted($this->ids($this->list('kind=action'))), 'with no window the undated responsibilities would be there if the kind did not leave them out');
        $this->assertSame($this->sorted([$lead, $plain]), $this->sorted($this->ids($this->list($window))), 'both kinds by default; the window still holds for dated work');
        $this->assertSame($this->sorted([$ongoing, $ended, $lead, $plain, $outside]), $this->sorted($this->ids($this->list())));
        $this->assertSame([], $this->ids($this->list('kind=ongoing', $this->bob)), 'visibility still holds: a colleague with nothing to do with it does not see it');
        $this->assertSame([], $this->ids($this->list('kind=ongoing&scope=mine', $this->admin)), 'and so does the scope: they are not mine');
        $this->list('kind=sideways')->assertStatus(422);
    }

    // ── the figures ──────────────────────────────────────────────────────────────

    /** A tenant with real work and, beside it, responsibilities that carry every kind of stray date and status. */
    private function seedWorkAndResponsibilities(): void
    {
        $this->task(['task_date' => '2026-12-01', 'task_type' => 'High']);                       // overdue
        $this->task(['task_date' => '2026-12-08', 'task_type' => 'Medium']);                     // due today
        $this->task(['task_date' => '2026-12-12', 'task_type' => 'Low', 'task_allocated_to' => $this->bob]); // due this week
        $this->task(['task_date' => '2026-12-20', 'status' => 'ON HOLD', 'task_type' => 'Medium']);          // blocked
        $this->task(['task_date' => '2026-12-02', 'status' => 'COMPLETED', 'task_type' => 'Medium']);        // finished this month, waiting for approval
        $this->task(['task_date' => '2026-12-30', 'status' => 'IN PROGRESS', 'task_type' => 'Low']);

        $this->ongoingTask(['task_date' => '2026-12-01', 'task_type' => 'High']);                // would be overdue
        $this->ongoingTask(['task_date' => '2026-12-08', 'task_type' => 'High']);                // would be due today
        $this->ongoingTask(['task_date' => '2026-12-12', 'task_type' => 'High']);                // would be due this week
        $this->ongoingTask(['task_date' => '2026-12-20', 'status' => 'ON HOLD', 'task_type' => 'High']);
        $this->ongoingTask(['status' => 'COMPLETED', 'task_type' => 'High']);                    // ended this month, no approval
        $this->ongoingTask(['status' => 'IN-PROGRESS', 'task_type' => 'High']);
    }

    public function test_no_card_chip_or_chart_counts_a_responsibility_as_work(): void
    {
        $this->seedWorkAndResponsibilities();

        $summary = $this->list()->json('data.summary');

        $this->assertSame(5, $summary['active'], 'six real tasks, one of them finished');
        $this->assertSame(1, $summary['pending_review']);
        $this->assertSame(2, $summary['blocked_overdue'], 'the one on hold and the overdue one');
        $this->assertSame(1, $summary['completed_this_month']);
        $this->assertSame(1, $summary['quick']['overdue']);
        $this->assertSame(1, $summary['quick']['due_today']);
        $this->assertSame(2, $summary['quick']['due_week'], 'today and the 12th');
        $this->assertSame(['PENDING' => 3, 'IN-PROGRESS' => 1, 'ON HOLD' => 1, 'COMPLETED' => 1], $summary['by_status']);
        $this->assertSame(6, array_sum($summary['by_status']), 'six tasks of work');
        $this->assertSame(['Medium' => 3, 'Low' => 2, 'High' => 1], collect($summary['by_priority'])->pluck('count', 'priority')->all(), 'no High from the responsibilities');
        $this->assertSame(5, $summary['ongoing'], 'five responsibilities are still held; the ended one is not counted');
        $this->assertSame(0, $this->list('', $this->admin)->json('data.summary.extension_pending'));
    }

    public function test_the_in_progress_filter_lists_what_the_analytics_chart_counts_under_that_name(): void
    {
        $this->task(['status' => 'IN-PROGRESS']);
        $this->task(['status' => 'IN PROGRESS']);
        $this->task(['status' => 'IN-PROGRES']);
        $this->task(['status' => 'PENDING']);

        $response = $this->list('status=IN-PROGRESS');

        $this->assertSame(3, $response->json('data.pagination.total'));
        $this->assertSame(3, $response->json('data.summary.by_status.IN-PROGRESS'));
    }

    public function test_every_chip_and_card_number_is_the_number_of_rows_it_lists(): void
    {
        $this->seedWorkAndResponsibilities();
        $summary = $this->list()->json('data.summary');

        foreach (['overdue', 'due_today', 'due_week'] as $chip) {
            $this->assertSame($summary['quick'][$chip], $this->list("quick={$chip}")->json('data.pagination.total'), "chip {$chip}");
        }
        $this->assertSame($summary['active'], $this->list('quick=active')->json('data.pagination.total'));
        $this->assertSame($summary['pending_review'], $this->list('quick=needs_review')->json('data.pagination.total'));
        $this->assertSame($summary['blocked_overdue'], $this->list('quick=attention')->json('data.pagination.total'));
        $this->assertSame($summary['completed_this_month'], $this->list('quick=completed_month')->json('data.pagination.total'));
        $this->assertSame($summary['ongoing'], $this->list('kind=ongoing')->json('data.pagination.total'), 'the Ongoing number opens exactly the responsibilities it counts');
    }

    public function test_the_department_scope_answers_and_its_figures_are_the_departments_own(): void
    {
        // The priority chart filtered on the assignee's department without joining the assignee, so the whole response was a 500 on this scope.
        DB::table('tbluser')->whereIn('id', [$this->admin, $this->ann])->update(['department_id' => 10]);
        DB::table('tbluser')->where('id', $this->bob)->update(['department_id' => 20]);
        $mine = $this->task(['task_type' => 'High']);
        $this->task(['task_type' => 'Low', 'task_allocated_to' => $this->bob]);
        $this->ongoingTask(['task_type' => 'High']);

        $response = $this->list('scope=department');

        $response->assertOk();
        $this->assertSame($this->sorted([$mine, DB::table('task_links')->where('source_type', 'organization')->value('task_id')]), $this->sorted($this->ids($response)), 'Ann\'s two, not Bob\'s');
        $this->assertSame(1, $response->json('data.summary.active'));
        $this->assertSame([['priority' => 'High', 'count' => 1]], $response->json('data.summary.by_priority'));
        $this->assertSame(1, $response->json('data.summary.ongoing'));
    }

    public function test_workload_leaves_a_responsibility_out_of_active_work_and_counts_it_beside_it(): void
    {
        $this->task();
        $this->task(['task_date' => '2026-12-01']);
        $this->ongoingTask(['task_date' => '2026-12-01']);
        $this->ongoingTask(['task_allocated_to' => $this->bob]);
        // A task whose assignee number belongs to ANOTHER organisation's user must not read as that stranger.
        $this->task(['task_allocated_to' => $this->olive]);

        $rows = collect($this->api('GET', 'workspace/workload', $this->admin)->json('data'))->keyBy('id');

        $this->assertSame(2, $rows[(string) $this->ann]['active_tasks']);
        $this->assertSame(1, $rows[(string) $this->ann]['overdue_tasks'], 'not the responsibility that carries an old date');
        $this->assertSame(1, $rows[(string) $this->ann]['ongoing_tasks']);
        $this->assertSame(0, $rows[(string) $this->bob]['active_tasks'], 'Bob holds a responsibility and no work: he is still listed');
        $this->assertSame(1, $rows[(string) $this->bob]['ongoing_tasks']);
        $this->assertSame('User #' . $this->olive, $rows[(string) $this->olive]['name'], 'the assignee is a person OF THIS organisation or nobody');
    }

    // ── editing and archiving ────────────────────────────────────────────────────

    private function edit(int $taskId, array $over = [], ?int $as = null)
    {
        return $this->api('PUT', "workspace/{$taskId}", $as ?? $this->ann, $over + [
            // The title is the task's own unless a test says otherwise: a task that comes from a record cannot be renamed on the task (CONTRACT C10.9 D17), so a form sent back unchanged is the normal case.
            'title' => DB::table('task')->where('id', $taskId)->value('task_title'), 'description' => DB::table('task')->where('id', $taskId)->value('task_description'), 'assignee_id' => $this->ann, 'owner_id' => $this->dan, 'status' => 'PENDING', 'priority' => 'Medium',
        ]);
    }

    public function test_an_edit_that_would_date_a_responsibility_is_refused_before_anything_is_saved(): void
    {
        $ongoing = $this->ongoingTask(['task_title' => 'Manage account: ABC']);

        $response = $this->edit($ongoing, ['due_date' => '2026-12-20']);

        $response->assertStatus(422);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame('This is an ongoing responsibility, so it has no due date.', $response->json('message'));
        $row = DB::table('task')->where('id', $ongoing)->first();
        $this->assertNull($row->task_date);
        $this->assertSame('Manage account: ABC', $row->task_title, 'not even the title was saved');
        $this->assertNull($row->updated_by);
    }

    public function test_an_edit_that_would_complete_a_responsibility_is_refused_before_anything_is_saved(): void
    {
        $ongoing = $this->ongoingTask(['task_title' => 'Manage account: ABC']);

        $response = $this->edit($ongoing, ['status' => 'COMPLETED']);

        $response->assertStatus(422);
        $this->assertSame('This is an ongoing responsibility. It ends when the organization has a different owner, or none.', $response->json('message'));
        $row = DB::table('task')->where('id', $ongoing)->first();
        $this->assertSame('PENDING', $row->status);
        $this->assertSame('Manage account: ABC', $row->task_title);
    }

    public function test_a_responsibility_can_still_be_put_on_hold_and_kept_undated_and_cannot_be_renamed(): void
    {
        $ongoing = $this->ongoingTask();
        $title = DB::table('task')->where('id', $ongoing)->value('task_title');

        $this->edit($ongoing, ['title' => 'Renamed by hand'])->assertStatus(422);
        $this->edit($ongoing, ['status' => 'ON HOLD'])->assertOk();

        $row = DB::table('task')->where('id', $ongoing)->first();
        $this->assertSame($title, $row->task_title, 'its title is the record\'s');
        $this->assertSame('ON HOLD', $row->status);
        $this->assertNull($row->task_date, 'an edit never writes a date onto a responsibility');
    }

    public function test_a_normal_task_is_dated_edited_and_completed_as_before(): void
    {
        $lead = $this->crmTask('lead', ['task_allocated_to' => $this->ann]);

        $this->edit($lead, ['due_date' => '2026-12-20', 'status' => 'COMPLETED'])->assertOk()->assertJsonPath('data.source.kind', 'action');

        $row = DB::table('task')->where('id', $lead)->first();
        $this->assertSame('2026-12-20', substr((string) $row->task_date, 0, 10));
        $this->assertSame('COMPLETED', $row->status);
    }

    public function test_archiving_a_responsibility_is_refused_and_archiving_other_work_is_not(): void
    {
        $ongoing = $this->ongoingTask();
        $lead = $this->crmTask('lead');

        $response = $this->api('DELETE', "workspace/{$ongoing}", $this->admin);

        $response->assertStatus(422);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame("This is an ongoing responsibility. Change the organization's owner instead.", $response->json('message'));
        $this->assertNull(DB::table('task')->where('id', $ongoing)->value('deleted_at'));

        $this->api('DELETE', "workspace/{$lead}", $this->admin)->assertOk();
        $this->assertNotNull(DB::table('task')->where('id', $lead)->value('deleted_at'));
    }

    // ── sending a finished ticket's task back ────────────────────────────────────

    public function test_sending_back_a_completed_tickets_task_puts_the_ticket_back_too(): void
    {
        $ticket = (int) DB::table('crm_tickets')->insertGetId(['ticket_no' => 'TT-1', 'title' => 'Printer down', 'status' => 'Closed', 'assigned_to' => $this->ann, 'sub_institute_id' => $this->T, 'created_at' => now(), 'updated_at' => now()]);
        $task = $this->task(['status' => 'COMPLETED', 'task_title' => '[TT-1] Printer down']);
        $this->link($task, 'ticket', $ticket);

        $this->api('PATCH', "workspace/{$task}/approval", $this->admin, ['decision' => 'reject', 'remarks' => 'Not fixed'])->assertOk();

        $this->assertSame('ON HOLD', DB::table('task')->where('id', $task)->value('status'));
        $this->assertSame('Wait For Response', DB::table('crm_tickets')->where('id', $ticket)->value('status'), 'a ticket must not stay Closed beside a task that is on hold');
        $this->assertSame(1, DB::table('crm_ticket_status_history')->where('ticket_id', $ticket)->where('to_status', 'Wait For Response')->count());
    }

    public function test_approving_leaves_the_ticket_alone_and_sending_back_a_plain_task_still_works(): void
    {
        $ticket = (int) DB::table('crm_tickets')->insertGetId(['ticket_no' => 'TT-2', 'title' => 'Printer down', 'status' => 'Closed', 'assigned_to' => $this->ann, 'sub_institute_id' => $this->T, 'created_at' => now(), 'updated_at' => now()]);
        $linked = $this->task(['status' => 'COMPLETED']);
        $this->link($linked, 'ticket', $ticket);
        $plain = $this->task(['status' => 'COMPLETED']);

        $this->api('PATCH', "workspace/{$linked}/approval", $this->admin, ['decision' => 'approve'])->assertOk();
        $this->api('PATCH', "workspace/{$plain}/approval", $this->admin, ['decision' => 'reject', 'remarks' => 'Redo it'])->assertOk();

        $this->assertSame('Closed', DB::table('crm_tickets')->where('id', $ticket)->value('status'));
        $this->assertSame('ON HOLD', DB::table('task')->where('id', $plain)->value('status'));
    }

    // ── who may see a linked task ────────────────────────────────────────────────

    public function test_a_linked_task_is_shown_only_to_the_people_who_may_see_it(): void
    {
        $lead = $this->crmTask('lead');                                    // Ann's, given by Dan, text: an e-mail address

        foreach ([$this->ann => 'the assignee', $this->dan => 'the person who gave it', $this->cat => "the assignee's manager", $this->admin => 'a privileged viewer'] as $viewer => $who) {
            $this->assertContains((string) $lead, $this->ids($this->list('', $viewer)), "{$who} sees it in the list");
            $this->api('GET', "workspace/{$lead}", $viewer)->assertOk();
        }

        $this->assertNotContains((string) $lead, $this->ids($this->list('', $this->bob)), 'a colleague with nothing to do with it does not');
        $this->api('GET', "workspace/{$lead}", $this->bob)->assertStatus(404);
        $this->assertNotContains((string) $lead, $this->ids($this->list('search=secret', $this->bob)), 'and cannot find it by the text inside it');
    }

    public function test_a_linked_task_on_a_project_is_shown_to_everybody_in_the_organisation(): void
    {
        $lead = $this->crmTask('lead');
        $project = (int) DB::table('task_management_projects')->insertGetId(['name' => 'G2G', 'sub_institute_id' => $this->T, 'syear' => '2025', 'created_by' => $this->admin]);
        DB::table('task_management_project_tasks')->insert(['project_id' => $project, 'task_id' => $lead]);

        $this->assertContains((string) $lead, $this->ids($this->list('', $this->bob)));
        $this->api('GET', "workspace/{$lead}", $this->bob)->assertOk();
    }

    public function test_a_private_linked_task_is_shown_only_to_the_assignee_and_a_privileged_viewer(): void
    {
        $private = $this->crmTask('lead', ['visibility' => 'PRIVATE']);
        $project = (int) DB::table('task_management_projects')->insertGetId(['name' => 'G2G', 'sub_institute_id' => $this->T, 'syear' => '2025', 'created_by' => $this->admin]);
        DB::table('task_management_project_tasks')->insert(['project_id' => $project, 'task_id' => $private]);

        foreach ([$this->ann, $this->admin] as $viewer) {
            $this->assertContains((string) $private, $this->ids($this->list('', $viewer)));
        }
        foreach ([$this->dan => 'the giver', $this->cat => 'the manager', $this->bob => 'a colleague on the project'] as $viewer => $who) {
            $this->assertNotContains((string) $private, $this->ids($this->list('', $viewer)), "{$who} does not see a private task");
        }
    }

    public function test_a_task_made_by_hand_is_still_shown_to_a_colleague(): void
    {
        $plain = $this->task(['task_description' => 'Order the cables']);

        $this->assertContains((string) $plain, $this->ids($this->list('', $this->bob)));
        $this->api('GET', "workspace/{$plain}", $this->bob)->assertOk();
        $this->assertContains((string) $plain, $this->ids($this->list('search=cables', $this->bob)));
    }

    public function test_the_cards_count_what_the_viewer_may_see(): void
    {
        $this->crmTask('lead');
        $this->task();

        $asBob = $this->list('', $this->bob);

        $this->assertSame(1, $asBob->json('data.summary.active'), 'the hidden linked task is not in the number');
        $this->assertSame($asBob->json('data.summary.active'), $this->list('quick=active', $this->bob)->json('data.pagination.total'));
        $this->assertSame(2, $this->list('', $this->admin)->json('data.summary.active'));
        // ...nor in the charts: one task of work, and one in the priority spread (a Medium, the default).
        $this->assertSame(1, array_sum($asBob->json('data.summary.by_status')));
        $this->assertSame([['priority' => 'Medium', 'count' => 1]], $asBob->json('data.summary.by_priority'));
        $this->assertSame(2, array_sum($this->list('', $this->admin)->json('data.summary.by_status')));
    }

    public function test_with_linked_tasks_off_everybody_sees_everything_as_before(): void
    {
        $lead = $this->crmTask('lead');
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();

        $this->assertContains((string) $lead, $this->ids($this->list('', $this->bob)));
        $this->api('GET', "workspace/{$lead}", $this->bob)->assertOk()->assertJsonPath('data.source', null);
        $this->assertSame(0, $this->list('', $this->bob)->json('data.summary.ongoing'));
    }
}
