<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * S12 batch, track B, record 1: the hiring team (`talent_team_members`). The real routes are `POST api/talent/hiring-team` (HiringTeamController@store) and
 * `PUT api/talent/hiring-team/{id}` (@update), written by `profile:admin,hr`; the roster is read by `profile:admin,hr,recruiter`. The table has no creating migration in the
 * repository (the 2026_09_03_170000 migration only ALTERs a table that exists on the databases), so this test builds it with the columns the controller reads and writes.
 */
final class FieldTalentTeamMemberTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        Schema::table('tbluser', function ($table): void {
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('employee_id')->nullable();
            // the real employee number (the controller reads this one; `employee_id` is the link to the person's supervisor)
            $table->string('employee_no')->nullable();
        });
        Schema::create('hrms_departments', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('department');
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_team_members', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('role', 30)->nullable()->default('Recruiter');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_hiring_team_registry_names_the_real_write_routes_and_copies_the_hosts_role_gate(): void
    {
        $entity = app(EntityRegistry::class)->find('talent_team_members');

        $this->assertNotNull($entity, 'talent_team_members is registered');
        $this->assertSame('talent_team_members', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('deleted_at', $entity->deletedColumn);
        $this->assertSame('talent', $entity->module);
        $this->assertSame('role_set', $entity->policy['type']);
        // profile:admin,hr,recruiter reads the roster; profile:admin,hr writes it (routes/api.php, "Who in this institute recruits, screens and interviews").
        $this->assertEqualsCanonicalizing(['administrator', 'hr_manager', 'hr_executive', 'recruiter'], $entity->policy['view']);
        $this->assertEqualsCanonicalizing(['administrator', 'hr_manager', 'hr_executive'], $entity->policy['edit']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/talent/hiring-team', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/talent/hiring-team/{id}', 'surface' => 'edit'],
        ], $entity->guard);
        $this->assertSame([], array_values(array_filter(app(EntityRegistry::class)->problems(), fn (string $problem) => str_starts_with($problem, 'talent_team_members:'))), 'the registry finds nothing wrong with this entry');
        $this->assertSame('Hiring team member', config('platform_services.custom_field_tables.talent_team_members.label'));
        $this->assertSame('talent', config('platform_services.custom_field_tables.talent_team_members.module'));
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_adding_anyone(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $employee = $this->employee(self::A);
        $field = $this->requiredField();

        $response = $this->postJson('/api/talent/hiring-team', ['user_id' => $employee, 'role' => 'Recruiter'], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('talent_team_members')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
    }

    public function test_create_and_edit_save_the_answer_with_the_team_member_and_the_active_toggle_leaves_it_alone(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $employee = $this->employee(self::A);
        $field = $this->requiredField();

        $created = $this->postJson('/api/talent/hiring-team', [
            'user_id' => $employee,
            'role' => 'Interviewer',
            'custom_fields' => [(string) $field => 'Panel for engineering'],
        ], $admin['h'])->assertCreated();
        $id = (int) $created->json('data.id');

        $this->assertGreaterThan(0, $id);
        $this->assertSame($employee, (int) DB::table('talent_team_members')->where('id', $id)->value('user_id'));
        $this->assertSame('Panel for engineering', $this->answer($id, $field));

        // The roster's own Deactivate button sends only `active`: it must keep working and must not touch the answer.
        $this->putJson("/api/talent/hiring-team/{$id}", ['active' => false], $admin['h'])->assertOk();
        $this->assertSame(0, (int) DB::table('talent_team_members')->where('id', $id)->value('active'));
        $this->assertSame('Panel for engineering', $this->answer($id, $field));

        $this->putJson("/api/talent/hiring-team/{$id}", [
            'role' => 'Recruiter',
            'custom_fields' => [(string) $field => 'Panel for sales'],
        ], $admin['h'])->assertOk();

        $this->assertSame('Recruiter', DB::table('talent_team_members')->where('id', $id)->value('role'));
        $this->assertSame('Panel for sales', $this->answer($id, $field));
    }

    public function test_another_organisation_can_neither_read_nor_write_the_answer(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $employee = $this->employee(self::A);
        $field = $this->requiredField();
        $sensitive = $this->fapi('POST', '/fields', $adminA, [
            'entity' => 'talent_team_members', 'label' => 'Confidential panel note', 'type' => 'text', 'sensitive' => true,
        ])->assertCreated()->json('data.id');

        $id = (int) $this->postJson('/api/talent/hiring-team', [
            'user_id' => $employee,
            'role' => 'Recruiter',
            'custom_fields' => [(string) $field => 'Panel for engineering', (string) $sensitive => 'PANEL-SECRET-4471'],
        ], $adminA['h'])->assertCreated()->json('data.id');

        $adminB = $this->fieldsAdmin(self::B);

        // The host answers an unknown row with 404 (the tenant predicate sits inside the lookup), and the guard writes nothing after a refusal.
        $this->putJson("/api/talent/hiring-team/{$id}", [
            'role' => 'Interviewer',
            'custom_fields' => [(string) $field => 'Tampered'],
        ], $adminB['h'])->assertNotFound();
        $this->assertSame('Recruiter', DB::table('talent_team_members')->where('id', $id)->value('role'));
        $this->assertSame('Panel for engineering', $this->answer($id, $field));

        // The generic routes refuse another organisation's record as well, and never reveal the answer.
        $this->fapi('POST', "/values/talent_team_members/{$id}", $adminB, ['values' => [(string) $field => 'Tampered']])->assertNotFound();
        $this->assertSame('Panel for engineering', $this->answer($id, $field));

        $read = $this->fapi('GET', "/values/talent_team_members?ids={$id}", $adminB)->assertOk()->json('data');
        $this->assertStringNotContainsString('Panel for engineering', json_encode($read));
        $this->assertStringNotContainsString('PANEL-SECRET-4471', json_encode($read));
        $this->assertStringContainsString('Panel for engineering', json_encode($this->fapi('GET', "/values/talent_team_members/{$id}", $adminA)->assertOk()->json('data')), "the record's own organisation can still read it");
    }

    public function test_a_person_without_the_hosts_write_right_is_refused_exactly_as_the_host_refuses(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $employeeUser = $this->employee(self::A);
        $field = $this->fapi('POST', '/fields', $admin, [
            'entity' => 'talent_team_members', 'label' => 'Panel note', 'type' => 'text',
        ])->assertCreated()->json('data.id');

        $id = (int) $this->postJson('/api/talent/hiring-team', [
            'user_id' => $employeeUser,
            'role' => 'Recruiter',
            'custom_fields' => [(string) $field => 'Original note'],
        ], $admin['h'])->assertCreated()->json('data.id');

        // A recruiter may read the roster but not change it (`profile:admin,hr`); an ordinary employee may do neither.
        $recruiter = $this->person('recruiter', [], self::A);
        $employee = $this->person('employee', [], self::A);
        $second = $this->employee(self::A);

        foreach ([$recruiter, $employee] as $caller) {
            $this->postJson('/api/talent/hiring-team', [
                'user_id' => $second,
                'role' => 'Recruiter',
                'custom_fields' => [(string) $field => 'Sneaked in'],
            ], $caller['h'])->assertForbidden();

            $this->putJson("/api/talent/hiring-team/{$id}", [
                'role' => 'Interviewer',
                'custom_fields' => [(string) $field => 'Sneaked in'],
            ], $caller['h'])->assertForbidden();
        }

        $this->assertSame(1, DB::table('talent_team_members')->count());
        $this->assertSame('Recruiter', DB::table('talent_team_members')->where('id', $id)->value('role'));
        $this->assertSame('Original note', $this->answer($id, $field));

        // The generic route follows the same rule: a recruiter may see the answer, may not change it, and an employee may not even see it.
        $this->fapi('POST', "/values/talent_team_members/{$id}", $recruiter, ['values' => [(string) $field => 'Sneaked in']])->assertForbidden();
        $this->assertSame('Original note', $this->answer($id, $field));
        $seen = $this->fapi('GET', "/values/talent_team_members/{$id}", $recruiter)->assertOk()->json('data');
        $this->assertStringContainsString('Original note', json_encode($seen));
        $this->fapi('GET', "/values/talent_team_members/{$id}", $employee)->assertForbidden();
    }

    private function answer(int $id, int $field): ?string
    {
        $value = DB::table('g2g_custom_field_values')->where([
            'record_table' => 'talent_team_members', 'record_id' => $id, 'field_id' => $field,
        ])->value('value');

        return $value === null ? null : (string) $value;
    }

    private function requiredField(): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId([
            'table_name' => 'talent_team_members', 'field_name' => 'panel_note', 'field_label' => 'Panel note', 'field_type' => 'text',
            'status' => 1, 'is_deleted' => 'N', 'common_to_all' => 0, 'required' => 1, 'sort_order' => 1, 'sub_institute_id' => self::A,
            'scope' => 'org', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
