<?php

namespace App\Console\Commands;

use App\Domain\AI\ModuleAutomation\G2gDailyAgents;
use App\Domain\AI\ModuleAutomation\G2gTaskReviewer;
use App\Domain\AI\ModuleAutomation\G2gTaskRoleMapper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Runs the task agents an administrator switched on: link new tasks to job role tasks, check completed ones, run the daily requirements. */
class TaskRoleMapping extends Command
{
    protected $signature = 'ai:task-role-mapping {--institute= : only this organisation}';

    protected $description = 'Run the switched-on task agents: job role mapping, completed task check, daily requirements';

    public function handle(G2gTaskRoleMapper $mapper, G2gTaskReviewer $reviewer, G2gDailyAgents $daily): int
    {
        $only = (int) $this->option('institute');
        $failed = false;
        // A long run may still be going when the next one is due: the second one leaves it alone.
        $lock = $only > 0 ? Cache::lock("task_agents_run:{$only}", 900) : null;
        if ($lock !== null && ! $lock->get()) {
            return self::SUCCESS;
        }
        foreach ($only > 0 ? [$only] : $mapper->enabledInstitutes() as $inst) {
            // One organisation's failure (a used-up model, a lock) must not stop the others; the next pass tries again.
            try {
                $r = $mapper->runAuto($inst);
                $this->line("institute {$inst}: {$r['checked']} checked, {$r['linked']} linked, {$r['waiting']} waiting for a person");
            } catch (Throwable $e) {
                $failed = true;
                report($e);
                $this->error("institute {$inst}: " . mb_substr($e->getMessage(), 0, 200));
            }
        }

        foreach ($only > 0 ? [$only] : $reviewer->enabledInstitutes() as $inst) {
            try {
                $r = $reviewer->runAuto($inst);
                $this->line("institute {$inst}: {$r['checked']} completed task(s) checked, {$r['approved']} approved, {$r['sent_back']} sent back, {$r['left']} left");
            } catch (Throwable $e) {
                $failed = true;
                report($e);
                $this->error("institute {$inst}: " . mb_substr($e->getMessage(), 0, 200));
            }
        }
        foreach ($only > 0 ? [$only] : $daily->enabledInstitutes() as $inst) {
            $this->line("institute {$inst}: " . $daily->runDue($inst) . ' daily agent(s) run');
        }

        $lock?->release();

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
