<?php

namespace App\Services\Talent;

use Illuminate\Support\Facades\DB;

/**
 * THE INTEGRITY HINTS OF A SITTING (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b): how many times the candidate's page lost focus ("left the page") and how many times something
 * was pasted into an answer. Two counters on the sitting (`focus_losses`, `pastes`, from `2027_02_04_130000_add_assessment_integrity`), moved by the candidate's browser through
 * `POST /api/candidate-assessment/{token}/signal`.
 *
 * ── A HINT IS NEVER A VERDICT ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A browser can be made to lie, and an honest one loses focus for a hundred honest reasons (a notification, a phone call, a second screen). So the counters are for a PERSON to read, beside the
 * result, and nothing here or anywhere else fails, rejects, holds back, lowers or delays anybody because of them. The candidate is told on the Start screen, in plain words, that both are recorded
 * and why. The interviewer audience of the candidate pack never sees them.
 *
 * ── HOW A COUNTER MOVES ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * ONE atomic UPDATE (`SET col = CASE WHEN col + n > 999 THEN 999 ELSE col + n END`; `LEAST()` does not exist in sqlite, and a CASE runs the same on MariaDB 10.1), so two signals that arrive
 * together are both counted and a counter never goes past 999 (the column is a SMALLINT UNSIGNED; a flag that says "999" and one that says "40,000" read the same to a person). It moves ONLY while
 * the sitting is started and has not been handed in, replaced by a retake or removed; any other signal is dropped without a word, and a host that has not run the migration drops them all.
 */
final class AssessmentIntegrity
{
    public const LEFT_PAGE = 'left_page';

    public const PASTED = 'pasted';

    /** The signal type the browser sends => the column that counts it. */
    public const COLUMNS = [self::LEFT_PAGE => 'focus_losses', self::PASTED => 'pastes'];

    /** No counter ever shows more than this. */
    public const CAP = 999;

    /** The most one signal can add (the browser batches a few events into one call). */
    public const MAX_PER_SIGNAL = 20;

    /** @return list<string> the signal types the browser may send */
    public static function types(): array
    {
        return array_keys(self::COLUMNS);
    }

    /**
     * Add to one counter of a sitting. True when a counter moved, false when the signal was dropped (not started, handed in, replaced, removed, a host without the columns, an unknown type). The
     * answer to the browser never depends on it.
     *
     * @param  object  $sitting  a row of `talent_candidate_assessments` (its id and organisation are read)
     */
    public static function record(object $sitting, string $type, int $count = 1): bool
    {
        $column = self::COLUMNS[$type] ?? null;

        if ($column === null || ! RoundSchema::integrity()) {
            return false;
        }

        $by = max(1, min(self::MAX_PER_SIGNAL, $count));

        $query = DB::table(RoundSchema::SITTINGS)
            ->where('id', $sitting->id)
            ->where('sub_institute_id', $sitting->sub_institute_id)
            ->where('status', CandidateAssessmentService::STATUS_STARTED)
            ->whereNull('submitted_at')
            ->whereNull('deleted_at');

        if (RoundSchema::sittings()) {
            $query->whereNull('superseded_at');
        }

        // $column comes from the fixed list above and $by is an integer: nothing the browser sent is in the statement
        $limit = self::CAP;

        return $query->update([$column => DB::raw("CASE WHEN {$column} + {$by} > {$limit} THEN {$limit} ELSE {$column} + {$by} END")]) > 0;
    }

    /**
     * The two counters of a sitting row (zeros when the host has not the columns or the row carries none).
     *
     * @return array{left_page: int, pasted: int}
     */
    public static function figures(?object $sitting): array
    {
        return [
            self::LEFT_PAGE => max(0, (int) ($sitting->focus_losses ?? 0)),
            self::PASTED => max(0, (int) ($sitting->pastes ?? 0)),
        ];
    }
}
