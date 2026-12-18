<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class FieldGtmSegmentTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        foreach (['2026_10_10_100000_create_gtm_foundation_tables', '2026_10_11_110000_gtm_marketing'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_segment_registry_names_the_existing_segment_write_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('gtm_segments');

        $this->assertSame('gtm_segments', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/gtm/segments', 'surface' => 'create', 'id_from' => 'data.segment.id'],
            ['method' => 'PATCH', 'uri' => 'api/gtm/segments/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_segment(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();

        $response = $this->postJson('/api/gtm/segments', [
            'name' => 'Admissions accounts',
            'kind' => 'account',
            'criteria' => ['stages' => ['target']],
        ], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('gtm_segments')->count());
    }

    public function test_create_and_edit_save_the_answer_with_the_segment(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();

        $response = $this->postJson('/api/gtm/segments', [
            'name' => 'Admissions accounts',
            'kind' => 'account',
            'criteria' => ['stages' => ['target']],
            'custom_fields' => [(string) $field => 'Review with the owner'],
        ], $admin['h'])->assertCreated();
        $id = (int) $response->json('data.segment.id');

        $this->assertSame('Review with the owner', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'gtm_segments', 'record_id' => $id, 'field_id' => $field,
        ])->value('value'));

        $this->patchJson("/api/gtm/segments/{$id}", [
            'description' => 'Approved segment',
            'custom_fields' => [(string) $field => 'Approved by the owner'],
        ], $admin['h'])->assertOk();

        $this->assertSame('Approved by the owner', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'gtm_segments', 'record_id' => $id, 'field_id' => $field,
        ])->value('value'));
    }

    public function test_another_organisation_cannot_update_a_segment_and_role_and_sensitive_rules_hold(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $roleLimited = $this->fapi('POST', '/fields', $admin, [
            'entity' => 'gtm_segments', 'label' => 'Administrator segment note', 'type' => 'text', 'view_roles' => ['administrator'],
        ])->assertCreated()->json('data.id');
        $sensitive = $this->fapi('POST', '/fields', $admin, [
            'entity' => 'gtm_segments', 'label' => 'Confidential segment note', 'type' => 'text', 'sensitive' => true,
        ])->assertCreated()->json('data.id');

        $id = (int) $this->postJson('/api/gtm/segments', [
            'name' => 'Private accounts', 'kind' => 'account', 'criteria' => ['stages' => ['target']],
            'custom_fields' => [(string) $sensitive => 'SEGMENT-SECRET-4471'],
        ], $admin['h'])->assertCreated()->json('data.segment.id');

        $adminB = $this->person('administrator', [], self::B);
        $this->patchJson("/api/gtm/segments/{$id}", ['description' => 'Tampered'], $adminB['h'])->assertNotFound();
        $this->assertSame('Private accounts', DB::table('gtm_segments')->where('id', $id)->value('name'));

        $executive = $this->person('executive', [], self::A);
        $fields = $this->fapi('GET', "/resolve/gtm_segments/detail?record={$id}", $executive)->assertOk()->json('data.fields');
        $this->assertNotContains($roleLimited, array_column($fields, 'id'));

        $values = $this->fapi('GET', "/values/gtm_segments?ids={$id}", $executive)->assertOk()->json('data');
        $this->assertArrayNotHasKey((string) $sensitive, $values['values'][(string) $id]);
        $this->assertStringNotContainsString('SEGMENT-SECRET-4471', json_encode($values));
    }

    private function requiredField(): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId([
            'table_name' => 'gtm_segments', 'field_name' => 'segment_owner_note', 'field_label' => 'Segment owner note', 'field_type' => 'text',
            'status' => 1, 'is_deleted' => 'N', 'common_to_all' => 0, 'required' => 1, 'sort_order' => 1, 'sub_institute_id' => self::A,
            'scope' => 'org', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
