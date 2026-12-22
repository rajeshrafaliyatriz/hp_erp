<?php

namespace App\Services\Lms;

use App\Domain\Intelligence\Access\IntelligenceCaller;
use App\Domain\Intelligence\Support\ActiveEmployees;
use App\Domain\Intelligence\Support\PeopleScope;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * TEAM LEARNING: what a manager (or HR) may see of the learning of the people they are responsible for, and the two small things they may do about it (S5 / owner decision D6).
 *
 * WHO IS IN SCOPE comes from the caller's role on the SERVER, never from a request parameter (the same rule as the Intelligence API):
 *   reporting_manager  -> direct reports (`tbluser.reporting_manager_id`)            department_head -> their own department
 *   hr_manager, hr_executive, administrator -> the whole organisation (HR sees the organisation here, as it does on the Assignments screen; PeopleScope would give an HR executive only their department, see ORG_WIDE)
 *   executive -> the whole organisation, but TOTALS ONLY (the Intelligence rule "executive and auditor see aggregates, no per-person references")
 *   everybody else (employee, auditor, recruiter, an unresolved role) -> nobody: the API answers 403 "You do not manage anyone".
 * Always active people of the caller's own organisation (ActiveEmployees), never the caller (their own learning is My Learning), and an optional department filter can only NARROW the set.
 *
 * DEFINITIONS (one place, so the summary, the list and the person view agree):
 *   - an ASSIGNMENT counts when it is live (not deleted) and APPROVED; a pending request is shown to the manager as "pending approval" but is not an obligation yet.
 *   - COMPLETED: the assignment's own status says Completed, OR the person has a completed enrolment on that course (the signal S1's CourseLifecycle writes on both; the same "not completed" rule the Intelligence
 *     LearningAssignmentsDetector uses). IN PROGRESS: not completed and (status "In Progress", or progress above 0, or an in-progress enrolment). NOT STARTED: neither.
 *   - OVERDUE: not completed and the due date is before today (computed on read: the stored status is never trusted for it). DUE SOON: not completed and due today up to and including 7 days ahead.
 *   - A PERSON is counted in every state they have at least one assignment in, so the four state counts can add up to more than `with_assignments`.
 *
 * PERFORMANCE: the people list and the summary are a fixed handful of grouped queries over the scoped people (never one query per person) and the list is paged in SQL.
 */
final class TeamLearning
{
    /** The roles that may use Team Learning at all (the roles lms:grant-team-learning gives the menu to). */
    public const ROLES = ['reporting_manager', 'department_head', 'executive', 'hr_manager', 'hr_executive', 'administrator'];

    /**
     * See the whole organisation. DECISION FOR THE LEAD (S5-1): the Intelligence scope map gives an HR executive their own department only; the owner's wording ("admin and HR see the organization") and the
     * Assignments screen (an HR executive reviews every request) say organisation, so that is what is built. Delete 'hr_executive' from this list to follow the Intelligence rule instead.
     */
    public const ORG_WIDE = ['hr_manager', 'hr_executive', 'administrator'];

    /** HR and administrators: the people who may assign a course directly (the same set as the 'admin' + 'hr' route vocabulary). */
    public const MAY_ASSIGN = ['hr_manager', 'hr_executive', 'administrator'];

    public const REMINDER_EVENT = 'lms.team_reminder';
    public const FILTERS = ['all', 'overdue', 'due_soon', 'not_started', 'in_progress', 'completed'];
    public const TYPES = ['Mandatory', 'Optional', 'Recommended'];

    public function __construct(private readonly ?ConnectionInterface $connection = null)
    {
    }

    private function db(): ConnectionInterface
    {
        return $this->connection ?? DB::connection();
    }

    // ------------------------------------------------------------------ who

    /** Whether this caller may use Team Learning at all. */
    public function mayUse(IntelligenceCaller $caller): bool
    {
        return $caller->hasRole(...self::ROLES);
    }

    /** team | department | organization, as the caller will experience it. */
    public function scopeName(IntelligenceCaller $caller): string
    {
        if ($caller->hasRole(...self::ORG_WIDE)) {
            return 'organization';
        }

        return $caller->scope();
    }

    /** Per-person answers (list, person view, reminder, request): not for the roles that see totals only. */
    public function mayReadPeople(IntelligenceCaller $caller): bool
    {
        return $this->mayUse($caller) && ! $caller->aggregateOnly();
    }

    public function maySeeDirectAssign(IntelligenceCaller $caller): bool
    {
        return $caller->hasRole(...self::MAY_ASSIGN);
    }

    /** A builder selecting `tbluser.id` of the people in scope (active, same organisation, not the caller, optionally one department). */
    public function scopeIds(IntelligenceCaller $caller, ?int $departmentId = null): Builder
    {
        $query = $caller->hasRole(...self::ORG_WIDE) && $caller->scope() !== 'organization'
            ? ActiveEmployees::query($this->db(), $caller->tenantId)->select('tbluser.id')
            : PeopleScope::userIds($this->db(), $caller);

        $query->where('tbluser.id', '<>', $caller->userId);
        if ($departmentId !== null) {
            $query->where('tbluser.department_id', $departmentId);
        }

        return $query;
    }

    // ------------------------------------------------------------------ the shared assignment query

    /**
     * One row per person with their assignment counts: user_id, assigned, completed, in_progress, not_started, overdue, due_soon, next_due_date. A person with no approved assignment has no row.
     */
    private function perPerson(IntelligenceCaller $caller, ?int $departmentId, Carbon $today): Builder
    {
        $tenant = $caller->tenantId;
        $day = $today->toDateString();
        $soon = $today->copy()->addDays(7)->toDateString();

        $done = "(LOWER(COALESCE(a.status, '')) = 'completed' OR COALESCE(en.done, 0) = 1)";
        $started = "(NOT {$done} AND (LOWER(COALESCE(a.status, '')) = 'in progress' OR COALESCE(a.progress, 0) > 0 OR COALESCE(en.started, 0) = 1))";
        $open = "(NOT {$done})";

        $enrol = $this->db()->table('lms_course_enroll as e')
            ->whereNull('e.deleted_at')   // no tenant stamp here on purpose: older enrolment rows carry none, and the people in scope already belong to this organisation
            ->whereIn('e.user_id', $this->scopeIds($caller, $departmentId))
            ->selectRaw("e.user_id, e.course_id, MAX(CASE WHEN LOWER(COALESCE(e.status, '')) = 'completed' THEN 1 ELSE 0 END) as done, MAX(CASE WHEN LOWER(COALESCE(e.status, '')) = 'in-progress' THEN 1 ELSE 0 END) as started")
            ->groupBy('e.user_id', 'e.course_id');

        return $this->db()->table('lms_assignments as a')
            ->leftJoinSub($enrol, 'en', fn ($join) => $join->on('en.user_id', '=', 'a.user_id')->on('en.course_id', '=', 'a.course_id'))
            ->where('a.sub_institute_id', $tenant)->whereNull('a.deleted_at')->where('a.approval_status', 'approved')
            ->whereIn('a.user_id', $this->scopeIds($caller, $departmentId))
            ->groupBy('a.user_id')
            ->selectRaw(implode(', ', [
                'a.user_id as user_id',
                'COUNT(*) as assigned',
                "SUM(CASE WHEN {$done} THEN 1 ELSE 0 END) as completed",
                "SUM(CASE WHEN {$started} THEN 1 ELSE 0 END) as in_progress",
                "SUM(CASE WHEN {$open} AND NOT {$started} THEN 1 ELSE 0 END) as not_started",
                "SUM(CASE WHEN {$open} AND a.due_date IS NOT NULL AND a.due_date < '{$day}' THEN 1 ELSE 0 END) as overdue",
                "SUM(CASE WHEN {$open} AND a.due_date IS NOT NULL AND a.due_date >= '{$day}' AND a.due_date <= '{$soon}' THEN 1 ELSE 0 END) as due_soon",
                "MIN(CASE WHEN {$open} AND a.due_date IS NOT NULL THEN a.due_date END) as next_due_date",
            ]));
    }

    // ------------------------------------------------------------------ summary

    /**
     * GET summary. Counts of PEOPLE: people (in scope), with_assignments (at least one approved assignment), not_started / in_progress / completed / overdue (at least one assignment in that state; overdue
     * is "not completed and past its due date"). Counts of ASSIGNMENTS: due_in_7_days (not completed, due today up to 7 days ahead) and CERTIFICATES: certificates_expiring_30_days (active certificates
     * of those people that expire within the next 30 days). Three queries.
     *
     * @return array<string,mixed>
     */
    public function summary(IntelligenceCaller $caller, ?int $departmentId = null, ?Carbon $now = null): array
    {
        $now ??= now();
        $today = $now->copy()->startOfDay();

        $people = (int) $this->scopeIds($caller, $departmentId)->count();

        $row = $this->db()->table($this->perPerson($caller, $departmentId, $today), 's')->selectRaw(implode(', ', [
            'COUNT(*) as with_assignments',
            'SUM(CASE WHEN s.not_started > 0 THEN 1 ELSE 0 END) as not_started',
            'SUM(CASE WHEN s.in_progress > 0 THEN 1 ELSE 0 END) as in_progress',
            'SUM(CASE WHEN s.completed > 0 THEN 1 ELSE 0 END) as completed',
            'SUM(CASE WHEN s.overdue > 0 THEN 1 ELSE 0 END) as overdue',
            'SUM(s.due_soon) as due_in_7_days',
        ]))->first();

        return [
            'scope' => $this->scopeName($caller),
            'people' => $people,
            'with_assignments' => (int) ($row->with_assignments ?? 0),
            'not_started' => (int) ($row->not_started ?? 0),
            'in_progress' => (int) ($row->in_progress ?? 0),
            'completed' => (int) ($row->completed ?? 0),
            'overdue' => (int) ($row->overdue ?? 0),
            'due_in_7_days' => (int) ($row->due_in_7_days ?? 0),
            'certificates_expiring_30_days' => $this->expiringCertificates($caller, $departmentId, $today),
            // the screen shows the per-person tabs only when this is true (an executive reads totals only)
            'can_see_people' => $this->mayReadPeople($caller),
            'can_assign_directly' => $this->maySeeDirectAssign($caller),
            'as_of' => $today->toDateString(),
        ];
    }

    private function expiringCertificates(IntelligenceCaller $caller, ?int $departmentId, Carbon $today): int
    {
        if (! $this->canRead('lms_certificates', ['user_id', 'status', 'expires_at', 'deleted_at'])) {
            return 0;
        }

        return (int) $this->db()->table('lms_certificates as c')
            ->whereNull('c.deleted_at')
            ->whereRaw("LOWER(COALESCE(c.status, '')) = 'active'")
            ->whereNotNull('c.expires_at')
            ->where('c.expires_at', '>=', $today->toDateString())
            ->where('c.expires_at', '<=', $today->copy()->addDays(30)->toDateString() . ' 23:59:59')
            ->whereIn('c.user_id', $this->scopeIds($caller, $departmentId))
            ->count();
    }

    // ------------------------------------------------------------------ people

    /**
     * GET people. Everyone in scope (also people with nothing assigned), paged in SQL, overdue first then the nearest due date.
     *
     * @param  array{filter?:string, search?:?string, page?:int, per_page?:int, department_id?:?int}  $opts
     * @return array{rows: list<array<string,mixed>>, total:int, page:int, per_page:int, last_page:int, filter:string}
     */
    public function people(IntelligenceCaller $caller, array $opts, ?Carbon $now = null): array
    {
        $today = ($now ?? now())->copy()->startOfDay();
        $filter = in_array($opts['filter'] ?? 'all', self::FILTERS, true) ? (string) ($opts['filter'] ?? 'all') : 'all';
        $perPage = min(max((int) ($opts['per_page'] ?? 25), 1), 100);
        $page = max((int) ($opts['page'] ?? 1), 1);
        $departmentId = isset($opts['department_id']) ? (int) $opts['department_id'] : null;

        $query = $this->scopeIds($caller, $departmentId)
            ->leftJoinSub($this->perPerson($caller, $departmentId, $today), 's', 's.user_id', '=', 'tbluser.id')
            ->leftJoin('hrms_departments as d', 'd.id', '=', 'tbluser.department_id');

        match ($filter) {
            'overdue' => $query->where('s.overdue', '>', 0),
            'due_soon' => $query->where('s.due_soon', '>', 0),
            'not_started' => $query->where('s.not_started', '>', 0),
            'in_progress' => $query->where('s.in_progress', '>', 0),
            'completed' => $query->where('s.completed', '>', 0),
            default => null,
        };

        // every word has to match somewhere in the name or the employee number; a LIKE wildcard typed by the user is escaped, so "%" finds a person whose name holds a percent sign and nobody else
        foreach (preg_split('/\s+/', trim((string) ($opts['search'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word) . '%';
            $query->whereRaw("(tbluser.first_name LIKE ? ESCAPE '!' OR tbluser.last_name LIKE ? ESCAPE '!' OR tbluser.employee_no LIKE ? ESCAPE '!')", [$like, $like, $like]);
        }

        $total = (int) (clone $query)->count();

        // addSelect, not get([...]): scopeIds() already selects `tbluser.id`, and a column list passed to get() is ignored when the builder has one
        $rows = $query
            ->addSelect(['tbluser.first_name', 'tbluser.last_name', 'tbluser.employee_no', 'd.department as department', 's.assigned', 's.not_started', 's.in_progress', 's.completed', 's.overdue', 's.next_due_date'])
            ->orderByRaw('CASE WHEN COALESCE(s.overdue, 0) > 0 THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN s.next_due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('s.next_due_date')
            ->orderBy('tbluser.first_name')->orderBy('tbluser.id')
            ->forPage($page, $perPage)
            ->get();

        $ids = $rows->pluck('id')->map(fn ($v) => (int) $v)->all();
        $last = $ids === [] ? [] : $this->lastActivity($ids);

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'user_id' => (int) $r->id,
                'name' => trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')),
                'employee_no' => $r->employee_no,
                'department' => $r->department,
                'assigned' => (int) ($r->assigned ?? 0),
                'not_started' => (int) ($r->not_started ?? 0),
                'in_progress' => (int) ($r->in_progress ?? 0),
                'completed' => (int) ($r->completed ?? 0),
                'overdue' => (int) ($r->overdue ?? 0),
                'next_due_date' => $r->next_due_date !== null ? substr((string) $r->next_due_date, 0, 10) : null,
                'last_activity_at' => $last[(int) $r->id] ?? null,
            ];
        }

        return ['rows' => $out, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => max((int) ceil($total / $perPage), 1), 'filter' => $filter];
    }

    /**
     * The latest recorded lesson activity of each of these people (one grouped query). "Recorded" only: learning done offline leaves no row.
     *
     * @param  list<int>  $userIds
     * @return array<int,string>
     */
    private function lastActivity(array $userIds): array
    {
        if (! $this->canRead('lms_content_progress', ['user_id', 'updated_at'])) {
            return [];
        }
        $out = [];
        foreach ($this->db()->table('lms_content_progress')->whereIn('user_id', $userIds)->whereNull('deleted_at')->selectRaw('user_id, MAX(updated_at) as last_at')->groupBy('user_id')->get() as $r) {
            if ($r->last_at !== null) {
                $out[(int) $r->user_id] = Carbon::parse($r->last_at)->toIso8601String();
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ one person

    /**
     * GET people/{userId}: that person's courses (approved assignments and requests still waiting for approval), or null when the person is outside the caller's scope or organisation.
     *
     * @return array<string,mixed>|null
     */
    public function person(IntelligenceCaller $caller, int $userId, ?Carbon $now = null): ?array
    {
        $today = ($now ?? now())->copy()->startOfDay();
        $day = $today->toDateString();

        $who = $this->scopeIds($caller)->where('tbluser.id', $userId)
            ->leftJoin('hrms_departments as d', 'd.id', '=', 'tbluser.department_id')
            ->addSelect(['tbluser.first_name', 'tbluser.last_name', 'tbluser.employee_no', 'd.department as department'])
            ->first();
        if ($who === null) {
            return null;
        }

        $assignments = $this->db()->table('lms_assignments as a')
            ->join('sub_std_map as c', 'c.id', '=', 'a.course_id')
            ->where('a.sub_institute_id', $caller->tenantId)->where('c.sub_institute_id', $caller->tenantId)
            ->where('a.user_id', $userId)->whereNull('a.deleted_at')
            ->whereIn('a.approval_status', ['approved', 'pending'])
            ->orderBy('a.id')
            ->get(['a.id', 'a.course_id', 'a.assignment_type', 'a.due_date', 'a.status', 'a.progress', 'a.approval_status', 'a.source', 'a.assigned_by', 'a.updated_at', 'c.display_name as title']);

        $courseIds = $assignments->pluck('course_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $enrol = [];
        $certs = [];
        $last = [];
        if ($courseIds !== []) {
            foreach ($this->db()->table('lms_course_enroll')->where('user_id', $userId)->whereIn('course_id', $courseIds)->whereNull('deleted_at')->orderBy('id')->get() as $e) {
                $s = strtolower((string) $e->status);
                $cur = $enrol[(int) $e->course_id] ?? ['done' => false, 'started' => false];
                $enrol[(int) $e->course_id] = ['done' => $cur['done'] || $s === 'completed', 'started' => $cur['started'] || $s === 'in-progress'];
            }
            if ($this->canRead('lms_certificates', ['user_id', 'course_id', 'status', 'expires_at', 'deleted_at'])) {
                foreach ($this->db()->table('lms_certificates')->where('user_id', $userId)->whereIn('course_id', $courseIds)
                    ->whereNull('deleted_at')->whereRaw("LOWER(COALESCE(status, '')) = 'active'")->orderBy('id')->get(['id', 'course_id', 'expires_at']) as $c) {
                    $certs[(int) $c->course_id] = ['id' => (int) $c->id, 'expires_at' => $c->expires_at !== null ? substr((string) $c->expires_at, 0, 10) : null];   // the latest wins
                }
            }
            if ($this->canRead('lms_content_progress', ['user_id', 'course_id', 'updated_at'])) {
                foreach ($this->db()->table('lms_content_progress')->where('user_id', $userId)->whereIn('course_id', $courseIds)->whereNull('deleted_at')
                    ->selectRaw('course_id, MAX(updated_at) as last_at')->groupBy('course_id')->get() as $p) {
                    if ($p->last_at !== null) {
                        $last[(int) $p->course_id] = Carbon::parse($p->last_at)->toIso8601String();
                    }
                }
            }
        }
        $notes = $this->versionNotes($caller->tenantId, $userId, $courseIds);

        $courses = [];
        $totals = ['assigned' => 0, 'not_started' => 0, 'in_progress' => 0, 'completed' => 0, 'overdue' => 0, 'pending_approval' => 0];
        foreach ($assignments as $a) {
            $cid = (int) $a->course_id;
            $en = $enrol[$cid] ?? ['done' => false, 'started' => false];
            $pending = $a->approval_status === 'pending';
            $done = ! $pending && (strtolower((string) $a->status) === 'completed' || $en['done']);
            $started = ! $pending && ! $done && (strtolower((string) $a->status) === 'in progress' || (int) $a->progress > 0 || $en['started']);
            $due = $a->due_date !== null ? substr((string) $a->due_date, 0, 10) : null;
            $overdue = ! $pending && ! $done && $due !== null && $due < $day;

            $status = $pending ? 'pending_approval' : ($done ? 'completed' : ($started ? 'in_progress' : 'not_started'));
            $courses[] = [
                'course_id' => $cid,
                'title' => $a->title,
                'assignment_id' => (int) $a->id,
                'assignment_type' => $a->assignment_type,
                'due_date' => $due,
                'status' => $status,
                'overdue' => $overdue,
                'days_overdue' => $overdue ? (int) Carbon::parse($due)->diffInDays($today) : null,
                'progress' => $done ? 100 : (int) $a->progress,
                'approval_status' => $a->approval_status,
                'source' => $a->source,
                'requested_by' => $pending ? $a->assigned_by : null,
                'last_activity_at' => $last[$cid] ?? null,
                'certificate' => $certs[$cid] ?? null,
                'version_note' => $notes[$cid] ?? null,
            ];
            if ($pending) {
                $totals['pending_approval']++;

                continue;
            }
            $totals['assigned']++;
            $totals[$status]++;
            $totals['overdue'] += $overdue ? 1 : 0;
        }

        // what needs attention first: overdue, then the other open courses by due date, then the completed ones, and requests still waiting for approval last
        $rank = fn (array $c) => [$c['status'] === 'pending_approval' ? 1 : 0, $c['overdue'] ? 0 : 1, $c['status'] === 'completed' ? 1 : 0, $c['due_date'] ?? '9999-12-31', $c['title']];
        usort($courses, fn ($a, $b) => $rank($a) <=> $rank($b));

        return [
            'user_id' => $userId,
            'name' => trim(($who->first_name ?? '') . ' ' . ($who->last_name ?? '')),
            'employee_no' => $who->employee_no,
            'department' => $who->department,
            'totals' => $totals,
            'courses' => $courses,
        ];
    }

    /**
     * "Completed on version 1; version 2 is current: <change note>" for a course the person completed on an older version. Needs the course-version tables (S2); without them every note is null.
     *
     * @param  list<int>  $courseIds
     * @return array<int,string>
     */
    private function versionNotes(int $tenant, int $userId, array $courseIds): array
    {
        if ($courseIds === [] || ! $this->canRead('sub_std_map', ['content_version']) || ! $this->canRead('lms_course_enroll', ['completed_version'])
            || ! $this->canRead('lms_course_versions', ['course_id', 'version', 'change_note'])) {
            return [];
        }

        $out = [];
        $current = $this->db()->table('sub_std_map')->where('sub_institute_id', $tenant)->whereIn('id', $courseIds)->pluck('content_version', 'id');
        $done = $this->db()->table('lms_course_enroll')->where('user_id', $userId)->whereIn('course_id', $courseIds)->whereNull('deleted_at')
            ->whereNotNull('completed_version')->selectRaw('course_id, MAX(completed_version) as v')->groupBy('course_id')->pluck('v', 'course_id');
        foreach ($done as $courseId => $completedOn) {
            $now = (int) ($current[$courseId] ?? 0);
            if ($now > (int) $completedOn) {
                $note = $this->db()->table('lms_course_versions')->where('sub_institute_id', $tenant)->where('course_id', $courseId)->where('version', $now)->value('change_note');
                $out[(int) $courseId] = "Completed on version {$completedOn}; version {$now} is current" . ($note ? ": {$note}" : '.');
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ remind

    /**
     * POST people/{userId}/remind: one in-app note to that person (the bell), never an e-mail and never a message of any other kind.
     *
     * At most ONE reminder per person per course per day (a reminder without a course is its own slot), whoever sends it: the point is not to nag the learner. The throttle is read from the notification
     * itself (`recipient_reason` carries the slot), so there is no second table to drift.
     *
     * @return array{ok:bool, status:int, message:string, data?:array<string,mixed>}
     */
    public function remind(IntelligenceCaller $caller, int $userId, ?int $courseId, ?string $message, ?Carbon $now = null): array
    {
        $now ??= now();
        $person = $this->scopeIds($caller)->where('tbluser.id', $userId)->addSelect(['tbluser.first_name', 'tbluser.last_name'])->first();
        if ($person === null) {
            return ['ok' => false, 'status' => 404, 'message' => 'That person is not on your team.'];
        }

        $title = null;
        $due = null;
        if ($courseId !== null) {
            $a = $this->db()->table('lms_assignments as a')->join('sub_std_map as c', 'c.id', '=', 'a.course_id')
                ->where('a.sub_institute_id', $caller->tenantId)->where('c.sub_institute_id', $caller->tenantId)->where('a.user_id', $userId)->where('a.course_id', $courseId)
                ->whereNull('a.deleted_at')->where('a.approval_status', 'approved')->orderByDesc('a.id')->first(['c.display_name as title', 'a.due_date', 'a.status']);
            if ($a === null) {
                return ['ok' => false, 'status' => 404, 'message' => 'That person has no such course assigned.'];
            }
            $title = (string) $a->title;
            $due = $a->due_date !== null ? substr((string) $a->due_date, 0, 10) : null;
        }

        $slot = 'manager_reminder:' . ($courseId ?? 'all');
        $already = $this->db()->table('g2g_notification')
            ->where('sub_institute_id', $caller->tenantId)->where('user_id', $userId)->where('event_type', self::REMINDER_EVENT)
            ->where('recipient_reason', $slot)->where('created_at', '>=', $now->copy()->startOfDay())
            ->exists();
        if ($already) {
            return ['ok' => false, 'status' => 429, 'message' => 'This person was already reminded about ' . ($title !== null ? 'this course' : 'their learning') . ' today. Try again tomorrow.'];
        }

        $sender = $this->db()->table('tbluser')->where('id', $caller->userId)->first(['first_name', 'last_name']);
        $senderName = trim(($sender->first_name ?? '') . ' ' . ($sender->last_name ?? '')) ?: 'Your manager';
        $text = trim(strip_tags((string) $message));
        $text = $text !== '' ? mb_substr($text, 0, 300) : ($title !== null
            ? "Please complete \"{$title}\"" . ($due !== null ? " (due {$due})." : '.')
            : 'Please check your assigned learning and complete what is due.');

        $id = $this->db()->table('g2g_notification')->insertGetId([
            'sub_institute_id' => $caller->tenantId,
            'user_id' => $userId,
            'event_id' => null,
            'event_type' => self::REMINDER_EVENT,
            'channel' => 'inapp',
            'subject' => mb_substr($title !== null ? "{$senderName} reminded you: {$title}" : "{$senderName} sent you a learning reminder", 0, 255),
            'body' => $text,
            'action_url' => '/module/lms/learning/my-learning',
            'recipient_reason' => $slot,
            'created_at' => $now,
        ]);

        return ['ok' => true, 'status' => 201, 'message' => 'Reminder sent.', 'data' => ['notification_id' => (int) $id, 'user_id' => $userId, 'course_id' => $courseId, 'person' => trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? ''))]];
    }

    // ------------------------------------------------------------------ request a course

    /**
     * POST request-course: an assignment for somebody on the caller's team.
     *   - by default a REQUEST: approval_status 'pending', requested_by = the caller, source 'manager', visible in the Assignments Approval Queue where HR approves or rejects it (the existing review);
     *   - `approve = true` (HR and administrators only): assigned directly, the same rows the Assignments screen writes (approved assignment + the learner's enrolment).
     * A person outside the scope or the organisation is 404; a course the person already has (a live assignment, pending or approved, or a completed enrolment) is 409.
     *
     * @param  array{user_id:int, course_id:int, due_date?:?string, note?:?string, approve?:bool, assignment_type?:?string}  $in
     * @return array{ok:bool, status:int, message:string, data?:array<string,mixed>}
     */
    public function requestCourse(IntelligenceCaller $caller, array $in, EnrolmentWriter $enrolments): array
    {
        $userId = (int) $in['user_id'];
        $courseId = (int) $in['course_id'];
        $approve = (bool) ($in['approve'] ?? false);

        if ($approve && ! $this->maySeeDirectAssign($caller)) {
            return ['ok' => false, 'status' => 403, 'message' => 'Only HR or an administrator can assign a course directly. Leave "assign directly" off to send it to HR for approval.'];
        }

        $person = $this->scopeIds($caller)->where('tbluser.id', $userId)->addSelect(['tbluser.first_name', 'tbluser.last_name'])->first();
        if ($person === null) {
            return ['ok' => false, 'status' => 404, 'message' => 'That person is not on your team.'];
        }
        $course = $this->db()->table('sub_std_map')->where('id', $courseId)->where('sub_institute_id', $caller->tenantId)->whereNull('deleted_at')->first(['id', 'display_name']);
        if ($course === null) {
            return ['ok' => false, 'status' => 404, 'message' => 'Course not found.'];
        }

        $live = $this->db()->table('lms_assignments')->where('user_id', $userId)->where('course_id', $courseId)
            ->whereNull('deleted_at')->whereIn('approval_status', ['approved', 'pending'])->first(['approval_status']);
        if ($live !== null) {
            return ['ok' => false, 'status' => 409, 'message' => $live->approval_status === 'pending' ? 'A request for this course is already waiting for approval.' : 'This person is already assigned this course.'];
        }
        $completed = $this->db()->table('lms_course_enroll')->where('user_id', $userId)->where('course_id', $courseId)
            ->whereNull('deleted_at')->whereRaw("LOWER(COALESCE(status, '')) = 'completed'")->exists();
        if ($completed) {
            return ['ok' => false, 'status' => 409, 'message' => 'This person has already completed this course.'];
        }

        $sender = $this->db()->table('tbluser')->where('id', $caller->userId)->first(['first_name', 'last_name']);
        $senderName = trim(($sender->first_name ?? '') . ' ' . ($sender->last_name ?? '')) ?: 'Manager';
        $note = isset($in['note']) ? mb_substr(trim(strip_tags((string) $in['note'])), 0, 500) : null;
        $type = $approve && in_array($in['assignment_type'] ?? null, self::TYPES, true) ? $in['assignment_type'] : 'Recommended';
        $now = now();

        $assignmentId = $this->db()->transaction(function () use ($caller, $userId, $courseId, $in, $approve, $type, $senderName, $note, $now, $enrolments): int {
            $id = (int) $this->db()->table('lms_assignments')->insertGetId([
                'user_id' => $userId,
                'course_id' => $courseId,
                'assignment_type' => $type,
                'due_date' => ! empty($in['due_date']) ? $in['due_date'] : null,
                'status' => 'Not Started',
                'progress' => 0,
                'approval_status' => $approve ? 'approved' : 'pending',
                'requested_by' => $caller->userId,
                'assigned_by' => $senderName,
                'assigned_by_id' => $caller->userId,
                'assigned_on' => $now,
                'source' => 'manager',
                // no column holds a request's own note: it rides here until HR decides (the review overwrites it) and stays in the audit row for good
                'review_note' => $approve ? null : $note,
                'sub_institute_id' => $caller->tenantId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if ($approve) {
                $enrolments->ensureEnrolment($userId, $courseId, $caller->tenantId);
            }

            return $id;
        });

        return [
            'ok' => true, 'status' => 201,
            'message' => $approve ? 'Course assigned.' : 'Request sent to HR for approval.',
            'data' => [
                'assignment_id' => $assignmentId, 'user_id' => $userId, 'course_id' => $courseId, 'course' => $course->display_name,
                'approval_status' => $approve ? 'approved' : 'pending', 'due_date' => ! empty($in['due_date']) ? $in['due_date'] : null,
                'person' => trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? '')),
            ],
        ];
    }

    // ------------------------------------------------------------------ plumbing

    /** @param list<string> $columns */
    private function canRead(string $table, array $columns): bool
    {
        return LmsSidebar::canRead($this->db(), $table, $columns);
    }
}
