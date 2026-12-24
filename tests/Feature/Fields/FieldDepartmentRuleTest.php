<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use App\Services\Fields\FieldPresenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FieldDepartmentRuleTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        Schema::create('hrms_departments', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
        DB::table('hrms_departments')->insert(['id' => 7, 'sub_institute_id' => self::A, 'deleted_at' => null]);

        Schema::create('department_rules', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('department_id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('title');
            $table->string('code')->nullable();
            $table->text('description')->nullable();
            $table->string('category')->nullable();
            $table->text('rule_definition')->nullable();
            $table->string('status')->nullable();
            $table->date('effective_date')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });
    }

    public function test_the_registry_names_the_rule_tenant_and_write_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('department_rules');

        $this->assertNotNull($entity);
        $this->assertSame('department_rules', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertContains(['method' => 'POST', 'uri' => 'api/department-rules', 'surface' => 'create', 'id_from' => 'data.id'], $entity->guard);
        $this->assertContains(['method' => 'PUT', 'uri' => 'api/department-rules/{id}', 'surface' => 'edit'], $entity->guard);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_rule(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->ruleField(['required' => 1]);

        $response = $this->postJson('/api/department-rules', [
            'department_id' => 7,
            'title' => 'Approval threshold',
        ], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('department_rules')->count());
    }

    public function test_the_real_create_and_update_routes_save_rule_answers(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->ruleField(['required' => 1]);

        $created = $this->postJson('/api/department-rules', [
            'department_id' => 7,
            'title' => 'Approval threshold',
            'category' => 'Approval',
            'custom_fields' => [(string) $field => 'Rule owner note'],
        ], $admin['h'])->assertCreated();
        $id = (int) $created->json('data.id');

        $this->assertSame('Rule owner note', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'department_rules',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));

        $this->putJson("/api/department-rules/{$id}", [
            'title' => 'Approval threshold v2',
            'custom_fields' => [(string) $field => 'Updated rule note'],
        ], $admin['h'])->assertOk();

        $this->assertSame('Updated rule note', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'department_rules',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));
    }

    public function test_cross_tenant_rule_access_and_role_and_sensitive_rules_hold(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $roleLimited = $this->fapi('POST', '/fields', $adminA, [
            'entity' => 'department_rules',
            'label' => 'HR-only rule note',
            'type' => 'text',
            'view_roles' => ['hr_manager'],
        ])->assertCreated()->json('data.id');
        $sensitive = $this->fapi('POST', '/fields', $adminA, [
            'entity' => 'department_rules',
            'label' => 'Confidential rule note',
            'type' => 'text',
            'sensitive' => true,
        ])->assertCreated()->json('data.id');

        $created = $this->postJson('/api/department-rules', [
            'department_id' => 7,
            'title' => 'Restricted rule',
            'custom_fields' => [(string) $sensitive => 'SECRET-RULE-4471'],
        ], $adminA['h'])->assertCreated();
        $id = (int) $created->json('data.id');

        $adminB = $this->fieldsAdmin(self::B);
        $this->putJson("/api/department-rules/{$id}", ['title' => 'Cross-tenant edit'], $adminB['h'])->assertNotFound();
        $this->assertSame('Restricted rule', DB::table('department_rules')->where('id', $id)->value('title'));

        $hr = $this->person('hr_manager', [], self::A);
        $executive = $this->person('hr_executive', [], self::A);
        $hrFields = $this->fapi('GET', "/resolve/department_rules/edit?record={$id}", $hr)->assertOk()->json('data.fields');
        $executiveFields = $this->fapi('GET', "/resolve/department_rules/edit?record={$id}", $executive)->assertOk()->json('data.fields');

        $this->assertContains($roleLimited, array_column($hrFields, 'id'));
        $this->assertNotContains($roleLimited, array_column($executiveFields, 'id'));

        $list = $this->fapi('GET', "/values/department_rules?ids={$id}", $hr)->assertOk()->json('data');
        $this->assertSame(FieldPresenter::MASK, $list['values'][(string) $id][(string) $sensitive]);
        $this->assertStringNotContainsString('SECRET-RULE-4471', json_encode($list));
    }

    /** @param array<string, mixed> $over */
    private function ruleField(array $over = []): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId($over + [
            'table_name' => 'department_rules',
            'field_name' => 'rule_note_' . uniqid(),
            'field_label' => 'Rule note',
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
