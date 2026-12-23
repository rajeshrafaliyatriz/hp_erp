<?php

namespace Tests\Unit\Releases;

use App\Domain\Releases\ReleaseInput;
use App\Domain\Releases\ReleaseKinds;
use App\Domain\Releases\ReleaseProblems;
use App\Domain\Releases\ReleaseRefs;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a person may send, and what it becomes (CONTRACT.md section 4): the pure rules, with no database. Lengths are counted in characters because live's database counts nothing.
 */
class ReleaseInputTest extends TestCase
{
    // ─── the pull request numbers ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_pull_request_numbers_are_kept_as_single_space_separated_tokens(): void
    {
        $this->assertSame('hp_erp#677 g2gv0#472', ReleaseRefs::normalise('hp_erp#677 g2gv0#472'));
        $this->assertSame('hp_erp#677 g2gv0#472', ReleaseRefs::normalise("  hp_erp#677,\n\tg2gv0#472  "));
        $this->assertSame('hp_erp#677', ReleaseRefs::normalise('hp_erp#677 hp_erp#677'), 'a number written twice is kept once');
        $this->assertNull(ReleaseRefs::normalise(''));
        $this->assertNull(ReleaseRefs::normalise("  \n "));
    }

    /** @return array<string, array{0: string}> */
    public static function notPullRequests(): array
    {
        return [
            'a word' => ['fixed'], 'a link' => ['https://github.com/x/y/pull/1'], 'another repository' => ['other#5'], 'no number' => ['hp_erp#'],
            'upper case' => ['HP_ERP#1'], 'seven digits' => ['hp_erp#1234567'], 'a sign' => ['hp_erp#-1'], 'a hash first' => ['#677'], 'a mix' => ['hp_erp#677 and more'],
        ];
    }

    #[DataProvider('notPullRequests')]
    public function test_anything_that_is_not_a_pull_request_number_is_refused(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReleaseRefs::normalise($text);
    }

    // ─── text ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_single_line_field_loses_new_lines_control_characters_and_surrounding_space(): void
    {
        $this->assertSame("a\t b\n\nc", ReleaseInput::clean("  a\t b\r\n\r\nc  ", true), 'a multi-line field keeps its tabs and blank lines');
        $this->assertSame('Leave and attendance', ReleaseInput::clean("  Leave \n\t and\r\nattendance \x07 ", false));
        $this->assertSame("one\ntwo", ReleaseInput::clean("one\r\ntwo\x00", true), 'a multi-line field keeps its new lines, in one style');
    }

    public function test_a_title_is_required_and_counted_in_characters_not_bytes(): void
    {
        $problems = new ReleaseProblems();

        $this->assertSame(str_repeat('é', 160), ReleaseInput::text(str_repeat('é', 160), 'title', 'title', 160, true, false, $problems), '160 characters of two bytes each fit');
        $this->assertFalse($problems->any());

        $this->assertNull(ReleaseInput::text(str_repeat('é', 161), 'title', 'title', 160, true, false, $problems));
        $this->assertSame(['title' => ['The title can be at most 160 characters']], $problems->all());
    }

    public function test_nothing_given_is_an_error_only_when_the_field_is_required(): void
    {
        $problems = new ReleaseProblems();

        $this->assertNull(ReleaseInput::text(null, 'summary', 'summary', 500, false, true, $problems));
        $this->assertNull(ReleaseInput::text("  \n ", 'summary', 'summary', 500, false, true, $problems));
        $this->assertFalse($problems->any());

        ReleaseInput::text('   ', 'title', 'title', 160, true, false, $problems);
        $this->assertSame(['title' => ['Enter the title']], $problems->all());
    }

    /** @return array<string, array{0: string}> text a person cannot see: it must count as nothing */
    public static function textThatPrintsNothing(): array
    {
        return [
            'a zero width space' => ["\u{200B}"],
            'several of them' => ["\u{200B}\u{200B}\u{200B}"],
            'a byte order mark' => ["\u{FEFF}"],
            'direction marks' => ["\u{200E}\u{200F}"],
            'embeddings and overrides' => ["\u{202A}\u{202B}\u{202C}\u{202D}\u{202E}"],
            'a word joiner and the invisible operators' => ["\u{2060}\u{2061}\u{2062}\u{2063}\u{2064}"],
            'isolates and the old formatting marks' => ["\u{2066}\u{2067}\u{2068}\u{2069}\u{206A}\u{206F}"],
            'line and paragraph separators' => ["\u{2028}\u{2029}"],
            'only the joiners' => ["\u{200D}\u{200C}"],
            'a no-break space and an ideographic space' => ["\u{00A0}\u{3000}"],
            'a soft hyphen' => ["\u{00AD}"],
            'a mix with ordinary spaces' => [" \u{200B} \u{FEFF}\t\u{200D} "],
        ];
    }

    #[DataProvider('textThatPrintsNothing')]
    public function test_text_that_prints_nothing_is_nothing_given_whether_the_field_is_one_line_or_many(string $invisible): void
    {
        foreach ([false, true] as $multiline) {
            $problems = new ReleaseProblems();
            $this->assertNull(ReleaseInput::text($invisible, 'title', 'title', 160, true, $multiline, $problems));
            $this->assertSame(['title' => ['Enter the title']], $problems->all(), 'a required field with nothing a person could see in it');

            $problems = new ReleaseProblems();
            $this->assertNull(ReleaseInput::text($invisible, 'summary', 'summary', 500, false, $multiline, $problems));
            $this->assertFalse($problems->any(), 'an optional field with nothing in it is simply empty');

            $this->assertSame('', ReleaseInput::clean($invisible, $multiline));
        }
    }

    public function test_the_characters_that_print_nothing_are_taken_out_of_text_that_has_words_and_the_joiners_stay(): void
    {
        $this->assertSame('Leave and attendance', ReleaseInput::clean("Leave\u{200B} and\u{FEFF} attendance\u{200E}\u{200F}", false));
        $this->assertSame('One', ReleaseInput::clean("\u{202A}One\u{202C}", false));
        $this->assertSame('ab', ReleaseInput::clean("a\u{2060}\u{2066}b\u{206F}", false));
        $this->assertSame("one\ntwo", ReleaseInput::clean("one\u{2028}two", true), 'a line separator is a new line: the two words stay apart');
        $this->assertSame("one\n\ntwo", ReleaseInput::clean("one\u{2029}\u{2029}two", true));
        $this->assertSame('one two', ReleaseInput::clean("one\u{2028}two", false));

        // the joiners are part of how Gujarati, Devanagari and Persian words are written: kept inside a word
        $this->assertSame("ર\u{0ACD}\u{200D}ક", ReleaseInput::clean("ર\u{0ACD}\u{200D}ક", false), 'an explicit half form');
        $this->assertSame("ક\u{0ACD}\u{200C}ષ", ReleaseInput::clean("ક\u{0ACD}\u{200C}ષ", false), 'an explicit "no conjunct"');
        $this->assertSame("क\u{094D}\u{200D}ष", ReleaseInput::clean("क\u{094D}\u{200D}ष", true));
        $this->assertSame("می\u{200C}خواهم", ReleaseInput::clean("می\u{200C}خواهم", false));

        // a Gujarati title with ordinary conjuncts is not touched
        foreach (['ક્ષેત્ર અને જ્ઞાન', 'ગુજરાતી સંસ્કરણ 1.0.0', 'શ્રી ગણેશ, દ્વારા', 'હિસાબ અને રજા (ક્રમ)'] as $title) {
            $this->assertSame($title, ReleaseInput::clean($title, false));

            $problems = new ReleaseProblems();
            $this->assertSame($title, ReleaseInput::text($title, 'title', 'title', 160, true, false, $problems));
            $this->assertFalse($problems->any());
        }
    }

    public function test_the_length_of_a_text_is_what_is_left_after_the_characters_that_print_nothing_are_taken_out(): void
    {
        $problems = new ReleaseProblems();

        $this->assertSame(str_repeat('é', 160), ReleaseInput::text(str_repeat('é', 160) . str_repeat("\u{200B}", 100), 'title', 'title', 160, true, false, $problems));
        $this->assertFalse($problems->any());

        $this->assertNull(ReleaseInput::text(str_repeat('é', 161) . "\u{200B}", 'title', 'title', 160, true, false, $problems));
        $this->assertSame(['title' => ['The title can be at most 160 characters']], $problems->all());
    }

    public function test_text_that_is_not_text_is_refused(): void
    {
        foreach ([5, true, ['a'], 1.5] as $value) {
            $problems = new ReleaseProblems();
            $this->assertNull(ReleaseInput::text($value, 'title', 'title', 160, true, false, $problems));
            $this->assertSame(['title' => ['The title must be text']], $problems->all());
        }

        $problems = new ReleaseProblems();
        $this->assertNull(ReleaseInput::text("caf\xE9", 'title', 'title', 160, true, false, $problems), 'invalid UTF-8');
        $this->assertTrue($problems->any());
    }

    // ─── version, date, id, kind ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_version_typed_with_surrounding_space_is_the_version_without_it(): void
    {
        $problems = new ReleaseProblems();

        $this->assertSame('1.4.0', ReleaseInput::version(" 1.4.0\n", 'version', $problems));
        $this->assertFalse($problems->any());

        foreach ([null, '', '   ', '1.4', 'v1.4.0', 7, ['1.4.0']] as $bad) {
            $problems = new ReleaseProblems();
            $this->assertNull(ReleaseInput::version($bad, 'version', $problems));
            $this->assertTrue($problems->any(), var_export($bad, true));
        }
    }

    public function test_a_date_is_a_real_calendar_day_in_a_sensible_range_or_nothing(): void
    {
        $problems = new ReleaseProblems();

        $this->assertSame('2026-12-23', ReleaseInput::date('2026-12-23', 'release_date', $problems));
        $this->assertSame('2028-02-29', ReleaseInput::date('2028-02-29', 'release_date', $problems), 'a leap day');
        $this->assertNull(ReleaseInput::date(null, 'release_date', $problems));
        $this->assertNull(ReleaseInput::date('', 'release_date', $problems));
        $this->assertFalse($problems->any());

        foreach (['2026-02-30', '2027-02-29', '2026-13-01', '26-12-23', '2026/12/23', '2026-12-23 10:00', '1999-12-31', '3000-01-01', 'today', 20261223, ['2026-12-23']] as $bad) {
            $problems = new ReleaseProblems();
            $this->assertNull(ReleaseInput::date($bad, 'release_date', $problems), var_export($bad, true));
            $this->assertSame(['release_date' => ['Use a real date like 2026-12-23']], $problems->all());
        }
    }

    public function test_an_id_is_a_positive_whole_number_or_nothing(): void
    {
        $problems = new ReleaseProblems();

        $this->assertSame(12, ReleaseInput::id(12, 'items.0.id', 'change', $problems));
        $this->assertSame(12, ReleaseInput::id('12', 'items.0.id', 'change', $problems));
        $this->assertNull(ReleaseInput::id(null, 'items.0.id', 'change', $problems));
        $this->assertFalse($problems->any());

        foreach ([0, -3, '0', '-3', '1.5', 'abc', '', 1.5, true, [1]] as $bad) {
            $problems = new ReleaseProblems();
            $this->assertNull(ReleaseInput::id($bad, 'items.0.id', 'change', $problems), var_export($bad, true));
            $this->assertSame(['items.0.id' => ['That change does not belong to this release']], $problems->all());
        }
    }

    public function test_the_six_kinds_are_exactly_the_contracts_and_each_has_plain_words(): void
    {
        $this->assertSame(['new', 'improved', 'fixed', 'security', 'deprecated', 'removed'], ReleaseKinds::ALL);
        $this->assertSame(['new' => 0, 'improved' => 0, 'fixed' => 0, 'security' => 0, 'deprecated' => 0, 'removed' => 0], ReleaseKinds::emptyCounts());
        $this->assertSame(['New feature', 'Improvement', 'Fix', 'Security', 'Deprecated', 'Removed'], array_map([ReleaseKinds::class, 'label'], ReleaseKinds::ALL));
        $this->assertFalse(ReleaseKinds::isKind('feature'));
        $this->assertFalse(ReleaseKinds::isKind(null));
    }

    // ─── addresses of documents ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_address_is_made_from_the_title_with_lower_case_letters_numbers_and_single_hyphens(): void
    {
        $this->assertSame('how-releases-work', ReleaseInput::slugFromTitle('How releases work'));
        $this->assertSame('hr-payroll-2027', ReleaseInput::slugFromTitle('  HR & Payroll --- 2027!  '));
        $this->assertSame('document', ReleaseInput::slugFromTitle('!!!'), 'a title with nothing usable in it');

        $long = ReleaseInput::slugFromTitle(str_repeat('word ', 80));
        $this->assertLessThanOrEqual(120, strlen($long));
        $this->assertMatchesRegularExpression('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $long);
    }

    public function test_an_address_a_person_chose_must_already_look_like_one(): void
    {
        $problems = new ReleaseProblems();

        $this->assertSame('release-notes-2', ReleaseInput::slug('release-notes-2', 'docs.0.slug', $problems));
        $this->assertNull(ReleaseInput::slug(null, 'docs.0.slug', $problems));
        $this->assertNull(ReleaseInput::slug('  ', 'docs.0.slug', $problems));
        $this->assertFalse($problems->any());

        foreach (['Release Notes', 'release_notes', '-release', 'release-', 'release--notes', 'résumé', str_repeat('a', 121), ['x']] as $bad) {
            $problems = new ReleaseProblems();
            $this->assertNull(ReleaseInput::slug($bad, 'docs.0.slug', $problems), var_export($bad, true));
            $this->assertTrue($problems->any());
        }
    }

    public function test_addresses_are_unique_inside_a_release_and_new_ones_get_a_number_when_taken(): void
    {
        $existing = [7 => (object) ['slug' => 'overview']];
        $docs = [
            ['id' => 7, 'slug' => null, 'title' => 'Overview renamed'],     // keeps the address it has
            ['id' => null, 'slug' => null, 'title' => 'Overview'],          // overview is taken
            ['id' => null, 'slug' => null, 'title' => 'Overview'],
            ['id' => null, 'slug' => 'chosen', 'title' => 'Anything'],      // asked for
            ['id' => null, 'slug' => null, 'title' => 'Chosen'],            // chosen is taken
        ];

        $problems = new ReleaseProblems();
        $given = ReleaseInput::assignSlugs($docs, $existing, $problems);

        $this->assertFalse($problems->any());
        $this->assertSame(['overview', 'overview-2', 'overview-3', 'chosen', 'chosen-2'], array_column($given, 'slug'));
    }

    public function test_two_documents_asking_for_the_same_address_is_an_error(): void
    {
        $problems = new ReleaseProblems();
        ReleaseInput::assignSlugs([
            ['id' => null, 'slug' => 'same', 'title' => 'One'],
            ['id' => null, 'slug' => 'same', 'title' => 'Two'],
        ], [], $problems);

        $this->assertSame(['docs.1.slug' => ['Two documents cannot share an address']], $problems->all());
    }

    public function test_a_number_added_to_a_long_address_still_fits_in_120_characters(): void
    {
        $title = str_repeat('a', 130);
        $problems = new ReleaseProblems();
        $given = ReleaseInput::assignSlugs([
            ['id' => null, 'slug' => null, 'title' => $title],
            ['id' => null, 'slug' => null, 'title' => $title],
        ], [], $problems);

        $this->assertSame(120, strlen($given[0]['slug']));
        $this->assertSame(120, strlen($given[1]['slug']));
        $this->assertNotSame($given[0]['slug'], $given[1]['slug']);
        $this->assertStringEndsWith('-2', $given[1]['slug']);
    }

    // ─── lists ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_list_must_be_a_list_and_within_the_limit(): void
    {
        $problems = new ReleaseProblems();
        $this->assertSame([1, 2], ReleaseInput::list([1, 2], 'items', 300, 'changes', $problems));
        $this->assertSame([], ReleaseInput::list([], 'items', 300, 'changes', $problems));
        $this->assertFalse($problems->any());

        foreach ([null, 'x', ['a' => 1], [1 => 'x']] as $bad) {
            $problems = new ReleaseProblems();
            $this->assertNull(ReleaseInput::list($bad, 'items', 300, 'changes', $problems), var_export($bad, true));
            $this->assertSame(['items' => ['Send the changes as a list']], $problems->all());
        }

        $problems = new ReleaseProblems();
        $this->assertNull(ReleaseInput::list(array_fill(0, 301, 1), 'items', 300, 'changes', $problems));
        $this->assertSame(['items' => ['A release can have at most 300 changes']], $problems->all());
    }
}
