<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class FieldGtmOutreachMessageTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        foreach (['2026_10_10_100000_create_gtm_foundation_tables', '2026_10_10_500000_create_gtm_outreach_messages', '2026_10_11_110000_gtm_marketing', '2026_10_11_140000_gtm_outreach_automation'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_outreach_message_registry_names_the_existing_message_screens_and_write_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('gtm_outreach_messages');

        $this->assertSame('gtm_outreach_messages', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/gtm/outreach', 'surface' => 'create', 'id_from' => 'data.message.id'],
            ['method' => 'POST', 'uri' => 'api/gtm/outreach/{id}/submit', 'surface' => 'edit'],
            ['method' => 'PATCH', 'uri' => 'api/gtm/outreach/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_message(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        [$account, $contact] = $this->contact();

        $response = $this->postJson('/api/gtm/outreach', [
            'contact_id' => $contact,
            'subject' => 'A useful question',
            'body' => 'Hello, we help schools run admissions without paperwork. Would a short call next week suit you?',
        ], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('gtm_outreach_messages')->count());
        $this->assertNotSame(0, $account);
    }

    public function test_the_real_create_and_edit_routes_save_the_answers_with_the_message(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        [, $contact] = $this->contact();

        $response = $this->postJson('/api/gtm/outreach', [
            'contact_id' => $contact,
            'subject' => 'A useful question',
            'body' => 'Hello, we help schools run admissions without paperwork. Would a short call next week suit you?',
            'custom_fields' => [(string) $field => 'Review with the owner'],
        ], $admin['h'])->assertCreated();
        $id = (int) $response->json('data.message.id');

        $this->assertSame('Review with the owner', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'gtm_outreach_messages', 'record_id' => $id, 'field_id' => $field,
        ])->value('value'));

        $this->patchJson("/api/gtm/outreach/{$id}", [
            'subject' => 'A better question',
            'custom_fields' => [(string) $field => 'Approved by the owner'],
        ], $admin['h'])->assertOk();

        $this->assertSame('Approved by the owner', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'gtm_outreach_messages', 'record_id' => $id, 'field_id' => $field,
        ])->value('value'));
    }

    private function requiredField(): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId([
            'table_name' => 'gtm_outreach_messages',
            'field_name' => 'message_owner_note',
            'field_label' => 'Message owner note',
            'field_type' => 'text',
            'status' => 1,
            'is_deleted' => 'N',
            'common_to_all' => 0,
            'required' => 1,
            'sort_order' => 1,
            'sub_institute_id' => self::A,
            'scope' => 'org',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array{0: int, 1: int} */
    private function contact(): array
    {
        $account = (int) DB::table('gtm_accounts')->insertGetId([
            'sub_institute_id' => self::A, 'name' => 'A school', 'stage' => 'target', 'source' => 'manual', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $contact = (int) DB::table('gtm_contacts')->insertGetId([
            'sub_institute_id' => self::A, 'account_id' => $account, 'full_name' => 'A recipient', 'email' => 'recipient@example.test', 'status' => 'active', 'source' => 'manual', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$account, $contact];
    }
}
