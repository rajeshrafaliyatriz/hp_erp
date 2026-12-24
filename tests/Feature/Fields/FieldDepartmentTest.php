<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use App\Services\Fields\FieldPresenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FieldDepartmentTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        Schema::create('hrms_departments', function ($table): void {
            $table->id();
            $table->string('department');
            $table->unsignedBigInteger('parent_id')->default(0);
            $table->string('code')->nullable();
            $table->text('description')->nullable();
            $table->text('tasks')->nullable();
            $table->text('roles_responsibility')->nullable();
            $table->unsignedTinyInteger('status')->default(1);
            $table->unsignedTinyInteger('is_calculated')->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('head_user_id')->nullable();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });
    }

    public function test_the_registry_names_the_department_tenant_and_all_write_route_families(): void
    {
        $entity = app(EntityRegistry::class)->find('hrms_departments');

        $this->assertNotNull($entity);
        $this->assertSame('hrms_departments', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('role_set', $entity->policy['type']);
        foreach ([
            ['method' => 'POST', 'uri' => 'api/departments-management', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/departments-management/{departments_management}', 'surface' => 'edit', 'id_param' => 'departments_management'],
            ['method' => 'PATCH', 'uri' => 'api/departments-management/{departments_management}', 'surface' => 'edit', 'id_param' => 'departments_management'],
            ['method' => 'DELETE', 'uri' => 'api/departments-management/{departments_management}', 'surface' => 'edit', 'id_param' => 'departments_management'],
            ['method' => 'POST', 'uri' => 'api/departments-management/{id}/duplicate', 'surface' => 'edit'],
            ['method' => 'POST', 'uri' => 'api/departments-management/{id}/employees', 'surface' => 'edit'],
            ['method' => 'DELETE', 'uri' => 'api/departments-management/{id}/employees', 'surface' => 'edit'],
            ['method' => 'POST', 'uri' => 'api/departments-management/{id}/merge', 'surface' => 'edit'],
            ['method' => 'PATCH', 'uri' => 'api/departments-management/{id}/head', 'surface' => 'edit'],
            ['method' => 'PATCH', 'uri' => 'api/departments-management/{id}/parent', 'surface' => 'edit'],
            ['method' => 'POST', 'uri' => 'api/departments-management/reorder', 'surface' => 'edit'],
            ['method' => 'POST', 'uri' => 'api/reporting-line/assign', 'surface' => 'edit'],
            ['method' => 'POST', 'uri' => 'api/reporting-line/bulk', 'surface' => 'edit'],
            ['method' => 'POST', 'uri' => 'api/reporting-line/department-head', 'surface' => 'edit'],
        ] as $guard) {
            $this->assertContains($guard, $entity->guard);
        }
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_department(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->departmentField(['required' => 1]);

        $response = $this->postJson('/api/departments-management', ['department' => 'Finance'], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('hrms_departments')->count());
    }

    public function test_the_real_create_and_update_routes_save_department_answers(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->departmentField(['required' => 1]);

        $created = $this->postJson('/api/departments-management', [
            'department' => 'Finance',
            'custom_fields' => [(string) $field => 'Primary department note'],
        ], $admin['h'])->assertCreated();
        $id = (int) $created->json('data.id');

        $this->assertSame('Primary department note', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'hrms_departments',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));

        $this->putJson("/api/departments-management/{$id}", [
            'department' => 'Finance & Accounts',
            'custom_fields' => [(string) $field => 'Updated department note'],
        ], $admin['h'])->assertOk();

        $this->assertSame('Updated department note', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'hrms_departments',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));
    }

    public function test_another_organisation_cannot_update_a_department_and_role_and_sensitive_rules_hold(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $roleLimited = $this->fapi('POST', '/fields', $adminA, [
            'entity' => 'hrms_departments',
            'label' => 'HR-only department note',
            'type' => 'text',
            'view_roles' => ['hr_manager'],
        ])->assertCreated()->json('data.id');
        $sensitive = $this->fapi('POST', '/fields', $adminA, [
            'entity' => 'hrms_departments',
            'label' => 'Confidential department note',
            'type' => 'text',
            'sensitive' => true,
        ])->assertCreated()->json('data.id');

        $created = $this->postJson('/api/departments-management', [
            'department' => 'Restricted department',
            'custom_fields' => [(string) $sensitive => 'SECRET-DEPARTMENT-4471'],
        ], $adminA['h'])->assertCreated();
        $id = (int) $created->json('data.id');

        $adminB = $this->fieldsAdmin(self::B);
        $this->putJson("/api/departments-management/{$id}", ['department' => 'Cross-tenant edit'], $adminB['h'])->assertNotFound();
        $this->assertSame('Restricted department', DB::table('hrms_departments')->where('id', $id)->value('department'));

        $hr = $this->person('hr_manager', [], self::A);
        $executive = $this->person('hr_executive', [], self::A);
        $hrFields = $this->fapi('GET', "/resolve/hrms_departments/edit?record={$id}", $hr)->assertOk()->json('data.fields');
        $executiveFields = $this->fapi('GET', "/resolve/hrms_departments/edit?record={$id}", $executive)->assertOk()->json('data.fields');

        $this->assertContains($roleLimited, array_column($hrFields, 'id'));
        $this->assertNotContains($roleLimited, array_column($executiveFields, 'id'));

        $list = $this->fapi('GET', "/values/hrms_departments?ids={$id}", $hr)->assertOk()->json('data');
        $this->assertSame(FieldPresenter::MASK, $list['values'][(string) $id][(string) $sensitive]);
        $this->assertStringNotContainsString('SECRET-DEPARTMENT-4471', json_encode($list));
    }

    /** @param array<string, mixed> $over */
    private function departmentField(array $over = []): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId($over + [
            'table_name' => 'hrms_departments',
            'field_name' => 'department_note_' . uniqid(),
            'field_label' => 'Department note',
            'field_type' => 'text',
            'status' => 1,
            'is_deleted' => 'N',
            'common_to_all' => 0,
            'required' => 0,
            'sort_order' => 1,
            'sub_institute_id' => self::A,
            'scope' => 'org',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
