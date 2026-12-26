<?php

namespace App\Services\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use App\Services\Competency\CapabilityScale;
use Illuminate\Support\Facades\DB;

/**
 * WHAT A CANDIDATE'S PAPER SAYS ABOUT EACH COMPETENCY THE ROLE ASKS FOR, AND HOW CLOSELY THAT MATCHES WHAT THE ROLE REQUIRES (Talent round 2, 25 Dec 2026).
 *
 * A hiring paper written with the COMPETENCY strategy (RecruitmentAssessmentGenerator) cites a KASBA item of the role on every question. Marking it produces a mark; this turns the
 * same marks into the Competency module's own language, so Recruitment and Competency Management say the same thing about a role:
 *
 *   per KASBA item   percent earned -> a level 1 to 5 with CapabilityScale::ratingFor, on the ORGANISATION'S OWN bands (Master Setup > Capability scale and scoring);
 *   per competency   the weighted mean of its measured items' levels (the item's own weight, ProficiencyService's rule), kept as a whole level 1 to 5, and the percent earned on those items;
 *   fit              min(level / required level, 1) averaged over the measured competencies that have a required level (RoleFitScores' rule), a MANDATORY competency counting twice
 *                    (CapabilityScoreService' weight). 0 to 100, NULL when nothing could be compared.
 *
 * THE RULES THIS KEEPS
 *   - Unmeasured is NULL, never 0. An item is measured only when every answer the candidate GAVE to it has a mark; an answer still waiting for a person to mark it leaves the item (and, if it was
 *     the competency's only item, the competency) unmeasured, so a paper being marked is never read as a weak candidate. A question the candidate left unanswered is a measured zero: it counts
 *     against them exactly as it already does in the paper's total.
 *   - A level is a whole number because the stored column is a tinyint and the screen says the level in words; the fit is computed from that same whole level, so the numbers on the screen add up.
 *   - A candidate is not an employee. Nothing here writes `competency_kasba_rating` or a rating proposal, and nothing reads a rating by `user_id`: a candidate's id is not a tbluser id.
 *   - The required level is the one FROZEN on each question at the moment the paper was written (cited_required_proficiency): a later edit of the role's map never changes what this candidate
 *     was measured against. "Mandatory" is read from the map the first time and then kept with the row, for the same reason.
 *   - Idempotent. Run again after a human marks an answer, it deletes the sitting's rows and writes them again in one transaction; running it twice changes nothing.
 *
 * A host that has not run 2027_02_03_110000 has nowhere to keep the result: compute() still answers, persist() writes nothing and says so by returning the computed result unsaved.
 */
class CandidateCompetencyRollup
{
    public const TABLE = 'talent_candidate_competency_scores';

    /** A mandatory competency counts this many times in the fit (CapabilityScoreService: mandatory 2, otherwise 1). */
    public const MANDATORY_WEIGHT = 2.0;

    /** Can this host keep a per-competency result (has the migration run)? */
    public static function available(): bool
    {
        return RecordSchema::hasTable(self::TABLE);
    }

    /**
     * The roll-up of one candidate sitting, or null when there is nothing to roll up (no attempt yet, not a candidate's attempt, or a paper in which no question cites a KASBA item:
     * the catalogue strategy).
     *
     * @return array{fit_percent: ?float, competencies: list<array{competency_id:int, competency_name:string, required_level:?int, is_mandatory:bool, score_percent:?float, level:?int, measured_items:int}>, jobrole_id: ?int}|null
     */
    public function compute(object $assessment, int $tenantId): ?array
    {
        if (empty($assessment->attempt_id)) {
            return null;
        }

        $attempt = DB::table('competency_assessment_attempt')
            ->where('id', $assessment->attempt_id)->where('sub_institute_id', $tenantId)
            ->first(['id', 'test_id', 'user_id', 'subject_type']);

        // Candidates only: an employee's sitting has its own roll-up (ProficiencyService) and its own, approved, ratings.
        if (! $attempt || ($attempt->subject_type ?? 'employee') !== 'candidate') {
            return null;
        }

        $rows = DB::table('competency_assessment_question as q')
            ->leftJoin('competency_assessment_response as r', function ($join) use ($attempt, $tenantId) {
                $join->on('r.question_id', '=', 'q.id')
                    ->where('r.user_id', '=', $attempt->user_id)
                    ->where('r.subject_type', '=', 'candidate')
                    ->where('r.sub_institute_id', '=', $tenantId);
            })
            ->where('q.test_id', $attempt->test_id)
            ->whereNotNull('q.kasba_item_id')
            ->orderBy('q.sort_order')->orderBy('q.id')
            ->get(['q.id', 'q.kasba_item_id', 'q.max_score', 'q.cited_competency_id', 'q.cited_competency_name', 'q.cited_required_proficiency', 'r.score', 'r.answered_at']);

        if ($rows->isEmpty()) {
            return null;
        }

        $itemIds = $rows->pluck('kasba_item_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $items = DB::table('competency_kasba_item')
            ->where('sub_institute_id', $tenantId)->whereIn('id', $itemIds)
            ->get(['id', 'competency_id', 'weight'])->keyBy(fn ($item) => (int) $item->id);

        // per item: marks earned and available over EVERY question that cites it, and how many given answers still wait for a mark
        $byItem = [];
        foreach ($rows as $row) {
            $itemId = (int) $row->kasba_item_id;
            $byItem[$itemId] ??= [
                'competency_id' => (int) ($items->get($itemId)->competency_id ?? $row->cited_competency_id ?? 0),
                'weight'        => max(0.0, (float) ($items->get($itemId)->weight ?? 1)),
                'max'           => 0.0, 'total' => 0.0, 'awaiting' => 0,
            ];
            $byItem[$itemId]['max'] += (float) $row->max_score;
            if ($row->score !== null) {
                $byItem[$itemId]['total'] += (float) $row->score;
            } elseif ($row->answered_at !== null) {
                $byItem[$itemId]['awaiting']++;
            }
        }

        // what each competency was asked at, frozen on its questions
        $cited = [];
        foreach ($rows as $row) {
            $competencyId = $byItem[(int) $row->kasba_item_id]['competency_id'];
            $cited[$competencyId] ??= ['name' => null, 'required' => null];
            if ($cited[$competencyId]['name'] === null && trim((string) $row->cited_competency_name) !== '') {
                $cited[$competencyId]['name'] = trim((string) $row->cited_competency_name);
            }
            if ($cited[$competencyId]['required'] === null && (int) $row->cited_required_proficiency > 0) {
                $cited[$competencyId]['required'] = (int) $row->cited_required_proficiency;
            }
        }

        $jobroleId = DB::table('competency_assessment_test')
            ->where('id', $attempt->test_id)->where('sub_institute_id', $tenantId)->value('jobrole_id');
        $jobroleId = $jobroleId === null ? null : (int) $jobroleId;

        $competencyIds = array_keys($cited);
        $liveMap = $jobroleId
            ? DB::table('jobrole_competency_map')
                ->where('sub_institute_id', $tenantId)->where('jobrole_id', $jobroleId)->whereIn('competency_id', $competencyIds)
                ->get(['competency_id', 'required_proficiency', 'is_mandatory'])->keyBy(fn ($row) => (int) $row->competency_id)
            : collect();
        $names = DB::table('competency')->where('sub_institute_id', $tenantId)->whereIn('id', $competencyIds)->pluck('name', 'id');
        $prior = self::available()
            ? DB::table(self::TABLE)->where('candidate_assessment_id', $assessment->id)->where('sub_institute_id', $tenantId)
                ->get(['competency_id', 'is_mandatory'])->keyBy(fn ($row) => (int) $row->competency_id)
            : collect();

        // the organisation's own scale, asked once
        $bands = app(CapabilityScale::class)->bands($tenantId);

        $competencies = [];
        foreach ($competencyIds as $competencyId) {
            $weightSum = 0.0;
            $weightedLevel = 0.0;
            $earned = 0.0;
            $available = 0.0;
            $measured = 0;
            $itemCount = 0;

            foreach ($byItem as $agg) {
                if ($agg['competency_id'] !== $competencyId) {
                    continue;
                }
                $itemCount++;

                // unmeasured: an answer is waiting for a person to mark it, or the item carries no marks at all
                if ($agg['awaiting'] > 0 || $agg['max'] <= 0) {
                    continue;
                }

                $weight = $agg['weight'] > 0 ? $agg['weight'] : 1.0;
                $weightSum += $weight;
                $weightedLevel += $weight * CapabilityScale::ratingFor($agg['total'] / $agg['max'] * 100, $bands);
                $earned += $agg['total'];
                $available += $agg['max'];
                $measured++;
            }

            $required = $cited[$competencyId]['required'];
            $liveRow = $liveMap->get($competencyId);
            if ($required === null && $liveRow && (int) $liveRow->required_proficiency > 0) {
                $required = (int) $liveRow->required_proficiency;
            }

            $priorRow = $prior->get($competencyId);

            $competencies[] = [
                'competency_id'  => $competencyId,
                'competency_name' => $cited[$competencyId]['name'] ?? ($names[$competencyId] ?? 'Competency'),
                'required_level' => $required,
                'is_mandatory'   => $priorRow ? (bool) $priorRow->is_mandatory : (bool) ($liveRow->is_mandatory ?? false),
                'score_percent'  => $measured > 0 ? round($earned / $available * 100, 2) : null,
                'level'          => $measured > 0 ? max(1, min(5, (int) round($weightedLevel / $weightSum))) : null,
                'measured_items' => $measured,
            ];
        }

        // the order a reader wants: what the role cannot do without first, then the higher bars, then the name
        usort($competencies, fn (array $a, array $b): int => [-(int) $a['is_mandatory'], -(int) $a['required_level'], $a['competency_name']]
            <=> [-(int) $b['is_mandatory'], -(int) $b['required_level'], $b['competency_name']]);

        return ['fit_percent' => $this->fit($competencies), 'competencies' => $competencies, 'jobrole_id' => $jobroleId];
    }

    /**
     * The fit, 0 to 100: min(level / required, 1) over the measured competencies that have a required level, a mandatory one counting twice. NULL when nothing can be compared.
     *
     * @param  list<array<string, mixed>>  $competencies
     */
    public function fit(array $competencies): ?float
    {
        $weighted = 0.0;
        $weights = 0.0;

        foreach ($competencies as $competency) {
            // unmeasured is left out, never scored as 0; a requirement with no level is no bar
            if ($competency['level'] === null || (int) ($competency['required_level'] ?? 0) <= 0) {
                continue;
            }
            $weight = $competency['is_mandatory'] ? self::MANDATORY_WEIGHT : 1.0;
            $weighted += $weight * min($competency['level'] / $competency['required_level'], 1.0);
            $weights += $weight;
        }

        return $weights > 0 ? round($weighted / $weights * 100, 2) : null;
    }

    /**
     * Compute and keep it: the sitting's rows are deleted and written again, and `fit_percent` is set, in ONE transaction. Safe to run any number of times.
     *
     * @return array<string, mixed>|null the roll-up (also when this host cannot keep it), or null when the paper has nothing to roll up
     */
    public function persist(object $assessment, int $tenantId): ?array
    {
        $result = $this->compute($assessment, $tenantId);

        $keeps = self::available();
        $hasFit = RecordSchema::hasColumn('talent_candidate_assessments', 'fit_percent');

        DB::transaction(function () use ($assessment, $tenantId, $result, $keeps, $hasFit) {
            if ($keeps) {
                DB::table(self::TABLE)->where('candidate_assessment_id', $assessment->id)->where('sub_institute_id', $tenantId)->delete();

                foreach ($result['competencies'] ?? [] as $competency) {
                    DB::table(self::TABLE)->insert([
                        'sub_institute_id'        => $tenantId,
                        'candidate_assessment_id' => $assessment->id,
                        'application_id'          => $assessment->application_id,
                        'jobrole_id'              => $result['jobrole_id'],
                        'competency_id'           => $competency['competency_id'],
                        'competency_name'         => mb_substr((string) $competency['competency_name'], 0, 191),
                        'required_level'          => $competency['required_level'],
                        'is_mandatory'            => $competency['is_mandatory'] ? 1 : 0,
                        'score_percent'           => $competency['score_percent'],
                        'level'                   => $competency['level'],
                        'measured_items'          => $competency['measured_items'],
                        'created_at'              => now(),
                        'updated_at'              => now(),
                    ]);
                }
            }

            if ($hasFit) {
                DB::table('talent_candidate_assessments')->where('id', $assessment->id)->update(['fit_percent' => $result['fit_percent'] ?? null]);
            }
        });

        return $result;
    }
}
