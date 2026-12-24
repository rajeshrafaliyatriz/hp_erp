<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Crm\Sales\QuoteBuilder;
use App\Domain\Crm\Sales\QuoteSweep;
use App\Domain\Gtm\GtmScheduler;
use App\Domain\MasterSetup\Areas\SalesTermsArea;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\Support\BuildsDocumentNumbersWorld;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsSalesTermsWorld;
use Tests\TestCase;

/**
 * The daily check that marks a quote Expired (`QuoteSweep`), in the real world of quotes (in-memory sqlite, the real migration files).
 *
 * THE RULE under test: a quote in Draft, Sent or Revised whose valid-till date is BEFORE today on the organisation's own clock becomes Expired, only for an organisation that has saved a number of
 * days for its quotes; Accepted and Rejected stay; the move leaves the stage-history row and the stage event a person's change leaves; a second pass changes nothing; and one organisation's number
 * never reaches another's quotes. "Today" is 14 Feb 2027 at 10:00 UTC (15:30 on the organisation's clock) unless a test moves it, so yesterday is 13 Feb 2027. Organisations: T (1) and T2 (2).
 */
class QuoteSweepTest extends TestCase
{
    use BuildsDocumentNumbersWorld;
    use BuildsFactsWorld;
    use BuildsLeadsWorld;
    use BuildsSalesTermsWorld;

    private const YESTERDAY = '2027-02-13';

    private const TODAY = '2027-02-14';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSalesTermsWorld();
    }

    protected function tearDown(): void
    {
        $this->finishSalesTermsWorld();
        parent::tearDown();
    }

    /** One open quote that is past its date, of an organisation. @param array<string, mixed> $over */
    private function late(string $stage = 'Sent', array $over = [], int $tenant = self::T): int
    {
        return $this->aQuoteRow($over + ['quote_stage' => $stage, 'valid_till' => self::YESTERDAY], $tenant);
    }

    private function stageOf(int $id): ?string
    {
        $stage = DB::table('crm_quotes')->where('id', $id)->value('quote_stage');

        return $stage === null ? null : (string) $stage;
    }

    // ── the rule ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_open_quote_past_its_date_becomes_expired_and_every_other_quote_stays(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);

        $moves = ['Draft' => $this->late('Draft'), 'Sent' => $this->late('Sent'), 'Revised' => $this->late('Revised')];
        $stays = [
            'Accepted' => $this->late('Accepted'),
            'Rejected' => $this->late('Rejected'),
            'Expired already' => $this->late('Expired'),
            'a stage the list does not know' => $this->late('Negotiating'),
            'no stage at all' => $this->aQuoteRow(['quote_stage' => null, 'valid_till' => self::YESTERDAY]),
            'valid till today (still valid all through today)' => $this->late('Sent', ['valid_till' => self::TODAY]),
            'valid till tomorrow' => $this->late('Sent', ['valid_till' => '2027-02-15']),
            'valid till the last day of the next year' => $this->late('Draft', ['valid_till' => '2028-12-31']),
            'no valid-till date' => $this->late('Sent', ['valid_till' => null]),
            'a zero date, which is no date' => $this->late('Sent', ['valid_till' => '0000-00-00']),
            'an empty date, which is no date' => $this->late('Sent', ['valid_till' => '']),
            'deleted' => $this->late('Sent', ['deleted_at' => '2027-02-01 09:00:00']),
        ];
        $before = array_map(fn (int $id) => $this->stageOf($id), $stays);

        $this->assertSame(['checked' => 3, 'expired' => 3], QuoteSweep::run());

        foreach ($moves as $was => $id) {
            $this->assertSame('Expired', $this->stageOf($id), "a quote in {$was} that is past its date is Expired");
        }
        foreach ($stays as $why => $id) {
            $this->assertSame($before[$why], $this->stageOf($id), "{$why}: left alone");
        }
        $this->assertSame(0, DB::table('crm_quote_status_history')->whereIn('quote_id', array_values($stays))->count(), 'and no history is written for what did not move');
    }

    public function test_it_goes_by_the_valid_till_date_alone_and_a_date_a_person_typed_counts_as_much_as_one_the_system_made(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);

        // an old quote with a date long ago, made before the organisation saved its number, is past its date like any other
        $old = $this->late('Sent', ['valid_till' => '2025-06-30']);
        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run());
        $this->assertSame('Expired', $this->stageOf($old));
        $this->assertSame('2025-06-30', DB::table('crm_quotes')->where('id', $old)->value('valid_till'), 'its date is not touched');
    }

    public function test_the_move_leaves_the_stage_history_row_and_the_event_a_persons_change_leaves(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $byHand = $this->late('Sent', ['assigned_to' => $this->seller['id']]);
        $byTheCheck = $this->late('Sent', ['assigned_to' => $this->seller['id']]);

        // a person moves one to Expired through the screen's own route
        $this->putJson("/api/crm/quotes/{$byHand}", ['quoteStage' => 'Expired'], $this->seller['h'])->assertOk()->assertJsonPath('data.quoteStage', 'Expired');
        // the daily check moves the other
        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run(500, [$byTheCheck]));

        $person = $this->quoteHistory($byHand);
        $system = $this->quoteHistory($byTheCheck);
        $this->assertCount(1, $person);
        $this->assertCount(1, $system);
        $this->assertSame(array_keys($person[0]), array_keys($system[0]), 'the same columns are written');
        $this->assertSame(['Sent', 'Expired'], [$system[0]['from_stage'], $system[0]['to_stage']], 'from Sent to Expired');
        $this->assertSame(['Sent', 'Expired'], [$person[0]['from_stage'], $person[0]['to_stage']]);
        $this->assertSame($this->seller['id'], (int) $person[0]['changed_by'], 'a person is named as the one who changed it');
        $this->assertNull($system[0]['changed_by'], 'the daily check names nobody');
        $this->assertNotNull($system[0]['created_at']);

        // the stage-history list the quote screen reads shows it
        $this->getJson("/api/crm/quotes/{$byTheCheck}/stage-history", $this->seller['h'])->assertOk()
            ->assertJsonPath('data.0.fromStage', 'Sent')->assertJsonPath('data.0.toStage', 'Expired')->assertJsonPath('data.0.changedBy', null);

        // the event the workflows and the audit log read
        $personEvent = $this->quoteStageEvents($byHand);
        $systemEvent = $this->quoteStageEvents($byTheCheck);
        $this->assertCount(1, $personEvent);
        $this->assertCount(1, $systemEvent);
        $this->assertSame(['from' => 'Sent', 'to' => 'Expired'], json_decode((string) $systemEvent[0]->payload, true));
        $this->assertSame(json_decode((string) $personEvent[0]->payload, true), json_decode((string) $systemEvent[0]->payload, true), 'the same words as a person\'s change');
        $this->assertSame((int) self::T, (int) $systemEvent[0]->sub_institute_id);
        $this->assertSame('crm_quotes', $systemEvent[0]->entity_type);
        $this->assertSame($this->seller['id'], (int) $personEvent[0]->actor_id);
        $this->assertNull($systemEvent[0]->actor_id, 'the system, not a person');
        $this->assertNull($systemEvent[0]->metadata, 'it is announced as a person\'s change is: a workflow may react to it');
    }

    public function test_a_second_pass_changes_nothing_and_writes_nothing_twice(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $one = $this->late('Draft');
        $two = $this->late('Revised');

        $this->assertSame(['checked' => 2, 'expired' => 2], QuoteSweep::run());
        $updated = DB::table('crm_quotes')->whereIn('id', [$one, $two])->pluck('updated_at', 'id')->all();
        $history = DB::table('crm_quote_status_history')->count();
        $events = DB::table('g2g_event')->where('type', 'crm.quote.stage_changed')->count();

        $this->assertSame(['checked' => 0, 'expired' => 0], QuoteSweep::run(), 'nothing is open and past its date any more');
        $this->assertSame(['checked' => 0, 'expired' => 0], QuoteSweep::run());
        $this->assertSame($history, DB::table('crm_quote_status_history')->count());
        $this->assertSame($events, DB::table('g2g_event')->where('type', 'crm.quote.stage_changed')->count());
        $this->assertSame($updated, DB::table('crm_quotes')->whereIn('id', [$one, $two])->pluck('updated_at', 'id')->all(), 'the quotes are not touched again');
        $this->assertSame(2, $history);
    }

    public function test_a_quote_that_somebody_else_already_moved_is_left_alone_and_leaves_no_second_trace(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $expire = new ReflectionMethod(QuoteSweep::class, 'expire');

        // the pass read it as Draft, but a person accepted it a moment later
        $accepted = $this->late('Accepted');
        $this->assertFalse($expire->invoke(null, (object) ['id' => $accepted, 'sub_institute_id' => self::T, 'quote_stage' => 'Draft'], self::TODAY));
        $this->assertSame('Accepted', $this->stageOf($accepted));

        // the pass read it as past its date, but a person gave it a later one a moment later
        $extended = $this->late('Sent', ['valid_till' => '2027-03-30']);
        $this->assertFalse($expire->invoke(null, (object) ['id' => $extended, 'sub_institute_id' => self::T, 'quote_stage' => 'Sent'], self::TODAY));
        $this->assertSame('Sent', $this->stageOf($extended));

        // another pass moved it first
        $moved = $this->late('Sent');
        $this->assertTrue($expire->invoke(null, (object) ['id' => $moved, 'sub_institute_id' => self::T, 'quote_stage' => 'Sent'], self::TODAY));
        $this->assertFalse($expire->invoke(null, (object) ['id' => $moved, 'sub_institute_id' => self::T, 'quote_stage' => 'Sent'], self::TODAY), 'the second call finds it Expired');
        $this->assertCount(1, $this->quoteHistory($moved));
        $this->assertCount(1, $this->quoteStageEvents($moved));
        $this->assertSame([], $this->quoteHistory($accepted) + $this->quoteHistory($extended));

        // a row of another organisation, with the right id, is not this one's to move
        $other = $this->late('Sent', [], self::T2);
        $this->assertFalse($expire->invoke(null, (object) ['id' => $other, 'sub_institute_id' => self::T, 'quote_stage' => 'Sent'], self::TODAY));
        $this->assertSame('Sent', $this->stageOf($other));
    }

    // ── only an organisation that has saved a number ─────────────────────────────────────────────────────────────────────────────

    public function test_an_organisation_with_no_saved_number_is_not_touched_at_all(): void
    {
        $this->forgetTerms(self::T);
        $ids = [$this->late('Draft'), $this->late('Sent'), $this->late('Revised')];

        $this->assertSame(['checked' => 0, 'expired' => 0], QuoteSweep::run(), 'nothing saved: nothing is looked at');
        $this->assertSame(['Draft', 'Sent', 'Revised'], array_map(fn (int $id) => $this->stageOf($id), $ids));
        $this->assertSame(0, DB::table('crm_quote_status_history')->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'crm.quote.stage_changed')->count());

        // a saved version with no number for quotes (only a number for invoices) is the same
        $this->saveTerms(self::T, ['quote_valid_days' => null, 'payment_days' => 30]);
        $this->assertSame(['checked' => 0, 'expired' => 0], QuoteSweep::run());
        $this->assertSame(['Draft', 'Sent', 'Revised'], array_map(fn (int $id) => $this->stageOf($id), $ids));

        // and the moment the organisation saves a number, the same quotes are past their date
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $this->assertSame(['checked' => 3, 'expired' => 3], QuoteSweep::run());
        $this->assertSame(['Expired', 'Expired', 'Expired'], array_map(fn (int $id) => $this->stageOf($id), $ids));
    }

    public function test_one_organisations_number_never_reaches_another_organisations_quotes(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $mine = $this->late('Sent');
        $theirs = $this->late('Sent', [], self::T2);

        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run());
        $this->assertSame('Expired', $this->stageOf($mine));
        $this->assertSame('Sent', $this->stageOf($theirs), 'T2 has saved nothing');

        $this->saveTerms(self::T2, ['quote_valid_days' => 90, 'payment_days' => null]);
        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run());
        $this->assertSame('Expired', $this->stageOf($theirs));
        $this->assertSame(self::T2, (int) $this->quoteStageEvents($theirs)[0]->sub_institute_id, 'and the event is T2\'s');
    }

    // ── the organisation's own clock ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_organisations_own_clock_decides_when_a_quote_is_past_its_date(): void
    {
        $this->setTimezone(self::T, 'Asia/Kolkata');
        $this->setTimezone(self::T2, 'America/Los_Angeles');
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $this->saveTerms(self::T2, ['quote_valid_days' => 15, 'payment_days' => null]);
        $india = $this->late('Sent', ['valid_till' => self::TODAY]);
        $america = $this->late('Sent', ['valid_till' => self::TODAY], self::T2);

        // 05:00 UTC on the 14th is 10:30 on the 14th in India and 21:00 on the 13th in Los Angeles: a quote valid till the 14th is valid in both
        $this->travelTo(CarbonImmutable::parse('2027-02-14 05:00:00', 'UTC'));
        $this->assertSame(['checked' => 0, 'expired' => 0], QuoteSweep::run());
        $this->assertSame(['Sent', 'Sent'], [$this->stageOf($india), $this->stageOf($america)]);

        // 19:00 UTC on the 14th is 00:30 on the 15th in India (its 14th is over) and still 11:00 on the 14th in Los Angeles
        $this->travelTo(CarbonImmutable::parse('2027-02-14 19:00:00', 'UTC'));
        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run());
        $this->assertSame('Expired', $this->stageOf($india), 'India has turned the 15th');
        $this->assertSame('Sent', $this->stageOf($america), 'Los Angeles is still on the 14th: the quote is valid till the end of it');

        // 08:00 UTC on the 15th is midnight on the 15th in Los Angeles: now its 14th is over too
        $this->travelTo(CarbonImmutable::parse('2027-02-15 07:59:00', 'UTC'));
        $this->assertSame(['checked' => 0, 'expired' => 0], QuoteSweep::run(), 'one minute before Los Angeles midnight');
        $this->travelTo(CarbonImmutable::parse('2027-02-15 08:00:00', 'UTC'));
        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run());
        $this->assertSame('Expired', $this->stageOf($america));
    }

    public function test_a_quote_valid_till_the_14th_is_expired_by_the_first_pass_after_midnight_on_the_organisations_clock(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $this->setTimezone(self::T, 'Asia/Kolkata');
        $id = $this->late('Sent', ['valid_till' => self::TODAY]);

        // 18:29 UTC is 23:59 in India on the 14th; 18:30 UTC is midnight, the start of the 15th
        $this->travelTo(CarbonImmutable::parse('2027-02-14 18:29:00', 'UTC'));
        $this->assertSame(['checked' => 0, 'expired' => 0], QuoteSweep::run());
        $this->travelTo(CarbonImmutable::parse('2027-02-14 18:30:00', 'UTC'));
        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run());
        $this->assertSame('Expired', $this->stageOf($id));
    }

    // ── the parts of a pass ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_limit_the_chosen_quotes_and_the_chosen_organisation_narrow_a_pass(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $this->saveTerms(self::T2, ['quote_valid_days' => 15, 'payment_days' => null]);
        $a = $this->late();
        $b = $this->late();
        $c = $this->late();
        $other = $this->late('Sent', [], self::T2);

        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run(500, [$c]), 'only the chosen quote');
        $this->assertSame(['Sent', 'Sent', 'Expired'], [$this->stageOf($a), $this->stageOf($b), $this->stageOf($c)]);

        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run(500, null, self::T2), 'only the chosen organisation');
        $this->assertSame('Expired', $this->stageOf($other));
        $this->assertSame(['Sent', 'Sent'], [$this->stageOf($a), $this->stageOf($b)]);

        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run(1), 'the limit: one quote in a pass');
        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run(1), 'the rest on the next pass');
        $this->assertSame(['checked' => 0, 'expired' => 0], QuoteSweep::run(1));
        $this->assertSame(['Expired', 'Expired'], [$this->stageOf($a), $this->stageOf($b)]);
        $this->assertSame(['checked' => 0, 'expired' => 0], QuoteSweep::run(500, []), 'an empty list of chosen quotes is none');
    }

    public function test_a_quote_the_automation_prepares_is_marked_expired_the_day_after_its_date_and_a_new_one_may_then_be_made(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $opportunity = DB::table('crm_opportunities')->find($this->opportunity);

        $made = QuoteBuilder::fromOpportunity($opportunity, self::T, $this->seller['id'], $this->seller['id']);
        $this->assertTrue($made['ok'], json_encode($made));
        $id = $made['quote_id'];
        $this->assertSame('2027-03-01', DB::table('crm_quotes')->where('id', $id)->value('valid_till'));
        $this->assertFalse(QuoteBuilder::fromOpportunity($opportunity, self::T, $this->seller['id'], $this->seller['id'])['ok'], 'a live quote stops a second one');

        $this->travelTo(CarbonImmutable::parse('2027-03-01 10:00:00', 'UTC'));
        QuoteSweep::run();
        $this->assertSame('Draft', $this->stageOf($id), 'valid till the 1st: still valid on the 1st');

        $this->travelTo(CarbonImmutable::parse('2027-03-02 10:00:00', 'UTC'));
        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run());
        $this->assertSame('Expired', $this->stageOf($id));
        $this->assertTrue(QuoteBuilder::fromOpportunity($opportunity, self::T, $this->seller['id'], $this->seller['id'])['ok'], 'an Expired quote is not live: a new one may be prepared');
    }

    // ── a quote that already led to a sales order ────────────────────────────────────────────────────────────────────────────────

    public function test_a_quote_that_already_led_to_a_sales_order_is_never_marked_expired(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $converted = ['Sent' => $this->late('Sent'), 'Draft' => $this->late('Draft'), 'Revised' => $this->late('Revised')];
        foreach ($converted as $quote) {
            $this->anOrderFromQuote($quote);
        }
        $both = $this->late('Sent');   // two orders, one of them deleted: the live one protects it
        $this->anOrderFromQuote($both, ['deleted_at' => '2027-02-01 09:00:00']);
        $this->anOrderFromQuote($both);
        $plain = $this->late('Sent');   // the control: no order at all, in the same pass

        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run(), 'only the quote with no order is looked at');
        $this->assertSame('Expired', $this->stageOf($plain));
        foreach ($converted as $was => $quote) {
            $this->assertSame($was, $this->stageOf($quote), "a {$was} quote with an order keeps its stage");
        }
        $this->assertSame('Sent', $this->stageOf($both), 'a live order is enough, whatever else it has');
        $this->assertSame([], $this->quoteHistory($both) + $this->quoteHistory($converted['Sent']), 'no history for what did not move');
        $this->assertSame([], $this->quoteStageEvents($both) + $this->quoteStageEvents($converted['Draft']), 'and no event');

        // a second pass still changes nothing
        $history = DB::table('crm_quote_status_history')->count();
        $events = DB::table('g2g_event')->where('type', 'crm.quote.stage_changed')->count();
        $this->assertSame(['checked' => 0, 'expired' => 0], QuoteSweep::run());
        $this->assertSame([$history, $events], [DB::table('crm_quote_status_history')->count(), DB::table('g2g_event')->where('type', 'crm.quote.stage_changed')->count()]);
        $this->assertSame('Sent', $this->stageOf($converted['Sent']));
    }

    public function test_an_order_that_is_deleted_protects_nothing(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $one = $this->late('Sent');
        $this->anOrderFromQuote($one, ['deleted_at' => '2027-02-01 09:00:00']);
        $two = $this->late('Draft');
        $this->anOrderFromQuote($two, ['deleted_at' => '2027-02-02 09:00:00']);
        $this->anOrderFromQuote($two, ['deleted_at' => '2027-02-03 09:00:00']);

        $this->assertSame(['checked' => 2, 'expired' => 2], QuoteSweep::run());
        $this->assertSame(['Expired', 'Expired'], [$this->stageOf($one), $this->stageOf($two)]);
    }

    public function test_an_order_of_another_organisation_with_the_same_quote_number_does_not_protect_it(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $quote = $this->late('Sent');
        $foreign = $this->anOrderFromQuote($quote, [], self::T2);   // an order of T2 that names this quote's number
        $this->assertSame([self::T2, $quote], [(int) DB::table('crm_sales_orders')->where('id', $foreign)->value('sub_institute_id'), (int) DB::table('crm_sales_orders')->where('id', $foreign)->value('quote_id')]);

        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run());
        $this->assertSame('Expired', $this->stageOf($quote), 'only an order of the same organisation counts');

        // and T's own order does protect T's quote, while T2's quotes are judged by T2's orders
        $mine = $this->late('Sent');
        $this->anOrderFromQuote($mine);
        $this->saveTerms(self::T2, ['quote_valid_days' => 15, 'payment_days' => null]);
        $theirs = $this->late('Sent', [], self::T2);
        $this->anOrderFromQuote($theirs, [], self::T2);
        $this->assertSame(['checked' => 0, 'expired' => 0], QuoteSweep::run());
        $this->assertSame(['Sent', 'Sent'], [$this->stageOf($mine), $this->stageOf($theirs)]);
    }

    public function test_a_quote_that_gets_its_order_between_the_read_and_the_move_is_left_alone(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $expire = new ReflectionMethod(QuoteSweep::class, 'expire');

        // the pass read it as a quote with no order; a person made the order a moment later
        $quote = $this->late('Sent');
        $read = (object) ['id' => $quote, 'sub_institute_id' => self::T, 'quote_stage' => 'Sent'];
        $this->anOrderFromQuote($quote);

        $this->assertFalse($expire->invoke(null, $read, self::TODAY));
        $this->assertSame('Sent', $this->stageOf($quote));
        $this->assertSame([], $this->quoteHistory($quote));
        $this->assertSame([], $this->quoteStageEvents($quote));
    }

    public function test_an_organisation_whose_only_quotes_past_their_date_have_orders_is_not_even_looked_up(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $converted = $this->late('Sent');
        $this->anOrderFromQuote($converted);

        $asked = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $result = QuoteSweep::run();
            $log = DB::getQueryLog();
            DB::disableQueryLog();
            $this->assertSame(['checked' => 0, 'expired' => 0], $result);

            return count(array_filter($log, fn (array $q) => str_contains($q['query'], 'g2g_ms_policy_version')));
        };

        $this->assertSame(0, $asked(), 'the discovery already leaves it out: its terms are never asked about');

        // the way of looking works: with a quote that has no order the organisation IS found and its terms are asked
        $plain = $this->late('Sent');
        DB::flushQueryLog();
        DB::enableQueryLog();
        QuoteSweep::run();
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertGreaterThan(0, count(array_filter($log, fn (array $q) => str_contains($q['query'], 'g2g_ms_policy_version'))));
        $this->assertSame('Expired', $this->stageOf($plain));
    }

    // ── the number the screen shows before anybody saves ─────────────────────────────────────────────────────────────────────────

    /** Build the quotes of one organisation under test: five that wait, and every kind that does not. T2 has two of its own that wait. */
    private function aMixOfQuotes(): void
    {
        // the five that wait: three plain, one whose only order is deleted, one whose only order belongs to another organisation
        foreach (['Draft', 'Sent', 'Revised'] as $stage) {
            $this->late($stage);
        }
        $this->anOrderFromQuote($this->late('Sent'), ['deleted_at' => '2027-02-01 09:00:00']);
        $this->anOrderFromQuote($this->late('Draft'), [], self::T2);

        // the ones that do not: converted, decided, Expired already, no stage, no date (none, zero, empty), still valid today and tomorrow, deleted
        $this->anOrderFromQuote($this->late('Sent'));
        foreach (['Accepted', 'Rejected', 'Expired'] as $stage) {
            $this->late($stage);
        }
        $this->aQuoteRow(['quote_stage' => null, 'valid_till' => self::YESTERDAY]);
        foreach ([null, '0000-00-00', ''] as $none) {
            $this->late('Sent', ['valid_till' => $none]);
        }
        $this->late('Sent', ['valid_till' => self::TODAY]);
        $this->late('Sent', ['valid_till' => '2027-02-15']);
        $this->late('Sent', ['deleted_at' => '2027-02-01 09:00:00']);

        // another organisation's own quotes, which wait for it
        $this->late('Sent', [], self::T2);
        $this->late('Draft', [], self::T2);
    }

    public function test_waiting_counts_exactly_the_quotes_the_next_pass_moves_and_the_pass_then_moves_that_many(): void
    {
        $this->forgetTerms(self::T);   // nothing saved: the screen asks BEFORE the organisation saves
        $this->aMixOfQuotes();

        $this->assertSame(5, QuoteSweep::waiting(self::T), 'three plain, one whose order is deleted, one whose order is another organisation\'s');
        $this->assertSame(2, QuoteSweep::waiting(self::T2), 'another organisation\'s count is its own');
        $this->assertSame(0, QuoteSweep::waiting(9999), 'an organisation with no quotes');
        $this->assertSame(0, DB::table('crm_quote_status_history')->count(), 'counting changes nothing');
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'crm.quote.stage_changed')->count());
        $this->assertSame(['checked' => 0, 'expired' => 0], QuoteSweep::run(), 'and nothing is saved, so a pass touches nothing');

        // the pass that follows the save moves exactly that many
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $this->assertSame(['checked' => 5, 'expired' => 5], QuoteSweep::run(500, null, self::T));
        $this->assertSame(0, QuoteSweep::waiting(self::T), 'nothing is left waiting');
        $this->assertSame(2, QuoteSweep::waiting(self::T2), 'T2 saved nothing: its quotes still wait');
        $this->assertSame(5, DB::table('crm_quote_status_history')->count());
    }

    public function test_waiting_is_counted_on_the_organisations_own_day_or_on_a_day_given(): void
    {
        $this->setTimezone(self::T, 'Asia/Kolkata');
        $this->setTimezone(self::T2, 'America/Los_Angeles');
        $this->late('Sent', ['valid_till' => self::TODAY]);
        $this->late('Sent', ['valid_till' => self::TODAY], self::T2);

        // 05:00 UTC on the 14th is 10:30 on the 14th in India and 21:00 on the 13th in Los Angeles: valid till the 14th is valid in both
        $this->travelTo(CarbonImmutable::parse('2027-02-14 05:00:00', 'UTC'));
        $this->assertSame([0, 0], [QuoteSweep::waiting(self::T), QuoteSweep::waiting(self::T2)]);

        // 19:00 UTC on the 14th is 00:30 on the 15th in India and 11:00 on the 14th in Los Angeles
        $this->travelTo(CarbonImmutable::parse('2027-02-14 19:00:00', 'UTC'));
        $this->assertSame([1, 0], [QuoteSweep::waiting(self::T), QuoteSweep::waiting(self::T2)]);

        // a day may be asked about
        $this->assertSame(1, QuoteSweep::waiting(self::T2, '2027-02-15'));
        $this->assertSame(0, QuoteSweep::waiting(self::T2, '2027-02-14'));
    }

    public function test_the_preview_says_how_many_quotes_the_first_pass_would_mark_before_anybody_saves(): void
    {
        $area = new SalesTermsArea();
        $this->forgetTerms(self::T);
        $this->aMixOfQuotes();
        $with = ['quote_valid_days' => 15, 'payment_days' => null];

        $this->assertSame(5, $area->preview(self::T, $with, ['as_of' => self::TODAY])['quotes_to_expire']);
        $this->assertSame(2, $area->preview(self::T2, $with, [])['quotes_to_expire'], 'another organisation\'s count is its own');

        // the organisation's own day is what counts, not the day the examples are about
        $this->assertSame(5, $area->preview(self::T, $with, ['as_of' => '2030-01-01'])['quotes_to_expire']);
        $this->assertSame(5, $area->preview(self::T, $with, ['as_of' => '2020-01-01'])['quotes_to_expire']);

        // no number of days for quotes in the terms being looked at: nothing would be marked, so nothing is counted
        $this->assertNull($area->preview(self::T, ['quote_valid_days' => null, 'payment_days' => 45], ['as_of' => self::TODAY])['quotes_to_expire']);
        $this->assertNull($area->preview(self::T, [], [])['quotes_to_expire']);
        $this->assertNull($area->preview(self::T, ['quote_valid_days' => 0, 'payment_days' => null], [])['quotes_to_expire'], 'a number that is not a number of days is none');

        // looking changes nothing
        $this->assertSame(0, DB::table('crm_quote_status_history')->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'crm.quote.stage_changed')->count());
        $this->assertSame(5, QuoteSweep::waiting(self::T));

        // the number is what the real pass then moves, and afterwards there is nothing left to mark
        $this->saveTerms(self::T, $with);
        $this->assertSame(['checked' => 5, 'expired' => 5], QuoteSweep::run(500, null, self::T));
        $this->assertSame(0, $area->preview(self::T, $with, [])['quotes_to_expire']);
    }

    public function test_the_preview_counts_with_the_same_conditions_the_pass_reads_its_quotes_with(): void
    {
        // every kind of quote that does not wait, one at a time against the one that does: the preview's number and the pass agree on each
        $area = new SalesTermsArea();
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $with = ['quote_valid_days' => 15, 'payment_days' => null];

        $waits = $this->late('Sent');
        $this->assertSame(1, $area->preview(self::T, $with, [])['quotes_to_expire']);
        $this->anOrderFromQuote($waits);
        $this->assertSame(0, $area->preview(self::T, $with, [])['quotes_to_expire'], 'a quote with an order stops being counted');
        $this->assertSame(['checked' => 0, 'expired' => 0], QuoteSweep::run(), 'and stops being moved');
        DB::table('crm_sales_orders')->where('quote_id', $waits)->update(['deleted_at' => '2027-02-02 09:00:00']);
        $this->assertSame(1, $area->preview(self::T, $with, [])['quotes_to_expire'], 'when its order is deleted it is counted again');
        $this->assertSame(['checked' => 1, 'expired' => 1], QuoteSweep::run(), 'and moved');
    }

    // ── the two places it is called from ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_organisation_automation_command_runs_it_in_its_sweeps_step_for_its_own_organisation_only(): void
    {
        if (! Schema::hasTable('school_setup')) {
            Schema::create('school_setup', function ($t) {
                $t->integer('id')->primary();
                $t->string('SchoolName')->nullable();
            });
        }
        DB::table('school_setup')->insert([['id' => self::T, 'SchoolName' => 'Org One'], ['id' => self::T2, 'SchoolName' => 'Org Two']]);
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $this->saveTerms(self::T2, ['quote_valid_days' => 15, 'payment_days' => null]);
        $mine = $this->late();
        $theirs = $this->late('Sent', [], self::T2);

        Artisan::call('crm:automation-tick', ['--tenant' => self::T, '--steps' => 'sweeps']);
        $output = Artisan::output();

        $this->assertStringContainsString('quote expiry check', $output);
        $this->assertStringContainsString('{"checked":1,"expired":1}', $output);
        $this->assertSame('Expired', $this->stageOf($mine));
        $this->assertSame('Sent', $this->stageOf($theirs), 'the command is one organisation\'s');
    }

    public function test_the_scheduler_pass_runs_it_for_every_organisation_and_reports_what_it_did(): void
    {
        $this->saveTerms(self::T, ['quote_valid_days' => 15, 'payment_days' => null]);
        $this->saveTerms(self::T2, ['quote_valid_days' => 30, 'payment_days' => null]);
        $mine = $this->late();
        $theirs = $this->late('Draft', [], self::T2);

        $summary = app(GtmScheduler::class)->tick();

        $this->assertSame(['checked' => 2, 'expired' => 2], $summary['quotes']);
        $this->assertSame('Expired', $this->stageOf($mine));
        $this->assertSame('Expired', $this->stageOf($theirs));
        $this->assertArrayHasKey('invoices', $summary, 'the overdue-invoice check is still part of the pass');
        $this->assertSame([], array_filter($summary['errors'], fn (string $error) => str_starts_with($error, 'quotes:')), 'the quote check did not fail');
    }
}
