<?php

namespace App\Services\TaskManagement;

use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Services\Leave\LeaveDayCounter;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;
use UnexpectedValueException;

/**
 * THE READER of Master Setup > Task priorities and deadlines (`task.priority_sla`): how fast each priority is meant to be done, counted in WORKING hours.
 *
 * Everything that obeys the area asks HERE, so the screen's preview and the task screens can never disagree:
 *   - `policyFor`        the working hours and the hours of each level that apply to a person on a day, and which level of the organisation they came from (one lookup through the Master Setup `Resolver`);
 *   - `hoursFor`         the hours of ONE priority: a system level from the policy, a custom priority from its own row, anything else none;
 *   - `deadline`         the moment a task made at `$from` is due, `$hours` of working time later (the working-hours walk below, over the organisation's real calendar);
 *   - `applyDefault`     what `LegacyTaskController::store` and `MyTasksController::quickAdd` call: fills a due date and a time in for a task whose maker typed none;
 *   - `ticketClockFor`   whether the organisation times the response of a SUPPORT TICKET in these working hours (the setting `tickets_working_hours`, off until it is turned on), for `TicketSlaClock`.
 *   - `labelsFor`, `labelFor`, `keyForWord`, `labelSql`   THE WORDS (the owner's answers D17 and D34, 22 and 23 Dec 2026): the number and the order of the four levels are fixed, the organisation may call
 *     each one something else ("Urgent" can be "P1"), and the new word shows EVERYWHERE the product prints one. The stored word stays the KEY (`task.task_type` holds "Urgent", never "P1": nothing is
 *     migrated and a label can never be written there); the organisation's word is a LABEL saved in the same Master Setup payload (`levels.<key>.label`), exactly as the Hiring stages are.
 * `addWorkingHours` and `addWorkingMinutes` are the PURE core of `deadline` (no database: the calendar is a function handed in; the second counts minutes, which a response time of half an hour
 * needs), and the tests work their dates out by hand.
 *
 * THE CLOCK. A day has a weight (`hrms_weekdays`: 1 full, 0.5 half, 0 off; a holiday of the person's department is 0), read through `LeaveDayCounter::chargedWeights` so the weekly offs and the
 * holidays are read exactly as leave reads them. The window of a day starts at the opening time and lasts the working day x the weight: a half day works the FIRST half of the day (09:00 to 13:30 for
 * 09:00 to 18:00). A task made before opening counts from opening, one made after closing (or after a half day's window) from the next window, and one that is finished exactly at closing is
 * due AT closing, not at the next opening. Minutes are whole: a half of an odd number of minutes is rounded down.
 *
 * Until an organisation saves a version, the answer is the DEFAULTS: working hours 09:00 to 18:00 and NO hours for any level, so no due date is ever filled in (exactly how tasks were made
 * before this area existed). A host that has not made the policy table yet gives the same answer (a missing table is recognised, any other database error is not hidden), and a host with no
 * `hrms_weekdays` / `hrms_holidays` table counts every day as a working day.
 */
final class TaskSla
{
    public const AREA = 'task.priority_sla';

    /** The four levels, in the one order they are written, shown and listed: Urgent first. A level's name is its key with a capital (`urgent` is the priority "Urgent"). */
    public const LEVELS = ['urgent', 'high', 'medium', 'low'];

    public const DEFAULT_START = '09:00';

    public const DEFAULT_END = '18:00';

    /** The working day is at least an hour and at most sixteen hours long. */
    public const MIN_DAY_MINUTES = 60;

    public const MAX_DAY_MINUTES = 960;

    public const MAX_HOURS = 720;

    /** The `source` of an answer that came from no saved policy at all. */
    public const SOURCE_DEFAULT = 'default';

    /** The `source` of the clock of a priority the organisation made itself (its hours are its own row's). */
    public const SOURCE_CUSTOM = 'custom';

    /** How far ahead the walk looks for working time before it gives up (a calendar with no working day at all must end, not loop). */
    private const HORIZON_DAYS = 2000;

    /** How many days of the calendar are read at a time. */
    private const CALENDAR_CHUNK_DAYS = 90;

    /** The longest word an organisation may call a level. */
    public const LABEL_MAX = 30;

    /** `labelProblem` says this about a word of more than `LABEL_MAX` characters. */
    public const LABEL_TOO_LONG = 'long';

    /** `labelProblem` says this about a word with a `<` or `>` in it, or a control character. */
    public const LABEL_BAD_CHARACTERS = 'characters';

    /** @var array<int, array<string, string>> the words already worked out, by organisation: one lookup per organisation for the life of this object (the container makes one per request) */
    private array $labelMemo = [];

    public function __construct(private readonly ?Resolver $resolver = null, private readonly ?LeaveDayCounter $days = null)
    {
    }

    /** @return array{work_start: string, work_end: string, levels: array<string, ?int>, source: string} what applies when nothing has been saved */
    public static function defaults(): array
    {
        return ['work_start' => self::DEFAULT_START, 'work_end' => self::DEFAULT_END, 'levels' => array_fill_keys(self::LEVELS, null), 'source' => self::SOURCE_DEFAULT];
    }

    // ── the policy ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The working hours and the hours of each level that apply to a person on a day.
     *
     * `$userId` null (no person yet) asks for the ORGANISATION's version. A person who is not in this organisation is treated the same way: another organisation's policy is never read.
     * `source` is the level that supplied the numbers: `employee`, `department`, `category`, `organisation`, or `default` when no version applies.
     *
     * The numbers are re-checked on the way out: a stored version that was hand-edited into something impossible falls back to the default for that number (and to the default working day
     * when the two times do not make a day of 1 to 16 hours), so a bad row can never stop a task from being made.
     *
     * @return array{work_start: string, work_end: string, levels: array<string, ?int>, source: string}
     */
    public function policyFor(int $tenant, ?int $userId, string $onDate): array
    {
        self::day($onDate);
        if ($tenant <= 0) {
            return self::defaults();
        }

        try {
            return $this->lookup($tenant, $userId, $onDate);
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no policy: the defaults. Any other database error is a real error and is not hidden here.
            if (self::isMissingSchema($e)) {
                return self::defaults();
            }

            throw $e;
        }
    }

    /** @return array{work_start: string, work_end: string, levels: array<string, ?int>, source: string} */
    private function lookup(int $tenant, ?int $userId, string $onDate): array
    {
        $resolver = $this->resolver ?? app(Resolver::class);

        if ($userId !== null && $userId > 0) {
            $resolution = $resolver->resolve($tenant, self::AREA, $userId, $onDate);
            if ($resolution->problem === null) {
                return $resolution->hasPolicy() ? self::from($resolution->version->payload ?? [], $resolution->source) : self::defaults();
            }
            // not a person of this organisation: fall through to the organisation's own version
        }

        $version = $resolver->organisationDefault($tenant, self::AREA, $onDate);

        return $version === null ? self::defaults() : self::from($version->payload ?? [], Scope::ORGANISATION);
    }

    /**
     * How the organisation counts the response time of a SUPPORT TICKET on a day (owner's answer D17, 22 Dec 2026): `working_hours` is true when it asked for working hours only (the setting
     * `tickets_working_hours`), and `work_start` / `work_end` are the working day that clock runs in, the same two times tasks use.
     *
     * A ticket has no person at the moment it is made, so only the organisation's OWN version (the rule for everyone) is read: a department's, a category's or a person's version is never asked,
     * and the switch is read from nowhere else. Until the organisation saves a version that turns it on, and on a host that has not made the policy table yet, the answer is `false`: tickets are
     * timed round the clock, as they always were. This is a sibling of `policyFor` and not a key of it, so the answer of `policyFor` (which tasks read) is not changed by it.
     *
     * Read by `TicketSlaClock`, once per request, for `TicketSlaCalculator`.
     *
     * @return array{working_hours: bool, work_start: string, work_end: string}
     */
    public function ticketClockFor(int $tenant, string $onDate): array
    {
        self::day($onDate);
        $roundTheClock = ['working_hours' => false, 'work_start' => self::DEFAULT_START, 'work_end' => self::DEFAULT_END];
        if ($tenant <= 0) {
            return $roundTheClock;
        }

        try {
            $version = ($this->resolver ?? app(Resolver::class))->organisationDefault($tenant, self::AREA, $onDate);
        } catch (QueryException $e) {
            if (self::isMissingSchema($e)) {
                return $roundTheClock;
            }

            throw $e;
        }

        if ($version === null) {
            return $roundTheClock;
        }

        $payload = $version->payload ?? [];
        $day = self::from($payload, Scope::ORGANISATION);

        // only a real `true` turns it on: a stored value that was edited by hand into anything else is "off"
        return ['working_hours' => ($payload['tickets_working_hours'] ?? false) === true, 'work_start' => $day['work_start'], 'work_end' => $day['work_end']];
    }

    // ── the words of the four levels ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What this organisation calls each of the four levels, keyed by the STORED word: `['Urgent' => 'P1', 'High' => 'High', 'Medium' => 'Medium', 'Low' => 'Low']`. The organisation's own word where
     * it saved one, the standard word everywhere else; always all four, in the fixed order.
     *
     * Only the organisation's OWN rule is read (the words are not per department, per category or per person: a task is listed for people of every department), on a day (today, in the
     * organisation's own timezone, unless a day is given). A version saved without a word, an organisation that never saved a version and a host that has not made the policy table yet all answer
     * the standard words (a missing table is recognised, any other database error is not hidden). The answer is re-checked on the way out: a stored version that was hand-edited into something
     * impossible (a word of 40 characters, a `<`, two levels with one word) is not a naming anybody chose, so every level keeps its standard word.
     *
     * One lookup per organisation per request (the container makes one `TaskSla` per request, `MasterSetupServiceProvider`); a call with a day is never remembered. `forget` empties it.
     *
     * @return array<string, string>
     */
    public function labelsFor(int $tenant, ?string $onDate = null): array
    {
        $standard = self::standardWords();
        if ($onDate !== null) {
            self::day($onDate);
        }
        if ($tenant <= 0) {
            return $standard;
        }
        if ($onDate === null && isset($this->labelMemo[$tenant])) {
            return $this->labelMemo[$tenant];
        }

        try {
            $version = ($this->resolver ?? app(Resolver::class))->organisationDefault($tenant, self::AREA, $onDate ?? TenantClock::today($tenant));
            $answer = $version === null ? $standard : array_replace($standard, self::cleanLabels($version->payload ?? []));
        } catch (QueryException $e) {
            if (! self::isMissingSchema($e)) {
                throw $e;
            }
            $answer = $standard;
        }

        if ($onDate === null) {
            $this->labelMemo[$tenant] = $answer;
        }

        return $answer;
    }

    /**
     * What this organisation calls ONE priority, for anything that prints a priority a person reads (a report, an export, an answer, a chart). A stored word of the four, in any capitals, is
     * answered with the organisation's word; a custom priority, a word that is none of the four and an empty word are answered as they are (a custom priority IS its own word); null stays null.
     */
    public function labelFor(int $tenant, ?string $storedWord): ?string
    {
        if ($storedWord === null) {
            return null;
        }
        $key = self::levelKey($storedWord);

        return $key === null ? $storedWord : $this->labelsFor($tenant)[ucfirst($key)];
    }

    /**
     * The STORED word of a priority a person typed: the key ("Urgent") or the organisation's word for it ("P1"), in any capitals and with spaces round it, or the exact name of one of the
     * organisation's active custom priorities; null for anything else (and for nothing). Used by every place that takes a typed priority and writes one: the CSV import, the Create Task route,
     * Automation, Projects and the Backlog, so a word on screen can be typed back and is still stored as the key. It builds on `TaskOptionSetService::resolvePriority`, which answers it.
     */
    public function keyForWord(int $tenant, ?string $typed): ?string
    {
        $typed = trim((string) $typed);

        return $typed === '' ? null : app(TaskOptionSetService::class)->resolvePriority($tenant, $typed);
    }

    /**
     * The word of a priority as an SQL expression, for a query that prints it (the AI sources): `CASE UPPER(TRIM(t.task_type)) WHEN 'URGENT' THEN 'P1' ... ELSE <$else> END`, mapping only the levels the
     * organisation renamed. With no word of its own at all the answer is `$else` itself (the column when none is given), so an organisation that never renamed anything runs the very query it ran
     * before. `$column` and `$else` are trusted SQL written in code; the words are quoted by the database driver, and were cleaned when they were saved and again when they were read.
     */
    public function labelSql(int $tenant, string $column, ?string $else = null): string
    {
        $else ??= $column;
        $renamed = array_filter($this->labelsFor($tenant), static fn (string $label, string $key): bool => $label !== $key, ARRAY_FILTER_USE_BOTH);
        if ($renamed === []) {
            return $else;
        }

        $pdo = DB::connection()->getPdo();
        $sql = 'CASE UPPER(TRIM(' . $column . '))';
        foreach ($renamed as $key => $label) {
            $sql .= ' WHEN ' . $pdo->quote(strtoupper($key)) . ' THEN ' . $pdo->quote($label);
        }

        return $sql . ' ELSE ' . $else . ' END';
    }

    /** Forget every word already worked out (the next question goes to the policy again): a test that saves a new version and asks again. */
    public function forget(): void
    {
        $this->labelMemo = [];
    }

    /** @return array<string, string> the stored word of each level and its standard word, in the fixed order: `['Urgent' => 'Urgent', 'High' => 'High', 'Medium' => 'Medium', 'Low' => 'Low']` */
    public static function standardWords(): array
    {
        $words = [];
        foreach (self::LEVELS as $key) {
            $words[ucfirst($key)] = ucfirst($key);
        }

        return $words;
    }

    /**
     * A box's text with its spaces tidied: outer spaces gone, and any run of spaces, tabs or line breaks one space. A number is read as its digits. Null when it is not text at all (a list, a
     * bool, nothing, or bytes that are not valid text); an empty string is an EMPTY BOX, which is not a mistake (the level keeps its standard word).
     */
    public static function tidyLabel(mixed $v): ?string
    {
        if (is_int($v) || is_float($v)) {
            $v = (string) $v;
        }
        if (! is_string($v) || ! mb_check_encoding($v, 'UTF-8')) {
            return null;
        }

        return trim((string) preg_replace('/\s+/u', ' ', $v));
    }

    /** What is wrong with a tidied word that is not empty, or null when it can be saved: `LABEL_TOO_LONG` (over 30 characters) or `LABEL_BAD_CHARACTERS` (a `<` or `>`, or a control character). */
    public static function labelProblem(string $word): ?string
    {
        if (mb_strlen($word) > self::LABEL_MAX) {
            return self::LABEL_TOO_LONG;
        }

        return preg_match('/[<>\p{Cc}]/u', $word) === 1 ? self::LABEL_BAD_CHARACTERS : null;
    }

    /**
     * The levels whose word is taken: a word that is another level's standard word (renaming Urgent to "High" is refused whatever High is called, because "High" is the stored word of the High
     * level), or that another level has been given too (capitals do not count). In the fixed order. A level whose word is its own standard word is not in `$typed`, so it never collides with itself.
     *
     * @param  array<string, string>  $typed  level key (`urgent`) => the word the organisation typed for it (only the levels it renamed)
     * @return list<string> level keys
     */
    public static function sharedLabels(array $typed): array
    {
        $taken = [];
        foreach (self::LEVELS as $key) {
            $taken[mb_strtolower(ucfirst($key))][] = $key;   // every level owns its standard word
        }
        foreach ($typed as $key => $word) {
            $taken[mb_strtolower($word)][] = $key;
        }

        $shared = [];
        foreach ($typed as $key => $word) {
            if (count(array_unique($taken[mb_strtolower($word)])) > 1) {
                $shared[] = $key;
            }
        }

        return array_values(array_intersect(self::LEVELS, $shared));
    }

    /**
     * The words a stored payload names, stored word => word (`['Urgent' => 'P1']`), cleaned: each level's own word, tidied, 1 to 30 characters, no `<` or `>`, and not the level's own standard
     * word (that is no word at all). A level with no word, or whose word cannot be saved, is left out (it keeps its standard word); when any two levels would then share a word, or one takes
     * another level's standard word, the whole set is not a naming anybody chose and none of it is used. In the fixed order. The area uses it to say what a stored payload means; `labelsFor`
     * to decide what of it can be trusted.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    public static function cleanLabels(array $payload): array
    {
        $levels = $payload['levels'] ?? null;
        if (! is_array($levels)) {
            return [];
        }

        $typed = [];
        foreach (self::LEVELS as $key) {
            $entry = $levels[$key] ?? null;
            $tidy = is_array($entry) ? self::tidyLabel($entry['label'] ?? null) : null;
            if ($tidy !== null && $tidy !== '' && self::labelProblem($tidy) === null && $tidy !== ucfirst($key)) {
                $typed[$key] = $tidy;
            }
        }
        if (self::sharedLabels($typed) !== []) {
            return [];
        }

        $clean = [];
        foreach ($typed as $key => $word) {
            $clean[ucfirst($key)] = $word;
        }

        return $clean;
    }

    /**
     * The hours of ONE priority for a person on a day: a system level (Urgent, High, Medium, Low, in any capitals) from the policy, a custom priority of the organisation from its own row
     * (`task_management_priorities.sla_hours`, active rows only, counted in the same working hours), anything else none. None means "no automatic due time".
     */
    public function hoursFor(int $tenant, ?int $userId, string $priorityName, string $onDate): ?int
    {
        return $this->hoursIn($tenant, $priorityName, $this->policyFor($tenant, $userId, $onDate));
    }

    /** @param array{work_start: string, work_end: string, levels: array<string, ?int>, source: string} $policy */
    private function hoursIn(int $tenant, string $priorityName, array $policy): ?int
    {
        $key = self::levelKey($priorityName);
        if ($key !== null) {
            return $policy['levels'][$key];
        }

        $name = trim($priorityName);
        if ($name === '' || $tenant <= 0) {
            return null;
        }

        try {
            $hours = DB::table('task_management_priorities')->where('sub_institute_id', $tenant)->where('active', true)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('sla_hours');
        } catch (QueryException $e) {
            if (self::isMissingSchema($e)) {
                return null;   // a host without the priorities table (or its hours column) has no custom priority
            }

            throw $e;
        }

        return $hours !== null && (int) $hours > 0 ? (int) $hours : null;
    }

    // ── the clock ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * When a task made at `$from` is due, `$hours` of working time later, in the organisation's own calendar: the weekly offs and half days of `hrms_weekdays` and the holidays of the
     * person's department (`$departmentId`, null when they have none: then every holiday of the organisation counts, as in leave).
     *
     * @throws UnexpectedValueException when the calendar has no working time at all in the next 2000 days
     */
    public function deadline(int $tenant, ?int $departmentId, CarbonImmutable $from, int $hours, string $start, string $end): CarbonImmutable
    {
        return self::addWorkingHours($from, $hours, $start, $end, $this->calendar($tenant, $departmentId));
    }

    /**
     * The pure core of `deadline`: walk forward from `$from` through the days `$weightOf` calls working and add `$hours` of working time. `$weightOf('2027-01-04')` answers how much of a
     * working day that calendar day is (1.0 a full day, 0.5 a half day, 0.0 off or a holiday).
     *
     * A task is counted from the MINUTE it is made (its seconds are not part of the clock) and a due time is a whole minute, as it has always been; `addWorkingMinutes` is the same walk for a
     * part of an hour and for a start that has seconds.
     *
     * @param  Closure(string): float  $weightOf  asked for the days in order, one calendar day at a time
     *
     * @throws InvalidArgumentException  for hours below 1 or a working day that is not 1 to 16 hours
     * @throws UnexpectedValueException  when there is no working time in the next 2000 days
     */
    public static function addWorkingHours(CarbonImmutable $from, int $hours, string $start, string $end, Closure $weightOf): CarbonImmutable
    {
        if ($hours < 1) {
            throw new InvalidArgumentException('A task needs at least one working hour.');
        }

        return self::addWorkingMinutes($from->setTime($from->hour, $from->minute), $hours * 60, $start, $end, $weightOf);
    }

    /**
     * The same walk counted in MINUTES, so that a part of an hour can be added (a response time of 0.5 hours is 30 working minutes, 2.5 hours is 150) and a start that has seconds keeps them.
     * It is the one walk: `addWorkingHours` calls it with whole hours and gives exactly the answers it always gave.
     *
     * THE RULE, day by day from the day of `$from`: a day the calendar calls off (weight 0: a weekly off, a holiday) has no working time; any other day works from `$start` for the length of the
     * working day times its weight (a half day works the FIRST half). A start before opening counts from opening, a start after closing from the next window that has working time, and
     * time that runs out exactly at closing is due AT closing, not at the next opening. When a window cannot hold what is left, the rest goes on in the next window that has working time.
     *
     * `$from` is read in its own clock: hand it the organisation's own time (the weekdays and the working hours are the organisation's). The seconds of `$from` count, and the minutes are
     * counted to the nearest second. The answer is in the same clock as `$from`.
     *
     * @param  int|float  $minutes  working minutes to add; at least one second's worth
     * @param  Closure(string): float  $weightOf  as in `addWorkingHours`
     *
     * @throws InvalidArgumentException  for less than one second of working time
     * @throws UnexpectedValueException  when there is no working time in the next 2000 days
     */
    public static function addWorkingMinutes(CarbonImmutable $from, int|float $minutes, string $start, string $end, Closure $weightOf): CarbonImmutable
    {
        $left = (int) round($minutes * 60);   // seconds of working time still to count
        if ($left < 1) {
            throw new InvalidArgumentException('There is no working time to count.');
        }

        $fromSecond = $from->hour * 3600 + $from->minute * 60 + $from->second;
        $day = $from->startOfDay();

        for ($i = 0; $i < self::HORIZON_DAYS; $i++, $day = $day->addDay()) {
            $window = self::window($start, $end, (float) $weightOf($day->toDateString()));
            if ($window === null) {
                continue;   // a weekly off or a holiday
            }

            [$opens, $closes] = [$window[0] * 60, $window[1] * 60];
            $startsAt = $i === 0 ? max($opens, $fromSecond) : $opens;   // made before opening counts from opening
            if ($startsAt >= $closes) {
                continue;   // made after closing (or after a half day's window): from the next window
            }

            $room = $closes - $startsAt;
            if ($left <= $room) {
                $at = $startsAt + $left;

                return $day->setTime(intdiv($at, 3600), intdiv($at % 3600, 60), $at % 60);
            }
            $left -= $room;
        }

        throw new UnexpectedValueException('There is no working time in the next ' . self::HORIZON_DAYS . ' days.');
    }

    /**
     * The working window of a day as minutes since midnight, `[opens, closes]`, or null when the day has none (weight 0). A full day runs from the opening time to the closing time, a half
     * day (weight 0.5) works the FIRST half of that length.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function window(string $start, string $end, float $weight): ?array
    {
        if ($weight <= 0) {
            return null;
        }

        $opens = self::minutes($start);
        $length = self::minutes($end) - $opens;
        if ($length < 1) {
            return null;
        }

        return [$opens, $opens + (int) floor($length * min(1.0, $weight))];
    }

    /**
     * The calendar of one person's department as a function of a day: `('2027-01-04') => 1.0 | 0.5 | 0.0`. It is read from the database in stretches of 90 days through `LeaveDayCounter::chargedWeights`
     * (the SAME reading of `hrms_weekdays` and `hrms_holidays` that leave uses; a day it does not list is off), and a host without those tables has every day working.
     *
     * @return Closure(string): float
     */
    public function calendar(int $tenant, ?int $departmentId): Closure
    {
        $counter = $this->days ?? new LeaveDayCounter();
        $weights = [];
        $from = null;
        $to = null;
        $bare = false;

        return function (string $date) use ($counter, $tenant, $departmentId, &$weights, &$from, &$to, &$bare): float {
            if ($bare) {
                return 1.0;
            }

            if ($from === null || $date < $from || $date > $to) {
                $from = $date;
                $to = self::day($date)->addDays(self::CALENDAR_CHUNK_DAYS - 1)->toDateString();
                try {
                    $weights = $counter->chargedWeights($tenant, $departmentId, $from, $to);
                } catch (QueryException $e) {
                    if (! self::isMissingSchema($e)) {
                        throw $e;
                    }
                    $bare = true;   // no weekly offs and no holidays are kept on this host: every day works

                    return 1.0;
                }
            }

            return (float) ($weights[$date] ?? 0.0);
        };
    }

    /**
     * The moment the preview "makes" a task: two hours before closing time on the first working day on or after `$asOf` (or the opening time when that day's window is shorter than two
     * hours), so a clock that runs over a night shows. Null when the calendar has no working day in the next year.
     */
    public function exampleMadeAt(int $tenant, ?int $departmentId, string $asOf, string $start, string $end): ?CarbonImmutable
    {
        $weightOf = $this->calendar($tenant, $departmentId);
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $asOf, TenantClock::timezone($tenant));

        for ($i = 0; $i < 366; $i++, $day = $day->addDay()) {
            $window = self::window($start, $end, (float) $weightOf($day->toDateString()));
            if ($window !== null) {
                $at = max($window[0], $window[1] - 120);

                return $day->setTime(intdiv($at, 60), $at % 60);
            }
        }

        return null;
    }

    // ── what the task screens call ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The clock of ONE priority for ONE person at one moment: the hours it is given, the moment a task made at `$now` (the organisation's own clock; now by default) is due, and which level
     * of the organisation said so. This is what `applyDefault` fills a new task from AND what the read endpoint `GET /api/task-management/sla-default` answers, so the date a screen shows
     * before the task is made is the date the task gets.
     *
     * `hours` and `due` are null when the priority has no clock (no hours for that level, a custom priority with none, a name that is not a priority). `due` is also null when the calendar has no
     * working time at all. `source` is the level of the organisation the policy came from (`organisation`, `department`, `category`, `employee`, or `default` when nothing was saved), or `custom`
     * for a priority the organisation made itself (its hours are its own, not the policy's).
     *
     * @return array{hours: ?int, due: ?CarbonImmutable, source: string}
     */
    public function dueFor(int $tenant, ?int $userId, string $priority, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now(TenantClock::timezone($tenant));
        $policy = $this->policyFor($tenant, $userId, $now->toDateString());
        $source = self::levelKey($priority) === null ? self::SOURCE_CUSTOM : $policy['source'];

        $hours = $this->hoursIn($tenant, $priority, $policy);
        if ($hours === null) {
            return ['hours' => null, 'due' => null, 'source' => $source];
        }

        try {
            $due = $this->deadline($tenant, $this->departmentOf($tenant, $userId), $now, $hours, $policy['work_start'], $policy['work_end']);
        } catch (UnexpectedValueException) {
            $due = null;   // a calendar with no working time at all: there is no due time to give
        }

        return ['hours' => $hours, 'due' => $due, 'source' => $source];
    }

    /**
     * Fill in the due date (and its time) of a task whose maker typed none, from the hours of its priority.
     *
     * `$columns` are the task's own columns as they are about to be written: `task_date` (the due date), `time_start` and `time_end` (`HH:MM`). When `task_date` is EMPTY and the priority has hours
     * for the person it is allocated to (`$userId`), `task_date` becomes the day of the deadline counted from `$now` (the organisation's own clock; now by default) and, when neither time
     * was typed either, `time_end` becomes its `HH:MM`. A typed value is never changed. Everything else comes back exactly as it was: a priority with no hours, a policy that cannot be read,
     * a calendar with no working time, a planned start later than the deadline (a due date before the start would be wrong) and any other fault leave the task as it would have been made
     * before this area existed. Nothing here may ever stop a task from being made, so a fault other than those is reported and not thrown.
     *
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    public function applyDefault(int $tenant, ?int $userId, string $priority, array $columns, ?CarbonImmutable $now = null): array
    {
        if ($tenant <= 0 || trim((string) ($columns['task_date'] ?? '')) !== '') {
            return $columns;   // a typed due date is never replaced
        }

        try {
            $due = $this->dueFor($tenant, $userId, $priority, $now)['due'];
        } catch (Throwable $e) {
            report($e);

            return $columns;
        }
        if ($due === null) {
            return $columns;
        }

        $planned = trim((string) ($columns['planned_start_date'] ?? ''));
        if ($planned !== '' && substr($planned, 0, 10) > $due->toDateString()) {
            return $columns;
        }

        $columns['task_date'] = $due->toDateString();
        if (trim((string) ($columns['time_start'] ?? '')) === '' && trim((string) ($columns['time_end'] ?? '')) === '') {
            $columns['time_end'] = $due->format('H:i');
        }

        return $columns;
    }

    /** The department of a person of this organisation (the one the holidays are looked up for), or null. */
    public function departmentOf(int $tenant, ?int $userId): ?int
    {
        if ($userId === null || $userId <= 0 || $tenant <= 0) {
            return null;
        }

        $department = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('id', $userId)->value('department_id');

        return $department !== null && (int) $department > 0 ? (int) $department : null;
    }

    // ── one definition of a valid value (the area's cleaning and the re-check on the way out both use these) ───────────────────────

    /** "HH:MM" as 00:00 to 23:59, or null. Nothing else is read (no "9:00", no seconds, no "9am"). */
    public static function time(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value) === 1 ? $value : null;
    }

    /** Minutes since midnight of a time `time()` accepted. */
    public static function minutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    /** Whether two valid times make a working day of 1 to 16 hours. */
    public static function dayLengthOk(string $start, string $end): bool
    {
        $length = self::minutes($end) - self::minutes($start);

        return $length >= self::MIN_DAY_MINUTES && $length <= self::MAX_DAY_MINUTES;
    }

    /** Working hours as a whole number from 1 to 720 (a number or numeric text), or null. */
    public static function hours(mixed $value): ?int
    {
        if (is_string($value)) {
            $value = trim($value);
        }
        if (is_bool($value) || $value === null || $value === '' || ! is_numeric($value) || (float) $value != (int) (float) $value) {
            return null;
        }
        $n = (int) (float) $value;

        return $n >= 1 && $n <= self::MAX_HOURS ? $n : null;
    }

    /** The level key of a priority name (`Urgent` is `urgent`, in any capitals), or null for anything that is not one of the four. */
    public static function levelKey(string $priorityName): ?string
    {
        $key = strtolower(trim($priorityName));

        return in_array($key, self::LEVELS, true) ? $key : null;
    }

    // ── small helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $payload
     * @return array{work_start: string, work_end: string, levels: array<string, ?int>, source: string}
     */
    private static function from(array $payload, string $source): array
    {
        $start = self::time($payload['work_start'] ?? null);
        $end = self::time($payload['work_end'] ?? null);
        if ($start === null || $end === null || ! self::dayLengthOk($start, $end)) {
            [$start, $end] = [self::DEFAULT_START, self::DEFAULT_END];
        }

        $levels = [];
        foreach (self::LEVELS as $key) {
            $entry = $payload['levels'][$key] ?? null;
            $levels[$key] = is_array($entry) ? self::hours($entry['sla_hours'] ?? null) : null;
        }

        return ['work_start' => $start, 'work_end' => $end, 'levels' => $levels, 'source' => $source];
    }

    /** A real calendar day written `Y-m-d`, or an exception: a caller that hands over anything else has a bug. */
    private static function day(string $date): CarbonImmutable
    {
        $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC') : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('"' . $date . '" is not a date written as year-month-day.');
        }

        return $parsed;
    }

    /** "The table (or its column) is not there": MySQL / MariaDB SQLSTATE 42S02 / 42S22 (errors 1146 / 1054), sqlite "no such table" / "no such column". */
    public static function isMissingSchema(QueryException $e): bool
    {
        $state = (string) ($e->errorInfo[0] ?? '');
        $code = (int) ($e->errorInfo[1] ?? 0);

        return in_array($state, ['42S02', '42S22'], true) || in_array($code, [1146, 1054], true) || str_contains($e->getMessage(), 'no such table') || str_contains($e->getMessage(), 'no such column');
    }
}
