<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\DocumentNumbersArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Services\Crm\DocumentNumbers;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsDocumentNumbersWorld;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * "Document numbers" through the REAL Master Setup routes, real tokens and the real rights matrix (in-memory sqlite): who sees it (the module is CRM), how it is saved and read back, the example the
 * server offers, the refusal while the database has not been updated yet, the audit in words, the preview that reads the counters, and that what the screen saves is what the reader finds.
 * `test.policy` stands in for the Leave policy, whose module is HRMS.
 *
 * Nothing here sends anything: saving numbering is writing a row of the policy table.
 */
class DocumentNumbersApiTest extends TestCase
{
    use BuildsDocumentNumbersWorld;
    use BuildsMasterSetupWorld;

    private const KEY = 'crm.document_numbers';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [DocumentNumbersArea::class, TestPolicyArea::class]]);
        // "today" is in the financial year 2026-27, whatever day this runs on
        $this->travelTo(CarbonImmutable::parse('2027-02-14 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        LeaveEngineSwitch::flush();
        $this->tearDownMasterSetupWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function org(array $payload, array $extra = []): array
    {
        return ['scope_type' => 'organisation', 'scope_id' => '', 'state' => 'set', 'payload' => $payload] + $extra;
    }

    /** @return array<string, mixed> the server's own example */
    private function example(): array
    {
        return (new DocumentNumbersArea())->presets()[0]['rules'];
    }

    // ── who sees it ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_with_only_the_crm_row_sees_this_area_and_not_an_hrms_one(): void
    {
        $crm = $this->person('executive', ['crm' => ['view', 'edit']]);

        $list = $this->ms('GET', '/areas', $crm)->assertOk();
        $this->assertSame([self::KEY], array_column($list->json('data.areas'), 'key'));
        $list->assertJsonPath('data.areas.0.module', 'crm')->assertJsonPath('data.areas.0.title', 'Document numbers')->assertJsonPath('data.areas.0.can_edit', true);

        $this->ms('GET', '/areas/test.policy', $crm)->assertStatus(403);
        $this->ms('GET', '/areas/' . self::KEY, $crm)->assertOk();
    }

    public function test_a_viewer_can_read_but_not_save(): void
    {
        $this->buildDocumentNumbersWorld();
        $viewer = $this->person('executive', ['crm' => ['view']]);
        $this->ms('GET', '/areas/' . self::KEY, $viewer)->assertOk()->assertJsonPath('data.can_edit', false);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $viewer, $this->org($this->example()))->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_no_token_is_refused(): void
    {
        $this->json('GET', '/api/platform/master-setup/areas/' . self::KEY)->assertStatus(401);
        $this->json('POST', '/api/platform/master-setup/areas/' . self::KEY . '/versions', $this->org($this->example()))->assertStatus(401);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── reading the area ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_area_describes_itself_to_the_screen_with_the_one_example_from_the_server(): void
    {
        $show = $this->ms('GET', '/areas/' . self::KEY, $this->msAdmin())->assertOk();

        $show->assertJsonPath('data.key', self::KEY)->assertJsonPath('data.module', 'crm')->assertJsonPath('data.title', 'Document numbers')
            ->assertJsonPath('data.purpose', 'How invoices, quotes and sales orders are numbered.')
            ->assertJsonPath('data.scopes', ['organisation'])
            ->assertJsonPath('data.live', null)
            ->assertJsonPath('data.has_organisation_policy', false)
            ->assertJsonPath('data.pickers.category_field', false);

        $keys = array_column($show->json('data.settings'), 'key');
        $this->assertSame(['invoice.mode', 'invoice.prefix', 'invoice.digits', 'invoice.with_year', 'quote.mode', 'quote.prefix', 'quote.digits', 'quote.with_year', 'order.mode', 'order.prefix', 'order.digits', 'order.with_year', 'separator'], $keys);
        $byKey = array_column($show->json('data.settings'), null, 'key');
        $this->assertSame(['choice', 'random'], [$byKey['invoice.mode']['type'], $byKey['invoice.mode']['default']], 'nothing saved means random codes: the series is an example, not a default');
        $this->assertSame(['text', 'QT', 1, 12], [$byKey['quote.prefix']['type'], $byKey['quote.prefix']['default'], $byKey['quote.prefix']['min'], $byKey['quote.prefix']['max']]);
        $this->assertSame(['whole', 5, 3, 8], [$byKey['order.digits']['type'], $byKey['order.digits']['default'], $byKey['order.digits']['min'], $byKey['order.digits']['max']]);

        $presets = $show->json('data.presets');
        $this->assertCount(1, $presets);
        $this->assertSame(['numbered_series', 'Numbered series'], [$presets[0]['key'], $presets[0]['label']]);
        $this->assertSame($this->example(), $presets[0]['rules']);
    }

    // ── saving ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_example_can_be_saved_exactly_as_the_server_offers_it_and_is_said_in_words(): void
    {
        $this->buildDocumentNumbersWorld();
        $admin = $this->msAdmin();
        $rules = $this->ms('GET', '/areas/' . self::KEY, $admin)->json('data.presets.0.rules');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($rules))->assertStatus(201)
            ->assertJsonPath('data.applies_to', 'everyone')
            ->assertJsonPath('data.version.payload', $rules)
            ->assertJsonPath('data.sentences.0.sentence', 'Invoices are numbered INV/2026-27/00001, INV/2026-27/00002 ... and start again each financial year.')
            ->assertJsonPath('data.sentences.1.sentence', 'Quotes are numbered QT/2026-27/00001, QT/2026-27/00002 ... and start again each financial year.')
            ->assertJsonPath('data.sentences.2.sentence', 'Sales orders are numbered SO/2026-27/00001, SO/2026-27/00002 ... and start again each financial year.');

        $this->ms('GET', '/areas', $admin)->assertOk()
            ->assertJsonPath('data.areas.0.key', self::KEY)->assertJsonPath('data.areas.0.status', 'customised')->assertJsonPath('data.areas.0.live', null)
            ->assertJsonPath('data.areas.0.headline', 'Invoices are numbered INV/2026-27/00001, INV/2026-27/00002 ... and start again each financial year.')->assertJsonPath('data.areas.0.more', 2);
    }

    public function test_a_save_is_stored_cleaned_with_every_key_and_the_other_kinds_stay_random(): void
    {
        $this->buildDocumentNumbersWorld();
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['separator' => '-', 'invoice' => ['mode' => 'series', 'prefix' => ' bill ', 'digits' => '6', 'with_year' => false]]))
            ->assertStatus(201)
            ->assertJsonPath('data.version.payload.invoice.prefix', 'BILL')
            ->assertJsonPath('data.sentences.0.sentence', 'Invoices are numbered BILL-000001, BILL-000002 ... and keep counting without starting again.')
            ->assertJsonPath('data.sentences.1.sentence', 'Quotes get a random code.');

        $this->assertSame(
            '{"separator":"-","invoice":{"mode":"series","prefix":"BILL","digits":6,"with_year":false},"quote":{"mode":"random","prefix":"QT","digits":5,"with_year":true},"order":{"mode":"random","prefix":"SO","digits":5,"with_year":true}}',
            DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'),
        );
    }

    public function test_a_series_is_refused_with_the_reason_next_to_its_choice_while_the_database_has_not_been_updated_and_a_random_code_is_not(): void
    {
        $this->buildDocumentNumbersWorld(false);   // the three tables as dev and db3 have them before the migration: unique on the number alone
        $admin = $this->msAdmin();

        $refused = $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['invoice' => ['mode' => 'series'], 'order' => ['mode' => 'series', 'prefix' => 'ORD']]))->assertStatus(422);
        $refused->assertJsonPath('message', 'A numbered series cannot be switched on yet.');
        $this->assertSame(['invoice.mode', 'order.mode'], array_keys($refused->json('errors')), 'next to each choice that asked for a series');
        $this->assertStringContainsString('one-time update of the database', $refused->json('errors')['invoice.mode']);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count(), 'nothing is written');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['separator' => '-']))->assertStatus(201);   // nothing asks for a series

        $this->widenDocumentIndexes();   // the migration has run
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['invoice' => ['mode' => 'series']]))->assertStatus(201);
    }

    public function test_a_wrong_value_gets_a_sentence_next_to_its_own_box_and_nothing_is_written(): void
    {
        $this->buildDocumentNumbersWorld();
        $admin = $this->msAdmin();

        $res = $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['separator' => '.', 'invoice' => ['mode' => 'series', 'prefix' => 'IN V', 'digits' => 2, 'with_year' => 'maybe'], 'quote' => ['mode' => 'serial'], 'sneaky' => 'x']))->assertStatus(422);

        $this->assertSame([
            'sneaky' => 'This is not a setting of the document numbers.',
            'separator' => 'Choose a slash (/) or a dash (-).',
            'invoice.prefix' => 'Use 1 to 12 letters, digits or dashes, with no spaces, like INV.',
            'invoice.digits' => 'Enter a whole number from 3 to 8.',
            'invoice.with_year' => 'Choose yes or no.',
            'quote.mode' => 'Choose a random code or a numbered series.',
        ], $res->json('errors'));

        // an emptied box reaches the area as null (the server turns empty text into null): in a series that is still a mistake, next to its own box
        $emptied = $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['invoice' => ['mode' => 'series', 'prefix' => '', 'digits' => '', 'with_year' => true]]))->assertStatus(422);
        $this->assertSame(['invoice.prefix' => 'Use 1 to 12 letters, digits or dashes, with no spaces, like INV.', 'invoice.digits' => 'Enter a whole number from 3 to 8.'], $emptied->json('errors'));

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['invoice' => ['mode' => 'series', 'prefix' => 'QT']]))->assertStatus(422);   // quotes are a random QT-XXXXXXXX
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count(), 'a refused save leaves no audit row');
    }

    public function test_every_save_is_audited_in_the_words_a_person_reads(): void
    {
        $this->buildDocumentNumbersWorld();
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['invoice' => ['mode' => 'series']]))->assertStatus(201);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['invoice' => ['mode' => 'series', 'prefix' => 'BILL']]))->assertStatus(201);

        $events = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame($admin['id'], (int) $events[1]->actor_id);

        $joined = json_encode(DB::table('g2g_audit_change')->where('event_id', $events[1]->id)->get(), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Invoices are numbered INV/2026-27/00001, INV/2026-27/00002', $joined, 'what it said');
        $this->assertStringContainsString('Invoices are numbered BILL/2026-27/00001, BILL/2026-27/00002', $joined, 'what it says now');
    }

    public function test_a_level_this_area_does_not_give_is_refused(): void
    {
        $this->buildDocumentNumbersWorld();
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'department', 'scope_id' => (string) $sales, 'state' => 'set', 'payload' => $this->example()])->assertStatus(422);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_what_the_screen_saves_is_what_the_reader_finds_and_another_organisation_is_not_touched(): void
    {
        $this->buildDocumentNumbersWorld();
        $admin = $this->msAdmin();
        $day = CarbonImmutable::parse('2027-02-14', 'UTC');

        $this->assertSame(DocumentNumbers::defaults(), app(DocumentNumbers::class)->policy(self::T), 'nothing saved: random codes');
        $this->assertSame('INV-RANDOM01', app(DocumentNumbers::class)->claim(self::T, 'invoice', $day, fn () => 'INV-RANDOM01'));

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->example()))->assertStatus(201);

        $this->assertSame('INV/2026-27/00001', app(DocumentNumbers::class)->claim(self::T, 'invoice', $day, fn () => 'INV-RANDOM01'));
        $this->assertSame('series', app(DocumentNumbers::class)->policy(self::T)['quote']['mode']);
        $this->assertSame('default', app(DocumentNumbers::class)->policy(self::T2)['source'], 'another organisation has nothing saved');
        $this->assertSame('INV-RANDOM01', app(DocumentNumbers::class)->claim(self::T2, 'invoice', $day, fn () => 'INV-RANDOM01'));
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_gives_the_next_number_of_each_kind_from_the_counters_and_writes_nothing(): void
    {
        $this->buildDocumentNumbersWorld();
        $admin = $this->msAdmin();
        $numbers = app(DocumentNumbers::class);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['invoice' => ['mode' => 'series']]))->assertStatus(201);
        $this->document('invoice', self::T, $numbers->claim(self::T, 'invoice', CarbonImmutable::parse('2027-02-14', 'UTC'), fn () => 'x'));

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->example(), 'as_of' => '2027-02-14'])->assertOk()
            ->assertJsonPath('data.payload', $this->example())
            ->assertJsonPath('data.sentences.0.sentence', 'Invoices are numbered INV/2026-27/00001, INV/2026-27/00002 ... and start again each financial year.')
            ->assertJsonPath('data.person.as_of', '2027-02-14')
            ->assertJsonPath('data.person.typical', true)
            ->assertJsonPath('data.person.person', null)
            ->assertJsonPath('data.person.fy', '2026-27')
            ->assertJsonPath('data.person.next', ['invoice' => 'INV/2026-27/00002', 'quote' => 'QT/2026-27/00001', 'order' => 'SO/2026-27/00001']);

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['invoice' => ['mode' => 'series']], 'as_of' => '2027-04-01'])->assertOk()
            ->assertJsonPath('data.person.fy', '2027-28')
            ->assertJsonPath('data.person.next', ['invoice' => 'INV/2027-28/00001', 'quote' => null, 'order' => null]);

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['invoice' => ['mode' => 'series', 'digits' => 1]]])->assertStatus(422)->assertJsonStructure(['errors' => ['invoice.digits']]);

        $this->assertNull($this->counterOf('doc:quote:' . self::T . ':2026'), 'previewing made no counter');
        $this->assertSame(2, $this->counterOf('doc:invoice:' . self::T . ':2026'), 'and moved none');
        $this->assertSame(1, DB::table(PolicyStore::TABLE)->count(), 'the preview wrote no version');
    }

    public function test_the_preview_works_on_a_host_without_the_counter_table(): void
    {
        $this->buildDocumentNumbersWorld();
        Schema::drop('g2g_number_sequences');
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->example(), 'as_of' => '2027-02-14'])->assertOk()
            ->assertJsonPath('data.person.next', ['invoice' => null, 'quote' => null, 'order' => null]);
    }
}
