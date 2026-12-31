<?php

namespace App\Console\Commands;

use App\Services\Talent\ExitAccessService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * THE DAILY JOB OF THE TWO DOORS (S2 / E, 30 Dec 2026): closes what is DUE and nothing else.
 *
 *   php artisan exit:apply-access-doors [--tenant=ID] [--dry-run] [--limit=N]
 *
 * For every exit case whose last working day has passed (the organisation's own day), the exit not withdrawn and the person's newest: Door 1 (the person's leaving date is written, so the access
 * gate leaves them only their own payslips and documents), and Door 2 once the grace window is over (login off, sign-ins ended). It is LEVEL-TRIGGERED: it does not ask "did I run at midnight?"
 * but "what is due now?", so a clock that stopped for a day, or ticks only every 30 minutes, catches up on its next run, and a second run does nothing. The work is the same service the buttons use
 * (`ExitAccessService`), so a press and a run cannot disagree.
 *
 * `--dry-run` writes nothing and prints exactly what a real run would do, with the reason for everything it would leave alone (the last administrator of an organisation, a person who joined after
 * the exit, a leaving date changed by hand). Ids only: no names and no e-mail addresses reach the output.
 *
 * NOT SCHEDULED, ON PURPOSE (the owner's rule of 31 Dec 2026: "nothing closes by itself; until an administrator removes a person they stay"). Nothing in `routes/console.php` runs this and no
 * setting can start it; it is a tool. The dry run says who is due, an administrator closes a door with the button on the exit case, or deactivates the person in the Employee Directory. A
 * real run by hand (without `--dry-run`) closes every case that is due at once, so read the dry run first.
 */
class ExitApplyAccessDoorsCommand extends Command
{
    protected $signature = 'exit:apply-access-doors {--tenant= : only this organisation} {--dry-run : write nothing, print what would be done} {--limit= : take on at most this many exit cases per organisation}';

    protected $description = 'Close the work access (Door 1) and switch off the login (Door 2) of people whose last working day, and grace window, have passed.';

    public function handle(ExitAccessService $service): int
    {
        if (! ExitAccessService::available()) {
            $this->info('This server has not made the exit-case access columns yet: nothing to do.');

            return self::SUCCESS;
        }

        $dry = (bool) $this->option('dry-run');
        $limit = $this->option('limit') !== null && ctype_digit((string) $this->option('limit')) ? max(1, (int) $this->option('limit')) : null;

        $tenants = $this->option('tenant') !== null
            ? [(int) $this->option('tenant')]
            : DB::table('talent_offboarding_cases')->whereNull('deleted_at')->whereNotNull('last_working_day')->distinct()->orderBy('sub_institute_id')->pluck('sub_institute_id')->map(fn ($t) => (int) $t)->all();

        $totals = ['work_closed' => 0, 'login_closed' => 0, 'skipped' => 0, 'blocked' => 0, 'failed' => 0];

        foreach ($tenants as $tenant) {
            if ($tenant <= 0) {
                continue;
            }

            try {
                $result = $service->applyDue($tenant, $dry, $limit);
            } catch (Throwable $e) {
                report($e);
                $this->error("Organisation {$tenant}: failed (" . class_basename($e) . '). The other organisations carry on.');
                $totals['failed']++;

                continue;
            }

            foreach ($result['rows'] as $row) {
                $this->line(sprintf(
                    '  org %d  case %d  person %d  last day %s  %s  %s: %s',
                    $tenant, $row['case_id'], $row['user_id'], $row['last_working_day'] ?? '-', $row['door'], $row['action'], $row['reason']
                ));
            }
            foreach ($totals as $key => $_) {
                $totals[$key] += $result['counts'][$key];
            }
        }

        $this->info(sprintf(
            '%s: work access %s %d, logins %s %d, left alone %d, blocked %d, failed %d.',
            $dry ? 'Dry run (nothing was written)' : 'Done',
            $dry ? 'to close' : 'closed', $totals['work_closed'],
            $dry ? 'to switch off' : 'switched off', $totals['login_closed'],
            $totals['skipped'], $totals['blocked'], $totals['failed']
        ));

        return $totals['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
