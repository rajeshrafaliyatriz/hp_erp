<?php

namespace App\Http\Controllers\Api\Me;

use App\Http\Controllers\Api\Onboarding\Concerns\ResolvesOnboardingContext;
use App\Http\Controllers\Api\Onboarding\OnboardingTaskController;
use App\Http\Controllers\Controller;
use App\Services\Talent\InterviewBrief;
use App\Services\Talent\OffboardingCaseFactory;
use App\Support\OrgLocations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * "My Talent": what an Employee may see and do about their OWN onboarding and exit (owner decision of 21 Dec 2026, Docs/talent-management/EMPLOYEE-SCREENS-CONTRACT.md).
 *
 * THE RULE THE WHOLE FILE RESTS ON: nothing in the request names a person. The caller is the owner of the token (ResolvesApiIdentity); the organisation is the one written on
 * that account. Every query below carries BOTH `sub_institute_id` = the caller's organisation AND the caller's own user id (`employee_id`, `owner_id`), so there is no id to
 * tamper with and no role to check: a stranger's task, another organisation's task and a task that belongs to HR are all the same answer, 404 "Task not found". The routes carry
 * `api.token` and nothing else on purpose (routes/api.php); the HR centres keep their own gates and their own controllers, which this file never calls for anything but the one
 * shared write (see completeTask).
 *
 * No e-mail, SMS or notification is sent from here. A resignation is a row HR will find on its own screen; telling HR is a separate decision.
 *
 * Envelope (the contract, not the older `status: 1` of the HR controllers): `{status: true, data}` on success, `{status: false, message}` on refusal.
 */
class MyTalentController extends Controller
{
    use ResolvesOnboardingContext;

    /** What an Employee files. The model's EXIT_TYPES and STATUSES hold both words; the HR centre's own cases use 'voluntary' / 'Notice Period' (see exitStatusLabel). */
    private const EXIT_TYPE_RESIGNATION = 'resignation';

    private const EXIT_STATUS_INITIATED = 'initiated';

    private const EXIT_STATUS_WITHDRAWN = 'cancelled';

    /**
     * A case in either of these (compared lower-case) is over. Everything else is in flight, which is deliberately wider than OffboardingCase::ACTIVE_STATUSES: the table holds two
     * vocabularies (that model's 'notice-period' and the HR centre's 'Notice Period'), and a person with an HR-opened case must not be able to file a second one.
     */
    private const EXIT_ENDED = ['closed', 'cancelled', 'withdrawn'];

    /** A closed exit stays on the person's page this long, then the page is empty again. */
    private const CLOSED_EXIT_VISIBLE_DAYS = 90;

    /* ------------------------------------------------------------------ *
     * GET /api/me/talent/summary
     * ------------------------------------------------------------------ */

    public function summary(Request $request)
    {
        $me = $this->caller($request);
        if ($me instanceof JsonResponse) {
            return $me;
        }

        ['tenant' => $tenant, 'user_id' => $userId] = $me;

        $onboarding = null;
        $journey = $this->myJourney($tenant, $userId);

        if ($journey) {
            $progress = $this->journeyProgress($tenant, (int) $journey->id);

            $onboarding = [
                'has_journey'      => true,
                'status'           => $journey->status,
                'status_label'     => $this->onbStatusLabel($journey->status),
                'stage'            => $journey->stage,
                'stage_label'      => $this->onbStageLabel($journey->stage),
                'progress_percent' => $progress['pct'],
                'tasks_open'       => $progress['total'] - $progress['completed'],
                'tasks_total'      => $progress['total'],
                'joining_date'     => $this->day($journey->joining_date),
            ];
        }

        $case = $this->myExitCase($tenant, $userId);

        return $this->ok([
            'onboarding'         => $onboarding,
            'exit'               => $case ? [
                'has_case'         => true,
                'status'           => $case->status,
                'status_label'     => $this->exitStatusLabel($case->status),
                'last_working_day' => $this->day($case->last_working_day),
            ] : null,
            'internal_jobs_open' => $this->openInternalJobs($tenant),
            // The interviews the person is on that are still to come (not cancelled, not finished); the screen shows one linked row only when this is above 0. Additive.
            'interviews'         => ['upcoming' => $this->upcomingInterviews($tenant, $userId), 'feedback_due' => $this->feedbackDueInterviews($tenant, $userId)],
        ]);
    }

    /* ------------------------------------------------------------------ *
     * GET /api/me/talent/onboarding
     * ------------------------------------------------------------------ */

    public function onboarding(Request $request)
    {
        $me = $this->caller($request);
        if ($me instanceof JsonResponse) {
            return $me;
        }

        ['tenant' => $tenant, 'user_id' => $userId] = $me;

        $journey = $this->myJourney($tenant, $userId);

        // No journey is an answer, not an error: HR has not started this person's onboarding yet.
        if (!$journey) {
            return $this->ok(null);
        }

        $journeyId = (int) $journey->id;

        $tasks = DB::table('talent_onboarding_tasks')
            ->where('sub_institute_id', $tenant)
            ->where('journey_id', $journeyId)
            ->whereNull('deleted_at')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit(500)
            ->get();

        $stages = DB::table('talent_onboarding_journey_stages')
            ->where('sub_institute_id', $tenant)
            ->where('journey_id', $journeyId)
            ->whereNull('deleted_at')
            // A skipped step does not apply to this person; listing it as "pending" would promise something that will never happen.
            ->where('status', '!=', 'skipped')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $documents = DB::table('talent_onboarding_documents')
            ->where('sub_institute_id', $tenant)
            ->where('journey_id', $journeyId)
            ->whereNull('deleted_at')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $typeNames = $documents->pluck('document_type_id')->filter()->unique()->values()->all();
        $typeNames = $typeNames === []
            ? collect()
            : DB::table('document_type')->whereIn('id', $typeNames)->pluck('document_type', 'id');

        // Names for the people, never ids on their own: the caller, the manager, the buddy and whoever owns a task. Tenant-scoped inside onboardingDirectory().
        $directory = $this->onboardingDirectory($tenant, array_merge(
            [$userId, $journey->manager_id, $journey->buddy_id],
            $tasks->pluck('owner_id')->all()
        ));

        $progress = $this->journeyProgress($tenant, $journeyId);
        $self = $directory[$userId] ?? null;

        return $this->ok([
            'journey' => [
                'id'                  => $journeyId,
                'status'              => $journey->status,
                'status_label'        => $this->onbStatusLabel($journey->status),
                'stage'               => $journey->stage,
                'stage_label'         => $this->onbStageLabel($journey->stage),
                'joining_date'        => $this->day($journey->joining_date),
                'probation_start'     => $this->day($journey->probation_start),
                'probation_end'       => $this->day($journey->probation_end),
                'confirmation_status' => $journey->confirmation_status,
                'confirmation_label'  => $this->onbStatusLabel($journey->confirmation_status),
                'progress_percent'    => $progress['pct'],
                'position'            => $journey->position ?: ($self['designation'] ?? null),
                'department'          => $self['department'] ?? $this->departmentName($tenant, $journey->department_id),
                // The person's work centre first (D16, 24 Dec 2026: the same rule as the HR screen), then the journey's own place of work. Never tbluser.city, which is where the person lives.
                'location'            => ($self['centre'] ?? null) ?: ($journey->location ?: null),
                'manager'             => $this->personRef($directory, $journey->manager_id),
                'buddy'               => $this->personRef($directory, $journey->buddy_id),
            ],
            'stages' => $stages->map(fn ($stage) => [
                'id'           => (int) $stage->id,
                'key'          => $stage->stage_key,
                'label'        => $stage->title,
                'status'       => $this->stageStatus($stage->status),
                'due_date'     => $this->day($stage->end_date),
                'completed_on' => $this->day($stage->completed_at),
            ])->values()->all(),
            'tasks'     => $tasks->map(fn ($task) => $this->presentTask($task, $userId, $directory))->values()->all(),
            'documents' => $documents->map(fn ($document) => [
                'id'           => (int) $document->id,
                'name'         => $document->title,
                'type'         => $document->document_type_id ? ($typeNames[$document->document_type_id] ?? null) : null,
                'status'       => $document->status,
                'status_label' => $this->onbStatusLabel($document->status),
                'required'     => (bool) $document->is_mandatory,
                'submitted_on' => $this->day($document->submitted_at),
            ])->values()->all(),
        ]);
    }

    /* ------------------------------------------------------------------ *
     * POST /api/me/talent/onboarding/tasks/{id}/complete
     * ------------------------------------------------------------------ */

    /**
     * Completes ONE task, and only when it sits on the caller's own journey AND the caller is its owner.
     *
     * Both conditions are in the one query (myOwnTask), so "not found", "somebody else's", "HR's" (owner NULL, a team label) and "another organisation's" cannot be told apart
     * from outside: all are 404. The write itself is OnboardingTaskController::complete, called rather than copied, so what completing a task means (status, timestamp, the
     * activity-feed row HR reads) stays in one place; the journey's progress is not stored anywhere, it is counted from the tasks on every read, so there is nothing more to
     * recompute. Two things that method would do for any caller are closed off here: `reopen` is forced off (this endpoint only completes), and a task that is already complete
     * is answered 200 WITHOUT calling it, because it would stamp a second time and write a second activity row.
     */
    public function completeTask(Request $request, $id)
    {
        $me = $this->caller($request);
        if ($me instanceof JsonResponse) {
            return $me;
        }

        ['tenant' => $tenant, 'user_id' => $userId] = $me;

        $taskId = (int) $id;

        if ($taskId <= 0 || !$this->myOwnTask($tenant, $userId, $taskId)) {
            return $this->fail('Task not found', 404);
        }

        $failure = DB::transaction(function () use ($request, $tenant, $userId, $taskId) {
            // Re-read under a row lock: two taps on the button must not both get past "not complete yet".
            $task = DB::table('talent_onboarding_tasks')
                ->where('sub_institute_id', $tenant)
                ->where('id', $taskId)
                ->where('owner_id', $userId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if (!$task) {
                return $this->fail('Task not found', 404);
            }

            if ($task->status === 'completed') {
                return null;
            }

            $request->merge(['reopen' => false]);
            $response = app(OnboardingTaskController::class)->complete($request, $taskId);

            if ($response->getStatusCode() !== 200) {
                return $this->fail('The task could not be completed. Please try again.', 500);
            }

            return null;
        });

        if ($failure instanceof JsonResponse) {
            return $failure;
        }

        $task = $this->myOwnTask($tenant, $userId, $taskId);

        if (!$task) {
            return $this->fail('Task not found', 404);
        }

        $progress = $this->journeyProgress($tenant, (int) $task->journey_id);
        $directory = $this->onboardingDirectory($tenant, [$userId]);

        return $this->ok([
            'task'             => $this->presentTask($task, $userId, $directory),
            'progress_percent' => $progress['pct'],
            'tasks_open'       => $progress['total'] - $progress['completed'],
            'tasks_total'      => $progress['total'],
        ]);
    }

    /* ------------------------------------------------------------------ *
     * GET /api/me/talent/exit
     * ------------------------------------------------------------------ */

    public function exit(Request $request)
    {
        $me = $this->caller($request);
        if ($me instanceof JsonResponse) {
            return $me;
        }

        $case = $this->myExitCase($me['tenant'], $me['user_id']);

        return $this->ok($case ? $this->presentExit($case) : null);
    }

    /* ------------------------------------------------------------------ *
     * POST /api/me/talent/exit/resign
     * ------------------------------------------------------------------ */

    /**
     * The caller files THEIR OWN resignation. Nothing selects the employee: the case is written for the token's owner, with department and manager taken from that person's own
     * record. The columns follow OffboardingController::store (the HR path) except where the contract chooses otherwise: exit_type 'resignation' and status 'initiated' (HR's own
     * cases are 'voluntary' / 'Notice Period'), so a resignation filed here is recognisable, and withdrawable until HR picks it up.
     */
    public function resign(Request $request)
    {
        $me = $this->caller($request);
        if ($me instanceof JsonResponse) {
            return $me;
        }

        ['tenant' => $tenant, 'user_id' => $userId] = $me;

        $validator = Validator::make($request->all(), [
            'last_working_day' => ['required', 'date_format:Y-m-d', 'after_or_equal:' . now()->toDateString()],
            'exit_reason'      => ['required', 'string', 'max:191'],
            'notes'            => ['nullable', 'string', 'max:2000'],
        ], [
            'last_working_day.required'         => 'Please choose your last working day.',
            'last_working_day.date_format'      => 'Please choose your last working day as a date.',
            'last_working_day.after_or_equal'   => 'Your last working day cannot be in the past.',
            'exit_reason.required'              => 'Please tell us the reason.',
            'exit_reason.max'                   => 'The reason is too long. Please keep it under 191 characters.',
            'notes.max'                         => 'The notes are too long. Please keep them under 2000 characters.',
        ]);

        if ($validator->fails()) {
            return $this->fail((string) $validator->errors()->first(), 422, ['errors' => $validator->errors()->toArray()]);
        }

        $input = $validator->validated();
        $reason = trim((string) $input['exit_reason']);
        $notes = trim((string) ($input['notes'] ?? ''));

        if ($reason === '') {
            return $this->fail('Please tell us the reason.', 422);
        }

        $result = DB::transaction(function () use ($tenant, $userId, $input, $reason, $notes) {
            $columns = ['id', 'first_name', 'last_name', 'user_name', 'department_id', 'reporting_manager_id'];

            // Only where the centres feature is installed on this database (OrgLocations::ready): a deploy can be ahead of the schema.
            if (OrgLocations::ready()) {
                $columns[] = 'location_id';
            }

            // The caller's own row, locked: a second tap of "Resign" waits here, then sees the case the first one made.
            $person = DB::table('tbluser')
                ->where('sub_institute_id', $tenant)
                ->where('id', $userId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first($columns);

            if (!$person) {
                return ['code' => 404, 'message' => 'Your employee record was not found.'];
            }

            if ($this->hasExitInFlight($tenant, $userId)) {
                return ['code' => 422, 'message' => 'You already have an exit in progress. Please speak to HR if something needs to change.'];
            }

            $name = $this->nameOf($person);
            $stamp = date('d M Y, h:i A');

            $caseId = DB::table('talent_offboarding_cases')->insertGetId([
                'sub_institute_id'     => $tenant,
                'employee_id'          => $userId,
                'department_id'        => $person->department_id,
                // The place the person WORKS (their centre), as in OffboardingController::store; empty when unknown, never their home city.
                'location'             => $this->workCentreName($person, $tenant),
                'exit_type'            => self::EXIT_TYPE_RESIGNATION,
                'exit_reason'          => $reason,
                'notice_date'          => now()->toDateString(),
                'last_working_day'     => $input['last_working_day'],
                'status'               => self::EXIT_STATUS_INITIATED,
                'manager_id'           => $person->reporting_manager_id ?: null,
                // The same starting checklist HR's cases get. `documents` is left empty on purpose: OffboardingController::show seeds its honest all-pending list when it is.
                'clearance_tasks'      => json_encode(OffboardingCaseFactory::DEFAULT_CLEARANCE_TASKS),
                'comments'             => json_encode($notes === '' ? [] : [[
                    'id'        => uniqid(),
                    'comment'   => $notes,
                    'timestamp' => $stamp,
                    'author'    => $name,
                    'initials'  => $this->onbInitialsOf($name),
                ]]),
                'activity_log'         => json_encode([[
                    'id'          => uniqid(),
                    'action'      => 'Resignation Submitted',
                    'description' => 'Resignation submitted by the employee.',
                    'timestamp'   => $stamp,
                    'actor'       => $name,
                ]]),
                'created_by'           => $userId,
                'updated_by'           => $userId,
                'created_at'           => now(),
                'updated_at'           => now(),
            ]);

            return ['code' => 201, 'case_id' => (int) $caseId];
        });

        if ($result['code'] !== 201) {
            return $this->fail($result['message'], $result['code']);
        }

        $case = DB::table('talent_offboarding_cases')
            ->where('sub_institute_id', $tenant)
            ->where('employee_id', $userId)
            ->where('id', $result['case_id'])
            ->first();

        return $this->ok($this->presentExit($case), 201, 'Your resignation has been submitted.');
    }

    /* ------------------------------------------------------------------ *
     * POST /api/me/talent/exit/withdraw
     * ------------------------------------------------------------------ */

    /**
     * Withdraws the caller's OWN resignation, and only while HR has not started on it (status 'initiated'). The row is kept and marked 'cancelled', never deleted. The request
     * carries no id, so there is no way to point it at somebody else's case: the case is found by the token's owner, and a caller with nothing to withdraw gets 422.
     */
    public function withdraw(Request $request)
    {
        $me = $this->caller($request);
        if ($me instanceof JsonResponse) {
            return $me;
        }

        ['tenant' => $tenant, 'user_id' => $userId] = $me;

        $withdrawn = DB::transaction(function () use ($tenant, $userId) {
            $case = DB::table('talent_offboarding_cases')
                ->where('sub_institute_id', $tenant)
                ->where('employee_id', $userId)
                ->where('exit_type', self::EXIT_TYPE_RESIGNATION)
                ->where('status', self::EXIT_STATUS_INITIATED)
                ->whereNull('deleted_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (!$case) {
                return false;
            }

            $person = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('id', $userId)->first(['first_name', 'last_name', 'user_name']);

            $log = json_decode((string) $case->activity_log, true);
            $log = is_array($log) ? $log : [];
            $log[] = [
                'id'          => uniqid(),
                'action'      => 'Resignation Withdrawn',
                'description' => 'The employee withdrew the resignation before HR started the exit.',
                'timestamp'   => date('d M Y, h:i A'),
                'actor'       => $person ? $this->nameOf($person) : 'Employee',
            ];

            // The status is in the WHERE too: if anything moved the case since the read above, nothing is written.
            return DB::table('talent_offboarding_cases')
                ->where('sub_institute_id', $tenant)
                ->where('employee_id', $userId)
                ->where('id', $case->id)
                ->where('status', self::EXIT_STATUS_INITIATED)
                ->update([
                    'status'       => self::EXIT_STATUS_WITHDRAWN,
                    'activity_log' => json_encode($log),
                    'updated_by'   => $userId,
                    'updated_at'   => now(),
                ]) === 1;
        });

        if (!$withdrawn) {
            return $this->fail('You can only withdraw a resignation that HR has not started on yet.', 422);
        }

        $case = $this->myExitCase($tenant, $userId);

        return $this->ok($case ? $this->presentExit($case) : null, 200, 'Your resignation has been withdrawn.');
    }

    /* ------------------------------------------------------------------ *
     * Identity and envelope
     * ------------------------------------------------------------------ */

    /** @return array{tenant:int, user_id:int}|JsonResponse */
    private function caller(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);

        if (!is_array($identity)) {
            // Same refusal (401 / 400), in this endpoint's envelope.
            $body = $identity->getData(true);

            return $this->fail((string) ($body['message'] ?? 'You are not signed in.'), $identity->getStatusCode());
        }

        return ['tenant' => $identity['sub_institute_id'], 'user_id' => $identity['user_id']];
    }

    private function ok($data, int $code = 200, ?string $message = null): JsonResponse
    {
        $body = ['status' => true, 'data' => $data];

        if ($message !== null) {
            $body['message'] = $message;
        }

        return response()->json($body, $code);
    }

    private function fail(string $message, int $code, array $extra = []): JsonResponse
    {
        return response()->json(array_merge(['status' => false, 'message' => $message], $extra), $code);
    }

    /* ------------------------------------------------------------------ *
     * Onboarding reads
     * ------------------------------------------------------------------ */

    /** The caller's newest journey that is not deleted. Journeys not yet linked to an employee (employee_id NULL, a candidate still preboarding) are nobody's here. */
    private function myJourney(int $tenant, int $userId): ?object
    {
        return DB::table('talent_onboarding_journeys')
            ->where('sub_institute_id', $tenant)
            ->where('employee_id', $userId)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * One task, only if it sits on a journey of the caller's AND the caller owns it. The single door completeTask() goes through.
     */
    private function myOwnTask(int $tenant, int $userId, int $taskId): ?object
    {
        return DB::table('talent_onboarding_tasks as t')
            ->join('talent_onboarding_journeys as j', 'j.id', '=', 't.journey_id')
            ->where('t.id', $taskId)
            ->where('t.sub_institute_id', $tenant)
            ->where('t.owner_id', $userId)
            ->whereNull('t.deleted_at')
            ->where('j.sub_institute_id', $tenant)
            ->where('j.employee_id', $userId)
            ->whereNull('j.deleted_at')
            ->first(['t.*']);
    }

    /** @return array{total:int, completed:int, pct:int} counted from the tasks, the way the HR screens count it (taskProgressFor). */
    private function journeyProgress(int $tenant, int $journeyId): array
    {
        return $this->taskProgressFor($tenant, [$journeyId])[$journeyId] ?? ['total' => 0, 'completed' => 0, 'pct' => 0];
    }

    /** @param array<int, array<string, mixed>> $directory */
    private function presentTask(object $task, int $userId, array $directory): array
    {
        $mine = $task->owner_id !== null && (int) $task->owner_id === $userId;
        $done = $task->status === 'completed';
        $due = $this->day($task->due_date);

        return [
            'id'           => (int) $task->id,
            'title'        => $task->title,
            'workstream'   => $this->onbCategoryLabel($task->category),
            'due_date'     => $due,
            'status'       => $task->status,
            'status_label' => $this->onbStatusLabel($task->status),
            'is_overdue'   => !$done && $due !== null && $due < now()->toDateString(),
            'mine'         => $mine,
            'can_complete' => $mine && !$done,
            // Who is doing it, in words: the person's name, else the team the checklist names ("IT", "HR").
            'owner'        => $task->owner_id ? ($directory[(int) $task->owner_id]['name'] ?? $task->owner_label) : $task->owner_label,
        ];
    }

    /** @param array<int, array<string, mixed>> $directory @return array{id:int, name:string}|null */
    private function personRef(array $directory, $userId): ?array
    {
        $person = $userId ? ($directory[(int) $userId] ?? null) : null;

        return $person ? ['id' => (int) $person['id'], 'name' => $person['name']] : null;
    }

    /** The journey timeline has three states; the table also holds 'skipped' (filtered out before this). */
    private function stageStatus(?string $status): string
    {
        return match ($status) {
            'completed'                  => 'completed',
            'in_progress', 'in-progress' => 'in-progress',
            default                      => 'pending',
        };
    }

    private function departmentName(int $tenant, $departmentId): ?string
    {
        if (!$departmentId) {
            return null;
        }

        $name = DB::table('hrms_departments')->where('sub_institute_id', $tenant)->where('id', (int) $departmentId)->value('department');

        return $name !== null && $name !== '' ? (string) $name : null;
    }

    /** "2027-01-05" from whatever the driver hands back ('2027-01-05' on MariaDB, '2027-01-05 00:00:00' where a date was written through a cast). */
    private function day($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return substr((string) $value, 0, 10);
    }

    /* ------------------------------------------------------------------ *
     * Exit
     * ------------------------------------------------------------------ */

    /**
     * The caller's exit as their page should show it: the newest case that is not deleted and not withdrawn, while it is in flight and for CLOSED_EXIT_VISIBLE_DAYS after it
     * closed. A withdrawn resignation is not shown (the page goes back to "no exit", with the resign form).
     */
    private function myExitCase(int $tenant, int $userId): ?object
    {
        $case = DB::table('talent_offboarding_cases')
            ->where('sub_institute_id', $tenant)
            ->where('employee_id', $userId)
            ->whereNull('deleted_at')
            ->whereRaw('LOWER(status) NOT IN (?, ?)', [self::EXIT_STATUS_WITHDRAWN, 'withdrawn'])
            ->orderByDesc('id')
            ->first();

        if (!$case) {
            return null;
        }

        if (strtolower((string) $case->status) === 'closed' && $case->updated_at !== null
            && \Carbon\Carbon::parse($case->updated_at)->lt(now()->subDays(self::CLOSED_EXIT_VISIBLE_DAYS))) {
            return null;
        }

        return $case;
    }

    /** Is any exit of the caller still in flight? Both status vocabularies count (see EXIT_ENDED). */
    private function hasExitInFlight(int $tenant, int $userId): bool
    {
        return DB::table('talent_offboarding_cases')
            ->where('sub_institute_id', $tenant)
            ->where('employee_id', $userId)
            ->whereNull('deleted_at')
            ->whereRaw('LOWER(status) NOT IN (' . implode(',', array_fill(0, count(self::EXIT_ENDED), '?')) . ')', self::EXIT_ENDED)
            ->exists();
    }

    private function presentExit(object $case): array
    {
        return [
            'id'                  => (int) $case->id,
            'status'              => $case->status,
            'status_label'        => $this->exitStatusLabel($case->status),
            'exit_type'           => $case->exit_type,
            'exit_type_label'     => $this->exitTypeLabel($case->exit_type),
            'notice_date'         => $this->day($case->notice_date),
            'last_working_day'    => $this->day($case->last_working_day),
            'exit_reason'         => $case->exit_reason,
            // Only the person's own, still-unprocessed resignation. Once HR moves it on (or HR opened the case) the employee asks HR instead.
            'can_withdraw'        => $case->exit_type === self::EXIT_TYPE_RESIGNATION && $case->status === self::EXIT_STATUS_INITIATED,
            'exit_interview_done' => (bool) $case->exit_interview_done,
            'clearances'          => $this->clearanceSummary($case->clearance_tasks),
        ];
    }

    /**
     * One row per department, from the checklist HR works on (the JSON `clearance_tasks` column: the `talent_offboarding_clearances` table is empty everywhere and nothing writes
     * it). A department is 'Cleared' when every item that applies to it is cleared, 'N/A' when none applies, else 'Pending'; `cleared` / `total` count the items that apply.
     * An empty column reads as HR's own starting list (OffboardingController does the same), so the employee sees what HR sees.
     *
     * @return list<array{department:string, status:string, cleared:int, total:int}>
     */
    private function clearanceSummary(?string $json): array
    {
        $tasks = ($json === null || trim($json) === '')
            ? OffboardingCaseFactory::DEFAULT_CLEARANCE_TASKS
            : json_decode($json, true);

        if (!is_array($tasks)) {
            return [];
        }

        $byDepartment = [];

        foreach ($tasks as $task) {
            if (!is_array($task)) {
                continue;
            }

            $department = trim((string) ($task['department'] ?? '')) ?: 'Other';
            $status = strtolower(trim((string) ($task['status'] ?? 'pending')));

            $byDepartment[$department] ??= ['total' => 0, 'cleared' => 0];

            if ($status === 'n/a') {
                continue;
            }

            $byDepartment[$department]['total']++;

            if ($status === 'cleared') {
                $byDepartment[$department]['cleared']++;
            }
        }

        $rows = [];

        foreach ($byDepartment as $department => $count) {
            $rows[] = [
                'department' => (string) $department,
                'status'     => $count['total'] === 0 ? 'N/A' : ($count['cleared'] === $count['total'] ? 'Cleared' : 'Pending'),
                'cleared'    => $count['cleared'],
                'total'      => $count['total'],
            ];
        }

        return $rows;
    }

    /**
     * The table holds two vocabularies for a case's status: the model's ('initiated', 'notice-period', ...) and the HR centre's ('Notice Period', ...). Both read the same here, in
     * plain words, so the screen never has to know which one a row was written in.
     */
    private function exitStatusLabel(?string $status): string
    {
        $key = strtolower(str_replace([' ', '_'], '-', trim((string) $status)));

        return match ($key) {
            'initiated', 'resignation-submitted' => 'Resignation submitted',
            'notice-period'                      => 'Notice period',
            'clearance'                          => 'Clearance',
            'exit-interview'                     => 'Exit interview',
            'awaiting-fnf', 'awaiting-f&f'       => 'Awaiting final settlement',
            'closed'                             => 'Closed',
            'cancelled', 'withdrawn'             => 'Withdrawn',
            default                              => ucfirst(strtolower(str_replace('-', ' ', $key))),
        };
    }

    private function exitTypeLabel(?string $type): ?string
    {
        return match ($type) {
            null, ''          => null,
            'resignation'     => 'Resignation',
            'voluntary'       => 'Voluntary exit',
            'involuntary'     => 'Exit started by the company',
            'end-of-contract' => 'End of contract',
            default           => ucfirst(str_replace('-', ' ', $type)),
        };
    }

    /** The name of the person's work centre, or null (none set, or this database has no centres yet). Mirrors OffboardingController::workCentreName. */
    private function workCentreName(object $person, int $tenant): ?string
    {
        if (empty($person->location_id) || !OrgLocations::ready()) {
            return null;
        }

        $name = DB::table('org_locations')->where('id', (int) $person->location_id)->where('sub_institute_id', $tenant)->value('name');

        return $name !== null && $name !== '' ? (string) $name : null;
    }

    private function nameOf(object $person): string
    {
        $name = trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? ''));

        return $name !== '' ? $name : (($person->user_name ?? '') !== '' ? (string) $person->user_name : 'Employee');
    }

    /**
     * How many interviews the person is on that are still to come: the same rows "My interviews" lists as upcoming (InterviewBrief), so the two cannot disagree. A host without the
     * interview tables, or any failure while counting, is 0: this number is a courtesy on the summary and must never take the summary down.
     */
    private function upcomingInterviews(int $tenant, int $userId): int
    {
        try {
            return app(InterviewBrief::class)->upcomingCount($tenant, $userId);
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * How many interviews the person still owes a scorecard on (wave 2): the same definition as every other screen (InterviewFeedbackState: their row is active, the interview has ended and
     * no scorecard of theirs is submitted). A host that has not run the migrations, or any failure, is 0 for the same reason as above.
     */
    private function feedbackDueInterviews(int $tenant, int $userId): int
    {
        try {
            return \App\Services\Talent\InterviewFeedbackState::feedbackDueCount($tenant, $userId);
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** Open internal jobs of the organisation: the same count the Mobility overview shows (status 'Open', not deleted). */
    private function openInternalJobs(int $tenant): int
    {
        if (!Schema::hasTable('s_mobility_jobs')) {
            return 0;
        }

        return (int) DB::table('s_mobility_jobs')
            ->where('sub_institute_id', $tenant)
            ->where('status', 'Open')
            ->whereNull('deleted_at')
            ->count();
    }
}
