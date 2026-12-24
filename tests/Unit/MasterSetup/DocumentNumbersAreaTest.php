<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\DocumentNumbersArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use App\Services\Crm\DocumentNumbers;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsDocumentNumbersWorld;
use Tests\TestCase;

/**
 * The area "Document numbers": what it is, how a payload is cleaned and checked (`{separator, invoice: T, quote: T, order: T}` with `T = {mode, prefix, digits, with_year}`, nothing else, the letters
 * of the three kinds all different), how it is said in plain sentences, the preview (worked out by the SAME reader the creation routes use, reading the counters and claiming nothing) and the example
 * the server offers.
 */
class DocumentNumbersAreaTest extends TestCase
{
    use BuildsDocumentNumbersWorld;

    private const T = self::DOC_T;

    private DocumentNumbersArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDocumentNumbersWorld();
        $this->area = new DocumentNumbersArea();
        // "today" is a day in the financial year 2026-27, whatever day the tests run on
        $this->travelTo(CarbonImmutable::parse('2027-02-14 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        LeaveEngineSwitch::flush();
        parent::tearDown();
    }

    /** @return array<string, string> the messages by field, for a payload that must be refused */
    private function refused(array $payload): array
    {
        try {
            $this->area->normalise(self::T, $payload);
        } catch (PolicyException $e) {
            $this->assertSame('invalid', $e->reason);
            $this->assertSame(422, $e->status);
            $this->assertSame('Some of these settings need attention.', $e->getMessage());

            return $e->fields;
        }
        $this->fail('the payload was accepted: ' . json_encode($payload));
    }

    /** @return array<string, mixed> the three kinds as numbered series, as the server's own example has them */
    private function allSeries(array $over = []): array
    {
        return array_replace_recursive($this->area->presets()[0]['rules'], $over);
    }

    // ── what the area is ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_is_the_crm_area_for_the_whole_organisation_and_has_no_on_off(): void
    {
        $this->assertSame('crm.document_numbers', $this->area->key());
        $this->assertSame('crm', $this->area->module());
        $this->assertSame('Document numbers', $this->area->title());
        $this->assertSame('How invoices, quotes and sales orders are numbered.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION], $this->area->scopes(), 'the numbering is not per department');
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame(['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false], $this->area->pickers(self::T));
    }

    public function test_it_has_thirteen_settings_each_with_readers_that_exist_so_the_area_is_whole(): void
    {
        $settings = [];
        foreach ($this->area->settings() as $setting) {
            $settings[$setting->key] = $setting;
        }

        $this->assertSame([
            'invoice.mode', 'invoice.prefix', 'invoice.digits', 'invoice.with_year',
            'quote.mode', 'quote.prefix', 'quote.digits', 'quote.with_year',
            'order.mode', 'order.prefix', 'order.digits', 'order.with_year',
            'separator',
        ], array_keys($settings));

        foreach (['invoice' => 'INV', 'quote' => 'QT', 'order' => 'SO'] as $type => $prefix) {
            $this->assertSame(['choice', 'random'], [$settings[$type . '.mode']->type, $settings[$type . '.mode']->default], 'every kind starts as a random code: that is today');
            $this->assertSame([['value' => 'random', 'label' => 'Random code'], ['value' => 'series', 'label' => 'Numbered series']], $settings[$type . '.mode']->options);
            $this->assertSame(['text', $prefix, 1, 12, 'characters'], [$settings[$type . '.prefix']->type, $settings[$type . '.prefix']->default, $settings[$type . '.prefix']->min, $settings[$type . '.prefix']->max, $settings[$type . '.prefix']->unit]);
            $this->assertSame(['whole', 5, 3, 8, 'digits'], [$settings[$type . '.digits']->type, $settings[$type . '.digits']->default, $settings[$type . '.digits']->min, $settings[$type . '.digits']->max, $settings[$type . '.digits']->unit]);
            $this->assertSame(['flag', true], [$settings[$type . '.with_year']->type, $settings[$type . '.with_year']->default]);
        }
        $this->assertSame(['choice', '/'], [$settings['separator']->type, $settings['separator']->default]);
        $this->assertSame([['value' => '/', 'label' => 'Slash (/)'], ['value' => '-', 'label' => 'Dash (-)']], $settings['separator']->options);

        foreach ($settings as $key => $setting) {
            $this->assertNotSame([], $setting->readers, "{$key} names a reader");
        }
        $this->assertSame([], $this->area->missingReaders(), 'every reader the settings name exists');
        $this->assertArrayHasKey('crm.document_numbers', app(AreaRegistry::class)->visible(), 'the area is in the shipped list and shown');
        $this->assertSame('crm', app(AreaRegistry::class)->find('crm.document_numbers')?->module());
    }

    public function test_the_separator_is_read_by_the_creation_routes_of_every_kind_and_a_kinds_settings_only_by_its_own(): void
    {
        $by = [];
        foreach ($this->area->settings() as $setting) {
            $by[$setting->key] = $setting->readers;
        }

        foreach (['invoice' => 'CrmInvoiceController::store', 'quote' => 'CrmQuoteController::store', 'order' => 'CrmSalesOrderController::store'] as $type => $store) {
            $this->assertContains('App\\Http\\Controllers\\Api\\Crm\\' . $store, $by[$type . '.mode']);
            $this->assertContains('App\\Http\\Controllers\\Api\\Crm\\' . $store, $by['separator']);
            foreach ($by as $key => $readers) {
                if ($key !== 'separator' && ! str_starts_with($key, $type . '.')) {
                    $this->assertNotContains('App\\Http\\Controllers\\Api\\Crm\\' . $store, $readers, "{$key} is not read by the {$type} route");
                }
            }
        }
    }

    // ── normalise ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_nothing_at_all_is_the_defaults_every_kind_a_random_code_and_every_key_is_stored(): void
    {
        $standard = [
            'separator' => '/',
            'invoice' => ['mode' => 'random', 'prefix' => 'INV', 'digits' => 5, 'with_year' => true],
            'quote' => ['mode' => 'random', 'prefix' => 'QT', 'digits' => 5, 'with_year' => true],
            'order' => ['mode' => 'random', 'prefix' => 'SO', 'digits' => 5, 'with_year' => true],
        ];

        $this->assertSame($standard, $this->area->normalise(self::T, []));
        $this->assertSame($standard, $this->area->normalise(self::T, ['invoice' => null, 'quote' => [], 'order' => ['mode' => null, 'prefix' => null, 'digits' => null, 'with_year' => null], 'separator' => null]));
        $this->assertSame($standard, array_diff_key(DocumentNumbers::defaults(), ['source' => 1]), 'the same as what the reader does with nothing saved');
    }

    public function test_a_valid_payload_is_stored_cleaned(): void
    {
        $clean = $this->area->normalise(self::T, [
            'separator' => ' - ',
            'invoice' => ['mode' => 'series', 'prefix' => ' bill ', 'digits' => '6', 'with_year' => false],
            'quote' => ['mode' => ' Series ', 'prefix' => 'offer-2', 'digits' => 3.0, 'with_year' => 'true'],
            'order' => ['mode' => 'random', 'prefix' => 'so', 'digits' => 8, 'with_year' => 0],
        ]);

        $this->assertSame([
            'separator' => '-',
            'invoice' => ['mode' => 'series', 'prefix' => 'BILL', 'digits' => 6, 'with_year' => false],
            'quote' => ['mode' => 'series', 'prefix' => 'OFFER-2', 'digits' => 3, 'with_year' => true],
            'order' => ['mode' => 'random', 'prefix' => 'SO', 'digits' => 8, 'with_year' => false],
        ], $clean);
    }

    public function test_the_servers_own_example_is_accepted_as_it_is_and_the_stored_payload_survives_a_round_trip_through_json(): void
    {
        $example = $this->area->presets()[0]['rules'];
        $clean = $this->area->normalise(self::T, $example);
        $this->assertSame($example, $clean);

        $stored = json_decode(json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), true);
        $this->assertSame($clean, $stored);
        $this->assertSame($clean, $this->area->normalise(self::T, $stored), 'and what was stored can be saved again as it is');
    }

    public function test_something_that_is_not_a_setting_is_refused_at_every_level(): void
    {
        $fields = $this->refused(['colour' => 'red', 'invoice' => ['mode' => 'series', 'font' => 'big'], 'quote' => 'a text']);

        $this->assertSame([
            'colour' => 'This is not a setting of the document numbers.',
            'invoice.font' => 'This is not a setting of invoice numbers.',
            'quote' => 'Send the numbering of quotes as one group of settings.',
        ], $fields);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string}> payload, the box, its message */
    public static function mistakes(): array
    {
        return [
            'a separator that is a dot' => [['separator' => '.'], 'separator', 'Choose a slash (/) or a dash (-).'],
            'a separator that is a word' => [['separator' => 'slash'], 'separator', 'Choose a slash (/) or a dash (-).'],
            'a mode that is a word' => [['invoice' => ['mode' => 'serial']], 'invoice.mode', 'Choose a random code or a numbered series.'],
            'a mode that is a number' => [['quote' => ['mode' => 1]], 'quote.mode', 'Choose a random code or a numbered series.'],
            'a prefix with a space' => [['invoice' => ['mode' => 'series', 'prefix' => 'IN V']], 'invoice.prefix', 'Use 1 to 12 letters, digits or dashes, with no spaces, like INV.'],
            'a prefix of 13 characters' => [['quote' => ['mode' => 'series', 'prefix' => 'ABCDEFGHIJKLM']], 'quote.prefix', 'Use 1 to 12 letters, digits or dashes, with no spaces, like QT.'],
            'a prefix with a slash' => [['order' => ['mode' => 'series', 'prefix' => 'S/O']], 'order.prefix', 'Use 1 to 12 letters, digits or dashes, with no spaces, like SO.'],
            'a prefix that is empty in a series' => [['invoice' => ['mode' => 'series', 'prefix' => '']], 'invoice.prefix', 'Use 1 to 12 letters, digits or dashes, with no spaces, like INV.'],
            'a prefix that is only spaces in a series' => [['invoice' => ['mode' => 'series', 'prefix' => '   ']], 'invoice.prefix', 'Use 1 to 12 letters, digits or dashes, with no spaces, like INV.'],
            'a prefix that is garbage in a random kind' => [['invoice' => ['prefix' => '!!']], 'invoice.prefix', 'Use 1 to 12 letters, digits or dashes, with no spaces, like INV.'],
            'two digits' => [['invoice' => ['mode' => 'series', 'digits' => 2]], 'invoice.digits', 'Enter a whole number from 3 to 8.'],
            'nine digits' => [['quote' => ['mode' => 'series', 'digits' => 9]], 'quote.digits', 'Enter a whole number from 3 to 8.'],
            'digits that are a fraction' => [['order' => ['digits' => 5.5]], 'order.digits', 'Enter a whole number from 3 to 8.'],
            'digits that are a word' => [['order' => ['mode' => 'series', 'digits' => 'five']], 'order.digits', 'Enter a whole number from 3 to 8.'],
            'digits that are empty in a series' => [['order' => ['mode' => 'series', 'digits' => '']], 'order.digits', 'Enter a whole number from 3 to 8.'],
            'a year that is neither yes nor no' => [['invoice' => ['mode' => 'series', 'with_year' => 'maybe']], 'invoice.with_year', 'Choose yes or no.'],
            'a year that is a list' => [['quote' => ['with_year' => [1]]], 'quote.with_year', 'Choose yes or no.'],
        ];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('mistakes')]
    public function test_a_mistake_is_named_next_to_its_own_box_in_plain_words(array $payload, string $box, string $message): void
    {
        $fields = $this->refused($payload);

        $this->assertSame([$box => $message], $fields, 'only the box that is wrong is named');
    }

    public function test_an_empty_box_is_the_standard_value_except_the_letters_and_digits_of_a_series(): void
    {
        $clean = $this->area->normalise(self::T, [
            'invoice' => ['mode' => '', 'prefix' => '', 'digits' => '', 'with_year' => ''],
            'quote' => ['mode' => 'series'],
            'order' => ['mode' => null, 'prefix' => null, 'digits' => null, 'with_year' => null],
        ]);

        $this->assertSame(['mode' => 'random', 'prefix' => 'INV', 'digits' => 5, 'with_year' => true], $clean['invoice'], 'a kind whose boxes are all empty is the standard random code');
        $this->assertSame(['mode' => 'series', 'prefix' => 'QT', 'digits' => 5, 'with_year' => true], $clean['quote'], 'a series whose boxes are left out of the payload takes the standard letters, digits and year');
        $this->assertSame(['mode' => 'random', 'prefix' => 'SO', 'digits' => 5, 'with_year' => true], $clean['order'], 'null is what the server makes of an empty box before the area sees it');
    }

    public function test_a_series_whose_letters_or_digits_box_is_there_but_empty_is_refused_whether_it_arrives_as_text_or_as_null(): void
    {
        foreach (['', '   ', null] as $empty) {
            $fields = $this->refused(['order' => ['mode' => 'series', 'prefix' => $empty, 'digits' => $empty, 'with_year' => $empty]]);

            $this->assertSame(
                ['order.prefix' => 'Use 1 to 12 letters, digits or dashes, with no spaces, like SO.', 'order.digits' => 'Enter a whole number from 3 to 8.'],
                $fields,
                'the year switch is the standard yes, but the letters and the digits must be filled in (' . json_encode($empty) . ')',
            );
        }
    }

    public function test_every_mistake_is_named_at_once(): void
    {
        $fields = $this->refused(['separator' => 'x', 'invoice' => ['mode' => 'series', 'prefix' => 'a b', 'digits' => 1, 'with_year' => 'no thanks'], 'order' => ['colour' => 1]]);

        $this->assertSame(['separator', 'invoice.prefix', 'invoice.digits', 'invoice.with_year', 'order.colour'], array_keys($fields));
    }

    // ── the three kinds must start differently ───────────────────────────────────────────────────────────────────────────────────

    public function test_two_series_cannot_start_with_the_same_letters_and_the_message_is_next_to_the_later_one(): void
    {
        $fields = $this->refused($this->allSeries(['quote' => ['prefix' => 'inv']]));

        $this->assertSame(['quote.prefix' => 'Invoices already start with INV. Choose different letters for each kind of document.'], $fields);

        $fields = $this->refused($this->allSeries(['order' => ['prefix' => 'qt'], 'invoice' => ['prefix' => 'so']]));
        $this->assertSame(['order.prefix' => 'Quotes already start with QT. Choose different letters for each kind of document.'], array_intersect_key($fields, ['order.prefix' => 1]));
    }

    public function test_a_series_cannot_start_with_the_letters_a_kind_that_is_still_a_random_code_uses(): void
    {
        // quotes are still the random QT-XXXXXXXX: an invoice series called QT would look like one
        $fields = $this->refused(['invoice' => ['mode' => 'series', 'prefix' => 'QT']]);
        $this->assertSame(['invoice.prefix' => 'Quotes already start with QT. Choose different letters for each kind of document.'], $fields);

        // and the other way round: the message is next to the series, not next to a box the person cannot see
        $fields = $this->refused(['quote' => ['mode' => 'series', 'prefix' => 'INV']]);
        $this->assertSame(['quote.prefix' => 'Invoices already start with INV. Choose different letters for each kind of document.'], $fields);

        // but a random kind's own saved letters mean nothing: the random code always starts with its standard letters
        $clean = $this->area->normalise(self::T, ['invoice' => ['mode' => 'random', 'prefix' => 'X'], 'quote' => ['mode' => 'random', 'prefix' => 'X']]);
        $this->assertSame('X', $clean['invoice']['prefix']);
        $this->assertSame('X', $clean['quote']['prefix'], 'two random kinds can keep whatever letters were typed: nothing reads them');
    }

    public function test_a_series_may_start_with_the_letters_of_a_kind_that_gave_them_up(): void
    {
        $clean = $this->area->normalise(self::T, ['invoice' => ['mode' => 'series', 'prefix' => 'QT'], 'quote' => ['mode' => 'series', 'prefix' => 'QUOTE']]);

        $this->assertSame('QT', $clean['invoice']['prefix']);
        $this->assertSame('QUOTE', $clean['quote']['prefix']);
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_each_kind_is_said_in_one_plain_sentence(): void
    {
        $clean = $this->area->normalise(self::T, ['invoice' => ['mode' => 'series']]);
        $sentences = $this->area->sentences(self::T, $clean);

        $this->assertSame(['invoice', 'quote', 'order'], array_column($sentences, 'key'));
        $this->assertSame(['Invoices', 'Quotes', 'Sales orders'], array_column($sentences, 'label'));
        $this->assertSame('Invoices are numbered INV/2026-27/00001, INV/2026-27/00002 ... and start again each financial year.', $sentences[0]['sentence']);
        $this->assertSame('Quotes get a random code.', $sentences[1]['sentence']);
        $this->assertSame('Sales orders get a random code.', $sentences[2]['sentence']);
        foreach ($sentences as $row) {
            $this->assertSame($row['sentence'], $row['short']);
        }
    }

    public function test_the_sentence_follows_the_separator_the_digits_the_letters_and_the_year(): void
    {
        $clean = $this->area->normalise(self::T, [
            'separator' => '-',
            'invoice' => ['mode' => 'series', 'prefix' => 'bill', 'digits' => 3, 'with_year' => false],
            'quote' => ['mode' => 'series', 'digits' => 8],
        ]);
        $sentences = $this->area->sentences(self::T, $clean);

        $this->assertSame('Invoices are numbered BILL-001, BILL-002 ... and keep counting without starting again.', $sentences[0]['sentence']);
        $this->assertSame('Quotes are numbered QT-2026-27-00000001, QT-2026-27-00000002 ... and start again each financial year.', $sentences[1]['sentence']);
        $this->assertSame('Sales orders get a random code.', $sentences[2]['sentence']);
    }

    public function test_the_sentence_names_the_year_the_organisation_is_in_now(): void
    {
        $clean = $this->area->normalise(self::T, ['invoice' => ['mode' => 'series']]);

        $this->travelTo(CarbonImmutable::parse('2027-04-01 10:00:00', 'UTC'));
        $this->assertStringContainsString('INV/2027-28/00001', $this->area->sentences(self::T, $clean)[0]['sentence']);
    }

    public function test_a_payload_that_cannot_be_read_is_said_as_random_codes(): void
    {
        $sentences = $this->area->sentences(self::T, ['separator' => '.']);

        $this->assertSame(['Invoices get a random code.', 'Quotes get a random code.', 'Sales orders get a random code.'], array_column($sentences, 'sentence'));
    }

    // ── the preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_shows_the_next_number_of_each_kind_and_claims_nothing(): void
    {
        $clean = $this->area->normalise(self::T, $this->allSeries(['quote' => ['mode' => 'random']]));
        $this->saveNumbering(self::T, $clean);
        $numbers = new DocumentNumbers();
        $this->document('invoice', self::T, $numbers->claim(self::T, 'invoice', CarbonImmutable::parse('2027-02-14', 'UTC'), fn () => 'x'));
        $this->document('invoice', self::T, $numbers->claim(self::T, 'invoice', CarbonImmutable::parse('2027-02-14', 'UTC'), fn () => 'x'));
        $before = $this->counterOf('doc:invoice:' . self::T . ':2026');

        $preview = $this->area->preview(self::T, $clean, ['user_id' => 5, 'as_of' => '2027-02-14']);

        $this->assertSame([
            'as_of' => '2027-02-14',
            'typical' => true,
            'person' => null,
            'fy' => '2026-27',
            'next' => ['invoice' => 'INV/2026-27/00003', 'quote' => null, 'order' => 'SO/2026-27/00001'],
        ], $preview);
        $this->assertSame($before, $this->counterOf('doc:invoice:' . self::T . ':2026'), 'the counter was only read');
        $this->assertNull($this->counterOf('doc:order:' . self::T . ':2026'), 'and no counter was made');
        $this->assertSame($preview, $this->area->preview(self::T, $clean, ['as_of' => '2027-02-14']), 'asking again gives the same answer');
    }

    public function test_the_preview_is_about_the_payload_being_looked_at_not_the_saved_one(): void
    {
        $this->saveNumbering(self::T, ['invoice' => ['mode' => 'series']]);
        $asked = $this->area->normalise(self::T, ['separator' => '-', 'invoice' => ['mode' => 'series', 'prefix' => 'tax', 'digits' => 4, 'with_year' => false]]);

        $this->assertSame('TAX-0001', $this->area->preview(self::T, $asked, ['as_of' => '2027-02-14'])['next']['invoice']);
    }

    public function test_the_preview_of_another_day_is_that_days_financial_year(): void
    {
        $clean = $this->area->normalise(self::T, ['invoice' => ['mode' => 'series']]);

        $march = $this->area->preview(self::T, $clean, ['as_of' => '2027-03-31']);
        $april = $this->area->preview(self::T, $clean, ['as_of' => '2027-04-01']);
        $this->assertSame(['2026-27', 'INV/2026-27/00001'], [$march['fy'], $march['next']['invoice']]);
        $this->assertSame(['2027-28', 'INV/2027-28/00001'], [$april['fy'], $april['next']['invoice']]);

        // a day that is not a day is today
        foreach (['yesterday', '2027-02-30', '', null] as $bad) {
            $this->assertSame('2027-02-14', $this->area->preview(self::T, $clean, ['as_of' => $bad])['as_of']);
        }
        $this->assertSame('2027-02-14', $this->area->preview(self::T, $clean, [])['as_of']);
    }

    public function test_the_preview_of_the_defaults_has_no_next_number_at_all(): void
    {
        $preview = $this->area->preview(self::T, $this->area->normalise(self::T, []), ['as_of' => '2027-02-14']);

        $this->assertSame(['invoice' => null, 'quote' => null, 'order' => null], $preview['next']);
    }

    // ── the example ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_server_offers_one_example_numbered_series_with_the_year_five_digits_and_a_slash(): void
    {
        $presets = $this->area->presets();

        $this->assertCount(1, $presets);
        $this->assertSame(['numbered_series', 'Numbered series'], [$presets[0]['key'], $presets[0]['label']]);
        $this->assertStringStartsWith('Example:', $presets[0]['hint']);
        $this->assertSame([
            'separator' => '/',
            'invoice' => ['mode' => 'series', 'prefix' => 'INV', 'digits' => 5, 'with_year' => true],
            'quote' => ['mode' => 'series', 'prefix' => 'QT', 'digits' => 5, 'with_year' => true],
            'order' => ['mode' => 'series', 'prefix' => 'SO', 'digits' => 5, 'with_year' => true],
        ], $presets[0]['rules']);
    }

    // ── the guard: a series needs the per-organisation indexes ───────────────────────────────────────────────────────────────────

    public function test_a_series_is_refused_while_a_table_still_has_the_old_index_and_a_random_code_never_is(): void
    {
        foreach (['crm_invoices', 'crm_sales_orders', 'crm_quotes'] as $table) {
            Schema::drop($table);
        }
        $this->buildDocumentNumbersWorld(false);

        $series = $this->area->normalise(self::T, ['invoice' => ['mode' => 'series']]);
        try {
            $this->area->beforeSave(self::T, Scope::ORGANISATION, '', $series, '2027-02-14');
            $this->fail('a series was allowed while the old index is on');
        } catch (PolicyException $e) {
            $this->assertSame('A numbered series cannot be switched on yet.', $e->getMessage());
            $this->assertSame(['invoice.mode' => 'This needs a one-time update of the database first, and it has not been made on this system yet. Ask the person who looks after the system.'], $e->fields);
        }

        // nothing asks for a series: nothing is refused
        $this->area->beforeSave(self::T, Scope::ORGANISATION, '', $this->area->normalise(self::T, []), '2027-02-14');

        // the migration runs: the same payload is allowed
        $this->widenDocumentIndexes();
        $this->area->beforeSave(self::T, Scope::ORGANISATION, '', $series, '2027-02-14');
        $this->addToAssertionCount(1);
    }
}
