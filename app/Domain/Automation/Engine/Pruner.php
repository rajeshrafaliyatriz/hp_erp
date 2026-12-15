<?php

namespace App\Domain\Automation\Engine;

use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Removes the engine's own finished bookkeeping once it is old, a chunk at a time.
 *
 * Why it exists: the run ledger grows by one row per firing for ever, and this estate's oldest database is MariaDB 10.1 on a small server. History that nobody
 * will open after a year is not worth the table scans it costs everyone else. What is removed: runs in a FINISHED state (succeeded, failed, cancelled, skipped,
 * missed) older than `automation.retention_days` (default 365), and their steps. What is never removed: a run still queued, running or waiting, any workflow
 * definition, and every published version (the history of who changed what stays for good).
 */
final class Pruner
{
    public function run(CarbonImmutable $now): int
    {
        $cutoff = Utc::str($now->subDays(max(1, (int) config('automation.retention_days', 365))));
        $chunk = max(1, (int) config('automation.prune_chunk', 500));

        $ids = DB::table(Tables::RUN)->whereIn('status', Status::RUN_TERMINAL)->where('created_at', '<', $cutoff)->orderBy('id')->limit($chunk)->pluck('id')->all();
        if ($ids === []) {
            return 0;
        }

        DB::table(Tables::STEP)->whereIn('run_id', $ids)->delete();
        DB::table(Tables::RUN)->whereIn('id', $ids)->delete();

        return count($ids);
    }
}
