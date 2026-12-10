<?php

namespace App\Services\Lms;

use App\Console\Commands\ReactEvents;
use App\Services\Platform\SchedulerGuards;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Two lines for the LMS Governance "System health" card: is the scheduler's clock running on THIS database, and are recorded events being reacted to?
 *
 * Why it exists (D9, 9 Dec 2026): on the live database the scheduler's own ledger held 2 rows in its whole life (both from a laptop) and the last
 * event reaction was 19 Oct, while certificates by event, achievements, auto-assignment and notices all depend on that clock. Nobody could see it.
 * These two checks make a stopped clock visible to an administrator on the screen they already open.
 *
 * Read-only. A check that cannot be answered says `unknown`; it never throws and never blocks the other checks.
 *
 * Status words are the card's own: healthy | warning | error | unknown.
 *   scheduler       healthy: a ledger row in the last 15 minutes; warning: in the last 24 hours; error: older, or none ever.
 *   event_reactions healthy: nothing waiting, or a reaction in the last 30 minutes; warning: events waiting and the last reaction was within 24 hours;
 *                   error: events waiting and no reaction for more than a day, or never.
 */
class PipelineHealth
{
    /** Reactors asked how many events are waiting; a test can replace the list. @var array<int, class-string> */
    public static ?array $reactors = null;

    /** @return array<int, array{key:string,label:string,status:string,detail:string}> */
    public static function checks(): array
    {
        return [self::scheduler(), self::eventReactions()];
    }

    public static function scheduler(): array
    {
        $check = ['key' => 'scheduler', 'label' => 'Scheduled jobs (clock)', 'status' => 'unknown', 'detail' => 'Could not be read'];

        try {
            $present = SchedulerGuards::tableExists('g2g_platform_task_runs');
            if ($present !== true) {
                return ['status' => 'unknown', 'detail' => $present === false ? 'The run ledger table does not exist on this database' : 'Could not be read'] + $check;
            }

            $last = DB::table('g2g_platform_task_runs')->orderByDesc('started_at')->first(['task_key', 'started_at', 'host']);
            if (!$last) {
                return ['status' => 'error', 'detail' => 'No scheduled run has ever been recorded on this database: the clock (php artisan schedule:run every minute) is not running for it'] + $check;
            }

            $at = Carbon::parse($last->started_at);
            $minutes = (int) $at->diffInMinutes(now(), true);
            $status = $minutes <= 15 ? 'healthy' : ($minutes <= 1440 ? 'warning' : 'error');

            return ['status' => $status, 'detail' => 'Last run ' . self::ago($minutes) . ' ago (' . $last->task_key . ($last->host ? ' on ' . $last->host : '') . ')'] + $check;
        } catch (Throwable) {
            return $check;
        }
    }

    public static function eventReactions(): array
    {
        $check = ['key' => 'event_reactions', 'label' => 'Event reactions (certificates, achievements, assignments, notices)', 'status' => 'unknown', 'detail' => 'Could not be read'];

        try {
            if (SchedulerGuards::tableExists('g2g_event_delivery') !== true) {
                return $check;
            }

            $waiting = 0;
            foreach (self::$reactors ?? ReactEvents::REACTORS as $class) {
                try {
                    $waiting += (int) app($class)->pendingCount();
                } catch (Throwable) {
                    // one reactor that cannot count must not hide the others
                }
            }

            $lastRaw = DB::table('g2g_event_delivery')->max('completed_at');
            $minutes = $lastRaw ? (int) Carbon::parse($lastRaw)->diffInMinutes(now(), true) : null;
            $lastText = $minutes === null ? 'never' : self::ago($minutes) . ' ago';

            if ($waiting === 0) {
                $status = 'healthy';
            } elseif ($minutes !== null && $minutes <= 30) {
                $status = 'healthy';
            } elseif ($minutes !== null && $minutes <= 1440) {
                $status = 'warning';
            } else {
                $status = 'error';
            }

            return ['status' => $status, 'detail' => "{$waiting} event(s) waiting; last reaction {$lastText}"] + $check;
        } catch (Throwable) {
            return $check;
        }
    }

    private static function ago(int $minutes): string
    {
        if ($minutes < 90) {
            return $minutes . ' min';
        }
        if ($minutes < 2880) {
            return round($minutes / 60) . ' h';
        }

        return round($minutes / 1440) . ' days';
    }
}
