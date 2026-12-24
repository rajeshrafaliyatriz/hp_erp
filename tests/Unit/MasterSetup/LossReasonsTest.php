<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Crm\Sales\OpportunityRules;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\LossReasons;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reader of Master Setup > Loss reasons, with every boundary worked out by hand.
 *
 * The pure functions first (tidying, the 60-character limit, the yes / no, the slug and the code the server makes, the re-check of a stored payload), then the lookup of an organisation's
 * list through the real Resolver (a missing table, nothing saved, a saved list, an empty list, a switch only, a version that starts later, a hand-edited row that is impossible, another
 * organisation) and what it keeps in memory. How it reaches the pipeline is in WiringLedgerLossReasonsTest and LossReasonsPipelineTest. The organisations: 10 (the one under test) and 11
 * (another one, whose list must never be read for 10).
 */
class LossReasonsTest extends TestCase
{
    private const T = 10;

    private const T2 = 11;

    /** A day long before any test run, so a version saved from it is in force whatever today is. */
    private const LONG_AGO = '2020-01-01';

    /** The seven the installation ships, as the reader gives them. */
    private const STANDARD = [
        ['code' => 'price', 'label' => 'Price too high'],
        ['code' => 'no_budget', 'label' => 'No budget'],
        ['code' => 'no_decision', 'label' => 'No decision made'],
        ['code' => 'competitor', 'label' => 'Chose a competitor'],
        ['code' => 'timing', 'label' => 'Timing was wrong'],
        ['code' => 'no_response', 'label' => 'Stopped responding'],
        ['code' => 'other', 'label' => 'Other'],
    ];

    private PolicyStore $store;

    private LossReasons $reasons;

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
        $this->reasons = new LossReasons(new Resolver($this->store, $facts), $this->store);
    }

    /** The policy table exists on every host that has Master Setup; the "no table" tests are the ones that do not call this. */
    private function table(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /** @param array<string, mixed> $payload */
    private function save(array $payload, string $from = self::LONG_AGO, int $tenant = self::T): void
    {
        $this->store->append($tenant, LossReasons::AREA, Scope::ORGANISATION, '', Version::SET, $payload, $from, min($from, self::LONG_AGO), null, 1);
        $this->reasons->forget();
    }

    /** @return array<string, mixed> a payload the area could have stored */
    private function own(array $over = []): array
    {
        return array_replace(['reasons' => [['code' => 'budget', 'label' => 'Budget'], ['code' => 'price', 'label' => 'Too dear']], 'required' => false], $over);
    }

    // ── what applies when nothing is saved (the config, read now) ────────────────────────────────────────────────────────────────

    public function test_the_standard_seven_are_the_configs_in_the_configs_order(): void
    {
        $this->assertSame(self::STANDARD, LossReasons::standard());
        $this->assertSame(['reasons' => self::STANDARD, 'required' => false, 'source' => 'default'], LossReasons::defaults());
    }

    public function test_the_defaults_follow_the_config_at_the_moment_they_are_asked(): void
    {
        config(['crm_sales.loss_reasons' => ['price' => 'Too dear', 'timing' => 'Not this year'], 'crm_sales.loss_reason_required' => true]);

        $this->assertSame([['code' => 'price', 'label' => 'Too dear'], ['code' => 'timing', 'label' => 'Not this year']], LossReasons::standard());
        $this->assertSame(['reasons' => LossReasons::standard(), 'required' => true, 'source' => 'default'], LossReasons::defaults());

        config(['crm_sales.loss_reasons' => []]);
        $this->assertSame([], LossReasons::standard(), 'an empty config is an empty list: the reader invents nothing');
    }

    public function test_the_config_is_parsed_in_one_place_so_a_code_it_would_not_keep_is_not_a_standard_one(): void
    {
        config(['crm_sales.loss_reasons' => ['ok' => 'Fine', '' => 'No code', str_repeat('x', 31) => 'Too long a code', 7 => 'A number']]);

        $this->assertSame([['code' => 'ok', 'label' => 'Fine']], LossReasons::standard());
        $this->assertSame(OpportunityRules::lossReasons(), array_column(LossReasons::standard(), 'label', 'code'));
    }

    // ── tidy, problem, flag ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: ?string}> */
    public static function tidyCases(): array
    {
        return [
            'as it is' => ['Price too high', 'Price too high'],
            'outer spaces' => ['   Price too high  ', 'Price too high'],
            'a run of spaces' => ['Price   too     high', 'Price too high'],
            'a tab and a line break' => ["Price\ttoo\nhigh", 'Price too high'],
            'a no-break space' => ["Price\u{00A0}too high", 'Price too high'],
            'only spaces' => ['    ', ''],
            'empty' => ['', ''],
            'a number is read as its digits' => [2024, '2024'],
            'Gujarati stays' => ['કિંમત વધારે', 'કિંમત વધારે'],
            'null is not text' => [null, null],
            'a list is not text' => [['x'], null],
            'true is not text' => [true, null],
            'bytes that are not UTF-8' => ["bad \xB1 bytes", null],
        ];
    }

    #[DataProvider('tidyCases')]
    public function test_words_are_tidied_the_way_a_person_would_read_them(mixed $given, ?string $tidy): void
    {
        $this->assertSame($tidy, LossReasons::tidy($given));
    }

    public function test_words_are_fine_up_to_sixty_characters_and_not_over_and_may_not_hold_a_bracket_or_a_control_character(): void
    {
        $this->assertNull(LossReasons::problem(str_repeat('a', 60)));
        $this->assertNull(LossReasons::problem(str_repeat('ક', 60)), 'characters, not bytes');
        $this->assertSame('long', LossReasons::problem(str_repeat('a', 61)));
        $this->assertSame('long', LossReasons::problem(str_repeat('ક', 61)));
        $this->assertSame('characters', LossReasons::problem('Price < budget'));
        $this->assertSame('characters', LossReasons::problem('<b>Price</b>'));
        $this->assertSame('characters', LossReasons::problem('Price > budget'));
        $this->assertSame('characters', LossReasons::problem("Price\x07high"));
        $this->assertNull(LossReasons::problem('R&D, "price" & (cost) - 50% / year'));
    }

    /** @return array<string, array{0: mixed, 1: ?bool}> */
    public static function flagCases(): array
    {
        return [
            'true' => [true, true], 'false' => [false, false], '1' => [1, true], '0' => [0, false], '"1"' => ['1', true], '"0"' => ['0', false],
            '"true"' => ['true', true], '" No "' => [' No ', false], '"yes"' => ['yes', true], '"off"' => ['off', false], '"ON"' => ['ON', true],
            '2' => [2, null], '-1' => [-1, null], 'a word' => ['maybe', null], 'a list' => [[true], null], '1.0' => [1.0, null], 'null' => [null, null],
        ];
    }

    #[DataProvider('flagCases')]
    public function test_a_yes_or_no_is_read_from_what_a_client_sends(mixed $given, ?bool $flag): void
    {
        $this->assertSame($flag, LossReasons::flag($given));
    }

    // ── the code the server makes ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string}> words => slug */
    public static function slugs(): array
    {
        return [
            'lower case, underscores' => ['Price too high', 'price_too_high'],
            'capitals do not count' => ['PRICE Too HIGH', 'price_too_high'],
            'punctuation is one underscore' => ['No budget (this year)!', 'no_budget_this_year'],
            'a run of punctuation' => ['Lost -- to -- a competitor', 'lost_to_a_competitor'],
            'underscores at the ends go' => ['--Price--', 'price'],
            'accents are folded' => ['Café résumé', 'cafe_resume'],
            'more accents' => ['Zażółć gęślą jaźń', 'zazolc_gesla_jazn'],
            'digits are kept' => ['2024 budget freeze', '2024_budget_freeze'],
            'an ampersand' => ['R&D budget', 'r_d_budget'],
            'only digits' => ['123', '123'],
            'only punctuation' => ['???', ''],
            'an emoji alone' => ['😀', ''],
            'Gujarati has no a-to-z form' => ['કિંમત વધારે', ''],
        ];
    }

    #[DataProvider('slugs')]
    public function test_a_slug_is_lower_case_letters_digits_and_underscores(string $words, string $slug): void
    {
        $this->assertSame($slug, LossReasons::slug($words));
    }

    public function test_a_slug_is_cut_at_thirty_characters_and_never_ends_in_an_underscore(): void
    {
        $this->assertSame('a_very_long_reason_label_that', LossReasons::slug('A very long reason label that goes on and on forever'), 'cut at 30, then the underscore at the cut goes');
        $this->assertSame(30, strlen(LossReasons::slug(str_repeat('abcdefghij', 6))));
        $this->assertSame('abcdefghijklmnopqrstuvwxyz_abc', LossReasons::slug('abcdefghijklmnopqrstuvwxyz abc def'), 'exactly 30 characters is kept');
    }

    public function test_a_new_reason_gets_its_slug_as_its_code(): void
    {
        $this->assertSame('price_too_high', LossReasons::codeFor('Price too high', []));
        $this->assertSame('price_too_high', LossReasons::codeFor('  PRICE  too   high ', ['no_budget', 'other']));
    }

    public function test_a_clash_gets_a_short_numeric_suffix_and_the_next_clash_the_next_number(): void
    {
        $this->assertSame('price_2', LossReasons::codeFor('Price', ['price']));
        $this->assertSame('price_3', LossReasons::codeFor('Price', ['price', 'price_2']));
        $this->assertSame('price_2', LossReasons::codeFor('Price', ['price', 'price_3']), 'the first free number');
        $this->assertSame('price_11', LossReasons::codeFor('Price', array_merge(['price'], array_map(fn (int $n) => 'price_' . $n, range(2, 10)))));
    }

    public function test_a_suffix_never_pushes_a_code_over_thirty_characters(): void
    {
        $long = 'a_very_long_reason_label_that';   // 29 characters
        $this->assertSame(29, strlen($long));
        $this->assertSame('a_very_long_reason_label_tha_2', LossReasons::codeFor('A very long reason label that goes on', [$long]), 'the words give way to the suffix: 28 + 2 = 30');

        $full = str_repeat('a', 30);
        $code = LossReasons::codeFor($full, [$full]);
        $this->assertSame(str_repeat('a', 28) . '_2', $code);
        $this->assertSame(30, strlen($code));
        $this->assertSame(str_repeat('a', 27) . '_10', LossReasons::codeFor($full, array_merge([$full, str_repeat('a', 28) . '_2'], array_map(fn (int $n) => str_repeat('a', 29 - strlen((string) $n)) . '_' . $n, range(3, 9)))));
    }

    public function test_a_code_is_never_a_bare_number(): void
    {
        $this->assertSame('reason_123', LossReasons::codeFor('123', []));
        $this->assertSame('reason_2024', LossReasons::codeFor('2024', []));
        $this->assertSame('2024_budget', LossReasons::codeFor('2024 budget', []), 'digits with letters are fine');
        $this->assertSame('reason_123_2', LossReasons::codeFor('123', ['reason_123']));
    }

    public function test_words_in_a_script_with_no_a_to_z_form_get_the_plain_code_reason_and_then_reason_2(): void
    {
        $this->assertSame('reason', LossReasons::codeFor('કિંમત વધારે', []));
        $this->assertSame('reason_2', LossReasons::codeFor('બજેટ નથી', ['reason']));
        $this->assertSame('reason_3', LossReasons::codeFor('日本語の理由', ['reason', 'reason_2']));
    }

    public function test_words_with_no_letter_and_no_digit_cannot_be_named_by_anything(): void
    {
        $this->assertNull(LossReasons::codeFor('???', []));
        $this->assertNull(LossReasons::codeFor('-- ... --', []));
        $this->assertNull(LossReasons::codeFor('😀', []));
        $this->assertNull(LossReasons::codeFor('', []));
    }

    // ── a stored payload is checked once more ────────────────────────────────────────────────────────────────────────────────────

    public function test_what_the_area_stores_passes_and_an_empty_list_passes_too(): void
    {
        $this->assertSame(['reasons' => [['code' => 'budget', 'label' => 'Budget'], ['code' => 'price', 'label' => 'Too dear']], 'required' => false], LossReasons::fromPayload($this->own()));
        $this->assertSame(['reasons' => [], 'required' => true], LossReasons::fromPayload(['reasons' => [], 'required' => true]));
        $this->assertSame(['reasons' => [], 'required' => false], LossReasons::fromPayload([]), 'nothing at all: an empty list and no switch');
        $this->assertSame(['reasons' => [], 'required' => true], LossReasons::fromPayload(['required' => true]), 'a missing list is an empty list');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function impossible(): array
    {
        $ok = ['code' => 'a', 'label' => 'A'];
        $twentyOne = array_map(fn (int $n) => ['code' => 'c' . $n, 'label' => 'Reason number ' . $n], range(1, 21));

        return [
            'an extra key' => [['reasons' => [$ok], 'required' => false, 'levels' => 3]],
            'a switch that is not a yes or no' => [['reasons' => [$ok], 'required' => 'yes']],
            'a switch that is a number' => [['reasons' => [$ok], 'required' => 1]],
            'reasons that are not a list' => [['reasons' => ['a' => $ok], 'required' => false]],
            'reasons that are text' => [['reasons' => 'price', 'required' => false]],
            'twenty-one reasons' => [['reasons' => $twentyOne, 'required' => false]],
            'a reason that is text' => [['reasons' => ['price'], 'required' => false]],
            'a reason with an extra key' => [['reasons' => [$ok + ['colour' => 'red']], 'required' => false]],
            'a reason with no code' => [['reasons' => [['label' => 'Price']], 'required' => false]],
            'a reason with an empty code' => [['reasons' => [['code' => '', 'label' => 'Price']], 'required' => false]],
            'a code that is a number' => [['reasons' => [['code' => 7, 'label' => 'Price']], 'required' => false]],
            'a code over thirty characters' => [['reasons' => [['code' => str_repeat('c', 31), 'label' => 'Price']], 'required' => false]],
            'a code with spaces round it' => [['reasons' => [['code' => ' price ', 'label' => 'Price']], 'required' => false]],
            'a reason with no words' => [['reasons' => [['code' => 'a']], 'required' => false]],
            'empty words' => [['reasons' => [['code' => 'a', 'label' => '']], 'required' => false]],
            'words that are not tidy' => [['reasons' => [['code' => 'a', 'label' => ' Price  too high ']], 'required' => false]],
            'words over sixty characters' => [['reasons' => [['code' => 'a', 'label' => str_repeat('w', 61)]], 'required' => false]],
            'words with a bracket' => [['reasons' => [['code' => 'a', 'label' => 'Price <b>']], 'required' => false]],
            'the same code twice' => [['reasons' => [['code' => 'a', 'label' => 'One'], ['code' => 'a', 'label' => 'Two']], 'required' => false]],
            'the same words twice' => [['reasons' => [['code' => 'a', 'label' => 'Price'], ['code' => 'b', 'label' => 'PRICE']], 'required' => false]],
        ];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('impossible')]
    public function test_a_payload_nobody_could_have_saved_is_not_a_policy(array $payload): void
    {
        $this->assertNull(LossReasons::fromPayload($payload));
    }

    public function test_a_sentence_or_a_preview_of_a_payload_that_is_not_a_policy_is_the_defaults_so_a_screen_can_always_be_drawn(): void
    {
        $this->assertSame(['reasons' => self::STANDARD, 'required' => false], LossReasons::resolved(['bonus' => 1]));
        $this->assertSame(['reasons' => self::STANDARD, 'required' => true], LossReasons::resolved(['reasons' => [], 'required' => true]), 'an empty list is the standard seven');
        $this->assertSame(['reasons' => [['code' => 'budget', 'label' => 'Budget'], ['code' => 'price', 'label' => 'Too dear']], 'required' => true], LossReasons::resolved($this->own(['required' => true])));

        config(['crm_sales.loss_reason_required' => true]);
        $this->assertSame(['reasons' => self::STANDARD, 'required' => true], LossReasons::resolved(['bonus' => 1]), 'impossible: the defaults, whatever they are now');
    }

    // ── the lookup ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_policy_table_has_no_policy_and_nothing_fails(): void
    {
        $this->assertSame(LossReasons::defaults(), $this->reasons->for(self::T));
        $this->assertSame(self::STANDARD, $this->reasons->reasons(self::T));
        $this->assertFalse($this->reasons->required(self::T));
        $this->assertSame('Price too high', $this->reasons->labelOf(self::T, 'price'));
        $this->assertSame(array_column(self::STANDARD, 'code'), $this->reasons->knownCodes(self::T), 'only the standard codes are known');
    }

    public function test_nothing_saved_is_the_defaults_and_says_so(): void
    {
        $this->table();

        $this->assertSame(['reasons' => self::STANDARD, 'required' => false, 'source' => 'default'], $this->reasons->for(self::T));
        $this->assertSame(self::STANDARD, $this->reasons->reasons(self::T));
        $this->assertFalse($this->reasons->required(self::T));
    }

    public function test_nothing_saved_follows_the_config_even_for_an_object_that_has_answered_before(): void
    {
        $this->table();

        $this->assertFalse($this->reasons->required(self::T));
        config(['crm_sales.loss_reason_required' => true, 'crm_sales.loss_reasons' => ['timing' => 'Not this year']]);

        $this->assertTrue($this->reasons->required(self::T), 'the defaults are never kept in memory');
        $this->assertSame([['code' => 'timing', 'label' => 'Not this year']], $this->reasons->reasons(self::T));
    }

    public function test_a_saved_list_is_the_organisations_own_in_its_own_order_with_its_own_switch(): void
    {
        $this->table();
        $this->save($this->own(['required' => true]));

        $this->assertSame(['reasons' => [['code' => 'budget', 'label' => 'Budget'], ['code' => 'price', 'label' => 'Too dear']], 'required' => true, 'source' => 'organisation'], $this->reasons->for(self::T));
        $this->assertSame(['budget', 'price'], array_column($this->reasons->reasons(self::T), 'code'));
        $this->assertTrue($this->reasons->required(self::T));
    }

    public function test_a_saved_list_of_one_is_a_list_of_one(): void
    {
        $this->table();
        $this->save($this->own(['reasons' => [['code' => 'only', 'label' => 'The only one']]]));

        $this->assertSame([['code' => 'only', 'label' => 'The only one']], $this->reasons->reasons(self::T));
    }

    public function test_an_empty_saved_list_is_the_standard_seven_and_only_the_switch_is_the_organisations(): void
    {
        $this->table();
        $this->save(['reasons' => [], 'required' => true]);

        $this->assertSame(['reasons' => self::STANDARD, 'required' => true, 'source' => 'organisation'], $this->reasons->for(self::T), 'never "no reasons"');

        config(['crm_sales.loss_reasons' => ['price' => 'Too dear']]);
        $this->assertSame([['code' => 'price', 'label' => 'Too dear']], $this->reasons->reasons(self::T), 'the standard seven are the installation\'s, whatever they are now: nothing was copied');
    }

    public function test_the_newest_version_in_force_wins_and_a_version_that_starts_later_waits_for_its_day(): void
    {
        $this->table();
        $this->save($this->own());
        $this->save($this->own(['reasons' => [['code' => 'budget', 'label' => 'Budget gone']]]));

        $this->assertSame([['code' => 'budget', 'label' => 'Budget gone']], $this->reasons->reasons(self::T));

        $this->save($this->own(['reasons' => [['code' => 'other', 'label' => 'Something else']]]), '2099-01-01');
        $this->assertSame('Budget gone', $this->reasons->labelOf(self::T, 'budget'), 'not yet');
        $this->assertSame([['code' => 'other', 'label' => 'Something else']], $this->reasons->for(self::T, '2099-01-01')['reasons'], 'on its day');
        $this->assertSame([['code' => 'budget', 'label' => 'Budget gone']], $this->reasons->for(self::T, '2098-12-31')['reasons'], 'the day before');
    }

    public function test_another_organisation_never_reads_this_ones_list(): void
    {
        $this->table();
        $this->save($this->own(['required' => true]));

        $this->assertSame('organisation', $this->reasons->for(self::T)['source']);
        $this->assertSame(LossReasons::defaults(), $this->reasons->for(self::T2), 'another organisation has nothing saved');
        $this->assertNull($this->reasons->labelOf(self::T2, 'budget'));
        $this->assertSame('Price too high', $this->reasons->labelOf(self::T2, 'price'));
        $this->assertFalse($this->reasons->required(self::T2));
    }

    public function test_an_organisation_that_is_not_one_gets_the_defaults(): void
    {
        $this->table();

        $this->assertSame(LossReasons::defaults(), $this->reasons->for(0));
        $this->assertSame(LossReasons::defaults(), $this->reasons->for(-4));
    }

    public function test_a_stored_row_that_nobody_could_have_saved_is_ignored_for_both_the_list_and_the_switch(): void
    {
        $this->table();
        $this->save(['reasons' => [['label' => 'No code here']], 'required' => true]);

        $this->assertSame(LossReasons::defaults(), $this->reasons->for(self::T), 'the switch is not taken from a row that is not a policy');
        $this->assertFalse($this->reasons->required(self::T));
    }

    public function test_a_day_that_is_not_a_day_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->reasons->for(self::T, '23/12/2026');
    }

    // ── labelOf and has ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_words_of_a_code_come_from_the_organisations_list_and_a_code_that_is_not_in_it_has_none(): void
    {
        $this->table();
        $this->save($this->own());

        $this->assertSame('Budget', $this->reasons->labelOf(self::T, 'budget'));
        $this->assertSame('Too dear', $this->reasons->labelOf(self::T, 'price'), 'a standard code with the organisation\'s own words');
        $this->assertNull($this->reasons->labelOf(self::T, 'no_budget'), 'a standard code the organisation left out');
        $this->assertNull($this->reasons->labelOf(self::T, ' '), 'no code');
        $this->assertNull($this->reasons->labelOf(self::T, null));
        $this->assertSame('Budget', $this->reasons->labelOf(self::T, ' budget '), 'spaces round a code do not matter');
        $this->assertNull($this->reasons->labelOf(self::T, 'BUDGET'), 'a code is exact');
    }

    public function test_a_code_is_in_the_list_only_while_it_is_listed(): void
    {
        $this->table();
        $this->save($this->own());

        $this->assertTrue($this->reasons->has(self::T, 'budget'));
        $this->assertFalse($this->reasons->has(self::T, 'timing'));
        $this->assertFalse($this->reasons->has(self::T, ''));
        $this->assertFalse($this->reasons->has(self::T, null));
        $this->assertFalse($this->reasons->has(self::T2, 'budget'), 'another organisation');
        $this->assertTrue($this->reasons->has(self::T2, 'timing'), 'the standard seven for an organisation with nothing saved');
    }

    // ── the codes an organisation may keep ───────────────────────────────────────────────────────────────────────────────────────

    public function test_the_known_codes_are_the_standard_seven_and_every_code_a_version_of_this_organisation_ever_held(): void
    {
        $this->table();
        $this->save($this->own());
        $this->save($this->own(['reasons' => [['code' => 'budget_cut', 'label' => 'Budget cut']]]));
        $this->save(['reasons' => [['code' => 'other_org', 'label' => 'Not ours']], 'required' => false], self::LONG_AGO, self::T2);

        $known = $this->reasons->knownCodes(self::T);

        $this->assertEqualsCanonicalizing(array_merge(array_column(self::STANDARD, 'code'), ['budget', 'budget_cut']), $known, 'the old version\'s codes stay known: "Use this again" and a scheduled version keep them');
        $this->assertCount(count($known), array_unique($known));
        $this->assertNotContains('other_org', $known, 'another organisation\'s codes are not this one\'s');
        $this->assertSame(array_column(self::STANDARD, 'code'), $this->reasons->knownCodes(0), 'nobody: only the standard');
    }

    public function test_a_version_that_only_ends_something_or_holds_nothing_adds_no_known_code(): void
    {
        $this->table();
        $this->save(['reasons' => [], 'required' => true]);

        $this->assertSame(array_column(self::STANDARD, 'code'), $this->reasons->knownCodes(self::T));
    }

    // ── what it keeps in memory ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_lookup_is_made_for_an_organisation_and_a_day_however_many_times_it_is_asked(): void
    {
        $this->table();
        $this->save($this->own());

        DB::flushQueryLog();
        DB::enableQueryLog();
        foreach (range(1, 25) as $_) {
            $this->reasons->labelOf(self::T, 'budget');
            $this->reasons->required(self::T);
        }
        $policyReads = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], PolicyStore::TABLE))->count();
        DB::disableQueryLog();

        $this->assertSame(1, $policyReads, 'a page of fifty rows asks the policy once');
    }

    public function test_forget_makes_the_next_question_go_back_to_the_policy(): void
    {
        $this->table();
        $this->save($this->own());
        $this->assertSame('Too dear', $this->reasons->labelOf(self::T, 'price'));

        $this->store->append(self::T, LossReasons::AREA, Scope::ORGANISATION, '', Version::SET, $this->own(['reasons' => [['code' => 'price', 'label' => 'Pricey']]]), self::LONG_AGO, self::LONG_AGO, null, 1);
        $this->assertSame('Too dear', $this->reasons->labelOf(self::T, 'price'), 'the object keeps what it was told');

        $this->reasons->forget();
        $this->assertSame('Pricey', $this->reasons->labelOf(self::T, 'price'));
    }

    public function test_a_new_object_is_never_stale_because_the_container_makes_a_fresh_one_each_time(): void
    {
        $this->assertNotSame(app(LossReasons::class), app(LossReasons::class));
    }
}
