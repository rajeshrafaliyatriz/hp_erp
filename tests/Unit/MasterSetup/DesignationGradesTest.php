<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\People\DesignationGrades;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reader of Master Setup > Designations and grades, with every boundary worked out by hand.
 *
 * The pure functions first (tidying, the 20 and 60 character limits, the slug and the code the server makes, the re-check of a stored payload), then the lookup of an organisation's ladder
 * through the real Resolver (a missing table, nothing saved, a saved ladder, an empty ladder, a version that starts later, a hand-edited row that is impossible, another organisation) and
 * what it keeps in memory. How it reaches Mobility is in WiringLedgerDesignationGradesTest and DesignationGradesMobilityTest. The organisations: 10 (the one under test) and 11 (another one,
 * whose ladder must never be read for 10).
 */
class DesignationGradesTest extends TestCase
{
    private const T = 10;

    private const T2 = 11;

    /** A day long before any test run, so a version saved from it is in force whatever today is. */
    private const LONG_AGO = '2020-01-01';

    private PolicyStore $store;

    private DesignationGrades $grades;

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
        $this->grades = new DesignationGrades(new Resolver($this->store, $facts), $this->store);
    }

    /** The policy table exists on every host that has Master Setup; the "no table" tests are the ones that do not call this. */
    private function table(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /** @param array<string, mixed> $payload */
    private function save(array $payload, string $from = self::LONG_AGO, int $tenant = self::T): void
    {
        $this->store->append($tenant, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $payload, $from, min($from, self::LONG_AGO), null, 1);
        $this->grades->forget();
    }

    /** @return array<string, mixed> a payload the area could have stored */
    private function own(?array $steps = null): array
    {
        return ['grades' => $steps ?? [
            ['code' => 'g1', 'grade' => 'G1', 'designation' => 'Trainee'],
            ['code' => 'g2', 'grade' => 'G2', 'designation' => 'Executive'],
            ['code' => 'g3', 'grade' => 'G3', 'designation' => null],
        ]];
    }

    // ── what applies when nothing has been saved ─────────────────────────────────────────────────────────────────────────────────

    public function test_nothing_saved_is_no_list_at_all(): void
    {
        $this->assertSame(['steps' => [], 'source' => 'default'], DesignationGrades::defaults());
    }

    public function test_the_area_is_called_org_grades_and_the_limits_are_the_owners(): void
    {
        $this->assertSame('org.grades', DesignationGrades::AREA);
        $this->assertSame([30, 20, 60, 30], [DesignationGrades::MAX_STEPS, DesignationGrades::MAX_GRADE, DesignationGrades::MAX_DESIGNATION, DesignationGrades::MAX_CODE]);
    }

    // ── tidy, problem ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: ?string}> */
    public static function tidyCases(): array
    {
        return [
            'as it is' => ['G2', 'G2'],
            'outer spaces' => ['   G2  ', 'G2'],
            'a run of spaces' => ['Senior   Executive', 'Senior Executive'],
            'a tab and a line break' => ["Senior\tExecutive\nOfficer", 'Senior Executive Officer'],
            'a no-break space' => ["Senior\u{00A0}Executive", 'Senior Executive'],
            'only spaces' => ['    ', ''],
            'empty' => ['', ''],
            'a number is read as its digits' => [5, '5'],
            'Gujarati stays' => ['કાર્યકારી', 'કાર્યકારી'],
            'null is not text' => [null, null],
            'a list is not text' => [['x'], null],
            'true is not text' => [true, null],
            'bytes that are not UTF-8' => ["bad \xB1 bytes", null],
        ];
    }

    #[DataProvider('tidyCases')]
    public function test_words_are_tidied_the_way_a_person_would_read_them(mixed $given, ?string $tidy): void
    {
        $this->assertSame($tidy, DesignationGrades::tidy($given));
    }

    public function test_a_grade_is_fine_up_to_twenty_characters_and_a_designation_up_to_sixty_and_neither_may_hold_a_bracket_or_a_control_character(): void
    {
        $this->assertNull(DesignationGrades::problem(str_repeat('a', 20), 20));
        $this->assertNull(DesignationGrades::problem(str_repeat('ક', 20), 20), 'characters, not bytes');
        $this->assertSame('long', DesignationGrades::problem(str_repeat('a', 21), 20));
        $this->assertSame('long', DesignationGrades::problem(str_repeat('ક', 21), 20));
        $this->assertNull(DesignationGrades::problem(str_repeat('a', 60), 60));
        $this->assertSame('long', DesignationGrades::problem(str_repeat('a', 61), 60));
        $this->assertSame('characters', DesignationGrades::problem('G < 3', 20));
        $this->assertSame('characters', DesignationGrades::problem('<b>G3</b>', 20));
        $this->assertSame('characters', DesignationGrades::problem('G > 3', 20));
        $this->assertSame('characters', DesignationGrades::problem("G\x073", 20));
        $this->assertNull(DesignationGrades::problem('L1/L2 (junior) - 50% & more', 60));
    }

    // ── the code the server makes ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string}> words => slug */
    public static function slugs(): array
    {
        return [
            'a grade as it is' => ['G2', 'g2'],
            'lower case, underscores' => ['Grade 2', 'grade_2'],
            'capitals do not count' => ['SENIOR Executive', 'senior_executive'],
            'punctuation is one underscore' => ['L1 / L2 (junior)', 'l1_l2_junior'],
            'underscores at the ends go' => ['--G2--', 'g2'],
            'accents are folded' => ['Cadre École', 'cadre_ecole'],
            'more accents' => ['Zażółć gęślą', 'zazolc_gesla'],
            'digits are kept' => ['2024 trainee', '2024_trainee'],
            'only digits' => ['123', '123'],
            'only punctuation' => ['???', ''],
            'an emoji alone' => ['😀', ''],
            'Gujarati has no a-to-z form' => ['કાર્યકારી', ''],
        ];
    }

    #[DataProvider('slugs')]
    public function test_a_slug_is_lower_case_letters_digits_and_underscores(string $words, string $slug): void
    {
        $this->assertSame($slug, DesignationGrades::slug($words));
    }

    public function test_a_slug_is_cut_at_thirty_characters_and_never_ends_in_an_underscore(): void
    {
        $this->assertSame('a_very_long_grade_label_that_g', DesignationGrades::slug('A very long grade label that goes on and on forever'), 'cut at 30');
        $this->assertSame(30, strlen(DesignationGrades::slug(str_repeat('abcdefghij', 6))));
        $this->assertSame('abcdefghijklmnopqrstuvwxyz_abc', DesignationGrades::slug('abcdefghijklmnopqrstuvwxyz abc def'), 'exactly 30 characters is kept');
        $this->assertSame('abcdefghijklmnopqrstuvwxyzabc', DesignationGrades::slug('abcdefghijklmnopqrstuvwxyzabc_def'), 'the underscore at the cut goes');
    }

    public function test_a_new_grade_gets_its_slug_as_its_code(): void
    {
        $this->assertSame('g2', DesignationGrades::codeFor('G2', []));
        $this->assertSame('senior_executive', DesignationGrades::codeFor('  SENIOR  executive ', ['g1', 'g2']));
    }

    public function test_a_clash_gets_a_short_numeric_suffix_and_the_next_clash_the_next_number(): void
    {
        $this->assertSame('g2_2', DesignationGrades::codeFor('G2', ['g2']));
        $this->assertSame('g2_3', DesignationGrades::codeFor('G2', ['g2', 'g2_2']));
        $this->assertSame('g2_2', DesignationGrades::codeFor('G2', ['g2', 'g2_3']), 'the first free number');
        $this->assertSame('g2_11', DesignationGrades::codeFor('G2', array_merge(['g2'], array_map(fn (int $n) => 'g2_' . $n, range(2, 10)))));
    }

    public function test_a_suffix_never_pushes_a_code_over_thirty_characters(): void
    {
        $full = str_repeat('a', 30);
        $code = DesignationGrades::codeFor($full, [$full]);
        $this->assertSame(str_repeat('a', 28) . '_2', $code);
        $this->assertSame(30, strlen($code));
        $this->assertSame(str_repeat('a', 27) . '_10', DesignationGrades::codeFor($full, array_merge([$full, str_repeat('a', 28) . '_2'], array_map(fn (int $n) => str_repeat('a', 29 - strlen((string) $n)) . '_' . $n, range(3, 9)))));
    }

    public function test_a_code_is_never_a_bare_number(): void
    {
        $this->assertSame('grade_5', DesignationGrades::codeFor('5', []));
        $this->assertSame('grade_2024', DesignationGrades::codeFor('2024', []));
        $this->assertSame('2024_trainee', DesignationGrades::codeFor('2024 trainee', []), 'digits with letters are fine');
        $this->assertSame('grade_5_2', DesignationGrades::codeFor('5', ['grade_5']));
    }

    public function test_a_grade_in_a_script_with_no_a_to_z_form_gets_the_plain_code_grade_and_then_grade_2(): void
    {
        $this->assertSame('grade', DesignationGrades::codeFor('કાર્યકારી', []));
        $this->assertSame('grade_2', DesignationGrades::codeFor('વ્યવસ્થાપક', ['grade']));
        $this->assertSame('grade_3', DesignationGrades::codeFor('日本語の等級', ['grade', 'grade_2']));
    }

    public function test_a_grade_with_no_letter_and_no_digit_cannot_be_named_by_anything(): void
    {
        $this->assertNull(DesignationGrades::codeFor('???', []));
        $this->assertNull(DesignationGrades::codeFor('-- ... --', []));
        $this->assertNull(DesignationGrades::codeFor('😀', []));
        $this->assertNull(DesignationGrades::codeFor('', []));
    }

    // ── a stored payload is checked once more ────────────────────────────────────────────────────────────────────────────────────

    public function test_what_the_area_stores_passes_and_an_empty_list_passes_too(): void
    {
        $this->assertSame($this->own()['grades'], DesignationGrades::fromPayload($this->own()));
        $this->assertSame([], DesignationGrades::fromPayload(['grades' => []]));
        $this->assertSame([], DesignationGrades::fromPayload([]), 'nothing at all: an empty list');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function impossible(): array
    {
        $ok = ['code' => 'g1', 'grade' => 'G1', 'designation' => null];
        $thirtyOne = array_map(fn (int $n) => ['code' => 'c' . $n, 'grade' => 'Grade ' . $n, 'designation' => null], range(1, 31));

        return [
            'an extra key' => [['grades' => [$ok], 'levels' => 3]],
            'grades that are not a list' => [['grades' => ['a' => $ok]]],
            'grades that are text' => [['grades' => 'G1']],
            'thirty-one steps' => [['grades' => $thirtyOne]],
            'a step that is text' => [['grades' => ['G1']]],
            'a step with an extra key' => [['grades' => [$ok + ['colour' => 'red']]]],
            'a step with no code' => [['grades' => [['grade' => 'G1', 'designation' => null]]]],
            'a step with an empty code' => [['grades' => [['code' => '', 'grade' => 'G1', 'designation' => null]]]],
            'a code that is a number' => [['grades' => [['code' => 7, 'grade' => 'G1', 'designation' => null]]]],
            'a code over thirty characters' => [['grades' => [['code' => str_repeat('c', 31), 'grade' => 'G1', 'designation' => null]]]],
            'a code with spaces round it' => [['grades' => [['code' => ' g1 ', 'grade' => 'G1', 'designation' => null]]]],
            'a step with no grade' => [['grades' => [['code' => 'g1', 'designation' => null]]]],
            'an empty grade' => [['grades' => [['code' => 'g1', 'grade' => '', 'designation' => null]]]],
            'a grade that is not tidy' => [['grades' => [['code' => 'g1', 'grade' => ' G1  ', 'designation' => null]]]],
            'a grade over twenty characters' => [['grades' => [['code' => 'g1', 'grade' => str_repeat('g', 21), 'designation' => null]]]],
            'a grade with a bracket' => [['grades' => [['code' => 'g1', 'grade' => 'G<1', 'designation' => null]]]],
            'a step with no designation key' => [['grades' => [['code' => 'g1', 'grade' => 'G1']]]],
            'an empty designation (it is stored as null)' => [['grades' => [['code' => 'g1', 'grade' => 'G1', 'designation' => '']]]],
            'a designation that is not tidy' => [['grades' => [['code' => 'g1', 'grade' => 'G1', 'designation' => ' Senior  Executive ']]]],
            'a designation that is a number' => [['grades' => [['code' => 'g1', 'grade' => 'G1', 'designation' => 5]]]],
            'a designation over sixty characters' => [['grades' => [['code' => 'g1', 'grade' => 'G1', 'designation' => str_repeat('d', 61)]]]],
            'a designation with a bracket' => [['grades' => [['code' => 'g1', 'grade' => 'G1', 'designation' => 'Head <b>']]]],
            'the same code twice' => [['grades' => [['code' => 'a', 'grade' => 'G1', 'designation' => null], ['code' => 'a', 'grade' => 'G2', 'designation' => null]]]],
            'the same grade twice' => [['grades' => [['code' => 'a', 'grade' => 'G1', 'designation' => null], ['code' => 'b', 'grade' => 'g1', 'designation' => null]]]],
        ];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('impossible')]
    public function test_a_payload_nobody_could_have_saved_is_not_a_policy(array $payload): void
    {
        $this->assertNull(DesignationGrades::fromPayload($payload));
    }

    public function test_thirty_steps_of_twenty_characters_with_sixty_character_designations_are_a_policy(): void
    {
        $steps = array_map(fn (int $n) => ['code' => 'c' . $n, 'grade' => str_pad('G' . $n, 20, 'x'), 'designation' => str_repeat('d', 60)], range(1, 30));

        $this->assertCount(30, DesignationGrades::fromPayload(['grades' => $steps]));
    }

    public function test_a_sentence_or_a_preview_of_a_payload_that_is_not_a_policy_is_no_list_so_a_screen_can_always_be_drawn(): void
    {
        $this->assertSame([], DesignationGrades::resolved(['bonus' => 1]));
        $this->assertSame([], DesignationGrades::resolved(['grades' => [['grade' => 'No code']]]));
        $this->assertSame($this->own()['grades'], DesignationGrades::resolved($this->own()));
        $this->assertSame([], DesignationGrades::resolved([]));
    }

    // ── the lookup ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_policy_table_has_no_list_and_nothing_fails(): void
    {
        $this->assertSame(DesignationGrades::defaults(), $this->grades->for(self::T));
        $this->assertSame([], $this->grades->steps(self::T));
        $this->assertFalse($this->grades->has(self::T, 'G1'));
        $this->assertNull($this->grades->designationOf(self::T, 'G1'));
        $this->assertSame([], $this->grades->knownCodes(self::T), 'no history, so no code is known');
    }

    public function test_nothing_saved_is_no_list_and_says_so(): void
    {
        $this->table();

        $this->assertSame(['steps' => [], 'source' => 'default'], $this->grades->for(self::T));
        $this->assertSame([], $this->grades->steps(self::T));
    }

    public function test_a_saved_list_is_the_organisations_own_in_its_own_order(): void
    {
        $this->table();
        $this->save($this->own());

        $this->assertSame(['steps' => $this->own()['grades'], 'source' => 'organisation'], $this->grades->for(self::T));
        $this->assertSame(['g1', 'g2', 'g3'], array_column($this->grades->steps(self::T), 'code'));
        $this->assertSame(['G1', 'G2', 'G3'], array_column($this->grades->steps(self::T), 'grade'));
        $this->assertSame(['Trainee', 'Executive', null], array_column($this->grades->steps(self::T), 'designation'));
    }

    public function test_the_order_saved_is_the_order_read_not_the_alphabet(): void
    {
        $this->table();
        $this->save($this->own([
            ['code' => 'm', 'grade' => 'M2', 'designation' => null],
            ['code' => 'a', 'grade' => 'A1', 'designation' => null],
            ['code' => 'z', 'grade' => 'Z9', 'designation' => null],
        ]));

        $this->assertSame(['M2', 'A1', 'Z9'], array_column($this->grades->steps(self::T), 'grade'));
    }

    public function test_a_saved_list_of_one_is_a_list_of_one(): void
    {
        $this->table();
        $this->save($this->own([['code' => 'only', 'grade' => 'Only', 'designation' => 'The only one']]));

        $this->assertSame([['code' => 'only', 'grade' => 'Only', 'designation' => 'The only one']], $this->grades->steps(self::T));
    }

    public function test_an_empty_saved_list_is_no_list_but_it_is_a_version_that_applies(): void
    {
        $this->table();
        $this->save($this->own());
        $this->assertCount(3, $this->grades->steps(self::T));

        $this->save(['grades' => []]);

        $this->assertSame(['steps' => [], 'source' => 'organisation'], $this->grades->for(self::T), 'the way back to no list');
        $this->assertSame([], $this->grades->steps(self::T));
    }

    public function test_the_newest_version_in_force_wins_and_a_version_that_starts_later_waits_for_its_day(): void
    {
        $this->table();
        $this->save($this->own());
        $this->save($this->own([['code' => 'g1', 'grade' => 'G1', 'designation' => 'Intern']]));

        $this->assertSame(['Intern'], array_column($this->grades->steps(self::T), 'designation'));

        $this->save($this->own([['code' => 'x', 'grade' => 'X', 'designation' => null]]), '2099-01-01');
        $this->assertSame(['G1'], array_column($this->grades->steps(self::T), 'grade'), 'not yet');
        $this->assertSame(['X'], array_column($this->grades->for(self::T, '2099-01-01')['steps'], 'grade'), 'on its day');
        $this->assertSame(['G1'], array_column($this->grades->for(self::T, '2098-12-31')['steps'], 'grade'), 'the day before');
    }

    public function test_another_organisation_never_reads_this_ones_list(): void
    {
        $this->table();
        $this->save($this->own());

        $this->assertSame('organisation', $this->grades->for(self::T)['source']);
        $this->assertSame(DesignationGrades::defaults(), $this->grades->for(self::T2), 'another organisation has nothing saved');
        $this->assertFalse($this->grades->has(self::T2, 'G1'));
        $this->assertNull($this->grades->designationOf(self::T2, 'G1'));
    }

    public function test_an_organisation_that_is_not_one_gets_no_list(): void
    {
        $this->table();

        $this->assertSame(DesignationGrades::defaults(), $this->grades->for(0));
        $this->assertSame(DesignationGrades::defaults(), $this->grades->for(-4));
        $this->assertSame([], $this->grades->knownCodes(0));
    }

    public function test_a_stored_row_that_nobody_could_have_saved_is_ignored_and_there_is_no_list(): void
    {
        $this->table();
        $this->save(['grades' => [['grade' => 'No code here', 'designation' => null]]]);

        $this->assertSame(DesignationGrades::defaults(), $this->grades->for(self::T));
        $this->assertSame([], $this->grades->steps(self::T));
    }

    public function test_a_day_that_is_not_a_day_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->grades->for(self::T, '23/12/2026');
    }

    // ── has and designationOf ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_grade_is_on_the_ladder_whatever_its_capitals_and_spaces(): void
    {
        $this->table();
        $this->save($this->own());

        $this->assertTrue($this->grades->has(self::T, 'G2'));
        $this->assertTrue($this->grades->has(self::T, 'g2'), 'capitals do not count');
        $this->assertTrue($this->grades->has(self::T, '  G2 '), 'outer spaces do not matter');
        $this->assertFalse($this->grades->has(self::T, 'G9'));
        $this->assertFalse($this->grades->has(self::T, ''));
        $this->assertFalse($this->grades->has(self::T, '   '));
        $this->assertFalse($this->grades->has(self::T, null));
        $this->assertFalse($this->grades->has(self::T2, 'G2'), 'another organisation');
    }

    public function test_the_designation_of_a_grade_comes_from_the_ladder_and_is_null_for_a_grade_without_one_or_off_the_ladder(): void
    {
        $this->table();
        $this->save($this->own());

        $this->assertSame('Executive', $this->grades->designationOf(self::T, 'G2'));
        $this->assertSame('Executive', $this->grades->designationOf(self::T, ' g2 '));
        $this->assertSame('Trainee', $this->grades->designationOf(self::T, 'G1'));
        $this->assertNull($this->grades->designationOf(self::T, 'G3'), 'on the ladder, with no designation');
        $this->assertNull($this->grades->designationOf(self::T, 'G9'), 'not on the ladder');
        $this->assertNull($this->grades->designationOf(self::T, null));
    }

    // ── the codes an organisation may keep ───────────────────────────────────────────────────────────────────────────────────────

    public function test_the_known_codes_are_every_code_a_version_of_this_organisation_ever_held(): void
    {
        $this->table();
        $this->save($this->own());
        $this->save($this->own([['code' => 'g1_cut', 'grade' => 'G1', 'designation' => null]]));
        $this->save(['grades' => [['code' => 'other_org', 'grade' => 'Theirs', 'designation' => null]]], self::LONG_AGO, self::T2);

        $known = $this->grades->knownCodes(self::T);

        $this->assertEqualsCanonicalizing(['g1', 'g2', 'g3', 'g1_cut'], $known, 'the old version\'s codes stay known: "Use this again" and a scheduled version keep them');
        $this->assertCount(count($known), array_unique($known));
        $this->assertNotContains('other_org', $known, 'another organisation\'s codes are not this one\'s');
    }

    public function test_a_version_that_holds_nothing_adds_no_known_code(): void
    {
        $this->table();
        $this->save(['grades' => []]);

        $this->assertSame([], $this->grades->knownCodes(self::T));
    }

    // ── what it keeps in memory ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_lookup_is_made_for_an_organisation_and_a_day_however_many_times_it_is_asked(): void
    {
        $this->table();
        $this->save($this->own());

        DB::flushQueryLog();
        DB::enableQueryLog();
        foreach (range(1, 25) as $_) {
            $this->grades->steps(self::T);
            $this->grades->has(self::T, 'G2');
            $this->grades->designationOf(self::T, 'G1');
        }
        $policyReads = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], PolicyStore::TABLE))->count();
        DB::disableQueryLog();

        $this->assertSame(1, $policyReads, 'a screen that asks again and again asks the policy once');
    }

    public function test_forget_makes_the_next_question_go_back_to_the_policy(): void
    {
        $this->table();
        $this->save($this->own());
        $this->assertSame('Executive', $this->grades->designationOf(self::T, 'G2'));

        $this->store->append(self::T, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $this->own([['code' => 'g2', 'grade' => 'G2', 'designation' => 'Officer']]), self::LONG_AGO, self::LONG_AGO, null, 1);
        $this->assertSame('Executive', $this->grades->designationOf(self::T, 'G2'), 'the object keeps what it was told');

        $this->grades->forget();
        $this->assertSame('Officer', $this->grades->designationOf(self::T, 'G2'));
    }

    public function test_a_new_object_is_never_stale_because_the_container_makes_a_fresh_one_each_time(): void
    {
        $this->assertNotSame(app(DesignationGrades::class), app(DesignationGrades::class));
    }
}
