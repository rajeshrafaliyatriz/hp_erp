<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class FieldGtmCampaignTest extends TestCase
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

    public function test_the_campaign_registry_names_the_existing_campaign_write_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('gtm_campaigns');

        $this->assertSame('gtm_campaigns', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/gtm/campaigns', 'surface' => 'create', 'id_from' => 'data.campaign.id'],
            ['method' => 'POST', 'uri' => 'api/gtm/campaigns/{id}/members', 'surface' => 'edit'],
            ['method' => 'PATCH', 'uri' => 'api/gtm/campaigns/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_campaign(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();

        $response = $this->postJson('/api/gtm/campaigns', [
            'name' => 'Admissions campaign',
            'kind' => 'abm',
        ], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('gtm_campaigns')->count());
    }

    public function test_create_and_edit_save_the_answer_with_the_campaign(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();

        $response = $this->postJson('/api/gtm/campaigns', [
            'name' => 'Admissions campaign',
            'kind' => 'abm',
            'custom_fields' => [(string) $field => 'Review with the owner'],
        ], $admin['h'])->assertCreated();
        $id = (int) $response->json('data.campaign.id');

        $this->assertSame('Review with the owner', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'gtm_campaigns', 'record_id' => $id, 'field_id' => $field,
        ])->value('value'));

        $this->patchJson("/api/gtm/campaigns/{$id}", [
            'goal' => 'Help schools choose an admissions workflow',
            'custom_fields' => [(string) $field => 'Approved by the owner'],
        ], $admin['h'])->assertOk();

        $this->assertSame('Approved by the owner', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'gtm_campaigns', 'record_id' => $id, 'field_id' => $field,
        ])->value('value'));
    }

    public function test_another_organisation_cannot_update_a_campaign_and_role_and_sensitive_rules_hold(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $roleLimited = $this->fapi('POST', '/fields', $admin, [
            'entity' => 'gtm_campaigns', 'label' => 'Administrator campaign note', 'type' => 'text', 'view_roles' => ['administrator'],
        ])->assertCreated()->json('data.id');
        $sensitive = $this->fapi('POST', '/fields', $admin, [
            'entity' => 'gtm_campaigns', 'label' => 'Confidential campaign note', 'type' => 'text', 'sensitive' => true,
        ])->assertCreated()->json('data.id');

        $id = (int) $this->postJson('/api/gtm/campaigns', [
            'name' => 'Private campaign', 'kind' => 'outbound', 'custom_fields' => [(string) $sensitive => 'CAMPAIGN-SECRET-4471'],
        ], $admin['h'])->assertCreated()->json('data.campaign.id');

        $adminB = $this->person('administrator', [], self::B);
        $this->patchJson("/api/gtm/campaigns/{$id}", ['name' => 'Tampered'], $adminB['h'])->assertNotFound();
        $this->assertSame('Private campaign', DB::table('gtm_campaigns')->where('id', $id)->value('name'));

        $executive = $this->person('executive', [], self::A);
        $fields = $this->fapi('GET', "/resolve/gtm_campaigns/detail?record={$id}", $executive)->assertOk()->json('data.fields');
        $this->assertNotContains($roleLimited, array_column($fields, 'id'));

        $values = $this->fapi('GET', "/values/gtm_campaigns?ids={$id}", $executive)->assertOk()->json('data');
        $this->assertArrayNotHasKey((string) $sensitive, $values['values'][(string) $id]);
        $this->assertStringNotContainsString('CAMPAIGN-SECRET-4471', json_encode($values));
    }

    private function requiredField(): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId([
            'table_name' => 'gtm_campaigns', 'field_name' => 'campaign_owner_note', 'field_label' => 'Campaign owner note', 'field_type' => 'text',
            'status' => 1, 'is_deleted' => 'N', 'common_to_all' => 0, 'required' => 1, 'sort_order' => 1, 'sub_institute_id' => self::A,
            'scope' => 'org', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
