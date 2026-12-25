<?php

namespace App\Services\Lms\Builder;

use App\Services\Lms\Builder\CourseSources\CourseSources;
use Illuminate\Support\Facades\Cache;

/**
 * Makes a switched-on course autopilot work WITHOUT anyone starting a scheduler.
 *
 * The Laravel scheduler (`schedule:run` every minute) is the proper clock, and when it runs it does the same work. But a person
 * who presses "switch on" must not need a terminal or a cron line, so every request the application serves also asks, after its
 * response has been sent, "is an autopilot due?". If one is (switched on, and no check for about 5 minutes, and none running),
 * one cycle is started as a separate background process: ONE course per cycle, then it stops. This is the same trick WordPress
 * uses for its own cron.
 *
 * Cheap on purpose: at most one look every 20 seconds for the whole application (a cache lock), and a cycle for the same
 * organisation and source is never started twice within 4.5 minutes. Honest limit: it runs while the system is in use (any page
 * open, including the autopilot page itself); with nobody using it and no scheduler, nothing wakes it.
 */
class G2gAutopilotNudge
{
    public const DUE_AFTER_SECONDS = 270;

    /** @param (callable(int,string):void)|null $spawner  (institute, source key) => starts a background cycle; a test replaces it */
    public function __construct(private readonly mixed $spawner = null)
    {
    }

    /** @return array<int,string> the "source/institute" cycles that were started */
    public function run(): array
    {
        if (! Cache::add('course_autopilot_nudge', 1, 20)) {
            return [];
        }
        $started = [];
        foreach (CourseSources::all() as $source) {
            $pilot = new G2gCompetencyAutopilot(null, null, $source);
            foreach ($pilot->enabledInstitutes() as $inst) {
                $s = $pilot->settings($inst);
                $last = $s['last_run']['at'] ?? null;
                $age = $last === null ? PHP_INT_MAX : (int) \Illuminate\Support\Carbon::parse($last)->diffInSeconds(now());
                $r = $s['running'] ?? null;
                $running = is_array($r) && ! empty($r['started_at']) && \Illuminate\Support\Carbon::parse($r['started_at'])->diffInMinutes(now()) < 10;
                if ($age < self::DUE_AFTER_SECONDS || $running) {
                    continue;
                }
                if (! Cache::add("course_autopilot_spawn:{$source->key()}:{$inst}", 1, self::DUE_AFTER_SECONDS)) {
                    continue;
                }
                $this->spawn($inst, $source->key());
                $started[] = "{$source->key()}/{$inst}";
            }
        }

        return $started;
    }

    private function spawn(int $inst, string $sourceKey): void
    {
        if ($this->spawner !== null) {
            ($this->spawner)($inst, $sourceKey);

            return;
        }
        $php = PHP_BINDIR . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
        if (! is_file($php)) {
            return;   // no command-line PHP to start: the scheduler (if any) is the only clock
        }
        $cmd = escapeshellarg($php) . ' ' . escapeshellarg(base_path('artisan')) . ' ai:competency-course-autopilot --institute=' . $inst . ' --source=' . escapeshellarg($sourceKey);
        if (PHP_OS_FAMILY === 'Windows') {
            pclose(popen('start /B "" ' . $cmd . ' > NUL 2>&1', 'r'));
        } else {
            exec($cmd . ' > /dev/null 2>&1 &');
        }
    }
}
