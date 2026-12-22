<?php

namespace App\Domain\Automation\Engine;

use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use App\Domain\Automation\Time\ScheduleCalculator;
use App\Domain\Automation\Time\ScheduleRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns "this schedule's next time has come" into runs, once, honestly, and moves the schedule on.
 *
 * ── THE LOOP IS NOT "IS IT DUE THIS MINUTE?" ────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Laravel's own scheduler asks every minute whether the current wall-clock minute matches a cron text, and keeps no memory: a minute it misses is gone, a
 * wall-clock minute that happens twice (clocks going back) runs twice, one that does not exist (clocks going forward) never runs. Here every schedule carries
 * `next_fire_at`, an instant in UTC computed from its rule and zone by ScheduleCalculator; the question is only "has that instant passed?". A stopped clock leaves
 * the instant in the past and the next tick finds it and decides what to do about the lateness: that decision is the schedule's `misfire` policy, not luck.
 *
 * ── LATENESS (CONTRACT.md section 5) ────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A slot at most 5 minutes late is ON TIME and fires under every policy. A LATE slot is handled by the policy:
 *   fire_once  (default)  fire ONE run for the most recent due slot if it is at most `misfire_grace_min` late, else record ONE `missed` run; earlier slots are missed
 *   skip                  record `missed`, never fire late
 *   catch_up              fire the missed slots oldest first, at most 5 a tick and 24 in all; older ones are recorded `missed`
 * The overlap policy then decides whether a slot that is due while the previous run is still going fires (`allow`), waits behind it (`queue_one`) or is recorded
 * `skipped` (`skip`, the default).
 *
 * ── CRASH-SAFE ORDER ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Runs are inserted first (their dedupe key `s:<slot>` makes a repeat harmless), and the schedule is advanced second with a compare-and-set on the OLD next_fire_at.
 * A crash between the two is mended by the next tick: the inserts are refused as duplicates and the advance happens. Nothing is lost and nothing doubles.
 */
final class ScheduleMaterializer
{
    /** A slot this many seconds late or less is on time. */
    private const ON_TIME_SECONDS = 300;

    public function __construct(
        private readonly RunFactory $runs = new RunFactory(),
        private readonly ScheduleCalculator $calculator = new ScheduleCalculator(),
    ) {
    }

    /** @return array{due: int, fired: int, missed: int, skipped: int} */
    public function run(CarbonImmutable $now, int $limit, ?int $tenant = null): array
    {
        $stats = ['due' => 0, 'fired' => 0, 'missed' => 0, 'skipped' => 0];

        $due = DB::table(Tables::SCHEDULE)->where('active', 1)->where('next_fire_at', '<=', Utc::str($now))
            ->when($tenant, fn ($q) => $q->where('sub_institute_id', $tenant))->orderBy('next_fire_at')->limit(max(1, $limit))->get();

        foreach ($due as $schedule) {
            $stats['due']++;
            try {
                $this->one($schedule, $now, $stats);
            } catch (Throwable $e) {
                // One broken schedule must never stop the others. It stays due and is looked at again next tick; the error is logged.
                report($e);
            }
        }

        return $stats;
    }

    /** @param  array{due: int, fired: int, missed: int, skipped: int}  $stats */
    private function one(object $schedule, CarbonImmutable $now, array &$stats): void
    {
        $automation = DB::table(Tables::AUTOMATION)->where('id', $schedule->automation_id)->where('sub_institute_id', $schedule->sub_institute_id)->first();
        if ($automation === null || $automation->status !== Status::ACTIVE || $automation->deleted_at !== null || empty($automation->current_version_id)) {
            DB::table(Tables::SCHEDULE)->where('id', $schedule->id)->update(['active' => 0, 'updated_at' => Utc::str($now)]);

            return;
        }

        $rule = ScheduleRule::fromArray((array) json_decode((string) $schedule->rule, true));
        $slot = Utc::parse($schedule->next_fire_at);
        $slots = $this->calculator->between($rule, $slot->subSecond(), $now, 1000);

        if ($slots === []) {
            // The stored instant no longer matches the rule (the rule was edited): move on to the first slot after now and say nothing.
            $this->advance($schedule, $this->calculator->next($rule, $now), null, 0);

            return;
        }

        $count = count($slots);
        $latest = $slots[$count - 1];
        $lateSeconds = $now->getTimestamp() - $latest->getTimestamp();
        $policy = (string) $schedule->misfire_policy;
        $graceSeconds = (int) $schedule->misfire_grace_min * 60;

        $toFire = [];
        $missed = [];   // the slots that will be recorded as missed (one record for the most recent)
        $manyStopsAt = null;

        if ($count >= 1000) {
            // A backlog this size means the clock was off for weeks. between() stopped at its limit, so `$latest` is not the true latest slot and nothing here can be
            // judged on time or in grace: record it as missed and carry on from the first slot after now.
            $missed = $slots;
        } elseif ($lateSeconds <= self::ON_TIME_SECONDS) {
            $toFire = [$latest];
            $missed = array_slice($slots, 0, $count - 1);
        } elseif ($policy === 'catch_up') {
            $cap = (int) config('automation.schedule.catch_up_max_slots', 24);
            $perTick = (int) config('automation.schedule.catch_up_max_per_tick', 5);
            if ($count > $cap) {
                // Only the most recent window is worth catching up; the older slots are recorded as missed.
                $missed = array_slice($slots, 0, $count - $cap);
                $slots = array_slice($slots, -$cap);
            }
            $toFire = array_slice($slots, 0, $perTick);
            $rest = array_slice($slots, $perTick);
            $manyStopsAt = $rest[0] ?? null;
        } elseif ($policy === 'fire_once' && $lateSeconds <= $graceSeconds) {
            $toFire = [$latest];
            $missed = array_slice($slots, 0, $count - 1);
        } else {
            $missed = $slots;
        }

        $fired = 0;
        $lastProcessed = null;
        foreach ($toFire as $fireSlot) {
            $lastProcessed = $fireSlot;
            $fired += $this->fire($automation, $schedule, $fireSlot, $stats);
        }
        if ($missed !== []) {
            $this->recordMissed($automation, $schedule, $missed, $count >= 1000 ? null : $count);
            $stats['missed']++;
            $lastProcessed ??= $missed[count($missed) - 1];
        }

        $nextFire = $manyStopsAt ?? $this->calculator->next($rule, $now);
        $this->advance($schedule, $nextFire, $lastProcessed, $fired);
    }

    /** @return int 1 when a run was created for the slot, else 0 */
    private function fire(object $automation, object $schedule, CarbonImmutable $slot, array &$stats): int
    {
        $key = 's:' . $slot->format('YmdHis');
        $subject = $automation->scope_type === Status::SCOPE_PERSONAL ? (int) $automation->owner_user_id : null;
        $attrs = ['trigger_kind' => Status::TRIGGER_SCHEDULE, 'scheduled_for' => $slot, 'subject_user_id' => $subject, 'facts' => ['scheduled_for' => Utc::str($slot)]];

        $overlap = (string) $schedule->overlap_policy;
        $open = DB::table(Tables::RUN)->where('sub_institute_id', $automation->sub_institute_id)->where('automation_id', $automation->id)->whereIn('status', Status::RUN_OPEN);
        if ($overlap === 'skip' && (clone $open)->exists()) {
            $attrs += ['status' => Status::RUN_SKIPPED, 'reason' => 'The previous run was still going.'];
            $stats['skipped']++;
        } elseif ($overlap === 'queue_one' && (clone $open)->where('status', Status::RUN_QUEUED)->exists()) {
            $attrs += ['status' => Status::RUN_SKIPPED, 'reason' => 'One run was already waiting behind the previous one.'];
            $stats['skipped']++;
        }

        $made = $this->runs->create($automation, (int) $automation->current_version_id, $key, $attrs);
        if ($made['created'] && ! isset($attrs['status'])) {
            $stats['fired']++;
        }

        return $made['created'] ? 1 : 0;
    }

    /**
     * One `missed` record for the most recent missed slot, naming how many were missed and when. Written under the slot's own dedupe key, so if that slot WAS fired
     * (a repeat tick after a crash) the existing run wins and nothing is added.
     *
     * @param  list<CarbonImmutable>  $slots
     */
    private function recordMissed(object $automation, object $schedule, array $slots, ?int $knownCount): void
    {
        $latest = $slots[count($slots) - 1];
        $first = $slots[0];
        $n = count($slots);
        $zone = (string) $schedule->timezone;
        $label = fn (CarbonImmutable $t) => $t->setTimezone($zone)->format('D j M Y, g:i A') . ' (' . $zone . ')';
        $reason = $n === 1
            ? 'The clock was not running at ' . $label($latest) . ', so this run did not start.'
            : 'The clock was not running from ' . $label($first) . ' to ' . $label($latest) . ': ' . ($knownCount === null ? 'many' : $n) . ' runs were missed.';

        $this->runs->create($automation, (int) $automation->current_version_id, 's:' . $latest->format('YmdHis'), [
            'trigger_kind' => Status::TRIGGER_SCHEDULE, 'scheduled_for' => $latest, 'status' => Status::RUN_MISSED, 'reason' => $reason,
        ]);
    }

    /** Move the schedule on with a compare-and-set on the OLD next_fire_at, so two ticks cannot both advance it. */
    private function advance(object $schedule, ?CarbonImmutable $next, ?CarbonImmutable $lastProcessed, int $fired): void
    {
        $update = [
            'next_fire_at' => $next === null ? null : Utc::str($next),
            'fired_count' => DB::raw('fired_count + ' . max(0, $fired)),
            'updated_at' => Utc::str(Utc::now()),
        ];
        if ($lastProcessed !== null && $fired > 0) {
            $update['last_fire_at'] = Utc::str($lastProcessed);
        }
        if ($next === null) {
            $update['active'] = 0;      // a `once` schedule, or one whose rule has run out: finished, off the due index
            $update['end_at'] = Utc::str(Utc::now());
        }

        DB::table(Tables::SCHEDULE)->where('id', $schedule->id)->where('next_fire_at', $schedule->next_fire_at)->update($update);
    }
}
