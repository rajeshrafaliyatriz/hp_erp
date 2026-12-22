<?php

namespace Tests\Feature\SupportProjects;

use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\SupportProjects;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WP-A7 / CONTRACT D3: a ticket is LINKED to a Support Project, never copied and never turned into work by being linked.
 *
 * What the tests read: the link row, and that NOTHING ELSE moved: no task is created, `task_management_project_tasks` and `task_links` are the same, the ticket row is byte-identical.
 * The rules: the ticket and the project are of this organisation, the ticket is not deleted, the customers agree, a ticket belongs to one project, an archived project takes none, the
 * rights are Support Projects EDIT and Tickets VIEW, and the listing hides a ticket's text from a person who may not read tickets. Everything runs with TASK_LINKS_ENABLED on (live is
 * off; the support queue makes the ticket's task) and off.
 */
class SupportProjectTicketsTest extends TestCase
{
    use SupportProjectsWorld;

    private int $staff;      // Support Projects view/add/edit + Tickets view
    private int $orgA;
    private int $orgB;
    private int $support;    // a Support Project for Org A, managed by staff
    private int $profileSeq = 97300;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);
        $this->orgA = $this->org(null, 'Org A');
        $this->orgB = $this->org(null, 'Org B');
        $this->staff = $this->userWith(['view', 'add', 'edit'], ['view']);
        $this->support = $this->makeSupportProject();
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    /** A person whose profile holds exactly these verbs on the two rows (and nothing else). */
    private function userWith(array $projectVerbs, array $ticketVerbs, string $name = 'Staff'): int
    {
        $profile = ++$this->profileSeq;
        DB::table('tbluserprofilemaster')->insert(['id' => $profile, 'name' => 'Plain ' . $profile, 'role_key' => $this->plainRoleKey(), 'sub_institute_id' => $this->T]);
        if ($projectVerbs !== []) {
            $this->grantMenu($profile, SupportProjects::MENU_LINK, $projectVerbs);
        }
        if ($ticketVerbs !== []) {
            $this->grantMenu($profile, SupportProjects::TICKETS_LINK, $ticketVerbs);
        }

        return $this->person($name, 'T' . $profile, $profile, $this->T);
    }

    private function makeSupportProject(?int $org = null, array $over = []): int
    {
        return $this->project($over + ['project_kind' => 'SUPPORT', 'crm_organization_id' => $org ?? $this->orgA, 'created_by' => $this->staff, 'manager_id' => $this->staff]);
    }

    private function link(int $project, int $ticket, ?int $as = null)
    {
        return $this->api('POST', "support-projects/{$project}/tickets", $as ?? $this->staff, ['ticket_id' => $ticket]);
    }

    /** @return array<string,int> what linking must never change: the number of rows in each table a task could be made in */
    private function worldCounts(): array
    {
        return [
            'task' => DB::table('task')->count(), 'project_tasks' => DB::table('task_management_project_tasks')->count(), 'task_links' => DB::table('task_links')->count(),
            'tickets' => DB::table('crm_tickets')->count(),
        ];
    }

    // ── link ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_linking_a_ticket_writes_one_link_row_and_nothing_else(): void
    {
        $ticket = $this->ticket(['organization_id' => $this->orgA, 'assigned_to' => $this->ann]);
        $ticketBefore = (array) DB::table('crm_tickets')->where('id', $ticket)->first();
        $counts = $this->worldCounts();

        $response = $this->link($this->support, $ticket);

        $response->assertStatus(201)->assertJsonPath('data.ticket_id', (string) $ticket)->assertJsonPath('data.project_id', (string) $this->support)->assertJsonPath('data.already_linked', false);
        $row = DB::table('task_management_project_tickets')->first();
        $this->assertSame([$this->T, $this->support, $ticket, $this->staff], [(int) $row->sub_institute_id, (int) $row->project_id, (int) $row->ticket_id, (int) $row->created_by]);
        $this->assertSame('2026-12-16 09:00:00', (string) $row->created_at);
        $this->assertSame(1, DB::table('task_management_project_tickets')->count());
        $this->assertSame($counts, $this->worldCounts(), 'no task, no project task, no task link, no new ticket');
        $this->assertSame($ticketBefore, (array) DB::table('crm_tickets')->where('id', $ticket)->first(), 'the ticket itself is byte-identical');
    }

    public function test_linking_the_same_ticket_to_the_same_project_again_is_quiet_and_to_another_project_is_refused_in_words(): void
    {
        $ticket = $this->ticket(['organization_id' => $this->orgA]);
        $other = $this->makeSupportProject($this->orgA, ['name' => 'The other implementation']);
        $this->link($this->support, $ticket)->assertStatus(201);

        $this->link($this->support, $ticket)->assertOk()->assertJsonPath('data.already_linked', true);
        $this->assertSame(1, DB::table('task_management_project_tickets')->count());

        $this->link($other, $ticket)->assertStatus(422)->assertJsonPath('message', 'This ticket is already linked to ' . $this->row('task_management_projects', $this->support)->name . '.');
        $this->assertSame([$this->support], DB::table('task_management_project_tickets')->pluck('project_id')->map(fn ($v) => (int) $v)->all(), 'the first link is the one that stands');
    }

    public function test_the_database_itself_refuses_a_second_project_for_one_ticket_in_one_organisation(): void
    {
        $ticket = $this->ticket(['organization_id' => $this->orgA]);
        $other = $this->makeSupportProject($this->orgA);
        $this->link($this->support, $ticket)->assertStatus(201);

        $this->expectException(QueryException::class);
        DB::table('task_management_project_tickets')->insert(['sub_institute_id' => $this->T, 'project_id' => $other, 'ticket_id' => $ticket, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_customers_must_agree_when_both_name_one_and_a_ticket_with_no_customer_may_be_linked(): void
    {
        $theirs = $this->ticket(['organization_id' => $this->orgB]);
        $nobodys = $this->ticket(['organization_id' => null]);
        $ours = $this->ticket(['organization_id' => $this->orgA]);

        $this->link($this->support, $theirs)->assertStatus(422)->assertJsonPath('message', 'This ticket belongs to Org B, and this project is for Org A.');
        $this->assertSame(0, DB::table('task_management_project_tickets')->count());

        $this->link($this->support, $nobodys)->assertStatus(201);
        $this->link($this->support, $ours)->assertStatus(201);
        $this->assertEqualsCanonicalizing([$nobodys, $ours], DB::table('task_management_project_tickets')->pluck('ticket_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_a_ticket_that_is_missing_deleted_or_another_organisations_is_not_found(): void
    {
        $deleted = $this->ticket(['organization_id' => $this->orgA, 'deleted_at' => now()]);
        $theirs = $this->ticket(['sub_institute_id' => $this->OTHER_T]);

        foreach ([987654, $deleted, $theirs] as $ticket) {
            $this->link($this->support, $ticket)->assertStatus(404)->assertJsonPath('message', 'Ticket not found.');
        }
        $this->link($this->support, 0)->assertStatus(422);
        $this->assertSame(0, DB::table('task_management_project_tickets')->count());
    }

    public function test_only_a_live_support_project_the_viewer_may_see_takes_a_ticket(): void
    {
        $ticket = $this->ticket(['organization_id' => $this->orgA]);
        $archived = $this->makeSupportProject($this->orgA, ['status' => 'ARCHIVED', 'archived_at' => now()]);
        $main = $this->project(['name' => 'A main project']);
        $theirs = $this->project(['sub_institute_id' => $this->OTHER_T, 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org($this->OTHER_T), 'created_by' => $this->olive, 'manager_id' => $this->olive]);
        $hidden = $this->makeSupportProject($this->orgA, ['created_by' => $this->pm, 'manager_id' => $this->pm]);   // staff holds the rights but runs nothing and is not a member

        $this->link($archived, $ticket)->assertStatus(422)->assertJsonPath('message', 'That project is archived, so tickets cannot be linked to it.');
        $this->link($main, $ticket)->assertStatus(404)->assertJsonPath('message', 'Project not found.');
        $this->link($theirs, $ticket)->assertStatus(404);
        $this->link(987654, $ticket)->assertStatus(404);
        $this->assertSame(0, DB::table('task_management_project_tickets')->count());

        // staff has Support Projects edit but not VIEW: the project they do not run is hidden from them.
        $editorOnly = $this->userWith(['edit'], ['view'], 'EditorOnly');
        $this->link($hidden, $ticket, $editorOnly)->assertStatus(404);
        $this->assertSame(0, DB::table('task_management_project_tickets')->count());
    }

    public function test_the_rights_are_projects_edit_and_tickets_view_and_each_alone_is_not_enough(): void
    {
        $ticket = $this->ticket(['organization_id' => $this->orgA]);
        $editNoTickets = $this->userWith(['view', 'edit'], [], 'EditNoTickets');
        $ticketsNoEdit = $this->userWith(['view'], ['view'], 'TicketsNoEdit');
        $none = $this->userWith([], [], 'None');

        foreach ([$editNoTickets => 'edit without tickets', $ticketsNoEdit => 'tickets without edit', $none => 'nothing'] as $user => $why) {
            $this->link($this->support, $ticket, $user)->assertStatus(403);
        }
        $this->assertSame(0, DB::table('task_management_project_tickets')->count());

        $both = $this->userWith(['view', 'edit'], ['view'], 'Both');
        $this->link($this->support, $ticket, $both)->assertStatus(201);
        $this->assertSame($both, (int) DB::table('task_management_project_tickets')->value('created_by'));
    }

    // ── list: the text of a ticket ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_list_hides_what_a_ticket_says_from_a_person_who_may_not_read_tickets(): void
    {
        $ticket = $this->ticket(['organization_id' => $this->orgA, 'title' => 'Branch switch says the delegate record is inconsistent', 'status' => 'Open', 'priority' => 'High', 'assigned_to' => $this->ann]);
        $this->link($this->support, $ticket)->assertStatus(201);
        $reader = $this->userWith(['view'], [], 'ProjectsReader');   // may read the project, not the tickets screen

        $seen = $this->api('GET', "support-projects/{$this->support}/tickets", $this->staff)->assertOk()->json('data');
        $this->assertTrue($seen['viewer']['can_read_ticket_text']);
        $this->assertSame('Branch switch says the delegate record is inconsistent', $seen['tickets'][0]['title']);
        $this->assertSame('TKT-0001', $seen['tickets'][0]['ticket_no']);
        $this->assertSame(['id' => (string) $this->orgA, 'name' => 'Org A'], $seen['tickets'][0]['organization']);
        $this->assertFalse($seen['tickets'][0]['redacted']);

        $hidden = $this->api('GET', "support-projects/{$this->support}/tickets", $reader)->assertOk()->json('data');
        $this->assertFalse($hidden['viewer']['can_read_ticket_text']);
        $row = $hidden['tickets'][0];
        $this->assertTrue($row['redacted']);
        $this->assertNull($row['title']);
        $this->assertNull($row['ticket_no']);
        $this->assertNull($row['organization']);
        $this->assertSame(['Open', 'High', (string) $ticket], [$row['status'], $row['priority'], $row['id']], 'that a ticket is there, and its state, are not secret');
        $this->assertStringNotContainsString('delegate', json_encode($hidden), 'not a word of it anywhere in the answer');
        $this->assertStringNotContainsString('TKT-0001', json_encode($hidden));
    }

    public function test_the_list_holds_only_this_projects_live_tickets_in_link_order(): void
    {
        $other = $this->makeSupportProject($this->orgA);
        $a = $this->ticket(['organization_id' => $this->orgA, 'title' => 'First']);
        $b = $this->ticket(['organization_id' => $this->orgA, 'title' => 'Second']);
        $elsewhere = $this->ticket(['organization_id' => $this->orgA, 'title' => 'Elsewhere']);
        $gone = $this->ticket(['organization_id' => $this->orgA, 'title' => 'Deleted later']);
        foreach ([$b, $a, $gone] as $t) {
            $this->link($this->support, $t)->assertStatus(201);
        }
        $this->link($other, $elsewhere)->assertStatus(201);
        DB::table('crm_tickets')->where('id', $gone)->update(['deleted_at' => now()]);

        $titles = array_column($this->api('GET', "support-projects/{$this->support}/tickets", $this->staff)->json('data.tickets'), 'title');

        $this->assertSame(['Second', 'First'], $titles, 'link order; a deleted ticket is gone from the list');
    }

    // ── unlink ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_unlinking_removes_only_the_link_and_is_quiet_when_there_is_none(): void
    {
        $ticket = $this->ticket(['organization_id' => $this->orgA]);
        $other = $this->ticket(['organization_id' => $this->orgA]);
        $this->link($this->support, $ticket)->assertStatus(201);
        $this->link($this->support, $other)->assertStatus(201);
        $counts = $this->worldCounts();

        $this->api('DELETE', "support-projects/{$this->support}/tickets/{$ticket}", $this->staff)->assertOk()->assertJsonPath('data.removed', 1);

        $this->assertSame([$other], DB::table('task_management_project_tickets')->pluck('ticket_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame($counts, $this->worldCounts(), 'the ticket is still there');
        $this->api('DELETE', "support-projects/{$this->support}/tickets/{$ticket}", $this->staff)->assertOk()->assertJsonPath('data.removed', 0);
        // The same ticket can be linked again, to any project of its customer.
        $this->link($this->makeSupportProject($this->orgA), $ticket)->assertStatus(201);
    }

    public function test_unlinking_needs_the_edit_right_and_cannot_reach_another_projects_or_organisations_links(): void
    {
        $ticket = $this->ticket(['organization_id' => $this->orgA]);
        $this->link($this->support, $ticket)->assertStatus(201);
        $viewer = $this->userWith(['view'], ['view'], 'JustViewing');
        $otherProject = $this->makeSupportProject($this->orgA);

        $this->api('DELETE', "support-projects/{$this->support}/tickets/{$ticket}", $viewer)->assertStatus(403);
        $this->api('DELETE', "support-projects/{$otherProject}/tickets/{$ticket}", $this->staff)->assertOk()->assertJsonPath('data.removed', 0);
        $this->api('DELETE', "support-projects/{$this->support}/tickets/{$ticket}", $this->olive)->assertStatus(404);
        $this->assertSame(1, DB::table('task_management_project_tickets')->count(), 'the link is still there');
    }

    // ── the picker ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_picker_offers_open_tickets_of_this_organisation_the_projects_own_customer_first_and_says_where_one_already_is(): void
    {
        $other = $this->makeSupportProject($this->orgB);
        $b = $this->ticket(['organization_id' => $this->orgB, 'title' => 'Of Org B']);
        $a1 = $this->ticket(['organization_id' => $this->orgA, 'title' => 'Of Org A, older']);
        $a2 = $this->ticket(['organization_id' => $this->orgA, 'title' => 'Of Org A, newer']);
        $none = $this->ticket(['organization_id' => null, 'title' => 'Of nobody']);
        $closed = $this->ticket(['organization_id' => $this->orgA, 'status' => 'Closed', 'title' => 'Closed']);
        $deleted = $this->ticket(['organization_id' => $this->orgA, 'title' => 'Deleted', 'deleted_at' => now()]);
        $foreign = $this->ticket(['sub_institute_id' => $this->OTHER_T, 'title' => 'Another organisation\'s']);
        $mine = $this->ticket(['organization_id' => $this->orgA, 'title' => 'Already in this project']);
        $taken = $this->ticket(['organization_id' => $this->orgA, 'title' => 'Already in the other project']);
        $this->link($this->support, $mine)->assertStatus(201);
        $this->link($other, $taken)->assertStatus(422);   // Org A's ticket cannot go to Org B's project ...
        DB::table('task_management_project_tickets')->insert(['sub_institute_id' => $this->T, 'project_id' => $other, 'ticket_id' => $taken, 'created_at' => now(), 'updated_at' => now()]);   // ... but it is linked there (old data)

        $response = $this->api('GET', 'support-projects/ticket-options', $this->staff, ['project_id' => $this->support])->assertOk();

        $titles = array_column($response->json('data.tickets'), 'title');
        $this->assertSame(['Already in the other project', 'Of Org A, newer', 'Of Org A, older', 'Of nobody', 'Of Org B'], $titles, "the project's own customer first, newest first within each group");
        $this->assertNotContains('Closed', $titles);
        $this->assertNotContains('Deleted', $titles);
        $this->assertNotContains('Another organisation\'s', $titles);
        $this->assertNotContains('Already in this project', $titles);

        $rows = collect($response->json('data.tickets'))->keyBy('title');
        $this->assertTrue($rows['Of Org A, newer']['same_customer']);
        $this->assertFalse($rows['Of Org B']['same_customer']);
        $this->assertSame((string) $other, $rows['Already in the other project']['linked_project']['id']);
        $this->assertNull($rows['Of Org A, newer']['linked_project']);
        $this->assertSame(['Org A', 'Org A', 'Org A'], array_slice(array_map(fn ($r) => $r['organization']['name'] ?? null, $response->json('data.tickets')), 0, 3), 'the project\'s own customer comes first');

        $found = $this->api('GET', 'support-projects/ticket-options', $this->staff, ['project_id' => $this->support, 'search' => 'newer'])->json('data.tickets');
        $this->assertSame(['Of Org A, newer'], array_column($found, 'title'));
        $this->assertFalse($response->json('data.capped'));
    }

    public function test_the_picker_needs_both_rights_and_a_project_it_may_see(): void
    {
        $viewOnly = $this->userWith(['view'], ['view'], 'ViewOnly');
        $noTickets = $this->userWith(['view', 'edit'], [], 'NoTickets');

        $this->api('GET', 'support-projects/ticket-options', $viewOnly)->assertStatus(403);
        $this->api('GET', 'support-projects/ticket-options', $noTickets)->assertStatus(403);
        $this->api('GET', 'support-projects/ticket-options', $this->staff, ['project_id' => 987654])->assertStatus(404);
        $this->api('GET', 'support-projects/ticket-options', $this->staff)->assertOk();   // no project named: just the open tickets
    }

    // ── TASK_LINKS_ENABLED on and off ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_with_linked_tasks_off_a_ticket_is_a_row_with_a_state_and_no_task(): void
    {
        $this->assertFalse(LinkedTaskService::enabled());
        $ticket = $this->ticket(['organization_id' => $this->orgA, 'assigned_to' => $this->ann]);
        $this->link($this->support, $ticket)->assertStatus(201);

        $data = $this->api('GET', "support-projects/{$this->support}/tickets", $this->staff)->json('data');

        $this->assertFalse($data['task_links_enabled']);
        $this->assertFalse($data['tickets'][0]['has_task']);
        $this->assertNull($data['tickets'][0]['task_id']);
        $this->assertSame(0, DB::table('task_links')->count());
    }

    public function test_with_linked_tasks_on_the_ticket_task_is_not_filed_in_the_project_and_is_shown_only_to_who_may_see_it(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
        $ticket = $this->ticket(['organization_id' => $this->orgA, 'assigned_to' => $this->ann]);
        $this->link($this->support, $ticket)->assertStatus(201);
        // The support queue picks the ticket up: this is what makes the ticket's one task (the existing claim path).
        $taskId = app(LinkedTaskService::class)->ensure($this->T, $this->YEAR, LinkedTaskService::TICKET, $ticket, $this->ann, $this->ann, ['title' => '[TKT-0001] ticket', 'description' => 'Secret text'])['task_id'];

        $this->assertSame(0, DB::table('task_management_project_tasks')->count(), 'the ticket\'s task is NOT filed in the project: filing would make it visible to everyone');
        $this->assertSame(1, DB::table('task_links')->where('source_type', 'ticket')->where('source_id', $ticket)->count());

        $asStaff = $this->api('GET', "support-projects/{$this->support}/tickets", $this->staff)->json('data');
        $this->assertTrue($asStaff['task_links_enabled']);
        $this->assertFalse($asStaff['tickets'][0]['has_task'], 'the project\'s manager may not see a linked task that is not theirs: so, from where they sit, there is no task');

        $assignee = $this->userWith(['view'], ['view'], 'TheAssignee');
        DB::table('task')->where('id', $taskId)->update(['task_allocated_to' => $assignee]);
        $asAssignee = $this->api('GET', "support-projects/{$this->support}/tickets", $assignee)->json('data');
        $this->assertTrue($asAssignee['tickets'][0]['has_task']);
        $this->assertSame((string) $taskId, $asAssignee['tickets'][0]['task_id']);

        // A deleted task is no task.
        DB::table('task')->where('id', $taskId)->update(['deleted_at' => now()]);
        $this->assertFalse($this->api('GET', "support-projects/{$this->support}/tickets", $assignee)->json('data.tickets.0.has_task'));
    }

    public function test_linking_with_linked_tasks_on_creates_no_task_either(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
        $ticket = $this->ticket(['organization_id' => $this->orgA, 'assigned_to' => $this->ann]);
        $counts = $this->worldCounts();

        $this->link($this->support, $ticket)->assertStatus(201);

        $this->assertSame($counts, $this->worldCounts());
        $this->assertSame(0, DB::table('task_links')->count(), 'assigned, but never picked up: no task yet (H3: a ticket needs no task until it has one)');
    }

    public function test_the_open_ticket_count_of_a_project_counts_linked_open_tickets_only(): void
    {
        $open = $this->ticket(['organization_id' => $this->orgA, 'status' => 'Open']);
        $waiting = $this->ticket(['organization_id' => $this->orgA, 'status' => 'Wait For Response']);
        $closed = $this->ticket(['organization_id' => $this->orgA, 'status' => 'Closed']);
        $deleted = $this->ticket(['organization_id' => $this->orgA, 'status' => 'Open']);
        $unlinked = $this->ticket(['organization_id' => $this->orgA, 'status' => 'Open']);
        foreach ([$open, $waiting, $closed, $deleted] as $t) {
            $this->link($this->support, $t)->assertStatus(201);
        }
        DB::table('crm_tickets')->where('id', $deleted)->update(['deleted_at' => now()]);

        $counts = $this->api('GET', "support-projects/{$this->support}", $this->staff)->assertOk()->json('data.counts');

        $this->assertSame(2, $counts['tickets_open'], 'open and waiting count; closed, deleted and unlinked do not');
    }
}
