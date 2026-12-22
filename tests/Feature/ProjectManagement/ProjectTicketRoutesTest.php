<?php

namespace Tests\Feature\ProjectManagement;

use App\Services\TaskManagement\SupportProjects;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * Project Management merge, Track A, 3.3 and D6: the tickets of a project under Project Management (`/task-management/projects/{id}/tickets`, `.../tickets/{ticketId}`,
 * `/task-management/projects/ticket-options`). They work on a project of either kind, are gated by `task.permission:project.manage` (and the Tickets view right to read ticket text) and by
 * NOTHING on the Support Projects row, read like the project (its visibility, "not found" for another organisation), and leave the Support routes exactly as they were.
 *
 *   hana    privileged by a role the Support Projects migration granted nothing: NO right on the Support Projects row at all; holds Tickets view
 *   admin   privileged (the Administrator's profile); holds Tickets view
 *   pm      the plain-role manager of the Customer implementation: may read, and is turned away from writing by the route's tier (project.manage), as she is from editing the project
 *   bob     a colleague with no part in anything
 */
class ProjectTicketRoutesTest extends TestCase
{
    use SpliceWorld;

    private int $org;
    private int $other;       // another customer
    private int $standard;    // a main project WITH a customer
    private int $support;     // a Customer implementation
    private int $ticket;
    private int $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();
        $this->org = $this->org(null, 'Acme Ltd');
        $this->other = $this->org(null, 'Other Ltd');
        $this->standard = $this->project(['name' => 'Main project', 'crm_organization_id' => $this->org, 'created_by' => $this->admin, 'manager_id' => $this->pm]);
        $this->support = $this->project(['name' => 'Acme rollout', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'parent_project_id' => $this->standard, 'created_by' => $this->creator, 'manager_id' => $this->pm]);
        $this->ticket = $this->ticket(['organization_id' => $this->org, 'title' => 'Branch switch says the delegate record is inconsistent']);
        $this->second = $this->ticket(['organization_id' => $this->org, 'title' => 'Second ticket']);
        // Both privileged profiles may read tickets; neither holds anything on the Support Projects row but the Administrator's (the migration's grant).
        $this->grantMenu($this->P_PRIVILEGED, SupportProjects::TICKETS_LINK, ['view']);
        $this->grantMenu($this->P_PRIVILEGED_ELSE, SupportProjects::TICKETS_LINK, ['view']);
        DB::table('tblgroupwise_rights_g2g')->whereIn('menu_id', DB::table('tblmenumaster_g2g')->where('access_link', SupportProjects::MENU_LINK)->pluck('id'))->delete();
        \Illuminate\Support\Facades\Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    private function linked(int $project): array
    {
        return DB::table('task_management_project_tickets')->where('project_id', $project)->orderBy('id')->pluck('ticket_id')->map(fn ($v) => (int) $v)->all();
    }

    private function link(int $project, int $ticket): void
    {
        DB::table('task_management_project_tickets')->insert(['sub_institute_id' => $this->T, 'project_id' => $project, 'ticket_id' => $ticket, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ── who may link and unlink ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_privileged_person_with_no_right_on_the_support_projects_row_links_lists_and_unlinks_on_both_kinds_of_project(): void
    {
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->whereIn('menu_id', DB::table('tblmenumaster_g2g')->where('access_link', SupportProjects::MENU_LINK)->pluck('id'))->count(), 'nobody holds anything on that row in this world');

        foreach ([$this->standard, $this->support] as $project) {
            $options = $this->api('GET', 'task-management/projects/ticket-options', $this->hana, ['project_id' => $project]);
            $options->assertOk();
            $this->assertEqualsCanonicalizing([(string) $this->ticket, (string) $this->second], array_column($options->json('data.tickets'), 'id'));

            $this->api('POST', "task-management/projects/{$project}/tickets", $this->hana, ['ticket_id' => $this->ticket])->assertStatus(201)->assertJsonPath('data.already_linked', false);
            $this->assertSame([$this->ticket], $this->linked($project));

            $list = $this->api('GET', "task-management/projects/{$project}/tickets", $this->hana);
            $list->assertOk();
            $this->assertSame([(string) $this->ticket], array_column($list->json('data.tickets'), 'id'));
            $this->assertTrue($list->json('data.viewer.can_read_ticket_text'));
            $this->assertSame('Branch switch says the delegate record is inconsistent', $list->json('data.tickets.0.title'));

            $this->api('DELETE', "task-management/projects/{$project}/tickets/{$this->ticket}", $this->hana)->assertOk()->assertJsonPath('data.removed', 1);
            $this->assertSame([], $this->linked($project));
        }
    }

    public function test_the_gates_are_the_tier_of_the_project_and_the_right_to_read_tickets_nothing_on_the_support_projects_row(): void
    {
        $this->link($this->support, $this->ticket);

        // Not privileged: turned away by the tier, whatever she is to the project (its manager), and even with the Tickets right.
        $this->grantMenu($this->P_PLAIN, SupportProjects::TICKETS_LINK, ['view']);
        $this->api('POST', "task-management/projects/{$this->support}/tickets", $this->pm, ['ticket_id' => $this->second])->assertStatus(403)->assertJsonPath('message', 'You do not have permission to perform this action.');
        $this->api('DELETE', "task-management/projects/{$this->support}/tickets/{$this->ticket}", $this->pm)->assertStatus(403);
        $this->api('GET', 'task-management/projects/ticket-options', $this->pm, ['project_id' => $this->support])->assertStatus(403);
        $this->assertSame([$this->ticket], $this->linked($this->support), 'nothing was written');

        // Privileged, but without the Tickets view right: link and the picker are refused (the picker shows ticket text), unlinking is not (it reads none).
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->P_PRIVILEGED_ELSE)->delete();
        \Illuminate\Support\Facades\Cache::flush();
        $this->api('POST', "task-management/projects/{$this->support}/tickets", $this->hana, ['ticket_id' => $this->second])->assertStatus(403)->assertJsonPath('message', 'Your role does not have access to this screen.');
        $this->api('GET', 'task-management/projects/ticket-options', $this->hana, ['project_id' => $this->support])->assertStatus(403);
        $this->assertSame([$this->ticket], $this->linked($this->support));
        $this->api('DELETE', "task-management/projects/{$this->support}/tickets/{$this->ticket}", $this->hana)->assertOk();
        $this->assertSame([], $this->linked($this->support));
    }

    public function test_a_read_follows_the_project_not_a_right_and_a_person_without_the_tickets_right_sees_that_a_ticket_is_there_and_not_what_it_says(): void
    {
        $this->link($this->standard, $this->ticket);
        $this->link($this->support, $this->second);

        // Anybody of the organisation reads a main project's tickets; the text only with the Tickets right.
        $bob = $this->api('GET', "task-management/projects/{$this->standard}/tickets", $this->bob);
        $bob->assertOk();
        $this->assertTrue($bob->json('data.tickets.0.redacted'));
        $this->assertNull($bob->json('data.tickets.0.title'));
        $this->assertFalse($bob->json('data.viewer.can_read_ticket_text'));

        // The manager of the Customer implementation reads its tickets (no right on any row); a colleague does not even find it.
        $this->api('GET', "task-management/projects/{$this->support}/tickets", $this->pm)->assertOk()->assertJsonPath('data.tickets.0.id', (string) $this->second);
        $this->api('GET', "task-management/projects/{$this->support}/tickets", $this->bob)->assertStatus(404)->assertJsonPath('message', 'Project not found.');
        $this->api('GET', "task-management/projects/{$this->support}/tickets", $this->hana)->assertOk();
    }

    // ── another organisation's id is "not found", never "forbidden" ────────────────────────────────────────────────────────────────────

    public function test_another_organisations_project_or_ticket_is_not_found(): void
    {
        $theirs = $this->project(['sub_institute_id' => $this->OTHER_T, 'name' => 'Theirs', 'created_by' => $this->olive, 'manager_id' => $this->olive]);
        $theirOrg = $this->org($this->OTHER_T, 'Their customer');
        $theirTicket = $this->ticket(['sub_institute_id' => $this->OTHER_T, 'organization_id' => $theirOrg]);
        $lastYear = $this->project(['syear' => '2024', 'name' => 'Last year']);

        foreach ([$theirs, $lastYear, 987654] as $project) {
            $this->api('GET', "task-management/projects/{$project}/tickets", $this->hana)->assertStatus(404);
            $this->api('POST', "task-management/projects/{$project}/tickets", $this->hana, ['ticket_id' => $this->ticket])->assertStatus(404);
            $this->api('DELETE', "task-management/projects/{$project}/tickets/{$this->ticket}", $this->hana)->assertStatus(404);
            $this->api('GET', 'task-management/projects/ticket-options', $this->hana, ['project_id' => $project])->assertStatus(404);
        }
        // Another organisation's ticket on my project.
        $this->api('POST', "task-management/projects/{$this->standard}/tickets", $this->hana, ['ticket_id' => $theirTicket])->assertStatus(404)->assertJsonPath('message', 'Ticket not found.');
        // And their own privileged person on my project (her profile needs the Tickets right to get past the gate).
        $this->grantMenu($this->P_OTHER_PRIVILEGED, SupportProjects::TICKETS_LINK, ['view']);
        $this->api('POST', "task-management/projects/{$this->standard}/tickets", $this->olive, ['ticket_id' => $this->ticket])->assertStatus(404);
        $this->api('GET', "task-management/projects/{$this->standard}/tickets", $this->olive)->assertStatus(404);
        $this->assertSame([], $this->linked($this->standard));
        $this->assertSame(0, DB::table('task_management_project_tickets')->count());
        // The picker never offers another organisation's ticket.
        $this->assertNotContains((string) $theirTicket, array_column($this->api('GET', 'task-management/projects/ticket-options', $this->hana)->json('data.tickets'), 'id'));
    }

    // ── the rules of linking are the ones they were ──────────────────────────────────────────────────────────────────────────────────────

    public function test_the_rules_of_linking_are_the_same_as_the_support_doors(): void
    {
        $elsewhere = $this->ticket(['organization_id' => $this->other]);
        $nobody = $this->ticket(['organization_id' => null]);
        $archived = $this->project(['name' => 'Done', 'crm_organization_id' => $this->org, 'status' => 'ARCHIVED', 'archived_at' => now()]);

        $this->api('POST', "task-management/projects/{$this->support}/tickets", $this->hana, ['ticket_id' => $elsewhere])->assertStatus(422)->assertJsonPath('message', 'This ticket belongs to Other Ltd, and this project is for Acme Ltd.');
        $this->api('POST', "task-management/projects/{$this->support}/tickets", $this->hana, ['ticket_id' => $nobody])->assertStatus(201);
        $this->api('POST', "task-management/projects/{$archived}/tickets", $this->hana, ['ticket_id' => $this->ticket])->assertStatus(422)->assertJsonPath('message', 'That project is archived, so tickets cannot be linked to it.');
        $this->api('POST', "task-management/projects/{$this->support}/tickets", $this->hana, ['ticket_id' => 987654])->assertStatus(404)->assertJsonPath('message', 'Ticket not found.');
        $this->api('POST', "task-management/projects/{$this->support}/tickets", $this->hana, ['ticket_id' => 'x'])->assertStatus(422);
        $this->api('POST', "task-management/projects/{$this->support}/tickets", $this->hana, [])->assertStatus(422);

        // A ticket belongs to one project: linking it again to the same one is a no-op, to another is refused with that project's name.
        $this->api('POST', "task-management/projects/{$this->support}/tickets", $this->hana, ['ticket_id' => $this->ticket])->assertStatus(201);
        $this->api('POST', "task-management/projects/{$this->support}/tickets", $this->hana, ['ticket_id' => $this->ticket])->assertStatus(200)->assertJsonPath('data.already_linked', true);
        $this->api('POST', "task-management/projects/{$this->standard}/tickets", $this->hana, ['ticket_id' => $this->ticket])->assertStatus(422)->assertJsonPath('message', 'This ticket is already linked to Acme rollout.');
        $this->assertSame([$nobody, $this->ticket], $this->linked($this->support));
        // The picker says where a linked ticket already is, and leaves out the ones already on this project.
        $offered = collect($this->api('GET', 'task-management/projects/ticket-options', $this->hana, ['project_id' => $this->standard])->json('data.tickets'))->keyBy('id');
        $this->assertSame('Acme rollout', $offered[(string) $this->ticket]['linked_project']['name']);
        $this->assertArrayNotHasKey((string) $this->ticket, collect($this->api('GET', 'task-management/projects/ticket-options', $this->hana, ['project_id' => $this->support])->json('data.tickets'))->keyBy('id'));

        // Unlinking is idempotent and touches only the link.
        $this->api('DELETE', "task-management/projects/{$this->support}/tickets/{$this->ticket}", $this->hana)->assertOk()->assertJsonPath('data.removed', 1);
        $this->api('DELETE', "task-management/projects/{$this->support}/tickets/{$this->ticket}", $this->hana)->assertOk()->assertJsonPath('data.removed', 0)->assertJsonPath('message', 'That ticket was not linked to this project.');
        $this->assertSame(1, DB::table('crm_tickets')->where('id', $this->ticket)->count(), 'the ticket itself is still there');
    }

    public function test_the_static_paths_are_not_taken_for_ids(): void
    {
        $this->api('GET', 'task-management/projects/ticket-options', $this->hana)->assertOk();
        $this->api('GET', 'task-management/projects/implementation-options', $this->hana)->assertOk();
        $this->api('GET', 'task-management/projects/options', $this->hana)->assertOk()->assertJsonStructure(['data' => ['users', 'departments', 'tasks']]);
    }

    // ── the Support routes are what they were ────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_support_routes_still_ask_for_the_support_projects_right_and_for_a_customer_implementation(): void
    {
        // Hana has no right on the Support Projects row: the old door is shut to her, the new one is not.
        $this->api('GET', "support-projects/{$this->support}/tickets", $this->hana)->assertStatus(403);
        $this->api('POST', "support-projects/{$this->support}/tickets", $this->hana, ['ticket_id' => $this->ticket])->assertStatus(403);
        $this->api('POST', "task-management/projects/{$this->support}/tickets", $this->hana, ['ticket_id' => $this->ticket])->assertStatus(201);

        // A holder of the right reads and links through the old door, and a main project is not found there (as before) though the new door serves it.
        $this->grantMenu($this->P_SUPPORT_VIEW, SupportProjects::MENU_LINK, ['view', 'edit']);
        $this->grantMenu($this->P_SUPPORT_VIEW, SupportProjects::TICKETS_LINK, ['view']);
        $this->api('GET', "support-projects/{$this->support}/tickets", $this->rita)->assertOk()->assertJsonPath('data.tickets.0.id', (string) $this->ticket);
        $this->api('POST', "support-projects/{$this->support}/tickets", $this->rita, ['ticket_id' => $this->second])->assertStatus(201);
        $this->api('GET', "support-projects/{$this->standard}/tickets", $this->rita)->assertStatus(404);
        $this->api('GET', "task-management/projects/{$this->standard}/tickets", $this->rita)->assertOk();
        $this->assertSame([$this->ticket, $this->second], $this->linked($this->support));
    }
}
