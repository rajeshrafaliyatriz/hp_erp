<?php

namespace App\Console\Commands;

use App\Domain\Communication\Dispatch\Dispatcher;
use Illuminate\Console\Command;

/**
 * THE DELIVERY CLOCK FOR COMMUNICATION: one bounded tick (Docs/platform-services/communication/CONTRACT.md section 8).
 *
 * No queue worker is proven to run anywhere, so messages that have to wait (quiet hours, a retry after a temporary error, a send nobody was waiting for) are sent by this command,
 * run every minute by the scheduler. It sweeps what nobody will finish, sends what is due (never more than --batch messages or --max-seconds seconds), and writes its own heartbeat
 * so the Communication screen can say honestly whether the clock runs. Overlapping ticks are safe: each message is claimed by a compare-and-set.
 *
 * `--dry-run` counts and changes nothing, not even the heartbeat. `--tenant=ID` restricts a tick to one organisation (used when the clock is tried for the first time).
 */
class CommunicationsDispatch extends Command
{
    protected $signature = 'communications:dispatch {--tenant= : only this organisation} {--max-seconds= : stop starting new sends after this many seconds} {--batch= : at most this many messages} {--dry-run : count, change nothing}';

    protected $description = 'Send the Communication messages that are due, sweep the ones nobody will finish, and write the delivery clock\'s heartbeat';

    public function handle(Dispatcher $dispatcher): int
    {
        $tenant = $this->option('tenant');
        $summary = $dispatcher->tick(
            $tenant === null || $tenant === '' ? null : (int) $tenant,
            (int) ($this->option('max-seconds') ?: config('communication.dispatch.max_seconds', 50)),
            (int) ($this->option('batch') ?: config('communication.dispatch.batch', 25)),
            (bool) $this->option('dry-run'),
        );

        $this->line(sprintf(
            'communications:dispatch%s: %d due, %d attempted, swept %d expired and %d unknown, %.2f s%s',
            $this->option('dry-run') ? ' (dry run)' : '', $summary['due'], $summary['attempted'], $summary['swept_expired'], $summary['swept_unknown'], $summary['seconds'],
            $summary['error'] === null ? '' : ' | ERROR: ' . $summary['error'],
        ));

        return $summary['error'] === null ? self::SUCCESS : self::FAILURE;
    }
}
