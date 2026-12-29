<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Services\Lms\Builder\G2gAutopilotNudge;
use Illuminate\Support\Facades\Cache;

/**
 * Makes a switched-on task agent work WITHOUT anyone starting a scheduler, the same way the course autopilot does: after a web
 * response is sent, an organisation whose agent is on and was not looked at for about 5 minutes gets one background run.
 * Honest limit: it runs while the system is in use; with nobody using it and no scheduler, nothing wakes it.
 */
class G2gTaskAgentsNudge
{
    /** @param (callable(int):void)|null $spawner a test replaces it */
    public function __construct(private readonly mixed $spawner = null)
    {
    }

    /** @return list<int> the organisations a run was started for */
    public function run(): array
    {
        if (! Cache::add('task_agents_nudge', 1, 20)) {
            return [];
        }
        $institutes = array_unique(array_merge(
            app(G2gTaskRoleMapper::class)->enabledInstitutes(),
            app(G2gTaskReviewer::class)->enabledInstitutes(),
            app(G2gDailyAgents::class)->enabledInstitutes(),
        ));
        $started = [];
        foreach ($institutes as $inst) {
            if (Cache::add("task_agents_spawn:{$inst}", 1, G2gAutopilotNudge::DUE_AFTER_SECONDS) && $this->spawn((int) $inst)) {
                $started[] = (int) $inst;
            }
        }

        return $started;
    }

    /** Starts the run detached from this request. False when the host forbids starting processes (only a scheduler works there). */
    private function spawn(int $inst): bool
    {
        if ($this->spawner !== null) {
            ($this->spawner)($inst);

            return true;
        }
        $off = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (! function_exists('popen') || ! function_exists('exec') || in_array('popen', $off, true) || in_array('exec', $off, true)) {
            return false;
        }
        $cmd = escapeshellarg(G2gAutopilotNudge::phpBinary()) . ' ' . escapeshellarg(base_path('artisan')) . ' ai:task-role-mapping --institute=' . $inst;
        if (PHP_OS_FAMILY === 'Windows') {
            $h = popen('start /B "" ' . $cmd . ' > NUL 2>&1', 'r');

            return $h !== false && pclose($h) !== -1;
        }
        exec($cmd . ' > /dev/null 2>&1 &');

        return true;
    }
}
