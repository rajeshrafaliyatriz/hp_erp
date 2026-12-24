<?php

namespace App\Domain\Crm\Support;

use App\Domain\MasterSetup\TenantClock;
use App\Services\TaskManagement\TaskSla;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Carbon;
use UnexpectedValueException;

/**
 * How ONE organisation counts the response time of a support ticket: round the clock (as it always has been) or in WORKING hours only (owner's answer D17, 22 Dec 2026; Master Setup > Task
 * priorities and deadlines, the setting `tickets_working_hours`, which is off until the organisation turns it on).
 *
 * `TicketSlaCalculator::policiesFor` makes one of these for the organisation and hands it to every policy row it returns, so the Tickets list (up to 100 tickets), the detail and the escalation
 * sweep share it: the organisation's choice is read from Master Setup ONCE, by the first ticket that asks. The weekly offs and half days are read once; the holidays are read in stretches of
 * 90 days that start on the day a ticket was made, and a stretch is used again by every ticket that falls inside it. A page read oldest first reads about one stretch; one read newest first
 * (the Tickets list's own order) reads one small stretch for each older day it meets, never one for each ticket. With the switch off none of it is read at all.
 *
 * THE RULE when it counts working hours (the clock of tasks, `TaskSla::addWorkingMinutes`): the ticket's response time is worked off only inside the organisation's working day, between its
 * opening and closing time, in the ORGANISATION's own timezone (`TenantClock`). A ticket made before opening counts from opening, one made after closing from the next working window, a day the
 * calendar calls off (a weekly off, a holiday) has none, a half day works the first half of the day, and a response that is used up exactly at closing is due AT closing. A response time of
 * 0.5 hours is 30 working minutes and one of 2.5 hours is 150. A ticket has no department when it is made, so the calendar is the organisation's own with NO department (as for a person with
 * none): every holiday of the organisation is skipped, even one that is written for one department only.
 *
 * The answer is returned in the same clock the ticket's `created_at` is read in (the application's, UTC), so it has the same representation the round-the-clock answer always had. When the
 * organisation's calendar has no working time at all in the next 2000 days, working time cannot be counted and the ticket is timed round the clock, as before: this class never makes the
 * Tickets screens or the sweep fail because of a calendar.
 */
final class TicketSlaClock
{
    /** @var array{working_hours: bool, work_start: string, work_end: string}|null */
    private ?array $choice;

    private ?Closure $weightOf;

    private ?string $zone = null;

    /** @param  Closure(string): float|null  $weightOf */
    private function __construct(private readonly int $tenant, ?array $choice, ?Closure $weightOf, private readonly ?TaskSla $sla)
    {
        $this->choice = $choice;
        $this->weightOf = $weightOf;
    }

    /** The clock of an organisation as it is saved NOW: its choice is read from Master Setup by the first ticket that asks, and then kept. */
    public static function forOrganisation(int $tenant, ?TaskSla $sla = null): self
    {
        return new self($tenant, null, null, $sla);
    }

    /**
     * A clock whose choice is GIVEN and not read: the preview of Master Setup (the rule being edited on the screen, not the saved one) and the tests. `$weightOf` is the calendar
     * (`TaskSla::calendar`), or null for an organisation whose every day works.
     *
     * @param  Closure(string): float|null  $weightOf
     */
    public static function given(int $tenant, bool $workingHours, string $start, string $end, ?Closure $weightOf = null): self
    {
        return new self($tenant, ['working_hours' => $workingHours, 'work_start' => $start, 'work_end' => $end], $weightOf ?? static fn (string $day): float => 1.0, null);
    }

    /** True when the organisation counts the response time of a ticket in working hours only. */
    public function working(): bool
    {
        return $this->choice()['working_hours'];
    }

    /**
     * When a ticket made at `$created` is due, `$hours` of response time later, counted in working hours; or null when this organisation counts round the clock (or cannot count working time:
     * see the class), in which case the caller adds the hours to the clock as it always did. `$created` is not changed.
     */
    public function dueAt(CarbonInterface $created, float $hours): ?Carbon
    {
        $choice = $this->choice();
        if (! $choice['working_hours'] || round($hours * 3600) < 1) {
            return null;
        }

        try {
            $due = TaskSla::addWorkingMinutes(
                CarbonImmutable::instance($created)->setTimezone($this->zone()),
                $hours * 60,
                $choice['work_start'],
                $choice['work_end'],
                $this->calendar(),
            );
        } catch (UnexpectedValueException) {
            return null;   // no working time at all in the next 2000 days
        }

        return Carbon::instance($due)->setTimezone($created->getTimezone());
    }

    /** @return array{working_hours: bool, work_start: string, work_end: string} */
    private function choice(): array
    {
        return $this->choice ??= $this->sla()->ticketClockFor($this->tenant, TenantClock::today($this->tenant));
    }

    /** @return Closure(string): float */
    private function calendar(): Closure
    {
        return $this->weightOf ??= $this->sla()->calendar($this->tenant, null);
    }

    private function zone(): string
    {
        return $this->zone ??= TenantClock::timezone($this->tenant);
    }

    private function sla(): TaskSla
    {
        return $this->sla ?? app(TaskSla::class);
    }
}
