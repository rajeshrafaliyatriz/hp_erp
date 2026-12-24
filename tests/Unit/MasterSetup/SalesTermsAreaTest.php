<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Crm\Sales\QuoteBuilder;
use App\Domain\Crm\Sales\QuoteSweep;
use App\Domain\Crm\Sales\SalesDocuments;
use App\Domain\Gtm\Workflows\WorkflowActions;
use App\Domain\MasterSetup\Areas\SalesTermsArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use App\Http\Controllers\Api\Crm\CrmInvoiceController;
use App\Http\Controllers\Api\Crm\CrmQuoteController;
use App\Services\Crm\SalesTerms;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The area "Quote and invoice terms": what it is, how a payload is cleaned and checked (`{quote_valid_days, payment_days}`, an empty box is a choice, nothing else is accepted), how it is
 * said in plain sentences, that it offers no example, and the preview, whose dates are worked out by hand here.
 */
class SalesTermsAreaTest extends TestCase
{
    private const T = 10;

    private SalesTermsArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = new SalesTermsArea();
    }

    /** @return array<string, mixed> the owner's example numbers, as a person would save them */
    private function ok(array $over = []): array
    {
        return array_replace(['quote_valid_days' => 15, 'payment_days' => 45], $over);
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

    // ── what the area is ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_is_the_crm_area_for_the_whole_organisation_and_has_no_on_off(): void
    {
        $this->assertSame('crm.sales_terms', $this->area->key());
        $this->assertSame(SalesTerms::AREA, SalesTermsArea::KEY);
        $this->assertSame('crm', $this->area->module());
        $this->assertSame('Quote and invoice terms', $this->area->title());
        $this->assertSame('How long a quote stays valid and when an invoice is due.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION], $this->area->scopes(), 'terms are not per department');
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame(['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false], $this->area->pickers(self::T));
    }

    public function test_it_has_two_settings_each_with_readers_that_exist_so_the_area_is_whole(): void
    {
        $settings = [];
        foreach ($this->area->settings() as $setting) {
            $settings[$setting->key] = $setting;
        }

        $this->assertSame(['quote_valid_days', 'payment_days'], array_keys($settings));
        $this->assertSame(['Days a quote stays valid', 'Days after the invoice date an invoice is due'], array_map(fn ($s) => $s->label, array_values($settings)));
        $this->assertSame(['whole', 'whole'], array_map(fn ($s) => $s->type, array_values($settings)));
        $this->assertSame([null, 1, 3650, 'days'], [$settings['quote_valid_days']->default, $settings['quote_valid_days']->min, $settings['quote_valid_days']->max, $settings['quote_valid_days']->unit]);
        $this->assertSame([null, 0, 365, 'days'], [$settings['payment_days']->default, $settings['payment_days']->min, $settings['payment_days']->max, $settings['payment_days']->unit]);
        foreach ($settings as $key => $setting) {
            $this->assertNull($setting->default, "{$key}: the starting value equals \"nothing saved\"");
            $this->assertNotSame([], $setting->readers, "{$key} names a reader");
            $this->assertNotEmpty($setting->help, "{$key} says what an empty box means");
        }
        $this->assertStringContainsString('Leave it empty', (string) $settings['quote_valid_days']->help);
        $this->assertStringContainsString('Leave it empty', (string) $settings['payment_days']->help);

        $this->assertSame([], $this->area->missingReaders(), 'every reader the settings name exists');
        $this->assertArrayHasKey('crm.sales_terms', app(AreaRegistry::class)->visible(), 'the area is in the shipped list and shown');
        $this->assertSame('crm', app(AreaRegistry::class)->find('crm.sales_terms')?->module());
        $this->assertContains(SalesTermsArea::class, config('master_setup.areas'), 'config/master_setup.php lists the class');
    }

    public function test_each_setting_names_every_place_that_obeys_it(): void
    {
        $terms = SalesTerms::class;
        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting->readers;
        }

        $this->assertEqualsCanonicalizing([
            $terms . '::for', $terms . '::quoteValidTill', $terms . '::fillValidTill', $terms . '::expiresQuotes',
            CrmQuoteController::class . '::store', CrmQuoteController::class . '::import', QuoteBuilder::class . '::fromOpportunity', QuoteSweep::class . '::run',
        ], $byKey['quote_valid_days'], 'the three places that make a quote, and the daily check that marks one Expired');
        $this->assertEqualsCanonicalizing([
            $terms . '::for', $terms . '::invoiceDueDate', $terms . '::fillDueDate',
            CrmInvoiceController::class . '::store', CrmInvoiceController::class . '::import', CrmInvoiceController::class . '::fromSalesOrder',
            SalesDocuments::class . '::invoiceFromSalesOrder', WorkflowActions::class . '::createInvoice',
        ], $byKey['payment_days'], 'the places that make an invoice, and the automation action that makes one');
    }

    public function test_it_offers_no_example(): void
    {
        $this->assertSame([], $this->area->presets(), 'there is nothing to start from but two numbers');
    }

    // ── normalise ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_valid_payload_is_stored_as_it_is_with_every_key(): void
    {
        $this->assertSame(['quote_valid_days' => 15, 'payment_days' => 45], $this->area->normalise(self::T, $this->ok()));
        $this->assertSame(['quote_valid_days' => 90, 'payment_days' => 0], $this->area->normalise(self::T, $this->ok(['quote_valid_days' => 90, 'payment_days' => 0])));
    }

    public function test_typed_text_is_read(): void
    {
        $this->assertSame(['quote_valid_days' => 30, 'payment_days' => 14], $this->area->normalise(self::T, ['quote_valid_days' => ' 30 ', 'payment_days' => '14']));
        $this->assertSame(30, $this->area->normalise(self::T, $this->ok(['quote_valid_days' => 30.0]))['quote_valid_days']);
    }

    public function test_the_edges_of_every_number_are_accepted(): void
    {
        $this->assertSame(1, $this->area->normalise(self::T, $this->ok(['quote_valid_days' => 1]))['quote_valid_days']);
        $this->assertSame(3650, $this->area->normalise(self::T, $this->ok(['quote_valid_days' => 3650]))['quote_valid_days']);
        $this->assertSame(0, $this->area->normalise(self::T, $this->ok(['payment_days' => 0]))['payment_days'], '0 is due on the invoice date');
        $this->assertSame(0, $this->area->normalise(self::T, $this->ok(['payment_days' => '0']))['payment_days'], '"0" typed is 0, not an empty box');
        $this->assertSame(365, $this->area->normalise(self::T, $this->ok(['payment_days' => 365]))['payment_days']);
    }

    public function test_an_empty_box_is_a_choice_and_a_missing_key_is_an_empty_box(): void
    {
        $nothing = ['quote_valid_days' => null, 'payment_days' => null];

        $this->assertSame($nothing, $this->area->normalise(self::T, $nothing), 'nothing set: today\'s behaviour');
        $this->assertSame($nothing, $this->area->normalise(self::T, ['quote_valid_days' => '', 'payment_days' => '  ']));
        $this->assertSame($nothing, $this->area->normalise(self::T, []), 'every key is stored even when none was sent');
        $this->assertSame(['quote_valid_days' => 15, 'payment_days' => null], $this->area->normalise(self::T, ['quote_valid_days' => 15]));
        $this->assertSame(['quote_valid_days' => null, 'payment_days' => 30], $this->area->normalise(self::T, ['payment_days' => 30]));
    }

    public function test_the_stored_payload_survives_a_round_trip_through_json(): void
    {
        $clean = $this->area->normalise(self::T, $this->ok(['payment_days' => 0]));
        $stored = json_decode(json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), true);

        $this->assertSame($clean, $stored);
        $this->assertSame($clean, $this->area->normalise(self::T, $stored), 'and what was stored can be saved again as it is');
    }

    /** @return array<string, array{0: mixed}> */
    public static function badQuoteDays(): array
    {
        return ['zero' => [0], '3651' => [3651], 'negative' => [-5], 'a fraction' => [1.5], 'text' => ['soon'], 'true' => [true], 'a list' => [[15]]];
    }

    #[DataProvider('badQuoteDays')]
    public function test_a_validity_that_is_not_a_whole_number_from_1_to_3650_is_refused_next_to_its_box(mixed $bad): void
    {
        $fields = $this->refused($this->ok(['quote_valid_days' => $bad]));

        $this->assertSame(['quote_valid_days'], array_keys($fields));
        $this->assertSame('Enter how many days a quote stays valid, a whole number from 1 to 3650, or leave the box empty for no validity date.', $fields['quote_valid_days']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function badPaymentDays(): array
    {
        return ['366' => [366], 'negative' => [-1], 'a fraction' => [0.5], 'text' => ['net thirty'], 'true' => [true], 'a list' => [[30]]];
    }

    #[DataProvider('badPaymentDays')]
    public function test_a_due_number_that_is_not_a_whole_number_from_0_to_365_is_refused_next_to_its_box(mixed $bad): void
    {
        $fields = $this->refused($this->ok(['payment_days' => $bad]));

        $this->assertSame(['payment_days'], array_keys($fields));
        $this->assertSame('Enter how many days after the invoice date an invoice is due, a whole number from 0 to 365, or leave the box empty for no due date.', $fields['payment_days']);
    }

    public function test_a_setting_that_does_not_exist_is_refused(): void
    {
        $fields = $this->refused($this->ok() + ['reminder_days' => 7, 'late_fee' => true]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['late_fee', 'reminder_days'], $named);
        $this->assertSame('This is not a setting of the quote and invoice terms.', $fields['late_fee']);
    }

    public function test_every_mistake_is_named_at_once_and_none_hides_another(): void
    {
        $fields = $this->refused(['quote_valid_days' => 0, 'payment_days' => 999, 'bonus' => 1]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['bonus', 'payment_days', 'quote_valid_days'], $named);
    }

    public function test_none_of_the_messages_uses_a_makers_word(): void
    {
        $all = $this->refused(['quote_valid_days' => 0, 'payment_days' => 999, 'bonus' => 1]) + $this->refused($this->ok(['quote_valid_days' => 'soon']));
        foreach ($all as $message) {
            $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|null|json/i', $message);
        }
    }

    // ── words ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_example_numbers_are_said_in_two_plain_sentences(): void
    {
        $sentences = $this->area->sentences(self::T, $this->ok());

        $this->assertSame(['quote', 'invoice'], array_column($sentences, 'key'));
        $this->assertSame(['Quotes', 'Invoices'], array_column($sentences, 'label'));
        $this->assertSame('Quotes stay valid for 15 days; after that they are marked Expired.', $sentences[0]['sentence']);
        $this->assertSame('Invoices are due 45 days after their date.', $sentences[1]['sentence']);
        foreach ($sentences as $sentence) {
            $this->assertSame($sentence['sentence'], $sentence['short']);
        }
    }

    public function test_nothing_set_is_said_as_what_the_system_does_today(): void
    {
        $sentences = $this->area->sentences(self::T, ['quote_valid_days' => null, 'payment_days' => null]);

        $this->assertSame('Quotes have no validity date.', $sentences[0]['sentence']);
        $this->assertSame('Invoices have no due date unless one is typed.', $sentences[1]['sentence']);
    }

    public function test_one_day_is_said_in_the_singular_and_zero_days_as_the_invoice_date(): void
    {
        $one = $this->area->sentences(self::T, ['quote_valid_days' => 1, 'payment_days' => 1]);
        $this->assertSame('Quotes stay valid for 1 day; after that they are marked Expired.', $one[0]['sentence']);
        $this->assertSame('Invoices are due 1 day after their date.', $one[1]['sentence']);

        $zero = $this->area->sentences(self::T, ['quote_valid_days' => null, 'payment_days' => 0]);
        $this->assertSame('Invoices are due on the day they are dated.', $zero[1]['sentence'], '0 is not "no due date": it is due on the day of the invoice');
    }

    public function test_each_sentence_is_about_its_own_number(): void
    {
        $quoteOnly = $this->area->sentences(self::T, ['quote_valid_days' => 30, 'payment_days' => null]);
        $this->assertSame('Quotes stay valid for 30 days; after that they are marked Expired.', $quoteOnly[0]['sentence']);
        $this->assertSame('Invoices have no due date unless one is typed.', $quoteOnly[1]['sentence']);

        $invoiceOnly = $this->area->sentences(self::T, ['quote_valid_days' => null, 'payment_days' => 14]);
        $this->assertSame('Quotes have no validity date.', $invoiceOnly[0]['sentence']);
        $this->assertSame('Invoices are due 14 days after their date.', $invoiceOnly[1]['sentence']);
    }

    public function test_a_payload_that_is_not_a_policy_is_said_as_nothing_set_so_a_screen_can_always_be_drawn(): void
    {
        $sentences = $this->area->sentences(self::T, ['quote_valid_days' => 0, 'payment_days' => 999]);

        $this->assertSame('Quotes have no validity date.', $sentences[0]['sentence']);
        $this->assertSame('Invoices have no due date unless one is typed.', $sentences[1]['sentence']);
        $this->assertSame('Quotes have no validity date.', $this->area->sentences(self::T, [])[0]['sentence']);
    }

    public function test_the_sentences_use_no_makers_word(): void
    {
        foreach ([$this->ok(), ['quote_valid_days' => null, 'payment_days' => null], ['quote_valid_days' => 1, 'payment_days' => 0]] as $payload) {
            foreach ($this->area->sentences(self::T, $payload) as $sentence) {
                $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|null|json|\bid\b/i', $sentence['sentence']);
            }
        }
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_of_the_example_numbers_is_worked_out_by_the_functions_the_creation_routes_use(): void
    {
        $preview = $this->area->preview(self::T, $this->ok(), ['user_id' => null, 'as_of' => '2026-12-21']);

        $this->assertSame([
            'as_of' => '2026-12-21',
            'typical' => true,
            'person' => null,
            'quote_valid_till' => '2027-01-05',
            'invoice_due' => '2027-02-04',
            'quotes_to_expire' => 0,
        ], $preview, '21 Dec + 15 days is 5 Jan; 21 Dec + 45 days is 4 Feb; this world has no quotes, so none are waiting');
    }

    public function test_the_number_of_quotes_to_expire_is_counted_only_with_a_number_of_days_for_quotes_and_never_fails_for_want_of_quotes(): void
    {
        // no number of days for quotes in the terms on screen: nothing would be marked Expired, so nothing is counted
        $this->assertNull($this->area->preview(self::T, ['quote_valid_days' => null, 'payment_days' => 45], ['as_of' => '2026-12-21'])['quotes_to_expire']);
        $this->assertNull($this->area->preview(self::T, [], ['as_of' => '2026-12-21'])['quotes_to_expire']);
        $this->assertNull($this->area->preview(self::T, ['quote_valid_days' => 0, 'payment_days' => null], [])['quotes_to_expire'], 'a number that is not a number of days is none');
        $this->assertNull($this->area->preview(self::T, ['quote_valid_days' => 'soon', 'payment_days' => null], [])['quotes_to_expire']);

        // with a number the count is asked of the quotes; a host that has no quotes table at all has none waiting (the screen is drawn all the same)
        $this->assertSame(0, $this->area->preview(self::T, $this->ok(), ['as_of' => '2026-12-21'])['quotes_to_expire']);
        $this->assertSame(0, $this->area->preview(self::T, ['quote_valid_days' => 3650, 'payment_days' => null], [])['quotes_to_expire']);
    }

    public function test_the_preview_follows_the_boxes_one_at_a_time(): void
    {
        $this->assertSame(['2027-01-05', null], $this->days($this->area->preview(self::T, ['quote_valid_days' => 15, 'payment_days' => null], ['as_of' => '2026-12-21'])));
        $this->assertSame([null, '2027-02-04'], $this->days($this->area->preview(self::T, ['quote_valid_days' => null, 'payment_days' => 45], ['as_of' => '2026-12-21'])));
        $this->assertSame([null, null], $this->days($this->area->preview(self::T, ['quote_valid_days' => null, 'payment_days' => null], ['as_of' => '2026-12-21'])), 'nothing set: no dates');
        $this->assertSame([null, '2026-12-21'], $this->days($this->area->preview(self::T, ['quote_valid_days' => null, 'payment_days' => 0], ['as_of' => '2026-12-21'])), '0 days: due on the invoice date');
    }

    public function test_the_preview_works_month_ends_and_the_29th_of_february(): void
    {
        $this->assertSame(['2027-03-02', '2027-03-02'], $this->days($this->area->preview(self::T, ['quote_valid_days' => 30, 'payment_days' => 30], ['as_of' => '2027-01-31'])));
        $this->assertSame(['2028-03-01', '2028-03-01'], $this->days($this->area->preview(self::T, ['quote_valid_days' => 1, 'payment_days' => 1], ['as_of' => '2028-02-29'])));
        $this->assertSame(['2027-01-01', '2027-01-01'], $this->days($this->area->preview(self::T, ['quote_valid_days' => 1, 'payment_days' => 1], ['as_of' => '2026-12-31'])));
    }

    /** @return array{0: ?string, 1: ?string} the quote's date and the invoice's date of a preview */
    private function days(array $preview): array
    {
        return [$preview['quote_valid_till'], $preview['invoice_due']];
    }

    public function test_a_named_person_changes_nothing_because_the_terms_are_the_organisations(): void
    {
        $named = $this->area->preview(self::T, $this->ok(), ['user_id' => 1, 'as_of' => '2026-12-21']);

        $this->assertTrue($named['typical']);
        $this->assertNull($named['person']);
        $this->assertSame($this->area->preview(self::T, $this->ok(), ['as_of' => '2026-12-21']), $named);
    }

    public function test_a_preview_with_no_day_uses_the_organisations_today(): void
    {
        $preview = $this->area->preview(self::T, $this->ok(), []);

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $preview['as_of']);
        $this->assertGreaterThan($preview['as_of'], $preview['quote_valid_till'], 'the quote is valid after the day it is made');
        $this->assertGreaterThan($preview['quote_valid_till'], $preview['invoice_due'], '45 days is later than 15');

        $badDay = $this->area->preview(self::T, $this->ok(), ['as_of' => '21/12/2026']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $badDay['as_of'], 'a day that is not a day is today');
        $notADay = $this->area->preview(self::T, $this->ok(), ['as_of' => '2027-02-30']);
        $this->assertNotSame('2027-02-30', $notADay['as_of'], 'a day that does not exist is today');
    }

    public function test_a_payload_with_nothing_usable_is_previewed_as_nothing_set_so_a_screen_can_always_be_drawn(): void
    {
        $preview = $this->area->preview(self::T, [], ['as_of' => '2026-12-21']);

        $this->assertSame([null, null], $this->days($preview));
        $this->assertSame([null, null], $this->days($this->area->preview(self::T, ['quote_valid_days' => 0, 'payment_days' => 999], ['as_of' => '2026-12-21'])));
    }

    public function test_the_preview_has_exactly_the_members_the_screen_reads(): void
    {
        $this->assertSame(['as_of', 'typical', 'person', 'quote_valid_till', 'invoice_due', 'quotes_to_expire'], array_keys($this->area->preview(self::T, $this->ok(), ['as_of' => '2026-12-21'])));
    }
}
