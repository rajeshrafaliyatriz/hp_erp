<?php

namespace App\Services\Talent;

use App\Domain\Audit\Audit;
use App\Domain\EmployeeRecord\RecordSchema;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * THE SCORECARD: one per interviewer per interview, with an author (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4; plan, "Scorecard" and "Blind rule").
 *
 * It lives in the table that always held interview feedback (`talent_evaluation_form`), one row per PARTICIPANT (a row of `talent_interview_interviewers`): `participant_id` is UNIQUE, so the
 * database itself refuses a second scorecard of the same person for the same interview (two quick presses of Submit are one scorecard, and a second first-save is turned into an update).
 * The 124 older rows have no participant: they read "author not recorded", they never count as submitted, and nothing in this class can reach them (every query here starts from a participant).
 *
 * THE STATES OF A SCORECARD
 *   none        nothing saved yet. The form is the proposed criteria (App\Services\Talent\ScorecardCriteria), empty.
 *   draft       saved, not submitted. It autosaves; nobody else sees any of it, not even that it exists.
 *   submitted   `submitted_at` is set. THE TRUTH about submission (the legacy `status` enum is not). The author may AMEND it for InterviewPolicy::editWindowHours() (24) hours; a change in
 *               that window sets `edited_at` (the screen says "Edited") and after it the scorecard is locked.
 *   sent back   HR cleared `submitted_at`: it is a draft again, the author edits it and submits it again (a fresh window).
 * "I did not attend" is a state of the PARTICIPANT, not of the scorecard, and unlocks nothing.
 *
 * WHAT SUBMIT NEEDS: at least one criterion rated, the overall recommendation (`strong_no | no | yes | strong_yes`), and a comment of at least ten characters (`additional_comments`). A draft needs
 * nothing. A submitted scorecard that is changed (an amend) must still satisfy all three: it cannot be blanked.
 *
 * WHEN: the form opens when the interview starts (in the organisation's clock, InterviewClock) and not for a cancelled interview. A person who is `waived`, `removed` or who said they did not
 * attend is not asked and cannot file (a plain sentence says why).
 *
 * WHAT THE LOG HOLDS: that a scorecard was submitted, changed, sent back (a typed event each, written in the same transaction), never what it said: a scorecard is a hiring judgement about a
 * person. A draft save writes nothing at all.
 *
 * ON A HOST THAT HAS NOT RUN THE TWO MIGRATIONS every method answers `not_ready` (the controllers turn it into 409 with one plain sentence) and writes nothing; the old POST /evaluation path
 * keeps working unchanged there.
 *
 * Every answer is `['ok' => bool, 'status' => http, 'code' => string|null, 'message' => string, 'changed' => bool, 'scorecard' => array|null]`.
 */
class InterviewScorecardService
{
    public const TABLE = 'talent_evaluation_form';

    /** The four overall recommendations, as stored, and what a screen prints. (The old words hire / maybe / no-hire stay readable on the old rows.) */
    public const RECOMMENDATIONS = ['strong_no' => 'Strong no', 'no' => 'No', 'yes' => 'Yes', 'strong_yes' => 'Strong yes'];

    /** The words an older row may carry. */
    public const LEGACY_RECOMMENDATIONS = ['hire' => 'Hire', 'maybe' => 'Maybe', 'no-hire' => 'No hire'];

    /** The shortest comment a submit accepts, in characters. */
    public const MIN_COMMENT = 10;

    /** The longest comment, strengths or concerns text. */
    public const TEXT_LIMIT = 4000;

    public const NOT_READY = 'This needs a database update that has not been applied yet.';

    /** The columns read from a scorecard row. Never `*`: the live table has a stray column called `Column 11`. */
    private const COLUMNS = ['id', 'job_id', 'candidate_id', 'panel_id', 'interview_id', 'participant_id', 'entered_by', 'evaluation_criteria', 'recommendation', 'key_strengths', 'areas_of_concern', 'additional_comments', 'status', 'submitted_at', 'edited_at', 'created_at', 'updated_at'];

    public function __construct(private readonly ?ScorecardCriteria $criteria = null)
    {
    }

    /** Can this host keep scorecards (both wave 2 migrations run)? */
    public static function ready(): bool
    {
        return InterviewFeedbackState::ready();
    }

    // ---- reading -----------------------------------------------------------------------------------------------------------------------------------------------------

    /** The scorecard row of a participant (explicit columns), or null. */
    public function rowFor(int $participantId, int $tenant): ?object
    {
        if ($participantId <= 0 || ! self::ready()) {
            return null;
        }

        $query = DB::table(self::TABLE)->where('participant_id', $participantId)->where('sub_institute_id', $tenant);

        if (RecordSchema::hasColumn(self::TABLE, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->first(self::COLUMNS) ?: null;
    }

    /**
     * The scorecard rows of an interview, by participant id (rows with an author only).
     *
     * @return array<int, object>
     */
    public function rowsOf(int $interviewId, int $tenant): array
    {
        if ($interviewId <= 0 || ! self::ready()) {
            return [];
        }

        $query = DB::table(self::TABLE)->where('interview_id', $interviewId)->where('sub_institute_id', $tenant)->whereNotNull('participant_id');

        if (RecordSchema::hasColumn(self::TABLE, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        $out = [];
        foreach ($query->get(self::COLUMNS) as $row) {
            $out[(int) $row->participant_id] = $row;
        }

        return $out;
    }

    /**
     * The form a person fills in (the `my_scorecard` of the brief): what they may do now, the scale and the recommendations, the criteria with their saved levels, the overall and the texts,
     * and, once submitted, whether the amend window is still open. `$pack` is the interviewer pack the caller already built (so it is not built twice).
     *
     * @param  array<string, mixed>|null  $pack
     * @return array<string, mixed>
     */
    public function form(int $tenant, object $schedule, object $participant, ?int $viewerUserId = null, ?array $pack = null): array
    {
        $row = $this->rowFor((int) $participant->id, $tenant);
        $stored = $row ? $this->criteriaOf($row) : [];
        $criteria = $stored !== [] ? $stored : $this->criteria()->proposed((int) $schedule->applicant_id, $tenant, $viewerUserId ?? ($participant->user_id !== null ? (int) $participant->user_id : null), $pack);
        $why = $this->unavailable($tenant, $schedule, $participant);
        $submitted = $row !== null && $row->submitted_at !== null;
        $open = $submitted && $this->withinWindow($row, $tenant);
        $anchors = ScorecardCriteria::anchors($criteria, $tenant);

        if ($why === null && $submitted && ! $open) {
            $why = ['code' => 'locked', 'message' => 'This scorecard is locked: it was submitted more than ' . InterviewPolicy::editWindowHours($tenant) . ' hours ago. Ask HR to send it back if it needs to change.'];
        }

        return [
            'available' => $why === null,
            'reason' => $why['code'] ?? null,
            'message' => $why['message'] ?? null,
            'status' => $row === null ? 'none' : ($submitted ? 'submitted' : 'draft'),
            'scale' => ScorecardCriteria::scale($tenant),
            'recommendations' => $this->recommendationList(),
            'criteria' => array_map(static fn (array $criterion): array => $criterion + (isset($anchors[$criterion['key']]) ? ['anchors' => $anchors[$criterion['key']]] : []), $criteria),
            'recommendation' => $row !== null && isset(self::RECOMMENDATIONS[(string) $row->recommendation]) ? (string) $row->recommendation : null,
            'comments' => $row !== null ? (string) ($row->additional_comments ?? '') : '',
            'strengths' => $row !== null ? (string) ($row->key_strengths ?? '') : '',
            'concerns' => $row !== null ? (string) ($row->areas_of_concern ?? '') : '',
            'submitted_at' => $submitted ? self::iso($row->submitted_at) : null,
            'edited' => $row !== null && $row->edited_at !== null,
            'edited_at' => $row !== null && $row->edited_at !== null ? self::iso($row->edited_at) : null,
            'can_amend' => $open,
            'amend_until' => $submitted ? $this->amendUntil($row, $tenant)?->toIso8601String() : null,
            'locked' => $submitted && ! $open,
            'entered_by_hr' => $row !== null && $row->entered_by !== null && (int) $row->entered_by !== (int) ($participant->user_id ?? 0),
            'min_comment' => self::MIN_COMMENT,
            'max_criteria' => ScorecardCriteria::MAX,
            'edit_window_hours' => InterviewPolicy::editWindowHours($tenant),
        ];
    }

    /**
     * A submitted scorecard as OTHER people read it (the blind rule has already decided they may): the author's name, the overall, every criterion with its level in the organisation's
     * words, the three texts, when. HR also gets the participant's id, who typed it for them, and whether it is a draft (a draft shows no content).
     *
     * @param  array{name: string, kind: string, id?: int}  $who
     * @param  array<int, string>  $words  level => word
     * @return array<string, mixed>
     */
    public function present(object $row, array $who, array $words, bool $forHr = false, ?string $typistName = null): array
    {
        $submitted = $row->submitted_at !== null;
        $base = ['name' => $who['name'], 'kind' => $who['kind'], 'status' => $submitted ? 'submitted' : 'draft'];

        if ($forHr) {
            $base['participant_id'] = (int) ($who['id'] ?? $row->participant_id);
        }

        // a draft is private to its author: not even HR reads what is in it
        if (! $submitted) {
            return $base;
        }

        $recommendation = (string) $row->recommendation;

        return $base + [
            'recommendation' => $recommendation !== '' ? $recommendation : null,
            'recommendation_label' => self::RECOMMENDATIONS[$recommendation] ?? self::LEGACY_RECOMMENDATIONS[$recommendation] ?? null,
            'criteria' => array_map(static fn (array $criterion): array => $criterion + ['level_word' => $criterion['level'] !== null ? ($words[$criterion['level']] ?? null) : null], $this->criteriaOf($row)),
            'comments' => (string) ($row->additional_comments ?? ''),
            'strengths' => (string) ($row->key_strengths ?? ''),
            'concerns' => (string) ($row->areas_of_concern ?? ''),
            'submitted_at' => self::iso($row->submitted_at),
            'edited' => $row->edited_at !== null,
            'edited_at' => $row->edited_at !== null ? self::iso($row->edited_at) : null,
        ] + ($forHr ? ['entered_by' => $typistName] : []);
    }

    /**
     * The criteria stored on a row, in the new shape `{key, name, level, required_level, note}`; a row of the old shape (`{name, score}` on a 1 to 10 scale) is read as criteria with no key and
     * no level (the score is kept apart as `score`), so every reader handles both and an old row is never mistaken for a level.
     *
     * @return list<array<string, mixed>>
     */
    public function criteriaOf(object $row): array
    {
        $decoded = is_string($row->evaluation_criteria ?? null) ? json_decode((string) $row->evaluation_criteria, true) : ($row->evaluation_criteria ?? null);
        $out = [];

        if (! is_array($decoded)) {
            return [];
        }

        foreach ($decoded as $entry) {
            if (! is_array($entry) || ! isset($entry['name'])) {
                continue;
            }

            if (array_key_exists('key', $entry)) {
                $level = isset($entry['level']) && is_numeric($entry['level']) && (int) $entry['level'] >= 1 && (int) $entry['level'] <= 5 ? (int) $entry['level'] : null;
                $out[] = [
                    'key' => (string) $entry['key'],
                    'name' => (string) $entry['name'],
                    'level' => $level,
                    'required_level' => isset($entry['required_level']) && is_numeric($entry['required_level']) ? (int) $entry['required_level'] : null,
                    'note' => mb_substr((string) ($entry['note'] ?? ''), 0, ScorecardCriteria::NOTE_LIMIT),
                ];
            } else {
                $out[] = ['key' => '', 'name' => (string) $entry['name'], 'level' => null, 'required_level' => null, 'note' => '', 'score' => isset($entry['score']) && is_numeric($entry['score']) ? (float) $entry['score'] : null, 'scale' => 10];
            }
        }

        return $out;
    }

    /**
     * Why this person cannot file a scorecard right now, or null when they can: `['code' => ..., 'message' => ...]`.
     *
     * @return array{code: string, message: string}|null
     */
    public function unavailable(int $tenant, object $schedule, object $participant): ?array
    {
        if (! self::ready()) {
            return ['code' => 'not_ready', 'message' => self::NOT_READY];
        }

        if (InterviewRoster::statusKey($schedule->status ?? null) === InterviewRoster::CANCELLED) {
            return ['code' => 'cancelled', 'message' => 'This interview was cancelled, so there is nothing to rate.'];
        }

        return match ((string) $participant->state) {
            InterviewRoster::STATE_DID_NOT_ATTEND => ['code' => 'did_not_attend', 'message' => 'You said you did not attend this interview. Say that you did attend if you want to give feedback.'],
            InterviewRoster::STATE_WAIVED => ['code' => 'waived', 'message' => 'HR has excused you from giving feedback on this interview. Ask HR if you would still like to.'],
            InterviewRoster::STATE_REMOVED => ['code' => 'removed', 'message' => 'You are no longer on the panel of this interview.'],
            default => InterviewClock::window($schedule, $tenant) === null
                ? ['code' => 'no_date', 'message' => 'This interview has no date yet, so the scorecard is not open.']
                : (self::opened($schedule, $tenant) ? null : ['code' => 'not_started', 'message' => 'The scorecard opens when the interview starts.']),
        };
    }

    // ---- writing -----------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * Save a scorecard: a DRAFT (`$submit` false), or the submission, or an AMEND of one already submitted (which is checked like a submission).
     *
     * `$input` may hold `ratings` (a list of `{key, level 1..5|null, note}`; the old POST /evaluation name `evaluation_criteria` is read as well), `recommendation`, `comments` (`additional_comments`),
     * `strengths` (`key_strengths`) and `concerns` (`areas_of_concern`). A field that is not in `$input` keeps what is stored; the name and the required level of a criterion are NEVER taken
     * from the request, only from the snapshot taken at the first save. `$enteredBy` is the person typing it for the author (HR), else null.
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}
     */
    public function save(int $tenant, object $schedule, object $participant, array $input, int $actorId, bool $submit, ?int $enteredBy = null): array
    {
        if ($why = $this->unavailable($tenant, $schedule, $participant)) {
            return $this->refuse($why['code'] === 'not_ready' ? 409 : 422, $why['code'], $why['message']);
        }

        $row = $this->rowFor((int) $participant->id, $tenant);
        $wasSubmitted = $row !== null && $row->submitted_at !== null;

        if ($wasSubmitted && ! $this->withinWindow($row, $tenant)) {
            return $this->refuse(422, 'locked', 'This scorecard is locked: it was submitted more than ' . InterviewPolicy::editWindowHours($tenant) . ' hours ago. Ask HR to send it back if it needs to change.');
        }

        $snapshot = $row !== null ? $this->criteriaOf($row) : [];
        $snapshot = array_values(array_filter($snapshot, static fn (array $criterion): bool => $criterion['key'] !== ''));

        if ($snapshot === []) {
            $snapshot = $this->criteria()->proposed((int) $schedule->applicant_id, $tenant, $participant->user_id !== null ? (int) $participant->user_id : null);
        }

        $merged = $this->merge($snapshot, $row, $input);

        if (isset($merged['error'])) {
            return $this->refuse(422, 'invalid', $merged['error']);
        }

        if (($submit || $wasSubmitted) && ($problem = $this->incomplete($merged))) {
            return $this->refuse(422, 'incomplete', $problem);
        }

        $now = CarbonImmutable::now();
        $content = [
            'evaluation_criteria' => json_encode($merged['criteria'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'recommendation' => $merged['recommendation'],
            'key_strengths' => $merged['strengths'],
            'areas_of_concern' => $merged['concerns'],
            'additional_comments' => $merged['comments'],
        ];

        $outcome = DB::transaction(function () use ($tenant, $schedule, $participant, $row, $content, $submit, $wasSubmitted, $now, $enteredBy, $actorId): array {
            $changed = $row === null || $this->differs($row, $content);
            $becameSubmitted = false;

            if ($row === null) {
                $id = $this->insertFirst($tenant, $schedule, $participant, $content, $submit, $now, $enteredBy);

                if ($id === null) {
                    // another request made the row between the lookup and the insert (the unique key refused ours): take theirs and carry on as an update. If theirs is already submitted
                    // it was checked as a submission and ours was not, so ours changes nothing (the same content twice is one scorecard).
                    $row = $this->rowFor((int) $participant->id, $tenant);

                    if ($row !== null && $row->submitted_at !== null) {
                        return ['changed' => false, 'submitted' => false, 'amended' => false];
                    }

                    $changed = $row === null || $this->differs($row, $content);
                } else {
                    $becameSubmitted = $submit;
                }
            }

            if ($row !== null) {
                $update = [];

                if ($changed) {
                    $update += $content + ['updated_at' => $now];
                }

                if ($submit && ! $wasSubmitted) {
                    $update += ['status' => 'submitted', 'submitted_at' => $now, 'updated_at' => $now];
                    $becameSubmitted = true;
                } elseif ($wasSubmitted && $changed) {
                    $update += ['edited_at' => $now, 'updated_at' => $now];
                }

                if ($update !== []) {
                    $query = DB::table(self::TABLE)->where('id', $row->id)->where('sub_institute_id', $tenant);

                    // the move from draft to submitted is a compare-and-set: of two requests that press Submit together only ONE makes the submission (and writes its line)
                    if ($becameSubmitted) {
                        $query->whereNull('submitted_at');
                    }

                    if ($query->update($update) === 0 && $becameSubmitted) {
                        $becameSubmitted = false;
                        $changed = false;
                    }
                }
            }

            $amended = $wasSubmitted && $changed && ! $becameSubmitted;

            if ($becameSubmitted) {
                $this->audit('recruitment.scorecard_submitted', $tenant, (int) $schedule->id, $actorId, ['participant_id' => (int) $participant->id])
                    ->idempotency('scorecard_submitted:' . $participant->id . ':' . $now->format('YmdHis'))->write();
            } elseif ($amended) {
                $this->audit('recruitment.scorecard_amended', $tenant, (int) $schedule->id, $actorId, ['participant_id' => (int) $participant->id])->write();
            }

            return ['changed' => $changed || $becameSubmitted, 'submitted' => $becameSubmitted, 'amended' => $amended];
        });

        return $this->done($outcome['submitted'] ? 'Scorecard submitted.' : ($outcome['amended'] ? 'Scorecard updated.' : 'Saved.'), $outcome['changed'], $tenant, $schedule, $participant);
    }

    /**
     * "I did not attend" (or, with `$attended` true, "I did attend after all"). A state of the participant; it never unlocks another person's scorecard. Refused for a person who has
     * already submitted a scorecard (they were there) and for one HR has excused or taken off the panel.
     *
     * @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}
     */
    public function attendance(int $tenant, object $schedule, object $participant, bool $attended, int $actorId): array
    {
        if (! self::ready()) {
            return $this->refuse(409, 'not_ready', self::NOT_READY);
        }

        if (InterviewRoster::statusKey($schedule->status ?? null) === InterviewRoster::CANCELLED) {
            return $this->refuse(422, 'cancelled', 'This interview was cancelled.');
        }

        $state = (string) $participant->state;

        if (in_array($state, [InterviewRoster::STATE_WAIVED, InterviewRoster::STATE_REMOVED], true)) {
            return $this->refuse(422, $state, $state === InterviewRoster::STATE_WAIVED ? 'HR has excused you from this interview already.' : 'You are no longer on the panel of this interview.');
        }

        $row = $this->rowFor((int) $participant->id, $tenant);

        if (! $attended && $row !== null && $row->submitted_at !== null) {
            return $this->refuse(422, 'submitted', 'You have already submitted a scorecard for this interview, so you cannot say you did not attend.');
        }

        if (! self::opened($schedule, $tenant)) {
            return $this->refuse(422, 'not_started', 'This can be said once the interview has started.');
        }

        if (($attended && $state === InterviewRoster::STATE_ACTIVE) || (! $attended && $state === InterviewRoster::STATE_DID_NOT_ATTEND)) {
            return $this->done($attended ? 'Noted.' : 'Noted. You will not be asked for a scorecard.', false, $tenant, $schedule, $participant);
        }

        $changedTo = $attended ? InterviewRoster::STATE_ACTIVE : InterviewRoster::STATE_DID_NOT_ATTEND;

        DB::transaction(function () use ($tenant, $schedule, $participant, $changedTo, $attended, $actorId): void {
            InterviewRoster::setState((int) $participant->id, $tenant, $changedTo, $actorId, $attended ? null : 'Said they did not attend');
            $this->audit($attended ? 'recruitment.interviewer_attended' : 'recruitment.interviewer_did_not_attend', $tenant, (int) $schedule->id, $actorId, ['participant_id' => (int) $participant->id])->write();
        });

        $participant->state = $changedTo;

        return $this->done($attended ? 'Noted. You will be asked for a scorecard.' : 'Noted. You will not be asked for a scorecard.', true, $tenant, $schedule, $participant);
    }

    /**
     * HR sends a submitted scorecard back to its author: `submitted_at` is cleared, it is a draft again and the author can change it and submit it afresh. The author is blind again until then.
     *
     * @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}
     */
    public function sendBack(int $tenant, object $schedule, object $participant, int $actorId): array
    {
        if (! self::ready()) {
            return $this->refuse(409, 'not_ready', self::NOT_READY);
        }

        $row = $this->rowFor((int) $participant->id, $tenant);

        if ($row === null || $row->submitted_at === null) {
            return $this->refuse(422, 'nothing_to_send_back', 'There is no submitted scorecard to send back.');
        }

        DB::transaction(function () use ($tenant, $schedule, $participant, $row, $actorId): void {
            DB::table(self::TABLE)->where('id', $row->id)->where('sub_institute_id', $tenant)->update(['submitted_at' => null, 'edited_at' => null, 'status' => 'draft', 'updated_at' => now()]);
            $this->audit('recruitment.scorecard_sent_back', $tenant, (int) $schedule->id, $actorId, ['participant_id' => (int) $participant->id])->write();
        });

        return ['ok' => true, 'status' => 200, 'code' => null, 'message' => 'Sent back. The interviewer can change it and submit it again.', 'changed' => true, 'scorecard' => null];
    }

    /**
     * HR excuses a person from giving feedback on this interview (`waived`). A person who has submitted is not excused (there is nothing to excuse).
     *
     * @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}
     */
    public function waive(int $tenant, object $schedule, object $participant, int $actorId, ?string $note = null): array
    {
        if (! self::ready()) {
            return $this->refuse(409, 'not_ready', self::NOT_READY);
        }

        if ((string) $participant->state === InterviewRoster::STATE_REMOVED) {
            return $this->refuse(422, 'removed', 'This person is no longer on the panel.');
        }

        if ((string) $participant->state === InterviewRoster::STATE_WAIVED) {
            return ['ok' => true, 'status' => 200, 'code' => null, 'message' => 'This person was already excused.', 'changed' => false, 'scorecard' => null];
        }

        $row = $this->rowFor((int) $participant->id, $tenant);

        if ($row !== null && $row->submitted_at !== null) {
            return $this->refuse(422, 'submitted', 'This person has already submitted a scorecard.');
        }

        DB::transaction(function () use ($tenant, $schedule, $participant, $actorId, $note): void {
            InterviewRoster::setState((int) $participant->id, $tenant, InterviewRoster::STATE_WAIVED, $actorId, $note !== null && trim($note) !== '' ? $note : 'Excused by HR');
            $this->audit('recruitment.interviewer_waived', $tenant, (int) $schedule->id, $actorId, ['participant_id' => (int) $participant->id])->write();
        });

        return ['ok' => true, 'status' => 200, 'code' => null, 'message' => 'Excused. They will not be asked for a scorecard.', 'changed' => true, 'scorecard' => null];
    }

    /**
     * HR puts a person who said they did not attend, or was excused, back on the list of people who owe a scorecard.
     *
     * @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null}
     */
    public function resolve(int $tenant, object $schedule, object $participant, int $actorId): array
    {
        if (! self::ready()) {
            return $this->refuse(409, 'not_ready', self::NOT_READY);
        }

        $state = (string) $participant->state;

        if ($state === InterviewRoster::STATE_REMOVED) {
            return $this->refuse(422, 'removed', 'This person is no longer on the panel. Add them to the interview first.');
        }

        if ($state === InterviewRoster::STATE_ACTIVE) {
            return ['ok' => true, 'status' => 200, 'code' => null, 'message' => 'This person is already asked for a scorecard.', 'changed' => false, 'scorecard' => null];
        }

        DB::transaction(function () use ($tenant, $schedule, $participant, $actorId): void {
            InterviewRoster::setState((int) $participant->id, $tenant, InterviewRoster::STATE_ACTIVE, $actorId, null);
            $this->audit('recruitment.interviewer_resolved', $tenant, (int) $schedule->id, $actorId, ['participant_id' => (int) $participant->id])->write();
        });

        return ['ok' => true, 'status' => 200, 'code' => null, 'message' => 'Done. They will be asked for a scorecard again.', 'changed' => true, 'scorecard' => null];
    }

    // ---- the old POST /evaluation path -------------------------------------------------------------------------------------------------------------------------------

    /** True for a stored scorecard that has an author (the new path owns it): the old PUT and DELETE routes must not change or remove it. */
    public static function hasAuthor(object $row): bool
    {
        return isset($row->participant_id) && $row->participant_id !== null;
    }

    // ---- the parts ---------------------------------------------------------------------------------------------------------------------------------------------------

    private function criteria(): ScorecardCriteria
    {
        return $this->criteria ?? app(ScorecardCriteria::class);
    }

    /** @return list<array{value: string, label: string}> */
    private function recommendationList(): array
    {
        $out = [];

        foreach (self::RECOMMENDATIONS as $value => $label) {
            $out[] = ['value' => $value, 'label' => $label];
        }

        return $out;
    }

    /**
     * The snapshot with the request's ratings and texts put in. Only a criterion of the snapshot can be rated; its name and required level never come from the request.
     *
     * @param  list<array<string, mixed>>  $snapshot
     * @param  array<string, mixed>  $input
     * @return array{criteria: list<array<string, mixed>>, recommendation: string|null, comments: string|null, strengths: string|null, concerns: string|null}|array{error: string}
     */
    private function merge(array $snapshot, ?object $row, array $input): array
    {
        $ratings = $input['ratings'] ?? $input['evaluation_criteria'] ?? null;
        $byKey = [];

        if ($ratings !== null) {
            if (! is_array($ratings)) {
                return ['error' => 'The ratings could not be read.'];
            }

            foreach ($ratings as $rating) {
                if (is_array($rating) && isset($rating['key']) && is_scalar($rating['key'])) {
                    $byKey[(string) $rating['key']] = $rating;
                }
            }
        }

        $criteria = [];

        foreach ($snapshot as $criterion) {
            $entry = [
                'key' => (string) $criterion['key'],
                'name' => (string) $criterion['name'],
                'level' => $criterion['level'] ?? null,
                'required_level' => $criterion['required_level'] ?? null,
                'note' => (string) ($criterion['note'] ?? ''),
            ];

            if (isset($byKey[$entry['key']])) {
                $given = $byKey[$entry['key']];

                if (array_key_exists('level', $given)) {
                    $level = $given['level'];

                    if ($level === null || $level === '') {
                        $entry['level'] = null;
                    } elseif (is_numeric($level) && (int) $level == $level && (int) $level >= 1 && (int) $level <= 5) {
                        $entry['level'] = (int) $level;
                    } else {
                        return ['error' => 'A rating must be a level from 1 to 5, or left as Not assessed.'];
                    }
                }

                if (array_key_exists('note', $given)) {
                    $note = trim((string) ($given['note'] ?? ''));

                    if (mb_strlen($note) > ScorecardCriteria::NOTE_LIMIT) {
                        return ['error' => 'A note can be at most ' . ScorecardCriteria::NOTE_LIMIT . ' characters.'];
                    }

                    $entry['note'] = $note;
                }
            }

            $criteria[] = $entry;
        }

        $text = function (array $names, ?string $stored) use ($input): array|string|null {
            foreach ($names as $name) {
                if (array_key_exists($name, $input)) {
                    $value = $input[$name];

                    if ($value !== null && ! is_scalar($value)) {
                        return ['error' => 'A text could not be read.'];
                    }

                    $value = $value === null ? '' : trim((string) $value);

                    if (mb_strlen($value) > self::TEXT_LIMIT) {
                        return ['error' => 'A text can be at most ' . self::TEXT_LIMIT . ' characters.'];
                    }

                    return $value;
                }
            }

            return $stored;
        };

        $comments = $text(['comments', 'additional_comments'], $row !== null ? (string) ($row->additional_comments ?? '') : null);
        $strengths = $text(['strengths', 'key_strengths'], $row !== null ? (string) ($row->key_strengths ?? '') : null);
        $concerns = $text(['concerns', 'areas_of_concern'], $row !== null ? (string) ($row->areas_of_concern ?? '') : null);

        foreach ([$comments, $strengths, $concerns] as $one) {
            if (is_array($one)) {
                return $one;
            }
        }

        $recommendation = $row !== null && isset(self::RECOMMENDATIONS[(string) $row->recommendation]) ? (string) $row->recommendation : null;

        if (array_key_exists('recommendation', $input)) {
            $given = $input['recommendation'];

            if ($given === null || $given === '') {
                $recommendation = null;
            } elseif (is_string($given) && isset(self::RECOMMENDATIONS[$given])) {
                $recommendation = $given;
            } else {
                return ['error' => 'Choose one of: ' . implode(', ', self::RECOMMENDATIONS) . '.'];
            }
        }

        return ['criteria' => $criteria, 'recommendation' => $recommendation, 'comments' => $comments, 'strengths' => $strengths, 'concerns' => $concerns];
    }

    /**
     * What stops a submission, in one plain sentence, or null.
     *
     * @param  array{criteria: list<array<string, mixed>>, recommendation: string|null, comments: string|null}  $merged
     */
    private function incomplete(array $merged): ?string
    {
        if (array_filter($merged['criteria'], static fn (array $criterion): bool => $criterion['level'] !== null) === []) {
            return 'Rate at least one criterion before you submit.';
        }

        if ($merged['recommendation'] === null) {
            return 'Choose your overall recommendation before you submit.';
        }

        if (mb_strlen(trim((string) $merged['comments'])) < self::MIN_COMMENT) {
            return 'Write a comment of at least ' . self::MIN_COMMENT . ' characters before you submit.';
        }

        return null;
    }

    /** Does the content differ from what the row holds? (Compared as stored, so a press of Submit twice, or an autosave of the same text, changes nothing.) */
    private function differs(object $row, array $content): bool
    {
        foreach ($content as $column => $value) {
            if ((string) ($row->{$column} ?? '') !== (string) ($value ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first save of a participant's scorecard. Null when the unique key says another request got there first (the caller then updates that row).
     *
     * @param  array<string, mixed>  $content
     */
    private function insertFirst(int $tenant, object $schedule, object $participant, array $content, bool $submit, CarbonImmutable $now, ?int $enteredBy): ?int
    {
        // `job_id` and `panel_id` are int(11) columns of the old feedback table: the interview's own, else the application's role, else 0 ("none": a strict database refuses NULL there, a
        // non-strict one stores 0 for it anyway, and a join to the posting or the panel simply finds nobody)
        $jobId = $schedule->job_id ?? DB::table('talent_job_applications')->where('id', (int) $schedule->applicant_id)->where('sub_institute_id', $tenant)->value('job_id');

        try {
            return (int) DB::table(self::TABLE)->insertGetId($content + [
                'job_id' => (int) ($jobId ?? 0),
                'candidate_id' => (int) $schedule->applicant_id,
                'panel_id' => (int) ($schedule->panel_id ?? 0),
                'interview_id' => (int) $schedule->id,
                'participant_id' => (int) $participant->id,
                'entered_by' => $enteredBy,
                'status' => $submit ? 'submitted' : 'draft',
                'submitted_at' => $submit ? $now : null,
                'sub_institute_id' => $tenant,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException $e) {
            if ($this->rowFor((int) $participant->id, $tenant) !== null) {
                return null;
            }

            throw $e;
        }
    }

    private function withinWindow(object $row, int $tenant): bool
    {
        $until = $this->amendUntil($row, $tenant);

        return $until !== null && $until->greaterThan(CarbonImmutable::now());
    }

    private function amendUntil(object $row, int $tenant): ?CarbonImmutable
    {
        if ($row->submitted_at === null) {
            return null;
        }

        return CarbonImmutable::parse((string) $row->submitted_at, 'UTC')->addHours(InterviewPolicy::editWindowHours($tenant));
    }

    /** Has the form opened? From the start of the interview; one with no time of day opens when its day begins (in the organisation's clock). */
    private static function opened(object $schedule, int $tenant): bool
    {
        $window = InterviewClock::window($schedule, $tenant);

        if ($window === null) {
            return false;
        }

        $opens = $window['timed'] ? $window['start'] : $window['end']->startOfDay();

        return $opens->lessThanOrEqualTo(CarbonImmutable::now());
    }

    private static function iso(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : CarbonImmutable::parse($text, 'UTC')->toIso8601String();
    }

    /** @param array<string, mixed> $facts */
    private function audit(string $type, int $tenant, int $interviewId, int $actorId, array $facts): \App\Domain\Audit\AuditEntry
    {
        $entry = Audit::event($type)->tenant($tenant)->subject('interview_schedule', $interviewId);

        if ($actorId > 0) {
            return $entry->actor($actorId)->with($facts);
        }

        // An actor of 0 is a person who is not signed in: an outside guest interviewer at the guest door. They are not "the system": the line says so the way a candidate's answer to an offer does
        // (`anonymous()`), and carries the guest's NAME as a fact (never the e-mail address or anything they wrote).
        $name = isset($facts['participant_id']) ? $this->guestNameOf((int) $facts['participant_id'], $tenant) : null;

        return $entry->anonymous()->with($name !== null ? $facts + ['interviewer' => $name] : $facts);
    }

    /** The name an outside guest was added under, or null (an employee has none here; a host without the roster table has no guests). */
    private function guestNameOf(int $participantId, int $tenant): ?string
    {
        if ($participantId <= 0 || ! \App\Domain\EmployeeRecord\RecordSchema::tableExists(InterviewRoster::PARTICIPANTS)) {
            return null;
        }

        $name = DB::table(InterviewRoster::PARTICIPANTS)->where('id', $participantId)->where('sub_institute_id', $tenant)->whereNull('user_id')->value('guest_name');
        $name = is_string($name) ? trim($name) : '';

        return $name !== '' ? $name : null;
    }

    /** @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null} */
    private function refuse(int $status, string $code, string $message): array
    {
        return ['ok' => false, 'status' => $status, 'code' => $code, 'message' => $message, 'changed' => false, 'scorecard' => null];
    }

    /** @return array{ok: bool, status: int, code: string|null, message: string, changed: bool, scorecard: array<string, mixed>|null} */
    private function done(string $message, bool $changed, int $tenant, object $schedule, object $participant): array
    {
        return ['ok' => true, 'status' => 200, 'code' => null, 'message' => $message, 'changed' => $changed, 'scorecard' => $this->form($tenant, $schedule, $participant)];
    }
}
