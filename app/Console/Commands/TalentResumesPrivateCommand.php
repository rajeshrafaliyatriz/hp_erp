<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ParsesHandRunOptions;
use App\Domain\Audit\Audit;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Services\Talent\ResumeStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `php artisan talent:resumes-private --tenant=6 [--apply] [--limit=200]` (Talent interviewer programme, wave 4, 26 Dec 2026, slice S8b). A HAND-RUN command: never scheduled, never run by a build.
 *
 * WHY. Every resume uploaded until now is stored public-read under a name anybody can guess (`resume_<organisation>_<first>_<middle>_<last>`). A signed link only hides the hand-out, not the
 * object. This makes the objects PRIVATE, so the only way to open one is a signed address made on the server (HR's `GET api/talent/applications/{id}/resume-link`, the interviewer's brief),
 * and an anonymous visitor following the stored address is refused. Making files private on live is the OWNER'S separate decision: run HR's screens against the new link first.
 *
 * WHAT IT DOES, for each application of the organisation whose `resume_path` is one of OUR files (`public/hp_resume/<one file name>`, the rule of ResumeStore::keyOf), in the order of the
 * application's number: asks the store whether the object is there and what its visibility is, and, if it is not private already, sets it private (`setVisibility($key, 'private')`).
 * NOTHING IS MOVED, DELETED, RENAMED OR REPOINTED: the stored address stays as it is, and HR's screens use the signed link. IDEMPOTENT: a file that is private already is counted and left alone,
 * so a second run finds nothing to do. An object that two applications point at is changed once.
 *
 * THE COUNTS (and nothing else is printed; never a name, an address or a file name):
 *   scanned          applications looked at     private_now      files made private (in a dry run: that WOULD be)
 *   already_private  files that were private    missing          addresses whose object is not in the store (the application numbers are listed)
 *   skipped          addresses that are not one of ours (an old link, text, another host)      duplicate   applications that point at an object counted already
 *   failed           files the store refused to change (the application numbers are listed); the exit code is then 1
 *
 * `--tenant` is required (one organisation's number; "all" is refused). `--apply` is the only way to write; without it nothing is changed. `--limit` is the most files ONE run changes (default
 * 200, 1 to 5000); the run goes on in the order of the application's number until it has changed that many, says where it stopped, and the next run carries on (the files already private cost only
 * a look). One typed line is written to the audit log for a run that changed something ("Resume files made private"), with the counts.
 */
class TalentResumesPrivateCommand extends Command
{
    use ParsesHandRunOptions;

    protected $signature = 'talent:resumes-private
        {--tenant= : The organisation to do (its id). Required: "all" is not accepted.}
        {--dry-run : Say what would be changed and change nothing (this is the default)}
        {--apply : Really make the files private (without it nothing is written)}
        {--limit=200 : The most files one run changes (1 to 5000)}';

    protected $description = 'Make an organisation\'s stored resume files private (hand-run; dry run unless --apply; changes nothing but the files\' visibility; counts only).';

    /** How many application numbers are listed for the problems (missing, failed). */
    private const LISTED = 50;

    public function handle(ResumeStore $store): int
    {
        $tenant = $this->handRunTenant();
        $apply = $this->handRunApply();
        $limit = $this->handRunNumber('limit', 200, 1, 5000);

        if ($tenant === null || $apply === null || $limit === null) {
            return self::INVALID;
        }

        if (! RecordSchema::hasTable('talent_job_applications') || ! RecordSchema::hasColumn('talent_job_applications', 'resume_path')) {
            $this->error('This database has no applications with resumes yet, so there is nothing to do.');

            return self::FAILURE;
        }

        $this->handRunHeader($apply);

        $counts = ['scanned' => 0, 'private_now' => 0, 'already_private' => 0, 'missing' => 0, 'skipped' => 0, 'duplicate' => 0, 'failed' => 0];
        $missing = [];
        $failed = [];
        $seen = [];
        $stoppedAt = null;

        DB::table('talent_job_applications')
            ->where('sub_institute_id', $tenant)
            ->whereNotNull('resume_path')
            ->where('resume_path', '!=', '')
            ->select(['id', 'resume_path'])
            ->chunkById(200, function ($rows) use ($store, $apply, $limit, &$counts, &$missing, &$failed, &$seen, &$stoppedAt): bool {
                foreach ($rows as $row) {
                    $id = (int) $row->id;
                    $key = ResumeStore::keyOf($row->resume_path);

                    if ($key === null) {
                        $counts['scanned']++;
                        $counts['skipped']++;

                        continue;
                    }

                    if (isset($seen[$key])) {
                        $counts['scanned']++;
                        $counts['duplicate']++;

                        continue;
                    }

                    try {
                        $present = $store->exists($key);
                    } catch (\Throwable) {
                        $counts['scanned']++;
                        $counts['failed']++;
                        $failed[] = $id;

                        continue;
                    }

                    $seen[$key] = true;

                    if (! $present) {
                        $counts['scanned']++;
                        $counts['missing']++;
                        $missing[] = $id;

                        continue;
                    }

                    if ($store->visibility($key) === 'private') {
                        $counts['scanned']++;
                        $counts['already_private']++;

                        continue;
                    }

                    // the limit is on what a run CHANGES: this one would be the next, so the run stops here and says where
                    if ($counts['private_now'] >= $limit) {
                        $stoppedAt = $id;

                        return false;
                    }

                    $counts['scanned']++;

                    if ($apply) {
                        try {
                            $store->makePrivate($key);
                        } catch (\Throwable) {
                            $counts['failed']++;
                            $failed[] = $id;

                            continue;
                        }
                    }

                    $counts['private_now']++;
                }

                return true;
            }, 'id');

        $this->report($counts, $missing, $failed, $stoppedAt, $apply, $limit);

        if ($apply && $counts['private_now'] > 0) {
            $this->audit($tenant, $counts);
        }

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $counts
     * @param  list<int>  $missing
     * @param  list<int>  $failed
     */
    private function report(array $counts, array $missing, array $failed, ?int $stoppedAt, bool $apply, int $limit): void
    {
        $this->line('  applications looked at: ' . $counts['scanned']);
        $this->line('  files ' . ($apply ? 'made private' : 'that would be made private') . ' (private_now): ' . $counts['private_now']);
        $this->line('  files that were private already (already_private): ' . $counts['already_private']);
        $this->line('  addresses whose file is not in the store (missing): ' . $counts['missing'] . ($missing === [] ? '' : '; application numbers: ' . $this->ids($missing)));
        $this->line('  addresses that are not one of ours (skipped): ' . $counts['skipped']);
        $this->line('  applications that share a file already counted (duplicate): ' . $counts['duplicate']);
        $this->line('  files the store refused to change (failed): ' . $counts['failed'] . ($failed === [] ? '' : '; application numbers: ' . $this->ids($failed)));

        if ($stoppedAt !== null) {
            $this->line('  stopped at application ' . $stoppedAt . ' because the limit of ' . $limit . ' files was reached: run the command again to carry on from there.');
        }

        $this->info(($apply ? 'Done: ' : 'Dry run: ') . $counts['private_now'] . ' file(s) ' . ($apply ? 'made private' : 'would be made private') . '. Nothing was moved, deleted or repointed' . ($apply ? '.' : ', and nothing was changed.'));
    }

    /** @param  list<int>  $ids */
    private function ids(array $ids): string
    {
        $shown = array_slice($ids, 0, self::LISTED);

        return implode(', ', $shown) . (count($ids) > self::LISTED ? ' and ' . (count($ids) - self::LISTED) . ' more' : '');
    }

    /** @param  array<string, int>  $counts */
    private function audit(int $tenant, array $counts): void
    {
        try {
            Audit::event('recruitment.resumes_made_private')->tenant($tenant)->actor(null, 'system')
                ->with(['detail' => '(' . $counts['private_now'] . ' files made private, ' . $counts['already_private'] . ' already private, ' . $counts['missing'] . ' missing, ' . $counts['failed'] . ' failed)'] + $counts)
                ->write();
        } catch (\Throwable $e) {
            $this->warn('The audit line could not be written (' . get_class($e) . ').');
        }
    }
}
