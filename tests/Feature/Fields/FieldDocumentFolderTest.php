<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use App\Services\Fields\FieldPresenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FieldDocumentFolderTest extends TestCase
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

        Schema::create('document_folders', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name', 191);
            $table->string('visibility', 20)->default('private');
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });
    }

    public function test_the_registry_names_the_folder_tenant_policy_and_all_write_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('document_folders');

        $this->assertNotNull($entity);
        $this->assertSame('document_folders', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('document_folder', $entity->policy['type']);
        $this->assertContains(['method' => 'POST', 'uri' => 'api/departments-management/{id}/documents/folders', 'surface' => 'create', 'id_from' => 'data.id'], $entity->guard);
        $this->assertContains(['method' => 'POST', 'uri' => 'api/documents/folders', 'surface' => 'create', 'id_from' => 'data.id'], $entity->guard);
        $this->assertContains(['method' => 'POST', 'uri' => 'api/documents/folders/{id}/duplicate', 'surface' => 'create', 'id_from' => 'data.folder_id'], $entity->guard);
        $this->assertContains(['method' => 'PATCH', 'uri' => 'api/documents/folders/{id}', 'surface' => 'edit'], $entity->guard);
        $this->assertContains(['method' => 'POST', 'uri' => 'api/documents/folders/{id}/move', 'surface' => 'edit'], $entity->guard);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_folder(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->folderField(['required' => 1]);

        $response = $this->postJson('/api/documents/folders', [
            'name' => 'Employee records',
        ], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('document_folders')->count());
    }

    public function test_the_real_create_and_patch_routes_save_folder_answers(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->folderField(['required' => 1]);

        $created = $this->postJson('/api/documents/folders', [
            'name' => 'Employee records',
            'custom_fields' => [(string) $field => 'Retention: seven years'],
        ], $admin['h'])->assertOk();
        $id = (int) $created->json('data.id');

        $this->assertSame('Retention: seven years', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'document_folders',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));

        $this->patchJson("/api/documents/folders/{$id}", [
            'name' => 'Employee records v2',
            'custom_fields' => [(string) $field => 'Retention: ten years'],
        ], $admin['h'])->assertOk();

        $this->assertSame('Retention: ten years', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'document_folders',
            'record_id' => $id,
            'field_id' => $field,
        ])->value('value'));
    }

    public function test_folder_acl_stays_tenant_bound_and_field_role_and_sensitive_rules_hold(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $roleLimited = $this->fapi('POST', '/fields', $adminA, [
            'entity' => 'document_folders',
            'label' => 'HR-only folder note',
            'type' => 'text',
            'view_roles' => ['hr_manager'],
        ])->assertCreated()->json('data.id');
        $sensitive = $this->fapi('POST', '/fields', $adminA, [
            'entity' => 'document_folders',
            'label' => 'Confidential folder note',
            'type' => 'text',
            'sensitive' => true,
        ])->assertCreated()->json('data.id');

        $created = $this->postJson('/api/documents/folders', [
            'name' => 'Restricted records',
            'custom_fields' => [(string) $sensitive => 'SECRET-FOLDER-8842'],
        ], $adminA['h'])->assertOk();
        $id = (int) $created->json('data.id');

        $adminB = $this->fieldsAdmin(self::B);
        $this->patchJson("/api/documents/folders/{$id}", ['name' => 'Cross-tenant edit'], $adminB['h'])->assertNotFound();
        $this->assertSame('Restricted records', DB::table('document_folders')->where('id', $id)->value('name'));

        $hr = $this->person('hr_manager', [], self::A);
        $executive = $this->person('hr_executive', [], self::A);
        $hrFields = $this->fapi('GET', "/resolve/document_folders/edit?record={$id}", $hr)->assertOk()->json('data.fields');
        $executiveFields = $this->fapi('GET', "/resolve/document_folders/edit?record={$id}", $executive)->assertOk()->json('data.fields');

        $this->assertContains($roleLimited, array_column($hrFields, 'id'));
        $this->assertNotContains($roleLimited, array_column($executiveFields, 'id'));

        $list = $this->fapi('GET', "/values/document_folders?ids={$id}", $hr)->assertOk()->json('data');
        $this->assertSame(FieldPresenter::MASK, $list['values'][(string) $id][(string) $sensitive]);
        $this->assertStringNotContainsString('SECRET-FOLDER-8842', json_encode($list));
    }

    /** @param array<string, mixed> $over */
    private function folderField(array $over = []): int
    {
        $meta = [];

        foreach (['view_roles', 'edit_roles', 'sensitive'] as $key) {
            if (array_key_exists($key, $over)) {
                $meta[$key] = is_array($over[$key]) ? implode(',', $over[$key]) : $over[$key];
                unset($over[$key]);
            }
        }

        $id = (int) DB::table('tblcustom_fields')->insertGetId($over + [
            'table_name' => 'document_folders',
            'field_name' => 'folder_note_' . uniqid(),
            'field_label' => 'Folder note',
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

        if ($meta !== []) {
            DB::table('g2g_field_meta')->insert(['field_id' => $id] + $meta);
        }

        return $id;
    }
}
