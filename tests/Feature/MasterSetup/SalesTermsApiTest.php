<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\SalesTermsArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Services\Crm\SalesTerms;
use Illuminate\Support\Facades\DB;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * "Quote and invoice terms" through the REAL Master Setup routes, real tokens and the real rights matrix (in-memory sqlite): who sees it (the module is CRM), how it is saved and read back,
 * that it offers no example, the audit in words, the two worked dates of the preview, and that what the screen saves is what the reader finds. `test.policy` stands in for the Leave policy,
 * whose module is HRMS.
 *
 * Nothing here makes a quote or an invoice: saving the terms is writing a row of the policy table.
 */
class SalesTermsApiTest extends TestCase
{
    use BuildsMasterSetupWorld;

    private const KEY = 'crm.sales_terms';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [SalesTermsArea::class, TestPolicyArea::class]]);
    }

    protected function tearDown(): void
    {
        $this->tearDownMasterSetupWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function org(array $payload, array $extra = []): array
    {
        return ['scope_type' => 'organisation', 'scope_id' => '', 'state' => 'set', 'payload' => $payload] + $extra;
    }

    /** @return array<string, mixed> the example numbers of the brief: 15 days for a quote, 45 for an invoice */
    private function terms(array $over = []): array
    {
        return array_replace(['quote_valid_days' => 15, 'payment_days' => 45], $over);
    }

    // ── who sees it ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_with_only_the_crm_row_sees_this_area_and_not_an_hrms_one(): void
    {
        $crm = $this->person('executive', ['crm' => ['view', 'edit']]);

        $list = $this->ms('GET', '/areas', $crm)->assertOk();
        $this->assertSame([self::KEY], array_column($list->json('data.areas'), 'key'));
        $list->assertJsonPath('data.areas.0.module', 'crm')->assertJsonPath('data.areas.0.title', 'Quote and invoice terms')->assertJsonPath('data.areas.0.can_edit', true);

        $this->ms('GET', '/areas/test.policy', $crm)->assertStatus(403);
        $this->ms('GET', '/areas/' . self::KEY, $crm)->assertOk();

        $admin = $this->msAdmin();
        $this->assertSame(['test.policy'], array_column($this->ms('GET', '/areas?module=hrms', $admin)->json('data.areas'), 'key'), 'filtered to another module it is not there');
        $this->assertSame([self::KEY], array_column($this->ms('GET', '/areas?module=crm', $admin)->json('data.areas'), 'key'));
    }

    public function test_a_viewer_can_read_but_not_save_and_a_stranger_is_refused(): void
    {
        $viewer = $this->person('executive', ['crm' => ['view']]);
        $this->ms('GET', '/areas/' . self::KEY, $viewer)->assertOk()->assertJsonPath('data.can_edit', false);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $viewer, $this->org($this->terms()))->assertStatus(403);

        $nobody = $this->person('employee', []);
        $this->ms('GET', '/areas/' . self::KEY, $nobody)->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_no_token_is_refused(): void
    {
        $this->json('GET', '/api/platform/master-setup/areas/' . self::KEY)->assertStatus(401);
        $this->json('POST', '/api/platform/master-setup/areas/' . self::KEY . '/versions', $this->org($this->terms()))->assertStatus(401);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── reading the area ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_area_describes_itself_to_the_screen_and_offers_no_example(): void
    {
        $show = $this->ms('GET', '/areas/' . self::KEY, $this->msAdmin())->assertOk();

        $show->assertJsonPath('data.key', self::KEY)->assertJsonPath('data.module', 'crm')->assertJsonPath('data.title', 'Quote and invoice terms')
            ->assertJsonPath('data.purpose', 'How long a quote stays valid and when an invoice is due.')
            ->assertJsonPath('data.scopes', ['organisation'])
            ->assertJsonPath('data.live', null)
            ->assertJsonPath('data.has_organisation_policy', false)
            ->assertJsonPath('data.pickers.category_field', false)
            ->assertJsonPath('data.presets', []);
        $this->assertSame(['quote_valid_days', 'payment_days'], array_column($show->json('data.settings'), 'key'));
        $this->assertSame([null, null], array_column($show->json('data.settings'), 'default'), 'nothing saved means nothing set');
        $this->assertSame(['whole', 'whole'], array_column($show->json('data.settings'), 'type'));
        $this->assertSame([1, 0], array_column($show->json('data.settings'), 'min'));
        $this->assertSame([3650, 365], array_column($show->json('data.settings'), 'max'));
        $this->assertSame(['days', 'days'], array_column($show->json('data.settings'), 'unit'));
    }

    // ── saving ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_is_stored_in_words_read_back_and_listed_with_its_headline(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->terms(['quote_valid_days' => '15', 'payment_days' => ' 45 '])))
            ->assertStatus(201)
            ->assertJsonPath('data.applies_to', 'everyone')
            ->assertJsonPath('data.version.payload.quote_valid_days', 15)
            ->assertJsonPath('data.version.payload.payment_days', 45)
            ->assertJsonPath('data.sentences.0.sentence', 'Quotes stay valid for 15 days; after that they are marked Expired.')
            ->assertJsonPath('data.sentences.1.sentence', 'Invoices are due 45 days after their date.');

        $this->assertSame('{"quote_valid_days":15,"payment_days":45}', DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'), 'whole numbers, every key');

        $this->ms('GET', '/areas', $admin)->assertOk()
            ->assertJsonPath('data.areas.0.key', self::KEY)->assertJsonPath('data.areas.0.status', 'customised')->assertJsonPath('data.areas.0.live', null)
            ->assertJsonPath('data.areas.0.headline', 'Quotes stay valid for 15 days; after that they are marked Expired.')->assertJsonPath('data.areas.0.more', 1);
    }

    public function test_zero_days_is_saved_as_zero_and_said_as_due_on_the_invoice_date(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->terms(['payment_days' => 0])))->assertStatus(201)
            ->assertJsonPath('data.version.payload.payment_days', 0)
            ->assertJsonPath('data.sentences.1.sentence', 'Invoices are due on the day they are dated.');
        $this->assertSame('{"quote_valid_days":15,"payment_days":0}', DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'));
    }

    public function test_every_box_may_be_left_empty_and_that_is_saved_as_nothing_set(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['quote_valid_days' => '', 'payment_days' => '']))
            ->assertStatus(201)
            ->assertJsonPath('data.sentences.0.sentence', 'Quotes have no validity date.')
            ->assertJsonPath('data.sentences.1.sentence', 'Invoices have no due date unless one is typed.');
        $this->assertSame('{"quote_valid_days":null,"payment_days":null}', DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'));
    }

    public function test_a_wrong_value_gets_a_sentence_next_to_its_own_box_and_nothing_is_written(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['quote_valid_days' => 0, 'payment_days' => 400]))->assertStatus(422)
            ->assertJsonPath('errors.quote_valid_days', 'Enter how many days a quote stays valid, a whole number from 1 to 3650, or leave the box empty for no validity date.')
            ->assertJsonPath('errors.payment_days', 'Enter how many days after the invoice date an invoice is due, a whole number from 0 to 365, or leave the box empty for no due date.');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->terms(['quote_valid_days' => 'a month'])))->assertStatus(422)
            ->assertJsonPath('errors.quote_valid_days', 'Enter how many days a quote stays valid, a whole number from 1 to 3650, or leave the box empty for no validity date.');
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->terms() + ['sneaky' => 'x']))->assertStatus(422)
            ->assertJsonPath('errors.sneaky', 'This is not a setting of the quote and invoice terms.');

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count(), 'a refused save leaves no audit row');
    }

    public function test_every_save_is_audited_in_the_words_a_person_reads(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->terms()))->assertStatus(201);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->terms(['quote_valid_days' => 30, 'payment_days' => null])))->assertStatus(201);

        $events = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame($admin['id'], (int) $events[1]->actor_id);

        $joined = json_encode(DB::table('g2g_audit_change')->where('event_id', $events[1]->id)->get());
        $this->assertStringContainsString('Quotes stay valid for 15 days; after that they are marked Expired.', $joined, 'what it said');
        $this->assertStringContainsString('Quotes stay valid for 30 days; after that they are marked Expired.', $joined, 'what it says now');
        $this->assertStringContainsString('Invoices have no due date unless one is typed.', $joined);
    }

    public function test_a_level_this_area_does_not_give_is_refused(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'department', 'scope_id' => (string) $sales, 'state' => 'set', 'payload' => $this->terms()])->assertStatus(422);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_what_the_screen_saves_is_what_the_reader_finds_and_another_organisation_is_not_touched(): void
    {
        $admin = $this->msAdmin();

        $this->assertSame(SalesTerms::defaults(), app(SalesTerms::class)->for(self::T), 'nothing saved: nothing set');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->terms()))->assertStatus(201);

        $reader = app(SalesTerms::class);
        $this->assertSame(['quote_valid_days' => 15, 'payment_days' => 45, 'source' => 'organisation'], $reader->for(self::T));
        $this->assertSame(SalesTerms::defaults(), $reader->for(self::T2), 'another organisation has nothing saved');
        $this->assertSame('2027-03-01', $reader->quoteValidTill(self::T, '2027-02-14'));
        $this->assertNull($reader->quoteValidTill(self::T2, '2027-02-14'));
        $this->assertSame('2027-03-31', $reader->invoiceDueDate(self::T, '2027-02-14'));
        $this->assertNull($reader->invoiceDueDate(self::T2, '2027-02-14'));
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_gives_the_two_worked_dates_with_the_functions_the_routes_use_and_writes_nothing(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->terms(), 'as_of' => '2026-12-21'])->assertOk()
            ->assertJsonPath('data.payload', $this->terms())
            ->assertJsonPath('data.sentences.0.sentence', 'Quotes stay valid for 15 days; after that they are marked Expired.')
            ->assertJsonPath('data.sentences.1.sentence', 'Invoices are due 45 days after their date.')
            ->assertJsonPath('data.person.as_of', '2026-12-21')
            ->assertJsonPath('data.person.typical', true)
            ->assertJsonPath('data.person.person', null)
            ->assertJsonPath('data.person.quote_valid_till', '2027-01-05')
            ->assertJsonPath('data.person.invoice_due', '2027-02-04')
            ->assertJsonPath('data.person.quotes_to_expire', 0);   // this world has no quotes: none are waiting, and the answer still comes

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['quote_valid_days' => '', 'payment_days' => 0], 'as_of' => '2026-12-31'])->assertOk()
            ->assertJsonPath('data.person.quote_valid_till', null)
            ->assertJsonPath('data.person.invoice_due', '2026-12-31')
            ->assertJsonPath('data.person.quotes_to_expire', null);

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->terms(['payment_days' => 366])])->assertStatus(422)->assertJsonStructure(['errors' => ['payment_days']]);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count());
    }
}
