<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Services\Talent\InterviewBrief;
use App\Services\Talent\InterviewClock;
use App\Services\Talent\InterviewFeedbackState;
use App\Services\Talent\InterviewGuestLinks;
use App\Services\Talent\InterviewPolicy;
use App\Services\Talent\InterviewReminders;
use App\Services\Talent\InterviewScorecardService;
use Carbon\CarbonImmutable;

/**
 * Talent > Interview rules: how interview scorecards are asked for, read and changed, and when an outside guest's access ends.
 *
 * Talent interviewer programme, wave 4, slice S8a (28 Dec 2026): the rules that lived in `config/talent_interviews.php` for the whole installation become each organisation's own. Not an area with
 * an on / off (`liveState` stays null) and not per department: a saved version applies from its effective day to the whole organisation, and before any version the installation's values apply
 * exactly as they always did (`InterviewPolicy`: the config file's values, which are the built-in defaults unless an operator changed them). A host that has not made the policy table yet gives the
 * same answer.
 *
 * Ten settings, each with the code that obeys it (named in `settings()`; until those exist the area is invisible). Every one is read through `InterviewPolicy`, the ONE reader of the programme's
 * rules, which the preview below also uses, so what the screen shows is what the programme does:
 *   - `scorecard_visibility`: whether a person on the panel reads the others' scorecards after their own is in, never, or always (`InterviewBrief::others`, the blind rule, for the employee's brief
 *     `InterviewBrief::for`). An outside guest NEVER reads the others' whatever is chosen, and HR, administrators and recruiters always do;
 *   - `edit_window_hours`: how long the author can still change a submitted scorecard (`InterviewScorecardService::form` says when it closes, `::save` refuses after it);
 *   - `overdue_after_hours`: how long after the end of an interview a missing scorecard counts as overdue (`InterviewFeedbackState::forUser`, `::pendingByInterview`, `::participantsByInterview`, and
 *     the guest's own brief, `InterviewBrief::forParticipant`);
 *   - `first_after_minutes`, `repeat_every_hours`, `max`, `window_start`, `window_end`: when `talent:interview-sweep` reminds a person who still owes a scorecard, each reminder judged on its own
 *     organisation's rules (`InterviewReminders::state`, which `::sweepTenant` asks for every person; `::windowOpen` for the hours);
 *   - `manual_nudge_hours`: how long HR's "Remind" button leaves the same person alone (`InterviewReminders::nudge`, and `::deliver` for the key that keeps a double click from telling a person twice);
 *   - `guest_access_days`: how long an outside guest can open an interview after it ends (`InterviewGuestLinks::addGuest` and `::regenerate` when the access is made, `::extendFor` when the interview is moved).
 * `default_duration_minutes`, `legacy_grace_days` and the level of detail an interviewer sees of a test are installation-wide and are NOT settings of this area.
 */
final class InterviewRulesArea extends Area
{
    public const KEY = InterviewPolicy::AREA;

    /** The fields of a saved version, in the order a person fills them in. */
    public const FIELDS = [
        'scorecard_visibility', 'edit_window_hours', 'overdue_after_hours', 'first_after_minutes', 'repeat_every_hours', 'max', 'window_start', 'window_end', 'manual_nudge_hours', 'guest_access_days',
    ];

    /** `talent:interview-sweep` runs every 15 minutes (routes/console.php): a reminder goes at the first pass on or after the moment it is due. */
    public const SWEEP_EVERY_MINUTES = 15;

    /** How many reminders the preview lists. */
    public const EXAMPLE_REMINDERS = 3;

    /** The preview's interview: it starts at this time on the day looked at and lasts 30 minutes, so it ends at 11:00. */
    private const EXAMPLE_START = '10:30';

    private const EXAMPLE_MINUTES = 30;

    /** The plain labels of the choices of `scorecard_visibility`, in the order they are offered. */
    private const VISIBILITY_LABELS = [
        InterviewPolicy::AFTER_OWN => 'After they have submitted their own',
        InterviewPolicy::NEVER => 'Never: each person writes alone and only HR reads them all',
        InterviewPolicy::ALWAYS => 'Always',
    ];

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'talent';
    }

    public function title(): string
    {
        return 'Interview rules';
    }

    public function purpose(): string
    {
        return 'How interview scorecards are asked for, read and changed, and how long an outside guest can open an interview.';
    }

    /** The rules are not per department: the organisation has one set. */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    public function requiredClasses(): array
    {
        return [InterviewClock::class];
    }

    public function settings(): array
    {
        $policy = InterviewPolicy::class;
        $brief = InterviewBrief::class;
        $cards = InterviewScorecardService::class;
        $state = InterviewFeedbackState::class;
        $reminders = InterviewReminders::class;
        $guests = InterviewGuestLinks::class;

        // the five that decide WHEN a reminder goes, and the readers that ask: the timetable of one person, and the sweep that asks it for everybody in an organisation
        $when = [$policy . '::reminders', $reminders . '::state', $reminders . '::sweepTenant'];
        $hours = [$policy . '::reminders', $reminders . '::windowOpen', $reminders . '::state', $reminders . '::sweepTenant'];

        [$editDefault, $editMin, $editMax] = InterviewPolicy::NUMBERS['edit_window_hours'];
        [$overdueDefault, $overdueMin, $overdueMax] = InterviewPolicy::NUMBERS['overdue_after_hours'];
        [$firstDefault, $firstMin, $firstMax] = InterviewPolicy::NUMBERS['first_after_minutes'];
        [$repeatDefault, $repeatMin, $repeatMax] = InterviewPolicy::NUMBERS['repeat_every_hours'];
        [$maxDefault, $maxMin, $maxMax] = InterviewPolicy::NUMBERS['max'];
        [$nudgeDefault, $nudgeMin, $nudgeMax] = InterviewPolicy::NUMBERS['manual_nudge_hours'];
        [$guestDefault, $guestMin, $guestMax] = InterviewPolicy::NUMBERS['guest_access_days'];

        return [
            new SettingDef(
                'scorecard_visibility', 'Who can read the other interviewers\' scorecards', 'choice',
                [$policy . '::scorecardVisibility', $brief . '::others', $brief . '::for'],
                null, null, null, InterviewPolicy::AFTER_OWN,
                array_map(static fn (string $value, string $label): array => ['value' => $value, 'label' => $label], array_keys(self::VISIBILITY_LABELS), array_values(self::VISIBILITY_LABELS)),
                'The first choice is the one we recommend. HR, administrators and recruiters can always read every scorecard, and an outside guest can never read anybody else\'s.',
            ),
            new SettingDef(
                'edit_window_hours', 'Hours a submitted scorecard can still be changed', 'whole',
                [$policy . '::editWindowHours', $cards . '::form', $cards . '::save'],
                'hours', $editMin, $editMax, $editDefault, [],
                'After this the scorecard is locked, and only HR can send it back to be changed.',
            ),
            new SettingDef(
                'overdue_after_hours', 'Hours after an interview before a missing scorecard is overdue', 'whole',
                [$policy . '::overdueAfterHours', $state . '::forUser', $state . '::pendingByInterview', $state . '::participantsByInterview', $brief . '::forParticipant'],
                'hours', $overdueMin, $overdueMax, $overdueDefault, [],
                'Overdue scorecards are marked on the interviewer\'s list and on the HR screens.',
            ),
            new SettingDef(
                'first_after_minutes', 'Send the first reminder this long after the interview ends', 'whole', $when,
                'minutes', $firstMin, $firstMax, $firstDefault, [],
                'Use 0 to remind as soon as the interview ends.',
            ),
            new SettingDef(
                'repeat_every_hours', 'Then remind again every', 'whole', $when,
                'hours', $repeatMin, $repeatMax, $repeatDefault, [],
                'A person who has submitted, said they did not attend or been excused is not reminded again.',
            ),
            new SettingDef(
                'max', 'Most reminders for one scorecard', 'whole', $when,
                'reminders', $maxMin, $maxMax, $maxDefault, [],
                'Use 0 to send none. HR can still remind a person by hand.',
            ),
            new SettingDef(
                'window_start', 'Send reminders from', 'time', $hours,
                null, null, null, InterviewPolicy::DEFAULT_WINDOW_START, [],
                'A reminder that falls due outside these hours waits for the next morning. The hours follow the organisation\'s own clock.',
            ),
            new SettingDef(
                'window_end', 'Send reminders until', 'time', $hours,
                null, null, null, InterviewPolicy::DEFAULT_WINDOW_END, [],
                'If both times are the same, reminders can go at any hour. The hours may go past midnight.',
            ),
            new SettingDef(
                'manual_nudge_hours', 'Hours before HR can remind the same person again', 'whole',
                [$policy . '::reminders', $reminders . '::nudge', $reminders . '::deliver'],
                'hours', $nudgeMin, $nudgeMax, $nudgeDefault, [],
                'This is for the Remind button on the HR screens. It does not depend on the reminder hours or the most reminders.',
            ),
            new SettingDef(
                'guest_access_days', 'Days an outside guest can open an interview after it ends', 'whole',
                [$policy . '::guestAccessDays', $guests . '::addGuest', $guests . '::regenerate', $guests . '::extendFor'],
                'days', $guestMin, $guestMax, $guestDefault, [],
                'HR can switch a guest\'s access off at any time. If the interview is moved, the access is lengthened and never shortened.',
            ),
        ];
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Every field of FIELDS, each filled in, and nothing else (the answer is exactly what is stored): `scorecard_visibility` one of `after_own`, `never`, `always`; the whole numbers within the
     * bounds `InterviewPolicy::NUMBERS` gives; the two reminder times on the 24-hour clock (stored as `HH:MM`; the same time twice means any hour). A box that is empty or missing is a mistake,
     * not a default. Every mistake is named next to its own box.
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), self::FIELDS) as $extra) {
            $errors[(string) $extra] = 'This is not a setting of the interview rules.';
        }

        $clean = [];

        $visibility = InterviewPolicy::visibility($payload['scorecard_visibility'] ?? null);
        if ($visibility === null) {
            $errors['scorecard_visibility'] = 'Choose who can read the other interviewers\' scorecards: after they have submitted their own, never, or always.';
        } else {
            $clean['scorecard_visibility'] = $visibility;
        }

        foreach (self::FIELDS as $field) {
            if ($field === 'scorecard_visibility') {
                continue;
            }

            if ($field === 'window_start' || $field === 'window_end') {
                $time = InterviewPolicy::typedClock($payload[$field] ?? null);
                if ($time === null) {
                    $errors[$field] = $field === 'window_start' ? 'Enter the time reminders may start, on the 24-hour clock, like 08:00.' : 'Enter the time reminders stop, on the 24-hour clock, like 20:00.';
                } else {
                    $clean[$field] = $time;
                }

                continue;
            }

            [, $min, $max] = InterviewPolicy::NUMBERS[$field];
            $number = InterviewPolicy::wholeNumber($field, $payload[$field] ?? null);
            if ($number === null) {
                $errors[$field] = match ($field) {
                    'first_after_minutes' => 'Enter the number of minutes, a whole number from ' . $min . ' to ' . $max . '.',
                    'max' => 'Enter how many reminders at most, a whole number from ' . $min . ' to ' . $max . '.',
                    'guest_access_days' => 'Enter the number of days, a whole number from ' . $min . ' to ' . $max . '.',
                    default => 'Enter the number of hours, a whole number from ' . $min . ' to ' . $max . '.',
                };
            } else {
                $clean[$field] = $number;
            }
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return array_replace(array_fill_keys(self::FIELDS, null), $clean);
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        $rules = $this->rulesOf($tenant, $payload);

        $visibility = match ($rules['scorecard_visibility']) {
            InterviewPolicy::NEVER => 'Interviewers never read the other interviewers\' scorecards. Only HR reads them all.',
            InterviewPolicy::ALWAYS => 'Interviewers can read the other interviewers\' scorecards at any time.',
            default => 'Interviewers can read the other interviewers\' scorecards once they have submitted their own.',
        };
        $amend = 'A submitted scorecard can be changed for ' . self::hours($rules['edit_window_hours']) . ', then it is locked.';
        $overdue = 'A missing scorecard is overdue ' . self::hours($rules['overdue_after_hours']) . ' after the interview ends.';

        $first = $rules['first_after_minutes'] === 0 ? 'when the interview ends' : self::span($rules['first_after_minutes']) . ' after the interview ends';
        $hoursOfDay = $rules['window_start'] === $rules['window_end'] ? 'at any hour' : 'between ' . self::say($rules['window_start']) . ' and ' . self::say($rules['window_end']);
        $remind = match (true) {
            $rules['max'] === 0 => 'No reminders are sent by the system. HR can still remind a person by hand.',
            $rules['max'] === 1 => 'One reminder is sent, ' . $first . ', ' . $hoursOfDay . '.',
            default => 'The first reminder is sent ' . $first . ', then every ' . self::hours($rules['repeat_every_hours']) . ', at most ' . $rules['max'] . ' reminders, ' . $hoursOfDay . '.',
        };
        $nudge = 'HR can remind the same person by hand at most once in ' . self::hours($rules['manual_nudge_hours']) . '.';
        $guests = 'An outside guest can open an interview for ' . self::days($rules['guest_access_days']) . ' after it ends.';

        return [
            ['key' => 'visibility', 'label' => 'Other scorecards', 'sentence' => $visibility, 'short' => $visibility],
            ['key' => 'amend', 'label' => 'Changing a scorecard', 'sentence' => $amend, 'short' => $amend],
            ['key' => 'overdue', 'label' => 'Overdue', 'sentence' => $overdue, 'short' => $overdue],
            ['key' => 'reminders', 'label' => 'Reminders', 'sentence' => $remind, 'short' => $remind],
            ['key' => 'nudge', 'label' => 'Reminding by hand', 'sentence' => $nudge, 'short' => $nudge],
            ['key' => 'guests', 'label' => 'Guest access', 'sentence' => $guests, 'short' => $guests],
        ];
    }

    /**
     * What these rules do, worked out by the SAME functions the programme uses: `InterviewPolicy` answers for the numbers (it is asked as if the payload were saved: `using`), and the reminder
     * timetable is `InterviewReminders::state`, the function `talent:interview-sweep` asks for every person, run forward from the end of the interview through the passes of the sweep (every 15
     * minutes) until the reminders the preview lists are due. The rules are the organisation's, not a person's: nobody is named, `typical` is always true and `person` null (the screen sends today
     * as `as_of`).
     *
     * `examples` are about one interview that ends at 11:00 on the organisation's clock on `as_of`: when a scorecard handed in at 11:30 stops being changeable (`amend`), from when a missing one is
     * overdue (`overdue`), when the first reminders go (`reminders`; none when the most is 0), and until when an outside guest can open it (`guests`). Each has `key`, `at` (`Y-m-d H:i`, the
     * organisation's own clock; null for `reminders`, which lists `at` in `times`) and `sentence`, written whole: the screen shows it as it is.
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id` (ignored), `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);

        $examples = app(InterviewPolicy::class)->using($tenant, $payload, function () use ($tenant, $asOf): array {
            $schedule = ['interview_date' => $asOf . ' 00:00:00', 'time' => self::EXAMPLE_START, 'duration' => self::EXAMPLE_MINUTES];
            $window = InterviewClock::window($schedule, $tenant);

            if ($window === null) {
                return [];
            }

            $end = $window['end'];
            $handedIn = $end->addMinutes(30);
            $changeUntil = $handedIn->addHours(InterviewPolicy::editWindowHours($tenant));
            $overdueFrom = $end->addHours(InterviewPolicy::overdueAfterHours($tenant));
            $guestUntil = $end->addDays(InterviewPolicy::guestAccessDays($tenant));
            $times = $this->reminderTimes($tenant, $schedule, $end);

            $reminders = $times === []
                ? 'No reminder is sent for this interview.'
                : 'Reminders are sent on ' . self::list(array_map(static fn (CarbonImmutable $time): string => self::moment($time), $times)) . ($this->moreAfter($tenant) ? ', and so on' : '') . '.';

            return [
                ['key' => 'amend', 'at' => $changeUntil->format('Y-m-d H:i'), 'sentence' => 'A scorecard handed in on ' . self::moment($handedIn) . ' can be changed until ' . self::moment($changeUntil) . '.'],
                ['key' => 'overdue', 'at' => $overdueFrom->format('Y-m-d H:i'), 'sentence' => 'If the interview ends on ' . self::moment($end) . ', a missing scorecard is overdue from ' . self::moment($overdueFrom) . '.'],
                ['key' => 'reminders', 'at' => null, 'times' => array_map(static fn (CarbonImmutable $time): string => $time->format('Y-m-d H:i'), $times), 'sentence' => $reminders],
                ['key' => 'guests', 'at' => $guestUntil->format('Y-m-d H:i'), 'sentence' => 'An outside guest can open this interview until ' . self::moment($guestUntil) . '.'],
            ];
        });

        return [
            'as_of' => $asOf,
            'typical' => true,
            'person' => null,
            'rules' => $this->rulesOf($tenant, $payload),
            'examples' => $examples,
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Nothing to pick: the rules are the organisation's own. Every list is empty so the screen's one `AreaPickers` shape holds for every area. */
    public function pickers(int $tenant): array
    {
        return ['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false];
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What the programme would do with a payload: every setting as `InterviewPolicy` reads it when this payload is the organisation's saved rules. A box the payload does not hold is the
     * installation's value, one that cannot be read the built-in default, so a sentence or a preview can always be made and can never say anything the programme would not do.
     *
     * @param  array<string, mixed>  $payload
     * @return array{scorecard_visibility: string, edit_window_hours: int, overdue_after_hours: int, first_after_minutes: int, repeat_every_hours: int, max: int, window_start: string, window_end: string, manual_nudge_hours: int, guest_access_days: int}
     */
    private function rulesOf(int $tenant, array $payload): array
    {
        return app(InterviewPolicy::class)->using($tenant, $payload, static fn (): array => [
            'scorecard_visibility' => InterviewPolicy::scorecardVisibility($tenant),
            'edit_window_hours' => InterviewPolicy::editWindowHours($tenant),
            'overdue_after_hours' => InterviewPolicy::overdueAfterHours($tenant),
            ...InterviewPolicy::reminders($tenant),
            'guest_access_days' => InterviewPolicy::guestAccessDays($tenant),
        ]);
    }

    /**
     * The moments the first reminders go for one interview, by running `InterviewReminders::state` (the function the sweep asks) through the passes of the sweep: at each pass a person who is due
     * is reminded and their counters move as the sweep moves them. Stops at the number the preview lists, at the most reminders, or after a bounded number of passes.
     *
     * @param  array<string, mixed>  $schedule
     * @return list<CarbonImmutable>
     */
    private function reminderTimes(int $tenant, array $schedule, CarbonImmutable $end): array
    {
        $person = (object) ['reminders_sent' => 0, 'last_reminded_at' => null];
        $times = [];
        $at = $end;
        // every moment is kept on the organisation's own clock: the reader hands back a later moment in UTC once it has counted from the time the last reminder was stored
        $zone = $end->getTimezone();

        for ($pass = 0; $pass < 1500 && count($times) < self::EXAMPLE_REMINDERS; $pass++) {
            $state = InterviewReminders::state($person, $schedule, $tenant, $at);

            if ($state['due']) {
                $times[] = $at->setTimezone($zone);
                $person->reminders_sent++;
                $person->last_reminded_at = $at->setTimezone('UTC')->format('Y-m-d H:i:s');
                $at = $at->addMinutes(self::SWEEP_EVERY_MINUTES);

                continue;
            }

            if ($state['why'] === InterviewReminders::WHY_CAP || $state['why'] === InterviewReminders::WHY_NO_END) {
                break;
            }

            // not yet due: the first pass of the sweep on or after the moment it is due; outside the reminder hours: the next pass
            $due = $state['due_at'];
            $at = $state['why'] === InterviewReminders::WHY_NOT_YET && $due !== null && $due->greaterThan($at) ? self::nextPass($due, $zone) : $at->addMinutes(self::SWEEP_EVERY_MINUTES);
        }

        return $times;
    }

    /** Does the organisation's rule allow more reminders than the preview lists? */
    private function moreAfter(int $tenant): bool
    {
        return InterviewPolicy::reminders($tenant)['max'] > self::EXAMPLE_REMINDERS;
    }

    /** The first pass of the sweep (every 15 minutes, on the quarter hour) on or after a moment, on the given clock. */
    private static function nextPass(CarbonImmutable $moment, \DateTimeZone $zone): CarbonImmutable
    {
        $step = self::SWEEP_EVERY_MINUTES * 60;

        return CarbonImmutable::createFromTimestamp((int) (ceil($moment->getTimestamp() / $step) * $step), $zone);
    }

    /** "Wed 10 Mar at 11:30 AM". */
    private static function moment(CarbonImmutable $time): string
    {
        return $time->format('D j M') . ' at ' . self::say($time->format('H:i'));
    }

    /** "9:00 PM", from "21:00". */
    private static function say(string $time): string
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return (($hour % 12) ?: 12) . ':' . sprintf('%02d', $minute) . ' ' . ($hour < 12 ? 'AM' : 'PM');
    }

    /** "1 hour", "24 hours". */
    private static function hours(int $n): string
    {
        return $n . ($n === 1 ? ' hour' : ' hours');
    }

    private static function days(int $n): string
    {
        return $n . ($n === 1 ? ' day' : ' days');
    }

    /** "30 minutes", or whole hours as hours ("2 hours"). */
    private static function span(int $minutes): string
    {
        return $minutes >= 60 && $minutes % 60 === 0 ? self::hours(intdiv($minutes, 60)) : $minutes . ($minutes === 1 ? ' minute' : ' minutes');
    }

    /** "a", "a and b", "a, b and c". @param list<string> $words */
    private static function list(array $words): string
    {
        $last = array_pop($words);

        return $words === [] ? (string) $last : implode(', ', $words) . ' and ' . $last;
    }

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
