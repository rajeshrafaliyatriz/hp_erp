<?php

namespace App\Domain\Automation\Approval;

use App\Domain\Automation\Support\InternalPath;
use App\Services\Leave\LeaveApprovalWorkflow;
use App\Services\Platform\PlatformRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The eight approval points of the OLD engines, as the "My approvals" inbox needs to know them: in words, and where the person goes to decide.
 *
 * This is READ ONLY and describes; it decides nothing. DomainApprovals asks which rows are the caller's (by the old engines' own rule); this class says, for each
 * point, what the row is about ("Offer for Meena Iyer") and which screen of the product answers it.
 *
 * ── THE ADDRESSES ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Every `open_url` below is an address that EXISTS in the front end (g2gv0, read 15 Dec 2026): the `accessLink` of a screen in hooks/content-map-m*.ts, which the
 * route `app/module/[moduleId]/[menuId]/[submenuId]/page.tsx` (or `[menuId]/page.tsx`) serves, plus a query the screen itself reads. The file and line of each proof are
 * beside it. None was invented. A point that has no screen where the approver can decide would say `null` (all eight have one today); the inbox then shows the item
 * without a button, never a made-up link. An address is a screen, not a record: none of the eight screens opens one given record from the address, so the person
 * finds the item in the list the screen shows.
 *
 * ── WHAT A SUBJECT IS ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `g2g_platform_approval_steps` names its subject by (subject_type, subject_id); the table and columns that give the person's name and what the request is are in
 * the `describe*` methods below, one per point, each reading ONE tenant-scoped query by id. A subject that cannot be read (deleted, a table or column this host does
 * not have, a failure of any kind) is never an error for the inbox: the item keeps the sentence "<point label> #<subject id>" (DomainApprovals does that), and the
 * failure is logged. One domain's table must never take the whole inbox down.
 */
final class DomainApprovalPoints
{
    public const LEAVE = 'hrms.leave.approval';

    /**
     * flow_key => the subject type the old engine stores, the screen where it is decided, and what the screen's address was proved by.
     *
     * `subject_type` is checked against the row before a describer is used, so a row of another type under the same key is left undescribed rather than read wrong.
     * Leave has no subject type: its steps live in their own table (`hrms_leave_approval_steps`) and are keyed by the leave request itself.
     */
    private const POINTS = [
        // hooks/content-map-m5.ts:87 (the screen); leave-dashboard/page.tsx:203 + :284 (`navigate('leave-requests', '?status=pending')` builds exactly this address);
        // leave-requests/page.tsx:111 (the screen reads `status` from the address).
        self::LEAVE => ['subject_type' => null, 'open_url' => '/module/hrit-solutions/leave-management/leave-requests?status=pending'],

        // hooks/content-map-m5.ts:77 (Attendance Tracking); attendance-tracking/page.tsx:405 renders the approver's queue (RegularisationQueue, "Attendance corrections to review").
        'hrms.attendance.regularisation' => ['subject_type' => 'attendance_regularisation', 'open_url' => '/module/hrit-solutions/attendance-management/attendance-tracking'],

        // hooks/content-map-m3.ts:19 (Recruitment); recruitment-center.tsx:137 + :177 (`?tab=requisitions` is a deep-link tab); the approve action is at :967.
        'talent.recruitment.requisition' => ['subject_type' => 'talent_job_posting', 'open_url' => '/module/talent-management/recruitment?tab=requisitions'],

        // hooks/content-map-m3.ts:19 (Recruitment); recruitment-center.tsx:137 + :177 (`?tab=offers`); the internal approve action is at :1229.
        'talent.recruitment.offer' => ['subject_type' => 'talent_offer', 'open_url' => '/module/talent-management/recruitment?tab=offers'],

        // hooks/content-map-m3.ts:24 (Offboarding), lib/gtg-navigation.ts:184; the closure decision is offboarding-center.tsx:421. The screen reads no address query.
        'talent.offboarding.clearance' => ['subject_type' => 'offboarding_case', 'open_url' => '/module/talent-management/offboarding'],

        // hooks/content-map-m3.ts:23 (Mobility & Succession), lib/gtg-navigation.ts:183; the completion decision is mobility-center.tsx:701. The screen reads no address query.
        'talent.mobility.transfer' => ['subject_type' => 'mobility_transfer', 'open_url' => '/module/talent-management/mobility-and-succession'],

        // hooks/content-map-m2.ts:96 (Audit & Activity Center); cm-audit.tsx:64 (the `approvals` tab), :210 + :212 (`?tab=approvals&subject=role-mapping` opens the queue on
        // "Role requirement changes", which is where audit/approval-queue.tsx decides the mapping reviews).
        'competency.assessment.review' => ['subject_type' => 'competency_mapping_review', 'open_url' => '/module/capability-intelligence/audit?tab=approvals&subject=role-mapping'],

        // hooks/content-map-m6.ts:33 (Task Management Dashboard); task-workspace.tsx:71 + :76 (`?tab=approvals`), and the decision is :274.
        'task.execution.approval' => ['subject_type' => 'task_submission', 'open_url' => '/module/task-management/task-management-dashboard?tab=approvals'],
    ];

    /**
     * The points decided through the LEAVE MODULE'S gate, leave (LeaveRequestApiController.php:561-578) and attendance regularisation
     * (AttendanceRegularisationApiController.php:247-269). That gate is three refusals, in this order: the role does not hold `approve_leave`; the person the request is about
     * is outside the role's scope; and the request is the caller's own ("You cannot decide your own ..."). DomainApprovals leaves out an item the gate would refuse, because
     * an item the person cannot decide is not "waiting for them" and the leave screen's own "awaiting me" list leaves it out too (LeaveDecisionAuthority).
     */
    private const LEAVE_GATE = [self::LEAVE, 'hrms.attendance.regularisation'];

    /** Every flow key this class describes, leave first. @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::POINTS);
    }

    public static function knows(string $flowKey): bool
    {
        return isset(self::POINTS[$flowKey]);
    }

    /** The point's own name, as the registry declares it ("Offer approval"); never the technical key. */
    public static function label(string $flowKey): string
    {
        $declared = (new PlatformRegistry())->workflowPoints()[$flowKey]['label'] ?? null;
        if (is_string($declared) && trim($declared) !== '') {
            return $declared;
        }

        return $flowKey === self::LEAVE ? 'Leave approval' : 'Approval request';
    }

    /** The screen where this point is decided, or null when none is known. An address that is not an internal one is never given. */
    public static function openUrl(string $flowKey): ?string
    {
        $url = self::POINTS[$flowKey]['open_url'] ?? null;

        return is_string($url) && InternalPath::valid($url) ? $url : null;
    }

    /** Is this point decided through the leave module's gate (the right, the scope, and never your own request)? */
    public static function usesLeaveGate(string $flowKey): bool
    {
        return in_array($flowKey, self::LEAVE_GATE, true);
    }

    /** Does this point's decision screen refuse the person who made the request? Today the same two points as the leave gate. */
    public static function refusesOwnRequest(string $flowKey): bool
    {
        return self::usesLeaveGate($flowKey);
    }

    /**
     * What each subject of this point is, in words.
     *
     * @param  list<int>  $ids  subject ids (a leave request's id for leave)
     * @return array<int, array{title: string, body: string, about: ?string, person_id: ?int}>  only the subjects that could be read; the rest are left to the caller's fallback
     */
    public function describe(string $flowKey, ?string $subjectType, array $ids, int $tenant): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === [] || ! isset(self::POINTS[$flowKey]) || self::POINTS[$flowKey]['subject_type'] !== $subjectType) {
            return [];
        }

        try {
            return match ($flowKey) {
                self::LEAVE => $this->describeLeave($ids, $tenant),
                'hrms.attendance.regularisation' => $this->describeRegularisation($ids, $tenant),
                'talent.recruitment.requisition' => $this->describeRequisition($ids, $tenant),
                'talent.recruitment.offer' => $this->describeOffer($ids, $tenant),
                'talent.offboarding.clearance' => $this->describeExitCase($ids, $tenant),
                'talent.mobility.transfer' => $this->describeTransfer($ids, $tenant),
                'competency.assessment.review' => $this->describeMappingReview($ids, $tenant),
                'task.execution.approval' => $this->describeTask($ids, $tenant),
                default => [],
            };
        } catch (Throwable $failure) {
            Log::warning('domain_approvals.subject_not_described', ['flow_key' => $flowKey, 'tenant' => $tenant, 'failure' => $failure->getMessage()]);

            return [];
        }
    }

    // ─── the eight subjects ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** hrms_emp_leaves (+ hrms_leave_types for the type's name): who, which days, which kind. @param list<int> $ids */
    private function describeLeave(array $ids, int $tenant): array
    {
        $rows = DB::table('hrms_emp_leaves as l')
            ->leftJoin('hrms_leave_types as t', function ($join) use ($tenant) {
                $join->on('t.id', '=', 'l.leave_type_id')->where('t.sub_institute_id', '=', $tenant);
            })
            ->where('l.sub_institute_id', $tenant)->whereNull('l.deleted_at')->whereIn('l.id', $ids)
            ->get(['l.id', 'l.user_id', 'l.from_date', 'l.to_date', 't.leave_type']);
        $names = $this->names($rows->pluck('user_id')->all());

        $out = [];
        foreach ($rows as $row) {
            $who = $names[(int) $row->user_id] ?? '';
            $text = implode(', ', array_filter([$who, self::span($row->from_date, $row->to_date)], fn ($part) => $part !== null && $part !== ''));
            if ($text === '') {
                continue;
            }
            $type = trim((string) $row->leave_type);
            // "Casual Leave" reads as "casual leave" inside a sentence; an abbreviation such as "LOP" stays as it is.
            $type = $type !== '' && preg_match('/[A-Z]{2,}/', $type) !== 1 ? mb_strtolower($type) : $type;
            $out[(int) $row->id] = [
                'title' => 'Leave request: ' . $text . ($type !== '' ? ' (' . $type . ')' : ''),
                'body' => '',
                'about' => $who !== '' ? $who : null,
                'person_id' => $row->user_id === null ? null : (int) $row->user_id,
            ];
        }

        return $out;
    }

    /** hrms_attendance_regularisations: whose day, and the times asked for. @param list<int> $ids */
    private function describeRegularisation(array $ids, int $tenant): array
    {
        $rows = DB::table('hrms_attendance_regularisations')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', $ids)
            ->get(['id', 'user_id', 'day', 'requested_in_time', 'requested_out_time']);
        $names = $this->names($rows->pluck('user_id')->all());

        $out = [];
        foreach ($rows as $row) {
            $who = $names[(int) $row->user_id] ?? '';
            $day = self::day($row->day);
            $text = implode(', ', array_filter([$who, $day?->format('D j M Y')], fn ($part) => $part !== null && $part !== ''));
            if ($text === '') {
                continue;
            }
            $times = array_filter([
                $row->requested_in_time ? 'in ' . substr((string) $row->requested_in_time, 0, 5) : null,
                $row->requested_out_time ? 'out ' . substr((string) $row->requested_out_time, 0, 5) : null,
            ]);
            $out[(int) $row->id] = [
                'title' => 'Attendance correction: ' . $text,
                'body' => $times === [] ? '' : 'Asks for ' . implode(' and ', $times) . '.',
                'about' => $who !== '' ? $who : null,
                'person_id' => $row->user_id === null ? null : (int) $row->user_id,
            ];
        }

        return $out;
    }

    /** talent_job_postings: the role being opened, where, and who asked. @param list<int> $ids */
    private function describeRequisition(array $ids, int $tenant): array
    {
        $rows = DB::table('talent_job_postings')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', $ids)
            ->get(['id', 'title', 'location', 'requested_by']);
        $names = $this->names($rows->pluck('requested_by')->all());

        $out = [];
        foreach ($rows as $row) {
            $title = trim((string) $row->title);
            if ($title === '') {
                continue;
            }
            $by = $names[(int) $row->requested_by] ?? '';
            $parts = array_filter([$by !== '' ? 'Requested by ' . $by . '.' : null, trim((string) $row->location) !== '' ? 'Location: ' . trim((string) $row->location) . '.' : null]);
            $out[(int) $row->id] = ['title' => 'Job requisition: ' . $title, 'body' => implode(' ', $parts), 'about' => null, 'person_id' => null];
        }

        return $out;
    }

    /** talent_offers + talent_job_applications (the candidate is not a user): who the offer is for, the position and the start. @param list<int> $ids */
    private function describeOffer(array $ids, int $tenant): array
    {
        $rows = DB::table('talent_offers as o')
            ->leftJoin('talent_job_applications as a', 'a.id', '=', 'o.application_id')
            ->where('o.sub_institute_id', $tenant)->whereIn('o.id', $ids)
            ->get(['o.id', 'o.position', 'o.start_date', 'a.first_name', 'a.last_name']);

        $out = [];
        foreach ($rows as $row) {
            $candidate = trim(trim((string) $row->first_name) . ' ' . trim((string) $row->last_name));
            if ($candidate === '') {
                continue;
            }
            $start = self::day($row->start_date);
            $parts = array_filter([
                trim((string) $row->position) !== '' ? 'Position: ' . trim((string) $row->position) . '.' : null,
                $start !== null ? 'Start date: ' . $start->format('j M Y') . '.' : null,
            ]);
            $out[(int) $row->id] = ['title' => 'Offer for ' . $candidate, 'body' => implode(' ', $parts), 'about' => $candidate, 'person_id' => null];
        }

        return $out;
    }

    /** talent_offboarding_cases: the leaving person, how they leave and the last day. @param list<int> $ids */
    private function describeExitCase(array $ids, int $tenant): array
    {
        $rows = DB::table('talent_offboarding_cases')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', $ids)
            ->get(['id', 'employee_id', 'exit_type', 'last_working_day']);
        $names = $this->names($rows->pluck('employee_id')->all());

        $out = [];
        foreach ($rows as $row) {
            $who = $names[(int) $row->employee_id] ?? '';
            if ($who === '') {
                continue;
            }
            $last = self::day($row->last_working_day);
            $parts = array_filter([
                trim((string) $row->exit_type) !== '' ? 'Exit type: ' . str_replace('-', ' ', trim((string) $row->exit_type)) . '.' : null,
                $last !== null ? 'Last working day: ' . $last->format('j M Y') . '.' : null,
            ]);
            $out[(int) $row->id] = ['title' => 'Exit case closure: ' . $who, 'body' => implode(' ', $parts), 'about' => $who, 'person_id' => null];
        }

        return $out;
    }

    /** s_mobility_transfers: who moves, from which team to which, and from when. @param list<int> $ids */
    private function describeTransfer(array $ids, int $tenant): array
    {
        $rows = DB::table('s_mobility_transfers')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', $ids)
            ->get(['id', 'user_id', 'from_department', 'to_department', 'effective_date']);
        $names = $this->names($rows->pluck('user_id')->all());

        $out = [];
        foreach ($rows as $row) {
            $who = $names[(int) $row->user_id] ?? '';
            if ($who === '') {
                continue;
            }
            $from = trim((string) $row->from_department);
            $to = trim((string) $row->to_department);
            $effective = self::day($row->effective_date);
            $out[(int) $row->id] = [
                'title' => 'Transfer request: ' . $who . ($from !== '' && $to !== '' ? ', ' . $from . ' to ' . $to : ($to !== '' ? ', to ' . $to : '')),
                'body' => $effective !== null ? 'Effective ' . $effective->format('j M Y') . '.' : '',
                'about' => $who,
                'person_id' => null,
            ];
        }

        return $out;
    }

    /** s_competency_mapping_reviews: which job role's requirements change, who proposed it, how many changes. @param list<int> $ids */
    private function describeMappingReview(array $ids, int $tenant): array
    {
        $rows = DB::table('s_competency_mapping_reviews')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', $ids)
            ->get(['id', 'jobrole', 'department', 'submitted_by_name', 'changes_count']);

        $out = [];
        foreach ($rows as $row) {
            $role = trim((string) $row->jobrole);
            if ($role === '') {
                continue;
            }
            $department = trim((string) $row->department);
            $count = (int) $row->changes_count;
            $parts = array_filter([
                trim((string) $row->submitted_by_name) !== '' ? 'Proposed by ' . trim((string) $row->submitted_by_name) . '.' : null,
                $count > 0 ? ($count === 1 ? '1 change.' : $count . ' changes.') : null,
            ]);
            $out[(int) $row->id] = ['title' => 'Role requirement change: ' . $role . ($department !== '' ? ' (' . $department . ')' : ''), 'body' => implode(' ', $parts), 'about' => null, 'person_id' => null];
        }

        return $out;
    }

    /** task: the work that was handed in and whose it is (the person it is allocated to). @param list<int> $ids */
    private function describeTask(array $ids, int $tenant): array
    {
        $rows = DB::table('task')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', $ids)->get(['id', 'task_title', 'task_allocated_to']);
        $names = $this->names($rows->pluck('task_allocated_to')->all());

        $out = [];
        foreach ($rows as $row) {
            $title = trim((string) $row->task_title);
            if ($title === '') {
                continue;
            }
            $who = $names[(int) $row->task_allocated_to] ?? '';
            $out[(int) $row->id] = ['title' => 'Task handed in for approval: ' . $title, 'body' => $who !== '' ? 'Done by ' . $who . '.' : '', 'about' => $who !== '' ? $who : null, 'person_id' => null];
        }

        return $out;
    }

    // ─── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param  array<int, mixed>  $ids  @return array<int, string>  user id => "First Last" (as the other inbox writes a name); a person with no name is absent */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('tbluser')->whereIn('id', $ids)->get(['id', 'first_name', 'last_name']) as $user) {
            $name = trim(trim((string) $user->first_name) . ' ' . trim((string) $user->last_name));
            if ($name !== '') {
                $out[(int) $user->id] = $name;
            }
        }

        return $out;
    }

    private static function day(mixed $value): ?CarbonImmutable
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse(substr(trim((string) $value), 0, 10));
        } catch (Throwable) {
            return null;
        }
    }

    /** "22 to 24 Dec 2026" (one month), "28 Nov to 2 Dec 2026" (one year), "28 Dec 2026 to 2 Jan 2027", or one day "22 Dec 2026". */
    private static function span(mixed $from, mixed $to): ?string
    {
        $a = self::day($from);
        $b = self::day($to);
        if ($a === null || $b === null) {
            return ($a ?? $b)?->format('j M Y');
        }
        if ($a->isSameDay($b)) {
            return $a->format('j M Y');
        }
        if ($a->format('Y-m') === $b->format('Y-m')) {
            return $a->format('j') . ' to ' . $b->format('j M Y');
        }

        return $a->year === $b->year ? $a->format('j M') . ' to ' . $b->format('j M Y') : $a->format('j M Y') . ' to ' . $b->format('j M Y');
    }

    /** What the person asked is called: the step's own name, the named person, or the role as a person reads it ("HR Manager"). */
    public static function stepLabel(object $row): string
    {
        foreach ([$row->step_name ?? null, $row->approver_user_name ?? null] as $named) {
            if (trim((string) $named) !== '') {
                return trim((string) $named);
            }
        }

        return LeaveApprovalWorkflow::label((string) ($row->approver_role ?? ''));
    }
}
