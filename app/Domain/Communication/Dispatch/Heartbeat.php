<?php

namespace App\Domain\Communication\Dispatch;

use App\Domain\Communication\Store\Ledger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The delivery clock's own pulse (CONTRACT.md section 8), one row per host in `g2g_comm_heartbeat`.
 *
 * Nothing proves that a clock runs on any host here (no queue worker and no scheduler were ever shown to run on the live site), so the Communication screen must not ASSUME one: it
 * reads this row. Every tick of `communications:dispatch` writes it, so "the delivery clock is running" means a tick happened a minute ago, not that somebody once set it up.
 */
final class Heartbeat
{
    /** A tick this recent (seconds) counts as running; the clock is meant to tick every minute. */
    public const RUNNING_WITHIN = 150;

    /** Older than running but newer than this is "late"; older than this is "stopped". */
    public const LATE_WITHIN = 900;

    public static function host(): string
    {
        return mb_substr((string) (gethostname() ?: 'unknown-host'), 0, 120);
    }

    /** Writes one tick. Never throws: a clock that cannot say it ticked must still deliver. */
    public function beat(string $summary, ?string $error, int $durationMs): void
    {
        try {
            $now = Ledger::nowUtcMs();
            $host = self::host();
            $set = [
                'last_tick_at' => $now,
                'last_duration_ms' => max(0, $durationMs),
                'last_summary' => mb_substr($summary, 0, 500),
                'last_error' => $error === null ? null : mb_substr($error, 0, 500),
            ] + ($error === null ? ['last_ok_at' => $now] : []);

            $touched = DB::table('g2g_comm_heartbeat')->where('host', $host)->update($set + ['ticks' => DB::raw('ticks + 1')]);

            if ($touched > 0) {
                return;
            }

            try {
                DB::table('g2g_comm_heartbeat')->insert($set + ['host' => $host, 'ticks' => 1]);
            } catch (QueryException $e) {
                if (! Ledger::isDuplicate($e)) {
                    throw $e;
                }

                DB::table('g2g_comm_heartbeat')->where('host', $host)->update($set + ['ticks' => DB::raw('ticks + 1')]);
            }
        } catch (Throwable) {
            // see the docblock
        }
    }

    /**
     * What the screen's strip says. `never` = no tick was ever written; `running` / `late` / `stopped` by the age of the newest tick of ANY host.
     *
     * @return array{state: string, last_tick_at: ?string, seconds_since: ?int, last_summary: ?string, last_error: ?string}
     */
    public function status(?\DateTimeImmutable $now = null): array
    {
        try {
            $row = DB::table('g2g_comm_heartbeat')->orderByDesc('last_tick_at')->first(['last_tick_at', 'last_summary', 'last_error']);
        } catch (Throwable) {
            $row = null;
        }

        if ($row === null || $row->last_tick_at === null) {
            return ['state' => 'never', 'last_tick_at' => null, 'seconds_since' => null, 'last_summary' => null, 'last_error' => null];
        }

        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $at = new \DateTimeImmutable((string) $row->last_tick_at, new \DateTimeZone('UTC'));
        $age = max(0, $now->getTimestamp() - $at->getTimestamp());

        return [
            'state' => $age <= self::RUNNING_WITHIN ? 'running' : ($age <= self::LATE_WITHIN ? 'late' : 'stopped'),
            'last_tick_at' => (string) $row->last_tick_at,
            'seconds_since' => $age,
            'last_summary' => $row->last_summary,
            'last_error' => $row->last_error,
        ];
    }
}
