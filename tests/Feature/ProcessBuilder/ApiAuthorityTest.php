<?php

namespace Tests\Feature\ProcessBuilder;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * The SECOND door (B4, CONTRACT.md section 6): what a person may do to WHICH process.
 *
 * The first door (RouteGateTest) lets a holder of ANY one of three rows through, and cannot tell which process is meant (the middleware reads one `module` parameter, and only
 * the seven module keys). So a holder of the CRM row passes the gate and must still find an HR process "not found", and a holder of the HR row who may only VIEW must find
 * it forbidden to change. Everything here is that: an organisation-wide process, a process of each of two modules, one of a module with no row of rights of its own, and a
 * department's, each seen by people who hold one kind of row and nothing else.
 */
class ApiAuthorityTest extends TestCase
{
    use BuildsProcessApiWorld;

    private array $boss;

    /** @var array<string, int> the processes by short name */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();
        $this->boss = $this->makeAdmin();

        $dept = $this->makeDepartment('Ops', $this->cat);
        $make = fn (string $name, array $over) => $this->makeProcess(['name' => $name] + $over, $this->ann);
        $this->p = [
            'org' => $make('Org wide', ['scope_type' => 'organization']),
            'hr' => $make('HR one', ['scope_type' => 'module', 'module_key' => 'hrit-solutions', 'module_label' => 'HRIT Management']),
            'crm' => $make('CRM one', ['scope_type' => 'module', 'module_key' => 'crm', 'module_label' => 'Sales & Marketing Intelligence']),
            'support' => $make('Support one', ['scope_type' => 'module', 'module_key' => 'crm/support', 'module_label' => 'Support']),
            'ai' => $make('Agentic one', ['scope_type' => 'module', 'module_key' => 'agentic-ai', 'module_label' => 'Agentic AI']),
            'dept' => $make('Ops one', ['scope_type' => 'department', 'department_id' => $dept]),
        ];
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    /** @return list<string> the names a person sees in the list, sorted */
    private function seen(array $as, string $query = ''): array
    {
        $names = array_column($this->callApi('GET', '/processes' . $query, $as)->assertOk()->json('data.rows'), 'name');
        sort($names);

        return $names;
    }

    private function etag(int $id): string
    {
        return $this->callApi('GET', "/processes/{$id}", $this->boss)->json('data.etag');
    }

    // ─── what a person sees ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_each_person_sees_the_organisation_wide_processes_and_those_of_the_places_their_rows_cover(): void
    {
        $everything = ['Agentic one', 'CRM one', 'HR one', 'Ops one', 'Org wide', 'Support one'];

        $this->assertSame($everything, $this->seen($this->boss), 'an administrator');
        $this->assertSame($everything, $this->seen($this->makePerson('A', 'employee', [self::ADD_PROCESS => ['view']])), 'the Process builder row covers every place');
        $this->assertSame(['HR one', 'Org wide'], $this->seen($this->makePerson('B', 'employee', [self::HRMS => ['view']])));
        $this->assertSame(['CRM one', 'Org wide', 'Support one'], $this->seen($this->makePerson('C', 'employee', [self::CRM => ['view']])), 'Support rides the CRM row');
        $this->assertSame(['Ops one', 'Org wide'], $this->seen($this->makePerson('D', 'employee', [self::DEPARTMENT_MANAGEMENT => ['view']])));
        $this->assertSame(['HR one', 'Ops one', 'Org wide'], $this->seen($this->makePerson('E', 'employee', [self::HRMS => ['view'], self::DEPARTMENT_MANAGEMENT => ['view']])), 'two rows, two places');
    }

    public function test_what_a_person_may_not_see_is_not_found_not_forbidden(): void
    {
        $crm = $this->makePerson('Cora', 'employee', [self::CRM => ['view', 'add', 'edit', 'delete']]);

        foreach (['hr', 'dept', 'ai'] as $hidden) {
            $id = $this->p[$hidden];
            $this->callApi('GET', "/processes/{$id}", $crm)->assertNotFound();
            $this->callApi('GET', "/processes/{$id}/versions", $crm)->assertNotFound();
            $this->callApi('POST', "/processes/{$id}/validate", $crm)->assertNotFound();
            $this->callApi('PUT', "/processes/{$id}", $crm, ['etag' => 'x', 'name' => 'Mine now'])->assertNotFound();
            $this->callApi('PUT', "/processes/{$id}/graph", $crm, ['etag' => 'x', 'steps' => [], 'edges' => []])->assertNotFound();
            $this->callApi('POST', "/processes/{$id}/publish", $crm)->assertNotFound();
            $this->callApi('POST', "/processes/{$id}/duplicate", $crm)->assertNotFound();
            $this->callApi('POST', "/processes/{$id}/versions/1/restore", $crm)->assertNotFound();
            $this->callApi('DELETE', "/processes/{$id}", $crm)->assertNotFound();
        }
        $this->assertSame('HR one', DB::table('department_processes')->where('id', $this->p['hr'])->value('name'));
        $this->assertNull(DB::table('department_processes')->where('id', $this->p['hr'])->value('deleted_at'));
    }

    public function test_a_module_the_middleware_does_not_know_by_name_is_judged_by_the_second_door(): void
    {
        $crm = $this->makePerson('Cora', 'employee', [self::CRM => ['view']]);

        // `hrit-solutions` is a slug, not one of the seven keys: the first door reads "any of the seven rows" and lets the CRM holder through, the second shows nothing of HR's
        $this->assertSame([], $this->seen($crm, '?module=hrit-solutions'));
        $this->assertSame(['HR one'], $this->seen($this->makePerson('Hari', 'employee', [self::HRMS => ['view']]), '?module=hrit-solutions'));
    }

    public function test_the_catalogue_counts_only_what_the_person_can_see(): void
    {
        $hr = $this->makePerson('Hari', 'employee', [self::HRMS => ['view']]);

        $data = $this->callApi('GET', '/catalog', $hr)->assertOk()->json('data');
        $modules = collect($data['modules'])->keyBy('key');

        $this->assertSame(1, $data['organization']['process_count']);
        $this->assertSame(1, $modules['hrit-solutions']['process_count']);
        $this->assertSame(0, $modules['crm']['process_count'], 'there is one, and they may not see it');
        $this->assertSame(0, collect($data['departments'])->sum('process_count'));
        $all = $this->callApi('GET', '/catalog', $this->boss)->json('data');
        $this->assertSame(6, $all['organization']['process_count'] + collect($all['modules'])->sum('process_count') + collect($all['departments'])->sum('process_count'), 'an administrator sees every process, so the counts add up to all of them');
    }

    // ─── making ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{scope_type: string, module_key?: string, department_id?: int}> */
    private function places(): array
    {
        $dept = (int) DB::table('hrms_departments')->value('id');

        return [
            'the whole organisation' => ['scope_type' => 'organization'],
            'the HR module' => ['scope_type' => 'module', 'module_key' => 'hrms'],
            'the LMS module' => ['scope_type' => 'module', 'module_key' => 'lms'],
            'the CRM module' => ['scope_type' => 'module', 'module_key' => 'crm'],
            'Support' => ['scope_type' => 'module', 'module_key' => 'crm/support'],
            'Agentic AI' => ['scope_type' => 'module', 'module_key' => 'agentic-ai'],
            'a department' => ['scope_type' => 'department', 'department_id' => $dept],
        ];
    }

    public function test_a_person_adds_processes_only_where_their_row_covers(): void
    {
        $grid = [
            'an administrator' => [$this->boss, ['the whole organisation', 'the HR module', 'the LMS module', 'the CRM module', 'Support', 'Agentic AI', 'a department']],
            'the Process builder row' => [$this->makePerson('A', 'employee', [self::ADD_PROCESS => ['view', 'add']]), ['the whole organisation', 'the HR module', 'the LMS module', 'the CRM module', 'Support', 'Agentic AI', 'a department']],
            'the HR module row' => [$this->makePerson('B', 'employee', [self::HRMS => ['view', 'add']]), ['the HR module']],
            'the CRM module row' => [$this->makePerson('C', 'employee', [self::CRM => ['view', 'add']]), ['the CRM module', 'Support']],
            'the Department Management row' => [$this->makePerson('D', 'employee', [self::DEPARTMENT_MANAGEMENT => ['view', 'add']]), ['a department']],
            'view only on the HR row' => [$this->makePerson('E', 'employee', [self::HRMS => ['view']]), []],
        ];

        foreach ($grid as $who => [$as, $allowed]) {
            foreach ($this->places() as $place => $body) {
                $response = $this->callApi('POST', '/processes', $as, $body + ['name' => "{$who} in {$place}"]);

                if ($who === 'view only on the HR row') {
                    $this->assertTrue($response->status() === 403 && $response->json('message') === 'Your role does not have access to this screen.', "{$who} in {$place}: refused at the gate");

                    continue;
                }
                if (in_array($place, $allowed, true)) {
                    $response->assertCreated();
                } else {
                    $response->assertForbidden()->assertJsonPath('message', 'You are not allowed to add processes here.');
                }
            }
        }
    }

    // ─── changing and removing ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_holder_of_edit_for_one_module_changes_that_modules_processes_and_is_forbidden_on_what_they_can_only_see(): void
    {
        $hr = $this->makePerson('Hari', 'employee', [self::HRMS => self::ALL]);
        $id = $this->p['hr'];
        $org = $this->p['org'];

        // their own module: every write works
        $meta = $this->callApi('PUT', "/processes/{$id}", $hr, ['etag' => $this->etag($id), 'name' => 'Renamed by HR'])->assertOk();
        $graph = $this->callApi('PUT', "/processes/{$id}/graph", $hr, ['etag' => $meta->json('data.etag'), 'steps' => $meta->json('data.steps'), 'edges' => $meta->json('data.edges')])->assertOk();
        $this->callApi('POST', "/processes/{$id}/publish", $hr, ['etag' => $graph->json('data.etag')])->assertOk();
        $this->callApi('POST', "/processes/{$id}/duplicate", $hr)->assertCreated();

        // the organisation-wide process they can read: nothing of it may be written
        $this->callApi('GET', "/processes/{$org}", $hr)->assertOk();
        $this->callApi('PUT', "/processes/{$org}", $hr, ['etag' => $this->etag($org), 'name' => 'Hijacked'])->assertForbidden()->assertJsonPath('message', 'You are not allowed to change this process.');
        $this->callApi('PUT', "/processes/{$org}/graph", $hr, ['etag' => $this->etag($org), 'steps' => [], 'edges' => []])->assertForbidden();
        $this->callApi('POST', "/processes/{$org}/publish", $hr)->assertForbidden()->assertJsonPath('message', 'You are not allowed to publish this process.');
        $this->callApi('POST', "/processes/{$org}/duplicate", $hr)->assertForbidden();
        $this->callApi('DELETE', "/processes/{$org}", $hr)->assertForbidden()->assertJsonPath('message', 'You are not allowed to delete this process.');
        $this->assertSame('Org wide', DB::table('department_processes')->where('id', $org)->value('name'));
        $this->assertNull(DB::table('department_processes')->where('id', $org)->value('deleted_at'));
    }

    public function test_passing_the_gate_through_one_row_gives_nothing_over_a_place_that_row_does_not_cover(): void
    {
        // Edna may edit the HR module and may only VIEW departments. The gate lets her through to every edit route (the HR row says Edit), and the second door must still
        // refuse her a department's process: Edit on the Department Management row is what that needs.
        $edna = $this->makePerson('Edna', 'employee', [self::HRMS => ['view', 'edit'], self::DEPARTMENT_MANAGEMENT => ['view']]);
        $dept = $this->p['dept'];

        $this->callApi('PUT', "/processes/{$dept}", $edna, ['etag' => $this->etag($dept), 'name' => 'Not hers'])->assertForbidden()->assertJsonPath('message', 'You are not allowed to change this process.');
        $this->callApi('POST', "/processes/{$dept}/publish", $edna)->assertForbidden();
        $this->callApi('PUT', "/processes/{$this->p['hr']}", $edna, ['etag' => $this->etag($this->p['hr']), 'name' => 'Hers'])->assertOk();
        $this->assertSame('Ops one', DB::table('department_processes')->where('id', $dept)->value('name'));
    }

    public function test_each_write_verb_opens_only_its_own_routes_on_the_process_a_person_can_see(): void
    {
        // The first door refuses every write to a view-only person (RouteGateTest). Here are the people who hold ONE write verb on the HR row: each opens only its own routes.
        $id = $this->p['hr'];
        $adder = $this->makePerson('Adam', 'employee', [self::HRMS => ['view', 'add']]);
        $editor = $this->makePerson('Edna', 'employee', [self::HRMS => ['view', 'edit']]);
        $deleter = $this->makePerson('Dora', 'employee', [self::HRMS => ['view', 'delete']]);

        $this->callApi('POST', "/processes/{$id}/duplicate", $adder)->assertCreated();
        $this->callApi('PUT', "/processes/{$id}", $adder, ['etag' => $this->etag($id), 'name' => 'By an adder'])->assertForbidden();
        $this->callApi('DELETE', "/processes/{$id}", $adder)->assertForbidden();

        $this->callApi('PUT', "/processes/{$id}", $editor, ['etag' => $this->etag($id), 'name' => 'By an editor'])->assertOk();
        $this->callApi('POST', "/processes/{$id}/duplicate", $editor)->assertForbidden();
        $this->callApi('DELETE', "/processes/{$id}", $editor)->assertForbidden();
        $this->assertSame('By an editor', DB::table('department_processes')->where('id', $id)->value('name'), 'only the change made by the holder of Edit happened');

        $this->callApi('PUT', "/processes/{$id}", $deleter, ['etag' => $this->etag($id), 'name' => 'By a deleter'])->assertForbidden();
        $this->callApi('DELETE', "/processes/{$id}", $deleter)->assertOk();
        $this->assertNotNull(DB::table('department_processes')->where('id', $id)->value('deleted_at'));
    }

    public function test_the_head_of_a_department_without_any_menu_right_edits_nothing_through_the_definition_routes(): void
    {
        $head = ['h' => $this->as($this->cat)];   // cat heads Ops and holds no row at all

        $this->callApi('GET', '/processes', $head)->assertForbidden();
        $this->callApi('PUT', "/processes/{$this->p['dept']}", $head, ['etag' => 'x', 'name' => 'x'])->assertForbidden();
    }

    // ─── what the buttons say ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_flags_of_a_row_tell_a_screen_what_it_may_offer_and_decide_nothing(): void
    {
        $hr = $this->makePerson('Hari', 'employee', [self::HRMS => ['view', 'edit']]);

        $rows = collect($this->callApi('GET', '/processes', $hr)->json('data.rows'))->keyBy('name');

        $this->assertSame(['edit' => true, 'delete' => false, 'start' => false, 'publish' => true], $rows['HR one']['can'], 'draft: nothing to start yet; edit yes; delete they were not given');
        $this->assertSame(['edit' => false, 'delete' => false, 'start' => false, 'publish' => false], $rows['Org wide']['can']);

        DB::table('department_processes')->where('id', $this->p['org'])->update(['status' => 'active', 'current_version' => 1, 'start_policy' => 'everyone']);
        $this->makePublished($this->p['org']);
        $after = collect($this->callApi('GET', '/processes', $hr)->json('data.rows'))->keyBy('name');
        $this->assertTrue($after['Org wide']['can']['start'], 'anybody may start a published process whose policy is "everyone"');
        $this->assertFalse($after['HR one']['can']['start'], 'a draft cannot be started by anybody');
    }
}
