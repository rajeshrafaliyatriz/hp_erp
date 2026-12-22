<?php

namespace App\Domain\Communication\Dispatch;

use App\Domain\Communication\Core\MessageState;
use App\Domain\Communication\Store\Ledger;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The delivery clock: one tick of `communications:dispatch` (CONTRACT.md section 8). It needs no queue worker; it is a command that does a bounded amount of work and writes its own
 * heartbeat.
 *
 * A TICK:
 *   1. SWEEPS what nobody will ever finish: a waiting message past its expiry becomes `not_sent` (a clock that starts late must never flood people with week-old messages);
 *      a claim whose lease ran out (the sender died mid-send) becomes `unknown`, never "failed" and never retried; an old `sending` row from the legacy seam, which cannot see failures,
 *      becomes `unknown` after `legacy_unknown_after_minutes`.
 *   2. SENDS what is due: `waiting` messages whose time has come, oldest first, at most `batch` of them and for at most `max_seconds`. Each goes through Attempt, so the claim is a
 *      compare-and-set and two ticks that overlap cannot send the same message twice.
 *   3. WRITES the heartbeat, with a one-line summary and any error.
 *
 * A dry run counts and changes nothing, not even the heartbeat.
 */
final class Dispatcher
{
    public function __construct(
        private readonly Ledger $ledger = new Ledger(),
        private readonly Attempt $attempt = new Attempt(),
        private readonly Heartbeat $heartbeat = new Heartbeat(),
    ) {
    }

    /** @return array{swept_expired: int, swept_unknown: int, due: int, attempted: int, by_state: array<string, int>, seconds: float, error: ?string} */
    public function tick(?int $tenant = null, int $maxSeconds = 50, int $batch = 25, bool $dryRun = false): array
    {
        $started = microtime(true);
        $summary = ['swept_expired' => 0, 'swept_unknown' => 0, 'due' => 0, 'attempted' => 0, 'by_state' => [], 'seconds' => 0.0, 'error' => null];

        if (! Ledger::ready()) {
            $summary['error'] = 'The message tables are not on this database yet.';

            return $summary;
        }

        try {
            $summary = $this->sweep($summary, $tenant, $dryRun);
            $worker = Heartbeat::host() . ':' . getmypid();
            $due = $this->due($tenant, $batch);
            $summary['due'] = count($due);

            if (! $dryRun) {
                foreach ($due as $id) {
                    if (microtime(true) - $started >= $maxSeconds) {
                        break;
                    }

                    $done = $this->attempt->run($id, $worker);

                    if ($done !== null) {
                        $summary['attempted']++;
                        $summary['by_state'][$done['state']] = ($summary['by_state'][$done['state']] ?? 0) + 1;
                    }
                }
            }
        } catch (Throwable $e) {
            $summary['error'] = class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 200);
        }

        $summary['seconds'] = round(microtime(true) - $started, 2);

        if (! $dryRun) {
            $this->heartbeat->beat($this->line($summary), $summary['error'], (int) round($summary['seconds'] * 1000));
        }

        return $summary;
    }

    /** @return list<int> the ids of the messages that are due now, oldest first */
    private function due(?int $tenant, int $batch): array
    {
        $now = Ledger::nowUtc();

        return DB::table(Ledger::MESSAGE)
            ->where('state', MessageState::WAITING)->where('source', 'communicator')
            ->where(static fn ($q) => $q->whereNull('not_before')->orWhere('not_before', '<=', $now))
            ->when($tenant !== null, static fn ($q) => $q->where('sub_institute_id', $tenant))
            ->orderBy('id')->limit(max(1, $batch))->pluck('id')->map(static fn ($id) => (int) $id)->all();
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function sweep(array $summary, ?int $tenant, bool $dryRun): array
    {
        $now = Ledger::nowUtc();
        $scope = static fn ($q) => $q->when($tenant !== null, static fn ($w) => $w->where('sub_institute_id', $tenant));

        $expired = $scope(DB::table(Ledger::MESSAGE)->where('state', MessageState::WAITING)->whereNotNull('expires_at')->where('expires_at', '<', $now))->get(['id']);
        foreach ($expired as $row) {
            if ($dryRun || $this->ledger->move((int) $row->id, MessageState::NOT_SENT, 'reaper', ['reason_code' => 'expired', 'reason' => 'This message waited too long to be sent and was not sent.'], null, 'Expired.')) {
                $summary['swept_expired']++;
            }
        }

        $lost = $scope(DB::table(Ledger::MESSAGE)->where('state', MessageState::SENDING)->where('source', 'communicator')->whereNotNull('lease_expires_at')->where('lease_expires_at', '<', $now))->get(['id']);
        $legacyBefore = gmdate('Y-m-d H:i:s', time() - max(1, (int) config('communication.legacy_unknown_after_minutes', 10)) * 60);
        $old = $scope(DB::table(Ledger::MESSAGE)->where('state', MessageState::SENDING)->where('source', 'legacy')->where('updated_at', '<', $legacyBefore))->get(['id']);

        foreach ($lost->merge($old) as $row) {
            if ($dryRun || $this->ledger->move((int) $row->id, MessageState::UNKNOWN, 'reaper', [
                'claimed_by' => null, 'lease_expires_at' => null, 'reason_code' => 'no_answer',
                'reason' => 'The sender stopped before it could say whether the message went. Check with the provider before sending it again.',
            ], null, 'No answer was recorded.')) {
                $summary['swept_unknown']++;
            }
        }

        return $summary;
    }

    /** @param  array<string, mixed>  $s */
    private function line(array $s): string
    {
        $states = [];
        foreach ($s['by_state'] as $state => $n) {
            $states[] = "{$n} {$state}";
        }

        return "{$s['attempted']} of {$s['due']} due" . ($states === [] ? '' : ' (' . implode(', ', $states) . ')')
            . ($s['swept_expired'] + $s['swept_unknown'] > 0 ? ", swept {$s['swept_expired']} expired and {$s['swept_unknown']} unknown" : '') . " in {$s['seconds']} s";
    }
}
