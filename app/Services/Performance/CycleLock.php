<?php

namespace App\Services\Performance;

use Illuminate\Support\Facades\DB;

/**
 * THE LOCK OF A CLOSED REVIEW CYCLE (25 Dec 2026, the owner's "enforce it on the server").
 *
 * The Performance screen has always said a closed cycle is "closed to further changes", but only `launch` ever refused one: a closed cycle's reviews, goals, appraisals, pay revisions, bonus
 * awards, calibration sessions, notes and attachments could still be changed by anybody who could change them before. This is the one question every one of those writes now asks first: is the
 * cycle this row belongs to closed? If it is, the write is refused (HTTP 422, the sentence below, the `{status:0, message}` shape every Performance answer already has) and nothing is written.
 * The way back is `POST /api/performance/cycles/{id}/reopen` (HR and administrators), so closing a cycle is never a one-way door.
 *
 * What this never does:
 *   - it never invents a refusal: no cycle (null, 0), a cycle that does not exist, a cycle that was deleted and a cycle of ANOTHER organisation all answer null, so a row that names a cycle
 *     the caller's organisation does not hold is as free to be written as it always was;
 *   - it never blocks a read, an export or the cycle's own routes (`launch`, `close`, `reopen`): those are not content writes and do not ask here;
 *   - it remembers nothing between calls. One cheap query per question, because a controller object lives as long as the application does (the router keeps one, and so do the tests): a closed
 *     cycle that was reopened a moment ago must be seen as open by the very next request.
 *
 * A write that names several cycles (a bulk over many rows) asks once with all of them and is refused as a whole when ANY of them is closed: all or nothing, never half of a selection.
 */
final class CycleLock
{
    /** The one sentence a write into a closed cycle is refused with. The Performance screen shows it as it shows every other 422. */
    public const MESSAGE = 'This review cycle is closed. Reopen it to make changes.';

    /**
     * The refusal for ONE cycle, or null when the cycle is open (or is not a cycle of this organisation).
     */
    public static function refusal(int $tenant, ?int $cycleId): ?string
    {
        return self::refusalAny($tenant, [$cycleId]);
    }

    /**
     * The refusal for a write that touches several cycles, or null when none of them is closed.
     *
     * `$reviewIds` and `$appraisalIds` name the reviews and the appraisals the write is about, and THEIR cycles count as well: a goal, an appraisal, a pay revision, a bonus, a note or an
     * attachment is stored with a `cycle_id` AND with the review (a pay revision and a bonus also with the appraisal) it is about, and a write must not get past the lock by naming one and not
     * the other. All three lists are read in the same single query, tenant-scoped (a review, an appraisal or a cycle of another organisation is never read), and a null, a zero or a
     * non-numeric entry is simply not asked about.
     *
     * @param  iterable<int|string|null>  $cycleIds      cycles the write is in
     * @param  iterable<int|string|null>  $reviewIds     reviews the write is about (their cycles count too)
     * @param  iterable<int|string|null>  $appraisalIds  appraisals the write is about (their cycles count too)
     */
    public static function refusalAny(int $tenant, iterable $cycleIds, iterable $reviewIds = [], iterable $appraisalIds = []): ?string
    {
        $cycles = self::ids($cycleIds);
        $reviews = self::ids($reviewIds);
        $appraisals = self::ids($appraisalIds);

        if ($tenant <= 0 || ($cycles === [] && $reviews === [] && $appraisals === [])) {
            return null;
        }

        $closed = DB::table('s_performance_cycles')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->where('status', 'closed')
            ->where(function ($query) use ($cycles, $reviews, $appraisals, $tenant) {
                if ($cycles !== []) {
                    $query->orWhereIn('id', $cycles);
                }

                // the cycle of each named review and of each named appraisal, in the same organisation (a removed row still belongs to its cycle, so they are not filtered on deleted_at)
                if ($reviews !== []) {
                    $query->orWhereIn('id', fn ($sub) => $sub->select('cycle_id')
                        ->from('s_performance_reviews')
                        ->where('sub_institute_id', $tenant)
                        ->whereIn('id', $reviews));
                }

                if ($appraisals !== []) {
                    $query->orWhereIn('id', fn ($sub) => $sub->select('cycle_id')
                        ->from('s_performance_appraisals')
                        ->where('sub_institute_id', $tenant)
                        ->whereIn('id', $appraisals));
                }
            })
            ->exists();

        return $closed ? self::MESSAGE : null;
    }

    /**
     * The positive whole numbers of a list, once each: anything else (null, 0, text, a fraction) is not a cycle and is not asked about.
     *
     * @param  iterable<mixed>  $values
     * @return array<int, int>
     */
    private static function ids(iterable $values): array
    {
        $ids = [];

        foreach ($values as $value) {
            if ((is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 0) {
                $ids[(int) $value] = (int) $value;
            }
        }

        return array_values($ids);
    }
}
