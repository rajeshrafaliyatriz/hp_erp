<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class FieldGtmRenewalTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        foreach (['2026_10_10_100000_create_gtm_foundation_tables', '2026_10_11_120000_gtm_customers'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_renewal_registry_names_the_existing_renewal_write_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('gtm_renewals');

        $this->assertNotNull($entity, 'gtm_renewals is not in the registry');
        // the entry is healthy against the real table of this world: its columns and surfaces exist, so the registry names nothing wrong about it
        $this->assertSame([], array_values(array_filter(app(EntityRegistry::class)->problems(), static fn (string $line): bool => str_starts_with($line, 'gtm_renewals: '))));
        $this->assertSame('gtm_renewals', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('deleted_at', $entity->deletedColumn);
        $this->assertSame('crm', $entity->module);
        $this->assertSame('role_set', $entity->policy['type']);
        // the host's own gate: ModuleGate::gtm('/gtm/customers', 'view') = profile:admin,executive; add and edit = profile:admin
        $this->assertSame(['administrator', 'executive'], $entity->policy['view']);
        $this->assertSame(['administrator'], $entity->policy['edit']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/gtm/renewals', 'surface' => 'create', 'id_from' => 'data.renewal.id'],
            ['method' => 'PATCH', 'uri' => 'api/gtm/renewals/{id}', 'surface' => 'edit'],
        ], $entity->guard);
        $this->assertArrayHasKey('gtm_renewals', (array) config('platform_services.custom_field_tables'));
        $this->assertSame('crm', config('platform_services.custom_field_tables.gtm_renewals.module'));
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_renewal(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        $account = $this->customerAccount(self::A);

        $response = $this->postJson('/api/gtm/renewals', [
            'account_id' => $account,
            'name' => 'Annual licence 2027',
            'renewal_date' => '2027-06-30',
        ], $admin['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('gtm_renewals')->count());
    }

    public function test_create_and_edit_save_the_answer_with_the_renewal(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        $account = $this->customerAccount(self::A);

        $response = $this->postJson('/api/gtm/renewals', [
            'account_id' => $account,
            'name' => 'Annual licence 2027',
            'renewal_date' => '2027-06-30',
            'custom_fields' => [(string) $field => 'Review with the owner'],
        ], $admin['h'])->assertCreated();
        $id = (int) $response->json('data.renewal.id');

        $this->assertGreaterThan(0, $id);
        $this->assertSame('Review with the owner', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'gtm_renewals', 'record_id' => $id, 'field_id' => $field,
        ])->value('value'));

        $this->patchJson("/api/gtm/renewals/{$id}", [
            'name' => 'Annual licence 2027 (revised)',
            'custom_fields' => [(string) $field => 'Approved by the owner'],
        ], $admin['h'])->assertOk();

        $this->assertSame('Annual licence 2027 (revised)', DB::table('gtm_renewals')->where('id', $id)->value('name'));
        $this->assertSame('Approved by the owner', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'gtm_renewals', 'record_id' => $id, 'field_id' => $field,
        ])->value('value'));
    }

    public function test_another_organisation_cannot_read_or_write_the_answer_of_a_renewal(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        $id = $this->renewalWithAnswer($admin, $field, 'RENEWAL-SECRET-5512');

        $adminB = $this->person('administrator', [], self::B);

        // the host refuses a record of another organisation exactly as for a record that does not exist
        $this->patchJson("/api/gtm/renewals/{$id}", ['name' => 'Tampered', 'custom_fields' => [(string) $field => 'Tampered answer']], $adminB['h'])->assertNotFound();
        $this->assertSame('Annual licence 2027', DB::table('gtm_renewals')->where('id', $id)->value('name'));
        $this->assertSame('RENEWAL-SECRET-5512', $this->storedAnswer($id, $field));

        // the generic value routes of the other organisation neither show nor change it
        $adminBFields = $this->fieldsAdmin(self::B);
        $this->fapi('GET', "/values/gtm_renewals/{$id}", $adminBFields)->assertStatus(404);
        $this->assertStringNotContainsString('RENEWAL-SECRET-5512', $this->fapi('GET', "/values/gtm_renewals?ids={$id}", $adminBFields)->getContent());
        $this->fapi('POST', "/values/gtm_renewals/{$id}", $adminBFields, ['values' => [(string) $field => 'Tampered answer']])->assertStatus(404);
        $this->assertSame('RENEWAL-SECRET-5512', $this->storedAnswer($id, $field));
    }

    public function test_a_person_without_the_host_right_is_refused_exactly_as_the_host_refuses(): void
    {
        $admin = $this->person('administrator', [], self::A);
        $field = $this->requiredField();
        $account = $this->customerAccount(self::A);
        $id = $this->renewalWithAnswer($admin, $field, 'Owner note');

        // executive: the host lets them LOOK at renewals (view) but only an administrator may add or edit one
        $executive = $this->person('executive', [], self::A);

        $this->postJson('/api/gtm/renewals', [
            'account_id' => $account, 'name' => 'Sneaky renewal', 'renewal_date' => '2027-07-01',
            'custom_fields' => [(string) $field => 'Sneaky'],
        ], $executive['h'])->assertStatus(403);
        $this->assertSame(1, DB::table('gtm_renewals')->count());

        $this->patchJson("/api/gtm/renewals/{$id}", ['name' => 'Sneaky edit', 'custom_fields' => [(string) $field => 'Sneaky']], $executive['h'])->assertStatus(403);
        $this->assertSame('Annual licence 2027', DB::table('gtm_renewals')->where('id', $id)->value('name'));
        $this->assertSame('Owner note', $this->storedAnswer($id, $field));

        // the generic route follows the same rule: view yes, change no
        $this->fapi('GET', "/values/gtm_renewals/{$id}", $executive)->assertOk();
        $this->fapi('POST', "/values/gtm_renewals/{$id}", $executive, ['values' => [(string) $field => 'Sneaky']])->assertStatus(403);
        $this->assertSame('Owner note', $this->storedAnswer($id, $field));

        // a person with no profile at all is refused by the host too
        $employee = $this->person('employee', [], self::A);
        $this->postJson('/api/gtm/renewals', [
            'account_id' => $account, 'name' => 'Sneaky renewal', 'renewal_date' => '2027-07-01',
            'custom_fields' => [(string) $field => 'Sneaky'],
        ], $employee['h'])->assertStatus(403);
        $this->assertSame(1, DB::table('gtm_renewals')->count());
    }

    private function storedAnswer(int $id, int $field): ?string
    {
        return DB::table('g2g_custom_field_values')->where(['record_table' => 'gtm_renewals', 'record_id' => $id, 'field_id' => $field])->value('value');
    }

    /** @param array{h: array<string, string>} $admin */
    private function renewalWithAnswer(array $admin, int $field, string $answer): int
    {
        $account = $this->customerAccount(self::A);

        return (int) $this->postJson('/api/gtm/renewals', [
            'account_id' => $account,
            'name' => 'Annual licence 2027',
            'renewal_date' => '2027-06-30',
            'custom_fields' => [(string) $field => $answer],
        ], $admin['h'])->assertCreated()->json('data.renewal.id');
    }

    private function customerAccount(int $org): int
    {
        return (int) DB::table('gtm_accounts')->insertGetId([
            'sub_institute_id' => $org, 'name' => 'A school ' . uniqid(), 'stage' => 'customer', 'source' => 'manual', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function requiredField(): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId([
            'table_name' => 'gtm_renewals', 'field_name' => 'renewal_owner_note', 'field_label' => 'Renewal owner note', 'field_type' => 'text',
            'status' => 1, 'is_deleted' => 'N', 'common_to_all' => 0, 'required' => 1, 'sort_order' => 1, 'sub_institute_id' => self::A,
            'scope' => 'org', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
