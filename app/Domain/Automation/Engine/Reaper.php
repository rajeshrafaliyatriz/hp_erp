<?php

namespace App\Domain\Automation\Engine;

use App\Domain\Automation\Support\Audit;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Takes back runs whose worker died.
 *
 * A claimed run carries a lease that the worker renews after every step. A run still `running` once its lease has run out belongs to a process that crashed,
 * was killed, or hung. The reaper puts it back in the queue; the steps that already succeeded stay succeeded and are skipped, and the step that was in flight is
 * attempted again (every action is idempotent for its key, so a step that DID complete just before the crash is recognised, not repeated).
 *
 * A run that has been reaped `automation.tick.max_claims` times is failed instead (reason: "The worker stopped before finishing"), because a run that kills its
 * worker every time must not be retried for ever. The counter is `reaped`, separate from `attempt`: a long, honest run with several waits is claimed many times
 * and must not be mistaken for a crashing one.
 *
 * Every change is a compare-and-set on `status = running AND lease_expires_at < now`, so a worker that was merely slow and renews its lease at the last moment
 * wins, and the reaper changes nothing.
 */
final class Reaper
{
    /** @return array{requeued: int, failed: int} */
    public function run(CarbonImmutable $now, int $limit = 100): array
    {
        $stats = ['requeued' => 0, 'failed' => 0];
        $nowStr = Utc::str($now);
        $max = max(1, (int) config('automation.tick.max_claims', 3));

        $expired = DB::table(Tables::RUN)->where('status', Status::RUN_RUNNING)->where('lease_expires_at', '<', $nowStr)->orderBy('id')->limit($limit)
            ->get(['id', 'reaped', 'sub_institute_id', 'automation_id', 'version_id']);

        foreach ($expired as $run) {
            $still = fn () => DB::table(Tables::RUN)->where('id', $run->id)->where('status', Status::RUN_RUNNING)->where('lease_expires_at', '<', $nowStr);

            if ((int) $run->reaped + 1 >= $max) {
                $changed = $still()->update([
                    'status' => Status::RUN_FAILED, 'reason' => 'The worker stopped before finishing.', 'finished_at' => Utc::ms($now),
                    'claimed_by' => null, 'lease_expires_at' => null, 'reaped' => DB::raw('reaped + 1'), 'updated_at' => $nowStr,
                ]);
                if ($changed === 1) {
                    $stats['failed']++;
                    DB::table(Tables::STEP)->where('run_id', $run->id)->whereIn('status', [Status::STEP_RUNNING, Status::STEP_RETRY_WAIT])
                        ->update(['status' => Status::STEP_FAILED, 'error' => 'The worker stopped before finishing.', 'finished_at' => Utc::ms($now)]);
                    Audit::record('automation.run_failed', (int) $run->sub_institute_id, (int) $run->automation_id, null, ['run_id' => (int) $run->id, 'reason' => 'worker stopped'],
                        'automation:run_failed:' . $run->id, 'automation_run', (int) $run->id);
                    $this->watchFailures($run);
                }

                continue;
            }

            $changed = $still()->update([
                'status' => Status::RUN_QUEUED, 'claimed_by' => null, 'lease_expires_at' => null, 'reaped' => DB::raw('reaped + 1'), 'updated_at' => $nowStr,
            ]);
            if ($changed === 1) {
                $stats['requeued']++;
            }
        }

        return $stats;
    }

    private function watchFailures(object $run): void
    {
        $automation = DB::table(Tables::AUTOMATION)->where('id', $run->automation_id)->first();
        $version = DB::table(Tables::VERSION)->where('id', $run->version_id)->first();
        if ($automation === null || $version === null) {
            return;
        }
        $settings = (array) (json_decode((string) $version->definition, true)['settings'] ?? []);
        Lifecycle::pauseIfFailingRepeatedly($automation, (int) ($settings['pause_after_failures'] ?? 5));
    }
}
