<?php

namespace App\Services\Talent;

use App\Services\Competency\AssessmentScoringService;
use Illuminate\Support\Facades\DB;

/**
 * HANDING A SITTING IN: the steps from "the candidate pressed Submit" to "the result is decided", in ONE place (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b).
 *
 * Two callers hand a sitting in: the candidate, with the Submit button (CandidateAssessmentResponseController::submit), and the sweeper (`talent:assessment-sweep`), which closes a timed test that was
 * started, ran out of time and was abandoned. Both must end with the SAME result for the same answers, so both come here. The steps were the controller's own before; they are moved here without a change
 * of behaviour:
 *
 *   1. THE TOKEN BURNS BEFORE MARKING, IN ITS OWN TRANSACTION. Marking makes a network call that takes seconds. If the token were burned afterwards, a candidate who double-clicked Submit, or whose browser
 *      retried, would start a second marking run against the same answers while the first was still going. (The sitting becomes `submitted`, the attempt becomes `submitted`.)
 *   2. THE MULTIPLE-CHOICE ANSWERS ARE MARKED WITHOUT THE MODEL: the correct option is on the question, so a model call would spend money to introduce doubt where there is none. The comparison itself is
 *      AssessmentScoringService::scoreMultipleChoice(), NOT a copy of it: an employee sitting the same paper must get the same mark.
 *   3. THE DECISION is CandidateAssessmentService::finaliseAndShortlist(), unchanged: the answers saved before the time ran out count, an answer that needs a person (or the model) still waits for one,
 *      and what follows a clear pass (the next test, the shortlist decision) runs inside it exactly as for any hand-in. Nobody is ever rejected here.
 *
 * The collaborators are PASSED IN (not resolved here) so that the caller's own marker and decider are the ones used: the controller's tests replace them, and the sweeper uses the container's.
 */
final class AssessmentHandIn
{
    /**
     * Hand the sitting in and decide it.
     *
     * @param  object  $row  the sitting as it was read (its id, test, person key and number are read; nothing else is trusted)
     * @param  int  $attemptId  the sitting's attempt (it exists before anything can be handed in)
     * @param  bool  $onlyIfOpen  the sweeper's guard: burn the token ONLY when the sitting is still started and not handed in, so a candidate who presses Submit in the very second the sweeper runs is
     *                            decided once. The candidate's own Submit does not set it (it never refused a second press, and still does not).
     * @return array<string, mixed>|null  what finaliseAndShortlist answered, or null when `$onlyIfOpen` found the sitting already closed by somebody else
     */
    public static function run(object $row, int $sid, int $attemptId, CandidateAssessmentService $assessments, AssessmentScoringService $scoring, ?int $actorId = null, bool $onlyIfOpen = false): ?array
    {
        $closed = DB::transaction(function () use ($row, $sid, $attemptId, $onlyIfOpen): bool {
            $query = DB::table('talent_candidate_assessments')->where('id', $row->id);

            if ($onlyIfOpen) {
                $query->where('status', CandidateAssessmentService::STATUS_STARTED)->whereNull('token_used_at')->whereNull('submitted_at');
            }

            $touched = $query->update([
                'token_used_at' => now(),
                'attempt_id'    => $attemptId,
                'status'        => CandidateAssessmentService::STATUS_SUBMITTED,
                'submitted_at'  => now(),
                'updated_at'    => now(),
            ]);

            if ($onlyIfOpen && $touched === 0) {
                return false;
            }

            DB::table('competency_assessment_attempt')
                ->where('id', $attemptId)->where('sub_institute_id', $sid)
                ->update(['submitted_at' => now(), 'status' => 'submitted', 'updated_at' => now()]);

            return true;
        });

        if (! $closed) {
            return null;
        }

        self::autoScoreMultipleChoice($row, $sid, $scoring);

        $fresh = DB::table('talent_candidate_assessments')->where('id', $row->id)->first();

        return $assessments->finaliseAndShortlist($fresh, $sid, $actorId);
    }

    /**
     * MCQs are marked without the model - the correct option is on the question, so an LLM call would spend money to introduce doubt where there is none.
     *
     * The comparison itself is AssessmentScoringService::scoreMultipleChoice(), NOT a copy of it here. An employee sitting the same paper through AiAssessmentController must get the same mark, and
     * the two had already drifted once.
     */
    private static function autoScoreMultipleChoice(object $row, int $sid, AssessmentScoringService $scoring): void
    {
        $rows = DB::table('competency_assessment_response as r')
            ->join('competency_assessment_question as q', 'q.id', '=', 'r.question_id')
            ->where('r.sub_institute_id', $sid)
            ->where('r.test_id', $row->test_id)
            ->where('r.user_id', CandidateAssessmentService::engineKey($row))
            ->where('r.subject_type', 'candidate')
            ->where('q.format', 'mcq')
            ->whereNull('r.score')
            ->get(['r.id', 'r.selected_option', 'q.format', 'q.options', 'q.correct_option', 'q.max_score']);

        foreach ($rows as $r) {
            $score = $scoring->scoreMultipleChoice($r, $r->selected_option);

            if ($score === null) {
                continue;
            }

            DB::table('competency_assessment_response')->where('id', $r->id)->update([
                'score'      => $score,
                'scored_by'  => 'auto',
                'updated_at' => now(),
            ]);
        }
    }
}
