<?php

namespace Tests\Feature\ProjectManagement;

use App\Services\TaskManagement\SupportProjects;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * Project Management merge, Track A, 3.2: `POST /projects` and `PUT /projects/{id}` (the generic door) accept `project_kind` (STANDARD, the default, or SUPPORT: "a Customer
 * implementation"), `crm_organization_id`, `parent_project_id`, `department_ids[]`, `primary_department_id` and `member_ids[]` under the rules of D1/D2 (a SUPPORT project needs a customer;
 * its main project is a STANDARD one of this organisation and year, not archived, depth one), and the 422 sentences are the ones the Support door has always given. A body kind is
 * validated and never trusted over the stored kind on an update. The Support door is the same as it was: it ignores a body `project_kind`, whatever it says.
 */
class ProjectKindCreateUpdateTest extends TestCase
{
    use SpliceWorld;

    private int $org;
    private int $main;
    private int $deptA;
    private int $deptB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();
        $this->org = $this->org(null, 'Acme Ltd');
        $this->main = $this->project(['name' => 'Main project']);
        $this->deptA = (int) DB::table('hrms_departments')->insertGetId(['department' => 'Alpha', 'sub_institute_id' => $this->T]);
        $this->deptB = (int) DB::table('hrms_departments')->insertGetId(['department' => 'Beta', 'sub_institute_id' => $this->T]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    /** @return array<string,mixed> the least a Customer implementation needs through the generic door: a name, the kind, a customer and a manager */
    private function body(array $over = []): array
    {
        return $over + ['name' => 'HRMS implementation', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'manager_id' => $this->admin];
    }

    private function create(array $over = [], ?int $as = null)
    {
        return $this->api('POST', 'task-management/projects', $as ?? $this->admin, $this->body($over));
    }

    private function stored(int $id): object
    {
        return DB::table('task_management_projects')->where('id', $id)->first();
    }

    private function projectCount(): int
    {
        return DB::table('task_management_projects')->count();
    }

    // ── create ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_customer_implementation_needs_only_a_name_a_customer_and_a_manager(): void
    {
        $response = $this->create();

        $response->assertStatus(201)->assertJsonPath('message', 'Project created successfully.')->assertJsonPath('data.project_kind', 'SUPPORT');
        $row = $this->stored((int) $response->json('data.id'));
        $this->assertSame('SUPPORT', $row->project_kind);
        $this->assertSame($this->org, (int) $row->crm_organization_id);
        $this->assertNull($row->parent_project_id);
        $this->assertSame('Medium', $row->priority, 'the priority nobody chose is the default one');
        $this->assertNull($row->description);
        $this->assertNull($row->start_date);
        $this->assertNull($row->due_date);
        $this->assertSame($this->admin, (int) $row->created_by);
        $this->assertSame([$this->admin], DB::table('task_management_project_members')->where('project_id', $row->id)->pluck('user_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_the_whole_form_is_stored_the_main_project_the_departments_with_their_primary_and_the_team(): void
    {
        $response = $this->create([
            'parent_project_id' => $this->main, 'department_ids' => [$this->deptA, $this->deptB], 'primary_department_id' => $this->deptB, 'member_ids' => [$this->ann, $this->bob],
            'start_date' => '2026-12-14', 'due_date' => '2027-03-31', 'description' => 'Roll out HRMS', 'priority' => 'High', 'sponsor_id' => $this->sponsor,
        ]);

        $response->assertStatus(201);
        $row = $this->stored((int) $response->json('data.id'));
        $this->assertSame($this->main, (int) $row->parent_project_id);
        $this->assertSame($this->deptB, (int) $row->department_id, 'the scalar column follows the primary');
        $this->assertSame([$this->deptA => 0, $this->deptB => 1], DB::table('task_management_project_departments')->where('project_id', $row->id)->pluck('is_primary', 'department_id')->map(fn ($v) => (int) $v)->all());
        $this->assertEqualsCanonicalizing([$this->admin, $this->sponsor, $this->ann, $this->bob], DB::table('task_management_project_members')->where('project_id', $row->id)->pluck('user_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('Main project', $response->json('data.parent_project_name'));
        $this->assertSame('High', $row->priority);
    }

    public function test_without_a_kind_the_generic_door_makes_a_main_project_even_when_it_names_a_customer(): void
    {
        $plain = $this->create(['project_kind' => null, 'description' => 'd', 'priority' => 'High', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31']);
        $absent = $this->api('POST', 'task-management/projects', $this->admin, ['name' => 'No kind', 'crm_organization_id' => $this->org, 'manager_id' => $this->admin, 'description' => 'd', 'priority' => 'High', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31']);
        $standard = $this->create(['project_kind' => 'STANDARD', 'description' => 'd', 'priority' => 'High', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31']);

        foreach ([$plain, $absent, $standard] as $response) {
            $response->assertStatus(201);
            $this->assertSame('STANDARD', $this->stored((int) $response->json('data.id'))->project_kind);
            $this->assertSame($this->org, (int) $this->stored((int) $response->json('data.id'))->crm_organization_id, 'a main project with a customer keeps working');
        }
    }

    public function test_a_main_project_still_needs_what_it_always_needed(): void
    {
        foreach (['description', 'priority', 'start_date', 'due_date'] as $field) {
            $body = ['name' => 'Main', 'manager_id' => $this->admin, 'description' => 'd', 'priority' => 'High', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31'];
            $before = $this->projectCount();
            $this->api('POST', 'task-management/projects', $this->admin, array_diff_key($body, [$field => 1]))->assertStatus(422)->assertJsonPath("errors.{$field}.0", fn ($m) => is_string($m));
            $this->assertSame($before, $this->projectCount());
        }
    }

    public function test_a_kind_that_is_neither_is_refused_and_nothing_is_written(): void
    {
        $before = $this->projectCount();

        $this->create(['project_kind' => 'IMPLEMENTATION'])->assertStatus(422)->assertJsonPath('errors.project_kind.0', fn ($m) => is_string($m));
        $this->create(['project_kind' => 'support'])->assertStatus(422);
        $this->create(['project_kind' => ['SUPPORT']])->assertStatus(422);

        $this->assertSame($before, $this->projectCount());
    }

    public function test_a_customer_implementation_without_a_customer_or_a_manager_is_refused(): void
    {
        $before = $this->projectCount();

        $this->create(['crm_organization_id' => null])->assertStatus(422)->assertJsonPath('errors.crm_organization_id.0', fn ($m) => is_string($m));
        $this->create(['manager_id' => null])->assertStatus(422)->assertJsonPath('errors.manager_id.0', fn ($m) => is_string($m));
        $this->create(['name' => ''])->assertStatus(422);
        $this->create(['start_date' => '2026-12-20', 'due_date' => '2026-12-10'])->assertStatus(422)->assertJsonPath('errors.due_date.0', fn ($m) => is_string($m));

        $this->assertSame($before, $this->projectCount());
    }

    public function test_the_customer_the_team_and_the_departments_must_belong_to_this_organisation(): void
    {
        $before = $this->projectCount();
        $theirs = $this->org($this->OTHER_T, 'Theirs');
        $deleted = $this->org(null, 'Gone');
        DB::table('crm_organizations')->where('id', $deleted)->update(['deleted_at' => now()]);
        $theirDept = (int) DB::table('hrms_departments')->insertGetId(['department' => 'Theirs', 'sub_institute_id' => $this->OTHER_T]);

        $this->create(['crm_organization_id' => $theirs])->assertStatus(422)->assertJsonPath('errors.crm_organization_id.0', 'That organization does not belong to this tenant.');
        $this->create(['crm_organization_id' => $deleted])->assertStatus(422)->assertJsonPath('errors.crm_organization_id.0', 'That organization does not belong to this tenant.');
        $this->create(['manager_id' => $this->olive])->assertStatus(422)->assertJsonPath('errors.member_ids.0', 'One or more selected users do not belong to this organization.');
        $this->create(['member_ids' => [$this->olive]])->assertStatus(422);
        $this->create(['department_ids' => [$theirDept]])->assertStatus(422)->assertJsonPath('errors.department_ids.0', 'One or more selected departments do not belong to this organisation.');
        $this->create(['primary_department_id' => $theirDept])->assertStatus(422);

        $this->assertSame($before, $this->projectCount());
    }

    public function test_a_main_project_must_be_a_main_project_of_this_organisation_and_year_that_is_not_archived_and_not_a_child(): void
    {
        $theirs = $this->project(['sub_institute_id' => $this->OTHER_T, 'name' => 'Theirs']);
        $lastYear = $this->project(['syear' => '2024', 'name' => 'Last year']);
        $archived = $this->project(['name' => 'Archived', 'status' => 'ARCHIVED', 'archived_at' => now()]);
        $support = (int) $this->create()->json('data.id');
        $child = $this->project(['name' => 'Corrupt child', 'parent_project_id' => $this->main]);
        $before = $this->projectCount();

        $sentence = fn (int $parent) => $this->create(['parent_project_id' => $parent])->assertStatus(422)->json('errors.parent_project_id.0');

        $this->assertSame('That main project was not found.', $sentence($theirs));
        $this->assertSame('That main project was not found.', $sentence($lastYear));
        $this->assertSame('That main project was not found.', $sentence(987654));
        $this->assertSame('That main project is archived.', $sentence($archived));
        $this->assertSame('A Support Project cannot be a main project.', $sentence($support));
        $this->assertSame('That project is itself under another project, so it cannot be a main project.', $sentence($child));
        $this->assertSame($before, $this->projectCount(), 'nothing was written');

        // Many customer implementations can hang under one main project.
        $a = (int) $this->create(['parent_project_id' => $this->main])->json('data.id');
        $b = (int) $this->create(['name' => 'Second', 'parent_project_id' => $this->main])->json('data.id');
        $this->assertSame([$this->main, $this->main], [(int) $this->stored($a)->parent_project_id, (int) $this->stored($b)->parent_project_id]);
    }

    public function test_a_main_project_cannot_be_placed_under_another_one(): void
    {
        $before = $this->projectCount();

        $this->api('POST', 'task-management/projects', $this->admin, [
            'name' => 'Another main project', 'description' => 'd', 'manager_id' => $this->admin, 'priority' => 'High', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31', 'parent_project_id' => $this->main,
        ])->assertStatus(422)->assertJsonPath('errors.parent_project_id.0', 'Only a Support Project can be placed under a main project.');

        $this->assertSame($before, $this->projectCount());
    }

    public function test_the_gate_of_the_route_is_the_one_it_always_was(): void
    {
        $this->create([], $this->pm)->assertStatus(403)->assertJsonPath('message', 'You do not have permission to perform this action.');
        $this->assertSame(0, DB::table('task_management_projects')->where('name', 'HRMS implementation')->count());
    }

    // ── update ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_kind_of_a_project_never_changes_by_an_update_whatever_the_body_says(): void
    {
        $support = (int) $this->create(['parent_project_id' => $this->main])->json('data.id');
        $standard = $this->project(['name' => 'Plain', 'manager_id' => $this->admin, 'created_by' => $this->admin]);
        $edit = ['name' => 'Renamed', 'manager_id' => $this->admin, 'description' => 'd', 'priority' => 'High', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31'];

        $this->api('PUT', "task-management/projects/{$support}", $this->admin, $edit + ['project_kind' => 'STANDARD'])->assertOk()->assertJsonPath('data.project_kind', 'SUPPORT');
        $this->assertSame('SUPPORT', $this->stored($support)->project_kind);
        $this->assertSame($this->org, (int) $this->stored($support)->crm_organization_id, 'a request that does not name the customer leaves it');
        $this->assertSame($this->main, (int) $this->stored($support)->parent_project_id, 'and leaves the main project');

        $this->api('PUT', "task-management/projects/{$standard}", $this->admin, $edit + ['project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org])->assertOk()->assertJsonPath('data.project_kind', 'STANDARD');
        $this->assertSame('STANDARD', $this->stored($standard)->project_kind, 'a main project is not made a Customer implementation by an update');

        $this->api('PUT', "task-management/projects/{$standard}", $this->admin, $edit + ['project_kind' => 'IMPLEMENTATION'])->assertStatus(422)->assertJsonPath('errors.project_kind.0', fn ($m) => is_string($m));
    }

    public function test_a_customer_implementation_can_change_its_customer_its_main_project_and_its_people_but_cannot_lose_its_customer(): void
    {
        $support = (int) $this->create()->json('data.id');
        $other = $this->org(null, 'Other Ltd');
        $secondMain = $this->project(['name' => 'Second main']);
        $edit = ['name' => 'HRMS implementation', 'manager_id' => $this->admin];

        $this->api('PUT', "task-management/projects/{$support}", $this->admin, $edit + ['crm_organization_id' => $other, 'parent_project_id' => $this->main, 'member_ids' => [$this->ann], 'department_ids' => [$this->deptA], 'primary_department_id' => $this->deptA])->assertOk();
        $row = $this->stored($support);
        $this->assertSame([$other, $this->main, $this->deptA], [(int) $row->crm_organization_id, (int) $row->parent_project_id, (int) $row->department_id]);
        $this->assertEqualsCanonicalizing([$this->admin, $this->ann], DB::table('task_management_project_members')->where('project_id', $support)->pluck('user_id')->map(fn ($v) => (int) $v)->all());

        $this->api('PUT', "task-management/projects/{$support}", $this->admin, $edit + ['parent_project_id' => $secondMain])->assertOk();
        $this->assertSame($secondMain, (int) $this->stored($support)->parent_project_id);
        $this->api('PUT', "task-management/projects/{$support}", $this->admin, $edit + ['parent_project_id' => null])->assertOk();
        $this->assertNull($this->stored($support)->parent_project_id, 'naming the main project with nothing takes it away');

        $this->api('PUT', "task-management/projects/{$support}", $this->admin, $edit + ['crm_organization_id' => null])->assertStatus(422)
            ->assertJsonPath('errors.crm_organization_id.0', 'A Support Project must belong to a customer organisation.');
        $this->assertSame($other, (int) $this->stored($support)->crm_organization_id);
        $this->api('PUT', "task-management/projects/{$support}", $this->admin, $edit + ['parent_project_id' => $support])->assertStatus(422)->assertJsonPath('errors.parent_project_id.0', 'A project cannot be its own main project.');
    }

    public function test_a_main_project_may_have_a_customer_but_never_a_main_project_of_its_own(): void
    {
        $standard = $this->project(['name' => 'Plain', 'manager_id' => $this->admin, 'created_by' => $this->admin]);
        $edit = ['name' => 'Plain', 'manager_id' => $this->admin, 'description' => 'd', 'priority' => 'High', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31'];

        $this->api('PUT', "task-management/projects/{$standard}", $this->admin, $edit + ['crm_organization_id' => $this->org])->assertOk();
        $this->assertSame($this->org, (int) $this->stored($standard)->crm_organization_id);
        $this->api('PUT', "task-management/projects/{$standard}", $this->admin, $edit + ['parent_project_id' => $this->main])->assertStatus(422)
            ->assertJsonPath('errors.parent_project_id.0', 'Only a Support Project can be placed under a main project.');
        $this->assertNull($this->stored($standard)->parent_project_id);
    }

    // ── the Support door is the same ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_support_door_still_ignores_a_body_kind_whatever_it_says(): void
    {
        $this->grantMenu($this->P_PRIVILEGED, SupportProjects::MENU_LINK, ['view', 'add', 'edit']);
        $body = ['name' => 'Through the old door', 'crm_organization_id' => $this->org, 'manager_id' => $this->admin];

        foreach (['STANDARD', 'IMPLEMENTATION', '', 'support'] as $kind) {
            $response = $this->api('POST', 'support-projects', $this->admin, $body + ['project_kind' => $kind]);
            $response->assertStatus(201);
            $this->assertSame('SUPPORT', $this->stored((int) $response->json('data.id'))->project_kind, "body kind '{$kind}' is ignored");
        }

        $id = (int) $this->api('POST', 'support-projects', $this->admin, $body)->json('data.id');
        $this->api('PUT', "support-projects/{$id}", $this->admin, ['name' => 'Renamed', 'manager_id' => $this->admin, 'project_kind' => 'STANDARD'])->assertOk();
        $this->assertSame('SUPPORT', $this->stored($id)->project_kind);
        // A main project is not found through it (as before), and a Support Project still needs its customer there.
        $this->api('GET', "support-projects/{$this->main}", $this->admin)->assertStatus(404);
        $this->api('POST', 'support-projects', $this->admin, ['name' => 'No customer', 'manager_id' => $this->admin])->assertStatus(422)->assertJsonPath('errors.crm_organization_id.0', fn ($m) => is_string($m));
    }

    public function test_on_a_host_before_the_migration_a_customer_implementation_is_refused_with_the_support_doors_sentence_and_a_main_project_still_works(): void
    {
        Schema::table('task_management_projects', function ($table) {
            $table->dropIndex('tm_projects_tenant_kind_idx');
            $table->dropIndex('tm_projects_parent_idx');
        });
        Schema::table('task_management_projects', fn ($table) => $table->dropColumn(['project_kind', 'parent_project_id']));
        SupportProjects::forget();
        $this->assertFalse(SupportProjects::ready());

        $this->create()->assertStatus(503)->assertJsonPath('message', 'Support Projects is not set up on this server yet.');
        $this->api('POST', 'task-management/projects', $this->admin, [
            'name' => 'Plain', 'description' => 'd', 'manager_id' => $this->admin, 'priority' => 'High', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31',
        ])->assertStatus(201);
        $this->api('GET', 'task-management/projects/implementation-options', $this->admin)->assertStatus(503);
    }
}
