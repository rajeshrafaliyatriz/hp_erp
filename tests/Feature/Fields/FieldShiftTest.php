<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use App\Services\Fields\FieldPresenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FieldShiftTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        Schema::table('tbluser', fn ($table) => $table->unsignedBigInteger('shift_id')->nullable());
        Schema::create('hrms_shifts', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->time('start_time');
            $table->time('end_time');
            $table->boolean('is_overnight')->default(false);
            $table->unsignedInteger('break_minutes')->default(0);
            $table->unsignedInteger('grace_minutes')->default(0);
            $table->string('color')->nullable();
            $table->text('description')->nullable();
            $table->unsignedTinyInteger('status')->default(1);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
    }

    public function test_the_registry_names_the_shift_and_all_write_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('hrms_shifts');

        $this->assertNotNull($entity);
        $this->assertSame('hrms_shifts', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/shifts', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'POST', 'uri' => 'api/shifts/assign', 'surface' => 'edit', 'id_from_input' => 'shift_id'],
            ['method' => 'PUT', 'uri' => 'api/shifts/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_missing_required_answer_is_refused_before_creating_a_shift(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->shiftField(['required' => 1]);

        $this->postJson('/api/shifts', [
            'name' => 'General',
            'start_time' => '09:00',
            'end_time' => '18:00',
        ], $admin['h'])->assertStatus(422);

        $this->assertSame(0, DB::table('hrms_shifts')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
        $this->assertNotNull($field);
    }

    public function test_create_update_and_assign_routes_save_shift_answers(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->shiftField(['required' => 1]);

        $created = $this->postJson('/api/shifts', [
            'name' => 'General',
            'start_time' => '09:00',
            'end_time' => '18:00',
            'custom_fields' => [(string) $field => 'Main shift note'],
        ], $admin['h'])->assertCreated();
        $id = (int) $created->json('data.id');

        $this->assertSame('Main shift note', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'hrms_shifts',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));

        $this->putJson("/api/shifts/{$id}", [
            'name' => 'General Updated',
            'start_time' => '09:00',
            'end_time' => '18:00',
            'custom_fields' => [(string) $field => 'Updated shift note'],
        ], $admin['h'])->assertOk();

        $employee = $this->employee(self::A);
        $this->postJson('/api/shifts/assign', [
            'shift_id' => $id,
            'employee_ids' => [$employee],
            'custom_fields' => [(string) $field => 'Assigned shift note'],
        ], $admin['h'])->assertOk();

        $this->assertSame('Assigned shift note', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'hrms_shifts',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));
        $this->assertSame($id, DB::table('tbluser')->where('id', $employee)->value('shift_id'));
    }

    public function test_another_organisation_cannot_update_a_shift_and_role_and_sensitive_rules_hold(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $roleLimited = $this->fapi('POST', '/fields', $adminA, [
            'entity' => 'hrms_shifts',
            'label' => 'HR-only shift note',
            'type' => 'text',
            'view_roles' => ['hr_manager'],
        ])->assertCreated()->json('data.id');
        $sensitive = $this->fapi('POST', '/fields', $adminA, [
            'entity' => 'hrms_shifts',
            'label' => 'Confidential shift note',
            'type' => 'text',
            'sensitive' => true,
        ])->assertCreated()->json('data.id');

        $id = (int) $this->postJson('/api/shifts', [
            'name' => 'Restricted',
            'start_time' => '09:00',
            'end_time' => '18:00',
            'custom_fields' => [(string) $sensitive => 'SECRET-SHIFT-4471'],
        ], $adminA['h'])->assertCreated()->json('data.id');

        $adminB = $this->fieldsAdmin(self::B);
        $this->putJson("/api/shifts/{$id}", [
            'name' => 'Tampered',
            'start_time' => '09:00',
            'end_time' => '18:00',
        ], $adminB['h'])->assertNotFound();
        $this->assertSame('Restricted', DB::table('hrms_shifts')->where('id', $id)->value('name'));

        $hr = $this->person('hr_manager', [], self::A);
        $executive = $this->person('hr_executive', [], self::A);
        $hrFields = $this->fapi('GET', "/resolve/hrms_shifts/edit?record={$id}", $hr)->assertOk()->json('data.fields');
        $executiveFields = $this->fapi('GET', "/resolve/hrms_shifts/edit?record={$id}", $executive)->assertOk()->json('data.fields');

        $this->assertContains($roleLimited, array_column($hrFields, 'id'));
        $this->assertNotContains($roleLimited, array_column($executiveFields, 'id'));

        $list = $this->fapi('GET', "/values/hrms_shifts?ids={$id}", $hr)->assertOk()->json('data');
        $this->assertSame(FieldPresenter::MASK, $list['values'][(string) $id][(string) $sensitive]);
        $this->assertStringNotContainsString('SECRET-SHIFT-4471', json_encode($list));
    }

    /** @param array<string, mixed> $over */
    private function shiftField(array $over = []): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId($over + [
            'table_name' => 'hrms_shifts',
            'field_name' => 'shift_note_' . uniqid(),
            'field_label' => 'Shift note',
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
