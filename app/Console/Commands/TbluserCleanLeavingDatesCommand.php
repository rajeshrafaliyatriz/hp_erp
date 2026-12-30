<?php

namespace App\Console\Commands;

use App\Services\Attendance\ShiftSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * TURN THE "NEVER" ZERO DATES OF `tbluser.terminated_date` INTO EMPTY (S2 / E, 30 Dec 2026).
 *
 *   php artisan tbluser:clean-leaving-dates [--tenant=ID]                      dry run: counts and ids, writes nothing
 *   php artisan tbluser:clean-leaving-dates --apply --backup=path/to/ids.csv   writes
 *
 * A legacy import wrote `0000-00-00` where it meant "never left": 100 active people of one organisation hold it on the development database and on the live one. Every reader that asks
 * "has this person left?" with `terminated_date IS NULL` (the headcount, the KPI cards, the org chart, the Intelligence readers) therefore counts those 100 people as having LEFT, while the new
 * access gate (`CurrentEmployee::leavingDate`) correctly reads a zero date as empty. This command makes the source agree with the gate.
 *
 * SAFE BY DESIGN. Nothing but `terminated_date` of a row that holds exactly the zero date is touched, one transaction per organisation, and `--apply` refuses to start without `--backup=`: the
 * person ids and the old value go to that file BEFORE the first update (the file is created, never appended to), so the change can be undone by hand. A re-run finds nothing. The value written
 * is NULL, which every reader already treats as "never".
 *
 * ON THE LIVE DATABASE THIS IS THE OWNER'S: it is a data change on a shared host, listed in the progress file with its dry-run count. Dev needs no go.
 */
class TbluserCleanLeavingDatesCommand extends Command
{
    protected $signature = 'tbluser:clean-leaving-dates {--tenant= : only this organisation} {--apply : write the change} {--backup= : file the ids and old values are saved to before --apply writes}';

    protected $description = 'Turn a zero terminated_date (0000-00-00) of tbluser into empty. Dry run unless --apply and --backup are given.';

    public function handle(): int
    {
        if (! ShiftSchema::hasColumn('tbluser', 'terminated_date')) {
            $this->info('This server has no leaving-date column: nothing to do.');

            return self::SUCCESS;
        }

        $apply = (bool) $this->option('apply');
        $backup = $this->option('backup') !== null ? (string) $this->option('backup') : null;
        if ($apply && ($backup === null || trim($backup) === '')) {
            $this->error('--apply needs --backup=<file>: the ids and old values are saved there first.');

            return self::INVALID;
        }

        $query = DB::table('tbluser')->where('terminated_date', '<', '1000-01-01')->whereNotNull('terminated_date');
        if ($this->option('tenant') !== null) {
            $query->where('sub_institute_id', (int) $this->option('tenant'));
        }

        $rows = $query->orderBy('sub_institute_id')->orderBy('id')->get(['id', 'sub_institute_id', 'status']);
        if ($rows->isEmpty()) {
            $this->info('No zero leaving dates: nothing to do.');

            return self::SUCCESS;
        }

        foreach ($rows->groupBy('sub_institute_id') as $org => $group) {
            $this->line(sprintf('  org %s: %d person(s) hold a zero leaving date (%d active)', $org, $group->count(), $group->where('status', 1)->count()));
        }

        if (! $apply) {
            $this->info('Dry run: ' . $rows->count() . ' row(s) would change from 0000-00-00 to empty. Nothing was written.');

            return self::SUCCESS;
        }

        $lines = ["id,sub_institute_id,terminated_date_before"];
        foreach ($rows as $row) {
            $lines[] = $row->id . ',' . $row->sub_institute_id . ',0000-00-00';
        }
        if (file_put_contents($backup, implode("\n", $lines) . "\n") === false) {
            $this->error('Could not write the backup file: nothing was changed.');

            return self::FAILURE;
        }

        $changed = 0;
        foreach ($rows->groupBy('sub_institute_id') as $org => $group) {
            DB::transaction(function () use ($org, $group, &$changed) {
                $changed += DB::table('tbluser')->where('sub_institute_id', (int) $org)->whereIn('id', $group->pluck('id')->all())
                    ->where('terminated_date', '<', '1000-01-01')->update(['terminated_date' => null]);
            });
        }

        $this->info("Done: {$changed} row(s) changed to empty. The ids and old values are in the backup file.");

        return self::SUCCESS;
    }
}
