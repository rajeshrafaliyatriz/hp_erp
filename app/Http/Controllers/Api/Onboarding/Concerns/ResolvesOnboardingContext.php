<?php

namespace App\Http\Controllers\Api\Onboarding\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;

/**
 * Shared request context, filters, paging, response envelope and activity
 * logging for the Onboarding & Employee Lifecycle Center API.
 *
 * Mirrors ResolvesPerformanceContext / ResolvesCompetencyContext: every endpoint
 * under /api/onboarding/* is token authenticated (Sanctum personal access token
 * passed as the `token` query param) and tenant scoped by sub_institute_id.
 *
 * IMPORTANT - the `user_id` trap. On every /api/onboarding/* call `user_id` is
 * the CONTEXT ACTOR (whoever pressed the button), never the subject. A controller
 * that writes an owner column must take the subject from `owner_id` /
 * `employee_id` and filter on `owner_id_filter`. Writing the raw request
 * `user_id` into an owner column silently reassigns the record to the actor.
 */
trait ResolvesOnboardingContext
{
    use ResolvesApiIdentity;

    /** The workstream vocabulary behind the "Onboarding Integrations & Tasks" cards. */
    public const WORKSTREAMS = [
        'it'         => ['title' => 'IT Provisioning',     'icon' => 'it'],
        'learning'   => ['title' => 'Learning & Training', 'icon' => 'learning'],
        'payroll'    => ['title' => 'Payroll Setup',       'icon' => 'payroll'],
        'benefits'   => ['title' => 'Benefits Enrollment', 'icon' => 'benefits'],
        'compliance' => ['title' => 'Compliance',          'icon' => 'compliance'],
    ];

    /** Every category a task may carry - the workstreams plus the two admin buckets. */
    public const TASK_CATEGORIES = [
        'documents'  => 'Documents',
        'compliance' => 'Compliance',
        'it'         => 'IT',
        'learning'   => 'Learning',
        'payroll'    => 'Payroll',
        'benefits'   => 'Benefits',
        'personal'   => 'Personal',
    ];

    /**
     * The checklist every new journey is born with, grouped by workstream.
     *
     * ── WHY THIS CONST DID NOT EXIST, AND WHAT THAT COST ────────────────────
     *
     * WORKSTREAMS above declares the five areas, OnboardingTaskController::workstreams()
     * groups tasks into them and computes each one's status, and the frontend
     * renders all five cards. Every piece was built. NOTHING EVER CREATED A
     * TASK - one row exists across the whole installation - so all five cards
     * read "No tasks yet / Not Started" forever, on every journey, in every
     * organisation. The feature looked present and did nothing.
     *
     * ── day_offset IS RELATIVE TO THE JOINING DATE ─────────────────────────
     *
     * Negative is before someone starts, positive is after. This is the model
     * SuccessFactors uses ("days before Start Date") and the reason it works:
     * a laptop ordered on day one is a laptop that arrives in week two, and a
     * bank account captured on day five is a missed first payroll run.
     *
     * A journey with NO joining date gets NULL due dates rather than offsets
     * from today - an invented deadline is worse than an absent one, because it
     * shows red on a dashboard for a reason nobody can trace.
     *
     * ── owner_label IS INFORMATION, NOT ASSIGNMENT ─────────────────────────
     *
     * It names the team accountable for the work so HR knows who to chase.
     * `owner_id` stays null and HR completes every task: there is no IT or
     * Finance login gate on this module, and inventing one would leave tasks
     * stranded against roles nobody holds.
     */
    public const ONBOARDING_TASK_TEMPLATE = [
        // ── Payroll: earliest, because a missed cutoff costs a month ────────
        ['category' => 'payroll',    'day_offset' => -5, 'owner_label' => 'Finance',
         'title' => 'Collect bank account, IFSC and cancelled cheque'],
        ['category' => 'payroll',    'day_offset' => -5, 'owner_label' => 'Finance',
         'title' => 'Capture PAN and Aadhaar for TDS and UAN linking'],
        ['category' => 'payroll',    'day_offset' => -3, 'owner_label' => 'Finance',
         'title' => 'Register or link UAN, and ESIC number if applicable'],
        ['category' => 'payroll',    'day_offset' => -3, 'owner_label' => 'Finance',
         'title' => 'Assign salary structure and confirm tax regime'],

        // ── IT: ordered before the start date so it is there on day one ─────
        ['category' => 'it',         'day_offset' => -3, 'owner_label' => 'IT',
         'title' => 'Issue laptop and peripherals'],
        ['category' => 'it',         'day_offset' => -2, 'owner_label' => 'IT',
         'title' => 'Create email account and directory identity'],
        ['category' => 'it',         'day_offset' => -1, 'owner_label' => 'IT',
         'title' => 'Grant system and application access for the role'],
        ['category' => 'it',         'day_offset' =>  0, 'owner_label' => 'IT',
         'title' => 'Issue access card and desk phone or SIM'],

        // ── Compliance: signed once they are here, and dated ────────────────
        ['category' => 'compliance', 'day_offset' =>  1, 'owner_label' => 'HR',
         'title' => 'Acknowledge employee handbook and code of conduct'],
        ['category' => 'compliance', 'day_offset' =>  1, 'owner_label' => 'HR',
         'title' => 'Acknowledge IT and data protection policy'],
        ['category' => 'compliance', 'day_offset' =>  3, 'owner_label' => 'HR',
         'title' => 'Verify education certificates and previous relieving letter'],

        // ── Benefits: after joining, inside the enrolment window ────────────
        ['category' => 'benefits',   'day_offset' =>  7, 'owner_label' => 'HR',
         'title' => 'Enrol in group health cover and record nominee'],
        ['category' => 'benefits',   'day_offset' =>  7, 'owner_label' => 'HR',
         'title' => 'Record statutory nomination for PF and gratuity'],

        // ── Learning: the role's mandatory courses are assigned by
        //    LearningAssigner on employee.role_assigned; this task is the
        //    human check that they were, and were started.
        ['category' => 'learning',   'day_offset' =>  2, 'owner_label' => 'Manager',
         'title' => 'Confirm role-mandatory courses are assigned'],
        ['category' => 'learning',   'day_offset' => 14, 'owner_label' => 'Manager',
         'title' => 'Review induction learning progress'],
    ];

    /** The seven default steps seeded onto a new journey, in order. */
    public const DEFAULT_STAGES = [
        ['stage_key' => 'offer_accepted',   'title' => 'Offer Accepted'],
        ['stage_key' => 'preboarding',      'title' => 'Preboarding'],
        ['stage_key' => 'first_day',        'title' => 'First Day'],
        ['stage_key' => 'orientation',      'title' => 'Orientation & Training'],
        ['stage_key' => 'team_integration', 'title' => 'Team Integration'],
        ['stage_key' => 'probation',        'title' => 'Probation Period'],
        ['stage_key' => 'confirmation',     'title' => 'Confirmation'],
    ];

    /**
     * @return array{sub_institute_id:int, user_id:int|null}|\Illuminate\Http\JsonResponse
     */
    protected function onboardingContext(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);

        if (!is_array($identity)) {
            return $identity;
        }

        return [
            'sub_institute_id' => $identity['sub_institute_id'],
            'user_id'          => $identity['user_id'],
        ];
    }

    /** Treat 'all', '0' and empty string as "no filter". */
    protected function activeOnbFilter($value): ?string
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
    protected function onboardingPaging(Request $request, int $defaultPerPage = 25): array
    {
        $page = (int) ($request->input('page') ?: 1);
        $perPage = (int) ($request->input('per_page') ?: $defaultPerPage);

        return [
            'page'     => max(1, $page),
            'per_page' => min(200, max(5, $perPage)),
        ];
    }

    /** Whitelisted sorting - never interpolate a client string into ORDER BY. */
    protected function onboardingSort(Request $request, array $allowed, string $default, string $defaultDir = 'desc'): array
    {
        $column = (string) $request->input('sort_by', $default);
        $direction = strtolower((string) $request->input('sort_dir', $defaultDir)) === 'asc' ? 'asc' : 'desc';

        return [
            in_array($column, $allowed, true) ? $column : $default,
            $direction,
        ];
    }

    /** The {status,message,data} envelope every other module in this API returns. */
    protected function onboardingResponse($data, string $message = 'Success', int $code = 200, array $extra = [])
    {
        return response()->json(array_merge([
            'status'  => 1,
            'message' => $message,
            'data'    => $data,
        ], $extra), $code);
    }

    protected function onboardingError(string $message, int $code = 400, array $extra = [])
    {
        return response()->json(array_merge([
            'status'  => 0,
            'message' => $message,
        ], $extra), $code);
    }

    /**
     * Validate IDs that point into organisation master data before a journey is
     * written. Integer validation alone accepts another tenant's records.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>|\Illuminate\Http\JsonResponse
     */
    protected function validateOnboardingReferences(int $tenant, array $attributes)
    {
        foreach ([
            'employee_id' => 'Employee',
            'manager_id'  => 'Reporting manager',
            'buddy_id'    => 'Onboarding buddy',
        ] as $field => $label) {
            if (!array_key_exists($field, $attributes) || $attributes[$field] === null || $attributes[$field] === '') {
                continue;
            }

            $exists = DB::table('tbluser')
                ->where('sub_institute_id', $tenant)
                ->where('id', (int) $attributes[$field])
                ->whereNull('deleted_at')
                ->exists();

            if (!$exists) {
                return $this->onboardingError($label . ' was not found in this organisation.', 404);
            }
        }

        if (!empty($attributes['department_id'])) {
            $departmentExists = DB::table('hrms_departments')
                ->where('sub_institute_id', $tenant)
                ->where('id', (int) $attributes['department_id'])
                ->whereNull('deleted_at')
                ->exists();

            if (!$departmentExists) {
                return $this->onboardingError('Department was not found in this organisation.', 404);
            }
        }

        $application = null;
        if (!empty($attributes['application_id'])) {
            $application = DB::table('talent_job_applications')
                ->where('sub_institute_id', $tenant)
                ->where('id', (int) $attributes['application_id'])
                ->whereNull('deleted_at')
                ->first(['id']);

            if (!$application) {
                return $this->onboardingError('Application was not found in this organisation.', 404);
            }
        }

        if (!empty($attributes['offer_id'])) {
            // talent_offers has NO deleted_at column (a lookup that asked for one ended in SQL error 1054), and its status ENUM cannot hold 'accepted'.
            $offer = DB::table('talent_offers')
                ->where('sub_institute_id', $tenant)
                ->where('id', (int) $attributes['offer_id'])
                ->first(['id', 'application_id', 'status']);

            if (!$offer) {
                return $this->onboardingError('Offer was not found in this organisation.', 404);
            }

            if (!\App\Services\Talent\OfferStatus::isAccepted((int) $tenant, (int) $offer->id)) {
                return $this->onboardingError('Only an accepted offer can be linked to onboarding.', 422);
            }

            if ($application && (int) $offer->application_id !== (int) $application->id) {
                return $this->onboardingError('The offer and application do not belong together.', 422);
            }
        }

        return $attributes;
    }

    protected function onboardingUserExists(int $tenant, ?int $userId): bool
    {
        return $userId === null || DB::table('tbluser')
            ->where('sub_institute_id', $tenant)
            ->where('id', $userId)
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * Append a row to the onboarding activity feed (Lifecycle Timeline + audit).
     *
     * @param array<int, array{field:string, label:string, old:mixed, new:mixed}>|null $changes
     */
    protected function logOnboardingActivity(
        int $subInstituteId,
        ?int $actorId,
        string $action,
        string $description,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?string $subjectName = null,
        ?array $changes = null,
        ?int $journeyId = null
    ): void {
        DB::table('talent_onboarding_activity_log')->insert([
            'sub_institute_id' => $subInstituteId,
            'user_id'          => $actorId,
            'actor_name'       => $this->resolveOnbActorName($actorId, $subInstituteId),
            'action'           => $action,
            'description'      => $description,
            'subject_type'     => $subjectType,
            'subject_id'       => $subjectId,
            'subject_name'     => $subjectName !== null ? mb_substr($subjectName, 0, 191) : null,
            'changes'          => ($changes !== null && $changes !== []) ? json_encode(array_values($changes)) : null,
            'journey_id'       => $journeyId,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }

    /** Display name for the feed's actor column, from the single user master. */
    protected function resolveOnbActorName(?int $userId, ?int $subInstituteId = null): ?string
    {
        if (!$userId) {
            return null;
        }

        $user = DB::table('tbluser')
            ->where('id', $userId)
            ->first(['first_name', 'last_name', 'user_name', 'sub_institute_id']);

        // Legacy/system rows may be global (NULL/0 tenant). A concrete row
        // belonging to another tenant must never be used as an actor label.
        $actorTenant = $user->sub_institute_id ?? null;
        if ($user && $subInstituteId !== null && !in_array((int) $actorTenant, [0, $subInstituteId], true)) {
            return null;
        }

        if (!$user) {
            return null;
        }

        $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));

        return $name !== '' ? $name : ($user->user_name ?? null);
    }

    /**
     * Field-level diff for the audit trail. Only columns present in $after AND
     * actually different are returned.
     *
     * @param  object|array<string, mixed> $before
     * @param  array<string, mixed>        $after
     * @param  array<string, string>       $labels column => display label
     * @return array<int, array{field:string, label:string, old:mixed, new:mixed}>
     */
    protected function diffOnboardingChanges($before, array $after, array $labels): array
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
     * Employee display bundle for the profile card, owner column and contacts,
     * resolved from tbluser + hrms_departments + org_designation.
     *
     * @param  array<int, int> $userIds
     * @return array<int, array{id:int, name:string, employee_no:?string, email:?string, mobile:?string, initials:string, department_id:?int, department:?string, designation:?string, joined_date:?string, location:?string, centre:?string, image:?string}>
     */
    protected function onboardingDirectory(int $subInstituteId, array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds)));

        if (empty($userIds)) {
            return [];
        }

        // D16 (24 Dec 2026): the work centre of each person (`tbluser.location_id` -> `org_locations.name`), only on a database that has the centres (OrgLocations::ready()).
        $withCentres = \App\Support\OrgLocations::ready();

        $users = DB::table('tbluser')
            ->where('sub_institute_id', $subInstituteId)
            ->whereIn('id', $userIds)
            ->get(array_merge([
                'id', 'first_name', 'last_name', 'user_name', 'employee_no', 'email', 'mobile',
                'department_id', 'joined_date', 'image', 'city',
                'probation_period_from', 'probation_period_to',
            ], $withCentres ? ['location_id'] : []));

        $centreIds = $withCentres ? $users->pluck('location_id')->filter()->unique()->values()->all() : [];

        // The organisation's own centres only, and not a deleted one: the name of a centre that is gone is not where anybody works.
        $centres = empty($centreIds)
            ? collect()
            : DB::table('org_locations')
                ->where('sub_institute_id', $subInstituteId)
                ->whereNull('deleted_at')
                ->whereIn('id', $centreIds)
                ->pluck('name', 'id');

        $departmentIds = $users->pluck('department_id')->filter()->unique()->values()->all();

        $departments = empty($departmentIds)
            ? collect()
            : DB::table('hrms_departments')
                ->where('sub_institute_id', $subInstituteId)
                ->whereIn('id', $departmentIds)
                ->pluck('department', 'id');

        $designations = DB::table('org_designation')
            ->where('sub_institute_id', $subInstituteId)
            ->whereIn('user_id', $userIds)
            ->pluck('designation', 'user_id');

        $directory = [];

        foreach ($users as $user) {
            $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
            $name = $name !== '' ? $name : ($user->user_name ?? 'Unknown');
            $centre = ($user->location_id ?? null) ? trim((string) ($centres[$user->location_id] ?? '')) : '';

            $directory[(int) $user->id] = [
                'id'                    => (int) $user->id,
                'name'                  => $name,
                'employee_no'           => $user->employee_no,
                'email'                 => $user->email,
                'mobile'                => $user->mobile,
                'initials'              => $this->onbInitialsOf($name),
                'department_id'         => $user->department_id ? (int) $user->department_id : null,
                'department'            => $user->department_id ? ($departments[$user->department_id] ?? null) : null,
                'designation'           => $designations[$user->id] ?? null,
                'joined_date'           => $user->joined_date,
                'location'              => $user->city,
                // The person's work centre (D16), or null: no centre set, a deleted one, or a database without centres.
                'centre'                => $centre !== '' ? $centre : null,
                'image'                 => $user->image,
                'probation_period_from' => $user->probation_period_from,
                'probation_period_to'   => $user->probation_period_to,
            ];
        }

        return $directory;
    }

    protected function onbInitialsOf(?string $name): string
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
     * The hire's display identity for a journey row.
     *
     * A journey may point at a tbluser (post joining) or only carry candidate_*
     * details (preboarding, before the employee record exists), so both paths
     * have to produce the same shape for the table and the sidebar.
     *
     * @param  array<int, array<string, mixed>> $directory
     * @return array{name:string, initials:string, email:?string, employee_no:?string, image:?string}
     */
    protected function journeyIdentity($journey, array $directory): array
    {
        // Callers pass either a full Eloquent model or a partially-selected
        // stdClass row (the filters endpoint only needs a handful of columns), so
        // every candidate_* read below must tolerate an absent property.
        $employee = ($journey->employee_id ?? null) ? ($directory[(int) $journey->employee_id] ?? null) : null;

        if ($employee) {
            return [
                'name'        => $employee['name'],
                'initials'    => $employee['initials'],
                'email'       => $employee['email'],
                'employee_no' => $employee['employee_no'],
                'image'       => $employee['image'],
            ];
        }

        $name = ($journey->candidate_name ?? null) ?: 'Unnamed hire';

        return [
            'name'        => $name,
            'initials'    => $this->onbInitialsOf($name),
            'email'       => $journey->candidate_email ?? null,
            'employee_no' => null,
            'image'       => null,
        ];
    }

    /** "15 May 2025" - the date format every column and card on the screen uses. */
    protected function onbDateLabel($date): ?string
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

    /** "05 May 2025, 11:30 AM" - the activity feed format. */
    protected function onbDateTimeLabel($value): ?string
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

    /** "02 May - 15 May 2025" - the journey timeline's step subtitle. */
    protected function onbRangeLabel($start, $end): ?string
    {
        $startLabel = $this->onbDateLabel($start);
        $endLabel = $this->onbDateLabel($end);

        if ($startLabel && $endLabel) {
            if ($startLabel === $endLabel) {
                return $startLabel;
            }

            // A back-dated offer can leave a stage whose stored start is later
            // than its end; render the span in order rather than reversed.
            return strtotime((string) $start) > strtotime((string) $end)
                ? $endLabel . ' - ' . $startLabel
                : $startLabel . ' - ' . $endLabel;
        }

        return $startLabel ?: $endLabel;
    }

    /** Human label for the raw status / stage enums the screen renders. */
    protected function onbStatusLabel(?string $status): ?string
    {
        return match ($status) {
            'not-started'  => 'Not Started',
            'in-progress'  => 'In Progress',
            'in_progress'  => 'In Progress',
            'on-hold'      => 'On Hold',
            'pending'      => 'Pending',
            'sent'         => 'Sent',
            'received'     => 'Received',
            'verified'     => 'Verified',
            'rejected'     => 'Rejected',
            'blocked'      => 'Blocked',
            'completed'    => 'Completed',
            'cancelled'    => 'Cancelled',
            'skipped'      => 'Skipped',
            'confirmed'    => 'Confirmed',
            'extended'     => 'Extended',
            'terminated'   => 'Terminated',
            default        => $status ? ucwords(str_replace(['_', '-'], ' ', $status)) : null,
        };
    }

    protected function onbStageLabel(?string $stage): ?string
    {
        return match ($stage) {
            'offer_accepted'   => 'Offer Accepted',
            'preboarding'      => 'Preboarding',
            'first_day'        => 'First Day',
            'orientation'      => 'Orientation & Training',
            'team_integration' => 'Team Integration',
            'probation'        => 'Probation Period',
            'confirmation'     => 'Confirmation',
            'confirmed'        => 'Confirmed',
            'exited'           => 'Exited',
            default            => $stage ? ucwords(str_replace('_', ' ', $stage)) : null,
        };
    }

    protected function onbCategoryLabel(?string $category): ?string
    {
        if (!$category) {
            return null;
        }

        return self::TASK_CATEGORIES[$category] ?? ucwords(str_replace('_', ' ', $category));
    }

    /**
     * Completed-task percentage for a set of journeys, in one grouped query.
     *
     * @param  array<int, int> $journeyIds
     * @return array<int, array{total:int, completed:int, pct:int}>
     */
    protected function taskProgressFor(int $subInstituteId, array $journeyIds): array
    {
        $journeyIds = array_values(array_unique(array_filter($journeyIds)));

        if (empty($journeyIds)) {
            return [];
        }

        $rows = DB::table('talent_onboarding_tasks')
            ->where('sub_institute_id', $subInstituteId)
            ->whereNull('deleted_at')
            ->whereIn('journey_id', $journeyIds)
            ->select(
                'journey_id',
                DB::raw('COUNT(*) as total'),
                DB::raw('SUM(status = "completed") as completed')
            )
            ->groupBy('journey_id')
            ->get();

        $progress = [];

        foreach ($rows as $row) {
            $total = (int) $row->total;
            $completed = (int) $row->completed;

            $progress[(int) $row->journey_id] = [
                'total'     => $total,
                'completed' => $completed,
                'pct'       => $total > 0 ? (int) round($completed / $total * 100) : 0,
            ];
        }

        return $progress;
    }

    /**
     * Next unique journey code for the tenant (OHB-2025-0001).
     *
     * Derived from the highest existing sequence rather than a row count, so a
     * deleted journey can never hand its code to a new one.
     */
    protected function nextJourneyCode(int $subInstituteId): string
    {
        $year = now()->year;
        $prefix = 'OHB-' . $year . '-';

        $last = DB::table('talent_onboarding_journeys')
            ->where('sub_institute_id', $subInstituteId)
            ->where('journey_code', 'like', $prefix . '%')
            ->orderByDesc('journey_code')
            ->value('journey_code');

        $sequence = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Locate a journey inside the tenant, or return the 404 envelope.
     *
     * @return \App\Models\Onboarding\OnboardingJourney|\Illuminate\Http\JsonResponse
     */
    protected function findJourney(int $subInstituteId, $journeyId)
    {
        $journey = \App\Models\Onboarding\OnboardingJourney::where('sub_institute_id', $subInstituteId)
            ->find($journeyId);

        return $journey ?: $this->onboardingError('Onboarding journey not found', 404);
    }
}
