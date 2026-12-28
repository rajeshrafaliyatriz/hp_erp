<?php

namespace App\Console\Commands;

use App\Services\Competency\AssessmentScoringService;
use App\Services\Talent\AssessmentClock;
use App\Services\Talent\AssessmentHandIn;
use App\Services\Talent\CandidateAssessmentService;
use App\Services\Talent\RoundSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `php artisan talent:assessment-sweep [--tenant=6] [--dry-run] [--limit=200]` (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b).
 *
 * Scheduled every 15 minutes (routes/console.php, catalogue key `talent.assessment_sweep`). It closes a TIMED TEST that a candidate started, that ran out of time and that nobody handed in, so nothing sits
 * "In progress" for ever and the candidate whose browser died, or who simply walked away, still gets a result for what they had answered.
 *
 * WHICH TESTS: a sitting that is `started`, not handed in (no `submitted_at`, its link not used), not replaced by a retake, not removed, whose application and requisition still exist, and that carries a
 * `deadline_at` which is more than FIVE MINUTES in the past (AssessmentClock::SWEEP_AFTER_MINUTES: the browser's own auto-submit, a bad connection and the 30 seconds of grace all come first). The clock
 * is the application's, in PHP: the query binds a time computed from AssessmentClock and compares nothing with the database's `NOW()` (the live server runs in India time, five and a half hours
 * from every stored time), and every sitting is judged again in PHP before it is touched.
 *
 * WHICH TESTS IT NEVER TOUCHES: a sitting that is only `invited` (the candidate never started it: it stays as it is, and the pack already says its link ran out), an untimed test (no deadline), a test
 * that was running before the server timer existed (it has no deadline: nothing is taken from anybody who began under the old rules), and one that is not yet late enough.
 *
 * WHAT IT DOES: hands the sitting in EXACTLY as the candidate's Submit does (App\Services\Talent\AssessmentHandIn: the link is used up, the multiple-choice answers are marked, then
 * CandidateAssessmentService::finaliseAndShortlist decides). The answers saved before the deadline count; an answer that needs a person (or the model) still waits for one, as today; what follows a
 * clear pass (the next test, the shortlist decision) runs inside the decision as for any hand-in; NOBODY IS REJECTED. It writes NOTHING else: no flag, no notice, no e-mail (the pack reads "timed out" off
 * the times).
 *
 * IDEMPOTENT: a second run finds nothing (the sitting is no longer started). The write that closes a sitting is guarded (`WHERE status = 'started' AND token_used_at IS NULL`), so a candidate who presses
 * Submit in the very second the sweeper reaches their test is decided once. A failure on one sitting is reported and the rest go on. `--dry-run` says what it WOULD close (counts only) and writes
 * nothing. `--tenant` limits the run to one organisation (each sitting is closed inside its own organisation: nothing leaks between them). `--limit` is the most sittings one run closes
 * (default 200, 0 = none: it only counts).
 *
 * A host that has not run the rounds migration has no deadline column, so no test is timed by the server there and the command says it has nothing to do.
 */
class TalentAssessmentSweepCommand extends Command
{
    protected $signature = 'talent:assessment-sweep
        {--tenant= : Only this organisation (its id)}
        {--dry-run : Say what would be done and write nothing}
        {--limit=200 : The most tests one run may close (0 to 5000)}';

    protected $description = 'Close the timed tests a candidate started, that ran out of time more than 5 minutes ago and that nobody handed in: hand them in and decide them like a submit does. --dry-run writes nothing.';

    public function handle(): int
    {
        $tenantOption = trim((string) $this->option('tenant'));

        if ($tenantOption !== '' && (! ctype_digit($tenantOption) || (int) $tenantOption <= 0)) {
            $this->error('--tenant must be an organisation id (a whole number).');

            return self::INVALID;
        }

        $limitOption = trim((string) $this->option('limit'));

        if ($limitOption === '' || ! ctype_digit($limitOption) || (int) $limitOption > 5000) {
            $this->error('--limit must be a whole number from 0 to 5000.');

            return self::INVALID;
        }

        $dry = (bool) $this->option('dry-run');
        $limit = (int) $limitOption;

        if (! RoundSchema::sittings()) {
            $this->line('Nothing to do: this database has not had the rounds migration applied (no deadline is kept), so no test is timed by the server.');

            return self::SUCCESS;
        }

        $this->line(($dry ? 'DRY RUN on ' : 'Running on ') . DB::connection()->getName() . ' / ' . DB::connection()->getDatabaseName() . ($dry ? ': nothing is written.' : '.'));

        // the application's clock, bound as a value: the query only NARROWS the set, every sitting is judged again below
        $line = now()->subSeconds(AssessmentClock::sweepAfterSeconds())->toDateTimeString();

        $query = DB::table('talent_candidate_assessments as a')
            ->join('talent_job_applications as ap', function ($join) {
                $join->on('ap.id', '=', 'a.application_id')->on('ap.sub_institute_id', '=', 'a.sub_institute_id');
            })
            ->where('a.status', CandidateAssessmentService::STATUS_STARTED)
            ->whereNotNull('a.deadline_at')
            ->where('a.deadline_at', '<=', $line)
            ->whereNull('a.submitted_at')
            ->whereNull('a.token_used_at')
            ->whereNull('a.superseded_at')
            ->whereNull('a.deleted_at')
            ->whereNotNull('a.attempt_id')
            // the same "is there still somebody for this test to be about?" as the candidate's page (CandidateAssessmentResponseController::isClosed): the application and its requisition still exist
            ->whereNull('ap.deleted_at')
            ->where(function ($q) {
                $q->whereNull('ap.job_id')->orWhereNotExists(function ($sub) {
                    $sub->from('talent_job_postings as jp')->whereColumn('jp.id', 'ap.job_id')->whereColumn('jp.sub_institute_id', 'ap.sub_institute_id')->whereNotNull('jp.deleted_at');
                });
            });

        if ($tenantOption !== '') {
            $query->where('a.sub_institute_id', (int) $tenantOption);
        }

        $found = (clone $query)->count();

        $rows = $limit === 0 ? collect() : $query->orderBy('a.deadline_at')->orderBy('a.id')->limit($limit)->get(['a.*']);

        $assessments = $dry ? null : app(CandidateAssessmentService::class);
        $scoring = $dry ? null : app(AssessmentScoringService::class);

        /** @var array<int, array{late: int, closed: int, waiting: int, already: int, failed: int}> $byTenant */
        $byTenant = [];
        $failed = 0;

        foreach ($rows as $row) {
            $tenant = (int) $row->sub_institute_id;
            $byTenant[$tenant] ??= ['late' => 0, 'closed' => 0, 'waiting' => 0, 'already' => 0, 'failed' => 0];

            // judged again on the application's clock: a test that is not late enough is left alone
            if (! AssessmentClock::isPastSweepLine(AssessmentClock::at($row->deadline_at))) {
                continue;
            }

            $byTenant[$tenant]['late']++;

            if ($dry) {
                continue;
            }

            try {
                $result = AssessmentHandIn::run($row, $tenant, (int) $row->attempt_id, $assessments, $scoring, null, true);

                if ($result === null) {
                    // the candidate handed it in at that very moment: it is decided, and not by us
                    $byTenant[$tenant]['already']++;

                    continue;
                }

                $byTenant[$tenant]['closed']++;

                if ((int) ($result['awaiting'] ?? 0) > 0) {
                    $byTenant[$tenant]['waiting']++;
                }

                $this->line('    closed: test ' . (int) $row->id);
            } catch (\Throwable $e) {
                $failed++;
                $byTenant[$tenant]['failed']++;
                $this->error('  organisation ' . $tenant . ', test ' . (int) $row->id . ': could not be closed (' . get_class($e) . '). The others are still done.');
                report($e);
            }
        }

        ksort($byTenant);

        foreach ($byTenant as $tenant => $count) {
            $this->line(sprintf(
                '  organisation %d: %d started test(s) are more than %d minutes over their time; %s',
                $tenant,
                $count['late'],
                AssessmentClock::SWEEP_AFTER_MINUTES,
                $dry
                    ? $count['late'] . ' would be closed'
                    : sprintf('%d closed (%d still waiting for a person to mark an answer), %d decided just before by the candidate, %d failed', $count['closed'], $count['waiting'], $count['already'], $count['failed'])
            ));
        }

        $closed = array_sum(array_column($byTenant, 'closed'));
        $late = array_sum(array_column($byTenant, 'late'));

        $this->line(sprintf(
            '%s: %d timed test(s) are past the line in %d organisation(s)%s; %s %d; failed %d.',
            $dry ? 'Dry run' : 'Done',
            $found,
            count($byTenant),
            $found > $rows->count() ? ' (' . ($found - $rows->count()) . ' over this run\'s limit)' : '',
            $dry ? 'that would be closed' : 'closed',
            $dry ? $late : $closed,
            $failed
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
