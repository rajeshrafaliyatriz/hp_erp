<?php

namespace App\Console\Commands;

use App\Domain\Social\Agent\AgentRunner;
use App\Services\Platform\SchedulerGuards;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The social agent's clock (every minute): starts a run again when its worker never came, ends a run that never finished, and prepares the post of every daily agent whose
 * time is near (once per local day). It sends nothing to a network except the model and the picture sources; a post leaves only through the publisher after a person (or an
 * administrator's own agent) approved and scheduled it.
 */
class SocialAgentTick extends Command
{
    protected $signature = 'social:agent-tick';

    protected $description = 'Resumes stalled social agent runs, ends interrupted ones and prepares the daily agents that are due.';

    public function handle(AgentRunner $runner): int
    {
        // The table check reads information_schema: Schema::hasTable() throws on the live database (MariaDB 10.1).
        $tables = [SchedulerGuards::tableExists('g2g_social_agent_runs'), SchedulerGuards::tableExists('g2g_social_agents')];
        if (in_array(null, $tables, true)) {
            // The database could not be asked: a job that fails is seen in the run ledger, a job that quietly does nothing is not.
            Log::warning('social.agent_tick_database_unreachable');
            $this->error('The database could not be reached, so nothing was done.');

            return self::FAILURE;
        }
        if (in_array(false, $tables, true)) {
            $this->line('The social agent tables are not migrated yet; nothing to do.');

            return self::SUCCESS;
        }
        $r = $runner->tick();
        $this->line("Ended {$r['stale']} interrupted, resumed {$r['resumed']}, started {$r['daily']} daily.");

        return self::SUCCESS;
    }
}
