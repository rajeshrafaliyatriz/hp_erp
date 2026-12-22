<?php

namespace App\Services\Lms;

use App\Services\Competency\EvidenceSchema;
use App\Services\Events\AuditLogProjector;
use App\Services\Events\EventRecorder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * COURSE VERSIONS AND THE PUBLISH GATE (S2, owner decision D1, 9 Dec 2026: "the same course gets a version, the learner levels up"; register LMS-001, 005, 024, 198).
 *
 * ── THE MODEL ───────────────────────────────────────────────────────────────
 *
 * A course has a CONTENT VERSION (`sub_std_map.content_version`, an integer that starts at 1). A new version exists only when a MATERIAL change was published: lessons added, removed,
 * reordered or retitled, or the assessment paper or its questions changed. Editing a description or an image is not a new version. The material part is a sha1 over the ordered live lessons
 * (id, title, type, position) plus the current paper id and its question ids; a course that is a PRODUCT CARD (see below) hashes the card itself instead.
 *
 * Each version carries a CHANGE NOTE (5 to 500 characters) and an EFFECT on people who already completed the course:
 *
 *   none       they stay as they are; nothing is shown to them.
 *   refresher  they see "A new version of this course is available" and may take it (takeRefresher); nothing is written to them.
 *   require    the course is RE-OPENED for them: their completion goes into the ledger first, the enrolment goes back to in-progress, then CourseLifecycle::syncLearner decides - a person
 *              with nothing outstanding is completed again at once, a person with a new lesson (or a replaced assessment paper) has something to do and gets an assignment for it.
 *
 * A completed learner's record is never deleted. The old certificate stays valid until it expires and is stamped with the version it was earned on (stampCompletion). A learner who is
 * mid-course simply continues on the current content: S1's figures already count only live lessons.
 *
 * ── THE PUBLISH GATE (LMS-001) ──────────────────────────────────────────────
 *
 * Publishing used to be `PUT /lms/courses/{id}` with status 1, so a course with no lesson at all went live. publish() refuses a course with no live lesson (422), creates version 1 the first
 * time, only sets status 1 again when nothing material changed, and on a material change demands the note and the effect and creates version N+1. Un-publishing (status 0) is a separate,
 * explicit act and never touches the version.
 *
 * PRODUCT CARDS ARE EXEMPT FROM THE LESSON RULE. A course whose subject_category is 'Product Learning' (the "G2G Sales" and "ScholarClone Sales" cards seeded by lms:seed-product-learning) has no
 * lessons BY DESIGN: it opens an external product page. It publishes, re-publishes and versions like any course, without the lesson requirement; its hash is built from the card
 * (title, category, type), and nobody ever completes it, so no effect reaches anyone.
 *
 * ── WHAT IS NOT HERE ────────────────────────────────────────────────────────
 *
 * No notification is sent. `course.version_published` is recorded (audit trail), and the people a `require` re-opens see the course in My Learning and Assignments; telling them by e-mail
 * or inbox is a reactor and a template, which is a separate decision (see the S2 report).
 *
 * Every query carries the organisation of the caller's resolved identity (never a request field); a course or enrolment of another organisation changes nothing and answers 404.
 */
final class CourseVersions
{
    public const EFFECT_NONE = 'none';

    public const EFFECT_REFRESHER = 'refresher';

    public const EFFECT_REQUIRE = 'require';

    public const EFFECTS = [self::EFFECT_NONE, self::EFFECT_REFRESHER, self::EFFECT_REQUIRE];

    public const EVENT = 'course.version_published';

    public const TABLE = 'lms_course_versions';

    /** subject_category of the product-website cards: no lessons by design. */
    public const PRODUCT_CATEGORY = 'Product Learning';

    public const NO_LESSON_MESSAGE = 'A course needs at least one lesson before it is published';

    public const NOTE_MIN = 5;

    public const NOTE_MAX = 500;

    public const DEFAULT_DUE_DAYS = 30;

    public function __construct(
        private readonly CourseAssessmentGate $gate,
        private readonly CourseCompletion $completion,
        private readonly CourseLifecycle $lifecycle,
        private readonly EventRecorder $events,
    ) {
    }

    /** Which parts of the schema exist, each asked once per public call (a back end can be deployed before its migrations). @var array<string,mixed> */
    private array $flags = [];

    // =============================================================================================
    //  READS
    // =============================================================================================

    /** The course's content version (1 when the column does not exist yet, or the course is unknown). */
    public function currentVersion(int $tenant, int $courseId): int
    {
        if (! $this->has('content_version')) {
            return 1;
        }

        $version = (int) DB::table('sub_std_map')->where('id', $courseId)->where('sub_institute_id', $tenant)->value('content_version');

        return max(1, $version);
    }

    /** The course's content version, or null while course versions are not installed (no `content_version` column): the ledger then keeps writing what it always wrote. */
    public function installedVersionOf(int $tenant, int $courseId): ?int
    {
        $this->flags = [];

        return $this->has('content_version') ? $this->currentVersion($tenant, $courseId) : null;
    }

    /**
     * LMS-001 for the older writers that can still set status 1 (PUT /lms/courses/{id}, POST /lms/courses, the catalogue's bulk Activate): the sentence that says why this course may not go
     * live, or null when it may. The same rule as the publish route: one live lesson, product cards exempt. $courseId is null for a course that does not exist yet (it has no lessons).
     */
    public function goLiveRefusal(?int $courseId, ?string $category): ?string
    {
        if (strcasecmp(trim((string) $category), self::PRODUCT_CATEGORY) === 0) {
            return null;
        }

        $lessons = $courseId === null ? 0 : DB::table('content_master')->where('subject_id', $courseId)->whereNull('deleted_at')->count();

        return $lessons < 1 ? self::NO_LESSON_MESSAGE : null;
    }

    /** Is this course one of the product-website cards (no lessons by design)? */
    public function isProductCard(object $course): bool
    {
        return strcasecmp(trim((string) ($course->subject_category ?? '')), self::PRODUCT_CATEGORY) === 0;
    }

    /**
     * What the course is right now, as far as versions care: the hash and the figures that go with it.
     *
     * @return array{hash:string, lesson_count:int, paper_id:?int, question_ids:list<int>, product_card:bool}
     */
    public function snapshot(int $tenant, int $courseId, ?object $course = null): array
    {
        $course ??= DB::table('sub_std_map')->where('id', $courseId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first();

        if ($course && $this->isProductCard($course)) {
            // the card itself is the content: renaming it, or moving it to another category or type, is a material change
            return [
                'hash' => sha1(json_encode(['card' => [(string) $course->display_name, (string) $course->subject_category, (string) ($course->subject_type ?? '')]])),
                'lesson_count' => 0,
                'paper_id' => null,
                'question_ids' => [],
                'product_card' => true,
            ];
        }

        // Live lessons in the order a learner meets them: chapter order, then lesson order. The position is the index in that list, so a reorder (of lessons or of chapters) changes the hash.
        $lessons = DB::table('content_master as c')
            ->leftJoin('chapter_master as h', 'h.id', '=', 'c.chapter_id')
            ->where('c.subject_id', $courseId)
            ->whereNull('c.deleted_at')
            ->orderByRaw('COALESCE(h.sort_order, 0)')
            ->orderBy('c.chapter_id')
            ->orderByRaw('COALESCE(c.sort_order, 0)')
            ->orderBy('c.id')
            ->get(['c.id', 'c.title', 'c.file_type'])
            ->values()
            ->map(fn ($lesson, $index) => [(int) $lesson->id, (string) $lesson->title, (string) $lesson->file_type, $index + 1])
            ->all();

        $paper = $this->gate->paperFor($tenant, $courseId);
        $questionIds = [];
        if ($paper) {
            $listed = collect(explode(',', (string) $paper->question_ids))->map(fn ($id) => (int) trim($id))->filter()->unique()->values()->all();
            $questionIds = $listed === [] ? [] : DB::table('lms_question_master')->whereIn('id', $listed)->whereNull('deleted_at')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        return [
            'hash' => sha1(json_encode(['lessons' => $lessons, 'paper' => $paper ? (int) $paper->id : null, 'questions' => $questionIds])),
            'lesson_count' => count($lessons),
            'paper_id' => $paper ? (int) $paper->id : null,
            'question_ids' => $questionIds,
            'product_card' => false,
        ];
    }

    /**
     * The version log of one course, newest first, with who published each and when. The course must be this organisation's.
     *
     * A course that is LIVE and has no log yet gets its baseline (version 1, "Version history starts here") the first time somebody looks, so the next material change has something to be
     * compared with. That is the only write a read makes, and it is the same for every caller.
     *
     * @return array{course_id:int, status:int, content_version:int, versions:list<array<string,mixed>>}|null  null = no such course here
     */
    public function history(int $tenant, int $courseId, ?int $actorId = null): ?array
    {
        $this->flags = [];
        $course = $this->course($tenant, $courseId);
        if (! $course) {
            return null;
        }

        if ($this->versioning() && (int) $course->status === 1) {
            $this->ensureBaseline($tenant, $course, $actorId);
        }

        $rows = $this->versioning() ? $this->versionRows($tenant, $courseId)->sortByDesc('version')->values() : collect();

        $authors = $rows->pluck('published_by')->filter()->unique()->values()->all();
        $names = $authors === [] ? collect() : DB::table('tbluser')->whereIn('id', $authors)->get(['id', 'first_name', 'last_name'])->keyBy('id');

        return [
            'course_id' => $courseId,
            'status' => (int) $course->status,
            'content_version' => $this->currentVersion($tenant, $courseId),
            'versions' => $rows->map(fn ($row) => [
                'version' => (int) $row->version,
                'change_note' => $row->change_note,
                'after_completion' => (string) $row->after_completion,
                'lesson_count' => (int) $row->lesson_count,
                'published_by' => $row->published_by !== null ? (int) $row->published_by : null,
                'published_by_name' => $row->published_by !== null && $names->has($row->published_by) ? trim($names[$row->published_by]->first_name . ' ' . $names[$row->published_by]->last_name) : null,
                'published_at' => (string) $row->published_at,
            ])->all(),
        ];
    }

    /**
     * One signed-in learner's version picture, for every course they are enrolled on (newest enrolment per course). Own data only: the caller passes their own id.
     *
     * @return list<array<string,mixed>>
     */
    public function learnerVersions(int $tenant, int $userId): array
    {
        $this->flags = [];

        $courseCols = $this->has('content_version') ? ['s.content_version'] : [DB::raw('1 as content_version')];
        $enrolCols = ['e.id', 'e.course_id', 'e.status', 'e.updated_at'];
        foreach (['completed_at', 'completed_version'] as $column) {
            $enrolCols[] = $this->has($column) ? 'e.' . $column : DB::raw('NULL as ' . $column);
        }

        $rows = DB::table('lms_course_enroll as e')
            ->join('sub_std_map as s', 's.id', '=', 'e.course_id')
            ->where('e.user_id', $userId)
            ->where(fn ($q) => $q->where('e.sub_institute_id', $tenant)->orWhereNull('e.sub_institute_id'))
            ->where('s.sub_institute_id', $tenant)
            ->whereNull('e.deleted_at')
            ->whereNull('s.deleted_at')
            ->whereIn('e.status', ['enrolled', 'in-progress', 'completed'])
            ->orderBy('e.id')
            ->get(array_merge($enrolCols, $courseCols));

        $newest = [];
        foreach ($rows as $row) {
            $newest[(int) $row->course_id] = $row;   // the newest enrolment is the one the learner is looking at
        }

        $log = $this->has('versions') && $newest !== []
            ? DB::table(self::TABLE)->where('sub_institute_id', $tenant)->whereIn('course_id', array_keys($newest))->orderBy('version')->get()->groupBy('course_id')
            : collect();

        $out = [];
        foreach ($newest as $courseId => $enrol) {
            $out[] = $this->picture($tenant, $userId, (int) $courseId, $enrol, $log->get($courseId, collect()));
        }

        return $out;
    }

    // =============================================================================================
    //  THE PUBLISH GATE
    // =============================================================================================

    /**
     * Publish a course, or (dry run) say what publishing would do.
     *
     * $input: change_note, after_completion, due_in_days. The answer is an array with `ok`, `http` and, on a refusal, `message` and `errors`; on success `data`.
     *
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function publish(int $tenant, int $courseId, ?int $actorId, array $input = [], bool $dryRun = false): array
    {
        $this->flags = [];

        $course = $this->course($tenant, $courseId);
        if (! $course) {
            return $this->refuse(404, 'Course not found');
        }

        $snapshot = $this->snapshot($tenant, $courseId, $course);
        $card = $snapshot['product_card'];

        // LMS-001. A product card has no lessons by design and is exempt; every other course needs one.
        if (! $card && $snapshot['lesson_count'] < 1) {
            return $this->refuse(422, self::NO_LESSON_MESSAGE, ['lessons' => [self::NO_LESSON_MESSAGE]]);
        }

        $versioning = $this->versioning();
        $latest = $versioning ? $this->versionRows($tenant, $courseId)->last() : null;
        $current = $latest ? (int) $latest->version : 0;
        $first = $versioning && $latest === null;
        $changed = $latest !== null && ! hash_equals((string) $latest->content_hash, $snapshot['hash']);
        $next = $first ? 1 : ($changed ? $current + 1 : max($current, 1));
        $completed = $card ? [] : $this->completedLearners($tenant, $courseId);

        $facts = [
            'changed' => $changed,
            'first_publish' => $first,
            'completed_learners' => count($completed),
            'lesson_count' => $snapshot['lesson_count'],
            'lesson_required' => ! $card,
            'product_card' => $card,
            'version_current' => $current > 0 ? $current : null,
            'version_next' => $next,
            'needs_note' => $changed,
            'assessment_changed' => $changed && $latest->quiz_paper_id !== null && (int) $latest->quiz_paper_id !== (int) ($snapshot['paper_id'] ?? 0),
            'status' => (int) $course->status,
            'versioning' => $versioning,
        ];

        if ($dryRun) {
            return $this->ok(200, 'Nothing was published.', $facts);
        }

        // ---- a material change must come with a note and an effect
        $errors = [];
        $note = trim((string) ($input['change_note'] ?? ''));
        $effect = (string) ($input['after_completion'] ?? '');
        $dueInDays = self::DEFAULT_DUE_DAYS;

        if ($changed) {
            $length = mb_strlen($note);
            if ($length < self::NOTE_MIN || $length > self::NOTE_MAX) {
                $errors['change_note'] = ['Say what changed, in ' . self::NOTE_MIN . ' to ' . self::NOTE_MAX . ' characters.'];
            }
            if (! in_array($effect, self::EFFECTS, true)) {
                $errors['after_completion'] = ['Choose what happens to people who already completed this course: none, refresher or require.'];
            }
            if (array_key_exists('due_in_days', $input) && $input['due_in_days'] !== null && $input['due_in_days'] !== '') {
                $days = filter_var($input['due_in_days'], FILTER_VALIDATE_INT);
                if ($days === false || $days < 1 || $days > 365) {
                    $errors['due_in_days'] = ['Days to finish must be a whole number from 1 to 365.'];
                } else {
                    $dueInDays = $days;
                }
            }
            if ($errors !== []) {
                return $this->refuse(422, (string) collect($errors)->flatten()->first(), $errors);
            }
        } else {
            $effect = self::EFFECT_NONE;
            $note = $first ? ($this->validNote($note) ?? 'First published version.') : '';
        }

        // ---- the version and the status, together
        $created = false;
        try {
            DB::transaction(function () use ($tenant, $courseId, $actorId, $snapshot, $versioning, $first, $changed, $next, $note, $effect, &$created) {
                $set = ['status' => 1, 'updated_by' => $actorId, 'updated_at' => now()];

                if ($versioning && ($first || $changed)) {
                    DB::table(self::TABLE)->insert([
                        'sub_institute_id' => $tenant,
                        'course_id' => $courseId,
                        'version' => $next,
                        'change_note' => $note !== '' ? $note : null,
                        'after_completion' => $effect,
                        'lesson_count' => $snapshot['lesson_count'],
                        'content_hash' => $snapshot['hash'],
                        'quiz_paper_id' => $snapshot['paper_id'],
                        'published_by' => $actorId,
                        'published_at' => now(),
                        'created_at' => now(),
                    ]);
                    $created = true;
                    if ($this->has('content_version')) {
                        $set['content_version'] = $next;
                    }
                }

                DB::table('sub_std_map')->where('id', $courseId)->where('sub_institute_id', $tenant)->update($set);
            });
        } catch (UniqueConstraintViolationException) {
            // two administrators published at the same moment; the database allowed one row for that version
            return $this->refuse(409, 'Someone else published this course a moment ago. Reload the page and look at the version history before publishing again.');
        }

        // ---- the effect on people who already completed it
        $effects = ['reopened' => 0, 'recompleted' => 0, 'assigned' => 0, 'failed' => 0];
        if ($created && $changed && $effect === self::EFFECT_REQUIRE) {
            $effects = $this->applyRequire($tenant, $courseId, $actorId, $completed, $dueInDays);
        }

        if ($created) {
            $this->announce($tenant, $courseId, $actorId, $next, $note, $effect, $snapshot['lesson_count'], count($completed), $effects);
        }

        // the course may have just gone live without a valid assessment: the administrator's "Needs an assessment" alert follows (as the old status save did)
        $this->gate->syncQuietly($tenant, $courseId, $actorId);

        return $this->ok(200, $created && $changed ? "Version {$next} published." : 'Course published.', [
            'course_id' => $courseId,
            'status' => 1,
            'content_version' => $versioning ? $next : 1,
            'version_created' => $created,
            'first_publish' => $first,
            'change_note' => $created ? ($note !== '' ? $note : null) : null,
            'after_completion' => $created ? $effect : null,
            'lesson_count' => $snapshot['lesson_count'],
            'completed_learners' => count($completed),
            'versioning' => $versioning,
        ] + $effects);
    }

    // =============================================================================================
    //  THE LEARNER TAKES A REFRESHER
    // =============================================================================================

    /**
     * A learner re-opens their OWN completed enrolment because a newer version of the course exists. The ledger row is written first, then the sync decides whether anything is outstanding.
     *
     * @return array<string,mixed> ok/http/message and, on success, data (the learner's picture of the course afterwards)
     */
    public function takeRefresher(int $tenant, int $userId, int $courseId, ?int $actorId = null): array
    {
        $this->flags = [];

        $course = $this->course($tenant, $courseId);
        $enrol = $course ? $this->newestEnrolment($tenant, $userId, $courseId) : null;
        if (! $course || ! $enrol) {
            return $this->refuse(404, 'You have no enrolment on this course.');
        }
        if ($enrol->status !== 'completed') {
            return $this->refuse(409, 'You have not completed this course, so there is nothing to refresh.');
        }

        $rows = $this->versioning() ? $this->versionRows($tenant, $courseId) : collect();
        $current = $this->currentVersion($tenant, $courseId);
        $held = $this->completedVersionOf($enrol, $rows);
        if ($current <= $held) {
            return $this->refuse(409, 'You already hold the latest version of this course.');
        }

        $result = $this->reopenEnrolment($tenant, $enrol, $courseId, $held, $actorId);
        if (! $result['reopened']) {
            return $this->refuse(409, 'This enrolment changed a moment ago. Reload the page.');
        }

        $after = $this->newestEnrolment($tenant, $userId, $courseId);

        return $this->ok(200, $result['completed'] ? 'You are up to date: nothing in this version was left for you to do.' : 'The course is open again. Finish what is new to level up.', [
            'course_id' => $courseId,
            'content_version' => $current,
            'completed' => $result['completed'],
            'state' => $result['state'],
            'enrolment_id' => (int) $enrol->id,
            'from_version' => $held,
            'picture' => $after ? $this->picture($tenant, $userId, $courseId, $after, $rows) : null,
        ]);
    }

    // =============================================================================================
    //  THE STAMPS (called from the completion paths)
    // =============================================================================================

    /**
     * An enrolment just completed: remember which version of the course it was. Stamps the learner's newest completed enrolment (`completed_version`) and the certificate that was issued for it
     * (`course_version`, once: a certificate keeps the version it was earned on). The completion-ledger row is stamped when it is written (CourseLifecycle::appendHistory). Idempotent, never
     * throws: the completion is the fact and a stamp that cannot be written must not undo it.
     */
    public function stampCompletion(int $tenant, int $userId, int $courseId, ?int $certificateId = null): void
    {
        $this->flags = [];
        $this->stamp($tenant, $userId, $courseId, $certificateId);
    }

    private function stamp(int $tenant, int $userId, int $courseId, ?int $certificateId = null): void
    {
        try {
            if (! $this->has('content_version')) {
                return;   // versions are not installed: nothing to stamp
            }
            $version = $this->currentVersion($tenant, $courseId);

            if ($this->has('completed_version')) {
                $enrol = $this->newestEnrolment($tenant, $userId, $courseId);
                if ($enrol && $enrol->status === 'completed' && (int) ($enrol->completed_version ?? 0) !== $version) {
                    DB::table('lms_course_enroll')->where('id', $enrol->id)->update(['completed_version' => $version]);
                }
            }

            if ($certificateId !== null && $this->has('certificate_version')) {
                DB::table('lms_certificates')->where('id', $certificateId)->where('user_id', $userId)->where('course_id', $courseId)->whereNull('course_version')->update(['course_version' => $version]);
            }
        } catch (\Throwable $e) {
            Log::warning('course version not stamped', ['course_id' => $courseId, 'user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * A learner whose enrolment a newer version RE-OPENED has now done everything again; complete it. Called by CourseLifecycle::syncLearner in the two states it leaves alone (a learner who holds
     * a certificate, and a learner waiting on a valid assessment), because for those the old rule has nobody to write the completion: the certificate already exists and the quiz was passed
     * before the version changed. A course WITHOUT a valid assessment is completed by CourseLifecycle itself.
     *
     * Only a re-opened enrolment is touched (`completed_version` set and lower than the course's version), only when every lesson and counted session is done, and only when the learner has
     * passed the assessment paper the course has NOW (a replaced paper must be passed again; edits inside the same paper keep the old pass). Returns whether it completed the enrolment.
     */
    public function settleReopened(int $tenant, int $userId, int $courseId, ?int $actorId = null): bool
    {
        $this->flags = [];

        return $this->settle($tenant, $userId, $courseId, $actorId);
    }

    private function settle(int $tenant, int $userId, int $courseId, ?int $actorId = null): bool
    {
        if (! $this->has('completed_version')) {
            return false;
        }

        $enrol = $this->newestEnrolment($tenant, $userId, $courseId);
        $current = $this->currentVersion($tenant, $courseId);
        if (! $enrol || $enrol->status === 'completed' || $enrol->completed_version === null || (int) $enrol->completed_version >= $current) {
            return false;
        }

        $figures = $this->completion->figures($userId, $courseId, $tenant);
        if (! $this->completion->isComplete($figures)) {
            return false;
        }

        $assessment = $this->gate->assess($tenant, $courseId);
        if (! $assessment['valid'] || ! $this->gate->attemptState($tenant, $userId, (int) $assessment['paper_id'])['passed']) {
            return false;
        }

        $now = now();
        $certificate = DB::table('lms_certificates')->where('user_id', $userId)->where('course_id', $courseId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))->whereNull('deleted_at')->orderBy('id')->first(['id']);

        $changed = false;
        DB::transaction(function () use ($enrol, $tenant, $userId, $courseId, $now, $current, $certificate, &$changed) {
            $set = ['status' => 'completed', 'updated_at' => $now, 'completed_version' => $current];
            if ($this->has('completed_at')) {
                $set['completed_at'] = $now;
            }

            // the conditional UPDATE is the lock: of two callers racing, one changes the row and writes the ledger
            $changed = DB::table('lms_course_enroll')->where('id', $enrol->id)->whereIn('status', ['enrolled', 'in-progress'])->update($set) === 1;
            if (! $changed) {
                return;
            }

            DB::table('lms_assignments')->where('user_id', $userId)->where('course_id', $courseId)
                ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))->whereNull('deleted_at')
                ->update(['status' => 'Completed', 'progress' => 100, 'updated_at' => $now]);

            $this->lifecycle->appendHistory($tenant, $userId, $courseId, CourseLifecycle::SOURCE_ASSESSMENT, $certificate ? (int) $certificate->id : null, $now, $current);
        });

        if ($changed) {
            $this->gate->clearAwaiting($tenant, $userId, $courseId);
        }

        return $changed;
    }

    // =============================================================================================
    //  private: the effect of "require"
    // =============================================================================================

    /**
     * Re-open every live completed enrolment of the course (one per person, the newest), one by one, each in its own try: one learner's failure never stops the rest.
     *
     * @param  list<object>  $completed
     * @return array{reopened:int, recompleted:int, assigned:int, failed:int}
     */
    private function applyRequire(int $tenant, int $courseId, ?int $actorId, array $completed, int $dueInDays): array
    {
        $out = ['reopened' => 0, 'recompleted' => 0, 'assigned' => 0, 'failed' => 0];
        // the log as it stood BEFORE the version just published: an enrolment last touched a minute ago must not read as "completed on the new version"
        $next = (int) $this->currentVersion($tenant, $courseId);
        $before = $this->versionRows($tenant, $courseId)->filter(fn ($row) => (int) $row->version < $next)->values();
        $due = now()->addDays($dueInDays)->toDateString();

        foreach ($completed as $enrol) {
            try {
                $held = min($this->completedVersionOf($enrol, $before), max(1, $next - 1));
                $result = $this->reopenEnrolment($tenant, $enrol, $courseId, $held, $actorId);
                if (! $result['reopened']) {
                    continue;
                }
                $out['reopened']++;

                if ($result['completed']) {
                    $out['recompleted']++;   // nothing outstanding: the person is up to date at once, and there is nothing to assign

                    continue;
                }

                $this->versionAssignment($tenant, (int) $enrol->user_id, $courseId, $due, (int) ($result['state']['percent'] ?? 0), $actorId);
                $out['assigned']++;
            } catch (\Throwable $e) {
                $out['failed']++;
                Log::warning('course version: a completed learner could not be re-opened', ['course_id' => $courseId, 'user_id' => $enrol->user_id ?? null, 'error' => $e->getMessage()]);
            }
        }

        return $out;
    }

    /**
     * Re-open ONE completed enrolment. Order matters: the ledger first (so the completion being superseded is recorded however the rest goes), then the enrolment, then the one completion
     * door, which completes the person again at once when nothing is outstanding.
     *
     * @return array{reopened:bool, completed:bool, state:array<string,mixed>}
     */
    private function reopenEnrolment(int $tenant, object $enrol, int $courseId, int $fromVersion, ?int $actorId): array
    {
        $userId = (int) $enrol->user_id;

        $set = ['status' => 'in-progress', 'updated_at' => now()];
        if ($this->has('completed_at')) {
            $set['completed_at'] = null;   // the old day lives in the ledger; the new completion stamps its own
        }
        if ($this->has('completed_version')) {
            $set['completed_version'] = $fromVersion;   // KEPT: it says which version the person had
        }

        // The ledger row and the re-open are one step: the enrolment is looked at again inside it (the list was read a moment ago, and an administrator may have changed this row since),
        // and a row that is no longer completed gets neither - a completion that was not superseded is not written down as one.
        $changed = false;
        DB::transaction(function () use ($tenant, $enrol, $courseId, $fromVersion, $set, &$changed) {
            if (! DB::table('lms_course_enroll')->where('id', $enrol->id)->where('status', 'completed')->lockForUpdate()->exists()) {
                return;
            }

            $this->recordPriorCompletion($tenant, $enrol, $courseId, $fromVersion);
            $changed = DB::table('lms_course_enroll')->where('id', $enrol->id)->where('status', 'completed')->update($set) === 1;
        });

        if (! $changed) {
            return ['reopened' => false, 'completed' => false, 'state' => []];
        }

        // quietly: the enrolment is already re-opened and that is the fact; a sync that fails is repeated by the learner's next action
        $state = $this->lifecycle->syncLearnerQuietly($tenant, $userId, $courseId, $actorId);

        $completed = (bool) ($state['completed'] ?? false);
        if (! $completed) {
            // a learner who holds a certificate (or waits on a valid assessment) is left alone by the door; this settles one who has nothing left to do
            $completed = $this->settle($tenant, $userId, $courseId, $actorId);
        }
        if ($completed) {
            $this->stamp($tenant, $userId, $courseId);
        }

        return ['reopened' => true, 'completed' => $completed, 'state' => $state];
    }

    /**
     * The completion that a re-open supersedes must be in the ledger. A completion written by S1 is already there (its version is filled here when it was still empty); one that predates the
     * ledger is written now, from what the enrolment and the certificate say.
     */
    private function recordPriorCompletion(int $tenant, object $enrol, int $courseId, int $version): void
    {
        if (! $this->has('history')) {
            return;
        }

        $userId = (int) $enrol->user_id;
        $table = CourseLifecycle::HISTORY_TABLE;
        $mine = fn () => DB::table($table)->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('course_id', $courseId);

        if ($this->has('history_version')) {
            $unversioned = $mine()->whereNull('course_version')->orderByDesc('id')->first(['id']);
            if ($unversioned) {
                DB::table($table)->where('id', $unversioned->id)->update(['course_version' => $version]);

                return;
            }
            if ($mine()->where('course_version', $version)->exists()) {
                return;
            }
        } elseif ($mine()->exists()) {
            return;
        }

        $certificate = DB::table('lms_certificates')->where('user_id', $userId)->where('course_id', $courseId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))->whereNull('deleted_at')->orderBy('id')->first(['id']);

        $when = $enrol->completed_at ?? $enrol->updated_at ?? now();
        $this->lifecycle->appendHistory(
            $tenant,
            $userId,
            $courseId,
            $certificate ? CourseLifecycle::SOURCE_ASSESSMENT : CourseLifecycle::SOURCE_LESSONS_ONLY,
            $certificate ? (int) $certificate->id : null,
            $when,
            $this->has('history_version') ? $version : null
        );
    }

    /** The assignment that makes the re-opened course show in Assignments and My Learning: created, or the person's existing one pointed at the new work. */
    private function versionAssignment(int $tenant, int $userId, int $courseId, string $due, int $percent, ?int $actorId): void
    {
        $columns = $this->assignmentColumns();
        $has = fn (string $column) => in_array($column, $columns, true);

        $existing = DB::table('lms_assignments')->where('user_id', $userId)->where('course_id', $courseId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))->whereNull('deleted_at')->orderByDesc('id')->first();

        $values = ['status' => $percent > 0 ? 'In Progress' : 'Not Started', 'progress' => $percent, 'updated_at' => now()];
        foreach (['due_date' => $due, 'source' => 'version', 'approval_status' => 'approved'] as $column => $value) {
            if ($has($column)) {
                $values[$column] = $value;
            }
        }

        if ($existing) {
            DB::table('lms_assignments')->where('id', $existing->id)->update($values);

            return;
        }

        $new = ['user_id' => $userId, 'course_id' => $courseId, 'sub_institute_id' => $tenant, 'created_at' => now()] + $values;
        foreach (['assignment_type' => 'Mandatory', 'assigned_by' => 'system', 'assigned_on' => now(), 'assigned_by_id' => $actorId] as $column => $value) {
            if ($has($column)) {
                $new[$column] = $value;
            }
        }
        DB::table('lms_assignments')->insert($new);
    }

    /** `course.version_published`, once per version (the store's idempotency key), after the commit. It never fails the publish. */
    private function announce(int $tenant, int $courseId, ?int $actorId, int $version, string $note, string $effect, int $lessons, int $completed, array $effects): void
    {
        try {
            $this->events->record(
                self::EVENT,
                $tenant,
                'course',
                $courseId,
                $actorId,
                [
                    'course_id' => $courseId,
                    'version' => $version,
                    'change_note' => $note !== '' ? $note : null,
                    'after_completion' => $effect,
                    'lesson_count' => $lessons,
                    'completed_learners' => $completed,
                ] + $effects,
                null,
                self::EVENT . ':' . $tenant . ':' . $courseId . ':' . $version
            );
            app(AuditLogProjector::class)->catchUp();
        } catch (\Throwable $e) {
            $m = strtolower($e->getMessage());
            if (! str_contains($m, 'unique') && ! str_contains($m, 'duplicate')) {
                Log::warning('course.version_published not recorded', ['course_id' => $courseId, 'version' => $version, 'error' => $e->getMessage()]);
            }
        }
    }

    // =============================================================================================
    //  private: reading
    // =============================================================================================

    /** The learner's picture of one course. @return array<string,mixed> */
    private function picture(int $tenant, int $userId, int $courseId, object $enrol, Collection $rows): array
    {
        $current = max(1, (int) ($enrol->content_version ?? $this->currentVersion($tenant, $courseId)));
        $status = (string) $enrol->status;
        $hasCompleted = $status === 'completed' || ($enrol->completed_version ?? null) !== null;
        $held = $hasCompleted ? $this->completedVersionOf($enrol, $rows) : null;

        $newer = $held === null ? collect() : $rows->filter(fn ($row) => (int) $row->version > $held);
        $reopened = $status !== 'completed' && $held !== null && $held < $current;
        $available = $status === 'completed' && $held !== null && $held < $current
            && $newer->contains(fn ($row) => in_array($row->after_completion, [self::EFFECT_REFRESHER, self::EFFECT_REQUIRE], true));

        // the note that explains what is new: for a re-opened course the newest "require", otherwise the newest one that asks something of the person
        $relevant = null;
        if ($reopened) {
            $relevant = $newer->where('after_completion', self::EFFECT_REQUIRE)->last() ?? $newer->last();
        } elseif ($available) {
            $relevant = $newer->filter(fn ($row) => in_array($row->after_completion, [self::EFFECT_REFRESHER, self::EFFECT_REQUIRE], true))->last();
        }

        $left = null;
        if ($reopened) {
            $figures = $this->completion->figures($userId, $courseId, $tenant);
            $left = ['lessons' => max(0, $figures['content_total'] - $figures['content_done']), 'sessions' => max(0, $figures['session_total'] - $figures['session_done'])];
        }

        return [
            'course_id' => $courseId,
            'content_version' => $current,
            'completed_version' => $held,
            'status' => $status,
            'new_version_available' => $available,
            'reopened' => $reopened,
            'version' => $relevant ? (int) $relevant->version : null,
            'change_note' => $relevant ? $relevant->change_note : null,
            'published_at' => $relevant ? (string) $relevant->published_at : null,
            'after_completion' => $relevant ? (string) $relevant->after_completion : null,
            'left_to_do' => $left,
        ];
    }

    /**
     * The version of the course a completed (or re-opened) enrolment was last completed on. A stamped number is the answer; an enrolment completed before versions existed has none, and then it is
     * the highest version that was already published on the day it was completed (1 when there is no log).
     */
    private function completedVersionOf(object $enrol, Collection $rows): int
    {
        if (($enrol->completed_version ?? null) !== null) {
            return max(1, (int) $enrol->completed_version);
        }

        $when = (string) ($enrol->completed_at ?? $enrol->updated_at ?? '');
        if ($when === '' || $rows->isEmpty()) {
            return 1;
        }

        $already = $rows->filter(fn ($row) => (string) $row->published_at <= $when);

        return $already->isEmpty() ? 1 : max(1, (int) $already->max('version'));
    }

    /** Newest live enrolment of this person on this course in this organisation (what the learner is looking at). */
    private function newestEnrolment(int $tenant, int $userId, int $courseId): ?object
    {
        return DB::table('lms_course_enroll')
            ->where('user_id', $userId)
            ->where('course_id', $courseId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))
            ->whereIn('status', ['enrolled', 'in-progress', 'completed'])
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->first() ?: null;
    }

    /**
     * Everyone whose newest live enrolment on the course is COMPLETED: active people of this organisation only, one enrolment each.
     *
     * @return list<object>
     */
    private function completedLearners(int $tenant, int $courseId): array
    {
        $rows = DB::table('lms_course_enroll as e')
            ->join('tbluser as u', 'u.id', '=', 'e.user_id')
            ->where('e.course_id', $courseId)
            ->where(fn ($q) => $q->where('e.sub_institute_id', $tenant)->orWhereNull('e.sub_institute_id'))
            ->where('u.sub_institute_id', $tenant)
            ->where('u.status', 1)
            ->whereNull('e.deleted_at')
            ->whereIn('e.status', ['enrolled', 'in-progress', 'completed'])
            ->orderBy('e.id')
            ->get(['e.*']);

        $newest = [];
        foreach ($rows as $row) {
            $newest[(int) $row->user_id] = $row;
        }

        return array_values(array_filter($newest, fn ($row) => $row->status === 'completed'));
    }

    private function course(int $tenant, int $courseId): ?object
    {
        return DB::table('sub_std_map')->where('id', $courseId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first() ?: null;
    }

    /** The version log of a course, oldest first. */
    private function versionRows(int $tenant, int $courseId): Collection
    {
        return DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('course_id', $courseId)->orderBy('version')->get();
    }

    /** Version 1 for a live course that has no log yet; idempotent, never throws. */
    private function ensureBaseline(int $tenant, object $course, ?int $actorId): void
    {
        try {
            if (DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('course_id', $course->id)->exists()) {
                return;
            }
            $snapshot = $this->snapshot($tenant, (int) $course->id, $course);
            DB::table(self::TABLE)->insert([
                'sub_institute_id' => $tenant,
                'course_id' => (int) $course->id,
                'version' => 1,
                'change_note' => 'Version history starts here.',
                'after_completion' => self::EFFECT_NONE,
                'lesson_count' => $snapshot['lesson_count'],
                'content_hash' => $snapshot['hash'],
                'quiz_paper_id' => $snapshot['paper_id'],
                'published_by' => null,
                'published_at' => now(),
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // another reader wrote it first, or the table is not there: either way the log is as it should be
        }
    }

    private function validNote(string $note): ?string
    {
        $length = mb_strlen($note);

        return $length >= self::NOTE_MIN && $length <= self::NOTE_MAX ? $note : null;
    }

    // =============================================================================================
    //  private: small things
    // =============================================================================================

    /** Is versioning installed (the log table and the course's counter)? */
    private function versioning(): bool
    {
        return $this->has('versions') && $this->has('content_version');
    }

    private function has(string $what): bool
    {
        if (! array_key_exists($what, $this->flags)) {
            $this->flags[$what] = match ($what) {
                'versions' => EvidenceSchema::hasTable(self::TABLE),
                'content_version' => EvidenceSchema::hasColumn('sub_std_map', 'content_version'),
                'completed_version' => EvidenceSchema::hasColumn('lms_course_enroll', 'completed_version'),
                'completed_at' => EvidenceSchema::hasColumn('lms_course_enroll', 'completed_at'),
                'certificate_version' => EvidenceSchema::hasColumn('lms_certificates', 'course_version'),
                'history' => EvidenceSchema::hasTable(CourseLifecycle::HISTORY_TABLE),
                'history_version' => EvidenceSchema::hasColumn(CourseLifecycle::HISTORY_TABLE, 'course_version'),
                default => false,
            };
        }

        return (bool) $this->flags[$what];
    }

    /** @return list<string> */
    private function assignmentColumns(): array
    {
        return $this->flags['assignment_columns'] ??= EvidenceSchema::columns('lms_assignments');
    }

    /** @param  array<string,mixed>  $data */
    private function ok(int $http, string $message, array $data): array
    {
        return ['ok' => true, 'http' => $http, 'message' => $message, 'data' => $data];
    }

    /** @param  array<string,mixed>  $errors */
    private function refuse(int $http, string $message, array $errors = []): array
    {
        return ['ok' => false, 'http' => $http, 'message' => $message, 'errors' => $errors];
    }
}
