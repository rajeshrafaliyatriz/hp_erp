<?php

namespace Tests\Unit;

use App\Services\TaskManagement\DutyMatcher;
use PHPUnit\Framework\TestCase;

/**
 * S1 / duty matcher (30 Dec 2026): text in, ranked duty ids out. PURE, so no Laravel boot and no database. Every sentence below is invented; none is taken from a real task or duty.
 */
class DutyMatcherTest extends TestCase
{
    /** Four invented duties of an invented payroll clerk. */
    private function duties(): array
    {
        return [
            ['id' => 11, 'task' => 'Prepare the monthly payroll'],
            ['id' => 12, 'task' => 'Prepare the monthly payroll summary for the finance team'],
            ['id' => 13, 'task' => 'Answer staff questions about leave balances'],
            ['id' => 14, 'task' => 'File supplier invoices in the shared drive'],
        ];
    }

    public function test_an_exact_title_scores_one_and_comes_first(): void
    {
        $ranked = DutyMatcher::rank("  PREPARE the   monthly\tpayroll ", $this->duties());

        $this->assertSame(['id' => 11, 'score' => 1.0, 'exact' => true], $ranked[0]);
        // the longer duty shares all three words but is not the same text: below 1, not exact, second
        $this->assertSame(12, $ranked[1]['id']);
        $this->assertFalse($ranked[1]['exact']);
        $this->assertGreaterThan(0.0, $ranked[1]['score']);
        $this->assertLessThan(1.0, $ranked[1]['score']);
        $this->assertCount(2, $ranked, 'the duties that share no word are not listed');
    }

    public function test_plural_and_tense_are_folded_the_same_way_on_both_sides(): void
    {
        $this->assertSame(DutyMatcher::tokens('prepare report'), DutyMatcher::tokens('preparing reports'));
        $this->assertSame(DutyMatcher::tokens('prepared reports'), DutyMatcher::tokens('prepares report'));
        $this->assertSame(DutyMatcher::tokens('policy'), DutyMatcher::tokens('policies'));
        $this->assertSame(DutyMatcher::tokens('apply'), DutyMatcher::tokens('applied'));
        $this->assertSame(DutyMatcher::tokens('plan'), DutyMatcher::tokens('planned'));
        $this->assertSame(['report'], DutyMatcher::tokens('report reports reporting'), 'each stem once');

        // folded words rank as the same sentence, though the texts are not EQUAL
        $this->assertSame([['id' => 1, 'score' => 1.0, 'exact' => false]], DutyMatcher::rank('Preparing reports', [['id' => 1, 'task' => 'Prepare report']]));
    }

    public function test_small_words_are_ignored(): void
    {
        $this->assertSame(['review', 'budget', 'year'], DutyMatcher::tokens('The review of the budget, for the year!'));
        $this->assertEqualsCanonicalizing(DutyMatcher::tokens('budget review'), DutyMatcher::tokens('A review OF the budget'), 'the same two stems, in the order of the text');
    }

    public function test_a_rarer_shared_word_counts_more_than_a_common_one(): void
    {
        $duties = [
            ['id' => 1, 'task' => 'Review contracts'],
            ['id' => 2, 'task' => 'Review invoices'],
            ['id' => 3, 'task' => 'Review stock'],
            ['id' => 4, 'task' => 'Audit payroll'],
        ];

        // every duty shares exactly one word with the title and has two words; "review" is in three duties, "payroll" in one
        $ranked = DutyMatcher::rank('Review payroll', $duties);

        $this->assertSame([4, 1, 2, 3], array_column($ranked, 'id'));
        $this->assertGreaterThan($ranked[1]['score'], $ranked[0]['score']);
        $this->assertSame($ranked[1]['score'], $ranked[3]['score'], 'the three duties that share the common word tie');
    }

    public function test_a_title_without_any_stem_matches_nothing(): void
    {
        $this->assertSame([], DutyMatcher::rank('', $this->duties()));
        $this->assertSame([], DutyMatcher::rank('   ', $this->duties()));
        $this->assertSame([], DutyMatcher::rank('the of and to', $this->duties()));
        $this->assertSame([], DutyMatcher::rank('!!! ... ???', $this->duties()));
        $this->assertSame([], DutyMatcher::rank('a 7 x', $this->duties()), 'a lone letter or digit is not a word');
        $this->assertSame([], DutyMatcher::rank('payroll', []), 'no candidate duties');
        $this->assertSame([], DutyMatcher::suggest('the of', $this->duties(), 0.0));
    }

    public function test_ties_are_ordered_by_exactness_then_id_whatever_the_input_order(): void
    {
        $duties = [
            ['id' => 30, 'task' => 'Prepare monthly report'],
            ['id' => 20, 'task' => 'Prepare monthly report.'],
            ['id' => 25, 'task' => 'prepare   MONTHLY report'],
            ['id' => 40, 'task' => 'Order office chairs'],
        ];
        $title = 'Prepare monthly report';

        // all three score 1; 25 and 30 read the same as the title (after lower case and one space), 20 only has the same words
        $expected = [['id' => 25, 'score' => 1.0, 'exact' => true], ['id' => 30, 'score' => 1.0, 'exact' => true], ['id' => 20, 'score' => 1.0, 'exact' => false]];
        $this->assertSame($expected, DutyMatcher::rank($title, $duties));
        $this->assertSame($expected, DutyMatcher::rank($title, array_reverse($duties)));
        $this->assertSame($expected, DutyMatcher::rank($title, [$duties[2], $duties[3], $duties[0], $duties[1]]));
        $this->assertSame($expected, DutyMatcher::rank($title, [...$duties, ['id' => 30, 'task' => 'Something else'], 'not a duty', ['task' => 'No id']]), 'a repeated id counts once, a row that is no duty is skipped');
    }

    public function test_suggest_keeps_what_reaches_the_threshold_up_to_the_limit(): void
    {
        $duties = [
            ['id' => 1, 'task' => 'Prepare monthly payroll report'],
            ['id' => 2, 'task' => 'Prepare monthly payroll'],
            ['id' => 3, 'task' => 'Prepare budget'],
            ['id' => 4, 'task' => 'Order office chairs'],
        ];
        $title = 'Prepare monthly payroll report for the finance team';

        $this->assertSame([1, 2, 3], array_column(DutyMatcher::rank($title, $duties), 'id'));
        $this->assertSame([1, 2], array_column(DutyMatcher::suggest($title, $duties, 0.5), 'id'), 'the third scores below 0.5');
        $this->assertSame([1], array_column(DutyMatcher::suggest($title, $duties, 0.5, 1), 'id'));
        $this->assertSame([1, 2, 3], array_column(DutyMatcher::suggest($title, $duties, 0.0, 10), 'id'));
        $this->assertSame([1, 2], array_column(DutyMatcher::suggest($title, $duties, 0.0, 2), 'id'));
        $this->assertSame([], DutyMatcher::suggest($title, $duties, 0.99));
        $this->assertSame([], DutyMatcher::suggest($title, $duties, 0.0, 0));
        // the score is what rank() says it is, and a score equal to the threshold is kept
        $second = DutyMatcher::rank($title, $duties)[1]['score'];
        $this->assertSame([1, 2], array_column(DutyMatcher::suggest($title, $duties, $second), 'id'));
    }

    public function test_a_duty_without_stems_never_matches(): void
    {
        $duties = [
            ['id' => 1, 'task' => 'the of and'],
            ['id' => 2, 'task' => ''],
            ['id' => 3, 'task' => '!!!'],
            ['id' => 4, 'task' => 'Prepare report'],
            ['id' => 5],
        ];

        $this->assertSame([['id' => 4, 'score' => 1.0, 'exact' => true]], DutyMatcher::rank('prepare report', $duties));
        // even a title that is the very same text as such a duty does not match it
        $this->assertSame([], DutyMatcher::rank('the of and', $duties));
        $this->assertSame([], DutyMatcher::rank('!!!', $duties));
    }

    public function test_unicode_text_does_not_crash(): void
    {
        $this->assertSame('école été', DutyMatcher::normalise("  ÉCOLE\u{00A0}\u{00A0}ÉTÉ \n"));
        $this->assertSame(DutyMatcher::tokens('Réunion équipes'), DutyMatcher::tokens('RÉUNION ÉQUIPE'));

        $duties = [['id' => 1, 'task' => 'પગાર તૈયાર કરો'], ['id' => 2, 'task' => '月次レポートを作成する'], ['id' => 3, 'task' => 'Send the 📊 report — today']];
        foreach (['પગાર તૈયાર કરો', '月次レポートを作成する', 'Send the 📊 report — today', "a broken \xC3\x28 byte"] as $i => $title) {
            $ranked = DutyMatcher::rank($title, $duties);
            if ($i < 3) {
                $this->assertSame(['id' => $i + 1, 'score' => 1.0, 'exact' => true], $ranked[0], 'the same text on both sides matches whatever the script');
            }
            $this->assertIsString(DutyMatcher::normalise($title));
            $this->assertIsArray(DutyMatcher::tokens($title));
        }
        $this->assertSame([], DutyMatcher::rank("\xFF\xFE", $duties));
    }

    public function test_normalise_folds_case_and_white_space(): void
    {
        $this->assertSame('hello world', DutyMatcher::normalise("  Hello \t\n WORLD  "));
        $this->assertSame('', DutyMatcher::normalise(" \t\n"));
        $this->assertSame('it is', DutyMatcher::normalise('It   IS'));
    }

    public function test_a_title_word_that_no_duty_uses_costs_little(): void
    {
        // one candidate: every duty word weighs ln 2; "acme" and "corp" are in no duty and count a quarter each, so 4 / (2 + 0.5 + 2) = 0.8889 (a full weight would give 4 / 6 = 0.6667)
        $this->assertSame(0.8889, DutyMatcher::rank('Prepare payroll for Acme Corp', [['id' => 1, 'task' => 'Prepare payroll']])[0]['score']);
    }

    public function test_stems_stay_at_three_letters_or_more_and_spare_ss_us_and_is_words(): void
    {
        $this->assertSame(['status', 'process', 'analysis', 'bus'], DutyMatcher::tokens('status processes analysis bus'));
        $this->assertSame(['string', 'king', 'thing'], DutyMatcher::tokens('string king thing'));
        $this->assertSame(['used'], DutyMatcher::tokens('used'));
        $this->assertSame(['q3', '2026', 'plan'], DutyMatcher::tokens('Q3 2026 plan 5 a x'), 'digits stay, a lone digit or letter does not');
    }
}
