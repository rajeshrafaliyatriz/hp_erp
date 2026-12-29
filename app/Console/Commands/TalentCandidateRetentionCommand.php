<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ParsesHandRunOptions;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Services\Talent\CandidateEraser;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * `php artisan talent:candidate-retention --tenant=6 [--months=12] [--apply] [--limit=25]` (Talent interviewer programme, wave 4, 26 Dec 2026, slice S8b). A HAND-RUN command: never scheduled,
 * never run by a build. A tool, not legal advice: the default (12 months after the job closed) is the plan's, can be changed in `config/talent_retention.php` or per run with `--months`.
 *
 * It lists, and with `--apply` erases (through App\Services\Talent\CandidateEraser, so what it removes and keeps is written there), the applications whose job posting ended long ago.
 *
 * THE RULE, exactly. An application is selected ONLY when EVERY one of these holds. When any of them cannot be told, the application is NOT selected:
 *   1. it belongs to `--tenant`, is not deleted and has not been erased (`erased_at` is empty);
 *   2. its stage (`status`) is not empty and is not, in any capitals, Offered, Hired or Completed (a person who became an employee, or has an offer, is not a hiring record);
 *   3. it points at a posting of the SAME organisation that is not deleted (an application whose posting is missing, deleted or of another organisation is not selected);
 *   4. that posting's status is Closed, in any capitals. Active, Draft, Inactive, Requested or anything else is "not closed": Inactive is a pause, and a posting that is still Active with an
 *      apply-by date in the past is NOT treated as closed (somebody may still be hiring for it);
 *   5. the posting has been Closed for MORE than `--months` months (default 12): its `updated_at` is present and older than today minus that many months, AND its apply-by date (`deadline`)
 *      is empty or older than the same day. Closing a posting is an update that stamps `updated_at`, so it was closed no later than that; a later edit moves `updated_at` later, which only
 *      keeps applications longer. Never the application's own dates;
 *   6. the candidate has NOT agreed to be kept: the person behind the application (`talent_candidates`, same organisation) does not have `consent_to_retain` = 1 (a record somebody deleted by
 *      hand still protects its applications: when in doubt, keep). A candidate who
 *      said yes on the careers form is never listed and never erased by this command; `talent:candidate-erase` is how they are erased when they ask.
 * An application that passes all six is still refused by the eraser when it has an offer on record (counted, listed by number, nothing changed).
 *
 * `--tenant` is required (one organisation's number; "all" is refused). `--apply` is the only way to write; without it nothing is changed and the run only says what it WOULD erase.
 * `--limit` (default 25, 1 to 500) is the most applications ONE run erases; the rest are counted, and the next run takes them. Output is counts and application NUMBERS only. Every erased
 * application has its own typed audit line (`recruitment.candidate_erased`), with the reason "retention: the posting closed more than N months ago" and counts, never a name.
 */
class TalentCandidateRetentionCommand extends Command
{
    use ParsesHandRunOptions;

    protected $signature = 'talent:candidate-retention
        {--tenant= : The organisation to do (its id). Required: "all" is not accepted.}
        {--months= : Erase applications of postings closed for more than this many months (1 to 120; default: config talent_retention.retention_months, 12)}
        {--dry-run : List what would be erased and change nothing (this is the default)}
        {--apply : Really erase (without it nothing is written, deleted or changed)}
        {--limit=25 : The most applications one run erases (1 to 500)}';

    protected $description = 'List, and with --apply erase, the applications of job postings that closed more than N months ago (hand-run; dry run unless --apply; counts and numbers only; never a candidate who agreed to be kept).';

    /** How many application numbers are listed. */
    private const LISTED = 100;

    public function handle(CandidateEraser $eraser): int
    {
        $tenant = $this->handRunTenant();
        $apply = $this->handRunApply();
        $months = $this->handRunNumber('months', max(1, (int) config('talent_retention.retention_months', 12)), 1, 120);
        $limit = $this->handRunNumber('limit', 25, 1, 500);

        if ($tenant === null || $apply === null || $months === null || $limit === null) {
            return self::INVALID;
        }

        if (! CandidateEraser::available()) {
            $this->error('This database has not had the migration 2027_02_04_150000_add_erasure_marker_to_talent_job_applications applied yet, so nothing can be erased here.');

            return self::FAILURE;
        }

        if (! RecordSchema::hasTable('talent_job_postings')) {
            $this->error('This database has no job postings, so no posting has closed.');

            return self::FAILURE;
        }

        $cutoff = now()->subMonthsNoOverflow($months);
        $reason = 'retention: the posting closed more than ' . $months . ' months ago';

        $this->handRunHeader($apply);
        $this->line('Rule: a posting that is Closed, whose last change and apply-by date are before ' . $cutoff->toDateString() . ' (' . $months . ' months ago); an application that is not Offered, Hired or Completed, not erased, not deleted; a candidate who did not agree to be kept. Anything that cannot be told is left alone.');

        $base = $this->closedApplications($tenant, $cutoff);
        $consent = $this->consentFilter();
        $kept = $consent === null ? 0 : (int) (clone $base)->whereExists($consent)->count();
        $selected = $consent === null ? clone $base : (clone $base)->whereNotExists($consent);
        $total = (int) (clone $selected)->count();
        $ids = (clone $selected)->orderBy('a.id')->limit($limit)->pluck('a.id')->map(fn ($id): int => (int) $id)->all();

        $this->line('  applications that match the rule: ' . $total . '; left alone because the candidate agreed to be kept: ' . $kept);
        $this->line('  this run takes ' . count($ids) . ' (limit ' . $limit . ')' . ($total > count($ids) ? '; ' . ($total - count($ids)) . ' more wait for the next run' : ''));

        if ($ids === []) {
            $this->info('Nothing to erase.');

            return self::SUCCESS;
        }

        $this->line('  application numbers: ' . implode(', ', array_slice($ids, 0, self::LISTED)) . (count($ids) > self::LISTED ? ' and ' . (count($ids) - self::LISTED) . ' more' : ''));

        $totals = CandidateEraser::emptyCounts();
        $done = 0;
        $refused = [];
        $stopped = [];

        foreach ($ids as $id) {
            try {
                $result = $eraser->erase($id, $tenant, $apply, $reason);
            } catch (\Throwable $e) {
                // never the message, on the screen or in the log: it can carry a value from the row
                Log::warning('A retention erasure stopped.', ['application_id' => $id, 'organisation' => $tenant, 'exception' => get_class($e)]);
                $stopped[] = $id;

                continue;
            }

            if (! $result['ok']) {
                $refused[$result['code']][] = $id;

                continue;
            }

            $done++;

            foreach ($result['counts'] as $name => $value) {
                $totals[$name] += $value;
            }
        }

        $verb = $apply ? 'erased' : 'would be erased';

        $this->line('  applications ' . $verb . ': ' . $done);
        $this->line('  resume files ' . ($apply ? 'deleted' : 'that would be deleted') . ': ' . $totals['resume_deleted'] . '; not in the store: ' . $totals['resume_missing'] . '; kept because another row points at them: ' . $totals['resume_shared']);
        $this->line('  typed test answers ' . ($apply ? 'deleted' : 'that would be deleted') . ': ' . $totals['answers'] . '; per-competency rows: ' . $totals['scores']);
        $this->line('  interview scorecards whose free text ' . ($apply ? 'was emptied' : 'would be emptied') . ': ' . $totals['scorecards']);
        $this->line('  person records ' . $verb . ': ' . $totals['person'] . '; kept because the person has other applications: ' . $totals['person_kept']);

        foreach ($refused as $code => $list) {
            $this->line('  refused (' . $code . '): ' . count($list) . '; application numbers: ' . implode(', ', array_slice($list, 0, self::LISTED)));
        }

        if ($stopped !== []) {
            $this->error('  stopped by an error: ' . count($stopped) . '; application numbers: ' . implode(', ', $stopped) . '. Nothing was left half done in the database; run the command again.');
        }

        $this->info(($apply ? 'Done. ' : 'Dry run: nothing was changed. ') . 'The audit ledger is append-only and was not touched.');

        return $stopped !== [] || isset($refused['file_not_deleted']) ? self::FAILURE : self::SUCCESS;
    }

    /** The applications of this organisation that pass rules 1 to 5 (the consent rule is applied apart so it can be counted). */
    private function closedApplications(int $tenant, CarbonInterface $cutoff): Builder
    {
        return DB::table('talent_job_applications as a')
            ->join('talent_job_postings as p', function ($join): void {
                $join->on('p.id', '=', 'a.job_id')->on('p.sub_institute_id', '=', 'a.sub_institute_id');
            })
            ->where('a.sub_institute_id', $tenant)
            ->whereNull('a.deleted_at')
            ->whereNull('a.' . CandidateEraser::MARKER)
            ->whereNotNull('a.status')
            ->whereRaw("TRIM(a.status) <> ''")
            ->whereRaw('LOWER(a.status) NOT IN (?, ?, ?)', CandidateEraser::REFUSED_STAGES)
            ->whereNull('p.deleted_at')
            ->whereRaw('LOWER(p.status) = ?', ['closed'])
            ->whereNotNull('p.updated_at')
            ->where('p.updated_at', '<', $cutoff->format('Y-m-d H:i:s'))
            ->where(function ($q) use ($cutoff): void {
                $q->whereNull('p.deadline')->orWhere('p.deadline', '<', $cutoff->format('Y-m-d'));
            });
    }

    /** The sub-query "this application's person agreed to be kept", or null on a host that has no consent to look at (then nobody agreed to anything). */
    private function consentFilter(): ?\Closure
    {
        if (! RecordSchema::hasTable('talent_candidates')
            || ! RecordSchema::hasColumn('talent_candidates', 'consent_to_retain')
            || ! RecordSchema::hasColumn('talent_job_applications', 'candidate_id')) {
            return null;
        }

        return function ($sub): void {
            $sub->select(DB::raw(1))->from('talent_candidates as c')
                ->whereColumn('c.id', 'a.candidate_id')
                ->whereColumn('c.sub_institute_id', 'a.sub_institute_id')
                ->where('c.consent_to_retain', 1);
        };
    }
}
