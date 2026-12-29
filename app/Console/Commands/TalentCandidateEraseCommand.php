<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ParsesHandRunOptions;
use App\Services\Talent\CandidateEraser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * `php artisan talent:candidate-erase {application} --tenant=6 [--apply] [--reason="asked by the candidate"]` (Talent interviewer programme, wave 4, 26 Dec 2026, slice S8b). A HAND-RUN command:
 * never scheduled, never run by a build. This is a tool for the person who answers a candidate's request, not legal advice.
 *
 * It erases ONE application's personal data (the candidate asked to be forgotten) and says in COUNTS what it did. Everything it removes and everything it keeps is written at the top of
 * App\Services\Talent\CandidateEraser; in short: the application's name, contact details, profile and resume address, the resume FILE, the typed answers of the tests and their
 * per-competency rows, the free text of the interview scorecards, and the person's own record when this was their last application; the posting, the dates, the stage, the decision, the
 * sittings' percent and band and the scorecards' ratings stay, so the funnel counts stay right. THE AUDIT LEDGER IS APPEND-ONLY AND IS NOT TOUCHED.
 *
 * It refuses, changes nothing and says why in one sentence: an application that is Hired, Completed or Offered (or has an offer), one erased already, one of another organisation, and a
 * database that has not had the migration 2027_02_04_150000_add_erasure_marker_to_talent_job_applications.
 *
 * `--tenant` is required (one organisation's number; "all" is refused: the application must be one of THAT organisation's). `--apply` is the only way to write; without it the command is a dry run
 * that prints what it WOULD remove and changes nothing. `--reason` is a short plain phrase (at most 200 characters; do NOT put the candidate's name in it): it goes into the audit line, which
 * carries the application's number, that reason and the counts, never a name. The output is counts and numbers only, and the reason is not echoed.
 */
class TalentCandidateEraseCommand extends Command
{
    use ParsesHandRunOptions;

    protected $signature = 'talent:candidate-erase
        {application : The application\'s number}
        {--tenant= : The organisation the application belongs to (its id). Required: "all" is not accepted.}
        {--dry-run : Say what would be erased and change nothing (this is the default)}
        {--apply : Really erase (without it nothing is written, deleted or changed)}
        {--reason= : A short plain phrase for the audit line, at most 200 characters, with no name in it}';

    protected $description = 'Erase one candidate application\'s personal data on request (hand-run; dry run unless --apply; counts only; the audit ledger is not touched).';

    public function handle(CandidateEraser $eraser): int
    {
        $tenant = $this->handRunTenant();
        $apply = $this->handRunApply();
        $argument = trim((string) $this->argument('application'));

        if ($tenant === null || $apply === null) {
            return self::INVALID;
        }

        if (! ctype_digit($argument) || (int) $argument <= 0) {
            $this->error('The application must be its number (a whole number above 0).');

            return self::INVALID;
        }

        if (! CandidateEraser::available()) {
            $this->error('This database has not had the migration 2027_02_04_150000_add_erasure_marker_to_talent_job_applications applied yet, so nothing can be erased here.');

            return self::FAILURE;
        }

        $applicationId = (int) $argument;
        $this->handRunHeader($apply);

        try {
            $result = $eraser->erase($applicationId, $tenant, $apply, CandidateEraser::cleanReason((string) $this->option('reason')));
        } catch (\Throwable $e) {
            // never the message, on the screen or in the log: a database or store message can carry a value from the row (a name, an address)
            Log::warning('A candidate erasure stopped.', ['application_id' => $applicationId, 'organisation' => $tenant, 'exception' => get_class($e)]);
            $this->error('The erasure stopped (' . get_class($e) . ') and the database was left as it was. The resume file may already be gone: run the command again.');

            return self::FAILURE;
        }

        if (! $result['ok']) {
            $this->error($result['message']);

            return self::FAILURE;
        }

        $this->printCounts($applicationId, $tenant, $result, $apply);

        return self::SUCCESS;
    }

    /** @param  array{ok: bool, code: string, message: string, counts: array<string, int>, applied: bool, others: list<int>}  $result */
    private function printCounts(int $applicationId, int $tenant, array $result, bool $apply): void
    {
        $c = $result['counts'];
        $verb = $apply ? 'erased' : 'would be erased';

        $this->line('  application ' . $applicationId . ' of organisation ' . $tenant . ': ' . ($apply ? 'the personal fields were emptied and the marker set' : 'the personal fields would be emptied and the marker set') . ' (' . $c['application'] . ')');
        $this->line('  resume file ' . ($apply ? 'deleted' : 'that would be deleted') . ': ' . $c['resume_deleted'] . '; not in the store: ' . $c['resume_missing'] . '; kept because another row points at it: ' . $c['resume_shared'] . '; address not one of ours: ' . $c['resume_not_ours'] . '; no resume on file: ' . $c['resume_none']);
        $this->line('  typed test answers ' . ($apply ? 'deleted' : 'that would be deleted') . ': ' . $c['answers']);
        $this->line('  per-competency rows of the tests ' . ($apply ? 'deleted' : 'that would be deleted') . ': ' . $c['scores']);
        $this->line('  interview scorecards whose free text ' . ($apply ? 'was emptied' : 'would be emptied') . ': ' . $c['scorecards']);
        $this->line('  the person\'s own record ' . $verb . ': ' . $c['person'] . '; kept because the person has other applications that are not erased: ' . $c['person_kept']);

        if ($result['others'] !== []) {
            $this->line('  the person\'s other applications (erase each if the request covers them all): ' . implode(', ', $result['others']));
        }

        $this->info(($apply ? 'Done. ' : 'Dry run: nothing was changed. ') . 'The posting, the dates, the stage, the decision, the tests\' percent and band and the scorecards\' ratings were kept. The audit ledger is append-only and was not touched: lines written earlier may still carry the candidate\'s name.');

        if ($apply) {
            $days = (int) config('talent_retention.erase_within_days', 90);

            $this->line('  A request to erase should be answered within ' . $days . ' days of the day it was made.');
        }
    }
}
