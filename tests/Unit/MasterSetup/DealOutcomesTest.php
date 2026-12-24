<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\DealOutcomes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reader of Master Setup > Won and lost stages, with every boundary worked out by hand.
 *
 * The pure functions first (tidying, the 100-character limit, the way two stages are compared, the re-check of a stored payload), then the lookup of an organisation's two stages through the real
 * Resolver (a missing table, nothing saved, a saved pair, a version that starts later, a hand-edited row that is impossible, a stage that is no longer in the shared list, another organisation) and
 * what it keeps in memory, then the three ways the sites ask the database (the query builder for one organisation and for every organisation at once, and the registry's SQL text) and the bridge to
 * the GTM deal stages. How it reaches the pipeline is in WiringLedgerDealOutcomesTest and DealOutcomesPipelineSitesTest. The organisations: 10 (the one under test), 11 and 12 (others, whose stages
 * must never be read for 10).
 */
class DealOutcomesTest extends TestCase
{
    private const T = 10;

    private const T2 = 11;

    private const T3 = 12;

    /** A day long before any test run, so a version saved from it is in force whatever today is. */
    private const LONG_AGO = '2020-01-01';

    private PolicyStore $store;

    private DealOutcomes $outcomes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                return [];
            }
        };
        $this->store = new PolicyStore();
        $this->outcomes = new DealOutcomes(new Resolver($this->store, $facts), $this->store);
    }

    /** The policy table exists on every host that has Master Setup; the "no table" tests are the ones that do not call this. */
    private function table(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /** @param array<string, mixed> $payload */
    private function save(array $payload, string $from = self::LONG_AGO, int $tenant = self::T): void
    {
        $this->store->append($tenant, DealOutcomes::AREA, Scope::ORGANISATION, '', Version::SET, $payload, $from, min($from, self::LONG_AGO), null, 1);
        $this->outcomes->forget();
    }

    private function pair(string $won, string $lost): array
    {
        return ['won_stage' => $won, 'lost_stage' => $lost];
    }

    // ── the words nothing saved gives ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_defaults_are_the_two_words_the_code_has_always_used_and_say_so(): void
    {
        $this->assertSame(['won_stage' => 'Closed Won', 'lost_stage' => 'Closed Lost', 'source' => 'default'], DealOutcomes::defaults());
        $this->assertSame('Closed Won', DealOutcomes::DEFAULT_WON);
        $this->assertSame('Closed Lost', DealOutcomes::DEFAULT_LOST);
    }

    // ── the small checkers (pure) ───────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: ?string}> */
    public static function tidyCases(): array
    {
        return [
            'plain' => ['Closed Won', 'Closed Won'],
            'outer spaces' => ['  Deal Won  ', 'Deal Won'],
            'inner spaces are kept' => ['Deal   Won', 'Deal   Won'],
            'empty' => ['', ''],
            'only spaces' => ['   ', ''],
            'a number is its digits' => [7, '7'],
            'a float' => [2.5, '2.5'],
            'null is not text' => [null, null],
            'a list is not text' => [['a'], null],
            'a bool is not text' => [true, null],
            'broken utf-8' => ["Won\xC3\x28", null],
        ];
    }

    #[DataProvider('tidyCases')]
    public function test_a_stage_is_tidied_to_its_outer_spaces_and_only_text_is_a_stage(mixed $given, ?string $tidy): void
    {
        $this->assertSame($tidy, DealOutcomes::tidy($given));
    }

    public function test_a_stage_is_fine_up_to_a_hundred_characters_and_not_over_and_may_not_hold_a_control_character(): void
    {
        $this->assertNull(DealOutcomes::problem(str_repeat('a', 100)));
        $this->assertSame(DealOutcomes::TOO_LONG, DealOutcomes::problem(str_repeat('a', 101)));
        $this->assertNull(DealOutcomes::problem(str_repeat('é', 100)), 'characters are counted, not bytes');
        $this->assertSame(DealOutcomes::TOO_LONG, DealOutcomes::problem(str_repeat('é', 101)));
        $this->assertSame(DealOutcomes::BAD_CHARACTERS, DealOutcomes::problem("Won\x07"));
        $this->assertSame(DealOutcomes::BAD_CHARACTERS, DealOutcomes::problem("Won\nLost"));
        $this->assertNull(DealOutcomes::problem('Won/Lost - review (2) <b>'), 'a stage of the shared list may hold any ordinary character');
    }

    public function test_two_stages_are_the_same_stage_when_only_case_and_outer_spaces_differ(): void
    {
        $this->assertTrue(DealOutcomes::same('Closed Won', 'closed won'));
        $this->assertTrue(DealOutcomes::same('  Closed Won ', 'CLOSED WON'));
        $this->assertTrue(DealOutcomes::same('Réussi', 'RÉUSSI'), 'the way OpportunityRules::same has always compared them: with mb_strtolower');
        $this->assertFalse(DealOutcomes::same('Closed Won', 'Closed  Won'), 'inner spaces count');
        $this->assertFalse(DealOutcomes::same('Closed Won', 'Closed Lost'));
        $this->assertTrue(DealOutcomes::same(null, ''), 'no stage and an empty stage are the same nothing');
        $this->assertFalse(DealOutcomes::same(null, 'Closed Won'));
    }

    public function test_a_word_is_the_tidied_stage_the_default_for_nothing_and_null_for_a_value_nobody_could_have_chosen(): void
    {
        $this->assertSame('Deal Won', DealOutcomes::word(' Deal Won ', 'Closed Won'));
        $this->assertSame('Closed Won', DealOutcomes::word(null, 'Closed Won'), 'a missing box is the default');
        $this->assertSame('Closed Won', DealOutcomes::word('', 'Closed Won'), 'an empty box is the default');
        $this->assertSame('Closed Won', DealOutcomes::word('   ', 'Closed Won'));
        $this->assertNull(DealOutcomes::word(['x'], 'Closed Won'));
        $this->assertNull(DealOutcomes::word(str_repeat('a', 101), 'Closed Won'));
        $this->assertNull(DealOutcomes::word("a\x01", 'Closed Won'));
    }

    public function test_what_the_area_stores_passes_a_missing_stage_is_the_default_and_the_same_stage_twice_does_not(): void
    {
        $this->assertSame($this->pair('Deal Won', 'Dropped'), DealOutcomes::fromPayload($this->pair('Deal Won', 'Dropped')));
        $this->assertSame($this->pair('Closed Won', 'Closed Lost'), DealOutcomes::fromPayload([]), 'nothing says today\'s two words');
        $this->assertSame($this->pair('Deal Won', 'Closed Lost'), DealOutcomes::fromPayload(['won_stage' => 'Deal Won']), 'a missing lost stage is today\'s');
        $this->assertSame($this->pair('Closed Won', 'Dropped'), DealOutcomes::fromPayload(['won_stage' => null, 'lost_stage' => 'Dropped']));
        $this->assertSame($this->pair('Closed Won', 'Closed Lost'), DealOutcomes::fromPayload($this->pair('Closed Won', 'Closed Lost')), 'saving today\'s words is a policy');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function impossiblePayloads(): array
    {
        return [
            'an extra key' => [['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped', 'extra' => 1]],
            'a stage that is not text' => [['won_stage' => ['Deal Won'], 'lost_stage' => 'Dropped']],
            'a stage over a hundred characters' => [['won_stage' => 'Deal Won', 'lost_stage' => str_repeat('a', 101)]],
            'a control character' => [['won_stage' => "Deal\x07 Won", 'lost_stage' => 'Dropped']],
            'the same stage twice' => [['won_stage' => 'Deal Won', 'lost_stage' => 'Deal Won']],
            'the same stage twice, capitals apart' => [['won_stage' => 'Deal Won', 'lost_stage' => 'DEAL WON ']],
            'the lost stage is the default won' => [['lost_stage' => 'Closed Won']],
            'the won stage is the default lost' => [['won_stage' => 'closed lost']],
        ];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('impossiblePayloads')]
    public function test_a_payload_nobody_could_have_saved_is_not_a_policy(array $payload): void
    {
        $this->assertNull(DealOutcomes::fromPayload($payload));
    }

    public function test_a_sentence_or_a_preview_of_a_payload_that_is_not_a_policy_is_the_defaults_so_a_screen_can_always_be_drawn(): void
    {
        $this->assertSame($this->pair('Closed Won', 'Closed Lost'), DealOutcomes::resolved(['won_stage' => 'x', 'lost_stage' => 'x']));
        $this->assertSame($this->pair('Deal Won', 'Dropped'), DealOutcomes::resolved($this->pair('Deal Won', 'Dropped')));
    }

    // ── the lookup ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_policy_table_has_no_policy_and_nothing_fails(): void
    {
        $this->assertFalse(Schema::hasTable(PolicyStore::TABLE));

        $this->assertSame(DealOutcomes::defaults(), $this->outcomes->for(self::T));
        $this->assertSame('Closed Won', $this->outcomes->wonStage(self::T));
        $this->assertSame('Closed Lost', $this->outcomes->lostStage(self::T));
        $this->assertFalse($this->outcomes->isCustom(self::T));
        $this->assertSame([], $this->outcomes->customWords());
        $this->assertSame(['Closed Won', 'Closed Lost'], $this->outcomes->closedStages(self::T));
    }

    public function test_nothing_saved_is_the_defaults_and_says_so(): void
    {
        $this->table();

        $this->assertSame(['won_stage' => 'Closed Won', 'lost_stage' => 'Closed Lost', 'source' => 'default'], $this->outcomes->for(self::T));
        $this->assertFalse($this->outcomes->isCustom(self::T));
    }

    public function test_a_saved_pair_is_the_organisations_own_and_says_so(): void
    {
        $this->table();
        $this->save($this->pair('Deal Won', 'Dropped'));

        $this->assertSame(['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped', 'source' => 'organisation'], $this->outcomes->for(self::T));
        $this->assertSame('Deal Won', $this->outcomes->wonStage(self::T));
        $this->assertSame('Dropped', $this->outcomes->lostStage(self::T));
        $this->assertSame(['Deal Won', 'Dropped'], $this->outcomes->closedStages(self::T), 'won first, lost second');
        $this->assertTrue($this->outcomes->isCustom(self::T));
    }

    public function test_saving_today_s_two_words_is_a_policy_that_changes_nothing_and_is_not_custom(): void
    {
        $this->table();
        $this->save($this->pair('Closed Won', 'Closed Lost'));

        $this->assertSame('organisation', $this->outcomes->for(self::T)['source']);
        $this->assertFalse($this->outcomes->isCustom(self::T), 'its words are today\'s: every site behaves as it always did');
        $this->assertSame([], $this->outcomes->customWords());
    }

    public function test_only_one_of_the_two_may_be_changed(): void
    {
        $this->table();
        $this->save(['won_stage' => 'Signed']);

        $this->assertSame(['won_stage' => 'Signed', 'lost_stage' => 'Closed Lost', 'source' => 'organisation'], $this->outcomes->for(self::T));
        $this->assertTrue($this->outcomes->isCustom(self::T));
    }

    public function test_the_newest_version_in_force_wins_and_a_version_that_starts_later_waits_for_its_day(): void
    {
        $this->table();
        $this->save($this->pair('Deal Won', 'Dropped'));
        $this->save($this->pair('Signed', 'Walked away'), '2999-01-01');

        $this->assertSame('Deal Won', $this->outcomes->wonStage(self::T), 'the later version has not started');
        $this->assertSame('Signed', $this->outcomes->for(self::T, '2999-01-01')['won_stage'], 'on its day it is in force');
        $this->assertSame('Deal Won', $this->outcomes->for(self::T, '2998-12-31')['won_stage'], 'the day before it is not');

        $this->save($this->pair('Contract signed', 'Lost to rival'));
        $this->assertSame('Contract signed', $this->outcomes->wonStage(self::T), 'a newer version in force replaces an older one');
    }

    public function test_another_organisation_never_reads_this_ones_stages(): void
    {
        $this->table();
        $this->save($this->pair('Deal Won', 'Dropped'));

        $this->assertSame('Closed Won', $this->outcomes->wonStage(self::T2));
        $this->assertSame(['Closed Won', 'Closed Lost'], $this->outcomes->closedStages(self::T2));
        $this->assertFalse($this->outcomes->isCustom(self::T2));
        $this->assertTrue($this->outcomes->isWon(self::T, 'Deal Won'));
        $this->assertFalse($this->outcomes->isWon(self::T2, 'Deal Won'));
    }

    public function test_an_organisation_that_is_not_one_gets_the_defaults(): void
    {
        $this->table();

        $this->assertSame(DealOutcomes::defaults(), $this->outcomes->for(0));
        $this->assertSame(DealOutcomes::defaults(), $this->outcomes->for(-4));
    }

    public function test_a_stored_row_that_nobody_could_have_saved_is_ignored_for_both_stages(): void
    {
        $this->table();
        // hand-edited: the two stages are the same, so neither is a choice anybody made
        DB::table(PolicyStore::TABLE)->insert([
            'sub_institute_id' => self::T, 'area_key' => DealOutcomes::AREA, 'scope_type' => 'organisation', 'scope_id' => '', 'version_no' => 1, 'effective_from' => self::LONG_AGO,
            'state' => 'set', 'payload' => json_encode($this->pair('Same', 'same')), 'schema_version' => 1, 'created_at' => '2020-01-01 00:00:00',
        ]);

        $this->assertSame(DealOutcomes::defaults(), $this->outcomes->for(self::T));
        $this->assertFalse($this->outcomes->isCustom(self::T));
    }

    public function test_a_day_that_is_not_a_day_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->outcomes->for(self::T, '23/12/2026');
    }

    public function test_a_saved_stage_that_is_no_longer_in_the_shared_list_is_still_used_as_saved(): void
    {
        $this->table();
        $this->picklist(['Prospecting', 'Closed Won', 'Closed Lost'], inactive: ['Deal Won']);
        $this->save($this->pair('Deal Won', 'Closed Lost'));

        $this->assertSame('Deal Won', $this->outcomes->wonStage(self::T), 'the stage written on a deal is free text: a deal can sit in a stage the list has since dropped');
        $this->assertTrue($this->outcomes->isWon(self::T, 'Deal Won'));
    }

    // ── what it compares ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_won_lost_and_closed_compare_without_regard_to_case_and_outer_spaces_and_every_other_stage_is_open(): void
    {
        $this->table();
        $this->save($this->pair('Deal Won', 'Dropped'));

        $this->assertTrue($this->outcomes->isWon(self::T, ' deal won '));
        $this->assertFalse($this->outcomes->isWon(self::T, 'Dropped'));
        $this->assertTrue($this->outcomes->isLost(self::T, 'DROPPED'));
        $this->assertFalse($this->outcomes->isLost(self::T, 'Deal Won'));
        $this->assertTrue($this->outcomes->isClosed(self::T, 'Deal Won'));
        $this->assertTrue($this->outcomes->isClosed(self::T, 'dropped'));
        foreach (['Prospecting', 'Closed Won', 'Closed Lost', '', null] as $open) {
            $this->assertFalse($this->outcomes->isClosed(self::T, $open), 'with these words ' . var_export($open, true) . ' is open: the old words mean nothing now');
        }
    }

    public function test_with_nothing_saved_closed_won_and_closed_lost_are_the_closed_stages(): void
    {
        $this->table();

        $this->assertTrue($this->outcomes->isWon(self::T, 'Closed Won'));
        $this->assertTrue($this->outcomes->isWon(self::T, 'closed won'));
        $this->assertTrue($this->outcomes->isLost(self::T, 'Closed Lost'));
        $this->assertTrue($this->outcomes->isClosed(self::T, 'Closed Lost'));
        $this->assertFalse($this->outcomes->isClosed(self::T, 'Negotiation/Review'));
        $this->assertFalse($this->outcomes->isClosed(self::T, null));
    }

    // ── the shared list of stages ───────────────────────────────────────────────────────────────────────────────────────────────

    /** The shared stage list, as the board reads it. @param list<string> $active @param list<string> $inactive */
    private function picklist(array $active, array $inactive = []): void
    {
        (require base_path('database/migrations/2026_11_20_090600_create_crm_picklist_values_table.php'))->up();
        DB::table('crm_picklist_values')->where('module', 'opportunities')->where('field_key', 'sales_stage')->delete();
        foreach ($active as $i => $value) {
            DB::table('crm_picklist_values')->insert(['module' => 'opportunities', 'field_key' => 'sales_stage', 'value' => $value, 'label' => $value . ' label', 'sort_order' => $i + 1, 'is_default' => false, 'status' => true]);
        }
        foreach ($inactive as $i => $value) {
            DB::table('crm_picklist_values')->insert(['module' => 'opportunities', 'field_key' => 'sales_stage', 'value' => $value, 'label' => $value, 'sort_order' => 50 + $i, 'is_default' => false, 'status' => false]);
        }
    }

    public function test_the_stages_are_the_active_ones_of_the_shared_list_in_the_boards_order_with_their_words(): void
    {
        $this->picklist(['Qualification', 'Closed Won', 'Closed Lost'], inactive: ['Old stage']);

        $this->assertSame(
            [['value' => 'Qualification', 'label' => 'Qualification label'], ['value' => 'Closed Won', 'label' => 'Closed Won label'], ['value' => 'Closed Lost', 'label' => 'Closed Lost label']],
            DealOutcomes::stages(),
        );
        $this->assertSame(['Qualification', 'Closed Won', 'Closed Lost', 'Old stage'], array_column(DealOutcomes::stages(false), 'value'), 'every one when asked, the inactive after');
    }

    public function test_the_words_of_a_stage_come_from_the_list_and_a_stage_the_list_does_not_hold_is_its_own_words(): void
    {
        $this->picklist(['Closed Won'], inactive: ['Old stage']);

        $this->assertSame('Closed Won label', DealOutcomes::labelOf('Closed Won'));
        $this->assertSame('Old stage', DealOutcomes::labelOf('Old stage'), 'an inactive one still has its words');
        $this->assertSame('Not in the list', DealOutcomes::labelOf('Not in the list'));
    }

    public function test_a_host_without_the_shared_list_has_no_stages(): void
    {
        $this->assertSame([], DealOutcomes::stages());
        $this->assertSame('Anything', DealOutcomes::labelOf('Anything'));
    }

    // ── the open deals, asked of the database ───────────────────────────────────────────────────────────────────────────────────

    /** A cut-down opportunity table and four rows for each of three organisations, one in each of: no stage, the old words, the new words and another stage. */
    private function deals(): void
    {
        Schema::create('crm_opportunities', function ($table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('sales_stage', 100)->nullable();
        });
        $rows = [];
        foreach ([self::T, self::T2, self::T3] as $tenant) {
            foreach ([null, 'Closed Won', 'Closed Lost', 'Deal Won', 'Dropped', 'Negotiation/Review'] as $stage) {
                $rows[] = ['sub_institute_id' => $tenant, 'sales_stage' => $stage];
            }
        }
        DB::table('crm_opportunities')->insert($rows);
    }

    /** @return list<string> the stages ('-' for none) of the open deals of the organisations, as "tenant:stage", in id order */
    private function open(?int $tenant): array
    {
        $query = DB::table('crm_opportunities');
        if ($tenant !== null) {
            $query->where('sub_institute_id', $tenant);   // the site restricts to the organisation itself; the reader only says which stages are closed
        }
        $this->outcomes->whereOpen($query, $tenant);

        return $query->orderBy('id')->get(['sub_institute_id', 'sales_stage'])->map(fn ($r) => $r->sub_institute_id . ':' . ($r->sales_stage ?? '-'))->all();
    }

    public function test_the_open_deals_of_an_organisation_that_chose_nothing_are_those_not_in_the_old_two_stages(): void
    {
        $this->table();
        $this->deals();

        $this->assertSame(['10:-', '10:Deal Won', '10:Dropped', '10:Negotiation/Review'], $this->open(self::T));
    }

    public function test_the_open_deals_of_an_organisation_that_chose_its_own_are_those_not_in_its_two(): void
    {
        $this->table();
        $this->deals();
        $this->save($this->pair('Deal Won', 'Dropped'));

        $this->assertSame(['10:-', '10:Closed Won', '10:Closed Lost', '10:Negotiation/Review'], $this->open(self::T), 'the old words mean nothing to it now');
        $this->assertSame(['11:-', '11:Deal Won', '11:Dropped', '11:Negotiation/Review'], $this->open(self::T2), 'another organisation is not touched');
    }

    public function test_a_pass_over_every_organisation_judges_each_deal_by_the_words_of_its_own_organisation(): void
    {
        $this->table();
        $this->deals();
        $this->save($this->pair('Deal Won', 'Dropped'));
        $this->save($this->pair('Closed Won', 'Dropped'), tenant: self::T3);

        $this->assertSame([
            '10:-', '10:Closed Won', '10:Closed Lost', '10:Negotiation/Review',
            '11:-', '11:Deal Won', '11:Dropped', '11:Negotiation/Review',
            '12:-', '12:Closed Lost', '12:Deal Won', '12:Negotiation/Review',
        ], $this->open(null));
    }

    public function test_a_pass_over_every_organisation_is_the_old_query_while_nobody_has_chosen(): void
    {
        $this->table();
        $this->deals();
        $this->save($this->pair('Closed Won', 'Closed Lost'));   // saved, but today's words

        $query = DB::table('crm_opportunities');
        $this->outcomes->whereOpen($query, null);
        $old = DB::table('crm_opportunities')->where(fn ($q) => $q->whereNull('sales_stage')->orWhereNotIn('sales_stage', ['Closed Won', 'Closed Lost']));

        $this->assertSame($old->toSql(), $query->toSql());
        $this->assertSame($old->getBindings(), $query->getBindings());
    }

    public function test_the_registrys_sql_is_its_own_text_for_everybody_who_follows_the_old_words(): void
    {
        $this->table();
        $config = "sales_stage IS NULL OR sales_stage NOT IN ('Closed Won', 'Closed Lost')";

        $this->assertSame($config, $this->outcomes->openSql($config, self::T));
        $this->assertSame($config, $this->outcomes->openSql($config, null));
        $this->assertSame($config, $this->outcomes->taskLinkOpenSql('opportunity', ['open' => $config, 'table' => 'crm_opportunities'], self::T));
    }

    public function test_the_registrys_sql_for_an_organisation_that_chose_its_own_lists_its_two_stages_quoted(): void
    {
        $this->table();
        $this->save($this->pair("Won it's ours", 'Dropped'));
        $config = "sales_stage IS NULL OR sales_stage NOT IN ('Closed Won', 'Closed Lost')";

        $this->assertSame("sales_stage IS NULL OR sales_stage NOT IN ('Won it''s ours', 'Dropped')", $this->outcomes->openSql($config, self::T));
        $this->assertSame($config, $this->outcomes->openSql($config, self::T2), 'another organisation keeps the registry\'s text');
    }

    public function test_the_registrys_sql_for_every_organisation_judges_each_row_by_its_own_organisations_words_and_runs(): void
    {
        $this->table();
        $this->deals();
        $this->save($this->pair('Deal Won', 'Dropped'));
        $config = "sales_stage IS NULL OR sales_stage NOT IN ('Closed Won', 'Closed Lost')";

        $sql = $this->outcomes->openSql($config, null);
        $this->assertSame(
            '((crm_opportunities.sub_institute_id NOT IN (10) AND (' . $config . ')) OR (crm_opportunities.sub_institute_id = 10 AND (sales_stage IS NULL OR sales_stage NOT IN (\'Deal Won\', \'Dropped\'))))',
            $sql,
        );

        $open = DB::table('crm_opportunities')->whereRaw($sql)->orderBy('id')->get(['sub_institute_id', 'sales_stage'])->map(fn ($r) => $r->sub_institute_id . ':' . ($r->sales_stage ?? '-'))->all();
        $this->assertSame([
            '10:-', '10:Closed Won', '10:Closed Lost', '10:Negotiation/Review',
            '11:-', '11:Deal Won', '11:Dropped', '11:Negotiation/Review',
            '12:-', '12:Deal Won', '12:Dropped', '12:Negotiation/Review',
        ], $open);
    }

    public function test_only_the_opportunity_record_type_of_the_registry_is_changed_and_every_other_keeps_its_text(): void
    {
        $this->table();
        $this->save($this->pair('Deal Won', 'Dropped'));

        $this->assertSame("quote_stage IS NULL OR quote_stage NOT IN ('Accepted')", $this->outcomes->taskLinkOpenSql('quote', ['open' => "quote_stage IS NULL OR quote_stage NOT IN ('Accepted')", 'table' => 'crm_quotes'], self::T));
        $this->assertSame('1 = 1', $this->outcomes->taskLinkOpenSql('organization', ['open' => '1 = 1'], self::T));
        $this->assertSame('', $this->outcomes->taskLinkOpenSql('opportunity', [], self::T), 'a type with no rule has none');
    }

    public function test_the_organisations_that_follow_words_of_their_own_are_listed_with_the_words(): void
    {
        $this->table();
        $this->save($this->pair('Deal Won', 'Dropped'));
        $this->save($this->pair('Closed Won', 'Closed Lost'), tenant: self::T2);   // saved, today's words: not listed
        $this->save(['lost_stage' => 'Walked away'], tenant: self::T3);

        $this->assertSame([self::T => ['Deal Won', 'Dropped'], self::T3 => ['Closed Won', 'Walked away']], $this->outcomes->customWords());
    }

    // ── the bridge to the GTM deal stages ───────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: ?string, 1: string}> a CRM stage and the GTM stage it has always been */
    public static function oldBridge(): array
    {
        return [
            'won' => ['Closed Won', 'won'], 'lost' => ['Closed Lost', 'lost'], 'negotiation' => ['Negotiation/Review', 'negotiation'], 'quotation' => ['Proposal/Quotation', 'proposal'],
            'price quote' => ['Proposal/Price Quote', 'proposal'], 'qualification' => ['Qualification', 'qualification'], 'prospecting' => ['Prospecting', 'discovery'],
            'needs analysis' => ['Needs Analysis', 'discovery'], 'no stage' => [null, 'discovery'], 'capitals' => ['CLOSED WON', 'won'], 'outer spaces' => [' closed lost ', 'lost'],
        ];
    }

    #[DataProvider('oldBridge')]
    public function test_nothing_saved_every_crm_stage_goes_to_the_gtm_stage_it_always_did(?string $crm, string $gtm): void
    {
        $this->table();

        $this->assertSame($gtm, $this->outcomes->gtmStageOf(self::T, $crm));
        $this->assertSame($gtm, \App\Domain\Crm\Sales\OpportunityGtmSyncBridge::mapSalesStageToGtmStage($crm));
        $this->assertSame($gtm, \App\Domain\Crm\Sales\OpportunityGtmSyncBridge::mapSalesStageToGtmStage($crm, self::T, $this->outcomes));
    }

    public function test_the_organisations_won_stage_is_the_gtm_won_and_its_lost_stage_the_gtm_lost_and_every_other_stage_goes_as_it_always_did(): void
    {
        $this->table();
        $this->save($this->pair('Signed', 'Dropped'));

        $this->assertSame('won', $this->outcomes->gtmStageOf(self::T, 'Signed'), 'a word with no "won" in it');
        $this->assertSame('lost', $this->outcomes->gtmStageOf(self::T, 'dropped'));
        // the shared list still holds `Closed Won` and `Closed Lost` for everybody: for an organisation that chose its own stages they are ordinary stages, never won or lost in the GTM deals either
        $this->assertSame('discovery', $this->outcomes->gtmStageOf(self::T, 'Closed Won'), 'the part "won" of a name no longer makes a win once the organisation chose its own stages');
        $this->assertSame('discovery', $this->outcomes->gtmStageOf(self::T, 'Closed Lost'));
        $this->assertSame('negotiation', $this->outcomes->gtmStageOf(self::T, 'Won - Negotiation'), 'what is left of the name is translated as always');
        $this->assertSame('won', $this->outcomes->gtmStageOf(self::T2, 'Closed Won'), 'another organisation that chose nothing: the parts of a word count exactly as they always did');
        $this->assertSame('won', $this->outcomes->gtmStageOf(self::T2, 'Not won'), 'and so does a name that only has "won" in it (it was always read as a win)');
        $this->assertSame('negotiation', $this->outcomes->gtmStageOf(self::T, 'Negotiation/Review'));
        $this->assertSame('proposal', $this->outcomes->gtmStageOf(self::T, 'Proposal/Quotation'));
        $this->assertSame('discovery', $this->outcomes->gtmStageOf(self::T, 'Prospecting'));
        $this->assertSame('discovery', $this->outcomes->gtmStageOf(self::T, null));
    }

    public function test_a_lost_stage_that_has_won_in_its_words_is_still_lost(): void
    {
        $this->table();
        $this->save($this->pair('Signed', 'Not won'));

        $this->assertSame('lost', $this->outcomes->gtmStageOf(self::T, 'Not won'), 'its own words are asked before the parts of a word, so the part "won" does not make it a win');
        $this->assertSame('won', $this->outcomes->gtmStageOf(self::T, 'Signed'));
    }

    /** @return array<string, array{0: string, 1: string}> a GTM stage and the CRM stage it has always been */
    public static function backBridge(): array
    {
        return [
            'negotiation' => ['negotiation', 'Negotiation/Review'], 'proposal' => ['proposal', 'Proposal/Price Quote'], 'qualification' => ['qualification', 'Qualification'],
            'discovery' => ['discovery', 'Needs Analysis'], 'something else' => ['anything', 'Needs Analysis'],
        ];
    }

    #[DataProvider('backBridge')]
    public function test_every_gtm_stage_but_won_and_lost_goes_to_the_crm_stage_it_always_did_with_or_without_stages_of_its_own(string $gtm, string $crm): void
    {
        $this->table();
        $this->assertSame($crm, $this->outcomes->crmStageOf(self::T, $gtm));

        $this->save($this->pair('Signed', 'Dropped'));
        $this->assertSame($crm, $this->outcomes->crmStageOf(self::T, $gtm));
        $this->assertSame($crm, \App\Domain\Crm\Sales\OpportunityGtmSyncBridge::mapGtmStageToSalesStage($gtm));
    }

    public function test_won_and_lost_go_back_to_the_organisations_own_stages_and_to_the_old_words_when_it_chose_none(): void
    {
        $this->table();
        $this->assertSame('Closed Won', $this->outcomes->crmStageOf(self::T, 'won'));
        $this->assertSame('Closed Lost', $this->outcomes->crmStageOf(self::T, 'lost'));
        $this->assertSame('Closed Won', \App\Domain\Crm\Sales\OpportunityGtmSyncBridge::mapGtmStageToSalesStage('won'), 'with no organisation, the old words');

        $this->save($this->pair('Signed', 'Dropped'));
        $this->assertSame('Signed', $this->outcomes->crmStageOf(self::T, 'won'));
        $this->assertSame('Dropped', $this->outcomes->crmStageOf(self::T, 'lost'));
        $this->assertSame('Signed', \App\Domain\Crm\Sales\OpportunityGtmSyncBridge::mapGtmStageToSalesStage('won', self::T, $this->outcomes));
        $this->assertSame('Closed Won', $this->outcomes->crmStageOf(self::T2, 'won'), 'another organisation');
    }

    public function test_won_and_lost_survive_the_round_trip_for_every_choice(): void
    {
        $this->table();
        foreach ([['Closed Won', 'Closed Lost'], ['Signed', 'Dropped'], ['Deal Won', 'Walked away'], ['Not won', 'Not lost']] as [$won, $lost]) {
            $this->save($this->pair($won, $lost));

            $this->assertSame('won', $this->outcomes->gtmStageOf(self::T, $this->outcomes->crmStageOf(self::T, 'won')), "{$won} -> won -> {$won}");
            $this->assertSame('lost', $this->outcomes->gtmStageOf(self::T, $this->outcomes->crmStageOf(self::T, 'lost')), "{$lost} -> lost -> {$lost}");
        }
    }

    // ── what it remembers ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_lookup_is_made_for_an_organisation_however_many_times_it_is_asked(): void
    {
        $this->table();
        $this->save($this->pair('Deal Won', 'Dropped'));

        $statements = 0;
        DB::listen(function () use (&$statements): void {
            $statements++;
        });

        $this->outcomes->wonStage(self::T);
        $first = $statements;
        for ($i = 0; $i < 25; $i++) {
            $this->outcomes->isClosed(self::T, 'Deal Won');
            $this->outcomes->lostStage(self::T);
        }

        $this->assertGreaterThan(0, $first);
        $this->assertSame($first, $statements, 'a page of rows asks the policy once');
    }

    public function test_an_organisation_that_never_saved_costs_one_small_question_and_no_clock(): void
    {
        $this->table();

        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $this->outcomes->wonStage(self::T);
        $this->outcomes->lostStage(self::T);
        $this->outcomes->closedStages(self::T);

        $this->assertCount(1, $statements, 'one question to the policy table, and none to the organisation\'s settings for its clock');
        $this->assertStringContainsString(PolicyStore::TABLE, $statements[0]);
    }

    public function test_forget_makes_the_next_question_go_back_to_the_policy(): void
    {
        $this->table();
        $this->assertSame('Closed Won', $this->outcomes->wonStage(self::T));

        $this->store->append(self::T, DealOutcomes::AREA, Scope::ORGANISATION, '', Version::SET, $this->pair('Deal Won', 'Dropped'), self::LONG_AGO, self::LONG_AGO, null, 1);
        $this->assertSame('Closed Won', $this->outcomes->wonStage(self::T), 'the object remembers what it was told');

        $this->outcomes->forget();
        $this->assertSame('Deal Won', $this->outcomes->wonStage(self::T));
    }

    public function test_a_new_object_is_never_stale_because_the_container_makes_a_fresh_one_each_time(): void
    {
        $this->table();
        $this->assertSame('Closed Won', app(DealOutcomes::class)->wonStage(self::T));

        $this->store->append(self::T, DealOutcomes::AREA, Scope::ORGANISATION, '', Version::SET, $this->pair('Deal Won', 'Dropped'), self::LONG_AGO, self::LONG_AGO, null, 1);

        $this->assertNotSame(app(DealOutcomes::class), app(DealOutcomes::class));
        $this->assertSame('Deal Won', app(DealOutcomes::class)->wonStage(self::T));
    }
}
