<?php

namespace Tests\Feature\ProjectManagement;

use App\Services\TaskManagement\GanttFeedService;
use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * Project Management merge (compatibility): a call that asks for none of the unified-timeline parts is answered EXACTLY as it was before, row for row and key for key.
 *
 * The oracle is a golden file (`golden/gantt-legacy-answers.json`), for twenty calls by five different viewers over one world that holds every kind of row the plain feed can draw: nested
 * workstreams, a task in two projects, a private task, subtasks, a calendar-event task, edges of all four kinds, milestones, tasks that stand for tickets, an archived project. The feed
 * must answer each call with the same JSON, whether it is asked through the service or through the route.
 *
 * HISTORY OF THE FILE. It was first written (22 Dec 2026) by the feed as it stood before the unified timeline, and held ticket rows, `project_kind` on every project row, and the
 * Support Projects nested under their main project. When the Support Projects sub-module was removed (the same day, owner decision) the file was written again, from this same world
 * with its Support kinds taken out, and checked field by field against the first one (see the progress file of docs/project-management-merge): the only differences are the ones the removal
 * makes: no `ticket` rows, no `project_kind` key, no project nested under another (every project is a root, in name order), every project visible to every viewer of its organisation. A
 * second change of an answer needs the same reasoning written down, not a regeneration.
 *
 * Two things are DELIBERATELY not in this file: the status filter folds the three spellings of "in progress" (the world has one task of each other status, none of the three), and a call
 * that names `all_visible`, `workstream_id`, `types` or `include=unfiled|events` gets the unified timeline (the other tests of this folder).
 */
class GanttBackwardCompatibilityTest extends TestCase
{
    use SpliceWorld;

    private const GOLDEN = __DIR__ . '/golden/gantt-legacy-answers.json';

    /** @var array<string,int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
        $this->buildWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    private function buildWorld(): void
    {
        $org = $this->org(null, 'Acme Ltd');
        $dept = DB::table('hrms_departments')->insertGetId(['department' => 'Dept One', 'sub_institute_id' => $this->T]);
        DB::table('tbluser')->where('id', $this->ann)->update(['department_id' => $dept]);
        $this->id['dept'] = (int) $dept;

        $m = $this->project(['name' => 'Main project', 'start_date' => '2026-12-01', 'due_date' => '2027-02-28', 'manager_id' => $this->pm]);
        $s1 = $this->project(['name' => 'A rollout', 'crm_organization_id' => $org, 'created_by' => $this->creator, 'manager_id' => $this->pm, 'start_date' => '2026-12-10', 'due_date' => '2027-03-31']);
        $s2 = $this->project(['name' => 'B rollout', 'crm_organization_id' => $org, 'created_by' => $this->sponsor, 'manager_id' => $this->sponsor]);
        $s3 = $this->project(['name' => 'C rollout (archived)', 'crm_organization_id' => $org, 'status' => 'ARCHIVED', 'archived_at' => now(), 'created_by' => $this->pm, 'manager_id' => $this->pm]);
        $n = $this->project(['name' => 'Another project', 'manager_id' => $this->ann]);
        $this->id += ['m' => $m, 's1' => $s1, 's2' => $s2, 's3' => $s3, 'n' => $n];
        $this->addMember($s1, $this->member);

        $w1 = $this->workstream($m, 'Design', ['sort_order' => 1, 'start_date' => '2026-12-01']);
        $w1a = $this->workstream($m, 'Design screens', ['parent_id' => $w1, 'sort_order' => 2]);
        $w2 = $this->workstream($m, 'Build', ['sort_order' => 3]);
        $v1 = $this->workstream($s1, 'Rollout steps');
        $this->workstream($s2, 'Empty stream');

        $t = fn (string $title, array $over = []) => $this->task(['task_title' => $title] + $over);
        $this->id['t1'] = $t('Plan', ['task_date' => '2026-12-18', 'planned_start_date' => '2026-12-14']);
        $this->id['t2'] = $t('Build it', ['task_date' => '2026-12-24', 'status' => 'IN-PROGRESS', 'time_start' => '09:00', 'time_end' => '10:00']);
        $this->id['t3'] = $t('Review', ['task_date' => '2026-12-10', 'status' => 'COMPLETED']);
        $this->id['t4'] = $t('Undated', ['task_date' => null]);
        $this->id['t5'] = $t('Private', ['visibility' => 'PRIVATE', 'task_allocated_to' => $this->bob]);
        $this->id['t6'] = $t('With subtasks', ['task_date' => '2027-01-08']);
        $this->id['t7'] = $t('In two projects', ['task_date' => '2026-12-30']);
        $this->id['t8'] = $t('Follow-up call', ['task_date' => '2026-12-17']);
        $this->id['s1a'] = $t('Rollout step one', ['task_date' => '2026-12-19', 'planned_start_date' => '2026-12-15', 'task_allocated_to' => $this->member]);
        $this->id['s1b'] = $t('Rollout step two (late)', ['task_date' => '2026-12-05', 'task_allocated_to' => $this->member]);
        $this->id['s2a'] = $t('Other rollout work', ['task_date' => '2026-12-20']);
        $this->id['na'] = $t('Another project work', ['task_date' => '2026-12-21', 'task_allocated_to' => $this->bob, 'status' => 'ON HOLD']);
        $this->id['free'] = $t('Not in any project');
        foreach (['t1' => [$m, $w1], 't2' => [$m, $w1a], 't3' => [$m, $w2], 't4' => [$m, null], 't5' => [$m, null], 't6' => [$m, null], 't7' => [$m, null], 't8' => [$m, $w2],
            's1a' => [$s1, $v1], 's1b' => [$s1, null], 's2a' => [$s2, null], 'na' => [$n, null]] as $key => [$project, $ws]) {
            $this->fileTask($project, $this->id[$key], $ws);
        }
        $this->fileTask($s1, $this->id['t7']);
        foreach ([$this->id['t6']] as $task) {
            foreach ([['One', 1], ['Two', 0]] as [$title, $done]) {
                DB::table('task_management_subtasks')->insert(['sub_institute_id' => $this->T, 'task_id' => $task, 'title' => $title, 'is_done' => $done, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        $event = (int) DB::table('task_management_calendar_events')->insertGetId([
            'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'title' => 'Call', 'start_at' => '2026-12-17 10:00:00', 'end_at' => '2026-12-17 11:00:00', 'all_day' => 0, 'status' => 'Planned',
            'visibility' => 'PUBLIC', 'owner_id' => $this->ann, 'linked_type' => 'PROJECT', 'linked_id' => $m, 'created_by' => $this->ann, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->link($this->id['t8'], LinkedTaskService::EVENT, $event);

        $this->dependency($this->id['t1'], $this->id['t2'], 'FS', 0, $m);
        $this->dependency($this->id['t2'], $this->id['t3'], 'SS', 1, $m);
        $this->dependency($this->id['t3'], $this->id['t6'], 'FF', 0, $m);
        $this->dependency($this->id['t6'], $this->id['t4'], 'SF', -2, $m);
        $this->dependency($this->id['s1a'], $this->id['s1b'], 'FS', 0, $s1);
        $this->dependency($this->id['t1'], $this->id['na'], 'FS', 0, $m);   // two tasks with no project in common: never drawn
        $this->id['gone'] = $t('Deleted', ['deleted_at' => now(), 'task_date' => '2026-12-09']);
        $this->fileTask($m, $this->id['gone']);
        $this->dependency($this->id['gone'], $this->id['t1'], 'FS', 0, $m);

        $this->milestoneRow($m, 'Design done', $this->admin, '2026-12-20');
        $this->milestoneRow($m, 'Launch', $this->admin, '2027-02-15');
        $this->milestoneRow($s1, 'Go live', $this->pm, '2027-01-31');
        DB::table('task_management_milestones')->where('name', 'Design done')->update(['workstream_id' => $w1]);

        // Tasks that stand for tickets are filed in no project: they are not on a project's line (a ticket's task filed in a project is covered by GanttTypesLensTest).
        foreach ([
            'a' => [$s1, 'Open', true, $this->ann], 'b' => [$s1, 'Closed', false, null], 'c' => [$m, 'Wait For Response', true, $this->bob],
        ] as $key => [$project, $status, $withTask, $owner]) {
            $ticket = $this->ticket(['organization_id' => $org, 'status' => $status, 'assigned_to' => $owner, 'title' => "Ticket {$key}"]);
            if ($withTask) {
                $task = $t("Task of ticket {$key}", ['task_allocated_to' => $owner, 'task_date' => '2026-12-22', 'status' => $status === 'Open' ? 'PENDING' : 'ON HOLD']);
                $this->link($task, LinkedTaskService::TICKET, $ticket);
            }
        }
        // Hana is privileged by another role; Bob may read tickets.
        $this->grantMenu($this->P_PLAIN, '/module/crm/support/tickets', ['view']);
    }

    /** @return array<string,array{0:string,1:array<string,mixed>}> label => [viewer key, query] */
    private function calls(): array
    {
        $a = fn (string $viewer, array $query) => [$viewer, $query];

        return [
            'main project, admin' => $a('admin', ['project_id' => 'm']),
            'main project, the old children flag, admin' => $a('admin', ['project_id' => 'm', 'include_children' => 1]),
            'main project, the old children flag, bob' => $a('bob', ['project_id' => 'm', 'include_children' => 1]),
            'main project, the old children flag, the manager of another' => $a('pm', ['project_id' => 'm', 'include_children' => 1]),
            'main project, the old children and archived flags, admin' => $a('admin', ['project_id' => 'm', 'include_children' => 1, 'include_archived' => 1]),
            'one rollout, its creator' => $a('creator', ['project_id' => 's1']),
            'one rollout, a member' => $a('member', ['project_id' => 's1']),
            'one rollout, rita' => $a('rita', ['project_id' => 's1']),
            'one rollout, hana (privileged)' => $a('hana', ['project_id' => 's1']),
            'two projects by name' => $a('admin', ['project_ids' => ['s1', 'n']]),
            'a person' => $a('admin', ['assignee_id' => 'ann']),
            'two people' => $a('admin', ['assignee_id' => ['bob', 'member']]),
            'a department' => $a('admin', ['department_id' => 'dept']),
            'a status' => $a('admin', ['project_id' => 'm', 'status' => ['COMPLETED']]),
            'two statuses with a person' => $a('admin', ['assignee_id' => 'ann', 'status' => 'PENDING,ON HOLD']),
            'a window' => $a('admin', ['project_id' => 'm', 'from' => '2026-12-15', 'to' => '2026-12-31']),
            'no tickets, milestones or edges' => $a('admin', ['project_id' => 'm', 'include' => 'none']),
            'only the old tickets include' => $a('creator', ['project_id' => 's1', 'include' => 'tickets']),
            'only the milestones and edges' => $a('admin', ['project_id' => 'm', 'include' => 'milestones,dependencies']),
            'a project that is not there' => $a('admin', ['project_id' => 987654]),
        ];
    }

    private function resolve(array $query): array
    {
        $map = fn ($v) => is_string($v) && isset($this->id[$v]) ? $this->id[$v] : (is_string($v) && isset($this->{$v}) && is_int($this->{$v}) ? $this->{$v} : $v);
        $out = [];
        foreach ($query as $key => $value) {
            $out[$key] = is_array($value) ? array_map($map, $value) : $map($value);
        }

        return $out;
    }

    private function viewer(string $name): int
    {
        return $this->id[$name] ?? $this->{$name};
    }

    /** The filters the controller builds from the request (the retired `include_children` and `include_archived` are not among them: the controller ignores them). */
    private function filtersOf(array $query): array
    {
        $list = fn ($v) => array_values(array_filter(array_map('trim', is_array($v) ? array_map('strval', $v) : explode(',', (string) $v)), fn ($x) => $x !== ''));
        $ids = array_values(array_unique(array_map('intval', array_merge(isset($query['project_id']) ? [$query['project_id']] : [], (array) ($query['project_ids'] ?? [])))));
        $all = ['milestones', 'dependencies'];
        $include = ! isset($query['include']) || trim((string) $query['include']) === '' ? $all : array_values(array_intersect($all, array_map('trim', explode(',', strtolower((string) $query['include'])))));

        return [
            'project_ids' => $ids,
            'assignee_ids' => array_values(array_unique(array_map('intval', $list($query['assignee_id'] ?? [])))), 'statuses' => $list($query['status'] ?? []),
            'department_id' => isset($query['department_id']) ? (int) $query['department_id'] : null, 'from' => $query['from'] ?? null, 'to' => $query['to'] ?? null, 'include' => $include,
        ];
    }

    private function normalise(array $outcome): array
    {
        return json_decode(json_encode($outcome['ok'] ? ['status' => 200, 'data' => $outcome['data']] : ['status' => $outcome['status'], 'message' => $outcome['message']]), true);
    }

    public function test_every_call_that_asks_for_none_of_the_new_parts_is_answered_exactly_as_before(): void
    {
        $golden = json_decode((string) file_get_contents(self::GOLDEN), true);

        foreach ($this->calls() as $label => [$viewerName, $rawQuery]) {
            $query = $this->resolve($rawQuery);
            $context = ['user_id' => $this->viewer($viewerName), 'sub_institute_id' => $this->T, 'syear' => $this->YEAR];
            $this->assertArrayHasKey($label, $golden, "the golden file has no answer for: {$label}");

            // Through the service (the filters the OLD controller built) ...
            $this->assertSame(json_encode($golden[$label]), json_encode($this->normalise(app(GanttFeedService::class)->build($context, $this->filtersOf($query)))), "{$label}: the service");

            // ... and through the route.
            $response = $this->api('GET', 'task-management/gantt', $this->viewer($viewerName), $query);
            $viaRoute = $golden[$label]['status'] === 200 ? ['status' => 200, 'data' => $response->json('data')] : ['status' => $response->status(), 'message' => $response->json('message')];
            $this->assertSame(json_encode($golden[$label]), json_encode($viaRoute), "{$label}: the route");
        }
    }

    public function test_the_retired_flags_and_the_old_tickets_include_change_nothing(): void
    {
        $golden = json_decode((string) file_get_contents(self::GOLDEN), true);

        // An already open page may still send `include_children`, `include_archived` and `include=tickets`: they are accepted and ignored, so the answer is the one without them.
        $this->assertSame(json_encode($golden['main project, admin']), json_encode($golden['main project, the old children flag, admin']));
        $this->assertSame(json_encode($golden['main project, admin']), json_encode($golden['main project, the old children and archived flags, admin']));
        // Every viewer of the organisation sees the same projects; what differs between viewers is only the tasks (a PRIVATE one is its assignee's alone).
        $projects = fn (string $label) => array_values(array_filter(array_column($golden[$label]['data']['rows'], 'key'), fn ($k) => str_starts_with($k, 'project:')));
        foreach (['bob', 'the manager of another'] as $viewer) {
            $this->assertSame($projects('main project, admin'), $projects("main project, the old children flag, {$viewer}"), $viewer);
        }
        $this->assertSame([], array_column(array_filter($golden['only the old tickets include']['data']['rows'], fn ($r) => $r['kind'] === 'ticket'), 'key'));
        $this->assertSame([], $golden['only the old tickets include']['data']['dependencies'], '`tickets` alone asks for nothing that exists: no edges either');
    }

    public function test_the_golden_answers_are_not_empty_ones(): void
    {
        $golden = json_decode((string) file_get_contents(self::GOLDEN), true);

        $this->assertCount(20, $golden);
        $kinds = [];
        foreach ($golden as $answer) {
            foreach ($answer['data']['rows'] ?? [] as $row) {
                $kinds[$row['kind']] = true;
            }
        }
        $this->assertEqualsCanonicalizing(['project', 'workstream', 'task', 'milestone'], array_keys($kinds), 'the world draws every kind of row the plain feed knows (there are no ticket rows)');
        foreach ($golden as $answer) {
            foreach ($answer['data']['rows'] ?? [] as $row) {
                $this->assertArrayNotHasKey('project_kind', $row);
            }
        }
        $this->assertNotEmpty($golden['main project, the old children flag, admin']['data']['dependencies']);
        $this->assertNotEmpty($golden['main project, admin']['data']['unscheduled']);
        $this->assertSame(404, $golden['a project that is not there']['status']);
    }
}
