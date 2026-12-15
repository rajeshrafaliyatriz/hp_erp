<?php

namespace App\Domain\Automation\Engine;

use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The clock's pulse: one row per host, written by every tick, read by the screen.
 *
 * ── WHY THIS EXISTS ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * On 14 Dec 2026 the clock ledger showed no run in the previous 24 hours on either database, and 40% of the dev event store had never reached a consumer: nothing
 * in the product said so. Everything time-based depends on one operating-system entry that no screen could see. This table is how the screen sees it: the last
 * tick, how long it took, and what it did, per host, so "the clock is not running" is a sentence on the page and not a surprise in a month.
 *
 * `status()` is the answer the screen shows: `running` (a tick in the last 2 minutes), `late` (the last 5), `stopped` (longer ago), or `never` (no tick has ever
 * been recorded on this database). The thresholds are config('automation.health').
 */
final class Heartbeat
{
    public static function host(): string
    {
        return mb_substr((string) (gethostname() ?: 'unknown-host'), 0, 120);
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public static function record(CarbonImmutable $startedAt, int $durationMs, array $summary, ?string $error): void
    {
        $host = self::host();
        $data = [
            'last_tick_at' => Utc::ms($startedAt),
            'last_duration_ms' => max(0, $durationMs),
            'last_summary' => mb_substr((string) json_encode($summary, JSON_UNESCAPED_SLASHES), 0, 500),
            'last_error' => $error === null ? null : mb_substr($error, 0, 500),
        ];
        if ($error === null) {
            $data['last_ok_at'] = Utc::ms($startedAt);
        }

        $updated = DB::table(Tables::HEARTBEAT)->where('host', $host)->update($data + ['ticks' => DB::raw('ticks + 1')]);
        if ($updated === 0) {
            try {
                DB::table(Tables::HEARTBEAT)->insert($data + ['host' => $host, 'ticks' => 1]);
            } catch (QueryException) {
                // Two first ticks on the same host raced: the other one inserted the row. Count this tick on it.
                DB::table(Tables::HEARTBEAT)->where('host', $host)->update($data + ['ticks' => DB::raw('ticks + 1')]);
            }
        }
    }

    /**
     * What the screen shows about the clock.
     *
     * @return array{status: string, last_tick_at: ?string, seconds_since: ?int, hosts: list<array<string, mixed>>, due_now: int, stuck_runs: int}
     */
    public static function status(CarbonImmutable $now, ?int $tenant = null): array
    {
        $rows = DB::table(Tables::HEARTBEAT)->orderByDesc('last_tick_at')->limit(10)->get();
        $latest = $rows->first();
        $seconds = $latest === null ? null : max(0, $now->getTimestamp() - Utc::parse($latest->last_tick_at)->getTimestamp());

        $status = 'never';
        if ($seconds !== null) {
            $status = $seconds <= (int) config('automation.health.running_seconds', 120) ? 'running'
                : ($seconds <= (int) config('automation.health.late_seconds', 300) ? 'late' : 'stopped');
        }

        $nowStr = Utc::str($now);
        $dueSchedules = DB::table(Tables::SCHEDULE)->where('active', 1)->where('next_fire_at', '<=', $nowStr)->when($tenant, fn ($q) => $q->where('sub_institute_id', $tenant))->count();
        $dueRuns = DB::table(Tables::RUN)->when($tenant, fn ($q) => $q->where('sub_institute_id', $tenant))->where(function ($q) use ($nowStr) {
            $q->where(fn ($q) => $q->where('status', Status::RUN_QUEUED)->where(fn ($q) => $q->whereNull('not_before')->orWhere('not_before', '<=', $nowStr)))
                ->orWhere(fn ($q) => $q->where('status', Status::RUN_WAITING)->where('wake_at', '<=', $nowStr));
        })->count();
        $stuck = DB::table(Tables::RUN)->when($tenant, fn ($q) => $q->where('sub_institute_id', $tenant))->where('status', Status::RUN_RUNNING)->where('lease_expires_at', '<', $nowStr)->count();

        return [
            'status' => $status,
            'last_tick_at' => $latest === null ? null : Utc::parse($latest->last_tick_at)->format('Y-m-d\TH:i:s\Z'),
            'seconds_since' => $seconds,
            'hosts' => $rows->map(static fn ($r) => [
                'host' => $r->host,
                'last_tick_at' => Utc::parse($r->last_tick_at)->format('Y-m-d\TH:i:s\Z'),
                'last_ok_at' => $r->last_ok_at === null ? null : Utc::parse($r->last_ok_at)->format('Y-m-d\TH:i:s\Z'),
                'ticks' => (int) $r->ticks,
                'last_duration_ms' => (int) $r->last_duration_ms,
                'last_error' => $r->last_error,
            ])->all(),
            'due_now' => $dueSchedules + $dueRuns,
            'stuck_runs' => $stuck,
        ];
    }
}
