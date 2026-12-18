<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use App\Services\Fields\FieldPresenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FieldLeaveTypeTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        Schema::create('hrms_leave_types', function ($table): void {
            $table->bigIncrements('id');
            $table->string('leave_type_id', 30)->nullable();
            $table->string('leave_type', 30)->nullable();
            $table->integer('sort_order')->nullable();
            $table->integer('status')->default(1);
            $table->boolean('carry_forward')->default(false);
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });

        Schema::create('hrms_leave_role_permissions', function ($table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->string('role_name');
            $table->string('scope')->default('Self');
            foreach (['approve_leave', 'view_reports', 'configure_settings', 'bulk_operations', 'escalation_rights', 'user_management'] as $permission) {
                $table->boolean($permission)->default(false);
            }
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_registry_names_the_leave_type_tenant_and_all_three_write_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('hrms_leave_types');

        $this->assertNotNull($entity);
        $this->assertSame('hrms_leave_types', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/leave/leave-types', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PATCH', 'uri' => 'api/leave/leave-types/{id}/status', 'surface' => 'edit'],
            ['method' => 'PUT', 'uri' => 'api/leave/leave-types/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_the_real_create_route_rejects_a_missing_required_answer_before_creating_a_leave_type(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, [
            'entity' => 'hrms_leave_types',
            'label' => 'Leave type note',
            'type' => 'text',
            'required' => true,
        ]);

        $response = $this->postJson('/api/leave/leave-types', ['leave_type' => 'Casual Leave'], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')['custom_fields.' . $field] ?? null);
        $this->assertSame(0, DB::table('hrms_leave_types')->count());
    }

    public function test_the_real_create_route_saves_the_answer_with_the_leave_type(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, [
            'entity' => 'hrms_leave_types',
            'label' => 'Leave type note',
            'type' => 'text',
            'required' => true,
        ]);

        $response = $this->postJson('/api/leave/leave-types', [
            'leave_type' => 'Casual Leave',
            'custom_fields' => [(string) $field => 'Used for planned absence'],
        ], $admin['h'])->assertCreated();
        $id = (int) $response->json('data.id');

        $this->assertSame(1, DB::table('hrms_leave_types')->where('id', $id)->where('sub_institute_id', self::A)->count());
        $this->assertSame('Used for planned absence', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'hrms_leave_types',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));
    }

    public function test_other_organisation_cannot_update_a_leave_type_and_role_and_sensitive_rules_hold(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $roleLimited = $this->makeField($adminA, [
            'entity' => 'hrms_leave_types',
            'label' => 'HR-only note',
            'type' => 'text',
            'view_roles' => ['hr_manager'],
        ]);
        $sensitive = $this->makeField($adminA, [
            'entity' => 'hrms_leave_types',
            'label' => 'Confidential leave note',
            'type' => 'text',
            'sensitive' => true,
        ]);

        $created = $this->postJson('/api/leave/leave-types', [
            'leave_type' => 'Restricted Leave',
            'custom_fields' => [(string) $sensitive => 'SECRET-LEAVE-4471'],
        ], $adminA['h'])->assertCreated();
        $id = (int) $created->json('data.id');

        $adminB = $this->fieldsAdmin(self::B);
        $this->putJson("/api/leave/leave-types/{$id}", [
            'leave_type' => 'Cross-tenant edit',
            'custom_fields' => [(string) $sensitive => 'CROSS-TENANT'],
        ], $adminB['h'])->assertNotFound();
        $this->assertSame(1, DB::table('hrms_leave_types')->count());
        $this->assertSame('Restricted Leave', DB::table('hrms_leave_types')->where('id', $id)->value('leave_type'));

        $hr = $this->person('hr_manager', [], self::A);
        $executive = $this->person('hr_executive', [], self::A);
        $hrFields = $this->fapi('GET', "/resolve/hrms_leave_types/edit?record={$id}", $hr)->assertOk()->json('data.fields');
        $executiveFields = $this->fapi('GET', "/resolve/hrms_leave_types/edit?record={$id}", $executive)->assertOk()->json('data.fields');

        $this->assertContains($roleLimited, array_column($hrFields, 'id'));
        $this->assertNotContains($roleLimited, array_column($executiveFields, 'id'));

        $list = $this->fapi('GET', "/values/hrms_leave_types?ids={$id}", $hr)->assertOk()->json('data');
        $this->assertSame(FieldPresenter::MASK, $list['values'][(string) $id][(string) $sensitive]);
        $this->assertStringNotContainsString('SECRET-LEAVE-4471', json_encode($list));
    }
}
