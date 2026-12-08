<?php

namespace Tests\Feature;

use App\Support\Competency\GroupWeights;
use PHPUnit\Framework\TestCase;

/**
 * The arithmetic of a weight per competency group and of the overall fit built from it (FO8, 7 Dec 2026; DEC5 = A: "with no weights saved every group counts equally").
 *
 * PURE: GroupWeights has no database, so these are plain unit tests. Every expected number was worked out by hand and is written next to its test, not read off the code. The buckets are
 * group ids (10, 20, 30) and 0 for "Not filed" (the competencies that have no group).
 */
class GroupWeightsArithmeticTest extends TestCase
{
    private const NF = GroupWeights::NOT_FILED;

    private function assertShares(array $expected, array $actual, string $why = ''): void
    {
        $this->assertSame(array_keys($expected), array_keys($actual), $why . ' (the buckets, in order)');
        foreach ($expected as $bucket => $share) {
            $this->assertEqualsWithDelta($share, $actual[$bucket], 0.0001, $why . ' bucket ' . $bucket);
        }
        $this->assertEqualsWithDelta(100.0, array_sum($actual), 0.0001, $why . ': the shares add up to 100');
    }

    // ------------------------------------------------------------------ shares

    public function test_nothing_typed_means_every_bucket_counts_equally(): void
    {
        $this->assertShares([10 => 100 / 3, 20 => 100 / 3, 30 => 100 / 3], GroupWeights::shares([10, 20, 30], []));
        $this->assertShares([10 => 50.0, 0 => 50.0], GroupWeights::shares([10, self::NF], []), 'a group and Not filed');
        $this->assertShares([10 => 100.0], GroupWeights::shares([10], []), 'one bucket is the whole');
        $this->assertSame([], GroupWeights::shares([], [10 => 40]), 'no buckets, no shares - and no division by zero');
    }

    public function test_a_bucket_with_no_number_shares_what_is_left_equally_and_never_gets_less_than_an_equal_share(): void
    {
        // typed 40 for one of three: what is left (30 each) is below an equal share (33.3), so the equal share wins and the typed number is scaled into the rest: all three count the same
        $this->assertShares([10 => 100 / 3, 20 => 100 / 3, 30 => 100 / 3], GroupWeights::shares([10, 20, 30], [10 => 40]));
        // typed 20 for one of FOUR: what is left (80 / 3 = 26.7 each) is above an equal share (25), so it stays as it always was
        $this->assertShares([10 => 20.0, 20 => 80 / 3, 30 => 80 / 3, 40 => 80 / 3], GroupWeights::shares([10, 20, 30, 40], [10 => 20]));
        // typed 20 and 30 (total 50) with Not filed in play: Not filed takes the 50 that is left, and a number can never be typed for it
        $this->assertShares([10 => 20.0, 20 => 30.0, 0 => 50.0], GroupWeights::shares([10, 20, self::NF], [10 => 20, 20 => 30, self::NF => 80]), 'a number for Not filed is ignored');
        // a typed zero is a real number: that group counts for nothing and the rest share the 100
        $this->assertShares([10 => 0.0, 20 => 50.0, 30 => 50.0], GroupWeights::shares([10, 20, 30], [10 => 0]));
    }

    public function test_numbers_that_fill_the_total_are_scaled_and_the_rest_keeps_an_equal_share_never_zero(): void
    {
        // every group typed: 20 and 30 count as 40 and 60
        $this->assertShares([10 => 40.0, 20 => 60.0], GroupWeights::shares([10, 20], [10 => 20, 20 => 30]));
        // typed 60 and 60 with a third group left blank: 120 is over the total, so the two are scaled to 50 / 50 and the blank one counts for 0 (the answer says so; nothing is taken from a typed number)
        $this->assertShares([10 => 100 / 3, 20 => 100 / 3, 30 => 100 / 3], GroupWeights::shares([10, 20, 30], [10 => 60, 20 => 60]));
        // exactly 100 typed: the blank bucket (here Not filed) keeps an equal share, 33.3, and 70 / 30 are scaled into the other 66.7
        $this->assertShares([10 => 70 * 2 / 3, 20 => 30 * 2 / 3, self::NF => 100 / 3], GroupWeights::shares([10, 20, self::NF], [10 => 70, 20 => 30]));
        // 99 typed: what is left (1) would make Not filed vanish; it keeps an equal share instead
        $this->assertShares([10 => 100 / 3, 20 => 100 / 3, self::NF => 100 / 3], GroupWeights::shares([10, 20, self::NF], [10 => 99, 20 => 99]));
    }

    public function test_all_zero_numbers_never_divide_by_zero_and_read_as_no_weights(): void
    {
        $this->assertShares([10 => 50.0, 20 => 50.0], GroupWeights::shares([10, 20], [10 => 0, 20 => 0]));
        $this->assertShares([10 => 50.0, 20 => 50.0], GroupWeights::shares([10, 20], [10 => '0', 20 => 0.0]));
    }

    public function test_an_entry_that_is_not_a_usable_number_is_nothing_typed(): void
    {
        // negative, empty, text, infinite and null: all "nothing typed" -> equal
        $this->assertShares([10 => 25.0, 20 => 25.0, 30 => 25.0, 40 => 25.0], GroupWeights::shares([10, 20, 30, 40], [10 => -5, 20 => '', 30 => 'abc', 40 => null]));
        $this->assertNull(GroupWeights::number(INF));
        $this->assertNull(GroupWeights::number(true));
        $this->assertNull(GroupWeights::number([]));
        $this->assertSame(12.5, GroupWeights::number('12.5'));
        $this->assertSame(0.0, GroupWeights::number(0));
        // repeats among the buckets are ignored
        $this->assertShares([10 => 50.0, 20 => 50.0], GroupWeights::shares([10, 20, 10], []));
    }

    // ------------------------------------------------------------------ the weighted fit

    public function test_the_weighted_fit_is_the_weighted_mean_of_the_group_means(): void
    {
        // A (share 50): ratios 1.0 and 0.5 -> mean 0.75. B (share 30): 0.6. C (share 20): nothing measured -> left out.
        // used shares 50 + 30 = 80 -> (50 * 0.75 + 30 * 0.6) / 80 = 55.5 / 80 = 0.69375; scaled to 100 over the groups used: A 62.5, B 37.5
        $fit = GroupWeights::weightedFit([10 => [1.0, 0.5], 20 => [0.6]], [10 => 50.0, 20 => 30.0, 30 => 20.0]);

        $this->assertEqualsWithDelta(0.69375, $fit['score'], 0.000001);
        $this->assertSame([30], $fit['left_out']);
        $this->assertCount(2, $fit['used']);
        $this->assertSame(10, $fit['used'][0]['bucket']);
        $this->assertEqualsWithDelta(62.5, $fit['used'][0]['weight'], 0.0001);
        $this->assertEqualsWithDelta(0.75, $fit['used'][0]['fit'], 0.0001);
        $this->assertSame(2, $fit['used'][0]['measured']);
        $this->assertEqualsWithDelta(37.5, $fit['used'][1]['weight'], 0.0001);
        $this->assertEqualsWithDelta(100.0, array_sum(array_column($fit['used'], 'weight')), 0.0001);
    }

    public function test_a_group_counts_once_however_many_requirements_it_holds(): void
    {
        // the plain mean of all four ratios would be (1 + 1 + 1 + 0.2) / 4 = 0.8; the groups count equally: A = 1.0, B = 0.2 -> 0.6
        $fit = GroupWeights::weightedFit([10 => [1.0, 1.0, 1.0], 20 => [0.2]], GroupWeights::shares([10, 20], []));

        $this->assertEqualsWithDelta(0.6, $fit['score'], 0.000001);
    }

    public function test_nothing_measured_has_no_fit_and_no_division_by_zero(): void
    {
        $none = GroupWeights::weightedFit([], [10 => 50.0, 20 => 50.0]);
        $this->assertNull($none['score']);
        $this->assertSame([], $none['used']);
        $this->assertSame([10, 20], $none['left_out']);

        // the only measured group counts for 0: it takes part with weight 0, there is no fit, and nothing is divided by zero
        $zero = GroupWeights::weightedFit([10 => [0.9]], [10 => 0.0, 20 => 100.0]);
        $this->assertNull($zero['score']);
        $this->assertSame(0.0, $zero['used'][0]['weight']);
        $this->assertSame([20], $zero['left_out']);
    }

    public function test_a_measured_group_the_shares_do_not_know_is_never_dropped_silently(): void
    {
        $fit = GroupWeights::weightedFit([10 => [1.0], 99 => [0.5]], [10 => 100.0]);

        $this->assertEqualsWithDelta(1.0, $fit['score'], 0.000001, 'it counts for 0, so the fit is the known group\'s');
        $this->assertSame([10, 99], array_column($fit['used'], 'bucket'), 'and it is listed, with its weight');
        $this->assertSame(0.0, $fit['used'][1]['weight']);
    }
}
