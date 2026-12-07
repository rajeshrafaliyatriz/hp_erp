<?php

namespace App\Services\Competency;

use App\Support\Competency\UsableRatings;
use Illuminate\Support\Facades\DB;

/**
 * WHO RATED, AND WHEN - the two facts ProficiencyService::rollUp does not return and that FO1b (self-ratings) and FO1c (stale ratings) need.
 *
 * The level of a competency is a weighted mean over its MEASURED items (ProficiencyService, unchanged, still the only place a level is computed). This class reads, for the very same
 * ratings, how many of them there are, how many are the person's own (EngineRules::isSelfRating - the QF29 rule) and the date of the newest. It is read ONLY when a switch is on, so
 * with every switch off the engine runs exactly the queries it always ran.
 *
 * A rating is "behind the level" when the rating row exists in this organisation, belongs to a KASBA item of this organisation that sits under the competency, and the item has a weight
 * above 0 (an item of weight 0 adds nothing to the level, so it cannot make the level self-rated or recent). That is the same set of rows rollUp() and rollUpMany() fold.
 */
final class EngineEvidence
{
    /** Users per query, so one organisation of thousands never builds a statement the database refuses. */
    private const CHUNK = 400;

    /**
     * @param  list<int>  $userIds
     * @param  list<int>  $competencyIds
     * @return array<int, array<int, array{rated:int, self:int, self_only:bool, newest:?string}>> user id => competency id => facts (only pairs with at least one rating behind the level)
     */
    public function load(int $tenant, array $userIds, array $competencyIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        $competencyIds = array_values(array_unique(array_map('intval', $competencyIds)));

        if ($userIds === [] || $competencyIds === []) {
            return [];
        }

        $out = [];

        foreach (array_chunk($userIds, self::CHUNK) as $users) {
            foreach (array_chunk($competencyIds, self::CHUNK) as $competencies) {
                // X1: a rating marked as test data is not evidence of anything (it stays on file; see UsableRatings).
                $rows = UsableRatings::scope(DB::table('competency_kasba_rating as r'), 'r')
                    ->join('competency_kasba_item as i', 'i.id', '=', 'r.kasba_item_id')
                    ->where('r.sub_institute_id', $tenant)
                    ->where('i.sub_institute_id', $tenant)
                    ->whereIn('r.user_id', $users)
                    ->whereIn('i.competency_id', $competencies)
                    ->whereNotNull('r.rating')
                    ->where('i.weight', '>', 0)
                    ->get(['r.user_id', 'i.competency_id', 'r.source', 'r.assessor_id', 'r.rated_at']);

                foreach ($rows as $row) {
                    $uid = (int) $row->user_id;
                    $cid = (int) $row->competency_id;
                    $fact = $out[$uid][$cid] ?? ['rated' => 0, 'self' => 0, 'self_only' => false, 'newest' => null];

                    $fact['rated']++;
                    $fact['self'] += EngineRules::isSelfRating($row->source, $row->assessor_id, $uid) ? 1 : 0;

                    $at = $row->rated_at === null ? null : (string) $row->rated_at;
                    if ($at !== null && ($fact['newest'] === null || $at > $fact['newest'])) {
                        $fact['newest'] = $at;
                    }

                    $out[$uid][$cid] = $fact;
                }
            }
        }

        foreach ($out as $uid => $perCompetency) {
            foreach ($perCompetency as $cid => $fact) {
                $out[$uid][$cid]['self_only'] = $fact['rated'] > 0 && $fact['self'] === $fact['rated'];
            }
        }

        return $out;
    }
}
