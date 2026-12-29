<?php

namespace App\Services\Talent;

use App\Domain\Audit\Audit;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Domain\MasterSetup\TenantClock;
use App\Support\MailGate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * "YOUR SCORECARD IS WAITING": WHEN, TO WHOM AND HOW (Talent interviewer programme, wave 3, 26 Dec 2026, slice S6; design report section 4).
 *
 * WHO OWES A SCORECARD is not decided here. It is InterviewFeedbackState (slice S4): an active person (a live, enabled user, for an employee) on an interview that has ENDED in the organisation's
 * own clock, that is not cancelled, with no submitted scorecard. The sweep (`talent:interview-sweep`) and HR's "Remind" button both ask it, so the moment a scorecard is submitted, a person says they
 * did not attend, is excused or taken off the panel, or the interview is cancelled, they are no longer a person to remind. Nothing here is a second definition of "pending".
 *
 * WHEN IS A REMINDER DUE (the knobs are InterviewPolicy::reminders(), read from `config/talent_interviews.php`; nothing is written twice):
 *   - the first one, `first_after_minutes` (60) after the interview ENDED;
 *   - each later one, `repeat_every_hours` (24) after the last one (`last_reminded_at`);
 *   - never more than `max` (7) by the sweep (`reminders_sent`);
 *   - and only while the organisation's own clock is inside `window_start` .. `window_end` (08:00 to 20:00: from 08:00 up to, not including, 20:00). A reminder that falls due in the night waits for
 *     the morning; it is not lost.
 * HR's button ignores the hours and the cap (a person decided to ask) but never asks the same person twice inside `manual_nudge_hours` (6). It counts as a reminder: it moves `last_reminded_at` (the
 * next automatic one is a day later, not an hour later) and `reminders_sent`.
 *
 * HOW. An EMPLOYEE gets the event `talent.interview_feedback_due` (InterviewNotices::feedbackDue: the in-app notice is written by `events:react`). A GUEST gets the e-mail of
 * InterviewGuestLinks::sendAccessMail($row, true, 'reminder'), the ONE place a guest's mail is built; this class never builds or sends a mail of its own.
 *
 * THE COUNTERS (`reminders_sent`, `last_reminded_at`) MOVE ONLY AFTER A NOTICE WAS REALLY WRITTEN OR A MAIL REALLY ACCEPTED. A mail gate that is closed, a link that would not open, a mail server that
 * says no, an event that could not be written: nothing moves, so the reminder is tried again at the next sweep and is never lost. The bump is a compare-and-set on the count that was read, so two
 * runs at once move it once; and an employee's reminder carries the number of the reminder in its idempotency key, so a run that wrote the event and died before the bump is healed (the event is
 * found, not written again, and the counters catch up) instead of telling the person twice.
 *
 * WHAT THIS DOES NOT DO: settle an interview. In the new path NOBODY settles an interview (S4 report 6.D: a scorecard never changes `talent_interview_schedules.status`, and `advanceTo('Completed')`
 * lands the card in the Hired column by today's mapping, which the owner has not decided). The status is left alone.
 */
final class InterviewReminders
{
    /** A guest's access (`access_id`, `passcode_nonce`) is cleared this many days after `access_expires_at`. */
    public const CLEAR_ACCESS_AFTER_DAYS = 30;

    /** Why a person is not reminded now. */
    public const WHY_DUE = 'due';

    public const WHY_CAP = 'cap';

    public const WHY_NOT_YET = 'not_yet';

    public const WHY_OUTSIDE_HOURS = 'outside_hours';

    public const WHY_NO_END = 'no_end';

    private const MAIL_OFF = 'E-mail is off for this organisation, so the reminder was not sent. Copy the details instead.';

    // ---- the clock ----------------------------------------------------------------------------------------------------------------------------------------------

    /** Is the organisation's own clock inside the hours reminders may go out in? From the start, up to (not including) the end; a window that wraps midnight works; start = end means any hour. */
    public static function windowOpen(int $tenant, ?CarbonInterface $now = null): bool
    {
        $window = InterviewPolicy::reminders($tenant);
        $time = self::at($now)->setTimezone(TenantClock::timezone($tenant))->format('H:i');
        [$start, $end] = [$window['window_start'], $window['window_end']];

        if ($start === $end) {
            return true;
        }

        return $start < $end ? ($time >= $start && $time < $end) : ($time >= $start || $time < $end);
    }

    /**
     * Is a reminder due for this person on this interview NOW (asking only about the time and the count: that the person is pending at all is InterviewFeedbackState's to say)?
     *
     * @param  object|array<string, mixed>  $schedule  the interview's `interview_date`, `time` and `duration`
     * @return array{due: bool, why: string, ordinal: int, due_at: CarbonImmutable|null}
     */
    public static function state(object $participant, object|array $schedule, int $tenant, ?CarbonInterface $now = null): array
    {
        $settings = InterviewPolicy::reminders($tenant);
        $sent = max(0, (int) ($participant->reminders_sent ?? 0));
        $no = fn (string $why, ?CarbonImmutable $at = null): array => ['due' => false, 'why' => $why, 'ordinal' => $sent + 1, 'due_at' => $at];

        if ($sent >= $settings['max']) {
            return $no(self::WHY_CAP);
        }

        $window = InterviewClock::window($schedule, $tenant);

        if ($window === null) {
            return $no(self::WHY_NO_END);
        }

        $dueAt = $window['end']->addMinutes($settings['first_after_minutes']);
        $last = self::stored($participant->last_reminded_at ?? null);

        if ($last !== null) {
            $dueAt = max($dueAt, $last->addHours($settings['repeat_every_hours']));
        }

        if (self::at($now)->lessThan($dueAt)) {
            return $no(self::WHY_NOT_YET, $dueAt);
        }

        if (! self::windowOpen($tenant, $now)) {
            return $no(self::WHY_OUTSIDE_HOURS, $dueAt);
        }

        return ['due' => true, 'why' => self::WHY_DUE, 'ordinal' => $sent + 1, 'due_at' => $dueAt];
    }

    // ---- one organisation's pass (the sweep) -----------------------------------------------------------------------------------------------------------------------

    /**
     * Everyone in one organisation who owes a scorecard, sorted into: not yet due, outside the hours, at the cap, access ended (a guest), over the budget, and DUE; and (unless `$dryRun`) the due
     * ones reminded. `$budget` is the most reminders this pass may send. Writes nothing and sends nothing in a dry run. Never throws on a missing table (a host that cannot say answers zeros).
     *
     * @return array{pending: int, due: int, sent: int, held: int, failed: int, not_yet: int, outside_hours: int, capped: int, access_ended: int, limited: int, lines: list<string>}
     */
    public static function sweepTenant(int $tenant, bool $dryRun, int $budget, ?CarbonInterface $now = null): array
    {
        $out = ['pending' => 0, 'due' => 0, 'sent' => 0, 'held' => 0, 'failed' => 0, 'not_yet' => 0, 'outside_hours' => 0, 'capped' => 0, 'access_ended' => 0, 'limited' => 0, 'lines' => []];
        $byInterview = InterviewFeedbackState::pendingByInterview($tenant);

        if ($byInterview === null || $byInterview === []) {
            return $out;
        }

        $ids = [];
        foreach ($byInterview as $entry) {
            foreach ($entry['pending'] as $person) {
                $ids[] = (int) $person['participant_id'];
            }
        }

        $rows = DB::table(InterviewRoster::PARTICIPANTS)->where('sub_institute_id', $tenant)->whereIn('id', $ids)->get()->keyBy(fn (object $row): int => (int) $row->id);

        foreach ($byInterview as $interviewId => $entry) {
            foreach ($entry['pending'] as $person) {
                $out['pending']++;
                $row = $rows->get((int) $person['participant_id']);

                if ($row === null) {
                    continue;
                }

                $when = self::state($row, $entry['interview'], $tenant, $now);

                if (! $when['due']) {
                    match ($when['why']) {
                        self::WHY_CAP => $out['capped']++,
                        self::WHY_NOT_YET => $out['not_yet']++,
                        self::WHY_OUTSIDE_HOURS => $out['outside_hours']++,
                        default => null,
                    };

                    continue;
                }

                // a guest whose access has ended or been switched off cannot open the page the mail points at: nothing to remind them of until HR makes new details
                if ($row->user_id === null && self::guestAccessEnded($row, $entry['interview'], $now)) {
                    $out['access_ended']++;

                    continue;
                }

                if ($budget <= 0) {
                    $out['limited']++;

                    continue;
                }

                $out['due']++;
                $out['lines'][] = 'interview ' . $interviewId . ', participant ' . (int) $row->id . ' (' . ($row->user_id === null ? 'guest' : 'employee') . '), reminder ' . $when['ordinal'];

                if ($dryRun) {
                    $budget--;

                    continue;
                }

                // read the row again right before sending: another run may have just reminded this person
                $fresh = DB::table(InterviewRoster::PARTICIPANTS)->where('id', $row->id)->where('sub_institute_id', $tenant)->first();

                if ($fresh === null || ! self::state($fresh, $entry['interview'], $tenant, $now)['due']) {
                    $out['due']--;
                    array_pop($out['lines']);

                    continue;
                }

                $result = self::deliver($fresh, $entry['interview'], $tenant, 'sweep');

                if ($result['sent'] || $result['counted']) {
                    $out['sent']++;
                    $budget--;
                } elseif ($result['code'] === 'failed') {
                    $out['failed']++;
                } else {
                    $out['held']++;
                }
            }
        }

        return $out;
    }

    /** Has this guest's access ended, been switched off or been cleared? (InterviewGuestLinks says; a host without it has no guests to remind.) */
    private static function guestAccessEnded(object $row, object $schedule, ?CarbonInterface $now): bool
    {
        if (! class_exists(InterviewGuestLinks::class) || ! method_exists(InterviewGuestLinks::class, 'accessState')) {
            return false;
        }

        return in_array(InterviewGuestLinks::accessState($row, $schedule, $now), ['expired', 'revoked'], true);
    }

    // ---- one reminder -------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * Send ONE reminder to ONE person and, only if it really went, move the counters. `$source` is `sweep` (the number of the reminder is in the key) or `hr` (the six-hour bucket is).
     *
     * `sent` = a notice was written or a mail was accepted NOW. `counted` = the counters moved (true after a send, and also when the sweep finds the very same reminder already written and brings the
     * counters up to date without telling anybody twice). `code`: `sent`, `already`, `recent`, `mail_off`, `not_sent` (the guest mail said no, the reason is in the sentence), `failed`.
     *
     * @param  object|array<string, mixed>  $schedule
     * @return array{sent: bool, counted: bool, code: string, reason: ?string, channel: string}
     */
    public static function deliver(object $participant, object|array $schedule, int $tenant, string $source, ?int $actorId = null): array
    {
        $isGuest = $participant->user_id === null;
        $channel = $isGuest ? 'email' : 'app';
        $fail = static fn (string $code, ?string $reason): array => ['sent' => false, 'counted' => false, 'code' => $code, 'reason' => $reason, 'channel' => $channel];

        if ($isGuest) {
            $links = class_exists(InterviewGuestLinks::class) ? app(InterviewGuestLinks::class) : null;

            if ($links === null || ! method_exists($links, 'sendAccessMail')) {
                return $fail('not_sent', 'E-mail to guests is not available here, so the reminder was not sent. Copy the details instead.');
            }

            $answer = $links->sendAccessMail($participant, true, 'reminder');

            if (! ($answer['sent'] ?? false)) {
                return self::mailIsOpen($tenant)
                    ? $fail('not_sent', is_string($answer['reason'] ?? null) && $answer['reason'] !== '' ? $answer['reason'] : 'The reminder could not be sent. Copy the details instead.')
                    : $fail('mail_off', self::MAIL_OFF);
            }

            return self::counted($participant, $tenant, true, 'sent');
        }

        $hours = InterviewPolicy::reminders($tenant)['manual_nudge_hours'];
        $key = $source === 'hr'
            ? 'p' . (int) $participant->id . ':hr:' . intdiv(now()->getTimestamp(), $hours * 3600)
            : 'p' . (int) $participant->id . ':auto:' . ((int) $participant->reminders_sent + 1);

        $recorded = InterviewNotices::feedbackDue($schedule, $participant, $tenant, $key, $actorId);

        if ($recorded === InterviewNotices::FAILED) {
            return $fail('failed', 'The reminder could not be saved. Try again in a few minutes.');
        }

        if ($recorded === InterviewNotices::NO_TEMPLATE) {
            // the words of the notice are not installed yet (a database update): nothing was written and no counter moves, so the sweep writes it as soon as they are there
            return $fail('no_template', 'The wording of this notice is not installed on this server yet (a database update has not been applied), so nothing was written.');
        }

        if ($recorded === InterviewNotices::DUPLICATE) {
            // the sweep wrote this very reminder before and died before the bump: catch the counters up, tell nobody twice. For HR's button it means somebody just pressed it.
            return $source === 'hr' ? $fail('recent', self::recentSentence($hours)) : self::counted($participant, $tenant, false, 'already');
        }

        return self::counted($participant, $tenant, true, 'sent');
    }

    /** Move the counters (a compare-and-set on the count that was read, so two runs move it once) after a reminder really went. */
    private static function counted(object $participant, int $tenant, bool $sent, string $code): array
    {
        $moved = DB::table(InterviewRoster::PARTICIPANTS)
            ->where('id', (int) $participant->id)
            ->where('sub_institute_id', $tenant)
            ->where('reminders_sent', (int) ($participant->reminders_sent ?? 0))
            ->update(['reminders_sent' => DB::raw('reminders_sent + 1'), 'last_reminded_at' => now(), 'updated_at' => now()]);

        return ['sent' => $sent, 'counted' => $moved > 0, 'code' => $code, 'reason' => null, 'channel' => $participant->user_id === null ? 'email' : 'app'];
    }

    // ---- HR's "Remind" ------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * HR asks ONE person for their scorecard now. Returns null when there is no such interview or person in this organisation (the caller answers 404), else the answer.
     *
     * @return array{http: int, ok: bool, sent: bool, code: string, message: string, reason: ?string, channel: string|null}|null
     */
    public static function nudge(int $tenant, int $interviewId, int $participantId, int $actorId): ?array
    {
        $schedule = InterviewRoster::scheduleRow($interviewId, $tenant);
        $row = $schedule === null || ! InterviewRoster::tracked()
            ? null
            : DB::table(InterviewRoster::PARTICIPANTS)->where('id', $participantId)->where('interview_id', $interviewId)->where('sub_institute_id', $tenant)->first();

        if ($schedule === null || $row === null) {
            return null;
        }

        $refuse = static fn (int $http, string $code, string $message): array => ['http' => $http, 'ok' => false, 'sent' => false, 'code' => $code, 'message' => $message, 'reason' => $message, 'channel' => null];

        if (! InterviewFeedbackState::ready()) {
            return $refuse(409, 'not_ready', 'This needs a database update that has not been applied yet.');
        }

        // ONE definition of "owes a scorecard": the same list the sweep reads
        if (! self::isPending($tenant, $interviewId, (int) $row->id)) {
            return $refuse(422, 'not_due', self::whyNotPending($row, $schedule, $tenant));
        }

        $hours = InterviewPolicy::reminders($tenant)['manual_nudge_hours'];
        $last = self::stored($row->last_reminded_at ?? null);

        if ($last !== null && $last->greaterThan(CarbonImmutable::now()->subHours($hours))) {
            return $refuse(429, 'recent', self::recentSentence($hours));
        }

        $result = self::deliver($row, $schedule, $tenant, 'hr', $actorId);

        if ($result['code'] === 'recent') {
            return $refuse(429, 'recent', (string) $result['reason']);
        }

        if ($result['code'] === 'failed') {
            return $refuse(503, 'failed', (string) $result['reason']);
        }

        if (! $result['sent']) {
            // nothing was wrong with the request; the reminder just could not go (the e-mail is off, the link would not open, the mail server said no)
            return ['http' => 200, 'ok' => true, 'sent' => false, 'code' => $result['code'], 'message' => (string) $result['reason'], 'reason' => $result['reason'], 'channel' => $result['channel']];
        }

        // one typed line: who asked whom (the participant's number and the kind, never a name, an address or the words of a scorecard)
        Audit::event('recruitment.interviewer_reminded')
            ->tenant($tenant)->subject('interview_schedule', $interviewId)->actor($actorId > 0 ? $actorId : null)
            ->with(['participant_id' => (int) $row->id, 'kind' => $row->user_id === null ? 'guest' : 'employee'])
            ->write();

        return ['http' => 200, 'ok' => true, 'sent' => true, 'code' => 'sent', 'message' => 'Reminder sent.', 'reason' => null, 'channel' => $result['channel']];
    }

    /** Does this participant owe a scorecard right now, by THE one definition? */
    public static function isPending(int $tenant, int $interviewId, int $participantId): bool
    {
        foreach (InterviewFeedbackState::pendingByInterview($tenant)[$interviewId]['pending'] ?? [] as $person) {
            if ((int) $person['participant_id'] === $participantId) {
                return true;
            }
        }

        return false;
    }

    /** The plain reason a person owes nothing (for the sentence HR reads); only used once InterviewFeedbackState has said they are not pending. */
    private static function whyNotPending(object $row, object $schedule, int $tenant): string
    {
        $state = (string) $row->state;

        if ($state === InterviewRoster::STATE_REMOVED) {
            return 'This person is no longer on the panel.';
        }

        if ($state === InterviewRoster::STATE_WAIVED) {
            return 'This person was excused from giving feedback.';
        }

        if ($state === InterviewRoster::STATE_DID_NOT_ATTEND) {
            return 'This person said they did not attend.';
        }

        if (InterviewRoster::statusKey($schedule->status ?? null) === InterviewRoster::CANCELLED) {
            return 'This interview was cancelled, so no scorecard is due.';
        }

        if (isset(InterviewFeedbackState::submittedParticipantIds([(int) $row->id])[(int) $row->id])) {
            return 'This person has already submitted a scorecard.';
        }

        if (! InterviewClock::hasEnded($schedule, $tenant)) {
            return 'This interview has not finished yet, so no scorecard is due.';
        }

        return 'No scorecard is due from this person.';
    }

    /** Is e-mail open for this organisation? Only used to choose the SENTENCE HR reads when a guest's mail was not sent (the mail itself is InterviewGuestLinks'); a gate that cannot be read is closed. */
    private static function mailIsOpen(int $tenant): bool
    {
        try {
            return MailGate::allowedForTenant($tenant);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function recentSentence(int $hours): string
    {
        return $hours === 1 ? 'A reminder was sent less than an hour ago.' : 'A reminder was sent less than ' . $hours . ' hours ago.';
    }

    // ---- the guests' old access ---------------------------------------------------------------------------------------------------------------------------------

    /**
     * Clear what lets a guest open an interview ONCE it has been over for CLEAR_ACCESS_AFTER_DAYS (30) days after the access expired: `access_id` and `passcode_nonce` become NULL and nothing else on
     * the row changes (the name, the e-mail, the state, the scorecard, the counters all stay). Returns how many rows were (or, in a dry run, would be) cleared.
     */
    public static function clearOldGuestAccess(?int $tenant, bool $dryRun, int $limit = 500, ?CarbonInterface $now = null): int
    {
        if (! InterviewRoster::tracked() || ! RecordSchema::hasColumn(InterviewRoster::PARTICIPANTS, 'access_expires_at')) {
            return 0;
        }

        $before = self::at($now)->setTimezone('UTC')->subDays(self::CLEAR_ACCESS_AFTER_DAYS)->format('Y-m-d H:i:s');
        $query = DB::table(InterviewRoster::PARTICIPANTS)
            ->whereNull('user_id')
            ->whereNotNull('access_expires_at')
            ->where('access_expires_at', '<', $before)
            ->where(fn ($has) => $has->whereNotNull('access_id')->orWhereNotNull('passcode_nonce'))
            ->orderBy('id')
            ->limit(max(0, $limit));

        if ($tenant !== null) {
            $query->where('sub_institute_id', $tenant);
        }

        $ids = $query->pluck('id')->all();

        if ($ids === [] || $dryRun) {
            return count($ids);
        }

        return DB::table(InterviewRoster::PARTICIPANTS)->whereIn('id', $ids)->update(['access_id' => null, 'passcode_nonce' => null]);
    }

    // ---- small things -------------------------------------------------------------------------------------------------------------------------------------------

    private static function at(?CarbonInterface $now): CarbonImmutable
    {
        return $now === null ? CarbonImmutable::now() : CarbonImmutable::instance($now);
    }

    /** A DATETIME the application wrote (in its own timezone) as a moment; null when there is none. */
    private static function stored(mixed $value): ?CarbonImmutable
    {
        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($text, (string) config('app.timezone', 'UTC'));
        } catch (\Throwable) {
            return null;
        }
    }
}
