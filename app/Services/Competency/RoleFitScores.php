<?php

namespace App\Services\Competency;

use App\Support\Competency\GroupWeights;
use Illuminate\Support\Collection;

/**
 * THE FIT OF EACH CANDIDATE FOR ONE ROLE - the one calculation behind GET /competency/role-fit and behind the weights preview (FO8, 7 Dec 2026).
 *
 * This is the loop RoleFitController::rank always ran, MOVED here unchanged so the preview ("what would the weights change?") reads the very same numbers the ranking gives, not a second
 * copy of the arithmetic. With no weighting handed in, every row is exactly the row the controller built before: the same keys, in the same order, with the same values.
 *
 * THE RULES (older ones are the controller's own, kept word for word):
 *  - the fit of one requirement is min(measured / required, 1.0); a requirement nobody has rated is left out of the average, never scored as 0 (CompetencyGapController and ProficiencyService
 *    already hold that rule); a requirement with NO level (NULL or 0) is no bar and is left out whatever the engine switches say (it used to divide by zero);
 *  - with an engine switch on (FO1d), a reading the engine will not call met or short - a self-rated pass, an old rating - is left out too and counted;
 *  - a candidate with nothing measured gets a null fit, not a 0.
 *
 * WITH A WEIGHTING (FO8; only while the organisation's switch is on and the competency groups can be read) the overall fit is the weighted mean over the competency groups instead of the
 * plain mean over the requirements. The plain mean is still reported as `fit_score_unweighted` so a person can see what the weights changed; `weights_used` says what each group counted for
 * for THIS person (the groups with nothing measured are left out and the rest scaled to 100) and `groups_left_out` which those were. See GroupWeights for the arithmetic.
 */
final class RoleFitScores
{
    public function __construct(private readonly ProficiencyService $proficiency)
    {
    }

    /**
     * @param  Collection<int, object>  $required  the role's requirement rows (competency_id, required_proficiency, ...)
     * @param  Collection<int, object>  $candidates  rows with id, first_name, last_name
     * @param  array{bucket_of: array<int,int>, shares: array<int,float>, names: array<int,string>}|null  $weighting  GroupWeightStore::weightingFor() when it was applied; null = the plain mean
     * @return array{rows: list<array<string, mixed>>, no_target: array<int, bool>, switches: ?array}
     *         rows: one per candidate in the order given, NOT sorted; no_target: competency ids of requirements with no level that somebody HAS a rating for; switches: the engine switches when one is on
     */
    public function score(int|string $sid, Collection $required, Collection $candidates, ?array $weighting = null): array
    {
        $competencyIds = $required->pluck('competency_id')->all();

        // FO1d: null (every switch off) = the ranking below exactly as it has always been made; otherwise who rated and when, so a reading the engine will not call met or
        // short (a self-rated pass, an old rating) is left out of the fit instead of lifting it.
        $engineStates = app(EngineStates::class);
        $switches = $engineStates->switchesIfOn((int) $sid);
        $facts = $switches !== null
            ? $engineStates->factsFor((int) $sid, $candidates->pluck('id')->map(fn ($id) => (int) $id)->all(), array_map('intval', $competencyIds))
            : [];
        $today = EngineRules::today();
        $noTargetSkipped = [];   // competency ids of requirements with no level that somebody HAS a rating for - the only case that used to divide by zero

        $rows = [];

        foreach ($candidates as $candidate) {
            $levels = $this->proficiency->rollUp($sid, (int) $candidate->id, $competencyIds);

            $ratios = [];
            $byBucket = [];
            $measuredCount = 0;
            $unreliableCounts = [EngineRules::UNVERIFIED => 0, EngineRules::STALE => 0];

            foreach ($required as $req) {
                $level = $levels[$req->competency_id]['level'] ?? null;

                if ($level === null) {
                    continue; // unmeasured - excluded from the average, not scored as 0
                }

                // A requirement with no level (NULL or 0) is no bar: nobody can fall short of it or fill it, and dividing by it threw DivisionByZeroError (the whole
                // ranking answered 500). It is left out of the fit exactly like an unmeasured one, whatever the switches say.
                if ((int) $req->required_proficiency <= 0) {
                    $noTargetSkipped[(int) $req->competency_id] = true;
                    continue;
                }

                if ($switches !== null) {
                    $state = $engineStates->state(
                        (int) $req->required_proficiency,
                        (float) $level,
                        $facts[(int) $candidate->id][(int) $req->competency_id] ?? null,
                        $switches,
                        $today
                    );
                    if (isset($unreliableCounts[$state])) {
                        $unreliableCounts[$state]++;
                        continue; // unverified or stale: not proof either way, so it neither lifts nor lowers the fit
                    }
                }

                $measuredCount++;
                $ratio = min($level / (float) $req->required_proficiency, 1.0);
                $ratios[] = $ratio;
                if ($weighting !== null) {
                    $byBucket[$weighting['bucket_of'][(int) $req->competency_id] ?? GroupWeights::NOT_FILED][] = $ratio;
                }
            }

            $row = [
                'user_id'         => (int) $candidate->id,
                'name'            => trim(($candidate->first_name ?? '') . ' ' . ($candidate->last_name ?? '')),
                'fit_score'       => $ratios !== [] ? round(array_sum($ratios) / count($ratios), 4) : null,
                'measured_count'  => $measuredCount,
                'required_count'  => $required->count(),
            ] + ($switches === null ? [] : [
                // only while a switch is on
                'unverified_count' => $unreliableCounts[EngineRules::UNVERIFIED],
                'stale_count'      => $unreliableCounts[EngineRules::STALE],
            ]);

            if ($weighting !== null) {
                $weighted = GroupWeights::weightedFit($byBucket, $weighting['shares']);
                $row['fit_score_unweighted'] = $row['fit_score'];
                $row['fit_score'] = $weighted['score'] !== null ? round($weighted['score'], 4) : null;
                $row['weights_used'] = array_map(fn (array $u) => [
                    'group_id' => $u['bucket'] === GroupWeights::NOT_FILED ? null : $u['bucket'],
                    'group'    => $weighting['names'][$u['bucket']] ?? GroupWeights::NOT_FILED_LABEL,
                    'weight'   => round($u['weight'], 2),
                    'fit'      => round($u['fit'], 4),
                    'measured' => $u['measured'],
                ], $weighted['used']);
                // only the groups THIS ROLE has requirements in can be "left out"; a group the role never uses is not part of its fit at all
                $roleBuckets = array_flip(array_map('intval', $weighting['bucket_of']));
                $row['groups_left_out'] = array_values(array_map(fn (int $bucket) => [
                    'group_id' => $bucket === GroupWeights::NOT_FILED ? null : $bucket,
                    'group'    => $weighting['names'][$bucket] ?? GroupWeights::NOT_FILED_LABEL,
                ], array_filter($weighted['left_out'], fn (int $bucket) => isset($roleBuckets[$bucket]))));
            }

            $rows[] = $row;
        }

        return ['rows' => $rows, 'no_target' => $noTargetSkipped, 'switches' => $switches];
    }
}
