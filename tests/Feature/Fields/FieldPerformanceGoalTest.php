<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FieldPerformanceGoalTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        // The real migrations build the performance tables (and the goal's competency column). `jobrole_id` on the appraisals is MySQL-only DDL, so the goal test does not need it; the
        // employee columns and the departments table are what the controller joins to and the platform fixture does not have.
        foreach (['2026_07_30_100000_create_performance_module_tables', '2026_08_11_000600_add_competency_to_performance_goals'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        Schema::table('tbluser', function ($table): void {
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('reporting_manager_id')->nullable();   // the team of a reporting manager is read from it (23 Dec 2026)
            $table->string('employee_no')->nullable();
        });
        Schema::create('hrms_departments', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->string('department')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_goal_registry_names_the_existing_goal_write_routes_and_the_hosts_role_tier(): void
    {
        $entity = app(EntityRegistry::class)->find('s_performance_goals');

        $this->assertNotNull($entity, 's_performance_goals is not in the registry');
        // the entry is healthy against the real table of this world: its columns and surfaces exist, so the registry names nothing wrong about it
        $this->assertSame([], array_values(array_filter(app(EntityRegistry::class)->problems(), static fn (string $line): bool => str_starts_with($line, 's_performance_goals: '))));
        $this->assertSame('s_performance_goals', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('deleted_at', $entity->deletedColumn);
        $this->assertSame('talent', $entity->module);
        // the host's gate is `subject:people_managers` (App\Support\SubjectAuthority::PEOPLE_MANAGERS)
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertEqualsCanonicalizing(['administrator', 'hr_manager', 'hr_executive', 'reporting_manager', 'department_head'], $entity->policy['view']);
        $this->assertEqualsCanonicalizing(['administrator', 'hr_manager', 'hr_executive', 'reporting_manager', 'department_head'], $entity->policy['edit']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/performance/goals', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/performance/goals/{id}', 'surface' => 'edit'],
        ], $entity->guard);
        $this->assertSame('talent', config('platform_services.custom_field_tables.s_performance_goals.module'));
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_goal(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        $owner = $this->employee(self::A);

        $response = $this->postJson('/api/performance/goals', ['title' => 'Deliver the roadmap', 'user_id_target' => $owner], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('s_performance_goals')->count());
    }

    public function test_create_and_edit_save_the_answer_with_the_goal(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        $owner = $this->employee(self::A);

        $id = (int) $this->postJson('/api/performance/goals', [
            'title' => 'Deliver the roadmap', 'user_id_target' => $owner,
            'custom_fields' => [(string) $field => 'Review with the owner'],
        ], $admin['h'])->assertCreated()->json('data.id');

        $this->assertGreaterThan(0, $id);
        $this->assertSame('Review with the owner', $this->storedAnswer($id, $field));

        $this->putJson("/api/performance/goals/{$id}", [
            'title' => 'Deliver the roadmap (revised)',
            'custom_fields' => [(string) $field => 'Approved by the owner'],
        ], $admin['h'])->assertOk();

        $this->assertSame('Deliver the roadmap (revised)', DB::table('s_performance_goals')->where('id', $id)->value('title'));
        $this->assertSame('Approved by the owner', $this->storedAnswer($id, $field));
    }

    public function test_another_organisation_cannot_read_or_write_the_answer_of_a_goal(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        $id = $this->goalWithAnswer($admin, $field, 'GOAL-SECRET-8815');

        $adminB = $this->person('administrator', [], self::B);

        $this->putJson("/api/performance/goals/{$id}", ['title' => 'Tampered', 'custom_fields' => [(string) $field => 'Tampered answer']], $adminB['h'])->assertNotFound();
        $this->assertSame('Deliver the roadmap', DB::table('s_performance_goals')->where('id', $id)->value('title'));
        $this->assertSame('GOAL-SECRET-8815', $this->storedAnswer($id, $field));

        $other = $this->fieldsAdmin(self::B);
        $this->fapi('GET', "/values/s_performance_goals/{$id}", $other)->assertStatus(404);
        $this->assertStringNotContainsString('GOAL-SECRET-8815', $this->fapi('GET', "/values/s_performance_goals?ids={$id}", $other)->getContent());
        $this->fapi('POST', "/values/s_performance_goals/{$id}", $other, ['values' => [(string) $field => 'Tampered answer']])->assertStatus(404);
        $this->assertSame('GOAL-SECRET-8815', $this->storedAnswer($id, $field));
    }

    public function test_a_person_without_the_hosts_role_is_refused_exactly_as_the_host_refuses(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        $id = $this->goalWithAnswer($admin, $field, 'Owner note');
        $owner = $this->employee(self::A);

        // an employee and an executive are outside the host's tier: the route says 403 before the controller runs
        foreach (['employee', 'executive'] as $role) {
            $person = $this->person($role, [], self::A);

            $this->postJson('/api/performance/goals', ['title' => 'Sneaky goal', 'user_id_target' => $owner, 'custom_fields' => [(string) $field => 'Sneaky']], $person['h'])->assertStatus(403);
            $this->putJson("/api/performance/goals/{$id}", ['title' => 'Sneaky edit', 'custom_fields' => [(string) $field => 'Sneaky']], $person['h'])->assertStatus(403);
            $this->fapi('GET', "/values/s_performance_goals/{$id}", $person)->assertStatus(403);
            $this->fapi('POST', "/values/s_performance_goals/{$id}", $person, ['values' => [(string) $field => 'Sneaky']])->assertStatus(403);
        }

        $this->assertSame(1, DB::table('s_performance_goals')->count());
        $this->assertSame('Deliver the roadmap', DB::table('s_performance_goals')->where('id', $id)->value('title'));
        $this->assertSame('Owner note', $this->storedAnswer($id, $field));

        // a reporting manager is inside it: the host lets them write a goal, and so do the answers
        $manager = $this->person('reporting_manager', [], self::A);
        // the owner is in the manager's team: since 23 Dec 2026 a reporting manager writes the goals of their own team only
        DB::table('tbluser')->where('id', $owner)->update(['reporting_manager_id' => $manager['id']]);
        $newId = (int) $this->postJson('/api/performance/goals', ['title' => 'Team goal', 'user_id_target' => $owner, 'custom_fields' => [(string) $field => 'From the manager']], $manager['h'])->assertCreated()->json('data.id');
        $this->assertSame('From the manager', $this->storedAnswer($newId, $field));
        $this->putJson("/api/performance/goals/{$newId}", ['title' => 'Team goal v2', 'custom_fields' => [(string) $field => 'From the manager again']], $manager['h'])->assertOk();
        $this->assertSame('From the manager again', $this->storedAnswer($newId, $field));
    }

    private function storedAnswer(int $id, int $field): ?string
    {
        return DB::table('g2g_custom_field_values')->where(['record_table' => 's_performance_goals', 'record_id' => $id, 'field_id' => $field])->value('value');
    }

    /** @param array{h: array<string, string>} $admin */
    private function goalWithAnswer(array $admin, int $field, string $answer): int
    {
        return (int) $this->postJson('/api/performance/goals', [
            'title' => 'Deliver the roadmap', 'user_id_target' => $this->employee(self::A),
            'custom_fields' => [(string) $field => $answer],
        ], $admin['h'])->assertCreated()->json('data.id');
    }

    private function requiredField(): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId([
            'table_name' => 's_performance_goals', 'field_name' => 'goal_owner_note', 'field_label' => 'Goal owner note', 'field_type' => 'text',
            'status' => 1, 'is_deleted' => 'N', 'common_to_all' => 0, 'required' => 1, 'sort_order' => 1, 'sub_institute_id' => self::A,
            'scope' => 'org', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
