<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FieldPerformanceAppraisalTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        // The real migration builds the performance tables. `jobrole_id` on the appraisals (a later migration) is MySQL-only DDL, so it is added by hand; the employee columns and the
        // departments table are what the controller joins to and the platform fixture does not have.
        (require base_path('database/migrations/2026_07_30_100000_create_performance_module_tables.php'))->up();
        Schema::table('s_performance_appraisals', function ($table): void {
            $table->unsignedBigInteger('jobrole_id')->nullable();
        });
        Schema::table('tbluser', function ($table): void {
            $table->unsignedBigInteger('department_id')->nullable();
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

    public function test_the_appraisal_registry_names_the_existing_appraisal_write_routes_and_the_hosts_role_tier(): void
    {
        $entity = app(EntityRegistry::class)->find('s_performance_appraisals');

        $this->assertNotNull($entity, 's_performance_appraisals is not in the registry');
        // the entry is healthy against the real table of this world: its columns and surfaces exist, so the registry names nothing wrong about it
        $this->assertSame([], array_values(array_filter(app(EntityRegistry::class)->problems(), static fn (string $line): bool => str_starts_with($line, 's_performance_appraisals: '))));
        $this->assertSame('s_performance_appraisals', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('deleted_at', $entity->deletedColumn);
        $this->assertSame('talent', $entity->module);
        // the host's gate is `subject:record_owners` (App\Support\SubjectAuthority::RECORD_OWNERS)
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertEqualsCanonicalizing(['administrator', 'hr_manager', 'hr_executive'], $entity->policy['view']);
        $this->assertEqualsCanonicalizing(['administrator', 'hr_manager', 'hr_executive'], $entity->policy['edit']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/performance/appraisals', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/performance/appraisals/{id}', 'surface' => 'edit'],
        ], $entity->guard);
        $this->assertSame('talent', config('platform_services.custom_field_tables.s_performance_appraisals.module'));
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_an_appraisal(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        $employee = $this->employee(self::A);

        $response = $this->postJson('/api/performance/appraisals', ['user_id_target' => $employee, 'recommendation' => 'retain'], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('s_performance_appraisals')->count());
    }

    public function test_create_and_edit_save_the_answer_with_the_appraisal(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        $employee = $this->employee(self::A);

        $id = (int) $this->postJson('/api/performance/appraisals', [
            'user_id_target' => $employee, 'recommendation' => 'retain',
            'custom_fields' => [(string) $field => 'Review with the owner'],
        ], $admin['h'])->assertCreated()->json('data.id');

        $this->assertGreaterThan(0, $id);
        $this->assertSame('Review with the owner', $this->storedAnswer($id, $field));

        $this->putJson("/api/performance/appraisals/{$id}", [
            'recommendation' => 'promote',
            'custom_fields' => [(string) $field => 'Approved by the owner'],
        ], $admin['h'])->assertOk();

        $this->assertSame('promote', DB::table('s_performance_appraisals')->where('id', $id)->value('recommendation'));
        $this->assertSame('Approved by the owner', $this->storedAnswer($id, $field));
    }

    public function test_another_organisation_cannot_read_or_write_the_answer_of_an_appraisal(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        $id = $this->appraisalWithAnswer($admin, $field, 'APPRAISAL-SECRET-9916');

        $adminB = $this->person('administrator', [], self::B);

        $this->putJson("/api/performance/appraisals/{$id}", ['recommendation' => 'exit', 'custom_fields' => [(string) $field => 'Tampered answer']], $adminB['h'])->assertNotFound();
        $this->assertSame('retain', DB::table('s_performance_appraisals')->where('id', $id)->value('recommendation'));
        $this->assertSame('APPRAISAL-SECRET-9916', $this->storedAnswer($id, $field));

        $other = $this->fieldsAdmin(self::B);
        $this->fapi('GET', "/values/s_performance_appraisals/{$id}", $other)->assertStatus(404);
        $this->assertStringNotContainsString('APPRAISAL-SECRET-9916', $this->fapi('GET', "/values/s_performance_appraisals?ids={$id}", $other)->getContent());
        $this->fapi('POST', "/values/s_performance_appraisals/{$id}", $other, ['values' => [(string) $field => 'Tampered answer']])->assertStatus(404);
        $this->assertSame('APPRAISAL-SECRET-9916', $this->storedAnswer($id, $field));
    }

    public function test_a_person_without_the_hosts_role_is_refused_exactly_as_the_host_refuses(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        $id = $this->appraisalWithAnswer($admin, $field, 'Owner note');
        $employee = $this->employee(self::A);

        // a reporting manager (who may write goals) and an employee are outside the host's tier for appraisals: the route says 403 before the controller runs
        foreach (['reporting_manager', 'employee'] as $role) {
            $person = $this->person($role, [], self::A);

            $this->postJson('/api/performance/appraisals', ['user_id_target' => $employee, 'recommendation' => 'exit', 'custom_fields' => [(string) $field => 'Sneaky']], $person['h'])->assertStatus(403);
            $this->putJson("/api/performance/appraisals/{$id}", ['recommendation' => 'exit', 'custom_fields' => [(string) $field => 'Sneaky']], $person['h'])->assertStatus(403);
            $this->fapi('GET', "/values/s_performance_appraisals/{$id}", $person)->assertStatus(403);
            $this->fapi('POST', "/values/s_performance_appraisals/{$id}", $person, ['values' => [(string) $field => 'Sneaky']])->assertStatus(403);
        }

        $this->assertSame(1, DB::table('s_performance_appraisals')->count());
        $this->assertSame('retain', DB::table('s_performance_appraisals')->where('id', $id)->value('recommendation'));
        $this->assertSame('Owner note', $this->storedAnswer($id, $field));

        // an HR executive is inside it: the host lets them write an appraisal, and so do the answers
        $hr = $this->person('hr_executive', [], self::A);
        $newId = (int) $this->postJson('/api/performance/appraisals', ['user_id_target' => $employee, 'recommendation' => 'retain', 'custom_fields' => [(string) $field => 'From HR']], $hr['h'])->assertCreated()->json('data.id');
        $this->assertSame('From HR', $this->storedAnswer($newId, $field));
        $this->putJson("/api/performance/appraisals/{$newId}", ['recommendation' => 'promote', 'custom_fields' => [(string) $field => 'From HR again']], $hr['h'])->assertOk();
        $this->assertSame('From HR again', $this->storedAnswer($newId, $field));
    }

    private function storedAnswer(int $id, int $field): ?string
    {
        return DB::table('g2g_custom_field_values')->where(['record_table' => 's_performance_appraisals', 'record_id' => $id, 'field_id' => $field])->value('value');
    }

    /** @param array{h: array<string, string>} $admin */
    private function appraisalWithAnswer(array $admin, int $field, string $answer): int
    {
        return (int) $this->postJson('/api/performance/appraisals', [
            'user_id_target' => $this->employee(self::A), 'recommendation' => 'retain',
            'custom_fields' => [(string) $field => $answer],
        ], $admin['h'])->assertCreated()->json('data.id');
    }

    private function requiredField(): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId([
            'table_name' => 's_performance_appraisals', 'field_name' => 'appraisal_owner_note', 'field_label' => 'Appraisal owner note', 'field_type' => 'text',
            'status' => 1, 'is_deleted' => 'N', 'common_to_all' => 0, 'required' => 1, 'sort_order' => 1, 'sub_institute_id' => self::A,
            'scope' => 'org', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
