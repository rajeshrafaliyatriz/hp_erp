<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsContactWorld;
use Tests\TestCase;

/**
 * The Sales and Marketing records take custom fields with their own save: one registry entry per record (`config/fields.php`, `guard`) and nothing else, because every CRM controller answers
 * the same way (`{status: 1, data: {id, ...}}`, 201 on create).
 *
 * Two kinds of proof. The CONTRACT (all twelve records): every registry entry names a route that really exists and really is that record's `store` / `update`, so a renamed route cannot silently
 * stop a record's custom fields from being checked and saved. The HOST (Contacts, through the real route, rights and controller on the contact test world): a missing required answer stops the save
 * before the host runs, a good answer is saved with the new record's id, the host's own reply is untouched, an edit saves only what it carries, a field of another organisation is ignored, a person
 * with no right to add gets the host's refusal and nothing is stored, and a request that is not a custom-fields object is refused.
 */
class FieldCrmGuardTest extends TestCase
{
    use BuildsContactWorld;

    /** Entity key => the controller class its routes must point at. */
    private const CONTROLLERS = [
        'crm_leads' => 'CrmLeadController', 'crm_contacts' => 'CrmContactController', 'crm_organizations' => 'CrmOrganizationController', 'crm_campaigns' => 'CrmCampaignController',
        'crm_opportunities' => 'CrmOpportunityController', 'crm_quotes' => 'CrmQuoteController', 'crm_sales_orders' => 'CrmSalesOrderController', 'crm_invoices' => 'CrmInvoiceController',
        'crm_tickets' => 'CrmTicketController', 'crm_assets' => 'CrmAssetController', 'crm_faqs' => 'CrmFaqController', 'crm_service_contracts' => 'CrmServiceContractController',
        'crm_email_templates' => 'CrmEmailTemplateController',
    ];

    /** CRM records that have no entry on purpose, and why: a record has to be on one list or the other, so a new one cannot be forgotten. */
    private const NOT_ADOPTED = [
        'crm_products' => 'its page saves a price book and lines of its own through a controller with its own refusals; the products page uses the shared section and the generic save',
    ];

    /** Conversion routes are also create routes: the guard must run before the controller and read the id from its reply. */
    private const CONVERSION_ROUTES = [
        'crm_sales_orders' => ['method' => 'POST', 'uri' => 'api/crm/sales-orders/from-quote/{quoteId}', 'action' => 'fromQuote'],
        'crm_invoices' => ['method' => 'POST', 'uri' => 'api/crm/invoices/from-sales-order/{salesOrderId}', 'action' => 'fromSalesOrder'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildContactWorld();

        Schema::create('school_setup', function ($t) {
            $t->integer('id')->primary();
            $t->string('SchoolName')->nullable();
            $t->unsignedBigInteger('parent_sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('school_setup')->insert([['id' => self::T, 'SchoolName' => 'Org one'], ['id' => self::T2, 'SchoolName' => 'Org two']]);
        Schema::create('platform_owners', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });

        foreach (['2025_06_03_112230_create_tblcustom_fields_table', '2026_09_28_100000_add_validation_rules_to_custom_fields'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        Schema::create('tblfields_data', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('field_id');
            $t->string('display_text')->nullable();
            $t->string('display_value')->nullable();
            $t->timestamp('created_on')->nullable();
        });
        foreach ([
            '2027_01_16_090000_add_scope_and_help_to_tblcustom_fields', '2027_01_16_091000_create_g2g_field_meta', '2027_01_16_092000_create_g2g_field_org_state',
            '2027_01_16_093000_add_active_flag_to_tblfields_data', '2027_01_16_095000_add_preset_to_g2g_field_meta',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        \Illuminate\Support\Facades\Cache::flush();
    }

    /** A field of Contacts as an organisation has it. @param array<string, mixed> $over */
    private function field(int $org, string $label, array $over = []): int
    {
        return (int) DB::table('tblcustom_fields')->insertGetId($over + [
            'table_name' => 'crm_contacts', 'field_name' => strtolower(preg_replace('/\W+/', '_', $label)), 'field_label' => $label, 'field_type' => 'text', 'status' => 1, 'is_deleted' => 'N',
            'common_to_all' => 0, 'required' => 0, 'sort_order' => 1, 'sub_institute_id' => $org, 'scope' => 'org', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function contact(array $over = []): array
    {
        return $over + ['firstName' => 'Meera', 'lastName' => 'Nair', 'assignedTo' => 1, 'email' => 'meera@acme.example'];
    }

    private function answer(int $contact, int $field): ?string
    {
        $value = DB::table('g2g_custom_field_values')->where(['record_table' => 'crm_contacts', 'record_id' => $contact, 'field_id' => $field])->value('value');

        return $value === null ? null : (string) $value;
    }

    // ── the contract, for all twelve records ───────────────────────────────────────────────────────────────────────────────────────

    public function test_every_sales_and_marketing_record_names_its_own_create_and_update_routes(): void
    {
        $routes = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes["{$method} {$route->uri()}"] = $route;
            }
        }

        $checked = 0;

        foreach ((new EntityRegistry())->all() as $key => $entity) {
            // The gtm_* records are saved by the Gtm controllers (api/gtm/...) and each has its own focused test (FieldGtm*Test); this contract is for the crm_* records.
            if ($entity->module !== 'crm' || ! str_starts_with($key, 'crm_')) {
                continue;
            }

            if (array_key_exists($key, self::NOT_ADOPTED)) {
                $this->assertSame([], $entity->guard, "{$key} is on the list of records with no entry: " . self::NOT_ADOPTED[$key]);

                continue;
            }

            $this->assertArrayHasKey($key, self::CONTROLLERS, "{$key} is a CRM record: say which controller saves it, or why it has no entry");
            $this->assertCount(2 + (array_key_exists($key, self::CONVERSION_ROUTES) ? 1 : 0), $entity->guard, "{$key} needs one create entry, one edit entry, and any approved conversion entry");

            foreach ($entity->guard as $entry) {
                $route = $routes["{$entry['method']} {$entry['uri']}"] ?? null;
                $this->assertInstanceOf(LaravelRoute::class, $route, "{$key}: no route {$entry['method']} {$entry['uri']}");

                $conversion = self::CONVERSION_ROUTES[$key] ?? null;
                $expectedAction = $conversion !== null && $entry['uri'] === $conversion['uri'] ? $conversion['action'] : ($entry['surface'] === 'create' ? 'store' : 'update');
                $expected = 'App\\Http\\Controllers\\Api\\Crm\\' . self::CONTROLLERS[$key] . '@' . $expectedAction;
                $this->assertSame($expected, $route->getActionName(), "{$key}: {$entry['uri']} is not this record's own save");

                if ($entry['surface'] === 'create') {
                    $this->assertSame('data.id', $entry['id_from'] ?? null, "{$key}: a create answers with its id in data.id");
                } else {
                    $this->assertStringEndsWith('/{id}', $entry['uri']);
                }
            }

            $checked++;
        }

        $this->assertSame(count(self::CONTROLLERS), $checked, 'every CRM record is checked');
    }

    public function test_quote_to_order_and_order_to_invoice_require_their_custom_fields_before_the_host_runs(): void
    {
        Schema::create('tenant_setting', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
        });
        DB::table('tblmenumaster_g2g')->insert([
            ['id' => 463, 'menu_name' => 'Sales Orders', 'access_link' => '/module/crm/sales/sales-orders'],
            ['id' => 464, 'menu_name' => 'Invoices', 'access_link' => '/module/crm/sales/invoices'],
        ]);
        \Illuminate\Support\Facades\Cache::flush();
        $user = $this->user([
            '/module/crm/sales/sales-orders' => ['view', 'add'],
            '/module/crm/sales/invoices' => ['view', 'add'],
        ]);
        $orderField = $this->field(self::T, 'PO number', ['table_name' => 'crm_sales_orders', 'field_name' => 'po_number', 'required' => 1]);
        $invoiceField = $this->field(self::T, 'Billing reference', ['table_name' => 'crm_invoices', 'field_name' => 'billing_reference', 'required' => 1]);

        $order = $this->postJson('/api/crm/sales-orders/from-quote/999999', [], $user['h'])->assertStatus(422);
        $this->assertArrayHasKey("custom_fields.{$orderField}", $order->json('errors'));
        $this->assertSame(0, DB::table('crm_sales_orders')->count(), 'the sales-order host did not run');

        $invoice = $this->postJson('/api/crm/invoices/from-sales-order/999999', [], $user['h'])->assertStatus(422);
        $this->assertArrayHasKey("custom_fields.{$invoiceField}", $invoice->json('errors'));
        $this->assertSame(0, DB::table('crm_invoices')->count(), 'the invoice host did not run');
    }

    // ── the host, for Contacts ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_missing_required_answer_stops_a_contact_before_it_is_made_and_a_good_one_is_saved_with_its_id(): void
    {
        $user = $this->crmUser();
        $source = $this->field(self::T, 'Source of enquiry', ['required' => 1]);
        $region = $this->field(self::T, 'Region', ['sort_order' => 2]);

        $refused = $this->postJson('/api/crm/contacts', $this->contact(), $user['h'])->assertStatus(422);
        $this->assertArrayHasKey("custom_fields.{$source}", $refused->json('errors'), 'the sentence is next to the field it is about');
        $this->assertSame(0, DB::table('crm_contacts')->count(), 'nothing was made');

        $made = $this->postJson('/api/crm/contacts', $this->contact() + ['custom_fields' => [(string) $source => 'Trade fair', (string) $region => 'West']], $user['h'])->assertCreated();
        $id = (int) $made->json('data.id');

        $this->assertSame('Meera', $made->json('data.firstName'), 'the host answered as it always does');
        $this->assertSame(['saved' => 2, 'ignored' => [], 'invalid' => []], $made->json('custom_fields'));
        $this->assertSame([self::T, 'Trade fair', 'West'], [(int) DB::table('g2g_custom_field_values')->where('record_id', $id)->value('sub_institute_id'), $this->answer($id, $source), $this->answer($id, $region)]);
        $this->assertSame(1, DB::table('crm_contacts')->count());
    }

    public function test_the_reply_of_the_host_is_untouched_when_no_custom_field_is_involved(): void
    {
        $user = $this->crmUser();

        $made = $this->postJson('/api/crm/contacts', $this->contact(), $user['h'])->assertCreated();

        $this->assertArrayNotHasKey('custom_fields', $made->json(), 'no answers, no key: the reply is what it was before there were custom fields');
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
    }

    public function test_an_edit_saves_only_what_it_carries_and_never_demands_a_field_the_person_did_not_touch(): void
    {
        $user = $this->crmUser();
        $source = $this->field(self::T, 'Source of enquiry', ['required' => 1]);
        $region = $this->field(self::T, 'Region', ['sort_order' => 2]);
        $id = (int) $this->postJson('/api/crm/contacts', $this->contact() + ['custom_fields' => [(string) $source => 'Trade fair']], $user['h'])->assertCreated()->json('data.id');

        $edited = $this->putJson("/api/crm/contacts/{$id}", $this->contact(['title' => 'Head']) + ['custom_fields' => [(string) $region => 'East']], $user['h'])->assertOk();

        $this->assertSame(1, $edited->json('custom_fields.saved'));
        $this->assertSame(['Trade fair', 'East'], [$this->answer($id, $source), $this->answer($id, $region)], 'the answer that was not sent is as it was');

        // The same answers again are nothing: not refused, not rewritten.
        $again = $this->putJson("/api/crm/contacts/{$id}", $this->contact(['title' => 'Head']) + ['custom_fields' => [(string) $source => 'Trade fair', (string) $region => 'East']], $user['h'])->assertOk();
        $this->assertSame(0, $again->json('custom_fields.saved'));
    }

    public function test_a_field_of_another_organisation_is_ignored_and_never_stored(): void
    {
        $user = $this->crmUser();
        $mine = $this->field(self::T, 'Source of enquiry');
        $theirs = $this->field(self::T2, 'Their private field');

        $made = $this->postJson('/api/crm/contacts', $this->contact() + ['custom_fields' => [(string) $mine => 'Fair', (string) $theirs => 'leak']], $user['h'])->assertCreated();
        $id = (int) $made->json('data.id');

        $this->assertSame([$theirs], $made->json('custom_fields.ignored'));
        $this->assertSame('Fair', $this->answer($id, $mine));
        $this->assertNull($this->answer($id, $theirs));
        $this->assertSame(1, DB::table('g2g_custom_field_values')->count());
    }

    public function test_a_person_with_no_right_to_add_gets_the_hosts_refusal_and_nothing_is_stored(): void
    {
        $viewer = $this->user([self::CONTACTS_LINK => ['view']]);
        $source = $this->field(self::T, 'Source of enquiry');

        $refused = $this->postJson('/api/crm/contacts', $this->contact() + ['custom_fields' => [(string) $source => 'Fair']], $viewer['h']);

        $this->assertSame(403, $refused->getStatusCode(), 'the host decided, as it always does');
        $this->assertSame(0, DB::table('crm_contacts')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
    }

    public function test_a_person_who_may_add_but_not_edit_fills_the_fields_of_what_they_just_made_and_nothing_else(): void
    {
        $adder = $this->user([self::CONTACTS_LINK => ['view', 'add']]);
        $source = $this->field(self::T, 'Source of enquiry', ['required' => 1]);

        $made = $this->postJson('/api/crm/contacts', $this->contact() + ['custom_fields' => [(string) $source => 'Trade fair']], $adder['h'])->assertCreated();
        $id = (int) $made->json('data.id');
        $this->assertSame(1, $made->json('custom_fields.saved'), 'the answers of the record they made are saved, though their role may not edit records');
        $this->assertSame('Trade fair', $this->answer($id, $source));

        // An edit is another matter: the host refuses it (no right to edit), the answers do not move.
        $edit = $this->putJson("/api/crm/contacts/{$id}", $this->contact() + ['custom_fields' => [(string) $source => 'Changed']], $adder['h']);
        $this->assertSame(403, $edit->getStatusCode());
        $this->assertSame('Trade fair', $this->answer($id, $source));
    }

    public function test_something_that_is_not_a_set_of_answers_is_refused_and_the_host_never_runs(): void
    {
        $user = $this->crmUser();

        $this->postJson('/api/crm/contacts', $this->contact() + ['custom_fields' => 'Trade fair'], $user['h'])->assertStatus(422);
        $this->assertSame(0, DB::table('crm_contacts')->count());
    }
}
