<?php

namespace App\Services\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use App\Domain\MasterSetup\TenantClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who is on an interview, in ONE place (Talent interviewer programme, wave 1, 26 Dec 2026; plan Pillar 3, "Roster").
 *
 * WHY THIS CLASS EXISTS. `talent_interview_schedules.interviewer_id` is a text column that many hands have written in many shapes over the years: a JSON list of numbers (`[12,15]`),
 * a JSON list of digit strings (`["12","15"]`), a JSON string (`"12,15"`), the oldest rows plain comma text (`12,15`), and a lone number (`12`). The code base reads it in two private copies
 * (`feedbackController::containsUserId` and the schedule controller's `interviewersOf`); both are left alone in this wave and slice S4 repoints them here, so this is the ONLY parser a new
 * reader should use.
 *
 * THE RULE THAT MAKES IT SAFE: a person is on an interview when their NUMBER is in the list, never when their number is a piece of another number. A text search for `12` also finds `112`
 * and `120`, so `interviewsFor()` uses the text search only as a cheap pre-filter and then asks `userIsOn()`, which compares whole numbers.
 *
 * THE STRATEGY (wave 1, "legacy"): read the schedules of the person's organisation in a window of days either side of today, pre-filter on the text, check exactly in PHP. Slice S4 adds the
 * per-interview table `talent_interview_interviewers` (employees as a derived index, outside guests as the primary store) and this class will read it behind the SAME methods; no caller changes.
 *
 * What it never does: write anything, read another organisation's rows, or hand out more than the columns a schedule needs to be listed (no notes, no cancel reason, no contact detail).
 */
final class InterviewRoster
{
    /** The table the schedules live in. */
    public const TABLE = 'talent_interview_schedules';

    /** How far either side of today the list reaches. Live holds a handful of interviews, so a tenant-wide scan of this window is cheap; S4's table makes it an index lookup. */
    public const WINDOW_DAYS_BACK = 120;

    public const WINDOW_DAYS_AHEAD = 120;

    /** The columns a listing reads. Never `*`: the table also holds HR's private notes. */
    public const LISTING_COLUMNS = ['id', 'applicant_id', 'job_id', 'round_no', 'interview_date', 'time', 'duration', 'location', 'interviewer_id', 'status'];

    /** What the interviewer is told about an interview, whatever the hiring side wrote in the status column (see statusKey()). */
    public const SCHEDULED = 'scheduled';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    /** The longest id written as digits that fits a PHP integer on every platform (a longer string is not a person number). */
    private const MAX_DIGITS = 18;

    /**
     * Every person number in what `interviewer_id` holds, once each, in the order written.
     *
     * Accepts the raw column text, an already-decoded array (the model casts the column to an array), or a number. What is not a positive whole number (a name, a blank, a nested list, a
     * zero) is left out rather than guessed at.
     *
     * @return list<int>
     */
    public static function parse(mixed $value): array
    {
        $found = [];
        self::collect($value, $found, 0);

        return array_values(array_keys($found));
    }

    /**
     * Is this person on this interview? `$schedule` is a row (stdClass or array) or the schedule model; only its `interviewer_id` is read.
     */
    public static function userIsOn(object|array $schedule, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        return in_array($userId, self::parse(self::rawInterviewers($schedule)), true);
    }

    /**
     * The schedules of an organisation a person is on, in the window of days around today (undated interviews included), soonest first. Rows are plain objects with ONLY the listing
     * columns: id, applicant_id, job_id, round_no, interview_date, time, duration, location, interviewer_id, status.
     *
     * @return Collection<int, object>
     */
    public static function interviewsFor(int $tenantId, int $userId, int $daysBack = self::WINDOW_DAYS_BACK, int $daysAhead = self::WINDOW_DAYS_AHEAD): Collection
    {
        if ($tenantId <= 0 || $userId <= 0 || ! RecordSchema::hasTable(self::TABLE)) {
            return collect();
        }

        $today = CarbonImmutable::parse(TenantClock::today($tenantId));
        $from = $today->subDays(max(0, $daysBack))->toDateString() . ' 00:00:00';
        $to = $today->addDays(max(0, $daysAhead))->toDateString() . ' 23:59:59';

        $query = DB::table(self::TABLE)
            ->where('sub_institute_id', $tenantId)
            // The pre-filter: `12` is also inside `112` and `120`, which the exact check below throws out.
            ->where('interviewer_id', 'like', '%' . $userId . '%')
            ->where(fn ($window) => $window
                ->whereNull('interview_date')
                ->orWhere(fn ($dated) => $dated->where('interview_date', '>=', $from)->where('interview_date', '<=', $to)));

        if (RecordSchema::hasColumn(self::TABLE, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query
            ->orderBy('interview_date')
            ->orderBy('time')
            ->orderBy('id')
            ->get(self::LISTING_COLUMNS)
            ->filter(fn (object $row): bool => self::userIsOn($row, $userId))
            ->values();
    }

    /**
     * What the interviewer is told about an interview's state: `scheduled`, `completed` or `cancelled`. The status column also holds the hiring side's words about the CANDIDATE after an
     * interview (`Under Review`, `Pending Review`, `Rejected`, `Selected`); those are the hiring decision, not the interview's state, so they all read as `completed` here and an interviewer
     * is never told an outcome through a status chip. A blank status (a non-strict host stores one for a word its ENUM does not know) and the legacy `active` read as `scheduled`.
     */
    public static function statusKey(mixed $status): string
    {
        $word = strtolower(trim((string) $status));

        return match (true) {
            $word === 'cancelled', $word === 'canceled' => self::CANCELLED,
            $word === '', $word === 'scheduled', $word === 'active', $word === 'accepted' => self::SCHEDULED,
            default => self::COMPLETED,
        };
    }

    /** The words for a status key, as the screen prints them. */
    public static function statusLabel(string $key): string
    {
        return match ($key) {
            self::CANCELLED => 'Cancelled',
            self::COMPLETED => 'Completed',
            default => 'Scheduled',
        };
    }

    /**
     * `upcoming` (the interview is still to come: not cancelled, not finished, and its day is today or later in the organisation's own calendar) or `earlier` (everything else, including a
     * cancelled interview, which is no longer going to happen). An interview with no date yet is still to come.
     */
    public static function groupOf(mixed $date, mixed $status, string $today): string
    {
        if (self::statusKey($status) !== self::SCHEDULED) {
            return 'earlier';
        }

        $day = self::day($date);

        return $day !== null && $day < $today ? 'earlier' : 'upcoming';
    }

    /** "2027-01-12" from a stored date or date-time; null when there is none. */
    public static function day(mixed $value): ?string
    {
        $text = trim((string) $value);

        return preg_match('/^(\d{4}-\d{2}-\d{2})/', $text, $match) === 1 ? $match[1] : null;
    }

    /** "10:30" from a stored time ("10:30:00", "9:05", "2027-01-12 10:30:00"); null when it is not a clock time. */
    public static function clock(mixed $value): ?string
    {
        $text = trim((string) $value);

        if (preg_match('/(?:^|\s)(\d{1,2}):(\d{2})(?::\d{2})?(?:\s|$)/', $text, $match) !== 1) {
            return null;
        }

        return ((int) $match[1] <= 23 && (int) $match[2] <= 59) ? sprintf('%02d:%s', (int) $match[1], $match[2]) : null;
    }

    // -------------------------------------------------------------------------------------------------------------------------------------------------------------

    /** @param array<int, true> $found */
    private static function collect(mixed $value, array &$found, int $depth): void
    {
        // A list that holds a string that holds a list is as deep as any real row has ever been written.
        if ($value === null || $depth > 3) {
            return;
        }

        if (is_int($value)) {
            if ($value > 0) {
                $found[$value] = true;
            }

            return;
        }

        if (is_float($value)) {
            if ($value > 0 && floor($value) === $value && $value < 1.0E15) {
                $found[(int) $value] = true;
            }

            return;
        }

        if (is_string($value)) {
            self::collectText($value, $found, $depth);

            return;
        }

        if (is_array($value)) {
            foreach ($value as $entry) {
                // A list entry that is itself a record ({"id": 12} or {"user_id": 12}, a shape a form once sent) gives its person number; any other nesting is not a person number and is left out.
                if (is_array($entry)) {
                    $entry = $entry['id'] ?? $entry['user_id'] ?? null;
                }

                if (! is_array($entry) && ! is_object($entry)) {
                    self::collect($entry, $found, $depth + 1);
                }
            }
        }
    }

    /** @param array<int, true> $found */
    private static function collectText(string $text, array &$found, int $depth): void
    {
        $text = trim($text);

        if ($text === '') {
            return;
        }

        // A bare number: "12".
        if (ctype_digit($text)) {
            if (strlen($text) <= self::MAX_DIGITS && (int) $text > 0) {
                $found[(int) $text] = true;
            }

            return;
        }

        // JSON: a list, a quoted string, or a list written inside a string.
        if (in_array($text[0], ['[', '"', '{'], true)) {
            $decoded = json_decode($text, true);

            if (json_last_error() === JSON_ERROR_NONE && (is_array($decoded) || is_string($decoded) || is_int($decoded) || is_float($decoded))) {
                self::collect($decoded, $found, $depth + 1);

                return;
            }
        }

        // The oldest rows: comma text ("12,15", "12, 15").
        if (str_contains($text, ',')) {
            foreach (explode(',', $text) as $piece) {
                $piece = trim($piece);

                if ($piece !== '' && ctype_digit($piece) && strlen($piece) <= self::MAX_DIGITS && (int) $piece > 0) {
                    $found[(int) $piece] = true;
                }
            }
        }
    }

    /** What the schedule holds in `interviewer_id`, as written (the model's array cast is undone: a cast that fails on an odd row must not hide the person). */
    private static function rawInterviewers(object|array $schedule): mixed
    {
        if (is_array($schedule)) {
            return $schedule['interviewer_id'] ?? null;
        }

        if (method_exists($schedule, 'getRawOriginal')) {
            return $schedule->getRawOriginal('interviewer_id');
        }

        return $schedule->interviewer_id ?? null;
    }
}
