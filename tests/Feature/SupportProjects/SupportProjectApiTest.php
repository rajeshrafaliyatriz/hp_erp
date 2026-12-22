<?php

namespace Tests\Feature\SupportProjects;

use App\Services\TaskManagement\SupportProjects;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * WP-A3: a project is a Support Project because of the DOOR it was made through, and the rules of CONTRACT D1 hold behind both doors.
 *
 * Every test reads the STORED row (project_kind, parent_project_id, crm_organization_id, the members and departments written with it) and counts rows to prove a refusal wrote nothing.
 * The generic project routes are exercised too: a main project must behave exactly as it did.
 */
class SupportProjectApiTest extends TestCase
{
    use SupportProjectsWorld;

    private int $staff;       // creates and manages Support Projects: view + add + edit on the Support Projects row
    private int $orgA;
    private int $orgB;
    private int $orgOther;
    private int $main;        // a main project (STANDARD)

    private int $profileSeq = 97200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);
        $this->staff = $this->userWith(['view', 'add', 'edit']);
        $this->orgA = $this->org(null, 'Org A');
        $this->orgB = $this->org(null, 'Org B');
        $this->orgOther = $this->org($this->OTHER_T, 'Org A');
        $this->main = $this->project(['name' => 'Main project', 'start_date' => '2026-07-13', 'due_date' => '2026-09-05']);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    /** A person whose profile holds exactly these verbs on the Support Projects row (and nothing else). */
    private function userWith(array $verbs, string $name = 'Staff'): int
    {
        $profile = ++$this->profileSeq;
        DB::table('tbluserprofilemaster')->insert(['id' => $profile, 'name' => 'Plain ' . $profile, 'role_key' => $this->plainRoleKey(), 'sub_institute_id' => $this->T]);
        if ($verbs !== []) {
            $this->grantMenu($profile, SupportProjects::MENU_LINK, $verbs);
        }

        return $this->person($name, 'Person' . $profile, $profile, $this->T);
    }

    /** @return array<string,mixed> */
    private function body(array $over = []): array
    {
        return $over + ['name' => 'HRMS implementation', 'crm_organization_id' => $this->orgA, 'manager_id' => $this->staff];
    }

    private function create(array $over = [], ?int $as = null)
    {
        return $this->api('POST', 'support-projects', $as ?? $this->staff, $this->body($over));
    }

    private function projectCount(): int
    {
        return DB::table('task_management_projects')->count();
    }

    private function supportRow(int $id): object
    {
        return DB::table('task_management_projects')->where('id', $id)->first();
    }

    // ── create: the minimum, and what is stored ──────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_support_project_needs_only_a_name_a_customer_and_a_manager_and_is_stored_as_a_support_project(): void
    {
        $response = $this->create();

        $response->assertStatus(201)->assertJsonPath('status', 1)->assertJsonPath('message', 'Project created successfully.');
        $id = (int) $response->json('data.id');

        $row = $this->supportRow($id);
        $this->assertSame('SUPPORT', $row->project_kind);
        $this->assertSame($this->orgA, (int) $row->crm_organization_id);
        $this->assertNull($row->parent_project_id);
        $this->assertSame($this->staff, (int) $row->manager_id);
        $this->assertSame($this->staff, (int) $row->created_by);
        $this->assertSame($this->T, (int) $row->sub_institute_id);
        $this->assertSame($this->YEAR, $row->syear);
        $this->assertSame('PLANNING', $row->status);
        $this->assertSame('Medium', $row->priority, 'the priority nobody chose is the default one');
        $this->assertNull($row->description);
        $this->assertNull($row->start_date);
        $this->assertNull($row->due_date);
        $this->assertMatchesRegularExpression('/^PRJ-\d{5}$/', $row->code);
        // The manager is on the team (the existing rule: the manager and the sponsor are members).
        $this->assertSame([$this->staff], DB::table('task_management_project_members')->where('project_id', $id)->pluck('user_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_the_answer_has_the_shape_of_the_contract(): void
    {
        $dept = DB::table('hrms_departments')->insertGetId(['department' => 'Dept One', 'sub_institute_id' => $this->T]);
        $other = DB::table('hrms_departments')->insertGetId(['department' => 'Dept Two', 'sub_institute_id' => $this->T]);

        $response = $this->create([
            'parent_project_id' => $this->main, 'department_ids' => [$dept, $other], 'primary_department_id' => $other, 'member_ids' => [$this->ann],
            'start_date' => '2026-12-14', 'due_date' => '2027-03-31', 'description' => 'Roll out HRMS and Task Management',
        ]);

        $response->assertStatus(201);
        $data = $response->json('data');
        $this->assertSame('SUPPORT', $data['project_kind']);
        $this->assertSame(['id' => (string) $this->orgA, 'name' => 'Org A'], $data['customer']);
        $this->assertSame((string) $this->main, $data['parent']['id']);
        $this->assertSame('Main project', $data['parent']['name']);
        $this->assertSame('2026-09-05', $data['parent']['due']);
        $this->assertSame(['id' => (string) $this->staff, 'name' => $data['manager']['name']], $data['manager']);
        $this->assertSame([['id' => (string) $other, 'name' => 'Dept Two', 'primary' => true], ['id' => (string) $dept, 'name' => 'Dept One', 'primary' => false]], $data['departments'], 'the primary first');
        $this->assertSame(['percent' => 0, 'done' => 0, 'total' => 0], $data['progress']);
        $this->assertSame(['tasks' => 0, 'overdue' => 0, 'tickets_open' => 0], $data['counts']);
        $this->assertSame('2026-12-14', $data['start']);
        $this->assertSame('2027-03-31', $data['due']);
        $this->assertTrue($data['outside_parent_window'], 'the main project ended on 5 Sep: allowed, and flagged for a soft note');
        $this->assertTrue($data['can']['edit']);

        // And the rows: the department set (the primary_department_id is the scalar too) and the people.
        $id = (int) $data['id'];
        $this->assertSame($other, (int) $this->supportRow($id)->department_id);
        $this->assertSame([$dept => 0, $other => 1], DB::table('task_management_project_departments')->where('project_id', $id)->pluck('is_primary', 'department_id')->map(fn ($v) => (int) $v)->all());
        $this->assertEqualsCanonicalizing([$this->staff, $this->ann], DB::table('task_management_project_members')->where('project_id', $id)->pluck('user_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame((string) $this->main, (string) $this->supportRow($id)->parent_project_id);
    }

    public function test_a_flat_organisation_with_no_departments_can_create_one_too(): void
    {
        $response = $this->create(['department_ids' => []]);

        $response->assertStatus(201);
        $this->assertSame([], $response->json('data.departments'));
        $this->assertSame(0, DB::table('task_management_project_departments')->count());
        $this->assertNull($this->supportRow((int) $response->json('data.id'))->department_id);
    }

    public function test_the_door_decides_the_kind_and_a_body_field_cannot(): void
    {
        $viaSupport = $this->create(['project_kind' => 'STANDARD']);
        $viaSupport->assertStatus(201);
        $this->assertSame('SUPPORT', $this->supportRow((int) $viaSupport->json('data.id'))->project_kind, 'a Support door cannot be made to create a main project');

        // AMENDED 22 Dec 2026 (Docs/project-management-merge/CONTRACT.md 3.2): the generic door takes a validated body `project_kind`; without one it still makes a main project, even when it
        // names a customer. (Until then this said "a body project_kind of SUPPORT through the generic door is ignored"; the Support door above still ignores it.)
        $generic = $this->api('POST', 'task-management/projects', $this->admin, [
            'name' => 'A main project', 'description' => 'd', 'manager_id' => $this->admin, 'priority' => 'High', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31',
            'crm_organization_id' => $this->orgA,
        ]);
        $generic->assertStatus(201);
        $this->assertSame('STANDARD', $this->supportRow((int) $generic->json('data.id'))->project_kind, 'the generic door makes a main project unless the body asks for SUPPORT');
        $this->assertSame('STANDARD', $generic->json('data.project_kind'));
    }

    // ── create: every refusal writes nothing ─────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string,array{0:array<string,mixed>,1:string,2:string}> */
    public static function refusals(): array
    {
        return [
            'no customer' => [['crm_organization_id' => null], 'crm_organization_id', ''],
            'no manager' => [['manager_id' => null], 'manager_id', ''],
            'no name' => [['name' => ''], 'name', ''],
            'due before start' => [['start_date' => '2026-12-20', 'due_date' => '2026-12-10'], 'due_date', ''],
            'a priority that does not exist' => [['priority' => 'Urgentest'], 'priority', ''],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_request_that_breaks_a_rule_is_refused_and_nothing_is_written(array $over, string $field): void
    {
        $before = $this->projectCount();

        $response = $this->create($over);

        $response->assertStatus(422)->assertJsonPath('status', 0);
        $this->assertNotNull($response->json("errors.{$field}"), "the answer names {$field}");
        $this->assertSame($before, $this->projectCount());
        $this->assertSame(0, DB::table('task_management_project_members')->count());
    }

    public function test_a_customer_must_exist_belong_to_this_organisation_and_not_be_deleted(): void
    {
        $before = $this->projectCount();
        $deleted = $this->org(null, 'Gone');
        DB::table('crm_organizations')->where('id', $deleted)->update(['deleted_at' => now()]);

        $this->create(['crm_organization_id' => $this->orgOther])->assertStatus(422)->assertJsonPath('errors.crm_organization_id.0', 'That organization does not belong to this tenant.');
        $this->create(['crm_organization_id' => $deleted])->assertStatus(422)->assertJsonPath('errors.crm_organization_id.0', 'That organization does not belong to this tenant.');
        $this->create(['crm_organization_id' => 987654])->assertStatus(422);

        $this->assertSame($before, $this->projectCount());
    }

    public function test_a_manager_of_another_organisation_or_a_disabled_person_is_refused(): void
    {
        $before = $this->projectCount();
        $disabled = $this->person('Dis', 'Abled', $this->P_PLAIN, $this->T, ['status' => 0]);

        $this->create(['manager_id' => $this->olive])->assertStatus(422)->assertJsonPath('errors.member_ids.0', 'One or more selected users do not belong to this organization.');
        $this->create(['manager_id' => $disabled])->assertStatus(422);
        $this->create(['member_ids' => [$this->olive]])->assertStatus(422);

        $this->assertSame($before, $this->projectCount());
    }

    public function test_a_department_of_another_organisation_is_refused(): void
    {
        $before = $this->projectCount();
        $theirs = DB::table('hrms_departments')->insertGetId(['department' => 'Theirs', 'sub_institute_id' => $this->OTHER_T]);

        $this->create(['department_ids' => [$theirs]])->assertStatus(422)->assertJsonPath('errors.department_ids.0', 'One or more selected departments do not belong to this organisation.');
        $this->create(['primary_department_id' => $theirs])->assertStatus(422);

        $this->assertSame($before, $this->projectCount());
    }

    // ── the main project: where a Support Project may hang ──────────────────────────────────────────────────────────────────────────────

    public function test_a_main_project_must_be_a_main_project_of_this_organisation_and_year_that_is_not_archived_and_not_itself_a_child(): void
    {
        $before = $this->projectCount();
        $theirs = $this->project(['sub_institute_id' => $this->OTHER_T, 'name' => 'Theirs']);
        $lastYear = $this->project(['syear' => '2024', 'name' => 'Last year']);
        $archived = $this->project(['name' => 'Archived', 'status' => 'ARCHIVED', 'archived_at' => now()]);
        $support = (int) $this->create()->json('data.id');
        $child = $this->project(['name' => 'Corrupt child', 'parent_project_id' => $this->main]);
        $before = $this->projectCount();

        $sentence = fn (int $parent) => $this->create(['parent_project_id' => $parent])->assertStatus(422)->json('errors.parent_project_id.0');

        $this->assertSame('That main project was not found.', $sentence($theirs), 'another organisation\'s project is not found, never "forbidden"');
        $this->assertSame('That main project was not found.', $sentence($lastYear), 'another school year');
        $this->assertSame('That main project was not found.', $sentence(987654));
        $this->assertSame('That main project is archived.', $sentence($archived));
        $this->assertSame('A Support Project cannot be a main project.', $sentence($support), 'depth one: a Support Project is never a main project');
        $this->assertSame('That project is itself under another project, so it cannot be a main project.', $sentence($child), 'depth one, even for rows that got there some other way');
        $this->assertSame($before, $this->projectCount(), 'nothing was written');
    }

    public function test_a_main_project_cannot_be_placed_under_another_one(): void
    {
        $before = $this->projectCount();

        $response = $this->api('POST', 'task-management/projects', $this->admin, [
            'name' => 'Another main project', 'description' => 'd', 'manager_id' => $this->admin, 'priority' => 'High', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31',
            'parent_project_id' => $this->main,
        ]);

        $response->assertStatus(422)->assertJsonPath('errors.parent_project_id.0', 'Only a Support Project can be placed under a main project.');
        $this->assertSame($before, $this->projectCount());
    }

    public function test_many_support_projects_can_hang_under_one_main_project(): void
    {
        $a = (int) $this->create(['name' => 'For A', 'crm_organization_id' => $this->orgA, 'parent_project_id' => $this->main])->json('data.id');
        $b = (int) $this->create(['name' => 'For B', 'crm_organization_id' => $this->orgB, 'parent_project_id' => $this->main])->json('data.id');

        $this->assertSame([$this->main, $this->main], [(int) $this->supportRow($a)->parent_project_id, (int) $this->supportRow($b)->parent_project_id]);
    }

    // ── update ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_manager_can_change_the_project_and_the_kind_and_the_customer_stay_put(): void
    {
        $id = (int) $this->create(['parent_project_id' => $this->main])->json('data.id');

        $response = $this->api('PUT', "support-projects/{$id}", $this->staff, ['name' => 'Renamed', 'manager_id' => $this->staff, 'project_kind' => 'STANDARD']);

        $response->assertOk()->assertJsonPath('data.name', 'Renamed');
        $row = $this->supportRow($id);
        $this->assertSame('Renamed', $row->name);
        $this->assertSame('SUPPORT', $row->project_kind, 'the kind never changes by an update');
        $this->assertSame($this->orgA, (int) $row->crm_organization_id, 'a request that does not name the customer leaves it');
        $this->assertSame($this->main, (int) $row->parent_project_id, 'and leaves the main project');
        $this->assertSame($this->staff, (int) $row->updated_by);
    }

    public function test_the_customer_cannot_be_cleared_but_can_be_changed_to_another_of_this_organisation(): void
    {
        $id = (int) $this->create()->json('data.id');

        $this->api('PUT', "support-projects/{$id}", $this->staff, ['name' => 'X', 'manager_id' => $this->staff, 'crm_organization_id' => null])
            ->assertStatus(422)->assertJsonPath('errors.crm_organization_id.0', 'A Support Project must belong to a customer organisation.');
        $this->assertSame($this->orgA, (int) $this->supportRow($id)->crm_organization_id);

        $this->api('PUT', "support-projects/{$id}", $this->staff, ['name' => 'X', 'manager_id' => $this->staff, 'crm_organization_id' => $this->orgOther])->assertStatus(422);
        $this->assertSame($this->orgA, (int) $this->supportRow($id)->crm_organization_id);

        $this->api('PUT', "support-projects/{$id}", $this->staff, ['name' => 'X', 'manager_id' => $this->staff, 'crm_organization_id' => $this->orgB])->assertOk();
        $this->assertSame($this->orgB, (int) $this->supportRow($id)->crm_organization_id);
    }

    public function test_the_main_project_can_be_changed_cleared_and_an_unchanged_one_is_not_asked_about_again(): void
    {
        $id = (int) $this->create(['parent_project_id' => $this->main])->json('data.id');
        $other = $this->project(['name' => 'Other main project']);
        $put = fn (array $body) => $this->api('PUT', "support-projects/{$id}", $this->staff, ['name' => 'X', 'manager_id' => $this->staff] + $body);

        $put(['parent_project_id' => $other])->assertOk();
        $this->assertSame($other, (int) $this->supportRow($id)->parent_project_id);

        // The main project is archived later: saving the Support Project with the same parent still works, choosing that parent anew does not.
        DB::table('task_management_projects')->where('id', $other)->update(['status' => 'ARCHIVED', 'archived_at' => now()]);
        $put(['parent_project_id' => $other])->assertOk();
        $put(['parent_project_id' => $this->main, 'start_date' => '2026-12-20', 'due_date' => '2026-12-10'])->assertStatus(422);
        $this->assertSame($other, (int) $this->supportRow($id)->parent_project_id, 'a refused request changed nothing');

        $put(['parent_project_id' => null])->assertOk();
        $this->assertNull($this->supportRow($id)->parent_project_id, 'an explicit empty value clears it');

        $mine = (int) $this->create()->json('data.id');
        $this->api('PUT', "support-projects/{$id}", $this->staff, ['name' => 'X', 'manager_id' => $this->staff, 'parent_project_id' => $mine])->assertStatus(422)
            ->assertJsonPath('errors.parent_project_id.0', 'A Support Project cannot be a main project.');
        $this->api('PUT', "support-projects/{$id}", $this->staff, ['name' => 'X', 'manager_id' => $this->staff, 'parent_project_id' => $id])->assertStatus(422)
            ->assertJsonPath('errors.parent_project_id.0', 'A project cannot be its own main project.');
    }

    public function test_the_edit_project_modal_that_never_sends_the_new_fields_clears_none_of_them(): void
    {
        // The generic door asks for a privileged role (project.manage) AND for authority over the project: here the administrator is the project's manager.
        $id = (int) $this->create(['parent_project_id' => $this->main, 'manager_id' => $this->admin])->json('data.id');
        $modal = [
            'name' => 'Edited in the generic screen', 'description' => 'd', 'manager_id' => $this->admin, 'priority' => 'Low', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31',
        ];

        // A plain person who runs the project is stopped by the generic door's own role rule: unchanged.
        $this->api('PUT', "task-management/projects/{$id}", $this->staff, $modal)->assertStatus(403)->assertJsonPath('message', 'You do not have permission to perform this action.');

        // The shape the generic modal sends: no crm_organization_id, no parent_project_id.
        $this->api('PUT', "task-management/projects/{$id}", $this->admin, $modal)->assertOk();

        $row = $this->supportRow($id);
        $this->assertSame('Edited in the generic screen', $row->name);
        $this->assertSame($this->orgA, (int) $row->crm_organization_id);
        $this->assertSame($this->main, (int) $row->parent_project_id);
        $this->assertSame('SUPPORT', $row->project_kind);
    }

    public function test_only_the_projects_own_people_may_change_it_and_the_refusal_is_the_existing_sentence(): void
    {
        $id = (int) $this->create()->json('data.id');
        $editor = $this->userWith(['view', 'edit'], 'Editor');   // holds the right, runs nothing

        $this->api('PUT', "support-projects/{$id}", $editor, ['name' => 'X', 'manager_id' => $this->staff])
            ->assertStatus(403)->assertExactJson(['status' => 0, 'message' => 'You cannot manage this project.']);
        $this->assertSame('HRMS implementation', $this->supportRow($id)->name);

        $this->api('POST', "support-projects/{$id}/archive", $editor)->assertStatus(403)->assertJsonPath('message', 'You cannot archive this project.');
        $this->assertNull($this->supportRow($id)->archived_at);
    }

    public function test_archiving_sets_the_existing_archive_columns(): void
    {
        $id = (int) $this->create()->json('data.id');

        $this->api('POST', "support-projects/{$id}/archive", $this->staff)->assertOk()->assertJsonPath('message', 'Project archived successfully.');

        $row = $this->supportRow($id);
        $this->assertSame('ARCHIVED', $row->status);
        $this->assertNotNull($row->archived_at);
        $this->assertSame($this->staff, (int) $row->archived_by);
        // Gone from the default list, there with include_archived.
        $this->assertSame([], $this->api('GET', 'support-projects', $this->staff)->json('data.projects'));
        $this->assertCount(1, $this->api('GET', 'support-projects', $this->staff, ['include_archived' => 1])->json('data.projects'));
    }

    public function test_a_main_project_is_not_a_support_project_on_the_support_door_and_another_organisations_id_is_not_found(): void
    {
        $theirs = $this->project(['sub_institute_id' => $this->OTHER_T, 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->orgOther, 'created_by' => $this->olive, 'manager_id' => $this->olive]);

        foreach ([$this->main, $theirs, 987654] as $id) {
            $this->api('GET', "support-projects/{$id}", $this->admin)->assertStatus(404)->assertJsonPath('message', 'Project not found.');
            $this->api('PUT', "support-projects/{$id}", $this->admin, ['name' => 'X', 'manager_id' => $this->admin])->assertStatus(404);
            $this->api('POST', "support-projects/{$id}/archive", $this->admin)->assertStatus(404);
        }

        $this->assertSame('SUPPORT', $this->supportRow($theirs)->project_kind);
        $this->assertNull($this->supportRow($theirs)->archived_at, 'the other organisation\'s project was not touched');
    }

    // ── read: the list, the detail, the options ──────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_list_holds_only_support_projects_with_the_contract_shape_and_its_filters(): void
    {
        $dept = DB::table('hrms_departments')->insertGetId(['department' => 'Dept One', 'sub_institute_id' => $this->T]);
        $a = (int) $this->create(['name' => 'Alpha rollout', 'crm_organization_id' => $this->orgA, 'parent_project_id' => $this->main, 'department_ids' => [$dept], 'status' => 'IN PROGRESS'])->json('data.id');
        $b = (int) $this->create(['name' => 'Beta rollout', 'crm_organization_id' => $this->orgB])->json('data.id');

        $list = $this->api('GET', 'support-projects', $this->staff);

        $list->assertOk();
        $this->assertEqualsCanonicalizing([$a, $b], array_map('intval', array_column($list->json('data.projects'), 'id')), 'the main project is not in the Support list');
        $this->assertSame(2, $list->json('data.pagination.total'));
        $first = collect($list->json('data.projects'))->firstWhere('id', (string) $a);
        foreach (['id', 'code', 'name', 'status', 'customer', 'parent', 'manager', 'departments', 'start', 'due', 'progress', 'counts', 'can'] as $key) {
            $this->assertArrayHasKey($key, $first, "the list item has `{$key}`");
        }

        $ids = fn (array $query) => array_map('intval', array_column($this->api('GET', 'support-projects', $this->staff, $query)->json('data.projects'), 'id'));
        $this->assertSame([$a], $ids(['customer' => $this->orgA]));
        $this->assertSame([$b], $ids(['customer' => $this->orgB]));
        $this->assertSame([$a], $ids(['parent' => $this->main]));
        $this->assertSame([$a], $ids(['department' => $dept]));
        $this->assertSame([$a], $ids(['status' => 'IN PROGRESS']));
        $this->assertSame([$a], $ids(['search' => 'Alpha']));
        $this->assertSame([$b], $ids(['search' => 'Org B']), 'the search finds the customer\'s name too');
        $this->assertSame([], $ids(['customer' => 987654]));
    }

    public function test_the_generic_list_still_lists_main_projects_and_now_says_what_kind_each_is(): void
    {
        $support = (int) $this->create(['parent_project_id' => $this->main])->json('data.id');

        $list = $this->api('GET', 'task-management/projects', $this->admin);

        $list->assertOk();
        $byId = collect($list->json('data.projects'))->keyBy('id');
        $this->assertSame('STANDARD', $byId[(string) $this->main]['project_kind']);
        $this->assertSame('SUPPORT', $byId[(string) $support]['project_kind'], 'a Support Project that the viewer may see is in the generic list too, marked');
        $this->assertSame((string) $this->main, $byId[(string) $support]['parent_project_id']);
        $this->assertSame('Main project', $byId[(string) $support]['parent_project_name']);
        $this->assertNull($byId[(string) $this->main]['parent_project_id']);
        // The generic shape is the old one: names are strings and the percentage a number.
        $this->assertIsString($byId[(string) $this->main]['manager'] ?? '');
        $this->assertIsInt($byId[(string) $this->main]['progress']);
    }

    public function test_the_detail_adds_the_team_the_workstreams_and_the_tasks(): void
    {
        $id = (int) $this->create(['member_ids' => [$this->ann]])->json('data.id');
        $ws = $this->workstream($id, 'Import people');
        $task = $this->task(['task_title' => 'Clean the workbook']);
        $this->fileTask($id, $task, $ws);

        $detail = $this->api('GET', "support-projects/{$id}", $this->staff);

        $detail->assertOk();
        $data = $detail->json('data');
        $this->assertEqualsCanonicalizing([(string) $this->staff, (string) $this->ann], array_column($data['members'], 'id'));
        $this->assertSame(['Import people'], array_column($data['workstreams'], 'name'));
        $this->assertSame([(string) $task], $data['task_ids']);
        $this->assertSame('Clean the workbook', $data['tasks'][0]['title']);
        $this->assertSame((string) $ws, $data['tasks'][0]['workstream_id']);
        $this->assertSame(1, $data['counts']['tasks']);
    }

    public function test_the_options_offer_this_organisations_customers_main_projects_departments_and_active_people(): void
    {
        $dept = DB::table('hrms_departments')->insertGetId(['department' => 'Dept One', 'sub_institute_id' => $this->T]);
        DB::table('hrms_departments')->insert(['department' => 'Theirs', 'sub_institute_id' => $this->OTHER_T]);
        DB::table('hrms_departments')->insert(['department' => 'Deleted', 'sub_institute_id' => $this->T, 'deleted_at' => now()]);
        $gone = $this->org(null, 'Gone org');
        DB::table('crm_organizations')->where('id', $gone)->update(['deleted_at' => now()]);
        $archived = $this->project(['name' => 'Archived main', 'archived_at' => now(), 'status' => 'ARCHIVED']);
        $support = (int) $this->create()->json('data.id');
        $this->person('Dis', 'Abled', $this->P_PLAIN, $this->T, ['status' => 0, 'department_id' => $dept]);
        DB::table('tbluser')->where('id', $this->ann)->update(['department_id' => $dept]);

        $data = $this->api('GET', 'support-projects/options', $this->staff)->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(['Org A', 'Org B'], array_column($data['customers'], 'name'), 'this organisation\'s, not deleted; the other organisation\'s Org A is not offered');
        $this->assertSame([(string) $this->main], array_column($data['main_projects'], 'id'), 'only main projects that are not archived');
        $this->assertSame('2026-09-05', $data['main_projects'][0]['due'], 'with its dates, for the soft note');
        $this->assertSame(['Dept One'], array_column($data['departments'], 'name'));
        $names = array_column($data['users'], 'name');
        $this->assertContains('Ann Assignee', $names);
        $this->assertNotContains('Dis Abled', $names, 'a disabled person is not offered');
        $this->assertSame((string) $dept, collect($data['users'])->firstWhere('name', 'Ann Assignee')['department_id'], 'the person\'s department, so "add everyone from it" needs no second call');
        $this->assertNotContains((string) $archived, array_column($data['main_projects'], 'id'));
        $this->assertNotContains((string) $support, array_column($data['main_projects'], 'id'));

        $found = $this->api('GET', 'support-projects/options', $this->staff, ['search' => 'Org B'])->json('data.customers');
        $this->assertSame(['Org B'], array_column($found, 'name'));
    }

    // ── the menu right: one verb per door ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_each_support_route_asks_for_its_own_verb_and_a_person_without_the_row_is_refused(): void
    {
        $id = (int) $this->create()->json('data.id');
        $none = $this->userWith([], 'None');
        $viewOnly = $this->userWith(['view'], 'ViewOnly');
        $addOnly = $this->userWith(['add'], 'AddOnly');
        $editOnly = $this->userWith(['edit'], 'EditOnly');
        $body = ['name' => 'X', 'manager_id' => $this->staff];

        // [method, uri, body, the one person who may NOT, a person who holds only the right verb and is let through the door]
        $this->api('GET', 'support-projects', $none)->assertStatus(403);
        $this->api('GET', 'support-projects', $viewOnly)->assertOk();
        $this->api('GET', 'support-projects', $addOnly)->assertStatus(403);
        $this->api('GET', "support-projects/{$id}", $addOnly)->assertStatus(403);
        $this->api('GET', "support-projects/{$id}", $viewOnly)->assertOk();
        $this->api('GET', 'support-projects/options', $viewOnly)->assertOk();
        $this->api('GET', 'support-projects/options', $editOnly)->assertStatus(403);

        $this->api('POST', 'support-projects', $viewOnly, $this->body())->assertStatus(403);
        $this->api('POST', 'support-projects', $editOnly, $this->body())->assertStatus(403);
        $this->api('POST', 'support-projects', $addOnly, $this->body(['manager_id' => $addOnly]))->assertStatus(201);

        $this->api('PUT', "support-projects/{$id}", $viewOnly, $body)->assertStatus(403);
        $this->api('PUT', "support-projects/{$id}", $addOnly, $body)->assertStatus(403);
        $this->api('POST', "support-projects/{$id}/archive", $addOnly)->assertStatus(403);
        // The door is open to an editor, but this editor may not SEE the project (no view right, runs nothing): not found, never "forbidden" (CONTRACT section 6).
        $this->api('PUT', "support-projects/{$id}", $editOnly, $body)->assertStatus(404)->assertJsonPath('message', 'Project not found.');
        $this->assertSame('HRMS implementation', $this->supportRow($id)->name);
    }

    public function test_the_administrator_the_migration_granted_may_open_the_screen_and_a_tenant_two_administrator_sees_nothing_of_tenant_one(): void
    {
        $id = (int) $this->create()->json('data.id');

        $this->api('GET', 'support-projects', $this->admin)->assertOk()->assertJsonPath('data.pagination.total', 1);
        $this->api('GET', 'support-projects', $this->olive)->assertOk()->assertJsonPath('data.pagination.total', 0);
        $this->api('GET', "support-projects/{$id}", $this->olive)->assertStatus(404);
    }

    // ── a main project behaves exactly as before ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_main_project_is_created_listed_shown_and_changed_through_the_generic_routes_as_before(): void
    {
        $body = ['name' => 'Plain project', 'description' => 'd', 'manager_id' => $this->staff, 'priority' => 'High', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31', 'status' => 'IN PROGRESS'];

        $created = $this->api('POST', 'task-management/projects', $this->admin, $body);
        $created->assertStatus(201);
        $id = (int) $created->json('data.id');
        $row = $this->supportRow($id);
        $this->assertSame('STANDARD', $row->project_kind);
        $this->assertNull($row->parent_project_id);
        $this->assertNull($row->crm_organization_id);

        $this->api('GET', "task-management/projects/{$id}", $this->bob)->assertOk()->assertJsonPath('data.name', 'Plain project')->assertJsonPath('data.project_kind', 'STANDARD');
        $this->assertContains((string) $id, array_column($this->api('GET', 'task-management/projects', $this->bob)->json('data.projects'), 'id'), 'every person of the organisation still sees a main project');

        // Required fields are still required of a main project.
        foreach (['description', 'priority', 'start_date', 'due_date'] as $field) {
            $count = $this->projectCount();
            $this->api('POST', 'task-management/projects', $this->admin, array_diff_key($body, [$field => 1]))->assertStatus(422)->assertJsonPath("errors.{$field}.0", fn ($m) => is_string($m));
            $this->assertSame($count, $this->projectCount());
        }

        $this->api('PUT', "task-management/projects/{$id}", $this->admin, ['name' => 'Renamed', 'manager_id' => $this->admin] + $body)->assertOk();   // the creator of it
        $this->assertSame('Renamed', $this->supportRow($id)->name);
        $this->assertSame('STANDARD', $this->supportRow($id)->project_kind);
    }

    public function test_on_a_host_before_the_migration_the_generic_routes_work_as_main_projects_and_the_support_routes_say_so(): void
    {
        \Illuminate\Support\Facades\Schema::table('task_management_projects', function ($table) {
            $table->dropIndex('tm_projects_tenant_kind_idx');
            $table->dropIndex('tm_projects_parent_idx');
        });
        \Illuminate\Support\Facades\Schema::table('task_management_projects', fn ($table) => $table->dropColumn(['project_kind', 'parent_project_id']));
        SupportProjects::forget();
        $this->assertFalse(SupportProjects::ready());
        $legacy = $this->project(['name' => 'Legacy']);

        $list = $this->api('GET', 'task-management/projects', $this->bob);
        $list->assertOk();
        $this->assertSame('STANDARD', $list->json('data.projects.0.project_kind'));
        $this->api('GET', "task-management/projects/{$legacy}", $this->bob)->assertOk();
        $this->api('POST', 'task-management/projects', $this->admin, [
            'name' => 'New plain', 'description' => 'd', 'manager_id' => $this->admin, 'priority' => 'High', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31',
        ])->assertStatus(201);

        $this->api('GET', 'support-projects', $this->admin)->assertStatus(503)->assertJsonPath('message', 'Support Projects is not set up on this server yet.');
        $this->api('POST', 'support-projects', $this->admin, $this->body(['manager_id' => $this->admin]))->assertStatus(503);
    }

    // ── a main project's implementations (D4) ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_main_project_lists_its_visible_support_projects_beside_its_own_percentage_which_they_do_not_change(): void
    {
        $doneTask = $this->task(['status' => 'COMPLETED']);
        $mainTask = $this->task();
        $this->fileTask($this->main, $doneTask);
        $this->fileTask($this->main, $mainTask);
        $mainBefore = $this->api('GET', "task-management/projects/{$this->main}", $this->admin)->json('data.progress');

        $late = (int) $this->create(['name' => 'Late one', 'parent_project_id' => $this->main, 'status' => 'IN PROGRESS', 'start_date' => '2026-11-01', 'due_date' => '2026-12-10'])->json('data.id');
        $fine = (int) $this->create(['name' => 'Fine one', 'crm_organization_id' => $this->orgB, 'parent_project_id' => $this->main, 'status' => 'IN PROGRESS', 'due_date' => '2027-03-31'])->json('data.id');
        $completed = (int) $this->create(['name' => 'Done one', 'parent_project_id' => $this->main, 'status' => 'COMPLETED', 'due_date' => '2026-12-01'])->json('data.id');
        $archived = (int) $this->create(['name' => 'Archived one', 'parent_project_id' => $this->main])->json('data.id');
        DB::table('task_management_projects')->where('id', $archived)->update(['status' => 'ARCHIVED', 'archived_at' => now()]);
        $unrelated = (int) $this->create(['name' => 'Under nobody'])->json('data.id');
        // One overdue task makes the otherwise-fine project late.
        $overdue = $this->task(['task_date' => '2026-12-01', 'status' => 'PENDING']);
        $this->fileTask($fine, $overdue);

        $response = $this->api('GET', "task-management/projects/{$this->main}/implementations", $this->admin);

        $response->assertOk();
        $this->assertSame(['total' => 3, 'active' => 2, 'late' => 2], $response->json('data.summary'), 'archived is left out; completed is not active; late = past its due date or holding an overdue task');
        $this->assertEqualsCanonicalizing([$late, $fine, $completed], array_map('intval', array_column($response->json('data.implementations'), 'id')));
        $this->assertNotContains($unrelated, array_map('intval', array_column($response->json('data.implementations'), 'id')));
        $this->assertSame('Main project', $response->json('data.project.name'));
        $row = collect($response->json('data.implementations'))->firstWhere('id', (string) $fine);
        $this->assertSame(1, $row['counts']['overdue']);
        $this->assertSame(1, $row['counts']['tasks']);

        // D4: the main project's own percentage is what it was before they existed.
        $this->assertSame($mainBefore, $this->api('GET', "task-management/projects/{$this->main}", $this->admin)->json('data.progress'));
        $this->assertSame(50, $mainBefore);
    }

    public function test_the_implementations_of_a_project_that_is_not_there_or_is_not_ours_are_not_found(): void
    {
        $theirs = $this->project(['sub_institute_id' => $this->OTHER_T]);

        $this->api('GET', "task-management/projects/{$theirs}/implementations", $this->admin)->assertStatus(404);
        $this->api('GET', 'task-management/projects/987654/implementations', $this->admin)->assertStatus(404);
        $this->api('GET', "task-management/projects/{$this->main}/implementations", $this->admin)->assertOk()->assertJsonPath('data.summary', ['total' => 0, 'active' => 0, 'late' => 0]);
    }
}
