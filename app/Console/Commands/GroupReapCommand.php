<?php

namespace App\Console\Commands;

use App\Services\Group\GroupDelegates;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sweep group delegates: any whose owner's grant is gone, whose owner is suspended or moved, or whose branch is no longer under the parent loses its tokens and
 * is marked revoked; delegate tokens that simply ran out are deleted (about 168 call sites resolve tokens without an expiry check, so an expired token must not
 * merely be idle). Idempotent and safe to run any time. Scheduled hourly in routes/console.php.
 *
 *   php artisan group:reap [--database=live]
 */
class GroupReapCommand extends Command
{
    protected $signature = 'group:reap {--database= : Connection to act on (default: the app default)}';

    protected $description = 'End group delegate access that is no longer authorised or has expired';

    public function handle(): int
    {
        if ($connection = $this->option('database')) {
            DB::setDefaultConnection($connection);
        }

        $report = GroupDelegates::reap();

        $this->info(sprintf('database: %s | delegates checked: %d | revoked: %d | tokens deleted: %d', DB::getDefaultConnection(), $report['checked'], $report['revoked'], $report['tokens']));

        return self::SUCCESS;
    }
}
