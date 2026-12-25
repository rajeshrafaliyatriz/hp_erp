<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\Onboarding\OnboardingWorkstreamController;
use App\Support\ColumnExists;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Put the three deduction flags of `tbluser` (pf_deduction, tds_deduction, pt_deduction) in HRIT's own words, 'Y' and 'N' (talent UI rework, 25 Dec 2026).
 *
 * Onboarding used to write 1 and 0; Payroll tests for 'Y' (and for 'N'), so a person whose flag holds 1 was never seen as "deducts PF" by payroll. The screen now writes 'Y' / 'N' and reads
 * every older encoding (1, 0, true, false, yes, no, y, n in any case) as the same thing, so nothing is lost by leaving old rows alone. This command is the opt-in way to make them agree.
 *
 * DRY RUN BY DEFAULT: it prints how many rows hold each flag in which state and changes nothing. With --apply it rewrites ONLY the values it can read as yes or no and that are not
 * already exactly 'Y' / 'N'. A blank or null is left alone (nobody said either), and so is any value it cannot read. `--tenant=<id>` limits it to one organisation. A second run changes nothing.
 */
class OnboardingNormalisePayrollFlags extends Command
{
    protected $signature = 'onboarding:normalise-payroll-flags {--apply : Write the values; without this nothing is changed} {--tenant= : Only this organisation (sub_institute_id)}';

    protected $description = 'Rewrite 1 / 0 / yes / no in the PF, TDS and PT deduction flags of tbluser as Y / N (dry run unless --apply)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $tenant = $this->option('tenant');
        $tenant = ($tenant === null || $tenant === '') ? null : (int) $tenant;

        $rows = [];

        foreach (OnboardingWorkstreamController::PAYROLL_FLAGS as $flag) {
            if (! ColumnExists::has('tbluser', $flag)) {
                $this->warn("tbluser has no {$flag} column: skipped.");
                continue;
            }

            $count = ['already' => 0, 'rewrite' => 0, 'blank' => 0, 'unreadable' => 0];
            $ids = [OnboardingWorkstreamController::FLAG_YES => [], OnboardingWorkstreamController::FLAG_NO => []];

            DB::table('tbluser')
                ->when($tenant !== null, fn ($q) => $q->where('sub_institute_id', $tenant))
                ->orderBy('id')
                ->select(['id', $flag])
                ->chunkById(500, function ($people) use ($flag, &$count, &$ids) {
                    foreach ($people as $person) {
                        $raw = $person->{$flag};

                        if ($raw === null || trim((string) $raw) === '') {
                            $count['blank']++;
                            continue;
                        }

                        $target = OnboardingWorkstreamController::flagOf($raw);

                        if ($target === null) {
                            $count['unreadable']++;
                        } elseif ((string) $raw === $target) {
                            $count['already']++;
                        } else {
                            $count['rewrite']++;
                            $ids[$target][] = (int) $person->id;
                        }
                    }
                });

            if ($apply) {
                foreach ($ids as $target => $list) {
                    foreach (array_chunk($list, 500) as $chunk) {
                        DB::table('tbluser')->whereIn('id', $chunk)->update([$flag => $target]);
                    }
                }
            }

            $rows[] = [$flag, $count['already'], $count['rewrite'], $count['blank'], $count['unreadable']];
        }

        $this->table(['flag', 'already Y/N', $apply ? 'rewritten' : 'would be rewritten', 'blank (left alone)', 'unreadable (left alone)'], $rows);
        $this->info($apply ? 'Applied.' : 'Dry run: nothing was changed. Pass --apply to write.');

        return self::SUCCESS;
    }
}
