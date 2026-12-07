<?php

namespace App\Support\Competency;

/**
 * THE ARITHMETIC OF A WEIGHT PER COMPETENCY GROUP, AND OF THE OVERALL "ROLE FIT %" THAT USES IT (FO8, 7 Dec 2026; decisions DEC5 = A and DEC16 = A).
 *
 * PURE: no database, no clock, no request. The same two functions are what the settings screen shows (`shares`) and what the ranking uses (`weightedFit`), so the number a person types
 * and the number the fit is built from cannot drift apart. Storage is GroupWeightStore, the ranking is RoleFitScores.
 *
 * THE BUCKETS. A bucket is one of the organisation's top groups (a Competency Taxonomy group: Technical, Behavioural ...) or NOT_FILED, the competencies that have no group yet. Real
 * group ids are always above 0, so 0 can never be mistaken for one.
 *
 * THE RULES (every one of them has a test; DEC5: "with no weights saved every group counts equally"):
 *  1. Nothing typed for any bucket: every bucket counts equally (100 / n).
 *  2. A number typed for a group is a RELATIVE weight, never a block: the screen does not insist on a total. A bucket with no number (and NOT_FILED, which cannot be typed) shares equally
 *     what is left of 100 after the typed numbers - BUT NEVER LESS THAN AN EQUAL SHARE (100 / n). 7 Dec 2026, owner: "unfiled competencies cannot disappear from scoring". Typed 20 and 30 for
 *     two of three buckets: the third gets the 50 that is left. Typed 40 for one of three: what is left (30 each) is below an equal share, so the other two get 33.3 and the typed one 33.3.
 *  3. When the typed numbers already add up to 100 or more nothing is left, so the buckets with no number keep an EQUAL SHARE (100 / n) and the typed numbers are scaled into the rest in
 *     proportion (typed 60 and 40 with Not filed in play: Not filed 33.3, the two groups 40 and 26.7). A bucket with no number is never at 0: it is never given a share silently either - the
 *     answer says what each bucket got, so the screen can say it too.
 *  4. When every bucket has a number, they are scaled to a total of exactly 100 (typed 20 and 30 count as 40 and 60). When every bucket has a number and all of them are 0, that is read as
 *     "no weights": equal. (A bucket with no number - Not filed always is one - takes what is left, so zeros beside it leave it everything.)
 *  5. A negative, empty or non-numeric entry is "nothing typed". Nothing here ever divides by zero.
 *
 * THE FIT. Each bucket's fit is the plain mean of the requirement ratios in it (the same ratios RoleFit has always averaged: min(level / required, 1)). The overall fit is the mean of
 * the bucket fits weighted by the shares, over the buckets that have at least one MEASURED requirement. A bucket with nothing measured is LEFT OUT - it is not a zero - and the shares of
 * the others are scaled to 100 again, which is what `weights_used` reports. A person with nothing measured in any bucket has no fit (null), exactly as today.
 */
final class GroupWeights
{
    /** The bucket of competencies that are filed under no group. */
    public const NOT_FILED = 0;

    public const NOT_FILED_LABEL = 'Not filed';

    /** How many decimals a number typed for a group keeps. */
    public const DECIMALS = 2;

    /**
     * What each bucket counts for, as percentages that add up to 100 (up to float rounding) whenever there is at least one bucket.
     *
     * @param  list<int|string>  $buckets  every bucket that takes part; NOT_FILED is allowed once; repeats are ignored
     * @param  array<int|string, mixed>  $typed  group id => what was typed for it (absent, null, '', a negative or non-numeric entry = nothing typed). NOT_FILED is never read from here.
     * @return array<int, float>  bucket => percent, in the order the buckets were given
     */
    public static function shares(array $buckets, array $typed): array
    {
        $buckets = array_values(array_unique(array_map('intval', $buckets)));
        $n = count($buckets);
        if ($n === 0) {
            return [];
        }

        $set = [];
        $unset = [];
        foreach ($buckets as $bucket) {
            $value = $bucket === self::NOT_FILED ? null : self::number($typed[$bucket] ?? null);
            $value === null ? $unset[] = $bucket : $set[$bucket] = $value;
        }

        $sum = array_sum($set);
        $out = [];

        // rules 1 and 4: nothing typed, or only zeros and nothing left to share -> equal
        if ($set === [] || ($unset === [] && $sum <= 0.0)) {
            foreach ($buckets as $bucket) {
                $out[$bucket] = 100.0 / $n;
            }

            return $out;
        }

        // every bucket has a number: scale them to exactly 100
        if ($unset === []) {
            foreach ($buckets as $bucket) {
                $out[$bucket] = $set[$bucket] / $sum * 100.0;
            }

            return $out;
        }

        // rules 2 and 3: some have no number. Each of them counts for what is left of 100 - never for less than an equal share - and the typed numbers are scaled into whatever that leaves.
        $each = max(max(0.0, 100.0 - $sum) / count($unset), 100.0 / $n);
        $room = 100.0 - count($unset) * $each;
        foreach ($buckets as $bucket) {
            $out[$bucket] = isset($set[$bucket]) ? ($sum > 0.0 ? $set[$bucket] / $sum * $room : 0.0) : $each;
        }

        return $out;
    }

    /** A usable weight (finite, not negative) or null. Strings that are numbers count; '' and anything else does not. */
    public static function number(mixed $value): ?float
    {
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '' || ! is_numeric($value)) {
                return null;
            }
        }
        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            return null;
        }

        $float = (float) $value;

        return (is_finite($float) && $float >= 0.0) ? $float : null;
    }

    /**
     * The overall fit of one person for one role.
     *
     * @param  array<int, list<float>>  $ratiosByBucket  bucket => the requirement ratios MEASURED in it (a requirement nobody has rated is not in the list at all)
     * @param  array<int, float>  $shares  from shares(): every bucket that takes part, whether or not anything is measured in it
     * @return array{score: ?float, used: list<array{bucket: int, share: float, weight: float, fit: float, measured: int}>, left_out: list<int>}
     *         score: the weighted fit (0..1), null when nothing counts; used: the buckets that were averaged, `weight` being their share scaled to 100 over the buckets used;
     *         left_out: the buckets with nothing measured
     */
    public static function weightedFit(array $ratiosByBucket, array $shares): array
    {
        $used = [];
        $leftOut = [];

        foreach ($shares as $bucket => $share) {
            $ratios = $ratiosByBucket[$bucket] ?? [];
            if ($ratios === []) {
                $leftOut[] = (int) $bucket;
                continue;
            }
            $used[(int) $bucket] = ['bucket' => (int) $bucket, 'share' => (float) $share, 'fit' => array_sum($ratios) / count($ratios), 'measured' => count($ratios)];
        }

        // a bucket with measured ratios that the shares do not know can never be lost silently: it takes part with a share of 0 and says so
        foreach ($ratiosByBucket as $bucket => $ratios) {
            if ($ratios !== [] && ! isset($used[(int) $bucket]) && ! array_key_exists((int) $bucket, $shares)) {
                $used[(int) $bucket] = ['bucket' => (int) $bucket, 'share' => 0.0, 'fit' => array_sum($ratios) / count($ratios), 'measured' => count($ratios)];
            }
        }

        $total = 0.0;
        foreach ($used as $row) {
            $total += $row['share'];
        }

        $score = null;
        $rows = [];
        if ($total > 0.0) {
            $score = 0.0;
            foreach ($used as $row) {
                $score += $row['share'] * $row['fit'];
            }
            $score /= $total;
        }
        foreach ($used as $row) {
            $rows[] = [
                'bucket' => $row['bucket'],
                'share' => $row['share'],
                'weight' => $total > 0.0 ? $row['share'] / $total * 100.0 : 0.0,
                'fit' => $row['fit'],
                'measured' => $row['measured'],
            ];
        }

        return ['score' => $score, 'used' => $rows, 'left_out' => $leftOut];
    }
}
