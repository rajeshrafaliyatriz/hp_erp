<?php

namespace App\Services\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Support\Facades\DB;

/**
 * HOW MANY SCORECARDS A CANDIDATE'S INTERVIEWS HAVE, by the one definition (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4).
 *
 * Written so that the candidate pack's HR counts can follow the scorecard without this slice editing the pack (CandidatePack.php is slice S3's file in this wave). Today the pack counts EVERY row
 * of the feedback table for the candidate (`scorecardsBlock()`) and hands the count of a panel to its latest interview (`feedbackCounts()`: "a scorecard has no interview of its own"). Both are
 * wrong now that a scorecard has an author and an interview: a draft is not a scorecard, a hiring decision row is not one, an old row with no author is not one, and the count belongs to the
 * interview the scorecard was written for.
 *
 *   A SCORECARD HERE is a row that has a participant (an author) AND `submitted_at` (it is in), not deleted, of this candidate in this organisation.
 *
 * THE CALL SITES (to be wired by the lead, in CandidatePack, once slice S3 has handed the file back; nothing in this wave calls this class):
 *   - `scorecardsBlock($applicationId, $tenantId)`  ->  `InterviewScorecardStats::block($applicationId, $tenantId)`   (`available`, `count` of scorecards, `old` rows without an author)
 *   - `feedbackCounts(...)`                          ->  `InterviewScorecardStats::submittedByInterview($applicationId, $tenantId) ?? <the old count>`  (interview id => scorecards)
 * Both answer null / the old shape on a host that cannot say (it has not run the two database updates), so the pack keeps what it counts today there.
 */
final class InterviewScorecardStats
{
    private const TABLE = 'talent_evaluation_form';

    /**
     * Submitted scorecards per interview of one candidate: `[interview id => count]`. An interview with none is absent. Null when this host cannot say who wrote what.
     *
     * @return array<int, int>|null
     */
    public static function submittedByInterview(int $applicationId, int $tenantId): ?array
    {
        if (! InterviewFeedbackState::ready() || ! RecordSchema::hasColumn(self::TABLE, 'interview_id')) {
            return null;
        }

        $out = [];

        foreach (self::submitted($applicationId, $tenantId)->get(['interview_id']) as $row) {
            if ($row->interview_id !== null) {
                $out[(int) $row->interview_id] = ($out[(int) $row->interview_id] ?? 0) + 1;
            }
        }

        return $out;
    }

    /**
     * The HR pack's scorecard block: `count` is the scorecards that are IN (an author, submitted); `old` is the feedback rows from before scorecards had an author (not hiring decisions);
     * `available` says the host keeps feedback at all. On a host that cannot say, `count` is every row (what the pack has always counted) and `old` is 0.
     *
     * @return array{available: bool, count: int, old: int}
     */
    public static function block(int $applicationId, int $tenantId): array
    {
        if (! RecordSchema::hasTable(self::TABLE)) {
            return ['available' => false, 'count' => 0, 'old' => 0];
        }

        if (! InterviewFeedbackState::ready()) {
            $all = DB::table(self::TABLE)->where('candidate_id', $applicationId)->where('sub_institute_id', $tenantId);

            if (RecordSchema::hasColumn(self::TABLE, 'deleted_at')) {
                $all->whereNull('deleted_at');
            }

            return ['available' => true, 'count' => (int) $all->count(), 'old' => 0];
        }

        $old = DB::table(self::TABLE)->where('candidate_id', $applicationId)->where('sub_institute_id', $tenantId)->whereNull('participant_id')
            ->where(fn ($decision) => $decision->whereNull('recommendation')->orWhere('recommendation', 'not like', 'decision:%'));

        if (RecordSchema::hasColumn(self::TABLE, 'deleted_at')) {
            $old->whereNull('deleted_at');
        }

        return ['available' => true, 'count' => (int) self::submitted($applicationId, $tenantId)->count(), 'old' => (int) $old->count()];
    }

    /** The query of this candidate's submitted scorecards. */
    private static function submitted(int $applicationId, int $tenantId): \Illuminate\Database\Query\Builder
    {
        $query = DB::table(self::TABLE)
            ->where('candidate_id', $applicationId)
            ->where('sub_institute_id', $tenantId)
            ->whereNotNull('participant_id')
            ->whereNotNull('submitted_at');

        if (RecordSchema::hasColumn(self::TABLE, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query;
    }
}
