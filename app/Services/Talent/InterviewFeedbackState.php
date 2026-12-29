<?php

namespace App\Services\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * THE ONE DEFINITION OF "FEEDBACK IS PENDING" (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4; plan, "One definition of pending feedback").
 *
 * There used to be two: the HR list said "the interview's status is not Completed" (so it held cancelled and future interviews) and the dashboard tile said "its day has passed and no feedback
 * row exists for the candidate and the job" (so one person's scorecard hid everybody else's missing one). Both are replaced by this, and so are the interviewer's own overdue flag and, later,
 * the reminders (slice S6):
 *
 *   A PERSON'S FEEDBACK ON AN INTERVIEW IS PENDING when
 *     - the person's row on the interview is `active` (not `did_not_attend`, `waived` or `removed`), and, for an employee, they are a live, ENABLED user of the organisation
 *       (`tbluser.status` is 1, never a word; not deleted), and
 *     - the interview is not cancelled (and not deleted), and
 *     - the interview HAS ENDED, in the organisation's own clock (App\Services\Talent\InterviewClock), and
 *     - there is no SUBMITTED scorecard of theirs (`talent_evaluation_form.submitted_at` set on the row of their `participant_id`). An old feedback row (no participant) is "author not
 *       recorded" and never counts as submitted.
 *   IT IS OVERDUE when it is pending and the interview ended more than InterviewPolicy::overdueAfterHours() (24) ago. "Overdue" is a time tier of the same definition, not another one.
 *
 * A person's FEEDBACK STATE (what a screen prints, whatever the clock says) is `submitted` when their scorecard is in, else `did_not_attend`, `waived` or `removed` as their row says, else
 * `pending` (an interview that is still to come reads `pending` as well: it is asked for, it is just not late). A person on an interview that has NO row (made before the table existed and
 * not yet through `talent:interviewers-backfill`) is `pending` and never overdue: nothing is tracked for them, so nothing can be late.
 *
 * ON A HOST THAT CANNOT SAY (it has not run the two wave 2 migrations, so there are no rows and no author on a scorecard) `ready()` is false and the callers keep the answer they always gave
 * (the HR list: status is not Completed; the dashboard: the day has passed and no feedback row for the candidate and the job). That fallback is documented where it lives
 * (feedbackController::getPendingFeedback and TalentDashboardController::actionItems) and is what keeps TalentDashboardCenterTest green.
 */
final class InterviewFeedbackState
{
    public const PENDING = 'pending';

    public const SUBMITTED = 'submitted';

    public const DID_NOT_ATTEND = 'did_not_attend';

    public const WAIVED = 'waived';

    public const REMOVED = 'removed';

    private const SCORECARDS = 'talent_evaluation_form';

    /** Can this host say who owes feedback? Both wave 2 migrations are needed: the rows, and the author and the submission on a scorecard. */
    public static function ready(): bool
    {
        return InterviewRoster::tracked()
            && RecordSchema::hasTable('tbluser')
            && RecordSchema::hasTable(self::SCORECARDS)
            && RecordSchema::hasColumn(self::SCORECARDS, 'participant_id')
            && RecordSchema::hasColumn(self::SCORECARDS, 'submitted_at');
    }

    /**
     * A person's own feedback state on a list of interviews: `[interview id => ['state' => ..., 'pending' => bool, 'overdue' => bool, 'participant_id' => int|null, 'tracked' => bool]]`.
     * Every id asked about is in the answer. A host that is not ready answers `pending` / not pending / not overdue for each (nothing is tracked).
     *
     * @param  list<int>  $interviewIds
     * @return array<int, array{state: string, pending: bool, overdue: bool, participant_id: int|null, tracked: bool}>
     */
    public static function forUser(int $tenant, int $userId, array $interviewIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $interviewIds), static fn (int $id): bool => $id > 0)));
        $untracked = ['state' => self::PENDING, 'pending' => false, 'overdue' => false, 'participant_id' => null, 'tracked' => false];
        $out = array_fill_keys($ids, $untracked);

        if ($ids === [] || $userId <= 0 || ! self::ready()) {
            return $out;
        }

        $mine = DB::table(InterviewRoster::PARTICIPANTS)->where('sub_institute_id', $tenant)->where('user_id', $userId)->whereIn('interview_id', $ids)->get(['id', 'interview_id', 'state'])->keyBy(fn (object $row): int => (int) $row->interview_id);

        if ($mine->isEmpty()) {
            return $out;
        }

        $submitted = self::submittedParticipantIds($mine->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $schedules = DB::table(InterviewRoster::TABLE)->where('sub_institute_id', $tenant)->whereIn('id', $mine->keys()->all())->get(['id', 'status', 'interview_date', 'time', 'duration', 'deleted_at'])->keyBy('id');
        $enabled = self::enabledUser($tenant, $userId);
        $now = CarbonImmutable::now();
        $overdueHours = InterviewPolicy::overdueAfterHours($tenant);

        foreach ($mine as $interviewId => $row) {
            $schedule = $schedules->get($interviewId);
            $state = isset($submitted[(int) $row->id]) ? self::SUBMITTED : self::stateWord((string) $row->state);
            $pending = false;
            $overdue = false;

            if ($state === self::PENDING && $schedule !== null && $enabled && empty($schedule->deleted_at) && InterviewRoster::statusKey($schedule->status) !== InterviewRoster::CANCELLED && InterviewClock::hasEnded($schedule, $tenant, $now)) {
                $pending = true;
                $overdue = InterviewClock::endedMoreThanHoursAgo($schedule, $tenant, $overdueHours, $now);
            }

            $out[(int) $interviewId] = ['state' => $state, 'pending' => $pending, 'overdue' => $overdue, 'participant_id' => (int) $row->id, 'tracked' => true];
        }

        return $out;
    }

    /** How many interviews a person owes feedback on right now (the number My Talent shows as "feedback due"): pending, whatever the interview's age. */
    public static function feedbackDueCount(int $tenant, int $userId): int
    {
        if (! self::ready() || $userId <= 0 || ! self::enabledUser($tenant, $userId)) {
            return 0;
        }

        $ids = DB::table(InterviewRoster::PARTICIPANTS)->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('state', InterviewRoster::STATE_ACTIVE)->pluck('interview_id')->map(fn ($id): int => (int) $id)->all();

        return count(array_filter(self::forUser($tenant, $userId, $ids), static fn (array $row): bool => $row['pending']));
    }

    /**
     * Every interview of an organisation that has a person whose feedback is pending, with who: the answer to "who still owes us a scorecard", for the HR list and the dashboard tile.
     *
     * `[interview id => ['interview' => the schedule row, 'pending' => list<['participant_id', 'user_id', 'name', 'kind', 'overdue']>]]`, soonest interview first. Null when this host
     * cannot say (see ready()): the caller then keeps its old answer.
     *
     * @return array<int, array{interview: object, pending: list<array{participant_id: int, user_id: int|null, name: string, kind: string, overdue: bool}>}>|null
     */
    public static function pendingByInterview(int $tenant): ?array
    {
        if (! self::ready() || $tenant <= 0) {
            return null;
        }

        $tomorrow = CarbonImmutable::now('UTC')->addDay()->toDateString();

        $query = DB::table(InterviewRoster::PARTICIPANTS . ' as p')
            ->join(InterviewRoster::TABLE . ' as s', 's.id', '=', 'p.interview_id')
            ->leftJoin('tbluser as u', function ($join) use ($tenant) {
                $join->on('u.id', '=', 'p.user_id')->where('u.sub_institute_id', '=', $tenant);
            })
            ->where('p.sub_institute_id', $tenant)
            ->where('s.sub_institute_id', $tenant)
            ->where('p.state', InterviewRoster::STATE_ACTIVE)
            ->where(function ($who) {
                // a guest (no user), or an employee who is a live, enabled person
                $who->whereNull('p.user_id')->orWhere(function ($employee) {
                    $employee->where('u.status', 1)->whereNull('u.deleted_at');
                });
            })
            ->where(fn ($status) => $status->whereNull('s.status')->orWhereRaw("LOWER(s.status) NOT IN ('cancelled', 'canceled')"))
            ->whereNotNull('s.interview_date')
            ->whereDate('s.interview_date', '<=', $tomorrow)
            ->whereNotExists(function ($scorecard) {
                $scorecard->select(DB::raw(1))->from(self::SCORECARDS . ' as f')->whereColumn('f.participant_id', 'p.id')->whereNotNull('f.submitted_at');

                if (RecordSchema::hasColumn(self::SCORECARDS, 'deleted_at')) {
                    $scorecard->whereNull('f.deleted_at');
                }
            })
            ->orderBy('s.interview_date')
            ->orderBy('s.time')
            ->orderBy('s.id')
            ->orderBy('p.id');

        if (RecordSchema::hasColumn(InterviewRoster::TABLE, 'deleted_at')) {
            $query->whereNull('s.deleted_at');
        }

        $rows = $query->get(['p.id as participant_id', 'p.user_id', 'p.guest_name', 'u.first_name', 'u.last_name', 's.id as interview_id', 's.applicant_id', 's.job_id', 's.panel_id', 's.round_no', 's.interview_date', 's.time', 's.duration', 's.status', 's.location']);

        $now = CarbonImmutable::now();
        $overdueHours = InterviewPolicy::overdueAfterHours($tenant);
        $out = [];

        foreach ($rows as $row) {
            if (! InterviewClock::hasEnded($row, $tenant, $now)) {
                continue;
            }

            $id = (int) $row->interview_id;
            $out[$id] ??= ['interview' => (object) [
                'id' => $id, 'applicant_id' => $row->applicant_id, 'job_id' => $row->job_id, 'panel_id' => $row->panel_id, 'round_no' => $row->round_no,
                'interview_date' => $row->interview_date, 'time' => $row->time, 'duration' => $row->duration, 'status' => $row->status, 'location' => $row->location,
            ], 'pending' => []];

            $name = $row->user_id === null ? trim((string) $row->guest_name) : trim(trim((string) $row->first_name) . ' ' . trim((string) $row->last_name));
            $out[$id]['pending'][] = [
                'participant_id' => (int) $row->participant_id,
                'user_id' => $row->user_id === null ? null : (int) $row->user_id,
                'name' => $name !== '' ? $name : ($row->user_id === null ? 'A guest' : 'An interviewer'),
                'kind' => $row->user_id === null ? 'guest' : 'employee',
                'overdue' => InterviewClock::endedMoreThanHoursAgo($row, $tenant, $overdueHours, $now),
            ];
        }

        return $out;
    }

    /** How many interviews have somebody whose feedback is pending (the dashboard tile). Null when this host cannot say. */
    public static function pendingInterviewCount(int $tenant): ?int
    {
        $pending = self::pendingByInterview($tenant);

        return $pending === null ? null : count($pending);
    }

    /**
     * Every participant of some interviews with their feedback state, for the HR list and the debrief: `[interview id => list<['id', 'name', 'kind', 'feedback_state', 'overdue']>]`.
     * A removed person is left out of the list (the HR screens show who is on the panel now); the debrief reads all rows through InterviewRoster::participantsOf().
     *
     * @param  list<int>  $interviewIds
     * @return array<int, list<array{id: int, name: string, kind: string, feedback_state: string, overdue: bool}>>
     */
    public static function participantsByInterview(int $tenant, array $interviewIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $interviewIds), static fn (int $id): bool => $id > 0)));

        if ($ids === [] || ! self::ready()) {
            return [];
        }

        $rows = DB::table(InterviewRoster::PARTICIPANTS)->where('sub_institute_id', $tenant)->whereIn('interview_id', $ids)->orderBy('id')->get(['id', 'interview_id', 'user_id', 'guest_name', 'state']);
        $submitted = self::submittedParticipantIds($rows->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $schedules = DB::table(InterviewRoster::TABLE)->where('sub_institute_id', $tenant)->whereIn('id', $ids)->get(['id', 'status', 'interview_date', 'time', 'duration'])->keyBy('id');
        $users = $rows->pluck('user_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $people = $users === [] || ! RecordSchema::hasTable('tbluser')
            ? collect()
            : DB::table('tbluser')->where('sub_institute_id', $tenant)->whereIn('id', $users)->get(['id', 'first_name', 'last_name', 'status', 'deleted_at'])->keyBy('id');
        $now = CarbonImmutable::now();
        $overdueHours = InterviewPolicy::overdueAfterHours($tenant);
        $out = array_fill_keys($ids, []);

        foreach ($rows as $row) {
            if ($row->state === InterviewRoster::STATE_REMOVED) {
                continue;
            }

            $schedule = $schedules->get((int) $row->interview_id);
            $person = $row->user_id === null ? null : $people->get((int) $row->user_id);
            $state = isset($submitted[(int) $row->id]) ? self::SUBMITTED : self::stateWord((string) $row->state);
            $alive = $row->user_id === null || ($person !== null && (int) $person->status === 1 && empty($person->deleted_at));
            $late = $state === self::PENDING && $alive && $schedule !== null
                && InterviewRoster::statusKey($schedule->status) !== InterviewRoster::CANCELLED
                && InterviewClock::endedMoreThanHoursAgo($schedule, $tenant, $overdueHours, $now);
            $name = $row->user_id === null ? trim((string) $row->guest_name) : trim(trim((string) ($person->first_name ?? '')) . ' ' . trim((string) ($person->last_name ?? '')));

            $out[(int) $row->interview_id][] = [
                'id' => (int) $row->id,
                'name' => $name !== '' ? $name : ($row->user_id === null ? 'A guest' : 'An interviewer'),
                'kind' => $row->user_id === null ? 'guest' : 'employee',
                'feedback_state' => $state,
                'overdue' => $late,
            ];
        }

        return $out;
    }

    /** The word a screen prints for a participant's stored state when no scorecard of theirs is in: an unknown word is "pending" (asked for, not yet given). */
    public static function stateWord(string $stored): string
    {
        return match ($stored) {
            InterviewRoster::STATE_DID_NOT_ATTEND => self::DID_NOT_ATTEND,
            InterviewRoster::STATE_WAIVED => self::WAIVED,
            InterviewRoster::STATE_REMOVED => self::REMOVED,
            default => self::PENDING,
        };
    }

    /**
     * The participants (row ids) among these that have a SUBMITTED scorecard: `[participant id => true]`. A scorecard with no `participant_id` (the 124 old rows) can never be in it.
     *
     * @param  list<int>  $participantIds
     * @return array<int, true>
     */
    public static function submittedParticipantIds(array $participantIds): array
    {
        if ($participantIds === [] || ! RecordSchema::hasTable(self::SCORECARDS) || ! RecordSchema::hasColumn(self::SCORECARDS, 'participant_id') || ! RecordSchema::hasColumn(self::SCORECARDS, 'submitted_at')) {
            return [];
        }

        $query = DB::table(self::SCORECARDS)->whereIn('participant_id', $participantIds)->whereNotNull('submitted_at');

        if (RecordSchema::hasColumn(self::SCORECARDS, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        $out = [];
        foreach ($query->pluck('participant_id') as $id) {
            $out[(int) $id] = true;
        }

        return $out;
    }

    /** Is this person a live, ENABLED user of the organisation? (`tbluser.status` is 1 / 0, never a word.) Without a user table nothing says otherwise. */
    private static function enabledUser(int $tenant, int $userId): bool
    {
        if (! RecordSchema::hasTable('tbluser')) {
            return true;
        }

        return DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->exists();
    }
}
