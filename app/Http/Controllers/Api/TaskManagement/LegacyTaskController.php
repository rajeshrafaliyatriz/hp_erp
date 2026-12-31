<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\TaskManagement\Concerns\ResolvesTaskContext;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\CalendarRecurrenceService;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskAuditService;
use App\Services\TaskManagement\TaskEditAccess;
use App\Services\TaskManagement\TaskOptionSetService;
use App\Services\TaskManagement\TaskSla;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * JSON CRUD over the legacy `task` table for the new frontend.
 *
 * "Legacy" refers to the table, not the API: the old frontend wrote tasks
 * through the session-authenticated web /task route with form posts; this is
 * the token-authenticated equivalent, writing the same columns so both
 * frontends see the same data.
 *
 * On create it also does the two side effects the old frontend fired from the
 * browser: notify the assignee, and (when configured) call the n8n
 * task-assigned webhook - server-side now, so they cannot be skipped by a
 * closed tab.
 */
class LegacyTaskController extends Controller
{
    use \App\Http\Controllers\Concerns\ResolvesTaskDuty;

    use ResolvesTaskContext;

    public function __construct(
        private readonly TaskAuditService $taskAudit,
        protected readonly TaskOptionSetService $optionSets,
        private readonly CalendarRecurrenceService $recurrence,
    ) {
    }

    public function store(Request $request)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), $this->rules());
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        // Master Setup > Task priorities and deadlines: when no due date was typed and the priority has working hours for the assignee, the due date (and its time, when none was typed)
        // comes from them. A typed value is never changed; with no hours (every organisation until it writes some) the payload is exactly what it was. `payload()` is shared with update,
        // so the default belongs here and not in it.
        $payload = $this->payload($request, $context);
        $payload = app(TaskSla::class)->applyDefault((int) $context['sub_institute_id'], $request->integer('assignee_id'), (string) $payload['task_type'], $payload);

        $id = DB::table('task')->insertGetId(
            $payload + [
                'sub_institute_id' => $context['sub_institute_id'],
                'SYEAR' => $context['syear'],
                'status' => 'PENDING',
                'created_by' => $context['user_id'],
                // THE CALLER'S OWN ID WINS; TEXT MATCHING IS THE FALLBACK.
                //
                // This used to resolve unconditionally from the title, on the
                // reasoning that "the assign screen sends task TITLES". It sends
                // the id now, and a title shared by several job roles cannot be
                // resolved from text at all — the shared catalogue means four
                // roles routinely carry the same sentence.
                'jobrole_task_id' => $this->duty($request, (int) $context['sub_institute_id']),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        $this->notifyAssignee($request, $context, $id);
        $this->fireWebhook($request, $context, $id);

        // EV-C (7 Dec 2026): the duty's competencies become the task's evidence links (origin 'duty', idempotent). Nothing here may ever stop a task from being created.
        try {
            app(\App\Services\Competency\TaskCompetencyLinks::class)->copyFromDuty((int) $context['sub_institute_id'], (int) $id, (int) $context['user_id']);
        } catch (\Throwable $e) {
            report($e);
        }

        return $this->ok('Task created successfully.', ['id' => (string) $id], 201);
    }

    public function update(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), $this->rules());
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $task = $this->find($context, $id);
        if (!$task) {
            return $this->fail('Task not found.', 404);
        }

        // `task.update` is an ability every employee holds: without this, any employee could rewrite any task of the organisation by id.
        // The rule is the one the Dashboard's save and the panel's `can.manage` already use.
        if (!TaskEditAccess::can((int) $context['user_id'], $task)) {
            return $this->fail('You can change a task only if it is yours, you gave it, or you created it.', 403);
        }

        // A task that comes from a support ticket or a CRM record takes its assignee from that record: refuse the change here, with the reason.
        $linked = app(LinkedTaskService::class);
        $linkedRefusal = $linked->assigneeChangeRefusal($context['sub_institute_id'], $id, $request->integer('assignee_id'));
        if ($linkedRefusal !== null) {
            return $this->fail($linkedRefusal, 422);
        }

        $payload = $this->payload($request, $context);

        // THE DUTY (S1, 30 Dec 2026, item B): written only when the caller SENDS the key, so a save of the Edit Task form (which never sends it: it is a full replace of the other fields) leaves the link as
        // it is. A number links the task to that duty, which must be a duty of THIS organisation; `null` removes the link. Either way one audit entry says who did it, in the same transaction.
        $dutyChange = null;
        if ($request->exists('jobrole_task_id')) {
            $given = $request->input('jobrole_task_id');
            $new = ($given === null || $given === '') ? null : (int) $given;
            if ($new !== null && ! DB::table('s_user_jobrole_task')->where('id', $new)->where('sub_institute_id', $context['sub_institute_id'])->whereNull('deleted_at')->exists()) {
                return $this->fail('That duty is not on your organisation\'s list.', 422);
            }
            $old = (int) ($task->jobrole_task_id ?? 0) ?: null;
            if ($new !== $old) {
                $payload['jobrole_task_id'] = $new;
                $dutyChange = [$old, $new];
            }
        }

        // An ongoing responsibility has no date: a date written here would put it on the calendar and make it overdue. Asked BEFORE the write.
        if (!empty($payload['task_date']) || !empty($payload['planned_start_date'])) {
            $dateRefusal = $linked->ongoingRefusal($context['sub_institute_id'], $id, 'date');
            if ($dateRefusal !== null) {
                return $this->fail($dateRefusal, 422);
            }
        }

        // What the record owns (title, description, priority, its real date) cannot be edited on the task: the next sweep would quietly undo it.
        $ownedRefusal = $linked->sourceOwnedRefusal($context['sub_institute_id'], $id, $payload);
        if ($ownedRefusal !== null) {
            return $this->fail($ownedRefusal, 422);
        }

        DB::transaction(function () use ($id, $payload, $context, $dutyChange): void {
            DB::table('task')->where('id', $id)->update(
                $payload + [
                    'updated_by' => $context['user_id'],
                    'updated_at' => now(),
                ]
            );

            if ($dutyChange !== null) {
                $words = fn (?int $dutyId): ?string => $dutyId === null ? null : (DB::table('s_user_jobrole_task')->where('id', $dutyId)->where('sub_institute_id', $context['sub_institute_id'])->value('task') ?: null);
                \App\Domain\Audit\Audit::event($dutyChange[1] === null ? \App\Services\TaskManagement\DutyLinks::TYPE_UNLINKED : \App\Services\TaskManagement\DutyLinks::TYPE_LINKED)
                    ->tenant((int) $context['sub_institute_id'])->actor((int) $context['user_id'])->subject('task', (int) $id)
                    ->change(['duty' => $words($dutyChange[0])], ['duty' => $words($dutyChange[1])])
                    ->with(array_filter(['duty_id' => $dutyChange[1] ?? $dutyChange[0], 'via' => 'edit task'], fn ($v) => $v !== null))
                    ->write();
            }
        });

        $this->taskAudit->taskChanged($id, 'legacy_updated', (array) $task, $context['user_id']);

        return $this->ok('Task updated successfully.', ['id' => (string) $id]);
    }

    /**
     * `scope` defaults to 'all' — identical to this route's original,
     * single-row behaviour for the overwhelming majority of tasks, which are
     * not part of any recurring series (CalendarRecurrenceService::
     * affectedEntryIds resolves a non-series task to just itself regardless
     * of scope). A caller that knows the task IS part of a series (the drawer
     * that prompts "this occurrence / this and following / all") can pass
     * 'this' or 'this_and_future' to delete only part of it.
     */
    public function destroy(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $scope = $request->input('scope', 'all');
        if (!in_array($scope, ['this', 'this_and_future', 'all'], true)) {
            return $this->fail('scope must be this, this_and_future, or all.', 422);
        }

        $task = $this->find($context, $id);
        if (!$task) {
            return $this->fail('Task not found.', 404);
        }

        // An ongoing responsibility ends when the owner changes, not when somebody deletes it (a deleted one would never come back for the owner).
        $deleteRefusal = app(LinkedTaskService::class)->ongoingRefusal($context['sub_institute_id'], $id, 'delete');
        if ($deleteRefusal !== null) {
            return $this->fail($deleteRefusal, 422);
        }

        $result = $this->recurrence->deleteScoped(
            'TASK', $id, $scope, (int) $context['sub_institute_id'], (string) $context['syear'], (int) $context['user_id']
        );
        if (!$result['ok']) {
            return $this->fail($result['reason'], 404);
        }

        $this->taskAudit->taskChanged($id, 'legacy_deleted', (array) $task, $context['user_id']);

        return $this->ok('Task deleted successfully.', ['deleted_count' => count($result['deleted_ids'])]);
    }

    /* ------------------------------------------------------------------ */

    protected function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:10000',
            // The due date may not precede the start. Only checked when a start
            // is sent: `after_or_equal` against an absent field fails rather
            // than passes, and callers that do not send one must keep working.
            'due_date' => request()->filled('planned_start_date')
                ? 'nullable|date|after_or_equal:planned_start_date'
                : 'nullable|date',
            'planned_start_date' => 'nullable|date',
            'time_start' => 'nullable|date_format:H:i',
            'time_end' => 'nullable|date_format:H:i|after:time_start',
            // System values plus the tenant's custom priorities, resolved
            // in payload(); unknowns fall back to Medium.
            'priority' => 'nullable|string|max:100',
            'assignee_id' => 'required|integer',
            'owner_id' => 'nullable|integer',
            'kra' => 'nullable|string|max:1000',
            'kpa' => 'nullable|string|max:1000',
            'required_skills' => 'nullable|string|max:2000',
            // The ids behind those names. Create writes both (taskController's
            // store sets skill_id alongside required_skills); update wrote only
            // the names, so a task edited here kept its skill TEXT and lost the
            // ids the capability chain resolves against.
            'skill_id' => 'nullable|string|max:2000',
            'observation_point' => 'nullable|string|max:2000',
            // Shape only. Ownership is checked in duty(), which has the tenant.
            'jobrole_task_id' => 'nullable|integer|min:1',
        ];
    }

    /**
     * Which job-role task this work item came from.
     *
     * The caller's own id is preferred, because the assign form knows which row
     * the user clicked and the server cannot rediscover it: job roles draw from
     * a shared catalogue, so the same title routinely belongs to four roles at
     * once and no text rule can choose between them.
     *
     * VERIFIED AGAINST THE CALLER'S TENANT before it is trusted. Without that,
     * a caller could file their task against another organisation's duty and
     * pull that organisation's procedure into their own task detail. An id that
     * is not theirs is discarded, not refused — the task is still real work.
     */
    private function duty(Request $request, int $tenantId): ?int
    {
        $claimed = (int) $request->input('jobrole_task_id', 0);

        if ($claimed > 0 && $tenantId > 0) {
            $ownsIt = DB::table('s_user_jobrole_task')
                ->where('id', $claimed)
                ->where('sub_institute_id', $tenantId)
                ->whereNull('deleted_at')
                ->exists();

            if ($ownsIt) {
                return $claimed;
            }

            Log::warning('Task create named a job-role task it does not own', [
                'tenant'          => $tenantId,
                'jobrole_task_id' => $claimed,
            ]);
        }

        // The assignee is passed so a title shared by several roles can still
        // resolve, by preferring the duty belonging to the role that person
        // actually holds. Same tie-break the repair pass used on existing rows.
        return $this->resolveTaskDuty(
            $tenantId,
            (string) $request->input('title'),
            $request->integer('assignee_id') ?: null
        );
    }

    protected function payload(Request $request, array $context): array
    {
        return [
            'task_title' => $request->input('title'),
            'task_description' => $request->input('description'),
            'task_date' => $request->input('due_date'),
            'planned_start_date' => $request->input('planned_start_date') ?: null,
            'time_start' => $request->input('time_start') ?: null,
            'time_end' => $request->input('time_end') ?: null,
            'task_type' => $this->optionSets->resolvePriority($context['sub_institute_id'], (string) $request->input('priority', 'Medium')) ?? 'Medium',
            'task_allocated_to' => $request->integer('assignee_id'),
            'task_allocated' => $request->input('owner_id') ? $request->integer('owner_id') : $context['user_id'],
            'kra' => $request->input('kra'),
            'kpa' => $request->input('kpa'),
            'required_skills' => $request->input('required_skills'),
            'skill_id' => $request->input('skill_id'),
            'observation_point' => $request->input('observation_point'),
        ];
    }

    protected function find(array $context, int $id): ?object
    {
        return DB::table('task')
            ->where('id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->first();
    }

    private function notifyAssignee(Request $request, array $context, int $taskId): void
    {
        NotificationController::notify(
            $context['sub_institute_id'],
            $request->integer('assignee_id'),
            'task_assigned',
            'New task: ' . $request->input('title'),
            $request->input('description'),
            $taskId
        );
    }

    /**
     * The old frontend posted the new assignment to an n8n webhook from the
     * browser. Server-side and config-driven now: no URL configured, no call,
     * and a webhook failure never fails the create.
     */
    private function fireWebhook(Request $request, array $context, int $taskId): void
    {
        $url = (string) config('services.n8n.task_webhook', '');
        if ($url === '') {
            return;
        }

        try {
            Http::timeout(5)->post($url, [
                'task_id' => $taskId,
                'title' => $request->input('title'),
                'assignee_id' => $request->integer('assignee_id'),
                'due_date' => $request->input('due_date'),
                'sub_institute_id' => $context['sub_institute_id'],
            ]);
        } catch (\Throwable $exception) {
            Log::warning('task.n8n_webhook_failed', ['task_id' => $taskId, 'error' => $exception->getMessage()]);
        }
    }
}
