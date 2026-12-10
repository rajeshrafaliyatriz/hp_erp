<?php

namespace Tests\Feature;

use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The plain task list (GET /task-management/tasks) and the search box (GET /task-management/search): who may see a task that stands for a CRM record or a ticket, and where it came
 * from (Docs/task-integration/CONTRACT.md C10.1 and C10.4; audit AU1 A15 and A16, AU3 F1).
 *
 * Both readers are open to every signed-in person of the organisation, and both used to match the search text against the DESCRIPTION, which for a mirrored task is the CRM record's
 * text (an e-mail address, a phone number). What must hold:
 *  - a linked task the caller may not see is simply ABSENT, so a search on its description finds nothing (the match is no oracle for who is talking to whom);
 *  - the assignee, the person who gave it, the assignee's manager and a privileged viewer see it; anyone sees it once it is on a project; a PRIVATE one only the assignee and a privileged viewer;
 *  - a task made by hand is shown to a colleague as it always was, and with linked tasks off nothing is hidden;
 *  - every row says where it came from: `source` with its `kind`, or null.
 */
class TaskListAndSearchVisibilityTest extends TestCase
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

    private function listing(string $query, int $as)
    {
        return $this->api('GET', 'tasks?' . $query, $as)->assertOk();
    }

    private function search(string $term, int $as)
    {
        return $this->api('GET', 'search?q=' . urlencode($term), $as)->assertOk();
    }

    // ── the list ─────────────────────────────────────────────────────────────────

    public function test_the_list_shows_a_linked_task_only_to_the_people_who_may_see_it(): void
    {
        $lead = $this->crmTask('lead');
        $plain = $this->task();

        foreach ([$this->ann => 'the assignee', $this->dan => 'the person who gave it', $this->cat => "the assignee's manager", $this->admin => 'a privileged viewer'] as $viewer => $who) {
            $this->assertContains((string) $lead, $this->ids($this->listing('', $viewer)), "{$who} sees it");
        }
        $asBob = $this->ids($this->listing('', $this->bob));
        $this->assertNotContains((string) $lead, $asBob, 'a colleague with nothing to do with it does not');
        $this->assertContains((string) $plain, $asBob, 'but a task made by hand is still listed to him');
    }

    public function test_searching_the_list_by_what_is_inside_a_hidden_description_finds_nothing(): void
    {
        $this->crmTask('lead');   // description: "Email: maria@secret.test"

        $this->assertSame([], $this->ids($this->listing('search=secret.test', $this->bob)), 'no oracle: not even a match on the e-mail address');
        $this->assertSame([], $this->ids($this->listing('search=' . urlencode('Follow up lead'), $this->bob)), 'nor on the title');
        $this->assertCount(1, $this->ids($this->listing('search=secret.test', $this->ann)), 'the people who may see it still find it');
    }

    public function test_a_task_on_a_project_is_listed_to_everybody_and_a_private_one_to_nobody_but_its_assignee(): void
    {
        $project = (int) DB::table('task_management_projects')->insertGetId(['name' => 'G2G', 'sub_institute_id' => $this->T, 'syear' => '2025', 'created_by' => $this->admin]);
        $onProject = $this->crmTask('lead');
        DB::table('task_management_project_tasks')->insert(['project_id' => $project, 'task_id' => $onProject]);
        $private = $this->crmTask('lead', ['visibility' => 'PRIVATE']);
        DB::table('task_management_project_tasks')->insert(['project_id' => $project, 'task_id' => $private]);

        $asBob = $this->ids($this->listing('', $this->bob));
        $this->assertContains((string) $onProject, $asBob);
        $this->assertNotContains((string) $private, $asBob);
        $this->assertContains((string) $private, $this->ids($this->listing('', $this->ann)));
        $this->assertContains((string) $private, $this->ids($this->listing('', $this->admin)));
        $this->assertNotContains((string) $private, $this->ids($this->listing('', $this->dan)), 'not even the person who gave it');
    }

    public function test_every_row_says_where_it_came_from(): void
    {
        $ongoing = $this->ongoingTask();
        $lead = $this->crmTask('lead');
        $plain = $this->task();

        $rows = collect($this->listing('', $this->admin)->json('data.tasks'))->keyBy('id');

        $this->assertSame('ongoing', $rows[(string) $ongoing]['source']['kind']);
        $this->assertSame('organization', $rows[(string) $ongoing]['source']['type']);
        $this->assertSame('action', $rows[(string) $lead]['source']['kind']);
        $this->assertNull($rows[(string) $plain]['source']);
        $this->assertNull($rows[(string) $ongoing]['due_date'], 'a responsibility has no due date');
    }

    // ── the search ───────────────────────────────────────────────────────────────

    public function test_search_does_not_find_a_linked_task_the_caller_may_not_see(): void
    {
        $lead = $this->crmTask('lead');
        $plain = $this->task(['task_title' => 'Follow up the cables', 'task_description' => 'Order them']);

        $asBob = $this->search('Follow up', $this->bob)->json('data.tasks');
        $this->assertSame([(string) $plain], array_column($asBob, 'id'), 'the colleague finds the plain task and not the lead');
        $this->assertSame([], $this->search('maria@secret', $this->bob)->json('data.tasks'), 'and a match on the description is no oracle');

        foreach ([$this->ann, $this->dan, $this->cat, $this->admin] as $viewer) {
            $this->assertContains((string) $lead, array_column($this->search('maria@secret', $viewer)->json('data.tasks'), 'id'));
        }
    }

    public function test_search_results_say_where_each_task_came_from(): void
    {
        $ongoing = $this->ongoingTask(['task_title' => 'Manage account: Zeta Corp']);
        $plain = $this->task(['task_title' => 'Zeta cables']);

        $rows = collect($this->search('Zeta', $this->admin)->json('data.tasks'))->keyBy('id');

        $this->assertSame('ongoing', $rows[(string) $ongoing]['source']['kind']);
        $this->assertNull($rows[(string) $plain]['source']);
        $this->assertNull($rows[(string) $ongoing]['due_date']);
    }

    public function test_search_still_finds_projects_and_people_for_everybody(): void
    {
        DB::table('task_management_projects')->insert(['name' => 'Zeta rollout', 'code' => null, 'sub_institute_id' => $this->T, 'syear' => '2025']);
        $this->crmTask('lead', ['task_title' => 'Zeta hidden lead']);

        $body = $this->search('Zeta', $this->bob)->json('data');

        $this->assertSame([], $body['tasks']);
        $this->assertSame(['Zeta rollout'], array_column($body['projects'], 'name'));
    }

    // ── the switch ───────────────────────────────────────────────────────────────

    public function test_with_linked_tasks_off_nothing_is_hidden_and_nothing_has_a_source(): void
    {
        $lead = $this->crmTask('lead');
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();

        $rows = $this->listing('', $this->bob)->json('data.tasks');
        $this->assertSame([(string) $lead], array_column($rows, 'id'));
        $this->assertNull($rows[0]['source']);
        $this->assertSame([(string) $lead], array_column($this->search('maria@secret', $this->bob)->json('data.tasks'), 'id'));
    }
}
