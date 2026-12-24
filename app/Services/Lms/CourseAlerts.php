<?php

namespace App\Services\Lms;

use App\Services\Competency\EvidenceSchema;
use App\Services\Competency\ProficiencyWords;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SCENARIO B: THE ALERT FOR A COURSE THAT HAS LESSONS AND NO VALID ASSESSMENT (Track EV-B, 7 Dec 2026; docs: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md sections 2.5, 3.2 and 3.4).
 *
 * WHAT IT DOES, in the owner's words (checklist row C1): a course with no assessment raises an actionable, de-duplicated alert for HR and administrators on the EXISTING admin alert screen
 * (the Capability Gap Inbox, a fourth tab "Needs an assessment"); the learners who finished the lessons are marked "awaiting assessment" (that is CourseAssessmentGate's marker, progress kept,
 * no certificate, evidence or level); when an assessment is created, linked and published every eligible learner is told ONCE with a direct link; the alert is resolved.
 *
 * ONE ROW PER (ORGANISATION, COURSE, KIND) in `lms_course_alerts` (draft migration 091800, unique `uq_lca`). A later look only bumps `last_seen_at`, `times_seen` and `affected_count` (the
 * pattern of CapabilityGapResponder::raiseOrUpdateRequest). An alert is never deleted: it is RESOLVED (an assessment became valid, or the course left service) or DISMISSED with a reason, and
 * it REOPENS (`raise_count` + 1, one new notice) if the cause returns after a resolution. A dismissal is a person's decision and is respected: the row keeps counting but stays dismissed
 * until somebody reopens it.
 *
 * WHO IS TOLD, AND HOW OFTEN (all IN-APP ONLY: the two templates are channel `inapp`; the e-mail rows of assessment.completed and certification.issued are never used):
 *   `lms.assessment_missing`  the organisation's administrators and HR (RecipientResolver::capabilityAdmins, at most 5), once per raise: key `lms.assessment_missing:<org>:<alert>:<raise_count>`.
 *                             The first look at an organisation with many courses is SILENT apart from ONE digest (see sweep()): never a notice per course.
 *   `lms.assessment_ready`    each learner who finished the lessons while there was nothing to take, once: key `lms.assessment_ready:<org>:<enrolment>`, with
 *                             `lms_course_enroll.assessment_ready_notified_at` as the ledger, 200 per call.
 * Both recipients are read AGAIN at delivery (RecipientResolver), so a notice that stopped being true before the scheduler ran reaches nobody.
 *
 * NOTHING HERE SENDS A MESSAGE. It records events; NotificationDispatcher delivers them (in-app) when `events:react` runs, and the e-mail valve (config/notify.php) is never asked.
 * No event is recorded while its template is missing (the dispatcher would mark it delivered with nothing sent and the unique key would stop it ever being recorded again): the alert is
 * still raised, because the state is the truth, and the ledger of a learner is left open so the notice goes out once the template exists.
 *
 * DEGRADES QUIETLY. Before the draft migrations run (no alert table) every method answers `unavailable` / empty and writes nothing; the learner side keeps working.
 * Every query carries the organisation on both sides (course, paper, enrolment, person); the organisation always comes from the caller's resolved identity, never from a request field.
 */
final class CourseAlerts
{
    public const TABLE = 'lms_course_alerts';

    public const KIND = 'missing_assessment';

    public const EVENT_MISSING = 'lms.assessment_missing';

    public const EVENT_READY = 'lms.assessment_ready';

    public const REASON_ADMIN = 'capability_admin';

    public const REASON_LEARNER = 'assessment_ready_learner';

    /** More new alerts than this in one organisation in one sweep are raised silently and announced by ONE digest. */
    public const DIGEST_ABOVE = 3;

    public const READY_BATCH = 200;

    /** The pass mark the wording suggests (where level 3 starts on the default scale, lead answer 7 Dec 2026). */
    public const SUGGESTED_PASS_MARK = 60;

    /** Where the advice puts the word of level 3 (`nextStep` fills it in: the organisation's own word for the level, the default set when none is given). */
    public const LEVEL_THREE = '{level_three}';

    /** reason => [what is wrong, what to do] */
    public const REASONS = [
        'no_paper' => ['No assessment has been added', 'Create an assessment for this course, or link an existing one.'],
        'no_questions' => ['The assessment has no questions', 'Add at least one question to the assessment.'],
        'hidden' => ['The assessment is hidden from learners', 'Make the assessment visible to learners.'],
        'no_pass_mark' => ['The course has no pass mark', 'Set a pass mark in the course settings; 60 percent (the ' . self::LEVEL_THREE . ' band) is a common choice.'],
        'other_organisation' => ['The assessment belongs to another organisation', 'Create an assessment for this course, or link one of your own organisation.'],
        'course_inactive' => ['The course is not active', 'Nothing to do while the course is not active.'],
        'course_removed' => ['The course was removed', 'Nothing to do: the course no longer exists.'],
        'no_lessons' => ['The course has no lessons', 'Nothing to do until the course has lessons.'],
    ];

    // ------------------------------------------------------------------ the words (the draft SQL seeds them; a test pins the placeholders to the payloads)

    public const MISSING_SUBJECT = 'Assessment needed: {payload.subject_name}';

    public const MISSING_BODY = "{payload.detail}\n\nOpen the Capability Gap Inbox and choose the tab Needs an assessment to add or link one.";

    public const MISSING_ACTION = '/module/lms/training-and-records/capability-gap-inbox?tab=assessment';

    public const READY_SUBJECT = 'The assessment for {payload.course_name} is ready';

    public const READY_BODY = "You finished the lessons of {payload.course_name} and its assessment is now ready.\n\nTake it to earn your certificate. Your progress is saved.";

    public const READY_ACTION = '/module/lms/my-learning?course_id={payload.course_id}';

    /**
     * The two `g2g_notification_template` rows the draft SQL seeds. In-app only.
     *
     * @return list<array<string, mixed>>
     */
    public static function templates(): array
    {
        return [
            ['event_type' => self::EVENT_MISSING, 'channel' => 'inapp', 'locale' => 'en', 'subject' => self::MISSING_SUBJECT, 'body' => self::MISSING_BODY, 'action_path' => self::MISSING_ACTION, 'is_active' => 1],
            ['event_type' => self::EVENT_READY, 'channel' => 'inapp', 'locale' => 'en', 'subject' => self::READY_SUBJECT, 'body' => self::READY_BODY, 'action_path' => self::READY_ACTION, 'is_active' => 1],
        ];
    }

    public static function reasonLabel(?string $reason): string
    {
        return self::REASONS[(string) $reason][0] ?? ucfirst(str_replace('_', ' ', (string) $reason));
    }

    /**
     * What to do about a reason. The one step that names a level (the pass mark) says the word of level 3: `$levelThreeWord` is the organisation's own word for it (the Levels screen,
     * `ProficiencyWords`), and the default set's when none is given.
     */
    public static function nextStep(?string $reason, ?string $levelThreeWord = null): string
    {
        $step = self::REASONS[(string) $reason][1] ?? '';

        return str_replace(self::LEVEL_THREE, $levelThreeWord ?? ProficiencyWords::DEFAULTS[3], $step);
    }

    /**
     * The facts the missing-assessment notice reads (every {payload.x} of the template is here). The sentence is built here so the dry run prints exactly what a person would read.
     *
     * @return array<string, mixed>
     */
    public static function missingPayload(int $alertId, int $courseId, string $courseName, string $reason, int $lessons, int $waiting, int $raiseCount, ?string $levelThreeWord = null): array
    {
        $people = $waiting === 1 ? '1 learner has' : $waiting . ' learners have';
        $detail = $courseName . ' has ' . $lessons . ' ' . ($lessons === 1 ? 'lesson' : 'lessons') . ' and no valid assessment: ' . lcfirst(self::reasonLabel($reason)) . '.'
            . ($waiting > 0 ? ' ' . $people . ' finished the lessons and cannot be certified yet.' : '')
            . ' ' . self::nextStep($reason, $levelThreeWord);

        return [
            'alert_id' => $alertId,
            'course_id' => $courseId,
            'course_name' => $courseName,
            'subject_name' => $courseName,
            'reason' => $reason,
            'reason_label' => self::reasonLabel($reason),
            'lessons' => $lessons,
            'waiting' => $waiting,
            'raise_count' => $raiseCount,
            'detail' => trim($detail),
        ];
    }

    /**
     * The single notice that stands for many alerts raised together.
     *
     * @return array<string, mixed>
     */
    public static function digestPayload(int $courses, int $waiting): array
    {
        $detail = $courses . ' active courses have lessons and no valid assessment, so nobody can be certified on them yet.'
            . ($waiting > 0 ? ' ' . $waiting . ' ' . ($waiting === 1 ? 'learner has' : 'learners have') . ' already finished the lessons.' : '')
            . ' They are listed together so you receive one notice, not one per course.';

        return [
            'digest' => 1,
            'course_count' => $courses,
            'subject_name' => $courses . ' courses',
            'course_name' => $courses . ' courses',
            'waiting' => $waiting,
            'detail' => $detail,
        ];
    }

    /** @return array<string, mixed> */
    public static function readyPayload(int $userId, int $enrolmentId, int $courseId, string $courseName, int $paperId, int $passMark): array
    {
        return [
            'user_id' => $userId,
            'enrolment_id' => $enrolmentId,
            'course_id' => $courseId,
            'course_name' => $courseName,
            'paper_id' => $paperId,
            'pass_mark' => $passMark,
        ];
    }

    // ------------------------------------------------------------------ is the schema (and the wording) there?

    /** The alert table and the two enrolment columns exist. Never throws. */
    public static function ready(): bool
    {
        return EvidenceSchema::hasTable(self::TABLE) && EvidenceSchema::hasColumn('lms_course_enroll', 'awaiting_assessment_since');
    }

    /** Is there an active in-app template for this event? Never throws. */
    public static function templateReady(string $event): bool
    {
        try {
            return DB::table('g2g_notification_template')->where('event_type', $event)->where('channel', 'inapp')->where('locale', 'en')->where('is_active', true)->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    public function __construct(
        private readonly CourseAssessmentGate $gate,
        private readonly EventRecorder $events,
    ) {
    }

    // ------------------------------------------------------------------ the one decision

    /**
     * Look at one course and make the alert say the truth.
     *
     * @param  array{notify?:string, mark_learners?:bool, dry_run?:bool}  $options  notify `each` (default) records a notice on a real transition, `none` stays silent;
     *                                                                              mark_learners also marks the learners who already finished; dry_run decides and WRITES NOTHING
     * @return array{outcome:string, alert_id:?int, reason:?string, waiting:int, would_mark:int, lessons:int, missing_notice:bool, ready_notified:int, ready_pending:int}
     *         outcome: unavailable | skipped | ok | raised | reopened | bumped | kept_dismissed | resolved | closed
     */
    public function sync(int $tenant, int $courseId, ?int $actorId = null, array $options = []): array
    {
        $notify = ($options['notify'] ?? 'each') !== 'none';
        $dry = (bool) ($options['dry_run'] ?? false);
        $mark = (bool) ($options['mark_learners'] ?? false);
        $out = ['outcome' => 'unavailable', 'alert_id' => null, 'reason' => null, 'waiting' => 0, 'would_mark' => 0, 'lessons' => 0, 'missing_notice' => false, 'ready_notified' => 0, 'ready_pending' => 0];

        if (! self::ready()) {
            return $out;
        }

        // the course must be THIS organisation's (a deleted one is found: its alert is closed)
        $course = DB::table('sub_std_map')->where('id', $courseId)->where('sub_institute_id', $tenant)->first(['id', 'display_name', 'status', 'deleted_at']);
        if (! $course) {
            return ['outcome' => 'skipped'] + $out;
        }
        $existing = $this->alertRow($tenant, $courseId);
        $name = (string) ($course->display_name ?: 'Course ' . $courseId);
        $lessons = $this->gate->lessonCount($courseId);
        $out['lessons'] = $lessons;
        $out['alert_id'] = $existing ? (int) $existing->id : null;

        // a course that is gone, switched off or empty needs no assessment: close what is open
        $stop = $course->deleted_at !== null ? 'course_removed' : ((int) $course->status !== 1 ? 'course_inactive' : ($lessons < 1 ? 'no_lessons' : null));
        if ($stop !== null) {
            if ($existing && $existing->status === 'open') {
                $out['outcome'] = 'closed';
                $out['reason'] = $stop;
                if (! $dry) {
                    DB::table(self::TABLE)->where('id', $existing->id)->update(['status' => 'resolved', 'reason' => $stop, 'resolved_at' => now(), 'resolved_by' => $actorId, 'paper_id' => null, 'last_seen_at' => now(), 'updated_at' => now()]);
                }

                return $out;
            }

            return ['outcome' => 'skipped'] + $out;
        }

        $assessment = $this->gate->assess($tenant, $courseId);

        // ----- a valid assessment: resolve what is open, then tell the people who were waiting
        if ($assessment['valid']) {
            $out['outcome'] = 'ok';
            if ($existing && $existing->status === 'open') {
                $out['outcome'] = 'resolved';
                if (! $dry) {
                    DB::table(self::TABLE)->where('id', $existing->id)->update([
                        'status' => 'resolved', 'resolved_at' => now(), 'resolved_by' => $actorId, 'paper_id' => $assessment['paper_id'],
                        'affected_count' => $this->waiting($tenant, $courseId), 'last_seen_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            [$out['ready_notified'], $out['ready_pending']] = $this->notifyReady($tenant, $courseId, $name, (int) $assessment['paper_id'], (int) $assessment['pass_mark'], $actorId, $dry);
            $out['waiting'] = $this->waiting($tenant, $courseId);

            return $out;
        }

        // ----- no valid assessment: learners who already finished are counted (and, in a sweep, marked)
        $reason = (string) $assessment['reason'];
        $out['reason'] = $reason;
        $candidates = $mark ? $this->candidates($tenant, $courseId) : [];
        $out['would_mark'] = count($candidates);
        if ($mark && ! $dry) {
            foreach ($candidates as $userId) {
                $this->gate->markAwaiting($tenant, $userId, $courseId);
            }
        }
        $waiting = $this->waiting($tenant, $courseId) + ($dry ? count($candidates) : 0);
        $out['waiting'] = $waiting;

        if (! $existing) {
            if ($dry) {
                $out['outcome'] = 'raised';

                return $out;
            }
            $alert = $this->insertAlert($tenant, $courseId, $reason, $waiting);
            if ($alert !== null) {
                $out['outcome'] = 'raised';
                $out['alert_id'] = (int) $alert->id;
                $out['missing_notice'] = $notify && $this->announceMissing($tenant, $alert, $name, $lessons, $actorId);

                return $out;
            }
            $existing = $this->alertRow($tenant, $courseId);   // somebody raised it a moment ago: it is simply seen again
            if (! $existing) {
                return $out;
            }
        }

        if ($existing->status === 'resolved') {
            $out['outcome'] = 'reopened';
            if (! $dry) {
                DB::table(self::TABLE)->where('id', $existing->id)->update([
                    'status' => 'open', 'reason' => $reason, 'raise_count' => (int) $existing->raise_count + 1, 'times_seen' => (int) $existing->times_seen + 1,
                    'affected_count' => $waiting, 'resolved_at' => null, 'resolved_by' => null, 'paper_id' => null, 'last_seen_at' => now(), 'updated_at' => now(),
                ]);
                $out['missing_notice'] = $notify && $this->announceMissing($tenant, $this->alertRow($tenant, $courseId), $name, $lessons, $actorId);
            }

            return $out;
        }

        $out['outcome'] = $existing->status === 'dismissed' ? 'kept_dismissed' : 'bumped';
        if (! $dry) {
            DB::table(self::TABLE)->where('id', $existing->id)->update([
                // a dismissed alert keeps its reason: the person who dismissed it read that one
                'reason' => $existing->status === 'open' ? $reason : $existing->reason,
                'times_seen' => (int) $existing->times_seen + 1, 'affected_count' => $waiting, 'last_seen_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $out;
    }

    // ------------------------------------------------------------------ the sweep (one organisation)

    /**
     * Look at every active course of one organisation that has lessons (and every course that already has an alert, so a closed or removed course is closed).
     *
     * A sweep that would raise more than DIGEST_ABOVE new alerts raises them SILENTLY and records ONE digest notice for the organisation, so the first run on an organisation with 35
     * courses is one message, never 35. A dry run (`$apply` false) decides exactly the same way and writes nothing.
     *
     * @param  array{course?:int, notify?:string}  $options  notify: auto (default) | each | none
     * @return array<string, mixed>
     */
    public function sweep(int $tenant, bool $apply, array $options = []): array
    {
        $mode = (string) ($options['notify'] ?? 'auto');
        $only = isset($options['course']) ? (int) $options['course'] : null;
        $report = [
            'tenant' => $tenant, 'ready' => self::ready(), 'courses' => 0, 'outcomes' => [], 'reasons' => [], 'would_mark' => 0, 'waiting' => 0, 'newly' => 0, 'silent' => false, 'digest' => false,
            'ready_notified' => 0, 'ready_pending' => 0, 'missing_notices' => 0, 'templates' => [self::EVENT_MISSING => self::templateReady(self::EVENT_MISSING), self::EVENT_READY => self::templateReady(self::EVENT_READY)],
            'rows' => [], 'alert_ids_created' => [],
        ];
        if (! $report['ready']) {
            return $report;
        }

        $ids = $this->courseIds($tenant, $only);
        $report['courses'] = count($ids);

        $plan = [];
        foreach ($ids as $courseId) {
            $plan[$courseId] = $this->sync($tenant, $courseId, null, ['dry_run' => true, 'mark_learners' => true, 'notify' => 'none']);
        }
        $report['newly'] = count(array_filter($plan, fn ($p) => in_array($p['outcome'], ['raised', 'reopened'], true)));
        $report['silent'] = $mode === 'none' || ($mode === 'auto' && $report['newly'] > self::DIGEST_ABOVE);

        $before = [];
        if ($apply) {
            $before = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('kind', self::KIND)->pluck('id')->map(fn ($v) => (int) $v)->all();
            foreach ($ids as $courseId) {
                $plan[$courseId] = $this->sync($tenant, $courseId, null, ['mark_learners' => true, 'notify' => $report['silent'] ? 'none' : 'each']);
                // 200 learners a call: finish the batches for a course that has become ready
                $guard = 0;
                while ($plan[$courseId]['ready_pending'] > 0 && $plan[$courseId]['ready_notified'] > 0 && $guard++ < 25) {
                    $more = $this->sync($tenant, $courseId, null, ['notify' => 'none']);
                    $plan[$courseId]['ready_notified'] += $more['ready_notified'];
                    $plan[$courseId]['ready_pending'] = $more['ready_pending'];
                }
            }
        }

        $names = DB::table('sub_std_map')->where('sub_institute_id', $tenant)->whereIn('id', $ids ?: [0])->pluck('display_name', 'id');
        foreach ($plan as $courseId => $p) {
            $report['outcomes'][$p['outcome']] = ($report['outcomes'][$p['outcome']] ?? 0) + 1;
            if ($p['reason'] !== null && in_array($p['outcome'], ['raised', 'reopened', 'bumped', 'kept_dismissed'], true)) {
                $report['reasons'][$p['reason']] = ($report['reasons'][$p['reason']] ?? 0) + 1;
            }
            $report['would_mark'] += $p['would_mark'];
            $report['waiting'] += $p['waiting'];
            $report['ready_notified'] += $p['ready_notified'];
            $report['ready_pending'] += $p['ready_pending'];
            $report['missing_notices'] += $p['missing_notice'] ? 1 : 0;
            if ($p['outcome'] !== 'skipped' && $p['outcome'] !== 'ok') {
                $report['rows'][] = ['course_id' => $courseId, 'course' => (string) ($names[$courseId] ?? ''), 'outcome' => $p['outcome'], 'reason' => $p['reason'], 'waiting' => $p['waiting'], 'would_mark' => $p['would_mark']];
            }
        }

        if ($apply) {
            $report['alert_ids_created'] = array_values(array_diff(
                DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('kind', self::KIND)->pluck('id')->map(fn ($v) => (int) $v)->all(),
                $before
            ));
            if ($report['silent'] && $mode !== 'none' && $report['newly'] > 0) {
                $report['digest'] = $this->announceDigest($tenant, $report['newly'], $report['waiting'], $report['alert_ids_created']);
            }
        }

        return $report;
    }

    /** Every organisation that has an active course or an alert (for a sweep of all). @return list<int> */
    public function tenants(): array
    {
        $a = DB::table('sub_std_map')->whereNull('deleted_at')->where('status', 1)->whereNotNull('sub_institute_id')->distinct()->pluck('sub_institute_id');
        $b = self::ready() ? DB::table(self::TABLE)->distinct()->pluck('sub_institute_id') : collect();

        return $a->merge($b)->map(fn ($v) => (int) $v)->filter()->unique()->sort()->values()->all();
    }

    // ------------------------------------------------------------------ the screen (HR and administrators)

    /**
     * @return array{rows: list<array<string, mixed>>, summary: array<string, int>, ready: bool}
     */
    public function listFor(int $tenant, ?string $status = 'open'): array
    {
        $empty = ['rows' => [], 'summary' => ['open' => 0, 'resolved' => 0, 'dismissed' => 0, 'learners_waiting' => 0], 'ready' => false];
        if (! self::ready()) {
            return $empty;
        }

        $all = DB::table(self::TABLE . ' as a')
            ->leftJoin('sub_std_map as s', function ($join) {
                $join->on('s.id', '=', 'a.course_id')->on('s.sub_institute_id', '=', 'a.sub_institute_id');
            })
            ->where('a.sub_institute_id', $tenant)
            ->where('a.kind', self::KIND)
            ->whereNull('a.deleted_at')
            ->orderByRaw("CASE a.status WHEN 'open' THEN 0 WHEN 'dismissed' THEN 1 ELSE 2 END")
            ->orderByDesc('a.affected_count')
            ->orderByDesc('a.last_seen_at')
            ->limit(500)
            ->get(['a.*', 's.display_name as course_name']);

        $summary = ['open' => 0, 'resolved' => 0, 'dismissed' => 0, 'learners_waiting' => 0];
        foreach ($all as $a) {
            $summary[$a->status] = ($summary[$a->status] ?? 0) + 1;
            $summary['learners_waiting'] += $a->status === 'open' ? (int) $a->affected_count : 0;
        }

        // the pass-mark advice names level 3: its word is asked for once, and only when a row of this list needs it
        $levelThree = $all->contains(fn ($a) => $a->reason === 'no_pass_mark') ? app(ProficiencyWords::class)->word($tenant, 3) : null;

        $status = $status === null || $status === '' ? 'open' : $status;
        $rows = $all->filter(fn ($a) => $status === 'all' || $a->status === $status)->map(function ($a) use ($levelThree) {
            $end = $a->status === 'resolved' && $a->resolved_at ? Carbon::parse($a->resolved_at) : now();

            return [
                'id' => (int) $a->id,
                'kind' => 'assessment',
                'course_id' => (int) $a->course_id,
                'course_name' => $a->course_name ?: 'Course ' . $a->course_id,
                'reason' => $a->reason,
                'reason_label' => self::reasonLabel($a->reason),
                'next_step' => self::nextStep($a->reason, $levelThree),
                'status' => $a->status,
                'learners_waiting' => (int) $a->affected_count,
                'days_open' => (int) abs(Carbon::parse($a->first_raised_at)->diffInDays($end)),
                'first_raised_at' => $a->first_raised_at,
                'last_seen_at' => $a->last_seen_at,
                'times_seen' => (int) $a->times_seen,
                'raise_count' => (int) $a->raise_count,
                'paper_id' => $a->paper_id ? (int) $a->paper_id : null,
                'resolved_at' => $a->resolved_at,
                'dismissed_reason' => $a->dismissed_reason,
                'dismissed_at' => $a->dismissed_at,
            ];
        })->values()->all();

        return ['rows' => $rows, 'summary' => $summary, 'ready' => true];
    }

    /** Dismiss an OPEN alert, with the reason. False when there is no such open alert in this organisation. */
    public function dismiss(int $tenant, int $alertId, int $actorId, string $reason): bool
    {
        if (! self::ready()) {
            return false;
        }

        return DB::table(self::TABLE)
            ->where('id', $alertId)->where('sub_institute_id', $tenant)->where('kind', self::KIND)->where('status', 'open')->whereNull('deleted_at')
            ->update(['status' => 'dismissed', 'dismissed_reason' => mb_substr(trim($reason), 0, 191), 'dismissed_at' => now(), 'reviewer_id' => $actorId, 'updated_at' => now()]) > 0;
    }

    /** Reopen a DISMISSED alert (a person's override), then look at the course again so a course that is fine now resolves at once. No new notice. */
    public function reopen(int $tenant, int $alertId, int $actorId): bool
    {
        if (! self::ready()) {
            return false;
        }

        $row = DB::table(self::TABLE)->where('id', $alertId)->where('sub_institute_id', $tenant)->where('kind', self::KIND)->where('status', 'dismissed')->whereNull('deleted_at')->first();
        if (! $row) {
            return false;
        }

        DB::table(self::TABLE)->where('id', $row->id)->update(['status' => 'open', 'dismissed_reason' => null, 'dismissed_at' => null, 'reviewer_id' => $actorId, 'updated_at' => now()]);
        $this->sync($tenant, (int) $row->course_id, $actorId, ['notify' => 'none']);

        return true;
    }

    /**
     * The papers of this organisation that could be linked to the alert's course: not deleted, with questions, and not the assessment of an active course of the organisation (a paper
     * that is already doing a job is never taken away from it). 67 papers sit on another organisation's course and many more on a course that no longer exists.
     *
     * @return list<array<string, mixed>>
     */
    public function linkablePapers(int $tenant, int $alertId, string $search = '', int $limit = 50): array
    {
        $alert = $this->openAlert($tenant, $alertId);
        if (! $alert) {
            return [];
        }

        $rows = DB::table('question_paper as p')
            ->where('p.sub_institute_id', $tenant)
            ->whereNull('p.deleted_at')
            ->whereNotNull('p.question_ids')->where('p.question_ids', '<>', '')
            ->whereNotExists(function ($q) use ($tenant) {
                $q->select(DB::raw(1))->from('sub_std_map as s')->whereColumn('s.id', 'p.subject_id')->where('s.sub_institute_id', $tenant)->whereNull('s.deleted_at');
            })
            ->when(trim($search) !== '', fn ($q) => $q->where('p.paper_name', 'like', '%' . trim($search) . '%'))
            ->orderByDesc('p.id')
            ->limit(max(1, min(100, $limit)))
            ->get(['p.id', 'p.paper_name', 'p.question_ids', 'p.show_hide', 'p.subject_id']);

        return $rows->map(fn ($p) => [
            'id' => (int) $p->id,
            'name' => (string) ($p->paper_name ?: 'Assessment ' . $p->id),
            'questions' => count(array_filter(explode(',', (string) $p->question_ids), fn ($v) => trim($v) !== '')),
            'visible' => (int) $p->show_hide === 1,
        ])->values()->all();
    }

    /**
     * Link an existing assessment to the alert's course (re-point `question_paper.subject_id`), then look at the course again.
     *
     * @return array{ok:bool, http:int, message:string, valid:bool, reason:?string, paper_id:?int, outcome?:string}
     */
    public function linkPaper(int $tenant, int $alertId, int $paperId, int $actorId): array
    {
        $fail = fn (int $http, string $message) => ['ok' => false, 'http' => $http, 'message' => $message, 'valid' => false, 'reason' => null, 'paper_id' => null];

        $alert = $this->openAlert($tenant, $alertId);
        if (! $alert) {
            return $fail(404, 'Alert not found.');
        }
        $paper = DB::table('question_paper')->where('id', $paperId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first();
        if (! $paper) {
            return $fail(404, 'Assessment not found.');
        }
        $course = DB::table('sub_std_map')->where('id', $alert->course_id)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first(['id', 'standard_id', 'display_name']);
        if (! $course) {
            return $fail(404, 'Course not found.');
        }
        $holder = DB::table('sub_std_map')->where('id', $paper->subject_id)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first(['id', 'display_name']);
        if ($holder && (int) $holder->id !== (int) $course->id) {
            return $fail(422, 'That assessment already belongs to ' . ($holder->display_name ?: 'another course') . '. Create a copy for this course instead.');
        }

        DB::beginTransaction();
        try {
            DB::table('question_paper')->where('id', $paperId)->where('sub_institute_id', $tenant)->update(['subject_id' => (int) $course->id, 'standard_id' => $course->standard_id, 'updated_by' => $actorId, 'updated_at' => now()]);
            $judged = $this->gate->assess($tenant, (int) $course->id);
            // the learner is served the NEWEST paper of the course: linking an older one beside a newer one would change nothing
            $served = $this->gate->paperFor($tenant, (int) $course->id);
            if (! $served || (int) $served->id !== $paperId) {
                DB::rollBack();

                return $fail(422, 'This course already has a newer assessment (number ' . ($served->id ?? '?') . '), which is the one learners are given. Change or remove that one first.');
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            report($e);

            return $fail(500, 'The assessment could not be linked.');
        }

        $result = $this->sync($tenant, (int) $course->id, $actorId, ['notify' => 'each']);
        $valid = (bool) ($judged['valid'] ?? false);
        $message = $valid
            ? 'Assessment linked. The alert is resolved and the learners who were waiting are being told.'
            : 'Assessment linked, but the course is still not ready: ' . lcfirst(self::reasonLabel($judged['reason'] ?? null)) . '. '
                . self::nextStep($judged['reason'] ?? null, ($judged['reason'] ?? null) === 'no_pass_mark' ? app(ProficiencyWords::class)->word($tenant, 3) : null);

        return ['ok' => true, 'http' => 200, 'message' => $message, 'valid' => $valid, 'reason' => $judged['reason'] ?? null, 'paper_id' => $paperId, 'outcome' => $result['outcome']];
    }

    // ------------------------------------------------------------------ private: rows

    private function alertRow(int $tenant, int $courseId): ?object
    {
        return DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('course_id', $courseId)->where('kind', self::KIND)->whereNull('deleted_at')->first();
    }

    private function openAlert(int $tenant, int $alertId): ?object
    {
        if (! self::ready()) {
            return null;
        }

        return DB::table(self::TABLE)->where('id', $alertId)->where('sub_institute_id', $tenant)->where('kind', self::KIND)->where('status', 'open')->whereNull('deleted_at')->first();
    }

    /** Insert the first row of a course; null when the unique key says it exists already (a race). */
    private function insertAlert(int $tenant, int $courseId, string $reason, int $waiting): ?object
    {
        try {
            $id = (int) DB::table(self::TABLE)->insertGetId([
                'sub_institute_id' => $tenant, 'course_id' => $courseId, 'kind' => self::KIND, 'reason' => $reason, 'status' => 'open',
                'affected_count' => $waiting, 'times_seen' => 1, 'raise_count' => 1, 'first_raised_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return DB::table(self::TABLE)->find($id);
        } catch (\Throwable $e) {
            if ($this->isDuplicate($e)) {
                return null;
            }
            throw $e;
        }
    }

    /** @return list<int> the course ids a sweep looks at */
    private function courseIds(int $tenant, ?int $only): array
    {
        if ($only !== null) {
            return DB::table('sub_std_map')->where('id', $only)->where('sub_institute_id', $tenant)->exists() ? [$only] : [];
        }

        $active = DB::table('sub_std_map as s')->where('s.sub_institute_id', $tenant)->whereNull('s.deleted_at')->where('s.status', 1)
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))->from('content_master as c')->whereColumn('c.subject_id', 's.id')->whereNull('c.deleted_at');
            })->pluck('s.id');
        $withAlert = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('kind', self::KIND)->pluck('course_id');

        return $active->merge($withAlert)->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();
    }

    // ------------------------------------------------------------------ private: learners

    private function enrolments(int $tenant, int $courseId)
    {
        return DB::table('lms_course_enroll')
            ->where('course_id', $courseId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))
            ->whereNull('deleted_at');
    }

    /** Learners marked as waiting on this course. */
    private function waiting(int $tenant, int $courseId): int
    {
        return (int) $this->enrolments($tenant, $courseId)->whereNotNull('awaiting_assessment_since')->distinct()->count('user_id');
    }

    /**
     * Learners who have finished every lesson (and session) of the course, hold no certificate for it and carry no marker yet: the ones a sweep marks.
     *
     * @return list<int>
     */
    private function candidates(int $tenant, int $courseId): array
    {
        $completion = new CourseCompletion();
        $out = [];
        $users = $this->enrolments($tenant, $courseId)->whereIn('status', ['enrolled', 'in-progress', 'completed'])->whereNull('awaiting_assessment_since')->distinct()->pluck('user_id');
        foreach ($users as $userId) {
            $userId = (int) $userId;
            if ($this->gate->holdsCertificate($tenant, $userId, $courseId)) {
                continue;
            }
            if ($completion->isComplete($completion->figures($userId, $courseId, $tenant))) {
                $out[] = $userId;
            }
        }

        return $out;
    }

    /**
     * Tell the learners who finished while there was nothing to take: once each, 200 a call.
     *
     * @return array{0:int, 1:int} [told now, still to tell]
     */
    private function notifyReady(int $tenant, int $courseId, string $courseName, int $paperId, int $passMark, ?int $actorId, bool $dry): array
    {
        if (! EvidenceSchema::hasColumn('lms_course_enroll', 'assessment_ready_notified_at')) {
            return [0, 0];
        }

        $owed = function () use ($tenant, $courseId) {
            return DB::table('lms_course_enroll as e')
                ->join('tbluser as u', function ($join) use ($tenant) {
                    $join->on('u.id', '=', 'e.user_id')->where('u.sub_institute_id', '=', $tenant);
                })
                ->where('e.course_id', $courseId)
                ->where(fn ($q) => $q->where('e.sub_institute_id', $tenant)->orWhereNull('e.sub_institute_id'))
                ->whereNull('e.deleted_at')
                ->whereNotNull('e.awaiting_assessment_since')
                ->whereNull('e.assessment_ready_notified_at')
                ->where('u.status', 1)->whereNull('u.deleted_at');
        };

        if ($dry || ! self::templateReady(self::EVENT_READY)) {
            return [0, (int) $owed()->count()];
        }

        $told = 0;
        $rows = $owed()->orderBy('e.id')->limit(self::READY_BATCH)->get(['e.id as enrolment_id', 'e.user_id']);
        foreach ($rows as $row) {
            $userId = (int) $row->user_id;
            if ($this->gate->holdsCertificate($tenant, $userId, $courseId)) {
                continue;   // issued under the old rule: nothing is waiting for them
            }
            try {
                $this->events->record(
                    self::EVENT_READY, $tenant, 'lms_course_enrolment', (int) $row->enrolment_id, $actorId,
                    self::readyPayload($userId, (int) $row->enrolment_id, $courseId, $courseName, $paperId, $passMark), null,
                    self::EVENT_READY . ':' . $tenant . ':' . $row->enrolment_id
                );
            } catch (\Throwable $e) {
                if (! $this->isDuplicate($e)) {
                    Log::warning('assessment ready notice not recorded', ['enrolment_id' => $row->enrolment_id, 'error' => $e->getMessage()]);

                    continue;   // the ledger stays open: the next call tries again
                }
            }
            DB::table('lms_course_enroll')->where('id', $row->enrolment_id)->whereNull('assessment_ready_notified_at')->update(['assessment_ready_notified_at' => now()]);
            $told++;
        }

        return [$told, (int) $owed()->count()];
    }

    // ------------------------------------------------------------------ private: events

    private function announceMissing(int $tenant, object $alert, string $courseName, int $lessons, ?int $actorId): bool
    {
        if (! self::templateReady(self::EVENT_MISSING)) {
            return false;
        }

        try {
            $this->events->record(
                self::EVENT_MISSING, $tenant, 'lms_course_alert', (int) $alert->id, $actorId,
                self::missingPayload(
                    (int) $alert->id, (int) $alert->course_id, $courseName, (string) $alert->reason, $lessons, (int) $alert->affected_count, (int) $alert->raise_count,
                    (string) $alert->reason === 'no_pass_mark' ? app(ProficiencyWords::class)->word($tenant, 3) : null
                ), null,
                self::EVENT_MISSING . ':' . $tenant . ':' . $alert->id . ':' . $alert->raise_count
            );

            return true;
        } catch (\Throwable $e) {
            if (! $this->isDuplicate($e)) {
                Log::warning('assessment missing notice not recorded', ['alert_id' => $alert->id, 'error' => $e->getMessage()]);
            }

            return false;
        }
    }

    /** @param  list<int>  $alertIds */
    private function announceDigest(int $tenant, int $courses, int $waiting, array $alertIds): bool
    {
        if (! self::templateReady(self::EVENT_MISSING)) {
            return false;
        }

        try {
            $this->events->record(
                self::EVENT_MISSING, $tenant, 'lms_course_alert', null, null, self::digestPayload($courses, $waiting), null,
                self::EVENT_MISSING . ':' . $tenant . ':digest:' . ($alertIds === [] ? 0 : max($alertIds)) . ':' . $courses
            );

            return true;
        } catch (\Throwable $e) {
            if (! $this->isDuplicate($e)) {
                Log::warning('assessment digest not recorded', ['tenant' => $tenant, 'error' => $e->getMessage()]);
            }

            return false;
        }
    }

    private function isDuplicate(\Throwable $e): bool
    {
        $m = strtolower($e->getMessage());

        return str_contains($m, 'unique') || str_contains($m, 'duplicate');
    }
}
