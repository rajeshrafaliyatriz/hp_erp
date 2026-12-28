<?php

namespace Tests\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The world the TIMER, THE INTEGRITY HINTS, "GIVE MORE TIME" and THE SWEEPER are tested in (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b): the round-wise world (BuildsTalentRoundsWorld:
 * organisations 6 and 7, an HR person, the Accountant role, tests with their papers, the rounds migration for real, a mail seam that records and never sends, the audit tables) plus
 * `2027_02_04_130000_add_assessment_integrity` run for real. `buildTimerWorld(integrity: false)` leaves that file out (a host that has the rounds but not the counters); `buildTimerWorld(rounds: false)`
 * leaves both out (a host that has neither).
 *
 * THE CLOCK IS FROZEN (Carbon::setTestNow) at HS_NOW, 2026-12-23 10:00:00 UTC, and a test moves it with `at()`: every number in a test can be read off by hand. Each test sits a paper of four multiple-choice
 * questions of five marks (20 in all, "Right" is the answer, a pass mark of 60 percent) with a limit of 30 minutes unless it says otherwise.
 *
 * A NEW file, because the existing kits are shared with other suites. In-memory sqlite, nothing sent, nothing reaching a language model.
 */
trait BuildsAssessmentTimerWorld
{
    use BuildsTalentRoundsWorld;

    /** The HR person of the world (a recruiter of organisation 6). */
    protected int $hr;

    protected function buildTimerWorld(bool $integrity = true, bool $rounds = true): void
    {
        $this->buildRoundsWorld($rounds);

        if ($integrity) {
            (require base_path('database/migrations/2027_02_04_130000_add_assessment_integrity.php'))->up();
        }

        $this->hr = $this->hsPerson('Rita', 22);
    }

    /** Move the frozen clock to a UTC moment (`2026-12-23 10:30:00`). */
    protected function clockAt(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
    }

    /** The frozen clock `$seconds` after (or before, when negative) a moment. */
    protected function clockAfter(string $utc, int $seconds): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC')->addSeconds($seconds));
    }

    /**
     * One test of the Accountant's plan with its paper, ready for invitations.
     *
     * @param  array<string, mixed>  $over  columns of the template (`time_limit_minutes => null` is an untimed test)
     * @return array{blueprint: int, paper: array{test: int, questions: list<int>}}
     */
    protected function timedTest(array $over = [], int $roundNo = 1, int $role = self::R_ACCOUNTANT, int $tenant = self::HS_T): array
    {
        $blueprint = $this->roundTest($roundNo, $over, $role, $tenant);

        return ['blueprint' => $blueprint, 'paper' => $this->roundPaper($blueprint, 4, 5, 'published', $tenant)];
    }

    /**
     * A NEW candidate (an application at the Assessment stage) invited to a test by HR through the real route.
     *
     * @return array{application: int, sitting: int, token: string, url: string}
     */
    protected function invited(int $blueprint, ?int $hr = null, int $tenant = self::HS_T, ?int $role = null): array
    {
        $application = $this->roundApplication('Assessment', $tenant, $role);
        [$status, $answer] = $this->asStaff($hr ?? $this->hr, 'POST', '/api/talent/applications/' . $application . '/assessment/invite', ['blueprint_id' => $blueprint]);

        if ($status !== 200) {
            $this->fail('the invitation was refused: ' . json_encode($answer));
        }

        return ['application' => $application, 'sitting' => (int) $answer['data']['sitting_id'], 'token' => $this->tokenOf($answer), 'url' => (string) $answer['data']['url']];
    }

    /** The sitting row, whole. */
    protected function sittingById(int $sitting): object
    {
        return DB::table('talent_candidate_assessments')->where('id', $sitting)->first();
    }

    /** The row of the attempt a sitting opened, or null. */
    protected function attemptOf(int $sitting): ?object
    {
        $attempt = $this->sittingById($sitting)->attempt_id;

        return $attempt ? DB::table('competency_assessment_attempt')->where('id', $attempt)->first() : null;
    }

    /** How many answers a sitting has stored (under its own person key). */
    protected function storedAnswers(int $sitting): int
    {
        return DB::table('competency_assessment_response')->where('user_id', $sitting)->where('subject_type', 'candidate')->count();
    }

    protected function openPage(string $token): array
    {
        return $this->asCandidate('GET', '/api/candidate-assessment/' . $token);
    }

    protected function pressStart(string $token): array
    {
        return $this->asCandidate('POST', '/api/candidate-assessment/' . $token . '/start');
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    protected function saveAnswer(string $token, int $question, string $pick = 'Right'): array
    {
        return $this->asCandidate('POST', '/api/candidate-assessment/' . $token . '/answer', ['question_id' => $question, 'selected_option' => $pick]);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    protected function sendSignal(string $token, array $body): array
    {
        return $this->asCandidate('POST', '/api/candidate-assessment/' . $token . '/signal', $body);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    protected function pressSubmit(string $token): array
    {
        return $this->asCandidate('POST', '/api/candidate-assessment/' . $token . '/submit');
    }

    /** Forget every rate-limit counter (the public routes of a candidate share an address in a test). */
    protected function forgetThrottles(): void
    {
        Cache::flush();
    }

    /**
     * A sitting row made by hand in a state a route cannot make (for the cases the routes cannot reach: a test that was running before the server timer, a replaced attempt).
     *
     * @param  array<string, mixed>  $over
     */
    protected function handMadeSitting(int $blueprint, int $paperTest, array $over = [], int $tenant = self::HS_T): int
    {
        static $n = 0;
        $n++;
        $application = $this->roundApplication('Assessment', $tenant);

        return (int) DB::table('talent_candidate_assessments')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'application_id' => $application, 'blueprint_id' => $blueprint, 'test_id' => $paperTest, 'status' => 'started',
            'token_hash' => hash('sha256', 'hand-made-' . $n), 'token_expires_at' => '2026-12-30 10:00:00', 'invited_at' => self::HS_NOW, 'round_no' => 1, 'attempt_no' => 1,
            'pass_percent' => 60, 'weight' => 1, 'time_limit_minutes' => 30, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
    }

    /** An attempt row for a hand-made sitting, wired to it (its person key is the sitting's own id, as for a sitting with a test number). */
    protected function handMadeAttempt(int $sitting, string $startedAt, int $tenant = self::HS_T): int
    {
        $row = $this->sittingById($sitting);
        $attempt = (int) DB::table('competency_assessment_attempt')->insertGetId([
            'sub_institute_id' => $tenant, 'test_id' => $row->test_id, 'user_id' => $sitting, 'subject_type' => 'candidate', 'started_at' => $startedAt, 'status' => 'in_progress',
            'created_at' => $startedAt, 'updated_at' => $startedAt,
        ]);
        DB::table('talent_candidate_assessments')->where('id', $sitting)->update(['attempt_id' => $attempt]);

        return $attempt;
    }
}
