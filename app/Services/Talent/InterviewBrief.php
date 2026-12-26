<?php

namespace App\Services\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use App\Domain\MasterSetup\TenantClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * What an employee on an interview panel is given about an interview: "My interviews" (Talent interviewer programme, wave 1, 26 Dec 2026; plan Pillar 3, Door 1; design report section 3).
 *
 * THREE READS, ALL OF THEM THE CALLER'S OWN:
 *   - listFor()     the interviews the person is on, upcoming first (a row is the interview, the candidate's name, the role, the day and the time);
 *   - for()         ONE interview's brief: the interview's facts, the panel's names, and the candidate pack for the INTERVIEWER audience;
 *   - resumeLink()  a short-lived signed address of the candidate's resume, made from the application row on the server.
 *
 * "NOT YOURS" IS "NOT FOUND". Every read answers null both when the interview does not exist (or belongs to another organisation) and when the caller is not on it, so a stranger cannot learn
 * which interview numbers exist. The caller turns null into ONE 404 with ONE body.
 *
 * WHAT IS NOT HERE ON PURPOSE. The candidate's own information comes from `CandidatePack` (the single read model; its interviewer allow-list is the ONLY list of what an interviewer may see,
 * and it is not copied here). This class adds the INTERVIEW's facts and the panel's names, and takes two things OUT of what the pack says: the stored public address of the resume (an
 * interviewer opens the resume only through resumeLink(), never through a payload) and the reason and the decider of the shortlist decision (shown once the viewer's own scorecard is in, which
 * wave 2 brings). It never reads salary, e-mail, mobile, notes, tags, recruiter, consent, offers, or another interviewer's scorecard: it does not select those columns at all.
 *
 * WAVE 2 (slice S4, 26 Dec 2026): THE SCORECARD AND THE BLIND RULE. The places the brief always carried are now filled when the host can keep scorecards (both wave 2 migrations run):
 *   - `my_scorecard`  the form the person fills in for THIS interview (criteria, the five level words, the four recommendations, what they saved, whether they may still amend it);
 *   - `others`        the other interviewers' scorecards, and ONLY ONCE THE PERSON'S OWN IS SUBMITTED (InterviewPolicy::scorecardVisibility(): after_own by default). Until then it is a COUNT
 *                     (`submitted` of `total`), never a name and never a score. A person who said they did not attend, was excused or taken off the panel unlocks nothing. The rule lives HERE,
 *                     on the server, and is decided by the DOOR (this class is only ever the employee door) and not by the person's role: an HR person who is also on the panel is as blind as
 *                     anyone in their own "My interviews". HR reads every scorecard through debrief(), which is an HR route and a different door;
 *   - `feedback_state` and `overdue` (pending | submitted | did_not_attend | waived), from InterviewFeedbackState, the one definition.
 * The shortlist decision's reason and who decided it are given once the person's own scorecard is submitted (they are withheld before: the decision should not colour the rating).
 * A host that has not run the migrations gets `my_scorecard` null, `others` null and `feedback_state` "not_available_yet", exactly as in wave 1.
 */
class InterviewBrief
{
    /** A page of the list. */
    public const PER_PAGE = 30;

    /** What `feedback_state` says until the scorecard exists. */
    public const NOT_AVAILABLE_YET = 'not_available_yet';

    /** The disk resumes were uploaded to (public-read, see CareersController::apply) and the folder every writer of a resume uses. */
    public const RESUME_DISK = 'digitalocean';

    public const RESUME_FOLDER = 'public/hp_resume/';

    /** How long a resume address works. */
    public const RESUME_MINUTES = 5;

    private const APPLICATIONS = 'talent_job_applications';

    private const POSTINGS = 'talent_job_postings';

    /** The schedule columns a brief may read in addition to the listing ones, each only when this host has it (wave 2 adds them). `additional_notes` is HR's and is never read. */
    private const OPTIONAL_FACTS = InterviewRoster::OPTIONAL_COLUMNS;

    public function __construct(private readonly ?InterviewScorecardService $cards = null)
    {
    }

    private function cards(): InterviewScorecardService
    {
        return $this->cards ?? app(InterviewScorecardService::class);
    }

    // ---- the list ---------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The person's interviews, soonest upcoming first and then the earlier ones, newest first, one page at a time.
     *
     * @return array{interviews: list<array<string, mixed>>, page: int, per_page: int, total: int, has_more: bool, counts: array{upcoming: int, earlier: int}}
     */
    public function listFor(int $tenantId, int $userId, int $page = 1, string $search = ''): array
    {
        $page = max(1, $page);
        $rows = $this->rows($tenantId, $userId);

        $words = array_values(array_filter(preg_split('/\s+/', mb_strtolower(trim($search))) ?: [], fn (string $word): bool => $word !== ''));
        if ($words !== []) {
            $rows = array_values(array_filter($rows, function (array $row) use ($words): bool {
                $haystack = mb_strtolower($row['candidate_name'] . ' ' . ($row['job_title'] ?? ''));

                foreach ($words as $word) {
                    if (! str_contains($haystack, $word)) {
                        return false;
                    }
                }

                return true;
            }));
        }

        $upcoming = array_values(array_filter($rows, fn (array $row): bool => $row['group'] === 'upcoming'));
        $earlier = array_values(array_filter($rows, fn (array $row): bool => $row['group'] === 'earlier'));
        $counts = ['upcoming' => count($upcoming), 'earlier' => count($earlier)];

        // wave 2: how many of THESE rows (after the search) the person still owes a scorecard on; absent on a host that cannot say, so the wave 1 shape is unchanged there
        if (InterviewFeedbackState::ready()) {
            $counts['feedback_due'] = count(array_filter($rows, fn (array $row): bool => ($row['feedback_due'] ?? false) === true));
        }

        // the soonest first for what is still to come, the most recent first for what is behind
        $order = fn (array $a, array $b): int => [$a['date'] ?? '9999-99-99', $a['time'] ?? '99:99', $a['interview_id']] <=> [$b['date'] ?? '9999-99-99', $b['time'] ?? '99:99', $b['interview_id']];
        usort($upcoming, $order);
        usort($earlier, fn (array $a, array $b): int => $order($b, $a));

        $all = array_merge($upcoming, $earlier);
        $slice = array_slice($all, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        return [
            'interviews' => $slice,
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'total' => count($all),
            'has_more' => $page * self::PER_PAGE < count($all),
            'counts' => $counts,
        ];
    }

    /** How many interviews the person still has to come (not cancelled, not finished): the one number the My Talent summary shows. The same rows as the list, so the two cannot disagree. */
    public function upcomingCount(int $tenantId, int $userId): int
    {
        return count(array_filter($this->rows($tenantId, $userId), fn (array $row): bool => $row['group'] === 'upcoming'));
    }

    // ---- one interview ----------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The brief of one interview, or null when there is no such interview for this person (it does not exist, it belongs to another organisation, or the person is not on it).
     *
     * @return array<string, mixed>|null
     */
    public function for(int $interviewId, int $tenantId, int $userId): ?array
    {
        $schedule = $this->mySchedule($interviewId, $tenantId, $userId);
        $applicationId = $schedule ? (int) $schedule->applicant_id : 0;

        if ($schedule === null || $applicationId <= 0) {
            return null;
        }

        $pack = app(CandidatePack::class)->for($applicationId, $tenantId, CandidatePack::INTERVIEWER, $userId);

        // null = the application is not in this organisation (or is gone): there is nothing to brief on
        if ($pack === null) {
            return null;
        }

        // Fail closed: a pack that says it was built for somebody else is never handed to an interviewer.
        if (isset($pack['audience']) && $pack['audience'] !== CandidatePack::INTERVIEWER) {
            throw new \UnexpectedValueException('The candidate pack was not built for the interviewer audience.');
        }

        $viewer = $this->viewer($schedule, $tenantId, $userId, $pack);

        return [
            'interview' => $this->facts($schedule, $tenantId, $userId),
            'candidate_pack' => $this->narrowed($pack, $viewer['own_submitted'] ? $this->decider($applicationId, $tenantId) : null),
            'my_scorecard' => $viewer['form'],
            'others' => $viewer['others'],
            'feedback_state' => $viewer['feedback_state'],
        ];
    }

    // ---- the outside guest's brief (wave 3, slice S5) -------------------------------------------------------------------------------------------------------------------

    /**
     * THE BRIEF OF ONE INTERVIEW FOR AN OUTSIDE GUEST (the public door, App\Http\Controllers\talent\InterviewGuestController). The caller has already proved who the guest is (the ID and the
     * passcode, or a live session): this takes the guest's participant row and answers about THAT row's interview and no other.
     *
     * The same narrowing as an employee's brief (the pack's allow-list is the only list of what an interviewer may see: the stored resume address, the reason and the decider of the shortlist
     * decision, and the hiring side's status words are taken out), and then three more things only a guest gets: the shortlist decision's reason and decider are NEVER given (not even after the
     * guest's own scorecard), the candidate's other interviews are left out (only this interview is listed), and the others' scorecards are never opened (`others` is the count and nothing else:
     * the blind rule with `$guest = true`). The panel is names only. There is no e-mail, no mobile number, no salary, no HR note, no `additional_notes`, nobody else's scorecard, no other candidate.
     *
     * Null when the interview or the participant is not found in this organisation, the row is not a guest, or the application is gone.
     *
     * @return array<string, mixed>|null
     */
    public function forParticipant(int $interviewId, int $tenantId, int $participantId): ?array
    {
        $schedule = InterviewRoster::scheduleRow($interviewId, $tenantId);
        $participant = $schedule ? $this->participantOf($participantId, $interviewId, $tenantId) : null;
        $applicationId = $schedule ? (int) $schedule->applicant_id : 0;

        if ($schedule === null || $participant === null || $participant->user_id !== null || $applicationId <= 0) {
            return null;
        }

        // a guest has no person number: the pack marks no interview as theirs and the narrowing below lists only this one
        $pack = app(CandidatePack::class)->for($applicationId, $tenantId, CandidatePack::INTERVIEWER, null);

        if ($pack === null) {
            return null;
        }

        // Fail closed, as for an employee.
        if (isset($pack['audience']) && $pack['audience'] !== CandidatePack::INTERVIEWER) {
            throw new \UnexpectedValueException('The candidate pack was not built for the interviewer audience.');
        }

        $facts = $this->facts($schedule, $tenantId, 0);
        $facts['panel'] = $this->guestPanel($schedule, $tenantId, $participant);
        $viewer = $this->guestViewer($schedule, $tenantId, $participant, $pack);

        // the decision's reason and decider stay out for a guest (narrowed() is given no decider)
        $narrowed = $this->narrowed($pack, null);
        $narrowed['interviews'] = [['interview_no' => $facts['interview_no'], 'date' => $facts['date'], 'time' => $facts['time'], 'status' => $facts['status'], 'is_mine' => true]];

        if (isset($narrowed['verdict']) && is_array($narrowed['verdict'])) {
            unset($narrowed['verdict']['reason']);
        }

        return [
            'interview' => $facts,
            'candidate_pack' => $narrowed,
            'my_scorecard' => $viewer['form'],
            'others' => $viewer['others'],
            'feedback_state' => $viewer['feedback_state'],
        ];
    }

    /**
     * A guest's own scorecard, as the same call an employee's goes through: by the participant's row. `$typist` is 0 (the guest is not a user), so the line the service writes has no actor and
     * `entered_by` stays empty. Null when the participant is not found on this interview.
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}|null
     */
    public function saveAsGuest(int $interviewId, int $tenantId, int $participantId, array $input, bool $submit): ?array
    {
        if (! InterviewFeedbackState::ready()) {
            return ['ok' => false, 'status' => 409, 'code' => 'not_ready', 'message' => InterviewScorecardService::NOT_READY, 'changed' => false, 'scorecard' => null];
        }

        return $this->saveFor($interviewId, $tenantId, $participantId, 0, $input, $submit);
    }

    /** "I did not attend" (`$attended` false) or "I did attend after all" for a guest's participant row. Null when the participant is not found on this interview. */
    public function attendanceAsGuest(int $interviewId, int $tenantId, int $participantId, bool $attended): ?array
    {
        $schedule = InterviewRoster::scheduleRow($interviewId, $tenantId);
        $participant = $schedule ? $this->participantOf($participantId, $interviewId, $tenantId) : null;

        if ($schedule === null || $participant === null || $participant->user_id !== null) {
            return null;
        }

        if (! InterviewFeedbackState::ready()) {
            return ['ok' => false, 'status' => 409, 'code' => 'not_ready', 'message' => InterviewScorecardService::NOT_READY, 'changed' => false, 'scorecard' => null];
        }

        return $this->cards()->attendance($tenantId, $schedule, $participant, $attended, 0);
    }

    /**
     * The guest's side of the brief: the form, the others (a count: a guest never reads another interviewer's scorecard), where they stand. `$pack` is the pack already built (so the criteria are
     * read from it, once).
     *
     * @param  array<string, mixed>  $pack
     * @return array{form: array<string, mixed>|null, others: array<string, mixed>|null, feedback_state: string}
     */
    private function guestViewer(object $schedule, int $tenantId, object $participant, array $pack): array
    {
        if (! InterviewFeedbackState::ready()) {
            return ['form' => null, 'others' => null, 'feedback_state' => self::NOT_AVAILABLE_YET];
        }

        $interviewId = (int) $schedule->id;
        $submitted = InterviewFeedbackState::submittedParticipantIds([(int) $participant->id]);
        $state = isset($submitted[(int) $participant->id]) ? InterviewFeedbackState::SUBMITTED : InterviewFeedbackState::stateWord((string) $participant->state);
        $due = $state === InterviewFeedbackState::PENDING
            && InterviewRoster::statusKey($schedule->status ?? null) !== InterviewRoster::CANCELLED
            && InterviewClock::hasEnded($schedule, $tenantId);
        $late = $due && InterviewClock::endedMoreThanHoursAgo($schedule, $tenantId, InterviewPolicy::overdueAfterHours($tenantId));
        $form = $this->cards()->form($tenantId, $schedule, $participant, null, $pack) + ['feedback_due' => $due, 'overdue' => $late];

        return ['form' => $form, 'others' => $this->others($interviewId, $tenantId, $participant, false, true), 'feedback_state' => $state];
    }

    /**
     * Who is on the panel, by display name: the employees (live, enabled people of the organisation, as an employee's brief lists them) and the other guests who are still on it. The guest
     * themselves is marked. Names only, nothing about anybody else's access.
     *
     * @return list<array{name: string, is_me: bool}>
     */
    private function guestPanel(object $schedule, int $tenantId, object $participant): array
    {
        return $this->withGuests($this->panel($schedule, $tenantId, 0), $schedule, $tenantId, (int) $participant->id);
    }

    /**
     * The panel with the guests who are still on the interview added by name, after the employees. `$meParticipantId` marks the guest who is looking (the guest door); an employee's brief passes
     * null and nobody among the guests is "you". Names only: nothing about anybody's access or e-mail.
     *
     * @param  list<array{name: string, is_me: bool}>  $panel
     * @return list<array{name: string, is_me: bool}>
     */
    private function withGuests(array $panel, object $schedule, int $tenantId, ?int $meParticipantId): array
    {
        foreach (InterviewRoster::participantsOf((int) $schedule->id, $tenantId) as $person) {
            if ($person->kind === 'guest' && $person->state !== InterviewRoster::STATE_REMOVED) {
                $panel[] = ['name' => $person->name, 'is_me' => $meParticipantId !== null && (int) $person->id === $meParticipantId];
            }
        }

        return $panel;
    }

    // ---- the scorecard (wave 2) -----------------------------------------------------------------------------------------------------------------------------------

    /**
     * Save the person's scorecard as a draft. Null when there is no such interview for this person (the same not-found as for()); else the service's answer
     * (`ok`, `status` (the HTTP code), `message`, `scorecard`: the form as it stands). The row of the person is made if the interview pre-dates the table.
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}|null
     */
    public function saveScorecard(int $interviewId, int $tenantId, int $userId, array $input): ?array
    {
        return $this->actAs($interviewId, $tenantId, $userId, fn (object $schedule, object $participant): array => $this->cards()->save($tenantId, $schedule, $participant, $input, $userId, false));
    }

    /**
     * Submit the person's scorecard (the body, if any, is saved first). Null = not found; else the service's answer.
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}|null
     */
    public function submitScorecard(int $interviewId, int $tenantId, int $userId, array $input): ?array
    {
        return $this->actAs($interviewId, $tenantId, $userId, fn (object $schedule, object $participant): array => $this->cards()->save($tenantId, $schedule, $participant, $input, $userId, true));
    }

    /**
     * "I did not attend" (`$attended` false) or "I did attend" (true). Null = not found; else the service's answer.
     *
     * @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}|null
     */
    public function attendance(int $interviewId, int $tenantId, int $userId, bool $attended): ?array
    {
        return $this->actAs($interviewId, $tenantId, $userId, fn (object $schedule, object $participant): array => $this->cards()->attendance($tenantId, $schedule, $participant, $attended, $userId));
    }

    /**
     * HR files a scorecard FOR a person on the panel (the old POST /evaluation with an `interview_id` and a `participant_id`): the person is the author, HR is the typist (`entered_by`).
     * Null when the interview or the participant is not found in this organisation.
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}|null
     */
    public function saveFor(int $interviewId, int $tenantId, int $participantId, int $typistId, array $input, bool $submit): ?array
    {
        $schedule = InterviewRoster::scheduleRow($interviewId, $tenantId);
        $participant = $schedule ? $this->participantOf($participantId, $interviewId, $tenantId) : null;

        if ($schedule === null || $participant === null) {
            return null;
        }

        // the audit line names who DID it (the typist); the participant is the author of the scorecard and travels as a fact. A typist of 0 is an outside guest filing their own scorecard
        // (slice S5): nobody typed it for them, so `entered_by` stays empty instead of holding a person number that is nobody's.
        return $this->cards()->save($tenantId, $schedule, $participant, $input, $typistId, $submit, $typistId > 0 ? $typistId : null);
    }

    /**
     * The viewer's side of the brief: their participant row (a stand-in for an interview that has none yet), the form, the others, their feedback state. `$pack` is the pack the brief
     * already built (the criteria are read from it, so it is built once per brief).
     *
     * @param  array<string, mixed>|null  $pack
     * @return array{form: array<string, mixed>|null, others: array<string, mixed>|null, feedback_state: string, own_submitted: bool}
     */
    private function viewer(object $schedule, int $tenantId, int $userId, ?array $pack = null): array
    {
        if (! InterviewFeedbackState::ready()) {
            return ['form' => null, 'others' => null, 'feedback_state' => self::NOT_AVAILABLE_YET, 'own_submitted' => false];
        }

        $interviewId = (int) $schedule->id;
        $mine = InterviewRoster::participantFor($interviewId, $tenantId, $userId);
        // an interview made before the table has no row for the person yet: they are asked as anyone is, and the row is made the moment they save
        $participant = $mine ?? (object) ['id' => 0, 'interview_id' => $interviewId, 'user_id' => $userId, 'state' => InterviewRoster::STATE_ACTIVE];
        $state = InterviewFeedbackState::forUser($tenantId, $userId, [$interviewId])[$interviewId] ?? ['state' => InterviewFeedbackState::PENDING, 'overdue' => false];
        // where the person stands, beside the form it belongs to: due (the interview is over and nothing of theirs is in) and overdue (it ended more than a day ago)
        $form = $this->cards()->form($tenantId, $schedule, $participant, $userId, $pack) + ['feedback_due' => (bool) ($state['pending'] ?? false), 'overdue' => (bool) ($state['overdue'] ?? false)];
        $ownSubmitted = $form['status'] === 'submitted' && (string) $participant->state === InterviewRoster::STATE_ACTIVE;

        return [
            'form' => $form,
            'others' => $this->others($interviewId, $tenantId, $mine, $ownSubmitted),
            'feedback_state' => $state['state'],
            'own_submitted' => $ownSubmitted,
        ];
    }

    /**
     * THE BLIND RULE. What the person may know of the OTHER interviewers' scorecards.
     *
     * Always a count: `submitted` of `total` (the people who are asked for a scorecard: rows that are active). The scorecards themselves (`scorecards`, each with the author's name, the overall,
     * every rating and the texts) only when `visible`, which is true when
     *   - the policy is `always`, or
     *   - the policy is `after_own` (the default) AND the person's OWN scorecard is submitted AND they are an active participant. `$ownSubmitted` is that, decided by the caller; a person who
     *     did not attend, was excused or was taken off the panel can have none, so they never unlock anything.
     * Policy `never` shows nobody's, ever. An outside guest (slice S5) passes `$guest = true` and never sees others'.
     * A removed person's scorecard is not shown to the panel (it stays with HR). Drafts are never shown to anyone but their author.
     *
     * @param  object|null  $mine  the viewer's own row, if they have one
     * @return array<string, mixed>
     */
    public function others(int $interviewId, int $tenantId, ?object $mine, bool $ownSubmitted, bool $guest = false): array
    {
        $participants = InterviewRoster::participantsOf($interviewId, $tenantId);
        $submitted = InterviewFeedbackState::submittedParticipantIds($participants->pluck('id')->all());
        $expected = $participants->filter(fn (object $row): bool => $row->state === InterviewRoster::STATE_ACTIVE);
        $policy = InterviewPolicy::scorecardVisibility($tenantId);
        $visible = ! $guest && match ($policy) {
            InterviewPolicy::ALWAYS => true,
            InterviewPolicy::NEVER => false,
            default => $ownSubmitted,
        };

        $out = [
            'visible' => $visible,
            'submitted' => $expected->filter(fn (object $row): bool => isset($submitted[$row->id]))->count(),
            'total' => $expected->count(),
        ];

        if (! $visible) {
            return $out;
        }

        $rows = $this->cards()->rowsOf($interviewId, $tenantId);
        $words = app(\App\Services\Competency\ProficiencyWords::class)->words($tenantId);
        $cards = [];

        foreach ($participants as $person) {
            if (($mine !== null && (int) $person->id === (int) $mine->id) || $person->state === InterviewRoster::STATE_REMOVED || ! isset($submitted[$person->id], $rows[$person->id])) {
                continue;
            }

            $cards[] = $this->cards()->present($rows[$person->id], ['name' => $person->name, 'kind' => $person->kind], $words);
        }

        return $out + ['scorecards' => $cards];
    }

    /**
     * Run a scorecard action as an employee: the interview must be the person's (else null: the same not-found as everywhere in the employee door) and their row is made if the interview
     * pre-dates the table. A host that cannot keep scorecards answers 409 with the plain sentence.
     *
     * @param  \Closure(object, object): array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}  $act
     * @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}|null
     */
    private function actAs(int $interviewId, int $tenantId, int $userId, \Closure $act): ?array
    {
        $schedule = $this->mySchedule($interviewId, $tenantId, $userId);

        if ($schedule === null) {
            return null;
        }

        if (! InterviewFeedbackState::ready()) {
            return ['ok' => false, 'status' => 409, 'code' => 'not_ready', 'message' => InterviewScorecardService::NOT_READY, 'changed' => false, 'scorecard' => null];
        }

        $participant = InterviewRoster::ensureParticipant($schedule, $userId);

        // on the list, yet no row can be made (the person is not an enabled user of this organisation): the same not-found, never a guess
        return $participant === null ? null : $act($schedule, $participant);
    }

    /** One row of an interview's participants by its id, only inside the interview and the organisation. */
    private function participantOf(int $participantId, int $interviewId, int $tenantId): ?object
    {
        if ($participantId <= 0 || ! InterviewRoster::tracked()) {
            return null;
        }

        return DB::table(InterviewRoster::PARTICIPANTS)->where('id', $participantId)->where('interview_id', $interviewId)->where('sub_institute_id', $tenantId)->first() ?: null;
    }

    // ---- the resume -------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * A short-lived signed address of the resume of the candidate this interview is about.
     *
     * Returns null when there is no such interview for this person (the same not-found as for()), and `['url' => null, 'expires_at' => null]` when the interview is theirs but no resume can
     * be handed out (none on file, not under the folder resumes are written to, not found there, or the store cannot sign). The storage key is made HERE from the application row, never from
     * anything the request says, and only a key under the resume folder is ever signed. The stored public address is never returned.
     *
     * @return array{url: string|null, expires_at: string|null}|null
     */
    public function resumeLink(int $interviewId, int $tenantId, int $userId): ?array
    {
        return $this->resumeLinkOf($this->mySchedule($interviewId, $tenantId, $userId), $tenantId);
    }

    /**
     * The same signed address for an interview the CALLER has already proved the person is on: the employee door above, and the guest door (slice S5, wave 3: a guest's interview is the one their
     * access names, decided by InterviewGuestLinks before this is called). Null for no interview or no application; `url` null when there is nothing to hand out. Nothing in the request names the key.
     *
     * @return array{url: string|null, expires_at: string|null}|null
     */
    public function resumeLinkOf(?object $schedule, int $tenantId): ?array
    {
        $applicationId = $schedule ? (int) $schedule->applicant_id : 0;

        if ($schedule === null || $applicationId <= 0 || ! RecordSchema::hasTable(self::APPLICATIONS)) {
            return null;
        }

        $application = DB::table(self::APPLICATIONS)
            ->where('id', $applicationId)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->first(['id', 'resume_path']);

        if (! $application) {
            return null;
        }

        $none = ['url' => null, 'expires_at' => null];
        $key = self::resumeKey($application->resume_path ?? null);

        if ($key === null) {
            return $none;
        }

        try {
            $disk = Storage::disk(self::RESUME_DISK);

            try {
                if (! $disk->exists($key)) {
                    return $none;
                }
            } catch (\Throwable) {
                // the store could not be asked: signing is arithmetic on the key and needs no answer from it, so the link is still made
            }

            $expires = now()->addMinutes(self::RESUME_MINUTES);

            return ['url' => $disk->temporaryUrl($key, $expires), 'expires_at' => $expires->toIso8601String()];
        } catch (\Throwable $e) {
            // a store that cannot sign (a local test disk) or is not configured: the person is told the resume cannot be opened, not shown an error page
            report($e);

            return $none;
        }
    }

    /**
     * The storage key of a resume, from the address the application row holds (a full public address: CareersController and the HR form store `Storage::url()`), or null when it is not one
     * this server wrote: only `public/hp_resume/<one file name>` is ever a key. The host and anything before the folder are ignored, so a stored address cannot point the signer elsewhere.
     */
    public static function resumeKey(mixed $stored): ?string
    {
        $stored = trim((string) $stored);

        if ($stored === '') {
            return null;
        }

        $path = parse_url($stored, PHP_URL_PATH);

        if (! is_string($path) || $path === '') {
            return null;
        }

        if (preg_match('#(?:^|/)public/hp_resume/([^/\\\\]+)$#', rawurldecode($path), $match) !== 1) {
            return null;
        }

        $name = $match[1];

        if ($name === '.' || $name === '..' || preg_match('/[\x00-\x1F]/', $name) === 1) {
            return null;
        }

        return self::RESUME_FOLDER . $name;
    }

    // ---- the parts --------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The person's interviews as list rows, unsorted. An interview whose application is gone (deleted, or not in this organisation) is not listed: there is no brief to open.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(int $tenantId, int $userId): array
    {
        if (! RecordSchema::hasTable(self::APPLICATIONS)) {
            return [];
        }

        $schedules = InterviewRoster::interviewsFor($tenantId, $userId);

        if ($schedules->isEmpty()) {
            return [];
        }

        $applications = DB::table(self::APPLICATIONS)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereIn('id', $schedules->map(fn (object $row): int => (int) $row->applicant_id)->filter(fn (int $id): bool => $id > 0)->unique()->values()->all())
            ->get(['id', 'job_id', 'first_name', 'middle_name', 'last_name'])
            ->keyBy('id');

        // the role is the application's own (the schedule's `job_id` is kept in step with it when the interview is made)
        $jobOf = fn (object $schedule): int => (int) (($applications->get((int) $schedule->applicant_id)?->job_id) ?: $schedule->job_id ?: 0);
        $titles = $this->titles($tenantId, $schedules->filter(fn (object $row): bool => $applications->has((int) $row->applicant_id))->map($jobOf)->filter(fn (int $id): bool => $id > 0)->unique()->values()->all());
        $today = TenantClock::today($tenantId);
        $rows = [];
        // wave 2: where the person stands on each interview (one lookup for all of them); null on a host that cannot say, which keeps the wave 1 row exactly as it was
        $feedback = InterviewFeedbackState::ready() ? InterviewFeedbackState::forUser($tenantId, $userId, $schedules->pluck('id')->map(fn ($id): int => (int) $id)->all()) : null;

        foreach ($schedules as $schedule) {
            $application = $applications->get((int) $schedule->applicant_id);

            if (! $application) {
                continue;
            }

            $key = InterviewRoster::statusKey($schedule->status);
            $jobId = $jobOf($schedule);
            $mine = $feedback[(int) $schedule->id] ?? null;

            // by day, but an interview that has already ENDED is "earlier" even on its own day (it sat under "Upcoming" until midnight, carrying "Scorecard due": seen in a real browser run,
            // 26 Dec 2026). One that has no date or time yet has not ended and stays "upcoming".
            $group = InterviewRoster::groupOf($schedule->interview_date, $schedule->status, $today);
            if ($group === 'upcoming' && InterviewClock::hasEnded($schedule, $tenantId)) {
                $group = 'earlier';
            }

            $rows[] = ($mine === null ? [] : ['feedback_state' => $mine['state'], 'feedback_due' => $mine['pending'], 'overdue' => $mine['overdue']]) + [
                'interview_id' => (int) $schedule->id,
                'candidate_name' => self::nameOf($application->first_name ?? null, $application->middle_name ?? null, $application->last_name ?? null) ?? 'Candidate',
                'job_title' => $titles[$jobId] ?? null,
                'date' => InterviewRoster::day($schedule->interview_date),
                'time' => InterviewRoster::clock($schedule->time),
                'status' => InterviewRoster::statusLabel($key),
                'status_key' => $key,
                'interview_no' => $schedule->round_no !== null && (int) $schedule->round_no > 0 ? (int) $schedule->round_no : null,
                'group' => $group,
            ];
        }

        return $rows;
    }

    /** @param list<int> $jobIds @return array<int, string> job id => title */
    private function titles(int $tenantId, array $jobIds): array
    {
        if ($jobIds === [] || ! RecordSchema::hasTable(self::POSTINGS)) {
            return [];
        }

        $titles = [];

        foreach (DB::table(self::POSTINGS)->where('sub_institute_id', $tenantId)->whereIn('id', $jobIds)->get(['id', 'title']) as $posting) {
            $title = trim((string) $posting->title);

            if ($title !== '') {
                $titles[(int) $posting->id] = $title;
            }
        }

        return $titles;
    }

    /** The interview, only if it is in this organisation, not deleted, and the person is on it. Explicit columns: never HR's notes. */
    private function mySchedule(int $interviewId, int $tenantId, int $userId): ?object
    {
        if ($interviewId <= 0 || $tenantId <= 0 || $userId <= 0) {
            return null;
        }

        $schedule = InterviewRoster::scheduleRow($interviewId, $tenantId);

        return $schedule && InterviewRoster::userIsOn($schedule, $userId) ? $schedule : null;
    }

    /**
     * The interview's own facts: the day, the time, how long, where, what state it is in, and who is on the panel (names only).
     *
     * `mode`, `meeting_link` and `instructions` are carried when this host has the columns (wave 2) and are null before that.
     *
     * @return array<string, mixed>
     */
    private function facts(object $schedule, int $tenantId, int $userId): array
    {
        $key = InterviewRoster::statusKey($schedule->status);
        $location = trim((string) ($schedule->location ?? ''));
        $duration = (int) ($schedule->duration ?? 0);

        $facts = [
            'id' => (int) $schedule->id,
            'interview_no' => $schedule->round_no !== null && (int) $schedule->round_no > 0 ? (int) $schedule->round_no : null,
            'date' => InterviewRoster::day($schedule->interview_date),
            'time' => InterviewRoster::clock($schedule->time),
            'duration_minutes' => $duration > 0 ? $duration : null,
            'status' => InterviewRoster::statusLabel($key),
            'status_key' => $key,
            'location' => $location !== '' ? $location : null,
            // the employees AND the outside guests who are on it, by name: an employee's panel used to leave the guests out, so "0 of 2 have submitted" sat under a panel of one (a real browser run, 26 Dec 2026)
            'panel' => $this->withGuests($this->panel($schedule, $tenantId, $userId), $schedule, $tenantId, null),
        ];

        foreach (self::OPTIONAL_FACTS as $column) {
            $value = trim((string) ($schedule->{$column} ?? ''));
            $facts[$column] = $value !== '' ? $value : null;
        }

        return $facts;
    }

    /**
     * The people on the panel by display name, the viewer marked. Live, enabled people of this organisation only (`status` 1 and not deleted: `tbluser.status` is 1 / 0, never a word), so a
     * person who has left is not named. No e-mail, no mobile, no login name: a login name can be an e-mail address.
     *
     * @return list<array{name: string, is_me: bool}>
     */
    private function panel(object $schedule, int $tenantId, int $userId): array
    {
        $ids = InterviewRoster::parse($schedule->interviewer_id ?? null);

        if ($ids === [] || ! RecordSchema::hasTable('tbluser')) {
            return [];
        }

        $people = DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->get(['id', 'first_name', 'last_name'])
            ->keyBy('id');

        $panel = [];

        foreach ($ids as $id) {
            $person = $people->get($id);

            if ($person) {
                $panel[] = ['name' => self::nameOf($person->first_name ?? null, null, $person->last_name ?? null) ?? 'An interviewer', 'is_me' => $id === $userId];
            }
        }

        return $panel;
    }

    /**
     * What the pack said, with what an interview brief does not carry in this wave taken out or turned into the interview's own words: the stored address of the resume (only "is there a file"
     * stays), the reason and the decider of the shortlist decision (only what it is stays), and the hiring side's words in the status of the candidate's interviews (`Selected`, `Rejected` read as
     * `Completed`). It only ever takes away: it never adds a key the pack's allow-list left out.
     *
     * The ONE addition (wave 2): once the viewer's OWN scorecard is submitted (`$decider` is then given by the caller, which decides that), the shortlist decision also says WHY (`reason`, a key
     * the pack carries) and who decided it and when (`decided_by`, `decided_on`: a person's display name or "The tests' own rule", read from the application's own decision columns).
     * Before that the decision is only what it is: the reason and the decider should not colour a rating.
     *
     * @param  array<string, mixed>  $pack
     * @param  array{decided_by: string|null, decided_on: string|null}|null  $decider
     * @return array<string, mixed>
     */
    private function narrowed(array $pack, ?array $decider = null): array
    {
        $pack['resume'] = ['has_file' => (bool) ($pack['resume']['has_file'] ?? false)];

        $verdict = $pack['verdict'] ?? null;
        $pack['verdict'] = is_array($verdict) ? ['value' => $verdict['value'] ?? null, 'label' => $verdict['label'] ?? null] : null;

        if ($decider !== null && is_array($verdict) && ($verdict['value'] ?? null) !== null) {
            $reason = trim((string) ($verdict['reason'] ?? ''));
            $pack['verdict'] += ['reason' => $reason !== '' ? $reason : null, 'decided_by' => $decider['decided_by'], 'decided_on' => $decider['decided_on']];
        }

        // The pack carries the status word as it is stored, and the status column also holds the hiring side's words about the candidate (`Selected`, `Rejected`): an interviewer is told the
        // interview's state (Scheduled, Completed, Cancelled) and never an outcome, here as in the list.
        if (isset($pack['interviews']) && is_array($pack['interviews'])) {
            $pack['interviews'] = array_map(function (mixed $interview): mixed {
                if (is_array($interview) && array_key_exists('status', $interview)) {
                    $interview['status'] = InterviewRoster::statusLabel(InterviewRoster::statusKey($interview['status']));
                }

                return $interview;
            }, $pack['interviews']);
        }

        return $pack;
    }

    /**
     * Who decided the shortlist decision and when, for the line under it once the viewer's own scorecard is in: a person's display name (never an e-mail or a login), or "The tests' own rule"
     * when the tests decided it themselves. Both null on a host without the decision columns (the reason is still given).
     *
     * @return array{decided_by: string|null, decided_on: string|null}
     */
    private function decider(int $applicationId, int $tenantId): array
    {
        $none = ['decided_by' => null, 'decided_on' => null];

        if (! ShortlistVerdict::available()) {
            return $none;
        }

        $row = DB::table(self::APPLICATIONS)->where('id', $applicationId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->first(['shortlist_by', 'shortlist_source', 'shortlist_at']);

        if (! $row) {
            return $none;
        }

        $by = null;

        if ((string) $row->shortlist_source === ShortlistVerdict::SOURCE_RULE) {
            $by = "The tests' own rule";
        } elseif ($row->shortlist_by !== null && RecordSchema::hasTable('tbluser')) {
            $person = DB::table('tbluser')->where('id', (int) $row->shortlist_by)->where('sub_institute_id', $tenantId)->first(['first_name', 'last_name']);
            $by = $person ? self::nameOf($person->first_name ?? null, null, $person->last_name ?? null) : null;
        }

        return ['decided_by' => $by, 'decided_on' => InterviewRoster::day($row->shortlist_at)];
    }

    // ---- the HR side (wave 2) -------------------------------------------------------------------------------------------------------------------------------------

    /**
     * THE HR DEBRIEF of one interview (`GET api/interview-schedules/{id}/brief`, an HR route: admin, HR, recruiter): the whole candidate pack for HR, who is on the interview and where each person
     * stands, and every SUBMITTED scorecard with its ratings and texts, side by side. The blind rule does not apply to HR (the Workable norm) and it is a different DOOR: a person who is on the
     * panel and is also HR is blind in their own "My interviews" and reads everything here.
     *
     * A draft is private to its author: HR sees that one exists, never what is in it. The old feedback of this candidate and role that has no author is listed apart, as "author not recorded".
     * Null when there is no such interview in this organisation. A host that cannot keep scorecards answers `ready: false` with the facts and the pack, and nothing more.
     *
     * @return array<string, mixed>|null
     */
    public function debrief(int $interviewId, int $tenantId, int $hrUserId): ?array
    {
        $schedule = InterviewRoster::scheduleRow($interviewId, $tenantId);
        $applicationId = $schedule ? (int) $schedule->applicant_id : 0;

        if ($schedule === null || $applicationId <= 0) {
            return null;
        }

        $pack = app(CandidatePack::class)->for($applicationId, $tenantId, CandidatePack::HR, $hrUserId);

        if ($pack === null) {
            return null;
        }

        $facts = $this->facts($schedule, $tenantId, 0);
        unset($facts['panel']);

        $out = ['ready' => InterviewFeedbackState::ready(), 'interview' => $facts, 'candidate_pack' => $pack, 'participants' => [], 'scorecards' => [], 'criteria' => [], 'legacy_feedback' => [], 'counts' => ['expected' => 0, 'submitted' => 0, 'pending' => 0, 'overdue' => 0]];

        if (! $out['ready']) {
            return $out;
        }

        $people = InterviewRoster::participantsOf($interviewId, $tenantId);
        $rows = $this->cards()->rowsOf($interviewId, $tenantId);
        $standing = InterviewFeedbackState::participantsByInterview($tenantId, [$interviewId])[$interviewId] ?? [];
        $overdue = [];

        foreach ($standing as $one) {
            $overdue[$one['id']] = $one['overdue'];
        }

        $words = app(\App\Services\Competency\ProficiencyWords::class)->words($tenantId);
        $typists = $this->namesOf(array_values(array_filter(array_map(fn (object $row) => $row->entered_by !== null ? (int) $row->entered_by : null, $rows))), $tenantId);
        $criteria = [];
        $counts = &$out['counts'];

        foreach ($people as $person) {
            $row = $rows[$person->id] ?? null;
            $isSubmitted = $row !== null && $row->submitted_at !== null;
            $late = (bool) ($overdue[$person->id] ?? false);

            $out['participants'][] = [
                'id' => $person->id,
                'name' => $person->name,
                'kind' => $person->kind,
                'state' => $person->state,
                'state_note' => $person->state_note,
                'feedback_state' => $isSubmitted ? InterviewFeedbackState::SUBMITTED : InterviewFeedbackState::stateWord($person->state),
                'overdue' => $late,
                'scorecard' => $row === null ? 'none' : ($isSubmitted ? 'submitted' : 'draft'),
                'submitted_at' => $isSubmitted ? $this->cards()->present($row, ['name' => $person->name, 'kind' => $person->kind], $words)['submitted_at'] : null,
                'edited' => $row !== null && $row->edited_at !== null,
            ];

            if ($person->state === InterviewRoster::STATE_ACTIVE) {
                $counts['expected']++;
                $counts['submitted'] += $isSubmitted ? 1 : 0;
                $counts['overdue'] += $late ? 1 : 0;
            }

            if ($row === null) {
                continue;
            }

            $card = $this->cards()->present($row, ['name' => $person->name, 'kind' => $person->kind, 'id' => $person->id], $words, true, $row->entered_by !== null ? ($typists[(int) $row->entered_by] ?? null) : null);
            $out['scorecards'][] = $card;

            foreach ((array) ($card['criteria'] ?? []) as $criterion) {
                $key = (string) ($criterion['key'] ?? '');

                if ($key !== '' && ! isset($criteria[$key])) {
                    $criteria[$key] = ['key' => $key, 'name' => $criterion['name'], 'required_level' => $criterion['required_level'] ?? null];
                }
            }
        }

        $counts['pending'] = $counts['expected'] - $counts['submitted'];
        $out['criteria'] = array_values($criteria);
        $out['scale'] = ScorecardCriteria::scale($tenantId);
        $out['recommendations'] = array_map(fn (string $value, string $label): array => ['value' => $value, 'label' => $label], array_keys(InterviewScorecardService::RECOMMENDATIONS), array_values(InterviewScorecardService::RECOMMENDATIONS));
        $out['legacy_feedback'] = $this->legacyFeedback($applicationId, (int) ($schedule->job_id ?? 0), $tenantId);

        return $out;
    }

    /**
     * An HR action on one person of an interview: `send-back` (clear their submission so they can change it), `waive` (excuse them), `resolve` (ask them for a scorecard again). Null when the
     * interview or the person is not in this organisation, or the action is not one of the three.
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}|null
     */
    public function participantAction(string $action, int $interviewId, int $participantId, int $tenantId, int $actorId, array $input = []): ?array
    {
        if (! in_array($action, ['send-back', 'waive', 'resolve'], true)) {
            return null;
        }

        $schedule = InterviewRoster::scheduleRow($interviewId, $tenantId);
        $participant = $schedule ? $this->participantOf($participantId, $interviewId, $tenantId) : null;

        if ($schedule === null || $participant === null) {
            return null;
        }

        return match ($action) {
            'send-back' => $this->cards()->sendBack($tenantId, $schedule, $participant, $actorId),
            'waive' => $this->cards()->waive($tenantId, $schedule, $participant, $actorId, isset($input['note']) && is_string($input['note']) ? $input['note'] : null),
            default => $this->cards()->resolve($tenantId, $schedule, $participant, $actorId),
        };
    }

    /**
     * The feedback of this candidate for this role that has no author (the rows from before scorecards had one): read-only, newest first, at most twenty. A row that records a hiring decision
     * (`decision:...`) is not feedback and is left out.
     *
     * @return list<array<string, mixed>>
     */
    private function legacyFeedback(int $applicationId, int $jobId, int $tenantId): array
    {
        $query = DB::table(InterviewScorecardService::TABLE)->where('sub_institute_id', $tenantId)->where('candidate_id', $applicationId)->whereNull('participant_id')
            ->where(fn ($decision) => $decision->whereNull('recommendation')->orWhere('recommendation', 'not like', 'decision:%'));

        if ($jobId > 0) {
            $query->where('job_id', $jobId);
        }

        if (RecordSchema::hasColumn(InterviewScorecardService::TABLE, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->orderByDesc('id')->limit(20)->get(['id', 'evaluation_criteria', 'recommendation', 'key_strengths', 'areas_of_concern', 'additional_comments', 'created_at'])
            ->map(function (object $row): array {
                $criteria = array_map(
                    fn (array $criterion): array => ['name' => $criterion['name'], 'score' => $criterion['score'] ?? null, 'scale' => 10],
                    array_values(array_filter($this->cards()->criteriaOf($row), fn (array $criterion): bool => array_key_exists('score', $criterion)))
                );
                $recommendation = trim((string) $row->recommendation);

                return [
                    'id' => (int) $row->id,
                    'author' => 'Author not recorded',
                    'recommendation' => $recommendation !== '' ? $recommendation : null,
                    'recommendation_label' => InterviewScorecardService::RECOMMENDATIONS[$recommendation] ?? InterviewScorecardService::LEGACY_RECOMMENDATIONS[$recommendation] ?? null,
                    'criteria' => $criteria,
                    'strengths' => (string) ($row->key_strengths ?? ''),
                    'concerns' => (string) ($row->areas_of_concern ?? ''),
                    'comments' => (string) ($row->additional_comments ?? ''),
                    'written_on' => InterviewRoster::day($row->created_at),
                ];
            })->values()->all();
    }

    /**
     * Display names of people of this organisation by id.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function namesOf(array $ids, int $tenantId): array
    {
        if ($ids === [] || ! RecordSchema::hasTable('tbluser')) {
            return [];
        }

        $out = [];

        foreach (DB::table('tbluser')->where('sub_institute_id', $tenantId)->whereIn('id', array_values(array_unique($ids)))->get(['id', 'first_name', 'last_name']) as $person) {
            $name = self::nameOf($person->first_name ?? null, null, $person->last_name ?? null);

            if ($name !== null) {
                $out[(int) $person->id] = $name;
            }
        }

        return $out;
    }

    /** "Asha Rao" from the parts a person's name is kept in; null when there is none. */
    private static function nameOf(mixed ...$parts): ?string
    {
        $name = trim(implode(' ', array_filter(array_map(fn (mixed $part): string => trim((string) $part), $parts), fn (string $part): bool => $part !== '')));

        return $name !== '' ? $name : null;
    }
}
