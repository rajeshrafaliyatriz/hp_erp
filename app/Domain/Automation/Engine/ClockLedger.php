<?php

namespace App\Domain\Automation\Engine;

use App\Domain\Automation\Support\Utc;
use App\Services\Platform\SchedulerGuards;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The clock's own starts, read from the run ledger (`g2g_platform_task_runs`) for ClockHealth.
 *
 * The framework listener (App\Listeners\RecordScheduledTaskRun) writes one row each time `schedule:run` starts `automations:tick`: `started_at` in UTC to the millisecond, and a
 * `status` of ok, failed, skipped, or NULL while the run is open. That is a second witness to the clock besides the heartbeat, and it is the only one that survives a tick which dies
 * before it can write its heartbeat (the live clock of 29 Dec 2026: a row every minute, every one a failure, the heartbeat frozen).
 *
 * READ-ONLY AND ALWAYS ANSWERS. It reads at most the newest 120 rows of the last 24 hours through the index (task_key, started_at): no window function and no JSON function, because live
 * is MariaDB 10.1, and the gaps are worked out in PHP (ClockHealth). The table is asked about through information_schema (SchedulerGuards), never Schema::hasTable(), which throws on
 * 10.1. A missing table, an unreadable one, or any other problem is an empty list, which ClockHealth treats as "no ledger": the old rule, never an error on a screen that only wanted to
 * know whether the clock runs.
 */
final class ClockLedger
{
    /** The ledger's key for the clock: the artisan command name, which is how the listener writes every scheduled run. */
    public const TASK_KEY = 'automations:tick';

    private const TABLE = 'g2g_platform_task_runs';

    /**
     * @return list<array{at: CarbonImmutable, status: ?string}> newest first; empty when there is no ledger, nothing in the window, or the read failed
     */
    public static function starts(CarbonImmutable $now): array
    {
        try {
            if (! SchedulerGuards::tableIsThere(self::TABLE)) {
                return [];
            }

            $starts = [];
            $rows = DB::table(self::TABLE)
                ->where('task_key', self::TASK_KEY)
                ->where('started_at', '>=', Utc::ms($now->subHours(ClockHealth::LEDGER_HOURS)))
                ->orderByDesc('started_at')
                ->limit(ClockHealth::LEDGER_ROWS)
                ->get(['started_at', 'status']);

            foreach ($rows as $row) {
                $at = Utc::parse((string) $row->started_at);
                if ($at !== null) {
                    $starts[] = ['at' => $at, 'status' => $row->status === null ? null : (string) $row->status];
                }
            }

            return $starts;
        } catch (Throwable) {
            return [];
        }
    }
}
