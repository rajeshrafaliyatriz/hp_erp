<?php

namespace Tests\Feature\ProjectManagement;

use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * Project Management merge, Track A, 3.4: `types[]`, the lenses (project, personal, assigned, ticket, event, milestone), OR-combined. A task row carries `types`, every lens it has; filtering
 * SELECTS and never duplicates, so one task id is one row however many lenses it has. The rows that are not tasks carry their own lens.
 *
 * The fixture (linked tasks on), Ann looking at everything she may see:
 *   filedGiven    filed in the project, given by Dan                   project + assigned
 *   filedOwn      filed in the project, given and made by Ann          project
 *   filedTicket   filed in the project, the task of a ticket (Dan's)   project + assigned + ticket
 *   freeOwn       filed in none, given and made by Ann                 personal
 *   freeGiven     filed in none, given and made by Dan                 assigned
 *   freeTicket    filed in none, the task of a ticket (made by Dan)    assigned + ticket
 *   freeEvent     filed in none, the task of a calendar event (Ann's)  personal + event
 * and a milestone row and an event row of the project. (There are no ticket rows: a ticket is drawn as the task that stands for it, through the `ticket` lens.)
 */
class GanttTypesLensTest extends TestCase
{
    use SpliceWorld;

    private int $project;
    private int $filedGiven;
    private int $filedOwn;
    private int $freeOwn;
    private int $freeGiven;
    private int $freeTicket;
    private int $freeEvent;
    private int $filedTicket;
    private int $milestone;
    private int $eventRow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();

        $org = $this->org();
        $this->project = $this->project(['name' => 'Rollout', 'crm_organization_id' => $this->org(), 'created_by' => $this->admin, 'manager_id' => $this->ann]);
        $this->filedGiven = $this->task(['task_title' => 'Filed, given']);
        $this->fileTask($this->project, $this->filedGiven);
        $this->filedOwn = $this->task(['task_title' => 'Filed, own', 'task_allocated' => $this->ann, 'created_by' => $this->ann]);
        $this->fileTask($this->project, $this->filedOwn);
        $this->freeOwn = $this->task(['task_title' => 'Free, own', 'task_allocated' => $this->ann, 'created_by' => $this->ann]);
        $this->freeGiven = $this->task(['task_title' => 'Free, given']);
        $this->freeTicket = $this->task(['task_title' => 'Free, a ticket\'s']);
        $looseTicket = $this->ticket(['organization_id' => $org]);
        $this->link($this->freeTicket, LinkedTaskService::TICKET, $looseTicket);
        $this->freeEvent = $this->task(['task_title' => 'Free, an event\'s', 'task_allocated' => $this->ann, 'created_by' => $this->ann]);
        $looseEvent = (int) DB::table('task_management_calendar_events')->insertGetId([
            'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'title' => 'Event behind a task', 'start_at' => '2026-12-18 10:00:00', 'end_at' => '2026-12-18 11:00:00', 'all_day' => 0,
            'status' => 'Planned', 'visibility' => 'PUBLIC', 'owner_id' => $this->ann, 'linked_type' => 'PROJECT', 'linked_id' => $this->project, 'created_by' => $this->ann, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->link($this->freeEvent, LinkedTaskService::EVENT, $looseEvent);

        $this->filedTicket = $this->task(['task_title' => 'Filed, a ticket\'s']);
        $this->fileTask($this->project, $this->filedTicket);
        $this->link($this->filedTicket, LinkedTaskService::TICKET, $this->ticket(['organization_id' => $org]));
        $this->milestone = $this->milestoneRow($this->project, 'Go live', $this->admin);
        $this->eventRow = (int) DB::table('task_management_calendar_events')->insertGetId([
            'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'title' => 'Workshop', 'start_at' => '2026-12-19 10:00:00', 'end_at' => '2026-12-19 11:00:00', 'all_day' => 0,
            'status' => 'Planned', 'visibility' => 'PUBLIC', 'owner_id' => $this->ann, 'linked_type' => 'PROJECT', 'linked_id' => $this->project, 'created_by' => $this->ann, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    private function feed(array $query = []): array
    {
        $response = $this->api('GET', 'task-management/gantt', $this->ann, $query + ['all_visible' => 1, 'include' => 'milestones,unfiled,events']);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->json('data');
    }

    /** @return list<string> */
    private function content(array $feed): array
    {
        return array_values(array_filter(array_column($feed['rows'], 'key'), fn ($k) => ! str_starts_with($k, 'project:') && ! str_starts_with($k, 'group:')));
    }

    public function test_every_task_row_carries_every_lens_it_has_and_the_other_rows_carry_their_own(): void
    {
        $by = array_column($this->feed()['rows'], null, 'key');
        $types = fn (int $id) => $by["task:{$id}"]['types'];

        $this->assertEqualsCanonicalizing(['project', 'assigned'], $types($this->filedGiven));
        $this->assertEqualsCanonicalizing(['project', 'assigned', 'ticket'], $types($this->filedTicket), 'a ticket\'s task that is filed in a project is a task row of that project with the ticket lens');
        $this->assertSame(['project'], $types($this->filedOwn));
        $this->assertSame(['personal'], $types($this->freeOwn));
        $this->assertSame(['assigned'], $types($this->freeGiven));
        $this->assertEqualsCanonicalizing(['assigned', 'ticket'], $types($this->freeTicket));
        $this->assertEqualsCanonicalizing(['personal', 'event'], $types($this->freeEvent));
        $this->assertSame([], array_values(array_filter(array_keys($by), fn ($k) => str_starts_with($k, 'ticket:'))), 'no ticket rows');
        $this->assertSame(['milestone'], $by["milestone:{$this->milestone}"]['types']);
        $this->assertCount(1, array_filter(array_keys($by), fn ($k) => str_starts_with($k, 'event:')), 'the event of a task is the task; the workshop is the only event row');
        $this->assertSame(['event'], $by["event:{$this->eventRow}"]['types']);
    }

    public function test_the_lenses_select_and_are_combined_with_or(): void
    {
        $this->assertSame(["task:{$this->freeOwn}"], array_values(array_filter($this->content($this->feed(['types' => ['personal']])), fn ($k) => $k === "task:{$this->freeOwn}")));
        $this->assertEqualsCanonicalizing(["task:{$this->freeOwn}", "task:{$this->freeEvent}"], $this->content($this->feed(['types' => ['personal']])));
        $this->assertEqualsCanonicalizing(["task:{$this->filedGiven}", "task:{$this->freeGiven}", "task:{$this->freeTicket}", "task:{$this->filedTicket}"], $this->content($this->feed(['types' => ['assigned']])));
        $this->assertEqualsCanonicalizing(["task:{$this->filedGiven}", "task:{$this->filedOwn}", "task:{$this->filedTicket}"], $this->content($this->feed(['types' => ['project']])));
        $this->assertEqualsCanonicalizing(["task:{$this->freeTicket}", "task:{$this->filedTicket}"], $this->content($this->feed(['types' => ['ticket']])));
        $this->assertEqualsCanonicalizing(["task:{$this->freeEvent}", "event:{$this->eventRow}"], $this->content($this->feed(['types' => ['event']])));
        $this->assertSame(["milestone:{$this->milestone}"], $this->content($this->feed(['types' => ['milestone']])));
        // OR: the union of two lenses.
        $this->assertEqualsCanonicalizing(["milestone:{$this->milestone}", "task:{$this->freeOwn}", "task:{$this->freeEvent}"], $this->content($this->feed(['types' => ['milestone', 'personal']])));
        $this->assertEqualsCanonicalizing(["task:{$this->filedGiven}", "task:{$this->filedOwn}", "task:{$this->filedTicket}", "task:{$this->freeGiven}", "task:{$this->freeTicket}"], $this->content($this->feed(['types' => 'project,assigned'])), 'a comma list is a list');
    }

    public function test_one_task_is_one_row_however_many_lenses_it_has(): void
    {
        $feed = $this->feed(['types' => ['project', 'assigned', 'ticket', 'personal', 'event']]);
        $ids = array_column(array_filter($feed['rows'], fn ($r) => $r['kind'] === 'task'), 'id');

        $this->assertSame(array_unique($ids), $ids, 'no task id twice');
        $this->assertCount(7, $ids);
        $this->assertCount(1, array_filter($ids, fn ($id) => (int) $id === $this->filedGiven), 'a task with two lenses that were both asked for is one row');
    }

    public function test_the_groups_and_projects_follow_what_is_left(): void
    {
        $this->assertSame(["project:{$this->project}", "group:person:{$this->ann}"], array_values(array_filter(array_column($this->feed()['rows'], 'key'), fn ($k) => str_starts_with($k, 'project:') || str_starts_with($k, 'group:'))));

        $onlyMilestones = array_column($this->feed(['types' => ['milestone']])['rows'], 'key');
        $this->assertSame(["project:{$this->project}", "milestone:{$this->milestone}"], $onlyMilestones, 'no unfiled task has the milestone lens: no group');
        $onlyPersonal = array_column($this->feed(['types' => ['personal']])['rows'], 'key');
        $this->assertNotContains("project:{$this->project}", $onlyPersonal, 'a project with nothing of that lens is left out when it was not named');
        $this->assertContains("group:person:{$this->ann}", $onlyPersonal);
    }

    public function test_a_lens_that_does_not_exist_is_refused(): void
    {
        $this->api('GET', 'task-management/gantt', $this->ann, ['all_visible' => 1, 'types' => ['private']])->assertStatus(422);
        $this->api('GET', 'task-management/gantt', $this->ann, ['all_visible' => 1, 'types' => ['PROJECT']])->assertOk();
    }

    public function test_a_call_without_types_has_no_types_key_on_its_task_rows_unless_the_unified_timeline_was_asked_for(): void
    {
        $legacy = $this->api('GET', 'task-management/gantt', $this->admin, ['project_id' => $this->project])->json('data.rows');
        foreach ($legacy as $row) {
            $this->assertArrayNotHasKey('types', $row);
        }
    }
}
