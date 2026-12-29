<?php

namespace App\Console\Commands;

use App\Services\Graph\GraphSyncAlertNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Depth/staleness/dead-letter watchdog for `g2g_graph_outbox`, mirroring
 * next_lms_erp's `neo4j-outbox-depth` scheduled check (`Kernel.php`) — added
 * 2026-12-28 after `LaravelScheduler_hp_erp` sat Disabled for ~67 hours with
 * nothing noticing. `g2g:graph-drain` already returns FAILURE when a row is
 * freshly dead-lettered in that run, but that only ever catches a drain that
 * is still running; this catches depth/staleness growing while nothing runs
 * it at all.
 */
class GraphOutboxHealthAlertCommand extends Command
{
    protected $signature = 'g2g:graph-outbox-health-alert
        {--depth-threshold=500 : alert when pending+processing rows exceed this}
        {--stale-minutes=15 : alert when the oldest pending row has waited longer than this}';

    protected $description = 'Check g2g_graph_outbox depth/staleness/dead-letter count and email an alert on breach (and on recovery)';

    public function handle(GraphSyncAlertNotifier $notifier): int
    {
        $pending = DB::table('g2g_graph_outbox')->whereIn('status', ['pending', 'processing'])->count();
        $deadLetters = DB::table('g2g_graph_outbox')->where('status', 'dead_letter')->count();
        $oldestPending = DB::table('g2g_graph_outbox')->where('status', 'pending')->min('created_at');
        // abs(): Carbon 3 (Laravel 12) returns a SIGNED diff by default — negative
        // when $oldestPending is in the past relative to now() — so an unguarded
        // diffInMinutes() here would make a genuinely stale backlog read as a large
        // NEGATIVE number, which never exceeds a positive --stale-minutes threshold
        // and would silently defeat this exact check. Confirmed live 2026-12-28.
        $stalledMinutes = $oldestPending === null ? 0 : abs(now()->diffInMinutes($oldestPending));

        $depthThreshold = (int) $this->option('depth-threshold');
        $staleThreshold = (int) $this->option('stale-minutes');

        $unhealthy = $pending > $depthThreshold || $stalledMinutes > $staleThreshold || $deadLetters > 0;

        $context = [
            'pending'          => $pending,
            'dead_letters'     => $deadLetters,
            'oldest_pending'   => $oldestPending,
            'stalled_minutes'  => $stalledMinutes,
        ];

        if ($unhealthy) {
            $this->warn('g2g_graph_outbox is unhealthy: ' . json_encode($context));
            $notifier->unhealthy('G2G', "pending={$pending}, dead_letters={$deadLetters}, oldest pending row stalled {$stalledMinutes}m", $context);

            return self::FAILURE;
        }

        $this->info('g2g_graph_outbox is healthy.');
        $notifier->resolved('G2G', 'backlog drained, no stalled pending rows, no dead letters');

        return self::SUCCESS;
    }
}
