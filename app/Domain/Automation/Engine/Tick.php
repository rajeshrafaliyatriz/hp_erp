<?php

namespace App\Domain\Automation\Engine;

use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Support\Utc;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One beat of the workflow clock: everything that has come due, in a fixed order, inside a time budget, and a heartbeat that says so.
 *
 * The order, and why:
 *   1. schedules   a slot whose time has come becomes a queued run (or a missed / skipped record)
 *   2. events      an event a workflow listens for becomes a queued run
 *   3. runs        queued and waking runs are claimed and executed, fairly across organisations, until the batch or the deadline
 *   4. the reaper  runs whose worker died are put back (after the work, so a run the executor just released is not mistaken for dead)
 *   5. pruning     once an hour, finished runs older than the retention are removed a chunk at a time
 *
 * Each phase is isolated: if one throws, it is logged, the heartbeat carries the error, and the next phase still runs. A tick never needs a queue worker: it does
 * its own work, in the foreground, and ends well inside the minute (config `automation.tick.max_seconds`). It is registered WITHOUT runInBackground on purpose:
 * on the Windows development machines the background wrapper never reports that it finished, which left 25 of 235 ledger rows open and its overlap lock held.
 */
final class Tick
{
    public function __construct(
        private readonly ?RunExecutor $executor = null,
        private readonly ?ScheduleMaterializer $schedules = null,
        private readonly ?EventIntake $events = null,
        private readonly Reaper $reaper = new Reaper(),
        private readonly Pruner $pruner = new Pruner(),
    ) {
    }

    /**
     * @return array<string, mixed> what happened, per phase (also stored, trimmed, as the heartbeat's summary)
     */
    public function run(?int $tenant = null, ?int $maxSeconds = null, ?int $batch = null): array
    {
        $started = Utc::now();
        $t0 = microtime(true);
        $maxSeconds ??= (int) config('automation.tick.max_seconds', 50);
        $batch ??= (int) config('automation.tick.batch', 25);
        $deadline = $started->addSeconds(max(1, $maxSeconds));

        $registry = ProviderRegistry::shared();
        $executor = $this->executor ?? new RunExecutor($registry);
        $schedules = $this->schedules ?? new ScheduleMaterializer();
        $events = $this->events ?? new EventIntake($registry);

        $summary = [];
        $errors = [];
        $phase = function (string $name, callable $work) use (&$summary, &$errors) {
            try {
                $summary[$name] = $work();
            } catch (Throwable $e) {
                report($e);
                $errors[] = $name . ': ' . mb_substr($e->getMessage(), 0, 160);
                $summary[$name] = 'failed';
            }
        };

        $phase('schedules', fn () => $schedules->run(Utc::now(), $batch, $tenant));
        $phase('events', fn () => $events->run(Utc::now(), $batch * 4, $tenant));
        $phase('runs', fn () => $executor->runDue(Utc::now(), $deadline, $batch, $tenant));
        $phase('reaped', fn () => $this->reaper->run(Utc::now()));
        if (Cache::add('automation:pruned:' . $started->format('YmdH'), 1, 3600)) {
            $phase('pruned', fn () => $this->pruner->run(Utc::now()));
        }

        $summary['ms'] = (int) round((microtime(true) - $t0) * 1000);

        try {
            Heartbeat::record($started, $summary['ms'], $summary, $errors === [] ? null : implode('; ', $errors));
        } catch (Throwable $e) {
            // The pulse must never be the reason a tick fails; but a clock that cannot write its pulse is worth a log line.
            report($e);
        }

        return $summary + ['errors' => $errors];
    }
}
