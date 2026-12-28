<?php

namespace App\Services\Talent;

use App\Http\Controllers\Api\Onboarding\Concerns\ResolvesOnboardingContext;
use App\Services\TaskManagement\CrmMirror\TenantSyear;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskSla;
use App\Services\Tasks\TaskPublisher;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * WHO OWNS EACH ONBOARDING TASK, AND WHERE IT IS DONE (finish run of 24 Dec 2026, decision D1, track BE-7).
 *
 * Until now every onboarding task had `owner_id = NULL` ("HR completes every task") and only a text `owner_label` said whom to chase. Nobody held a task, so nobody saw it in My Tasks.
 * This service gives each task a person and puts the task where that person works:
 *
 *   1. THE OWNER, BY KIND OF WORK. The kind comes from the task's own `owner_label` (the team accountable for it) and, when there is none, its `category`:
 *        it       an IT task (laptop, e-mail account, system access, access card) -> the head of the organisation's IT department
 *                 (`hrms_departments.head_user_id` of a department whose name has the WORD "IT" or the words "Information Technology", any case: "Facilities" and "Quality" have the
 *                 letters but not the word)
 *        manager  a task for the new person's manager (the template's two "Manager" tasks: confirm the courses, review the induction learning) -> the employee's reporting manager
 *                 (`tbluser.reporting_manager_id`), else the journey's own manager (the hiring manager of the requisition, or the manager the offer named)
 *        hr       every other task (payroll, compliance, benefits and anything HR typed in) -> the HR person who started the journey (`created_by` of the journey); a journey the system
 *                 started (the hire's own event: the reactor passes no actor) has none, so the HR person who made the offer (`talent_offers.created_by`) takes the work (lead's
 *                 decision of 24 Dec 2026: the offer's maker is the person who owns the hire, and without this the 9 HR tasks of every hire would stay unowned)
 *      A person counts only when they are an ACTIVE member of THIS organisation (`tbluser.status = 1`, not deleted: the column is 1 / 0, never the word 'active'). No such person
 *      means the task stays unowned, exactly as before.
 *
 *   2. THE TASK IN TASK MANAGEMENT. Every task with an owner gets ONE `task` row for that owner (title with the new person's name, a lean description, the due date of the onboarding task
 *      = joining date + the task's offset, assignee = the owner). While linked tasks are on it goes through `LinkedTaskService::ensure` (source type `onboarding_task`, source id = the
 *      onboarding task's id); while they are off (they are off on dev and live) through `TaskPublisher`, the way the process engine does it. EITHER WAY the onboarding task keeps the
 *      task's id in its own `task_id` column: that column, not `task_links`, is what finds the pair again, so everything below works with the switch off. Asking twice never makes a
 *      second task: a task that has a `task_id` is left alone (the row is locked while the pair is made, and `ensure` has its own unique key).
 *
 *   3. COMPLETION GOES BOTH WAYS, and only a CHANGE is written, so the two sides never echo:
 *        onboarding -> Task Management  `syncTask()`, called by OnboardingTaskController after HR (or the person themself, through My Talent) completes or reopens, edits, re-assigns
 *                                       or deletes a task. It moves the linked task through `LinkedTaskService::moveTaskStatus` (the record decides: no approval chain, no competency
 *                                       evidence, and LinkedTaskService's own echo guard keeps it from coming straight back).
 *        Task Management -> onboarding  `onTaskStatusChanged()`, called by `LinkedTaskService::onTaskStatusChanged` (the hook TaskStatusWriter already calls after every real status
 *                                       change). Finishing the task in My Tasks finishes the onboarding task; reopening it reopens the onboarding task. No new event and no
 *                                       reconcile command were needed: the hook already existed.
 *      Only done / not done is carried. A task in progress, on hold or blocked on one side says nothing to the other.
 *
 *   4. NOTHING HERE CAN FAIL A JOURNEY OR A SAVE. Every public method catches everything and logs it. A task whose mirror cannot be made (no school year for the organisation, a fault in
 *      Task Management) stays unowned and unlinked, all or nothing, and the back-fill picks it up later. Until the `task_id` column exists on a host (migration
 *      2027_01_29_121000_add_task_id_to_talent_onboarding_tasks) the service does nothing at all.
 *
 * A TASK DELETED IN TASK MANAGEMENT IS NOT REVIVED. A person who deleted it has said they do not want it (the CRM mirror's rule too); the onboarding task keeps its owner and stays
 * open on the onboarding screens. Re-assigning the onboarding task to somebody else gives the new owner a fresh task.
 *
 * NOTHING IS SENT. No e-mail, SMS or notification: the `task` row is inserted directly, as LinkedTaskService and TaskPublisher do.
 *
 * BACK-FILL. `backfill()` is for the lead to call on purpose, one organisation at a time (`php artisan tinker`): it never runs by itself. Dry run first (`$apply = false`).
 */
class OnboardingTaskLinker
{
    use ResolvesOnboardingContext;

    public const SOURCE_TYPE = LinkedTaskService::ONBOARDING_TASK;

    public const KIND_IT = 'it';

    public const KIND_MANAGER = 'manager';

    public const KIND_HR = 'hr';

    /** `task.task_title` is varchar(191): 255 failed on strict dev and was cut silently on live. */
    private const MAX_TITLE = 191;

    /** What `linkOne` answers. */
    private const MIRRORED = 'mirrored';

    private const UNCHANGED = 'unchanged';

    private const UNOWNED = 'unowned';

    private const FAILED = 'failed';

    // ── the kind of a task, and the department of IT ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Who is accountable for a task: `it`, `manager` or `hr`. The label (the team the template names) decides; the category decides only for a task that has no label.
     * A label that names some other team (HR, Finance) is HR's, whatever the category says.
     */
    public static function kindOf(?string $ownerLabel, ?string $category): string
    {
        $label = trim((string) $ownerLabel);

        if ($label !== '') {
            if (self::isItName($label)) {
                return self::KIND_IT;
            }
            if (preg_match('/(?<![\p{L}\p{N}])manager(?![\p{L}\p{N}])/iu', $label) === 1) {
                return self::KIND_MANAGER;
            }

            return self::KIND_HR;
        }

        return strtolower(trim((string) $category)) === 'it' ? self::KIND_IT : self::KIND_HR;
    }

    /**
     * Does this name say "IT"? The WORD "IT" (or "I.T."), or the words "Information Technology", in any case, so "IT", "IT Department", "IT & Systems" and "information technology"
     * match and "Facilities", "Quality", "Visit desk" and "Digital" do not.
     */
    public static function isItName(?string $name): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])(it|i\.t\.|information\s+technology)(?![\p{L}\p{N}])/iu', (string) $name) === 1;
    }

    // ── a new journey ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Give every open task of a journey its owner and its Task Management task. Called by OnboardingJourneyFactory right after the journey has been committed. Never throws.
     *
     * @param  object  $journey  the journey row or model (id, sub_institute_id, employee_id, manager_id, created_by, candidate_name, journey_code, position, joining_date)
     * @return array{examined:int, mirrored:int, unchanged:int, unowned:int, failed:int}
     */
    public function linkJourney(object $journey, ?int $actorId = null): array
    {
        $out = $this->counters();

        try {
            if (! $this->schemaReady()) {
                return $out;
            }

            $tasks = DB::table('talent_onboarding_tasks')
                ->where('sub_institute_id', (int) $journey->sub_institute_id)
                ->where('journey_id', (int) $journey->id)
                ->whereNull('deleted_at')
                ->orderBy('sort_order')->orderBy('id')
                ->get();

            $memo = [];
            foreach ($tasks as $task) {
                $out['examined']++;
                $out[$this->linkOne($task, $journey, $memo, true)]++;
            }
        } catch (Throwable $e) {
            $this->failed($e, 'link_journey', (int) ($journey->id ?? 0));
            $out['failed']++;
        }

        return $out;
    }

    /**
     * BACK-FILL for journeys that already exist: every task that is not finished, of every journey of the organisation that is not finished or cancelled (or of one journey), gets
     * its owner by kind and its Task Management task. IDEMPOTENT: a task that already has its task is left alone, so a second run changes nothing; an owner HR typed is never replaced
     * (it is only mirrored); a finished task is never mirrored. Nothing runs by itself: the lead calls this, one organisation at a time, dry run first.
     *
     * @param  bool  $apply  false = say what WOULD be done and write nothing
     * @return array{journeys:int, applied:bool, examined:int, mirrored:int, unchanged:int, unowned:int, failed:int}
     */
    public function backfill(int $tenant, ?int $journeyId = null, bool $apply = true): array
    {
        $out = ['journeys' => 0, 'applied' => $apply] + $this->counters();

        try {
            if (! $this->schemaReady()) {
                return $out;
            }

            $journeys = DB::table('talent_onboarding_journeys')
                ->where('sub_institute_id', $tenant)
                ->whereNull('deleted_at')
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->when($journeyId !== null, fn ($q) => $q->where('id', $journeyId))
                ->orderBy('id')
                ->get();

            foreach ($journeys as $journey) {
                $out['journeys']++;
                $memo = [];
                $tasks = DB::table('talent_onboarding_tasks')
                    ->where('sub_institute_id', $tenant)
                    ->where('journey_id', $journey->id)
                    ->whereNull('deleted_at')
                    ->where('status', '!=', 'completed')
                    ->orderBy('sort_order')->orderBy('id')
                    ->get();

                foreach ($tasks as $task) {
                    $out['examined']++;
                    $out[$this->linkOne($task, $journey, $memo, $apply)]++;
                }
            }
        } catch (Throwable $e) {
            $this->failed($e, 'backfill', $tenant);
            $out['failed']++;
        }

        return $out;
    }

    // ── what HR (or the owner) did on the onboarding screens ─────────────────────────────────────────────────────────────────────────

    /**
     * Bring the Task Management side of ONE onboarding task in line with what it is now: called after a task is created, edited, completed, reopened, re-assigned or deleted.
     *
     *   deleted task, deleted journey, or no (valid) owner   -> the open task in Task Management is released (deleted), the link dropped; a finished one is left as a record
     *   an owner and no task yet (and the task is not done)  -> the task is made
     *   an owner and a task                                  -> its assignee, title, description and (when the onboarding task has a real date) due date follow; done / not done follows
     *
     * Never throws; `$actorId` is the person who pressed the button (null: the owner is used where Task Management needs a person).
     */
    public function syncTask(int $tenant, int $onboardingTaskId, ?int $actorId = null): void
    {
        try {
            if (! $this->schemaReady()) {
                return;
            }

            $task = DB::table('talent_onboarding_tasks')->where('sub_institute_id', $tenant)->where('id', $onboardingTaskId)->first();   // soft-deleted rows too
            if (! $task) {
                return;
            }

            $journey = DB::table('talent_onboarding_journeys')->where('sub_institute_id', $tenant)->where('id', (int) $task->journey_id)->first();
            $memo = [];
            $owner = ($task->owner_id && $this->isActiveMember($tenant, (int) $task->owner_id, $memo)) ? (int) $task->owner_id : null;

            if ($task->deleted_at !== null || $journey === null || $journey->deleted_at !== null || $owner === null) {
                $this->release($tenant, $task);

                return;
            }

            $this->converge($task, $journey, $owner, $actorId ?: $owner, $memo);
        } catch (Throwable $e) {
            $this->failed($e, 'sync_task', $onboardingTaskId);
        }
    }

    /** A journey was deleted: release the open task of every one of its tasks (a finished task stays as a record). Never throws. */
    public function releaseJourney(int $tenant, int $journeyId): void
    {
        try {
            if (! $this->schemaReady()) {
                return;
            }

            $tasks = DB::table('talent_onboarding_tasks')->where('sub_institute_id', $tenant)->where('journey_id', $journeyId)->whereNotNull('task_id')->get();
            foreach ($tasks as $task) {
                $this->release($tenant, $task);
            }
        } catch (Throwable $e) {
            $this->failed($e, 'release_journey', $journeyId);
        }
    }

    // ── what somebody did in Task Management ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The status hook: a Task Management task changed status (LinkedTaskService::onTaskStatusChanged calls this for every real change, with the linked-task switch on or off).
     *
     * If the task stands for an onboarding task, done / not done is carried across: finished -> the onboarding task is completed (with the time and the person), reopened -> it is
     * pending again. A change that says nothing new (the onboarding task already agrees, or the task only moved between open states) writes nothing, which is what keeps the two sides
     * from echoing. A host without the table or the `task_id` column has no onboarding tasks: nothing to do.
     */
    public function onTaskStatusChanged(int $tenant, int $taskId, string $newStatus, int $actorId): void
    {
        try {
            $row = DB::table('talent_onboarding_tasks')
                ->where('sub_institute_id', $tenant)
                ->where('task_id', $taskId)
                ->whereNull('deleted_at')
                ->first(['id', 'journey_id', 'title', 'status']);
        } catch (QueryException $e) {
            if (TaskSla::isMissingSchema($e)) {
                return;
            }

            throw $e;
        }

        if (! $row) {
            return;
        }

        $done = LinkedTaskService::bucket($newStatus) === 'done';
        if ($done === ($row->status === 'completed')) {
            return;
        }

        $status = $done ? 'completed' : 'pending';
        DB::table('talent_onboarding_tasks')->where('id', $row->id)->where('sub_institute_id', $tenant)->update([
            'status'       => $status,
            'completed_at' => $done ? now() : null,
            'updated_by'   => $actorId > 0 ? $actorId : null,
            'updated_at'   => now(),
        ]);

        $this->logOnboardingActivity(
            $tenant,
            $actorId > 0 ? $actorId : null,
            $done ? 'completed_task' : 'reopened_task',
            ($done ? 'completed' : 'reopened') . ' task ' . $row->title . ' in Task Management',
            'task',
            (int) $row->id,
            (string) $row->title,
            [['field' => 'status', 'label' => 'Status', 'old' => $row->status, 'new' => $status]],
            (int) $row->journey_id
        );
    }

    // ── one task ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Owner by kind (when the task has none) and the Task Management task, all or nothing. Answers `mirrored`, `unchanged` (it already had its task), `unowned` (no owner could be
     * found, or the organisation has no school year to put a task in) or `failed`.
     *
     * @param  array<string, mixed>  $memo  per-journey answers, so 15 tasks do not ask the same question 15 times
     */
    private function linkOne(object $task, object $journey, array &$memo, bool $apply): string
    {
        $tenant = (int) $task->sub_institute_id;

        if (! empty($task->task_id)) {
            return self::UNCHANGED;
        }

        $owner = ! empty($task->owner_id) ? (int) $task->owner_id : null;

        if ($owner !== null) {
            // An owner HR typed is kept as it is, but a task is not put in the work list of somebody who cannot do it any more.
            if (! $this->isActiveMember($tenant, $owner, $memo)) {
                return self::UNOWNED;
            }
        } else {
            $owner = $this->ownerOfKind(self::kindOf($task->owner_label ?? null, $task->category ?? null), $journey, $tenant, $memo);
            if ($owner === null) {
                return self::UNOWNED;
            }
        }

        if (! $apply) {
            return self::MIRRORED;
        }

        try {
            return DB::transaction(function () use ($task, $journey, $owner, $tenant, &$memo) {
                // The row is locked while the pair is made, and re-read under the lock: two callers cannot both see "no task yet".
                $locked = DB::table('talent_onboarding_tasks')->where('id', $task->id)->where('sub_institute_id', $tenant)->lockForUpdate()->first();
                if (! $locked || ! empty($locked->task_id)) {
                    return self::UNCHANGED;
                }

                $taskId = $this->makeTask($task, $journey, $owner, $memo);
                if ($taskId === null) {
                    return self::UNOWNED;
                }

                DB::table('talent_onboarding_tasks')->where('id', $task->id)->where('sub_institute_id', $tenant)->update([
                    'owner_id'   => $owner,
                    'task_id'    => $taskId,
                    'updated_at' => now(),
                ]);

                return self::MIRRORED;
            });
        } catch (Throwable $e) {
            $this->failed($e, 'link_task', (int) $task->id);

            return self::FAILED;
        }
    }

    /**
     * An onboarding task that has an owner: make its task when it has none (and is not done), or bring the one it has in line. Runs inside syncTask's catch-all.
     *
     * @param  array<string, mixed>  $memo
     */
    private function converge(object $task, object $journey, int $owner, int $actor, array &$memo): void
    {
        $tenant = (int) $task->sub_institute_id;
        $done = $task->status === 'completed';

        if (empty($task->task_id)) {
            if ($done) {
                return;   // a finished task is a record, not work for anybody
            }

            DB::transaction(function () use ($task, $journey, $owner, $tenant, &$memo) {
                $locked = DB::table('talent_onboarding_tasks')->where('id', $task->id)->where('sub_institute_id', $tenant)->lockForUpdate()->first();
                if (! $locked || ! empty($locked->task_id)) {
                    return;
                }
                $taskId = $this->makeTask($task, $journey, $owner, $memo);
                if ($taskId !== null) {
                    DB::table('talent_onboarding_tasks')->where('id', $task->id)->where('sub_institute_id', $tenant)->update(['task_id' => $taskId, 'updated_at' => now()]);
                }
            });

            return;
        }

        $taskId = (int) $task->task_id;
        $row = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first(['id', 'status']);
        if (! $row) {
            return;   // deleted in Task Management: not revived (see the class note)
        }

        $this->ensureLink($tenant, $taskId, (int) $task->id, $actor);

        $service = app(LinkedTaskService::class);
        $reopen = ! $done && LinkedTaskService::bucket($row->status) === 'done';

        // A task that is being reopened is reopened FIRST: a finished task is never moved to another person, so the new owner could not be written onto it.
        if ($reopen) {
            $service->moveTaskStatus($taskId, 'PENDING', $tenant, $actor);
        }

        $fields = $this->fieldsFor($task, $journey);
        $service->syncFromSource($tenant, $taskId, $owner, $actor, array_intersect_key($fields, array_flip(['title', 'description', 'due_date', 'owns_due_date'])));

        if ($done && LinkedTaskService::bucket($row->status) !== 'done') {
            $service->moveTaskStatus($taskId, 'COMPLETED', $tenant, $actor);
        }
    }

    /**
     * Let go of a task's Task Management task: an OPEN task is deleted (it is work nobody has to do any more), a finished one is kept as the record of work that was done. The link is
     * dropped, and an onboarding task that is still alive forgets the id, so a later owner gets a fresh task.
     */
    private function release(int $tenant, object $task): void
    {
        if (empty($task->task_id)) {
            return;
        }

        $taskId = (int) $task->task_id;
        $row = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->first(['id', 'status', 'deleted_at']);
        $alive = $task->deleted_at === null;
        $deleteTask = $row !== null && $row->deleted_at === null && LinkedTaskService::bucket($row->status) !== 'done';

        if ($deleteTask) {
            DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->update(['deleted_at' => now(), 'updated_at' => now()]);
        }

        if ($deleteTask || $alive) {
            $this->dropLink($tenant, $taskId);
        }

        if ($alive) {
            DB::table('talent_onboarding_tasks')->where('id', $task->id)->where('sub_institute_id', $tenant)->update(['task_id' => null, 'updated_at' => now()]);
        }
    }

    // ── the Task Management task ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Make the task and return its id, or null when it cannot be made without guessing (the organisation has no school year: a task written with a wrong one never shows in anybody's
     * list). With linked tasks on, through `ensure` (which returns the task of this source if there already is one); off, through TaskPublisher. Throws on a fault: the caller's
     * transaction undoes everything.
     *
     * @param  array<string, mixed>  $memo
     */
    private function makeTask(object $task, object $journey, int $owner, array &$memo): ?int
    {
        $tenant = (int) $task->sub_institute_id;
        $syear = TenantSyear::for($tenant);
        if ($syear === null) {
            Log::notice('onboarding task not mirrored: the organisation has no academic year', ['tenant' => $tenant, 'onboarding_task_id' => (int) $task->id]);

            return null;
        }

        // Whoever started the journey gives the task; the owner does when that person is not an active member (or when the system started it).
        $starter = (int) ($journey->created_by ?? 0);
        $giver = ($starter > 0 && $this->isActiveMember($tenant, $starter, $memo)) ? $starter : $owner;
        $fields = $this->fieldsFor($task, $journey);

        if (LinkedTaskService::enabled()) {
            return (int) app(LinkedTaskService::class)->ensure($tenant, $syear, self::SOURCE_TYPE, (int) $task->id, $owner, $giver, $fields)['task_id'];
        }

        return app(TaskPublisher::class)->publish(
            title: $fields['title'],
            description: $fields['description'],
            dueDate: Carbon::parse($fields['due_date']),
            assigneeId: $owner,
            allocatedBy: $giver,
            subInstituteId: $tenant,
            syear: $syear,
            idempotencyKey: null,   // the locked `task_id` of the onboarding task is the idempotency record; a key would hand back a dead task's id after a release
            priority: 'Medium',
        );
    }

    /**
     * What the onboarding task gives its task. LEAN: the new person's name, the journey's code, the position, the joining date and the workstream: never an e-mail address, a
     * phone number, a bank detail or a note (the task is one click from the journey, where those live).
     *
     * @return array{title:string, description:string, due_date:string, priority:string, owns_due_date:bool}
     */
    private function fieldsFor(object $task, object $journey): array
    {
        $who = $this->personOf($journey);
        $title = trim((string) $task->title);
        $title = mb_substr($who !== '' ? $title . ' (' . $who . ')' : $title, 0, self::MAX_TITLE);

        $lines = [];
        $lines[] = 'Onboarding' . ($who !== '' ? ' of ' . $who : '') . (! empty($journey->journey_code) ? ' (' . $journey->journey_code . ')' : '') . '.';
        if (! empty($journey->position)) {
            $lines[] = 'Position: ' . $journey->position;
        }
        $joining = $this->dayOf($journey->joining_date ?? null);
        if ($joining !== null) {
            $lines[] = 'Joining date: ' . $joining;
        }
        if (! empty($task->category)) {
            $lines[] = 'Workstream: ' . $this->onbCategoryLabel((string) $task->category);
        }
        $text = trim((string) ($task->description ?? ''));
        if ($text !== '') {
            $lines[] = '';
            $lines[] = strip_tags($text);
        }

        $due = $this->dayOf($task->due_date ?? null);

        return [
            'title'         => $title,
            'description'   => implode("\n", $lines),
            // A task with no date of its own (a journey with no joining date yet) gets the platform's grace period, the same as every other linked task; the person may move it.
            'due_date'      => $due ?? now()->addDays(LinkedTaskService::graceDays(self::SOURCE_TYPE))->toDateString(),
            'priority'      => 'Medium',
            'owns_due_date' => $due !== null,
        ];
    }

    /** The new person's name for a title: the journey's candidate name, else the employee's own, else the journey's code. */
    private function personOf(object $journey): string
    {
        $name = trim((string) ($journey->candidate_name ?? ''));
        if ($name !== '') {
            return $name;
        }

        if (! empty($journey->employee_id)) {
            $user = $this->quietly(fn () => DB::table('tbluser')->where('id', (int) $journey->employee_id)->where('sub_institute_id', (int) $journey->sub_institute_id)->first(['first_name', 'last_name']));
            $name = trim(((string) ($user->first_name ?? '')) . ' ' . ((string) ($user->last_name ?? '')));
        }

        return $name !== '' ? $name : trim((string) ($journey->journey_code ?? ''));
    }

    /** With linked tasks on, the pair also has a `task_links` row (the chip on the task screens). Idempotent: an existing link, or a lost race, is left alone. */
    private function ensureLink(int $tenant, int $taskId, int $sourceId, int $actor): void
    {
        if (! LinkedTaskService::enabled()) {
            return;
        }

        $service = app(LinkedTaskService::class);
        if ($service->linkForTask($tenant, $taskId) !== null || $service->find($tenant, self::SOURCE_TYPE, $sourceId) !== null) {
            return;
        }

        try {
            DB::table('task_links')->insert([
                'sub_institute_id' => $tenant,
                'task_id'          => $taskId,
                'source_type'      => self::SOURCE_TYPE,
                'source_id'        => $sourceId,
                'created_by'       => $actor > 0 ? $actor : null,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
        } catch (QueryException) {
            // somebody linked it between our read and our insert: the unique key did its job
        }
    }

    private function dropLink(int $tenant, int $taskId): void
    {
        if (! LinkedTaskService::enabled()) {
            return;
        }

        DB::table('task_links')->where('sub_institute_id', $tenant)->where('task_id', $taskId)->where('source_type', self::SOURCE_TYPE)->delete();
    }

    // ── the people ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The person for a kind of work, or null. Asked once per kind and journey (the answer is kept in `$memo`).
     *
     * @param  array<string, mixed>  $memo
     */
    private function ownerOfKind(string $kind, object $journey, int $tenant, array &$memo): ?int
    {
        if (array_key_exists($kind, $memo['owners'] ?? [])) {
            return $memo['owners'][$kind];
        }

        $owner = match ($kind) {
            self::KIND_IT      => $this->headOfIt($tenant, $memo),
            self::KIND_MANAGER => $this->managerOf($journey, $tenant, $memo),
            default            => $this->starterOf($journey, $tenant, $memo),
        };

        return $memo['owners'][$kind] = $owner;
    }

    /**
     * The head of the organisation's IT department. Several departments can match the name ("IT", "IT Support"): the plain names ("IT", "Information Technology", "IT Department")
     * come first, then the lowest id; the first one whose head is an active member wins. A department that is deleted or switched off (status 0) does not count.
     *
     * @param  array<string, mixed>  $memo
     */
    private function headOfIt(int $tenant, array &$memo): ?int
    {
        $rows = $this->quietly(fn () => DB::table('hrms_departments')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['id', 'department', 'head_user_id', 'status']));

        if ($rows === null) {
            return null;
        }

        $matches = [];
        foreach ($rows as $department) {
            if (! self::isItName($department->department) || ($department->status !== null && (int) $department->status === 0)) {
                continue;
            }
            $plain = preg_match('/^\s*(it|i\.t\.|information\s+technology)(\s+(department|dept\.?|team))?\s*$/iu', (string) $department->department) === 1;
            $matches[] = [$plain ? 0 : 1, (int) $department->id, (int) $department->head_user_id];
        }
        usort($matches, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        foreach ($matches as [, , $head]) {
            if ($head > 0 && $this->isActiveMember($tenant, $head, $memo)) {
                return $head;
            }
        }

        return null;
    }

    /**
     * The new person's manager: the employee's reporting manager in the Employee Directory (the master), else the journey's own manager (the hiring manager of the requisition or the
     * manager the offer named). Each is checked: the first that is an active member of this organisation wins.
     *
     * @param  array<string, mixed>  $memo
     */
    private function managerOf(object $journey, int $tenant, array &$memo): ?int
    {
        $candidates = [];

        if (! empty($journey->employee_id)) {
            $candidates[] = (int) $this->quietly(fn () => DB::table('tbluser')->where('id', (int) $journey->employee_id)->where('sub_institute_id', $tenant)->value('reporting_manager_id'));
        }
        $candidates[] = (int) ($journey->manager_id ?? 0);

        foreach ($candidates as $id) {
            if ($id > 0 && $this->isActiveMember($tenant, $id, $memo)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The HR person who started the journey; a journey the system started has none, so the person who made the offer takes the work (see the class note).
     *
     * @param  array<string, mixed>  $memo
     */
    private function starterOf(object $journey, int $tenant, array &$memo): ?int
    {
        foreach ([(int) ($journey->created_by ?? 0), $this->offerMaker($journey, $tenant)] as $person) {
            if ($person > 0 && $this->isActiveMember($tenant, $person, $memo)) {
                return $person;
            }
        }

        return null;
    }

    /** Who made the offer behind the journey (`talent_offers.created_by`), 0 when there is no offer or the host cannot say. Tenant-scoped. */
    private function offerMaker(object $journey, int $tenant): int
    {
        $offerId = (int) ($journey->offer_id ?? 0);
        if ($offerId <= 0) {
            return 0;
        }

        return (int) $this->quietly(fn () => DB::table('talent_offers')->where('id', $offerId)->where('sub_institute_id', $tenant)->value('created_by'));
    }

    /**
     * An ACTIVE, not deleted person of THIS organisation. `tbluser.status` is 1 / 0 (never the word 'active': `= 'active'` silently returns the disabled people). A database that
     * cannot answer (a table or column that is not there) answers "no": nobody is given work on a guess.
     *
     * @param  array<string, mixed>  $memo
     */
    private function isActiveMember(int $tenant, int $userId, array &$memo): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $key = $tenant . ':' . $userId;
        if (! array_key_exists($key, $memo['members'] ?? [])) {
            $memo['members'][$key] = (bool) $this->quietly(fn () => DB::table('tbluser')
                ->where('id', $userId)->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->exists());
        }

        return $memo['members'][$key];
    }

    // ── small things ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The service works only where the column that joins the pair exists (the migration of this feature has been applied) and Task Management's table does. */
    private function schemaReady(): bool
    {
        return Schema::hasTable('talent_onboarding_tasks') && Schema::hasColumn('talent_onboarding_tasks', 'task_id') && Schema::hasTable('task');
    }

    /** A date (text, or a date object) as `Y-m-d`, or null when there is none or it is not a date. */
    private function dayOf(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : Carbon::parse((string) $value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Run a read; null when the database cannot answer it because a table or column is not there (a host whose Master Setup or Employee Directory tables are not as expected). Any
     * other fault is thrown: the caller's catch-all logs it.
     */
    private function quietly(callable $read): mixed
    {
        try {
            return $read();
        } catch (QueryException $e) {
            if (TaskSla::isMissingSchema($e)) {
                return null;
            }

            throw $e;
        }
    }

    /** @return array{examined:int, mirrored:int, unchanged:int, unowned:int, failed:int} */
    private function counters(): array
    {
        return ['examined' => 0, self::MIRRORED => 0, self::UNCHANGED => 0, self::UNOWNED => 0, self::FAILED => 0];
    }

    /** Logged, never thrown, and never a person's data: ids and the exception's own words. */
    private function failed(Throwable $e, string $what, int $id): void
    {
        Log::warning('onboarding task link failed', ['what' => $what, 'id' => $id, 'error' => get_class($e) . ': ' . $e->getMessage()]);
    }
}
