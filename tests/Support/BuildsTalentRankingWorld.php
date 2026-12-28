<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * The world the COMPOSITE, THE RANKING AND THE COMPARISON are tested in (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7a): the rounds world (BuildsTalentRoundsWorld: the rounds
 * migration run for real, organisations 6 and 7, a recruiter / HR / employee with real tokens, the Accountant's competencies) and a few helpers that put candidates with known results into it, so
 * every expected number in a test is worked out by hand.
 *
 *   rankPosting()      a posting of the Accountant role (its plan is the plan of tests the test then makes)
 *   rankTest()         one test of that plan with its own name, pass mark and weight
 *   rankApplication()  a candidate of a posting, with a name that sorts the way the test wants
 *   rankSitting()      the candidate's sitting of a test: graded with a percent (the default), or in any other state
 *
 * A NEW file, because the existing kits are shared with other suites. In-memory sqlite, nothing sent, nothing reaching a language model.
 */
trait BuildsTalentRankingWorld
{
    use BuildsTalentRoundsWorld;

    private int $rankToken = 0;

    /** A posting of a job role (default: the Accountant of organisation 6, or the other organisation's role). */
    protected function rankPosting(string $title = 'Accountant', int $tenant = self::HS_T, ?int $role = null): int
    {
        $role ??= $tenant === self::HS_T ? self::R_ACCOUNTANT : self::R_OTHER;

        return $this->hsPosting($title, $tenant, ['jobrole_id' => $role]);
    }

    /**
     * One test of a role's plan: its name, pass mark in percent, weight and test number. The paper is 4 questions of 5 marks (20 marks), so a sitting of `$percent` has `$percent / 5` marks.
     *
     * @param  array<string, mixed>  $over
     */
    protected function rankTest(int $roundNo, string $title, float $weight = 1.0, float $pass = 60.0, array $over = [], int $role = self::R_ACCOUNTANT, int $tenant = self::HS_T): int
    {
        return $this->roundTest($roundNo, $over + ['title' => $title, 'weight' => $weight, 'pass_percent' => $pass, 'qualification_marks' => (int) ceil($pass * 20 / 100)], $role, $tenant);
    }

    /** A candidate of a posting (the first and last name are what the ranking sorts and shows). */
    protected function rankApplication(int $posting, string $first, string $last = 'Rankwell', string $status = 'Assessment', int $tenant = self::HS_T): int
    {
        return $this->hsApplication($status, $tenant, ['job_id' => $posting, 'first_name' => $first, 'last_name' => $last]);
    }

    /**
     * The candidate's sitting of a test. With a percent it is GRADED: marks out of 20, passed when the percent reaches the test's own pass mark (frozen on the sitting). Any state is made by
     * naming it in `$over` (`['status' => 'started']` and no percent is a test in progress; `['status' => 'submitted', 'qualified' => null]` a paper nobody has finished marking).
     *
     * @param  array<string, mixed>  $over  columns of the sitting, which win over everything this works out
     */
    protected function rankSitting(int $application, int $blueprint, ?float $percent, array $over = [], int $tenant = self::HS_T): int
    {
        $test = DB::table('talent_assessment_blueprints')->where('id', $blueprint)->first();
        $attempt = (int) ($over['attempt_no'] ?? 1);
        $bar = $over['pass_percent'] ?? ($test->pass_percent ?? 60);
        $this->rankToken++;

        $row = [
            'sub_institute_id' => $tenant, 'application_id' => $application, 'candidate_id' => 700 + $application, 'blueprint_id' => $blueprint,
            'round_no' => (int) $test->round_no, 'attempt_no' => $attempt, 'pass_percent' => $bar, 'weight' => $test->weight, 'time_limit_minutes' => 30,
            'status' => $percent === null ? 'invited' : 'graded',
            'token_hash' => hash('sha256', 'rank-' . $this->rankToken . '-' . $application . '-' . $blueprint),
            'invited_at' => self::HS_NOW, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ];

        if ($percent !== null) {
            $row += [
                'score' => round($percent / 100 * 20, 2), 'max_score' => 20, 'percent' => $percent, 'qualified' => $percent >= (float) $bar ? 1 : 0,
                'token_used_at' => self::HS_NOW, 'submitted_at' => self::HS_NOW, 'graded_at' => self::HS_NOW,
            ];
        }

        return (int) DB::table('talent_candidate_assessments')->insertGetId($over + $row);
    }

    /**
     * A paper with one question of 5 marks, and the answer the candidate gave to it that nobody has marked yet: what a "submitted" sitting that waits for a person looks like.
     *
     * @return int the paper's id (the sitting is pointed at it)
     */
    protected function rankWaitingAnswer(int $sitting, int $tenant = self::HS_T): int
    {
        $paper = (int) DB::table('competency_assessment_test')->insertGetId([
            'sub_institute_id' => $tenant, 'jobrole_id' => self::R_ACCOUNTANT, 'scope_type' => 'recruitment', 'title' => 'Paper waiting for a mark', 'status' => 'published',
            'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
        $question = (int) DB::table('competency_assessment_question')->insertGetId([
            'sub_institute_id' => $tenant, 'test_id' => $paper, 'kasba_item_id' => null, 'format' => 'short_answer', 'question_text' => 'Explain',
            'max_score' => 5, 'sort_order' => 1, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        // a sitting with a test number keeps its answers under its OWN id (CandidateAssessmentService::engineKey)
        DB::table('competency_assessment_response')->insert([
            'sub_institute_id' => $tenant, 'test_id' => $paper, 'question_id' => $question, 'user_id' => $sitting, 'subject_type' => 'candidate',
            'answer_text' => 'An answer', 'score' => null, 'scored_by' => null, 'answered_at' => self::HS_NOW, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
        DB::table('talent_candidate_assessments')->where('id', $sitting)->update(['test_id' => $paper]);

        return $paper;
    }
}
