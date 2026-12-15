<?php

namespace App\Console\Commands;

use App\Domain\Automation\Engine\Heartbeat;
use App\Domain\Automation\Engine\Tick;
use App\Domain\Automation\Support\Utc;
use Illuminate\Console\Command;

/**
 * The workflow clock: start every scheduled workflow whose time has come, react to the events workflows listen for, run what is waiting, and write the pulse.
 *
 * Registered in routes/console.php every minute, in the FOREGROUND (see Tick for why), `withoutOverlapping` and `onOneServer`. It needs no queue worker.
 *
 *   php artisan automations:tick                  one tick, now
 *   php artisan automations:tick --status         say whether the clock is alive (reads the heartbeat; changes nothing)
 *   php artisan automations:tick --tenant=7       only that organisation's work (the pulse is still written)
 *   php artisan automations:tick --max-seconds=20 --batch=10
 *
 * Exit code 0 when every phase ran, 1 when a phase failed (the others still ran).
 */
class AutomationsTick extends Command
{
    protected $signature = 'automations:tick {--status : Only report whether the clock is alive} {--tenant= : Restrict the work to one organisation} {--max-seconds= : Time budget in seconds} {--batch= : Runs started per tick}';

    protected $description = 'Start due workflows, react to events, run what is waiting and write the clock\'s heartbeat.';

    public function handle(): int
    {
        if ($this->option('status')) {
            $status = Heartbeat::status(Utc::now(), $this->tenant());
            $this->line('clock: ' . $status['status'] . ($status['seconds_since'] === null ? '' : ' (last tick ' . $status['seconds_since'] . ' s ago)'));
            $this->line('due now: ' . $status['due_now'] . ', stuck runs: ' . $status['stuck_runs']);
            foreach ($status['hosts'] as $host) {
                $this->line(sprintf('  %-28s last %s, %d ticks, %d ms%s', $host['host'], $host['last_tick_at'], $host['ticks'], $host['last_duration_ms'], $host['last_error'] ? ', ERROR: ' . $host['last_error'] : ''));
            }

            return self::SUCCESS;
        }

        foreach (['tenant', 'max-seconds', 'batch'] as $numeric) {
            $value = $this->option($numeric);
            if ($value !== null && (! ctype_digit((string) $value) || (int) $value < 1)) {
                $this->error("--{$numeric} must be a whole number of 1 or more. Nothing was run.");

                return self::FAILURE;
            }
        }

        $result = (new Tick())->run(
            $this->tenant(),
            $this->option('max-seconds') === null ? null : (int) $this->option('max-seconds'),
            $this->option('batch') === null ? null : (int) $this->option('batch'),
        );

        $errors = $result['errors'];
        unset($result['errors']);
        $this->line('tick: ' . json_encode($result, JSON_UNESCAPED_SLASHES));
        foreach ($errors as $error) {
            $this->error($error);
        }

        return $errors === [] ? self::SUCCESS : self::FAILURE;
    }

    private function tenant(): ?int
    {
        return $this->option('tenant') === null ? null : (int) $this->option('tenant');
    }
}
