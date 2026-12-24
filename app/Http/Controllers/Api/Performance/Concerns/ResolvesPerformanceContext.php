<?php

namespace App\Http\Controllers\Api\Performance\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Services\Performance\RatingScale;
use App\Support\Performance\PerformanceTeam;
use App\Support\SubjectAuthority;
use Illuminate\Validation\ValidationException;

/**
 * Shared request context, filters, paging, response envelope and activity
 * logging for the Performance & Rewards Center API.
 *
 * Mirrors ResolvesCompetencyContext: every endpoint under /api/performance/* is
 * token authenticated (Sanctum personal access token passed as `token`) and
 * tenant scoped by sub_institute_id.
 *
 * IMPORTANT - the `user_id` trap. On every /api/performance/* call `user_id` is
 * the CONTEXT ACTOR (whoever pressed the button), never the subject. A controller
 * that writes an owner column must take the subject from `user_id_target`, and
 * filter on it with `user_id_filter`. Writing the raw request `user_id` into an
 * owner column silently reassigns the record to the actor - exactly the bug that
 * bit CertificationController::update in the Competency module.
 *
 * ── AND THE TRAP THAT WARNING DOES NOT COVER ────────────────────────────────
 *
 * The advice above was followed faithfully, and it is about ATTRIBUTION: taking
 * the subject from `user_id_target` puts the right person's name on the row. It
 * says nothing about WHO MAY NAME THAT PERSON.
 *
 * This trait was written as a copy of ResolvesCompetencyContext. It copied the
 * context resolver, the filter normaliser, the paging helpers, the response
 * envelope, the activity logger and the diff builder - and did not copy
 * competencySubject(). So no controller using it could have called one, and 47
 * endpoints enforced the tenant boundary and no ownership boundary at all: any
 * authenticated employee could set any colleague's rating, approve their
 * appraisal, or award their bonus.
 *
 * That is the module looking careful with its carefulness pointed elsewhere.
 * performanceSubject() below is the missing half.
 */
trait ResolvesPerformanceContext
{
    use ResolvesApiIdentity;

    /**
     * @return array{sub_institute_id:int, user_id:int|null}|\Illuminate\Http\JsonResponse
     */
    protected function performanceContext(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);

        if (!is_array($identity)) {
            return $identity;
        }

        return [
            'sub_institute_id' => $identity['sub_institute_id'],
            'user_id'          => $identity['user_id'],
            // what is worked out for the caller during THIS call (the line manager's team), remembered here and nowhere else: the context is made again for the next call, so a reporting line
            // changed a moment ago is always seen (a controller object is not a safe place for it: the router keeps one for as long as the application lives, and so do the tests)
            'memo'             => new \ArrayObject(),
        ];
    }

    /**
     * Resolve the SUBJECT of a performance request - the employee whose review,
     * goal, appraisal, compensation or bonus record is being read or written -
     * and refuse when the caller may not act on them.
     *
     * The missing half of this trait. Deliberately identical in contract to
     * ResolvesCompetencyContext::competencySubject(), because 18 call sites
     * already depend on that shape and a second shape is a second thing to get
     * wrong:
     *
     *   returns int on success, JsonResponse on refusal;
     *   404 for a cross-tenant or nonexistent id, checked BEFORE the ownership
     *       rule so an elevated caller cannot probe another organisation for
     *       which ids exist;
     *   403 for an id that exists in this tenant but is not the caller's to
     *       touch.
     *
     * The tier is PEOPLE_MANAGERS, not HR_ELEVATED: a reporting manager rates
     * their reports and a department head owns their department's reviews, and
     * excluding them would break the thing this module is for.
     *
     * A reporting manager or a department head reaches only the people of their own TEAM (the owner's decision of 23 Dec 2026, App\Support\Performance\PerformanceTeam): after the
     * verdict says yes, a person outside the team is refused with its own sentence. The order is unchanged and carries the meaning: another organisation's id is a 404 first, so
     * the team question is never asked of an id that is not even in the organisation.
     *
     * @return int|\Illuminate\Http\JsonResponse
     */
    protected function performanceSubject(array $context, $requestedId, ?array $tier = null)
    {
        $subjectId = (int) $requestedId;

        $verdict = SubjectAuthority::verdict(
            (int) ($context['user_id'] ?? 0),
            $subjectId,
            $context['sub_institute_id'],
            $tier ?? SubjectAuthority::PEOPLE_MANAGERS
        );

        if ($verdict === SubjectAuthority::OK) {
            return $this->performanceReaches($context, $subjectId) ? $subjectId : $this->performanceOutsideTeam();
        }

        // 404 before 403, so a cross-tenant id cannot be probed for existence.
        return $verdict === SubjectAuthority::NOT_FOUND
            ? $this->performanceError('Employee not found', 404)
            : $this->performanceError('You may only access your own performance records.', 403);
    }

    /** What a reporting manager or a department head is told when the person is not in their team. */
    protected const OUTSIDE_TEAM_MESSAGE = 'You can only open the records of the people in your team.';

    protected function performanceOutsideTeam()
    {
        return $this->performanceError(self::OUTSIDE_TEAM_MESSAGE, 403);
    }

    /**
     * Does the caller reach this person (a record about them, a rating of them, their name in a list)? A line manager's team is worked out ONCE for the life of this controller (one request);
     * HR, executives and auditors reach everybody, an ordinary employee only themself (PerformanceTeam::includes() answers for them).
     */
    protected function performanceReaches(array $context, $personId): bool
    {
        $callerId = (int) ($context['user_id'] ?? 0);
        $person = (int) $personId;

        if ($callerId > 0 && $person > 0 && $person === $callerId) {
            return true;
        }

        $team = $this->performanceLineManagerTeam($context);

        if ($team !== null) {
            return $person > 0 && in_array($person, $team, true);
        }

        return PerformanceTeam::includes($callerId, (int) ($context['sub_institute_id'] ?? 0), $person);
    }

    /**
     * Does the caller reach this review ONLY because it names them as its manager (its person is outside their reach)? That caller is given THE REVIEW, its notes, attachments and activity, and
     * nothing else about the person: not their other reviews, not how many pay revisions or bonuses they have, not their goals or their competency gap (BE-T rule 4: "the person's OTHER
     * records stay out of reach").
     */
    protected function performanceReachesReviewOnlyByName(array $context, int $personId, int $managerId): bool
    {
        $callerId = (int) ($context['user_id'] ?? 0);

        return $callerId > 0 && $managerId === $callerId && !$this->performanceReaches($context, $personId);
    }

    /**
     * Does the caller reach this REVIEW? Yes for the person it is about, for the manager named on it (HR named them, and the review is theirs whoever its person is), and for whoever
     * reaches its person (HR, executives and auditors: everybody; a reporting manager or a department head: their team). No for everybody else.
     *
     * @param  object  $review  a row of s_performance_reviews (user_id, manager_id)
     */
    protected function performanceReachesReview(array $context, $review): bool
    {
        $callerId = (int) ($context['user_id'] ?? 0);

        if ($callerId > 0 && (int) ($review->manager_id ?? 0) === $callerId) {
            return true;
        }

        return $this->performanceReaches($context, (int) ($review->user_id ?? 0));
    }

    /**
     * Narrow a LIST of rows to the people the caller reaches, for the lists a reporting manager or a department head works from: HR, executives and auditors are not narrowed; a line
     * manager gets their team's rows (themself included) and, when `$managerColumn` names the column of the manager on the row, the rows that name them as that manager; anybody else gets
     * their own rows, exactly as scopePerformanceToSelf() does.
     *
     * Not used for the lists of pay revisions, bonuses and appraisals: those a line manager has never read for anybody but themself, and what the team is paid is not something this
     * decision gave them.
     *
     * @param  string       $userColumn     the owner column on the query's own table
     * @param  string|null  $managerColumn  the column that names the row's manager, when it has one
     * @return bool  True when the query was narrowed.
     */
    protected function scopePerformanceToReach($query, array $context, string $userColumn, ?string $managerColumn = null): bool
    {
        $team = $this->performanceLineManagerTeam($context);

        if ($team === null) {
            return $this->scopePerformanceToSelf($query, $context, $userColumn);
        }

        $this->narrowPerformanceToTeam($query, $team, (int) $context['user_id'], $userColumn, $managerColumn);

        return true;
    }

    /**
     * The team of a reporting manager or a department head (themself included), for the figures and lists that are narrowed to it; null for everybody else, whose figures are not
     * narrowed to a team (HR, executives and auditors read the whole organisation; an ordinary employee has their own rows and nothing here).
     *
     * @return array<int, int>|null
     */
    protected function performanceLineManagerTeam(array $context): ?array
    {
        $callerId = (int) ($context['user_id'] ?? 0);
        $tenantId = (int) ($context['sub_institute_id'] ?? 0);
        $memo = $context['memo'] ?? null;
        $key = 'team:' . $callerId . ':' . $tenantId;

        // asked once for a call (the board asks for the totals and for each of its stages); the answer is wrapped in an array so that "not a line manager" (null) is remembered too
        if ($memo instanceof \ArrayObject && isset($memo[$key])) {
            return $memo[$key][0];
        }

        $team = PerformanceTeam::isLineManager($callerId) ? PerformanceTeam::teamOf($callerId, $tenantId) : null;

        if ($memo instanceof \ArrayObject) {
            $memo[$key] = [$team];
        }

        return $team;
    }

    /**
     * Keep of a query the rows about a team's people and, when the table has a column for it, the rows that name the caller as their manager.
     *
     * @param  array<int, int>  $team
     */
    protected function narrowPerformanceToTeam($query, array $team, int $callerId, string $userColumn, ?string $managerColumn = null): void
    {
        $query->where(function ($rows) use ($team, $userColumn, $managerColumn, $callerId) {
            $rows->whereIn($userColumn, $team);

            if ($managerColumn !== null) {
                $rows->orWhere($managerColumn, $callerId);
            }
        });
    }

    /**
     * Is the caller allowed to act on people other than themselves?
     *
     * For the places that need the answer without a subject to check it
     * against - a list that must be narrowed, or a field that only an elevated
     * caller may write.
     */
    protected function performanceElevated(array $context, ?array $tier = null): bool
    {
        return SubjectAuthority::userSatisfies(
            (int) ($context['user_id'] ?? 0),
            $tier ?? SubjectAuthority::PEOPLE_MANAGERS
        );
    }

    /**
     * An ordinary employee: neither a reader of the whole organisation (HR_ELEVATED) nor a people manager (PEOPLE_MANAGERS).
     *
     * They get their OWN records and no directory of colleagues. Used where a response would otherwise hand them everybody's name or a rating that is still being decided about them.
     */
    protected function performanceIsOrdinaryEmployee(array $context): bool
    {
        return !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)
            && !$this->performanceElevated($context, SubjectAuthority::PEOPLE_MANAGERS);
    }

    /**
     * Is this record the caller's OWN, and is the caller one of the people who do NOT keep every key of their own records?
     *
     * The one question behind three rules of this module: a person who is not HR_ELEVATED does not write the manager's side of their own review, does not rate or delete their own goals, and
     * writes their own part of a review only while it is at the self-review stage. HR, executives and auditors keep every key of their own records (they key paper forms, and every write is
     * logged field by field). `$ownerId` is the person the record is about (`user_id` of a review or of a goal); an unknown caller owns nothing.
     */
    protected function performanceIsOwnRecordOfNonHr(array $context, $ownerId): bool
    {
        $callerId = (int) ($context['user_id'] ?? 0);

        return $callerId > 0
            && (int) $ownerId === $callerId
            && !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED);
    }

    /**
     * The fields of a review that are still being decided ABOUT the person it is about: the manager's rating and comments, the calibrated, the potential and the overall rating (and the
     * words that go with them), and when the review was calibrated. Their own rating and comments are not in the list: those are theirs.
     *
     * One list, used by every serializer that sends review fields (the row, the review history, the activity feed's changes, the goals of the review), so a field cannot be held back on one
     * screen and sent on another (cold review, 23 Dec 2026).
     */
    protected const HELD_BACK_REVIEW_FIELDS = [
        'manager_rating', 'calibrated_rating', 'overall_rating', 'overall_rating_label',
        'potential_rating', 'potential_rating_label', 'manager_comments', 'calibrated_label',
    ];

    /** The statuses at which a row of each kind is decided, and so is read by the person it is about. A draft, a proposal waiting for approval and a rejected one are not. */
    protected const DECIDED_STATUSES = [
        'appraisal'    => ['approved'],
        'compensation' => ['approved'],
        'bonus'        => ['approved', 'paid'],
    ];

    /**
     * Does the caller read what is still being decided about THEM only once it is decided?
     *
     * Everybody does, except the people who read the organisation's people records (administrator, HR, executive, auditor): they read every row and every rating, their own included.
     * A reporting manager or a department head reads their TEAM's rows in full, but waits like anybody else for their OWN review, pay revision, bonus and appraisal.
     */
    protected function performanceWaitsForDecision(array $context): bool
    {
        return (int) ($context['user_id'] ?? 0) > 0
            && !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED);
    }

    /**
     * Are the ratings and comments of THIS review held back from this caller?
     *
     * Yes when the caller is the person the review is about, the review is not completed, and the caller is not one of the people who read the whole organisation. Nobody else is held
     * back: a manager reading a report's review, a colleague named as its manager, HR. Nothing is held back once the review is completed.
     */
    protected function reviewIsHeldBack(array $context, int $subjectId, ?string $stage): bool
    {
        if ($stage === 'completed' || $subjectId !== (int) ($context['user_id'] ?? 0)) {
            return false;
        }

        return $this->performanceWaitsForDecision($context);
    }

    /**
     * A review row, or a list item of one, without the fields that are held back. A key the item does not carry is not added.
     *
     * @param  array<string, mixed>  $presented
     * @return array<string, mixed>
     */
    protected function withoutHeldBackReviewFields(array $presented): array
    {
        foreach (self::HELD_BACK_REVIEW_FIELDS as $key) {
            if (array_key_exists($key, $presented)) {
                $presented[$key] = null;
            }
        }

        return $presented;
    }

    /**
     * The entries of an activity `changes` list that are not about a held-back field.
     *
     * @param  array<int, array<string, mixed>>  $changes
     * @return array<int, array<string, mixed>>
     */
    protected function withoutHeldBackChanges(array $changes): array
    {
        return array_values(array_filter($changes, fn ($change) => !in_array($change['field'] ?? null, self::HELD_BACK_REVIEW_FIELDS, true)));
    }

    /**
     * The ids of the reviews the caller is the subject of that are not completed, so a reader of many rows (the activity feed) knows which of them hold back what. Reviews that were
     * removed from a cycle are in the list: what they held back stays held back.
     *
     * @return array<int, int>
     */
    protected function ownUnfinishedReviewIds(array $context, int $tenant): array
    {
        if (!$this->performanceWaitsForDecision($context)) {
            return [];
        }

        return DB::table('s_performance_reviews')
            ->where('sub_institute_id', $tenant)
            ->where('user_id', (int) $context['user_id'])
            ->where('stage', '<>', 'completed')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * The SQL for "this row of s_performance_reviews is one whose ratings are held back from the caller", for the filter and the sort of a list: a rating filter or a sort that read the
     * real value of such a row would answer differently depending on a number the caller may not read. Null when nothing is held back from them. The caller's id is a cast integer.
     */
    protected function heldBackReviewSql(array $context, string $alias): ?string
    {
        if (!$this->performanceWaitsForDecision($context)) {
            return null;
        }

        return sprintf("(%s.user_id = %d AND %s.stage <> 'completed')", $alias, (int) $context['user_id'], $alias);
    }

    /**
     * Leave out of a query over appraisals, pay revisions or bonuses the rows of the caller that are not decided yet. A row whose owner is somebody else is not touched (a manager who
     * reads a report's row reads it as it is): only the caller's own undecided rows are left out, and anything counted from this query is counted without them.
     *
     * @param  array<int, string>  $decided  the statuses at which a row of this kind is decided (DECIDED_STATUSES)
     */
    protected function leaveOutOwnUndecidedRows($query, array $context, string $ownerColumn, string $statusColumn, array $decided): void
    {
        if (!$this->performanceWaitsForDecision($context)) {
            return;
        }

        $me = (int) $context['user_id'];

        $query->where(function ($rows) use ($me, $ownerColumn, $statusColumn, $decided) {
            $rows->where($ownerColumn, '<>', $me)->orWhereIn($statusColumn, $decided);
        });
    }

    /**
     * Which of the notes of a review the caller may read. A note carries the visibility its author chose: `all`, `manager`, `hr` or `private`.
     *
     * HR, executives and auditors read every note. The person the review is about reads what was written for everybody; the people who may open the review as its manager (the manager
     * named on it, a reporting manager, a department head) read what was written for everybody and for managers. Whoever wrote a note always reads it. `$prefix` is the table alias of
     * the query ('n.'), or empty.
     *
     * @param  object  $review  the review the notes belong to (user_id is the person it is about)
     */
    protected function restrictNotesToWhatCallerMayRead($query, array $context, $review, string $prefix = ''): void
    {
        if ($this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {
            return;
        }

        $me = (int) ($context['user_id'] ?? 0);
        $readable = $me > 0 && (int) $review->user_id === $me ? ['all'] : ['all', 'manager'];

        $query->where(function ($notes) use ($readable, $me, $prefix) {
            $notes->whereIn($prefix . 'visibility', $readable)->orWhere($prefix . 'author_id', $me);
        });
    }

    /**
     * Narrow a list query to the caller unless they are elevated.
     *
     * For reads that mean something different to an employee than to HR: an
     * employee has a real interest in their OWN reviews, goals and
     * compensation history, and none in a colleague's. Gating those endpoints
     * outright would remove a legitimate view in order to close an
     * illegitimate one, so they are scoped instead.
     *
     * Not ResolvesLeaveAuthority::applyLeaveScope(): that resolves a four-way
     * scope out of hrms_leave_role_permissions, a table this module has no rows
     * in, and reusing it would make Performance depend on Leave's
     * configuration to answer a question Leave knows nothing about.
     *
     * @param  string  $column  The owner column on the query's own table.
     * @return bool  True when the query was narrowed.
     */
    protected function scopePerformanceToSelf($query, array $context, string $column, ?array $tier = null): bool
    {
        /*
         * HR_ELEVATED, not the write tier. Narrowing a LIST is a read decision,
         * and reads are deliberately wider than writes: an auditor exists to
         * see the whole organisation and change none of it. Defaulting this to
         * the write tier would have scoped an auditor to their own reviews.
         */
        if ($this->performanceElevated($context, $tier ?? SubjectAuthority::HR_ELEVATED)) {
            return false;
        }

        $query->where($column, (int) ($context['user_id'] ?? 0));

        return true;
    }

    /**
     * The screen's shared filter bar: cycle, department, manager, status, stage
     * and the employee search box, plus the More-Filters sheet dimensions.
     *
     * @return array<string, string|null>
     */
    protected function performanceFilters(Request $request): array
    {
        return [
            'cycle_id'       => $this->activePerfFilter($request->input('cycle_id')),
            'department_id'  => $this->activePerfFilter($request->input('department_id')),
            'manager_id'     => $this->activePerfFilter($request->input('manager_id')),
            'status'         => $this->activePerfFilter($request->input('status')),
            'stage'          => $this->activePerfFilter($request->input('stage')),
            'search'         => $this->activePerfFilter($request->input('search')),
            'user_id_filter' => $this->activePerfFilter($request->input('user_id_filter')),
            // More Filters sheet
            'rating_min'     => $this->activePerfFilter($request->input('rating_min')),
            'rating_max'     => $this->activePerfFilter($request->input('rating_max')),
            'overdue_only'   => $this->activePerfFilter($request->input('overdue_only')),
            'jobrole'        => $this->activePerfFilter($request->input('jobrole')),
            'recommendation' => $this->activePerfFilter($request->input('recommendation')),
            'category'       => $this->activePerfFilter($request->input('category')),
            'bonus_type'     => $this->activePerfFilter($request->input('bonus_type')),
            'revision_type'  => $this->activePerfFilter($request->input('revision_type')),
            'payout_month'   => $this->activePerfFilter($request->input('payout_month')),
        ];
    }

    /** Treat 'all', '0' and empty string as "no filter". */
    protected function activePerfFilter($value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            $value = array_values(array_filter(
                $value,
                fn ($item) => $item !== null && $item !== '' && $item !== '0' && $item !== 'all'
            ));

            return empty($value) ? null : implode(',', $value);
        }

        $value = trim((string) $value);

        return ($value === '' || $value === '0' || strtolower($value) === 'all') ? null : $value;
    }

    /** page / per_page, clamped so a hostile per_page cannot dump the table. */
    protected function performancePaging(Request $request, int $defaultPerPage = 25): array
    {
        $page = (int) ($request->input('page') ?: 1);
        $perPage = (int) ($request->input('per_page') ?: $defaultPerPage);

        return [
            'page'     => max(1, $page),
            'per_page' => min(200, max(5, $perPage)),
        ];
    }

    /** Whitelisted sorting - never interpolate a client string into ORDER BY. */
    protected function performanceSort(Request $request, array $allowed, string $default, string $defaultDir = 'desc'): array
    {
        $column = (string) $request->input('sort_by', $default);
        $direction = strtolower((string) $request->input('sort_dir', $defaultDir)) === 'asc' ? 'asc' : 'desc';

        return [
            in_array($column, $allowed, true) ? $column : $default,
            $direction,
        ];
    }

    /** The {status,message,data} envelope every other module in this API returns. */
    protected function performanceResponse($data, string $message = 'Success', int $code = 200, array $extra = [])
    {
        return response()->json(array_merge([
            'status'  => 1,
            'message' => $message,
            'data'    => $data,
        ], $extra), $code);
    }

    protected function performanceError(string $message, int $code = 400, array $extra = [])
    {
        return response()->json(array_merge([
            'status'  => 0,
            'message' => $message,
        ], $extra), $code);
    }

    /**
     * Append a row to the Performance activity feed (Activity Feed + Audit Trail).
     *
     * $changes is the field-level diff the Audit Trail renders as its change
     * summary; $reviewId scopes the feed to one employee review so the screen's
     * Activity Feed panel can show just that row's history.
     *
     * @param array<int, array{field:string, label:string, old:mixed, new:mixed}>|null $changes
     */
    protected function logPerformanceActivity(
        int $subInstituteId,
        ?int $actorId,
        string $action,
        string $description,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?string $subjectName = null,
        ?array $changes = null,
        ?int $reviewId = null,
        ?int $cycleId = null
    ): void {
        DB::table('s_performance_activity_log')->insert([
            'sub_institute_id' => $subInstituteId,
            'user_id'          => $actorId,
            'actor_name'       => $this->resolveActorName($actorId),
            'action'           => $action,
            'description'      => $description,
            'subject_type'     => $subjectType,
            'subject_id'       => $subjectId,
            'subject_name'     => $subjectName !== null ? mb_substr($subjectName, 0, 191) : null,
            'changes'          => ($changes !== null && $changes !== []) ? json_encode(array_values($changes)) : null,
            'review_id'        => $reviewId,
            'cycle_id'         => $cycleId,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }

    /** Display name for the feed's actor column, from the single user master. */
    protected function resolveActorName(?int $userId): ?string
    {
        if (!$userId) {
            return null;
        }

        $user = DB::table('tbluser')->where('id', $userId)->first(['first_name', 'last_name', 'user_name']);

        if (!$user) {
            return null;
        }

        $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));

        return $name !== '' ? $name : ($user->user_name ?? null);
    }

    /**
     * Build the field-level diff the Audit Trail renders as "Change Summary".
     * Only columns present in $after AND actually different are returned.
     *
     * @param  object|array<string, mixed> $before
     * @param  array<string, mixed>        $after
     * @param  array<string, string>       $labels column => display label
     * @return array<int, array{field:string, label:string, old:mixed, new:mixed}>
     */
    protected function diffPerformanceChanges($before, array $after, array $labels): array
    {
        $before = is_object($before) ? (array) $before : $before;
        $changes = [];

        foreach ($after as $column => $newValue) {
            if (!array_key_exists($column, $labels)) {
                continue;
            }

            $oldValue = $before[$column] ?? null;

            // Loose-but-safe: everything arrives as a string, so 3 vs '3' is not a change.
            if ((string) ($oldValue ?? '') === (string) ($newValue ?? '')) {
                continue;
            }

            $changes[] = [
                'field' => $column,
                'label' => $labels[$column],
                'old'   => $oldValue,
                'new'   => $newValue,
            ];
        }

        return $changes;
    }

    /* ------------------------------------------------------------------ *
     * Shared lookups and display helpers
     * ------------------------------------------------------------------ */

    /**
     * Employee display bundle for every table row and the sidebar, resolved from
     * the single user master (tbluser) + department master (hrms_departments).
     *
     * @param  array<int, int> $userIds
     * @return array<int, array{id:int, name:string, employee_no:?string, initials:string, department_id:?int, department:?string, designation:?string, joined_date:?string, image:?string}>
     */
    protected function employeeDirectory(int $subInstituteId, array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds)));

        if (empty($userIds)) {
            return [];
        }

        $users = DB::table('tbluser')
            ->where('sub_institute_id', $subInstituteId)
            ->whereIn('id', $userIds)
            ->get(['id', 'first_name', 'last_name', 'user_name', 'employee_no', 'department_id', 'joined_date', 'image']);

        $departmentIds = $users->pluck('department_id')->filter()->unique()->values()->all();

        $departments = empty($departmentIds)
            ? collect()
            : DB::table('hrms_departments')->whereIn('id', $departmentIds)->pluck('department', 'id');

        $designations = DB::table('org_designation')
            ->where('sub_institute_id', $subInstituteId)
            ->whereIn('user_id', $userIds)
            ->pluck('designation', 'user_id');

        $directory = [];

        foreach ($users as $user) {
            $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
            $name = $name !== '' ? $name : ($user->user_name ?? 'Unknown');

            $directory[(int) $user->id] = [
                'id'            => (int) $user->id,
                'name'          => $name,
                'employee_no'   => $user->employee_no,
                'initials'      => $this->initialsOf($name),
                'department_id' => $user->department_id ? (int) $user->department_id : null,
                'department'    => $user->department_id ? ($departments[$user->department_id] ?? null) : null,
                'designation'   => $designations[$user->id] ?? null,
                'joined_date'   => $user->joined_date,
                'image'         => $user->image,
            ];
        }

        return $directory;
    }

    protected function initialsOf(?string $name): string
    {
        if (!$name) {
            return '--';
        }

        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = mb_substr($parts[0] ?? '', 0, 1);
        $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';

        return mb_strtoupper($first . $last) ?: '--';
    }

    /**
     * "4 - Exceeds" - the label the table's Overall Rating column renders.
     *
     * `$scaleMax` is the points of the cycle the rating was given on (`rating_scale_max`). On the default 5 the five words are the ones this screen always showed; on any other
     * scale the rating is rounded to a whole point and mapped to the same five words by the straight line that keeps both ends (point 1 is "Below Expectations", the top point is
     * "Outstanding"; see `RatingScale::labelFor`). A caller with no cycle at hand leaves it at the default 5.
     */
    protected function ratingLabel(?float $rating, int $scaleMax = RatingScale::DEFAULT_POINTS): ?string
    {
        return RatingScale::labelFor($rating, $scaleMax);
    }

    /** The points a cycle is rated on (its own `rating_scale_max`): the default 5 when there is no cycle or its stored number is not a scale. */
    protected function ratingScaleOf(?int $cycleId): int
    {
        if (!$cycleId) {
            return RatingScale::DEFAULT_POINTS;
        }

        return RatingScale::scaleOf(DB::table('s_performance_cycles')->where('id', $cycleId)->value('rating_scale_max'));
    }

    /**
     * The points of several cycles in one query, for a loop over reviews.
     *
     * @param  iterable<int|string|null>  $cycleIds
     * @return array<int, int>  cycle id => points; a cycle id that was asked for and is not found is the default 5
     */
    protected function ratingScalesOf(iterable $cycleIds): array
    {
        $wanted = [];
        foreach ($cycleIds as $cycleId) {
            if ($cycleId) {
                $wanted[(int) $cycleId] = RatingScale::DEFAULT_POINTS;
            }
        }
        if ($wanted === []) {
            return [];
        }

        foreach (DB::table('s_performance_cycles')->whereIn('id', array_keys($wanted))->pluck('rating_scale_max', 'id') as $cycleId => $stored) {
            $wanted[(int) $cycleId] = RatingScale::scaleOf($stored);
        }

        return $wanted;
    }

    /** The rule of a rating on a cycle of `$points`: from 0 up to the cycle's scale. */
    protected function ratingRule(int $points): string
    {
        return 'nullable|numeric|min:0|max:' . $points;
    }

    /**
     * The messages that go with `ratingRule`: a rating outside the cycle's scale is answered in a plain sentence, whichever field it was typed into.
     *
     * @param  list<string>  $fields
     * @return array<string, string>
     */
    protected function ratingMessages(array $fields, int $points): array
    {
        $messages = [];
        foreach ($fields as $field) {
            $messages[$field . '.max'] = RatingScale::refusal($points);
            $messages[$field . '.min'] = RatingScale::refusal($points);
        }

        return $messages;
    }

    /**
     * For ratings whose cycle is only known after the request was validated: refuse them (422, the same shape as any failed validation, every wrong one named) when one is outside
     * the scale of the cycle it is for.
     *
     * @param  array<string, array{0: mixed, 1: int}>  $checks  the field a rating was sent in => [the rating (null is not checked), the points of its cycle]
     *
     * @throws ValidationException
     */
    protected function refuseRatingOutsideScale(array $checks): void
    {
        $errors = [];
        foreach ($checks as $field => [$rating, $points]) {
            if ($rating !== null && $rating !== '' && is_numeric($rating) && ((float) $rating > $points || (float) $rating < 0)) {
                $errors[$field] = [RatingScale::refusal($points)];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** "15 May 2025" - the date format every column and card on the screen uses. */
    protected function dateLabel($date): ?string
    {
        if (!$date) {
            return null;
        }

        try {
            return \Carbon\Carbon::parse($date)->format('d M Y');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** "05 May 2025, 11:30 AM" - the Last Updated / activity feed format. */
    protected function dateTimeLabel($value): ?string
    {
        if (!$value) {
            return null;
        }

        try {
            return \Carbon\Carbon::parse($value)->format('d M Y, h:i A');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Human label for the raw stage / status enums stored on a review. */
    protected function stageLabel(?string $stage): ?string
    {
        return match ($stage) {
            'self_review'    => 'Self Review',
            'manager_review' => 'Manager Review',
            'calibration'    => 'Calibration',
            'final_review'   => 'Final Review',
            'completed'      => 'Completed',
            default          => $stage ? ucwords(str_replace('_', ' ', $stage)) : null,
        };
    }

    protected function statusLabel(?string $status): ?string
    {
        return match ($status) {
            'pending'          => 'Pending',
            'in_progress'      => 'In Progress',
            'completed'        => 'Completed',
            'draft'            => 'Draft',
            'pending_approval' => 'Pending Approval',
            'approved'         => 'Approved',
            'rejected'         => 'Rejected',
            'paid'             => 'Paid',
            default            => $status ? ucwords(str_replace('_', ' ', $status)) : null,
        };
    }
}
