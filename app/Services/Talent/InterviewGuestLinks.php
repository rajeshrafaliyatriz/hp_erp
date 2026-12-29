<?php

namespace App\Services\Talent;

use App\Domain\Audit\Audit;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Domain\MasterSetup\TenantClock;
use App\Support\CandidateLink;
use App\Support\MailGate;
use App\Support\MailSender;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * THE OUTSIDE-GUEST DOOR: an interviewer who has no account of ours gets a LINK, an INTERVIEW ID and a PASSCODE (Talent interviewer programme, wave 3, 26 Dec 2026, slice S5; plan Pillar 3,
 * "Door 2"; the owner's decision of 26 Dec: no secret is ever in a URL, there is no token in the page address, and employees do NOT get this door: they have "My interviews").
 *
 * WHAT A GUEST IS. A row of `talent_interview_interviewers` with `user_id` NULL (slice S4's table: the guest columns were made there). The row is the guest's whole identity: name, e-mail, the
 * access id, a nonce, an expiry, a revoke time, a failed-attempt counter and a lock. `InterviewRoster::sync()` never touches it; the scorecard, the blind rule and "pending feedback" already
 * treat it like any other participant.
 *
 * THE THREE THINGS A GUEST HOLDS
 *   - the LINK            `<site>/interview?id=IV-XXXXXXXX` (CandidateLink::interview). Not a secret: it only prefills the ID.
 *   - the INTERVIEW ID    `IV-` and eight letters and digits from an alphabet with no 0, O, 1, I or L. Random, unique (`tii_access_uq`), not a secret.
 *   - the PASSCODE        eight symbols of the same alphabet, shown `ABCD-2KQ7`. THE ONLY SECRET, AND IT IS NEVER STORED: it is DERIVED,
 *                         HMAC-SHA256(app key, 'iv-guest|' . participant id . '|' . access id . '|' . nonce), so nothing secret is in the database, HR and the administrator can SEE it again
 *                         (passcodeFor), and "Make new details" (regenerate) is just a new nonce: the old passcode stops working at once. It is never written to a log, an audit line or a response
 *                         a guest can read. (Rotating the application key changes every passcode: HR then reads the new ones in Access details.)
 *
 * THE HARDENING THIS CLASS KEEPS (design report, section 2, the hardening list; the report's token is gone)
 *   - ONE failure for everything: an unknown ID, a wrong passcode, an expired, switched-off, locked or removed guest, a cancelled interview and a host that cannot say ALL come back as the same
 *     "no" (`resolve()` says `ok: false` and nothing else); the controller turns it into one status and one sentence (GENERIC_FAILURE). The passcode is derived and compared for an unknown ID too,
 *     so the work done does not tell a real ID from a made-up one.
 *   - 5 wrong passcodes for one ID lock it for 15 minutes (`failed_attempts`, `locked_until`); a correct passcode while locked is refused like any other; a lock that has run out is forgotten;
 *     a wrong try on an already locked ID is not counted (nobody can keep a real guest locked out by typing).
 *   - the access ends at the interview's END in the organisation's clock plus 3 days, or the organisation's own number of days (Master Setup > Interview rules, `guest_access_days`, read through
 *     InterviewPolicy::guestAccessDays()); it is extended when the interview is moved and never shortened, or ends earlier when HR switches it off.
 *   - what the e-mail holds: the date, the time, the place or meeting link, the organisation's name, the link, the ID and the passcode; NEVER the candidate's name, a score or the job title.
 *
 * WHAT IT IS NOT: it never changes an application's stage, never reads another interview, never settles anything. The scorecard itself is InterviewScorecardService, reached through
 * InterviewBrief::saveFor(); this class only decides WHO is let in.
 *
 * ON A HOST THAT HAS NOT RUN MIGRATION 2027_02_04_110000 (or has no application key) `ready()` is false: every HR action answers 409 with one plain sentence, and the public door answers the generic failure.
 */
class InterviewGuestLinks
{
    /** Every ID starts with this. */
    public const PREFIX = 'IV-';

    /** No 0, O, 1, I or L: 31 symbols that cannot be mistaken for each other when read aloud or typed from a phone. */
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const ID_LENGTH = 8;

    public const PASSCODE_LENGTH = 8;

    /** Wrong passcodes for one ID before it is locked, and for how long. */
    public const MAX_FAILED = 5;

    public const LOCK_MINUTES = 15;

    /** The access ends this many days after the interview ends, until an organisation says otherwise (Master Setup > Interview rules: InterviewPolicy::guestAccessDays() answers for each organisation). */
    public const DAYS_AFTER_END = InterviewPolicy::DEFAULT_GUEST_ACCESS_DAYS;

    /** `sendAccessMail()` kinds. */
    public const KIND_INVITE = 'invite';

    public const KIND_REMINDER = 'reminder';

    /** What HR sees of an access. */
    public const STATE_ACTIVE = 'active';

    public const STATE_LOCKED = 'locked';

    public const STATE_EXPIRED = 'expired';

    public const STATE_REVOKED = 'revoked';

    /** The one sentence a guest is ever told when the door does not open. */
    public const GENERIC_FAILURE = 'These details did not work, or the access has ended. Ask the hiring team for new ones.';

    /** What every HR action says on a host that cannot keep guests yet. */
    public const NOT_READY = 'This needs a database update that has not been applied yet.';

    public const NOT_A_GUEST = 'This person signs in with their own account.';

    public const HAS_ACCOUNT = 'This person has an account. Add them as an employee.';

    /** The columns read from a participant row. */
    private const COLUMNS = [
        'id', 'sub_institute_id', 'interview_id', 'user_id', 'guest_name', 'guest_email', 'access_id', 'passcode_nonce', 'access_expires_at', 'access_revoked_at', 'failed_attempts',
        'locked_until', 'last_opened_at', 'state', 'notified_at', 'reminders_sent', 'last_reminded_at', 'created_by',
    ];

    /** What an unknown ID is compared against, so a made-up ID costs the same work as a real one. */
    private const DUMMY_ID = 'IV-AAAAAAAA';

    private const DUMMY_NONCE = 'dummy-nonce-never-issued';

    // ---- can this host do it ------------------------------------------------------------------------------------------------------------------------------------

    /** The roster table with its guest columns is there and the application has a key to derive passcodes from. */
    public static function ready(): bool
    {
        return InterviewRoster::tracked()
            && RecordSchema::hasColumn(InterviewRoster::PARTICIPANTS, 'access_id')
            && RecordSchema::hasColumn(InterviewRoster::PARTICIPANTS, 'passcode_nonce')
            && self::appKey() !== '';
    }

    // ---- the codes ----------------------------------------------------------------------------------------------------------------------------------------------

    /** A fresh random ID: `IV-` and eight symbols, every symbol equally likely. */
    public static function newAccessId(): string
    {
        $id = '';

        for ($i = 0; $i < self::ID_LENGTH; $i++) {
            $id .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return self::PREFIX . $id;
    }

    /**
     * What a person typed as the ID, turned into the stored shape (`IV-ABCD2345`), or null when it cannot be one. Case, spaces and hyphens do not matter ("iv abcd 2345" and "IVABCD2345" are
     * the same ID); a missing `IV-` is added when exactly eight symbols were given.
     */
    public static function normaliseAccessId(mixed $raw): ?string
    {
        if (! is_string($raw) || strlen($raw) > 64) {
            return null;
        }

        $text = strtoupper(preg_replace('/[\s-]+/', '', $raw) ?? '');

        if (str_starts_with($text, 'IV')) {
            $text = substr($text, 2);
        }

        return strlen($text) === self::ID_LENGTH && self::onlyAlphabet($text) ? self::PREFIX . $text : null;
    }

    /** What a person typed as the passcode: the eight symbols, upper case, no spaces or hyphens; '' when it cannot be one. */
    public static function normalisePasscode(mixed $raw): string
    {
        if (! is_string($raw) || strlen($raw) > 64) {
            return '';
        }

        $text = strtoupper(preg_replace('/[\s-]+/', '', $raw) ?? '');

        return strlen($text) === self::PASSCODE_LENGTH && self::onlyAlphabet($text) ? $text : '';
    }

    /** "ABCD2KQ7" as it is shown: `ABCD-2KQ7`. */
    public static function formatPasscode(string $passcode): string
    {
        return strlen($passcode) === self::PASSCODE_LENGTH ? substr($passcode, 0, 4) . '-' . substr($passcode, 4) : $passcode;
    }

    /**
     * The passcode of a guest, as it is shown (`ABCD-2KQ7`): derived, never stored. Null when the row has no access (an employee, or access that was cleared) or the host has no key.
     */
    public function passcodeFor(object $participant): ?string
    {
        $accessId = (string) ($participant->access_id ?? '');
        $nonce = (string) ($participant->passcode_nonce ?? '');

        if ($accessId === '' || $nonce === '' || self::appKey() === '') {
            return null;
        }

        return self::formatPasscode(self::derive((int) $participant->id, $accessId, $nonce));
    }

    /**
     * The eight symbols of a passcode: HMAC-SHA256 over the participant, the ID and the nonce, read byte by byte. A byte of 248 or more is thrown away (248 = 8 x 31), so every one of the 31
     * symbols is equally likely; a second HMAC (with a counter) supplies more bytes in the rare case the first had too few. Deterministic: the same input always gives the same passcode.
     */
    private static function derive(int $participantId, string $accessId, string $nonce): string
    {
        $key = self::appKey();

        if ($key === '') {
            throw new \RuntimeException('The application key is not set, so guest passcodes cannot be made.');
        }

        $message = 'iv-guest|' . $participantId . '|' . $accessId . '|' . $nonce;
        $out = '';

        for ($round = 0; $round < 8 && strlen($out) < self::PASSCODE_LENGTH; $round++) {
            $bytes = hash_hmac('sha256', $round === 0 ? $message : $message . '|' . $round, $key, true);

            foreach (str_split($bytes) as $byte) {
                $value = ord($byte);

                if ($value >= 248) {
                    continue;
                }

                $out .= self::ALPHABET[$value % 31];

                if (strlen($out) === self::PASSCODE_LENGTH) {
                    break;
                }
            }
        }

        return $out;
    }

    // ---- who may come in ----------------------------------------------------------------------------------------------------------------------------------------

    /**
     * Do these details open the door? `ok` true only for an existing guest, with the right passcode, whose access is live (not switched off, not ended, not locked), on an interview that still
     * stands. EVERYTHING else is `ok: false` and says nothing more (the caller answers ONE sentence): `locked_now` is only for the audit line of the lock, never for the guest.
     *
     * The counters: a wrong passcode on a live ID counts (the fifth locks it for 15 minutes); a wrong passcode on an ID that is already locked, ended or switched off counts for nothing; a right
     * one clears the counter and notes the time it was opened.
     *
     * @return array{ok: bool, participant: object|null, schedule: object|null, locked_now: bool}
     */
    public function resolve(mixed $accessId, mixed $passcode): array
    {
        $none = ['ok' => false, 'participant' => null, 'schedule' => null, 'locked_now' => false];
        $id = self::normaliseAccessId($accessId);
        $given = self::normalisePasscode($passcode);

        if (! self::ready()) {
            return $none;
        }

        $row = $id === null ? null : DB::table(InterviewRoster::PARTICIPANTS)->where('access_id', $id)->whereNull('user_id')->first(self::COLUMNS);

        // The same work for a real ID and a made-up one: one lookup and one derived passcode compared in constant time.
        $expected = $row !== null && (string) $row->passcode_nonce !== ''
            ? self::derive((int) $row->id, (string) $row->access_id, (string) $row->passcode_nonce)
            : self::derive(0, self::DUMMY_ID, self::DUMMY_NONCE);
        $matches = $given !== '' && hash_equals($expected, $given);

        if ($row === null || (string) $row->passcode_nonce === '') {
            // an ID that is not there makes the same statements a wrong try on a real one makes, aimed at nothing: the answer should not be quicker for being made up
            $id === null ? null : $this->burn();

            return $none;
        }

        $now = CarbonImmutable::now('UTC');
        $row = $this->forgetOldLock($row, $now);
        $schedule = InterviewRoster::scheduleRow((int) $row->interview_id, (int) $row->sub_institute_id);
        $state = self::accessState($row, $schedule, $now);

        // Only a live ID counts what is tried against it: a locked, ended or switched-off one is out of reach whatever is typed.
        if ($state !== self::STATE_ACTIVE) {
            return $none;
        }

        if (! $matches) {
            $lockedNow = $this->countAWrongTry($row, $now);

            return ['ok' => false, 'participant' => null, 'schedule' => null, 'locked_now' => $lockedNow];
        }

        DB::table(InterviewRoster::PARTICIPANTS)->where('id', $row->id)->update(['failed_attempts' => 0, 'locked_until' => null, 'last_opened_at' => $now->format('Y-m-d H:i:s'), 'updated_at' => $now->format('Y-m-d H:i:s')]);
        $row->failed_attempts = 0;
        $row->locked_until = null;
        $row->last_opened_at = $now->format('Y-m-d H:i:s');

        return ['ok' => true, 'participant' => $row, 'schedule' => $schedule, 'locked_now' => false];
    }

    /**
     * The participant row of a guest session, if the guest still has the right to be there: the same checks a fresh `resolve()` makes, minus the passcode and the lock (a guest who has already
     * proved the passcode is not put out because somebody else guessed wrongly). Null for anything else.
     *
     * @return array{participant: object, schedule: object}|null
     */
    public function stillLive(int $participantId, string $nonceFragment): ?array
    {
        if ($participantId <= 0 || ! self::ready()) {
            return null;
        }

        $row = DB::table(InterviewRoster::PARTICIPANTS)->where('id', $participantId)->whereNull('user_id')->first(self::COLUMNS);

        if ($row === null || (string) $row->passcode_nonce === '' || ! hash_equals(InterviewGuestSession::fragmentOf((string) $row->passcode_nonce), $nonceFragment)) {
            return null;
        }

        $schedule = InterviewRoster::scheduleRow((int) $row->interview_id, (int) $row->sub_institute_id);
        $state = self::accessState($row, $schedule);

        return in_array($state, [self::STATE_ACTIVE, self::STATE_LOCKED], true) && $schedule !== null ? ['participant' => $row, 'schedule' => $schedule] : null;
    }

    /**
     * What HR is told about an access: `revoked` (switched off, or the person was taken off the interview), `expired` (the time has passed, the interview was cancelled or deleted, or the access
     * was cleared), `locked` (too many wrong passcodes, not yet 15 minutes ago), else `active`. The first that applies wins. `$schedule` null means "the caller found no such interview".
     */
    public static function accessState(object $participant, ?object $schedule = null, ?CarbonInterface $now = null): string
    {
        $now ??= CarbonImmutable::now('UTC');

        if ($participant->access_revoked_at !== null || (string) ($participant->state ?? '') === InterviewRoster::STATE_REMOVED) {
            return self::STATE_REVOKED;
        }

        if ((string) ($participant->access_id ?? '') === '' || $participant->access_expires_at === null || self::utc($participant->access_expires_at)->lessThanOrEqualTo($now)) {
            return self::STATE_EXPIRED;
        }

        if ($schedule === null || InterviewRoster::statusKey($schedule->status ?? null) === InterviewRoster::CANCELLED) {
            return self::STATE_EXPIRED;
        }

        if ($participant->locked_until !== null && self::utc($participant->locked_until)->greaterThan($now)) {
            return self::STATE_LOCKED;
        }

        return self::STATE_ACTIVE;
    }

    // ---- HR: add a guest, read, regenerate, switch off ------------------------------------------------------------------------------------------------------------

    /**
     * Add an outside guest to an interview: a participant row with no user, an ID, a nonce and an expiry. The name is 2 to 120 characters, the e-mail valid and at most 150, one guest per e-mail
     * per interview, and an e-mail that belongs to a live account of the organisation is refused ("Add them as an employee."). NEVER returns the passcode.
     *
     * @return array{ok: bool, status: int, code: string|null, message: string, data: array<string, mixed>}
     */
    public function addGuest(int $tenantId, int $interviewId, mixed $name, mixed $email, ?int $actorId): array
    {
        if (! self::ready()) {
            return $this->refuse(409, 'not_ready', self::NOT_READY);
        }

        $schedule = InterviewRoster::scheduleRow($interviewId, $tenantId);

        if ($schedule === null) {
            return $this->refuse(404, 'not_found', 'Interview not found.');
        }

        if (InterviewRoster::statusKey($schedule->status ?? null) === InterviewRoster::CANCELLED) {
            return $this->refuse(422, 'cancelled', 'This interview was cancelled, so a guest cannot be added to it.');
        }

        $clean = self::cleanName($name);

        if ($clean === null) {
            return $this->refuse(422, 'invalid_name', 'Enter the guest\'s name, between 2 and 120 characters.');
        }

        $address = self::cleanEmail($email);

        if ($address === null) {
            return $this->refuse(422, 'invalid_email', 'Enter a valid e-mail address, at most 150 characters.');
        }

        if ($this->hasLiveAccount($tenantId, $address)) {
            return $this->refuse(422, 'has_account', self::HAS_ACCOUNT);
        }

        // An interview made BEFORE the roster table has no row for its employees yet, and an interview that has any row at all is found by its rows alone: a guest's row on such an interview would
        // hide it from the employees on its list until the next save. So the employees' rows are brought in first, exactly as a save of the schedule would (a no-op for any other interview).
        try {
            InterviewRoster::sync($interviewId, $actorId);
        } catch (\Throwable $e) {
            report($e);
        }

        $existing = DB::table(InterviewRoster::PARTICIPANTS)->where('interview_id', $interviewId)->where('sub_institute_id', $tenantId)->where('guest_email', $address)->first(self::COLUMNS);

        if ($existing !== null) {
            return $this->refuse(422, 'already_added', 'This guest is already on this interview. Open their access details to send or change them.', ['participant_id' => (int) $existing->id]);
        }

        $now = now();
        $expires = $this->expiryFor($schedule, $tenantId, true);
        $id = null;

        for ($try = 0; $try < 8 && $id === null; $try++) {
            $accessId = self::newAccessId();

            try {
                $id = (int) DB::table(InterviewRoster::PARTICIPANTS)->insertGetId([
                    'sub_institute_id' => $tenantId, 'interview_id' => $interviewId, 'user_id' => null, 'guest_name' => $clean, 'guest_email' => $address,
                    'access_id' => $accessId, 'passcode_nonce' => self::newNonce(), 'access_expires_at' => $expires->format('Y-m-d H:i:s'), 'state' => InterviewRoster::STATE_ACTIVE,
                    'created_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
                ]);
            } catch (QueryException $e) {
                // the unique key on the ID (a clash: try another) or on the e-mail (somebody added the same guest a moment ago)
                if (DB::table(InterviewRoster::PARTICIPANTS)->where('interview_id', $interviewId)->where('guest_email', $address)->exists()) {
                    return $this->refuse(422, 'already_added', 'This guest is already on this interview. Open their access details to send or change them.');
                }

                if ($try === 7) {
                    throw $e;
                }
            }
        }

        $row = DB::table(InterviewRoster::PARTICIPANTS)->where('id', $id)->first(self::COLUMNS);
        $this->audit('recruitment.guest_interviewer_added', $tenantId, $interviewId, $actorId, ['participant_id' => $id, 'guest' => $clean]);

        return $this->done('Guest added.', ['participant' => $this->summary($row, $schedule)], 201);
    }

    /**
     * What HR sees in "Access details": the ID, the passcode, the expiry, the state and whether it was opened. EVERY call is a typed audit line (who looked, when), the passcode is shown to the
     * caller only: the controller is gated to administrators and HR and sends `Cache-Control: no-store`.
     *
     * @return array{ok: bool, status: int, code: string|null, message: string, data: array<string, mixed>}
     */
    public function reveal(int $tenantId, int $interviewId, int $participantId, ?int $actorId): array
    {
        $found = $this->guestOf($tenantId, $interviewId, $participantId);

        if (isset($found['error'])) {
            return $found['error'];
        }

        [$row, $schedule] = [$found['row'], $found['schedule']];
        $this->audit('recruitment.guest_access_viewed', $tenantId, $interviewId, $actorId, ['participant_id' => (int) $row->id, 'guest' => (string) $row->guest_name]);

        return $this->done('', ['access' => $this->details($row, $schedule)]);
    }

    /**
     * "Make new details": a new nonce, so the old passcode stops working at once (and every session opened with it). Failed tries and the lock are cleared. The expiry is kept, unless it has
     * already passed: then the guest has three more days from now (the guest's own sentence says "ask the hiring team for new ones", so new ones must open the door). A switched-off access is
     * switched on again by it: HR chose to make new details.
     *
     * @return array{ok: bool, status: int, code: string|null, message: string, data: array<string, mixed>}
     */
    public function regenerate(int $tenantId, int $interviewId, int $participantId, ?int $actorId): array
    {
        $found = $this->guestOf($tenantId, $interviewId, $participantId);

        if (isset($found['error'])) {
            return $found['error'];
        }

        [$row, $schedule] = [$found['row'], $found['schedule']];
        $now = CarbonImmutable::now('UTC');
        $expired = $row->access_expires_at === null || self::utc($row->access_expires_at)->lessThanOrEqualTo($now);
        $update = ['passcode_nonce' => self::newNonce(), 'failed_attempts' => 0, 'locked_until' => null, 'access_revoked_at' => null, 'updated_at' => $now->format('Y-m-d H:i:s')];

        // a cleared access (the sweep removes the ID long after the end) gets a new ID too
        if ((string) $row->access_id === '') {
            $update['access_id'] = $this->freshAccessId();
        }

        if ($expired) {
            $update['access_expires_at'] = $this->expiryFor($schedule, $tenantId, true)->format('Y-m-d H:i:s');
        }

        DB::table(InterviewRoster::PARTICIPANTS)->where('id', $row->id)->where('sub_institute_id', $tenantId)->update($update);
        $this->audit('recruitment.guest_access_regenerated', $tenantId, $interviewId, $actorId, ['participant_id' => (int) $row->id, 'guest' => (string) $row->guest_name]);

        $row = DB::table(InterviewRoster::PARTICIPANTS)->where('id', $row->id)->first(self::COLUMNS);

        return $this->done('New details made. The old ID and passcode no longer work together.', ['access' => $this->details($row, $schedule)]);
    }

    /**
     * "Switch off": the access ends now. Every session of this guest stops with it (a session is checked against the row on every call). Switching off twice changes nothing.
     *
     * @return array{ok: bool, status: int, code: string|null, message: string, data: array<string, mixed>}
     */
    public function revoke(int $tenantId, int $interviewId, int $participantId, ?int $actorId): array
    {
        $found = $this->guestOf($tenantId, $interviewId, $participantId);

        if (isset($found['error'])) {
            return $found['error'];
        }

        [$row, $schedule] = [$found['row'], $found['schedule']];

        if ($row->access_revoked_at === null) {
            DB::table(InterviewRoster::PARTICIPANTS)->where('id', $row->id)->where('sub_institute_id', $tenantId)->update(['access_revoked_at' => now(), 'updated_at' => now()]);
            $this->audit('recruitment.guest_access_revoked', $tenantId, $interviewId, $actorId, ['participant_id' => (int) $row->id, 'guest' => (string) $row->guest_name]);
            $row = DB::table(InterviewRoster::PARTICIPANTS)->where('id', $row->id)->first(self::COLUMNS);
        }

        return $this->done('Switched off. This guest can no longer open the interview.', ['access' => $this->details($row, $schedule)]);
    }

    /**
     * The interview was moved: every guest's access that is not switched off now lasts until the NEW end plus the organisation's days (3 until it says otherwise). It is only ever LENGTHENED (a move to an earlier day keeps what the guest
     * was promised). Called from the schedule model's write-through hook. Returns how many rows were lengthened; never throws.
     */
    public function extendFor(object|int $schedule): int
    {
        try {
            if (! self::ready()) {
                return 0;
            }

            $row = is_int($schedule)
                ? DB::table(InterviewRoster::TABLE)->where('id', $schedule)->first(['id', 'sub_institute_id', 'interview_date', 'time', 'duration'])
                : (object) (method_exists($schedule, 'getAttributes') ? $schedule->getAttributes() : get_object_vars($schedule));

            if ($row === null || (int) ($row->id ?? 0) <= 0 || (int) ($row->sub_institute_id ?? 0) <= 0) {
                return 0;
            }

            $tenant = (int) $row->sub_institute_id;
            $window = InterviewClock::window($row, $tenant);

            if ($window === null) {
                return 0;
            }

            $until = $window['end']->setTimezone('UTC')->addDays(InterviewPolicy::guestAccessDays($tenant));
            $count = 0;

            foreach (DB::table(InterviewRoster::PARTICIPANTS)->where('interview_id', (int) $row->id)->where('sub_institute_id', $tenant)->whereNull('user_id')->whereNull('access_revoked_at')->get(['id', 'access_expires_at']) as $guest) {
                if ($guest->access_expires_at === null || self::utc($guest->access_expires_at)->lessThan($until)) {
                    $count += DB::table(InterviewRoster::PARTICIPANTS)->where('id', $guest->id)->update(['access_expires_at' => $until->format('Y-m-d H:i:s'), 'updated_at' => now()]);
                }
            }

            return $count;
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * The participants of an HR list, with the guests' access said in two words each: `access_state` (active, locked, expired, revoked) and `opened` (the guest has used the door at least once).
     * Nothing secret and no e-mail. Employees and a host that cannot say are returned as they are.
     *
     * @param  array<int, list<array<string, mixed>>>  $byInterview  interview id => participants (each has `id` and `kind`)
     * @return array<int, list<array<string, mixed>>>
     */
    public static function decorate(int $tenantId, array $byInterview): array
    {
        $ids = [];

        foreach ($byInterview as $people) {
            foreach ($people as $person) {
                if (($person['kind'] ?? null) === 'guest') {
                    $ids[] = (int) $person['id'];
                }
            }
        }

        if ($ids === [] || ! self::ready()) {
            return $byInterview;
        }

        $rows = DB::table(InterviewRoster::PARTICIPANTS)->where('sub_institute_id', $tenantId)->whereIn('id', $ids)->get(self::COLUMNS)->keyBy('id');
        $schedules = [];

        foreach ($byInterview as $interviewId => $people) {
            foreach ($people as $index => $person) {
                $row = ($person['kind'] ?? null) === 'guest' ? $rows->get((int) $person['id']) : null;

                if ($row === null) {
                    continue;
                }

                $schedules[$interviewId] ??= InterviewRoster::scheduleRow((int) $interviewId, $tenantId);
                $byInterview[$interviewId][$index]['access_state'] = self::accessState($row, $schedules[$interviewId]);
                $byInterview[$interviewId][$index]['opened'] = $row->last_opened_at !== null;
            }
        }

        return $byInterview;
    }

    // ---- the e-mail ---------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * THE ONE PLACE A GUEST'S E-MAIL IS BUILT AND SENT (the details of the access: the link, the ID, the passcode). `$participant` is a row of `talent_interview_interviewers` (anything with the
     * row's `id`, or `participant_id`, will do: the authoritative row is read again). `$kind` is `invite` (the details, first time or again) or `reminder` (the same details after a short first
     * sentence asking for the feedback); only the subject and that sentence differ. `$force` false sends the details only if they were never e-mailed (a double click, a second worker, the
     * "add guest" and a retry cannot send twice); true sends again (HR's "Send e-mail", and every reminder).
     *
     * It NEVER THROWS and sends only what it can deliver: with the mail gate closed for the organisation, or when `CandidateLink::unreachableForCandidates()` says the page would not open for
     * a guest, or when the access is switched off or has ended, or the guest has no usable address, it sends nothing and says why in a plain sentence HR can read out (copy the details instead).
     * `notified_at` is set only after a real send of an invite. The text holds the date, the time, the place or the meeting link, the organisation's name, the link, the ID and the passcode, and never
     * the candidate's name, a score or the job title. The passcode is never written to a log.
     *
     * @return array{sent: bool, reason: ?string}
     */
    public function sendAccessMail(object $participant, bool $force = false, string $kind = self::KIND_INVITE): array
    {
        try {
            return $this->mail($participant, $force, $kind === self::KIND_REMINDER ? self::KIND_REMINDER : self::KIND_INVITE);
        } catch (\Throwable $e) {
            // never the message of an exception to a person, and never anything that could hold a passcode: the class of error is enough for a log
            Log::info('A guest interviewer e-mail could not be made', ['error' => get_class($e)]);

            return ['sent' => false, 'reason' => 'The e-mail could not be sent. Copy the details and send them yourself.'];
        }
    }

    /**
     * HR's button (and the moment a guest is added): send the details through sendAccessMail() and, only when a mail really went, write the typed line "the details were e-mailed" (who asked, to
     * which guest; never the address, never the passcode). Returns what sendAccessMail() returned.
     *
     * @return array{sent: bool, reason: ?string}
     */
    public function emailFor(object $participant, ?int $actorId, bool $force): array
    {
        $result = $this->sendAccessMail($participant, $force, self::KIND_INVITE);

        if ($result['sent']) {
            $row = DB::table(InterviewRoster::PARTICIPANTS)->where('id', (int) ($participant->id ?? $participant->participant_id ?? 0))->first(['id', 'sub_institute_id', 'interview_id', 'guest_name']);

            if ($row !== null) {
                $this->audit('recruitment.guest_access_emailed', (int) $row->sub_institute_id, (int) $row->interview_id, $actorId, ['participant_id' => (int) $row->id, 'guest' => (string) $row->guest_name]);
            }
        }

        return $result;
    }

    /**
     * THE SEAM: the only line that talks to a mail server. Throws when the server refuses. A test overrides this to see what would be sent, or to make it fail; production sends through the
     * organisation's own mailer, like every other Talent mail (CandidateInvitations::deliver).
     */
    protected function transmit(int $tenantId, string $to, string $subject, string $body): void
    {
        MailSender::mailer($tenantId, 'talent_recruitment')->raw($body, function ($message) use ($to, $subject) {
            $message->to($to)->subject($subject);
        });
    }

    /** @return array{sent: bool, reason: ?string} */
    private function mail(object $participant, bool $force, string $kind): array
    {
        $id = (int) ($participant->id ?? $participant->participant_id ?? 0);

        if ($id <= 0 || ! self::ready()) {
            return ['sent' => false, 'reason' => 'This guest was not found.'];
        }

        $row = DB::table(InterviewRoster::PARTICIPANTS)->where('id', $id)->whereNull('user_id')->first(self::COLUMNS);

        if ($row === null) {
            return ['sent' => false, 'reason' => 'This guest was not found.'];
        }

        $tenant = (int) $row->sub_institute_id;
        $schedule = InterviewRoster::scheduleRow((int) $row->interview_id, $tenant);
        $state = self::accessState($row, $schedule);

        if (in_array($state, [self::STATE_REVOKED, self::STATE_EXPIRED], true)) {
            return ['sent' => false, 'reason' => 'This guest\'s access has ended or been switched off, so nothing was sent. Make new details first.'];
        }

        $address = self::cleanEmail($row->guest_email);

        if ($address === null) {
            return ['sent' => false, 'reason' => 'This guest has no usable e-mail address, so nothing was sent. Copy the details and send them yourself.'];
        }

        if (! $force && $row->notified_at !== null) {
            return ['sent' => false, 'reason' => 'The details were already e-mailed.'];
        }

        if ($problem = CandidateLink::unreachableForCandidates()) {
            return ['sent' => false, 'reason' => $problem . ' The link would not open for a guest, so the e-mail is held back. Copy the details and send them yourself.'];
        }

        if (! MailGate::allowedForTenant($tenant)) {
            return ['sent' => false, 'reason' => 'E-mail is not switched on for this organisation, so nothing was sent. Copy the details and send them yourself.'];
        }

        // made BEFORE the seam is called: a fault in building the text is the caller's plain "could not be sent", not the mail server's
        $subject = $this->subject($kind, $schedule, $tenant);
        $body = $this->body($row, $schedule, $tenant, $kind);

        try {
            $this->transmit($tenant, $address, $subject, $body);
        } catch (\Throwable $e) {
            Log::info('A guest interviewer e-mail was not accepted', ['participant' => $id, 'error' => get_class($e)]);

            return ['sent' => false, 'reason' => 'The mail server did not accept the e-mail. Copy the details and send them yourself.'];
        }

        if ($kind === self::KIND_INVITE) {
            DB::table(InterviewRoster::PARTICIPANTS)->where('id', $id)->update(['notified_at' => now(), 'updated_at' => now()]);
        }

        return ['sent' => true, 'reason' => null];
    }

    private function subject(string $kind, ?object $schedule, int $tenant): string
    {
        $day = $this->dayWords($schedule);

        return $kind === self::KIND_REMINDER
            ? 'Reminder: your feedback for the interview' . ($day !== null ? ' on ' . $day : '')
            : 'Your interview' . ($day !== null ? ' on ' . $day : '') . ': details to open it';
    }

    /** The text of the mail. No candidate's name, no score, no job title: only what the guest needs to find the page and get in. */
    private function body(object $row, ?object $schedule, int $tenant, string $kind): string
    {
        $organisation = $this->organisationName($tenant);
        $name = trim((string) $row->guest_name);
        $day = $this->dayWords($schedule);
        $time = $schedule !== null ? InterviewRoster::clock($schedule->time ?? null) : null;
        $place = $schedule !== null ? trim((string) ($schedule->location ?? '')) : '';
        $meeting = $schedule !== null ? trim((string) ($schedule->meeting_link ?? '')) : '';
        $until = $row->access_expires_at !== null ? self::utc($row->access_expires_at)->setTimezone(TenantClock::timezone($tenant))->format('j M Y') : null;

        $lines = ['Hello ' . ($name !== '' ? $name : 'there') . ',', ''];
        $lines[] = $kind === self::KIND_REMINDER
            ? 'A short reminder: your feedback for the interview below has not been filed yet.'
            : ($organisation !== null ? $organisation . ' has asked you to take part in an interview as a guest interviewer.' : 'You have been asked to take part in an interview as a guest interviewer.');
        $lines[] = '';

        if ($day !== null) {
            $lines[] = 'Date: ' . $day . ($time !== null ? ' at ' . $time . ' (' . TenantClock::timezone($tenant) . ')' : '');
        }

        if ($place !== '') {
            $lines[] = 'Place: ' . $place;
        }

        if ($meeting !== '') {
            $lines[] = 'Meeting link: ' . $meeting;
        }

        $lines = array_merge($lines, [
            '',
            'Open this page, type the Interview ID and the passcode, and you will see what you need for the interview and a short form for your feedback:',
            CandidateLink::interview((string) $row->access_id),
            '',
            'Interview ID: ' . $row->access_id,
            'Passcode: ' . $this->passcodeFor($row),
            '',
            'The passcode works only with this ID.' . ($until !== null ? ' This access ends on ' . $until . '.' : ''),
            'Please do not forward this message: the details open the interview for whoever holds them.',
        ]);

        return implode("\n", $lines) . "\n";
    }

    private function dayWords(?object $schedule): ?string
    {
        $day = $schedule !== null ? InterviewRoster::day($schedule->interview_date ?? null) : null;

        return $day === null ? null : CarbonImmutable::parse($day)->format('j M Y');
    }

    /** The organisation's name for a page or a mail; null when this host has none on file. */
    public function organisationName(int $tenant): ?string
    {
        if (! RecordSchema::hasTable('institute_detail')) {
            return null;
        }

        $name = trim((string) DB::table('institute_detail')->where('sub_institute_id', $tenant)->value('organization_name'));

        return $name !== '' ? $name : null;
    }

    // ---- the parts ----------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The guest row of an interview, or the refusal to answer with: 404 when it is not in this organisation (or not on this interview), 422 for a person who signs in with their own account.
     *
     * @return array{row: object, schedule: object|null}|array{error: array{ok: bool, status: int, code: string|null, message: string, data: array<string, mixed>}}
     */
    public function guestOf(int $tenantId, int $interviewId, int $participantId): array
    {
        if (! self::ready()) {
            return ['error' => $this->refuse(409, 'not_ready', self::NOT_READY)];
        }

        $row = $participantId > 0
            ? DB::table(InterviewRoster::PARTICIPANTS)->where('id', $participantId)->where('interview_id', $interviewId)->where('sub_institute_id', $tenantId)->first(self::COLUMNS)
            : null;

        if ($row === null) {
            return ['error' => $this->refuse(404, 'not_found', 'Interview not found.')];
        }

        if ($row->user_id !== null) {
            return ['error' => $this->refuse(422, 'not_a_guest', self::NOT_A_GUEST)];
        }

        return ['row' => $row, 'schedule' => InterviewRoster::scheduleRow($interviewId, $tenantId)];
    }

    /**
     * What a chip needs: nothing secret. `access_state` and `opened` say where the guest stands; there is no e-mail and no passcode.
     *
     * @return array<string, mixed>
     */
    public function summary(object $row, ?object $schedule): array
    {
        return [
            'id' => (int) $row->id,
            'name' => trim((string) $row->guest_name) !== '' ? trim((string) $row->guest_name) : 'A guest',
            'kind' => 'guest',
            'access_state' => self::accessState($row, $schedule),
            'opened' => $row->last_opened_at !== null,
        ];
    }

    /**
     * Everything the "Access details" dialog shows: the ID, the passcode, the expiry, the state, when it was last opened and where the e-mail goes. For administrators and HR only (the route's gate).
     *
     * @return array<string, mixed>
     */
    public function details(object $row, ?object $schedule): array
    {
        return [
            'participant_id' => (int) $row->id,
            'name' => trim((string) $row->guest_name),
            'email' => trim((string) $row->guest_email),
            'access_id' => (string) $row->access_id !== '' ? (string) $row->access_id : null,
            'passcode' => $this->passcodeFor($row),
            'expires_at' => $row->access_expires_at !== null ? self::utc($row->access_expires_at)->toIso8601String() : null,
            'state' => self::accessState($row, $schedule),
            'last_opened_at' => $row->last_opened_at !== null ? self::utc($row->last_opened_at)->toIso8601String() : null,
            'locked_until' => $row->locked_until !== null && self::utc($row->locked_until)->greaterThan(CarbonImmutable::now('UTC')) ? self::utc($row->locked_until)->toIso8601String() : null,
            'emailed_at' => $row->notified_at !== null ? self::utc($row->notified_at)->toIso8601String() : null,
        ];
    }

    /** The end of the interview plus the organisation's days (3 until it says otherwise), in UTC. For a new guest never earlier than that many days from now; an undated interview is that many days from now. */
    private function expiryFor(?object $schedule, int $tenant, bool $atLeastFromNow): CarbonImmutable
    {
        $days = InterviewPolicy::guestAccessDays($tenant);
        $fromNow = CarbonImmutable::now('UTC')->addDays($days);
        $window = $schedule !== null ? InterviewClock::window($schedule, $tenant) : null;

        if ($window === null) {
            return $fromNow;
        }

        $end = $window['end']->setTimezone('UTC')->addDays($days);

        return $atLeastFromNow && $end->lessThan($fromNow) ? $fromNow : $end;
    }

    /** An ID nobody holds yet. */
    private function freshAccessId(): string
    {
        for ($try = 0; $try < 16; $try++) {
            $id = self::newAccessId();

            if (! DB::table(InterviewRoster::PARTICIPANTS)->where('access_id', $id)->exists()) {
                return $id;
            }
        }

        throw new \RuntimeException('No free interview ID could be made.');
    }

    /** A random nonce (24 letters and digits): what a new passcode is derived from. */
    private static function newNonce(): string
    {
        return bin2hex(random_bytes(12));
    }

    /**
     * For an ID that does not exist: the statements a wrong try on a live one costs (the interview, the counter, the counter read back), aimed at a row that is not there. Best effort and
     * said so: the lock itself (the fifth wrong try) and its audit line are not mirrored, and no code can promise equal time.
     */
    private function burn(): void
    {
        DB::table(InterviewRoster::TABLE)->where('id', 0)->first(['id']);
        DB::table(InterviewRoster::PARTICIPANTS)->where('id', 0)->where('failed_attempts', '<', 250)->increment('failed_attempts');
        DB::table(InterviewRoster::PARTICIPANTS)->where('id', 0)->value('failed_attempts');
    }

    /** A lock that has run out is forgotten, so the next wrong try is the first of a new run and not the sixth. */
    private function forgetOldLock(object $row, CarbonImmutable $now): object
    {
        if ($row->locked_until !== null && self::utc($row->locked_until)->lessThanOrEqualTo($now)) {
            DB::table(InterviewRoster::PARTICIPANTS)->where('id', $row->id)->update(['failed_attempts' => 0, 'locked_until' => null]);
            $row->failed_attempts = 0;
            $row->locked_until = null;
        }

        return $row;
    }

    /** Count one wrong passcode against a live ID; the fifth locks it. True when THIS try made the lock (the audit line is written once). */
    private function countAWrongTry(object $row, CarbonImmutable $now): bool
    {
        // one statement, so two wrong tries at the same moment are two counts
        DB::table(InterviewRoster::PARTICIPANTS)->where('id', $row->id)->where('failed_attempts', '<', 250)->increment('failed_attempts');
        $count = (int) DB::table(InterviewRoster::PARTICIPANTS)->where('id', $row->id)->value('failed_attempts');

        if ($count < self::MAX_FAILED) {
            return false;
        }

        // only the try that finds no lock sets it (a second one at the same moment finds it set and changes nothing)
        $set = DB::table(InterviewRoster::PARTICIPANTS)->where('id', $row->id)->whereNull('locked_until')
            ->update(['locked_until' => $now->addMinutes(self::LOCK_MINUTES)->format('Y-m-d H:i:s'), 'updated_at' => $now->format('Y-m-d H:i:s')]) > 0;

        if ($set) {
            $this->audit('recruitment.guest_access_locked', (int) $row->sub_institute_id, (int) $row->interview_id, null, ['participant_id' => (int) $row->id, 'guest' => (string) $row->guest_name]);
        }

        return $set;
    }

    private function hasLiveAccount(int $tenantId, string $address): bool
    {
        if (! RecordSchema::hasTable('tbluser')) {
            return false;
        }

        // "live" = enabled (status is 1 / 0, never a word) and not deleted; a login name can be an e-mail address too
        return DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->where(fn ($who) => $who->whereRaw('LOWER(TRIM(email)) = ?', [$address])->orWhereRaw('LOWER(TRIM(user_name)) = ?', [$address]))
            ->exists();
    }

    /** The name as it is kept: control characters out, runs of spaces made one, 2 to 120 characters; null when it is not one. */
    public static function cleanName(mixed $name): ?string
    {
        if (! is_string($name)) {
            return null;
        }

        $clean = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]/u', ' ', $name) ?? '') ?? '');
        $length = mb_strlen($clean);

        return $length >= 2 && $length <= 120 ? $clean : null;
    }

    /** The e-mail as it is kept (lower case, trimmed), or null when it is not a valid address of at most 150 characters. */
    public static function cleanEmail(mixed $email): ?string
    {
        if (! is_string($email)) {
            return null;
        }

        $clean = strtolower(trim($email));

        return $clean !== '' && strlen($clean) <= 150 && filter_var($clean, FILTER_VALIDATE_EMAIL) !== false ? $clean : null;
    }

    private static function onlyAlphabet(string $text): bool
    {
        return $text !== '' && strspn($text, self::ALPHABET) === strlen($text);
    }

    private static function appKey(): string
    {
        $key = config('app.key');

        return is_string($key) ? $key : '';
    }

    private static function utc(mixed $value): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $value, 'UTC');
    }

    /** One typed audit line, in the organisation of the interview: the guest's NAME, never the e-mail or the passcode. A null actor is "not signed in" (a guest, or the system). */
    private function audit(string $type, int $tenant, int $interviewId, ?int $actorId, array $facts, ?string $idempotency = null): void
    {
        try {
            $entry = Audit::event($type)->tenant($tenant)->subject('interview_schedule', $interviewId)->with($facts);
            $actorId !== null && $actorId > 0 ? $entry->actor($actorId) : $entry->anonymous();

            if ($idempotency !== null) {
                $entry->idempotency($idempotency);
            }

            $entry->write();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * The one line "a guest opened the brief", once per guest per day (the idempotency key is the guest and the day): the guest's name is the start of the sentence.
     */
    public function auditOpened(object $row): void
    {
        $this->audit('recruitment.guest_opened_brief', (int) $row->sub_institute_id, (int) $row->interview_id, null, ['participant_id' => (int) $row->id, 'guest' => (string) $row->guest_name], 'recruitment.guest_opened:' . (int) $row->id . ':' . now()->format('Y-m-d'));
    }

    /** @return array{ok: bool, status: int, code: string|null, message: string, data: array<string, mixed>} */
    private function refuse(int $status, string $code, string $message, array $data = []): array
    {
        return ['ok' => false, 'status' => $status, 'code' => $code, 'message' => $message, 'data' => $data];
    }

    /** @return array{ok: bool, status: int, code: string|null, message: string, data: array<string, mixed>} */
    private function done(string $message, array $data, int $status = 200): array
    {
        return ['ok' => true, 'status' => $status, 'code' => null, 'message' => $message, 'data' => $data];
    }
}
