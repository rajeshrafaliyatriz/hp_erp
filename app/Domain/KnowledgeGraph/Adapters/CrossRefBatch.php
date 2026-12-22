<?php

namespace App\Domain\KnowledgeGraph\Adapters;

/**
 * One bounded page of `CrossRefRecord`s, cursor-paginated rather than
 * offset-paginated — `nextCursor` is the last row's own sort key (its pk, or
 * `created_date` where the touchpoint has one), so a resumed sync picks up
 * exactly where it left off even if rows were inserted concurrently (unlike
 * `OFFSET`, which shifts under concurrent inserts).
 *
 * `rowsSeen` is the raw SQL window size (always >= count($records)) —
 * needed because a row can be examined and legitimately SKIPPED (a foreign
 * tenant) without becoming a record at all; the sync command's "eligible vs
 * supported vs skipped" report (and the cursor itself) is computed from
 * this, not just from how many records came back.
 *
 * `skipReasons` and `edgeOmissionReasons` are deliberately two SEPARATE
 * lists, not one — found necessary after the first dry-run's own numbers
 * didn't add up: a row with no real G2G tenant is a true skip (no record
 * at all), but a row whose `signal_id` dangles (no corresponding
 * `hpbrain_signals` row to link to) still syncs as a real node, just
 * without that one edge — conflating the two made "skipped=25540" print
 * next to a reason breakdown that summed to 25948.
 */
final class CrossRefBatch
{
    /**
     * @param  list<CrossRefRecord>  $records
     * @param  list<string>  $skipReasons  one entry per row that did NOT become a record, e.g. 'foreign_tenant'
     * @param  list<string>  $edgeOmissionReasons  one entry per record synced WITHOUT an edge it would otherwise have had, e.g. 'dangling_signal_id'
     */
    public function __construct(
        public readonly array $records,
        public readonly ?string $nextCursor,
        public readonly bool $hasMore,
        public readonly int $rowsSeen = 0,
        public readonly array $skipReasons = [],
        public readonly array $edgeOmissionReasons = [],
    ) {
    }

    public static function empty(): self
    {
        return new self([], null, false);
    }

    /** @return array<string, int> skip reason => count */
    public function skipTally(): array
    {
        return self::tally($this->skipReasons);
    }

    /** @return array<string, int> edge-omission reason => count */
    public function edgeOmissionTally(): array
    {
        return self::tally($this->edgeOmissionReasons);
    }

    /** @param list<string> $reasons @return array<string, int> */
    private static function tally(array $reasons): array
    {
        $tally = [];

        foreach ($reasons as $reason) {
            $tally[$reason] = ($tally[$reason] ?? 0) + 1;
        }

        return $tally;
    }
}
