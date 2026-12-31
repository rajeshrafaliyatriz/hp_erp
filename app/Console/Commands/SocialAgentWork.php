<?php

namespace App\Console\Commands;

use App\Domain\Social\Agent\AgentRunner;
use App\Services\Platform\SchedulerGuards;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** Phase B of one social agent run: the picture, then the video when wanted. Started detached right after the draft is written; the clock (social:agent-tick) starts it again if it stalls. */
class SocialAgentWork extends Command
{
    protected $signature = 'social:agent-work {run : the id of the run to finish}';

    protected $description = 'Makes the picture (and the video, when wanted) of one social agent run.';

    public function handle(AgentRunner $runner): int
    {
        $there = SchedulerGuards::tableExists('g2g_social_agent_runs');
        if ($there === null) {
            // The database could not even be asked (no connection, a refused login): that is a failure to see, not a missing migration. The run waits for the clock, which says the same.
            Log::warning('social.agent_work_database_unreachable', ['run' => (int) $this->argument('run')]);
            $this->error('The database could not be reached, so nothing was done.');

            return self::FAILURE;
        }
        if ($there === false) {
            $this->line('The social agent tables are not migrated yet; nothing to do.');

            return self::SUCCESS;
        }
        $run = $runner->work((int) $this->argument('run'));
        $this->line($run ? "Run {$run->id}: {$run->status}." : 'Nothing to do: the run is finished, or another worker has it.');

        return self::SUCCESS;
    }
}
