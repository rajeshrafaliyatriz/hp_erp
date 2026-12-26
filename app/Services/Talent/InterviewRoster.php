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
 * THE STRATEGY (wave 1, "legacy"): read the schedules of the person's organisation in a window of days either side of today, pre-filter on the text, check exactly in PHP.
 *
 * WAVE 2 (slice S4, 26 Dec 2026): THE PER-INTERVIEW TABLE `talent_interview_interviewers` stands behind the same methods. ONE ROW PER PERSON PER INTERVIEW: an employee's row is DERIVED from the
 * schedule's own `interviewer_id` list (the JSON stays the input contract; the three writers and the panel picker are untouched) and kept in step by `sync()`, which the schedule model calls
 * after every save and the two places that change a schedule with a raw query call by hand; an outside guest's row is the primary store (slice S5). The row carries what the list cannot: a
 * state (`active`, `did_not_attend`, `waived`, `removed`), the reminders and, through `talent_evaluation_form.participant_id`, the person's scorecard. `sync()` NEVER deletes a row and NEVER
 * touches a guest. Reads take the union of the indexed rows and the old text match for the schedules that have no row at all (an interview from before the table existed, until the hand-run
 * `talent:interviewers-backfill` has been through it). Every method of the table is guarded: a host that has not run the migration answers as it always did.
 *
 * What it never does: read another organisation's rows, or hand out more than the columns a schedule needs to be listed (no notes, no cancel reason, no contact detail).
 */
final class InterviewRoster
{
    /** The table the schedules live in. */
    public const TABLE = 'talent_interview_schedules';

    /** One row per person per interview (migration 2027_02_04_110000). */
    public const PARTICIPANTS = 'talent_interview_interviewers';

    /** A participant is asked for a scorecard. */
    public const STATE_ACTIVE = 'active';

    /** The person said they were not at the interview. HR settles it; it never unlocks anything. */
    public const STATE_DID_NOT_ATTEND = 'did_not_attend';

    /** HR (or the backfill) excused the person from giving feedback on this interview. */
    public const STATE_WAIVED = 'waived';

    /** The person was taken off the panel. The row (and any scorecard on it) stays as evidence. */
    public const STATE_REMOVED = 'removed';

    public const STATES = [self::STATE_ACTIVE, self::STATE_DID_NOT_ATTEND, self::STATE_WAIVED, self::STATE_REMOVED];

    /** What the backfill writes on an interview that ended before scorecards were tracked. */
    public const NOTE_BEFORE_TRACKING = 'before scorecards were tracked';

    public const NOTE_TAKEN_OFF = 'Taken off the panel';

    /** How far either side of today the list reaches. Live holds a handful of interviews, so a tenant-wide scan of this window is cheap; S4's table makes it an index lookup. */
    public const WINDOW_DAYS_BACK = 120;

    public const WINDOW_DAYS_AHEAD = 120;

    /** The columns a listing reads. Never `*`: the table also holds HR's private notes. */
    public const LISTING_COLUMNS = ['id', 'applicant_id', 'job_id', 'round_no', 'interview_date', 'time', 'duration', 'location', 'interviewer_id', 'status'];

    /** The columns of a schedule that exist only on a host that has run the wave 2 migration: how it is held (`mode`, `meeting_link`) and what HR tells the panel (`instructions`). */
    public const OPTIONAL_COLUMNS = ['mode', 'meeting_link', 'instructions'];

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

        // The interviews the person has a row for (an index lookup on `tii_user_idx`); a person taken off the panel has none to find here.
        $indexed = [];
        if (self::tracked()) {
            $indexed = DB::table(self::PARTICIPANTS)
                ->where('sub_institute_id', $tenantId)
                ->where('user_id', $userId)
                ->where('state', '!=', self::STATE_REMOVED)
                ->pluck('interview_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }

        $query = DB::table(self::TABLE)
            ->where('sub_institute_id', $tenantId)
            ->where(fn ($window) => $window
                ->whereNull('interview_date')
                ->orWhere(fn ($dated) => $dated->where('interview_date', '>=', $from)->where('interview_date', '<=', $to)))
            ->where(function ($who) use ($userId, $indexed) {
                // The old way, kept for the interviews that have NO row at all (made before the table, not yet through the backfill). The pre-filter: `12` is also inside `112` and
                // `120`, which the exact check below throws out. An interview that has rows is found by its rows and by nothing else.
                $who->where(function ($legacy) use ($userId) {
                    $legacy->where('interviewer_id', 'like', '%' . $userId . '%');

                    if (self::tracked()) {
                        $legacy->whereNotExists(fn ($rows) => $rows->select(DB::raw(1))->from(self::PARTICIPANTS . ' as p')->whereColumn('p.interview_id', self::TABLE . '.id'));
                    }
                });

                if ($indexed !== []) {
                    $who->orWhereIn('id', $indexed);
                }
            });

        if (RecordSchema::hasColumn(self::TABLE, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query
            ->orderBy('interview_date')
            ->orderBy('time')
            ->orderBy('id')
            ->get(self::LISTING_COLUMNS)
            ->filter(fn (object $row): bool => in_array((int) $row->id, $indexed, true) || self::userIsOn($row, $userId))
            ->values();
    }

    // ---- the per-interview table (wave 2) ---------------------------------------------------------------------------------------------------------------------------

    /** Has this host the per-interview table? Every method below that touches it asks first. */
    public static function tracked(): bool
    {
        return RecordSchema::hasTable(self::PARTICIPANTS);
    }

    /**
     * Bring the table in step with ONE schedule's `interviewer_id` list: a row for every employee on it, a person who was dropped marked `removed`, a person who came back made `active` again.
     *
     * NEVER deletes a row (a scorecard hangs on it), NEVER touches a guest (a row with no `user_id`), NEVER changes `did_not_attend` or `waived` for somebody who is still on the list.
     * Only people who exist in the schedule's own organisation are given a row (a stray number in an old list is nobody). A new row starts `active`, except that a schedule that existed BEFORE
     * the table did and has no row yet is read as the backfill reads it: an interview that ended more than the grace period ago is `waived`, "before scorecards were tracked".
     * Idempotent: a second call with the same list changes nothing. Returns what it did; on a host without the table it does nothing.
     *
     * The counts say HOW MANY; the `*_users` lists say WHO (tbluser ids, in the order they were handled), so the code that tells people (slice S6: "you have been added", "you have been taken
     * off") needs no second read: `added_users` got a new active row, `restored_users` came back after being taken off, `removed_users` were taken off, `waived_users` got a new row that is
     * already waived (an old interview). A person who stayed on the list, and a guest, is in none of them.
     *
     * `$schedule` is the model (just saved: its list is read from its attributes), a row, or an id. `$activeUsers` are people whose NEW row starts active whatever the age of the interview (a
     * person who is filing a scorecard now).
     *
     * @param  list<int>  $activeUsers
     * @return array{added: int, restored: int, removed: int, waived: int, added_users: list<int>, restored_users: list<int>, removed_users: list<int>, waived_users: list<int>}
     */
    public static function sync(object|int $schedule, ?int $actorId = null, ?string $newRowState = null, array $activeUsers = []): array
    {
        $summary = ['added' => 0, 'restored' => 0, 'removed' => 0, 'waived' => 0, 'added_users' => [], 'restored_users' => [], 'removed_users' => [], 'waived_users' => []];

        if (! self::tracked() || ! RecordSchema::hasTable(self::TABLE)) {
            return $summary;
        }

        $facts = self::scheduleFacts($schedule);

        if ($facts === null) {
            return $summary;
        }

        [$id, $tenant, $raw, $clock, $isNew] = $facts;

        $rows = DB::table(self::PARTICIPANTS)->where('interview_id', $id)->whereNotNull('user_id')->get(['id', 'user_id', 'state'])->keyBy(fn (object $row): int => (int) $row->user_id);
        $wanted = self::livePeople($tenant, self::parse($raw));
        $now = now();
        $startState = $newRowState ?? ($isNew || $rows->isNotEmpty() ? self::STATE_ACTIVE : self::stateForOldInterview($clock, $tenant));

        foreach ($wanted as $userId) {
            $row = $rows->get($userId);

            if ($row === null) {
                $state = in_array($userId, $activeUsers, true) ? self::STATE_ACTIVE : $startState;
                $waived = $state === self::STATE_WAIVED;
                $made = DB::table(self::PARTICIPANTS)->insertOrIgnore([
                    'sub_institute_id' => $tenant, 'interview_id' => $id, 'user_id' => $userId, 'state' => $state,
                    'state_note' => $waived ? self::NOTE_BEFORE_TRACKING : null, 'state_at' => $waived ? $now : null, 'state_by' => $waived ? $actorId : null,
                    'created_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $summary[$waived ? 'waived' : 'added'] += (int) $made;

                if ($made) {
                    $summary[$waived ? 'waived_users' : 'added_users'][] = $userId;
                }
            } elseif ($row->state === self::STATE_REMOVED) {
                DB::table(self::PARTICIPANTS)->where('id', $row->id)->update(['state' => self::STATE_ACTIVE, 'state_note' => null, 'state_at' => $now, 'state_by' => $actorId, 'updated_at' => $now]);
                $summary['restored']++;
                $summary['restored_users'][] = $userId;
            }
        }

        foreach ($rows as $userId => $row) {
            if ($row->state !== self::STATE_REMOVED && ! in_array((int) $userId, $wanted, true)) {
                DB::table(self::PARTICIPANTS)->where('id', $row->id)->update(['state' => self::STATE_REMOVED, 'state_note' => self::NOTE_TAKEN_OFF, 'state_at' => $now, 'state_by' => $actorId, 'updated_at' => $now]);
                $summary['removed']++;
                $summary['removed_users'][] = (int) $userId;
            }
        }

        return $summary;
    }

    /**
     * Every row of an interview (employees and guests, in every state) with the name to show, oldest first. Names only: never an e-mail, a mobile number or a login name.
     *
     * @return Collection<int, object{id:int, interview_id:int, user_id:int|null, kind:string, name:string, state:string, state_note:string|null, state_at:mixed}>
     */
    public static function participantsOf(int $interviewId, int $tenantId): Collection
    {
        if ($interviewId <= 0 || $tenantId <= 0 || ! self::tracked()) {
            return collect();
        }

        $rows = DB::table(self::PARTICIPANTS)
            ->where('interview_id', $interviewId)
            ->where('sub_institute_id', $tenantId)
            ->orderBy('id')
            ->get(['id', 'interview_id', 'user_id', 'guest_name', 'state', 'state_note', 'state_at']);

        $people = collect();
        $userIds = $rows->pluck('user_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();

        if ($userIds !== [] && RecordSchema::hasTable('tbluser')) {
            $people = DB::table('tbluser')->where('sub_institute_id', $tenantId)->whereIn('id', $userIds)->get(['id', 'first_name', 'last_name'])->keyBy('id');
        }

        return $rows->map(function (object $row) use ($people): object {
            $person = $row->user_id === null ? null : $people->get((int) $row->user_id);
            $name = $row->user_id === null
                ? trim((string) $row->guest_name)
                : trim(trim((string) ($person->first_name ?? '')) . ' ' . trim((string) ($person->last_name ?? '')));

            return (object) [
                'id' => (int) $row->id,
                'interview_id' => (int) $row->interview_id,
                'user_id' => $row->user_id === null ? null : (int) $row->user_id,
                'kind' => $row->user_id === null ? 'guest' : 'employee',
                'name' => $name !== '' ? $name : ($row->user_id === null ? 'A guest' : 'An interviewer'),
                'state' => (string) $row->state,
                'state_note' => $row->state_note,
                'state_at' => $row->state_at,
            ];
        })->values();
    }

    /**
     * One interview as the scorecard and the debrief need it: the columns of a listing plus its panel and organisation. Inside the organisation, not deleted, never `*` (HR's notes stay
     * where they are).
     */
    public static function scheduleRow(int $interviewId, int $tenantId): ?object
    {
        if ($interviewId <= 0 || $tenantId <= 0 || ! RecordSchema::hasTable(self::TABLE)) {
            return null;
        }

        $columns = array_merge(self::LISTING_COLUMNS, ['panel_id', 'sub_institute_id']);

        foreach (self::OPTIONAL_COLUMNS as $column) {
            if (RecordSchema::hasColumn(self::TABLE, $column)) {
                $columns[] = $column;
            }
        }

        $query = DB::table(self::TABLE)->where('id', $interviewId)->where('sub_institute_id', $tenantId);

        if (RecordSchema::hasColumn(self::TABLE, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->first($columns) ?: null;
    }

    /** The row of one employee on one interview (any state), or null. */
    public static function participantFor(int $interviewId, int $tenantId, int $userId): ?object
    {
        if ($interviewId <= 0 || $tenantId <= 0 || $userId <= 0 || ! self::tracked()) {
            return null;
        }

        return DB::table(self::PARTICIPANTS)
            ->where('interview_id', $interviewId)
            ->where('sub_institute_id', $tenantId)
            ->where('user_id', $userId)
            ->first() ?: null;
    }

    /**
     * The row of an employee who IS on this interview's list, made if it is not there yet (an interview from before the table, a list changed by a raw query) and brought back from
     * `removed` when the list names them. What a scorecard write calls first. Null when the host has no table or the person is not on the list.
     *
     * A person who is filing a scorecard NOW on an old interview that has no row yet gets an ACTIVE row (their intent is plain); the others of that interview stay as the backfill would have made them.
     *
     * @param  object|array<string, mixed>  $schedule  a row with at least `id`, `sub_institute_id` and `interviewer_id`
     */
    public static function ensureParticipant(object|array $schedule, int $userId): ?object
    {
        if (! self::tracked() || $userId <= 0 || ! self::userIsOn($schedule, $userId)) {
            return null;
        }

        $id = (int) (is_array($schedule) ? ($schedule['id'] ?? 0) : ($schedule->id ?? 0));
        $tenant = (int) (is_array($schedule) ? ($schedule['sub_institute_id'] ?? 0) : ($schedule->sub_institute_id ?? 0));

        if ($id <= 0 || $tenant <= 0) {
            return null;
        }

        $row = self::participantFor($id, $tenant, $userId);

        if ($row === null || $row->state === self::STATE_REMOVED) {
            self::sync($id, null, null, [$userId]);
            $row = self::participantFor($id, $tenant, $userId);
        }

        return $row;
    }

    /** Set one row's state (HR waives, a person says they did not attend, HR reopens). Tenant-scoped; returns whether a row changed. */
    public static function setState(int $participantId, int $tenantId, string $state, ?int $actorId, ?string $note = null): bool
    {
        if (! self::tracked() || ! in_array($state, self::STATES, true)) {
            return false;
        }

        $note = $note === null ? null : mb_substr(trim($note), 0, 191);

        return DB::table(self::PARTICIPANTS)
            ->where('id', $participantId)
            ->where('sub_institute_id', $tenantId)
            ->update(['state' => $state, 'state_note' => $note === '' ? null : $note, 'state_at' => now(), 'state_by' => $actorId, 'updated_at' => now()]) > 0;
    }

    /**
     * What state a person who is listed on an interview that had NO row would be given: `waived` ("before scorecards were tracked") when it ended more than the grace period ago, else active.
     * A schedule with no readable day is not "ended".
     *
     * @param  object|array<string, mixed>  $clock  the schedule's own `interview_date`, `time` and `duration`
     */
    public static function stateForOldInterview(object|array $clock, int $tenant, ?int $graceDays = null): string
    {
        $grace = $graceDays ?? InterviewPolicy::legacyGraceDays($tenant);

        return InterviewClock::endedMoreThanHoursAgo($clock, $tenant, $grace * 24) ? self::STATE_WAIVED : self::STATE_ACTIVE;
    }

    /**
     * The people of a list who exist in the organisation (any status, not deleted). Without a `tbluser` table (a test that has none) the list is taken as it stands.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function livePeople(int $tenant, array $ids): array
    {
        if ($ids === [] || ! RecordSchema::hasTable('tbluser')) {
            return $ids;
        }

        $found = DB::table('tbluser')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', $ids)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        // keep the order the list was written in
        return array_values(array_filter($ids, fn (int $id): bool => in_array($id, $found, true)));
    }

    /**
     * The schedule's id, organisation, raw list, the columns the clock reads, and whether it was made a moment ago; null when there is nothing to sync.
     *
     * @return array{0:int, 1:int, 2:mixed, 3:array<string, mixed>, 4:bool}|null
     */
    private static function scheduleFacts(object|int $schedule): ?array
    {
        if (is_int($schedule)) {
            $row = DB::table(self::TABLE)->where('id', $schedule)->first(['id', 'sub_institute_id', 'interviewer_id', 'interview_date', 'time', 'duration']);

            return $row === null || (int) $row->sub_institute_id <= 0
                ? null
                : [(int) $row->id, (int) $row->sub_institute_id, $row->interviewer_id, ['interview_date' => $row->interview_date, 'time' => $row->time, 'duration' => $row->duration], false];
        }

        // a model that was just saved: its attributes hold what was written (its "original" is not synced until after the saved event)
        $attributes = method_exists($schedule, 'getAttributes') ? $schedule->getAttributes() : get_object_vars($schedule);
        $id = (int) ($attributes['id'] ?? 0);
        $tenant = (int) ($attributes['sub_institute_id'] ?? 0);

        if ($id <= 0 || $tenant <= 0) {
            return null;
        }

        $isNew = (bool) ($schedule->wasRecentlyCreated ?? false);

        return [$id, $tenant, $attributes['interviewer_id'] ?? null, ['interview_date' => $attributes['interview_date'] ?? null, 'time' => $attributes['time'] ?? null, 'duration' => $attributes['duration'] ?? null], $isNew];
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
