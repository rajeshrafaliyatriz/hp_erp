<?php

namespace App\Services\Competency;

use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Owns automatic gap-plan creation and outcome-driven progress.
 *
 * A plan is created/reused for one tenant, employee and competency. Course
 * completion can complete a training action, but only a valid verified rating
 * completes the target milestone and closes the plan. A plan tick is never an
 * evidence source.
 */
final class CapabilityPlanService
{
    private const PLAN_TABLE = 's_competency_development_plans';

    private const ACTION_TABLE = 's_competency_plan_actions';

    public function __construct(private readonly EventRecorder $events)
    {
    }

    /** @return array{plan_id:int,created:bool} */
    public function ensureGapPlan(
        int $tenant,
        int $userId,
        int $competencyId,
        string $competencyName,
        int $requiredLevel,
        ?float $startingLevel,
        int $courseId,
        ?int $actorId = null
    ): array {
        if ($tenant <= 0 || $userId <= 0 || $competencyId <= 0 || $courseId <= 0 || !$this->tablesExist()) {
            return ['plan_id' => 0, 'created' => false];
        }

        $created = false;
        $planId = 0;
        DB::transaction(function () use ($tenant, $userId, $competencyId, $competencyName, $requiredLevel, $startingLevel, $courseId, $actorId, &$created, &$planId): void {
            $plan = DB::table(self::PLAN_TABLE)
                ->where('sub_institute_id', $tenant)
                ->where('user_id', $userId)
                ->where('competency_id', $competencyId)
                ->whereNull('deleted_at')
                ->where('status', '!=', 'completed')
                ->orderByDesc('id')
                ->first();

            $planColumns = $this->columns(self::PLAN_TABLE);
            if ($plan) {
                $planId = (int) $plan->id;
                $changes = ['updated_at' => now()];
                if (in_array('target_level', $planColumns, true) && $plan->target_level === null && $requiredLevel > 0) {
                    $changes['target_level'] = $requiredLevel;
                }
                if (in_array('starting_level', $planColumns, true) && $plan->starting_level === null && $startingLevel !== null) {
                    $changes['starting_level'] = round($startingLevel, 2);
                }
                if ($changes !== ['updated_at' => $changes['updated_at']]) {
                    DB::table(self::PLAN_TABLE)->where('id', $planId)->update($changes);
                }
            } else {
                $row = [
                    'sub_institute_id' => $tenant,
                    'title' => 'Close the ' . ($competencyName !== '' ? $competencyName : 'capability') . ' gap',
                    'objective' => 'Reach the required level through verified evidence.',
                    'user_id' => $userId,
                    'competency_id' => $competencyId,
                    'status' => 'active',
                    'progress' => 0,
                    'approval_status' => 'approved',
                    'created_by' => $actorId,
                    'updated_by' => $actorId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                if (in_array('starting_level', $planColumns, true)) {
                    $row['starting_level'] = $startingLevel === null ? null : round($startingLevel, 2);
                }
                if (in_array('target_level', $planColumns, true)) {
                    $row['target_level'] = $requiredLevel > 0 ? $requiredLevel : null;
                }
                if (in_array('source', $planColumns, true)) {
                    $row['source'] = 'gap';
                }
                if (in_array('auto_managed', $planColumns, true)) {
                    $row['auto_managed'] = 1;
                }
                $row = array_intersect_key($row, array_flip($planColumns));
                $planId = (int) DB::table(self::PLAN_TABLE)->insertGetId($row);
                $created = true;
            }

            $this->ensureTrainingAction($tenant, $planId, $userId, $competencyId, $courseId, $actorId);
            $this->ensureMilestoneAction($tenant, $planId, $userId, $competencyId, $requiredLevel, $actorId);
        });

        // A legacy assignment may already exist for this user/course while
        // still pointing at a completed or unrelated plan. Reconcile that
        // existing open assignment with the current automatic gap plan so the
        // assignment list, My Learning and My Capability all name the same
        // outcome. This is deliberately scoped to the exact tenant/user/course
        // and never moves a completed assignment or one belonging to another
        // active competency.
        $this->reconcileOpenAssignment($tenant, $userId, $courseId, $competencyId, $planId);

        if ($created && $planId > 0) {
            $this->emit('development_plan.created', $tenant, $planId, $userId, ['plan_id' => $planId, 'user_id' => $userId, 'competency_id' => $competencyId, 'source' => 'gap']);
        }

        return ['plan_id' => $planId, 'created' => $created];
    }

    public function syncForCourse(int $tenant, int $userId, int $courseId): void
    {
        if ($tenant <= 0 || $userId <= 0 || $courseId <= 0 || !$this->tablesExist()) {
            return;
        }
        $actionColumns = $this->columns(self::ACTION_TABLE);
        $query = DB::table(self::ACTION_TABLE . ' as a')
            ->join(self::PLAN_TABLE . ' as p', 'p.id', '=', 'a.plan_id')
            ->where('p.sub_institute_id', $tenant)
            ->where('p.user_id', $userId)
            ->whereNull('p.deleted_at')
            ->whereNull('a.deleted_at')
            ->where('a.action_type', 'training');
        if (in_array('course_id', $actionColumns, true)) {
            $query->where('a.course_id', $courseId);
        } else {
            $query->where('a.title', 'like', 'Complete course #' . $courseId . '%');
        }
        foreach ($query->get(['a.id', 'a.plan_id']) as $action) {
            if ($this->courseOutcomeIsComplete($tenant, $userId, $courseId)) {
                $this->completeAction((int) $action->id, $tenant);
            }
            $this->syncPlan((int) $action->plan_id, $tenant, $userId, 'course.completed');
        }
    }

    public function syncForTask(int $tenant, int $taskId): void
    {
        if ($tenant <= 0 || $taskId <= 0 || !$this->tablesExist()) {
            return;
        }
        $columns = $this->columns('task');
        if ($columns === []) {
            return;
        }
        $task = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->first(['task_allocated_to']);
        if (!$task || (int) $task->task_allocated_to <= 0) {
            return;
        }
        $actions = DB::table(self::ACTION_TABLE . ' as a')->join(self::PLAN_TABLE . ' as p', 'p.id', '=', 'a.plan_id')
            ->where('p.sub_institute_id', $tenant)->where('p.user_id', (int) $task->task_allocated_to)
            ->whereNull('p.deleted_at')->whereNull('a.deleted_at')->where('a.task_id', $taskId)->get(['a.id', 'a.plan_id']);
        foreach ($actions as $action) {
            $verified = DB::table('competency_evidence')->where('sub_institute_id', $tenant)->where('user_id', (int) $task->task_allocated_to)->where('source_type', 'task')->where('source_id', $taskId)->where('verification', 'verified')->exists();
            if ($verified) {
                $this->completeAction((int) $action->id, $tenant);
            }
            $this->syncPlan((int) $action->plan_id, $tenant, (int) $task->task_allocated_to, 'task.approved');
        }
    }

    public function syncForRating(int $tenant, int $userId, int $competencyId): void
    {
        if ($tenant <= 0 || $userId <= 0 || $competencyId <= 0 || !$this->tablesExist()) {
            return;
        }
        foreach (DB::table(self::PLAN_TABLE)->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('competency_id', $competencyId)->whereNull('deleted_at')->where('status', '!=', 'completed')->pluck('id') as $planId) {
            $this->syncPlan((int) $planId, $tenant, $userId, 'competency.rating_changed');
        }
    }

    public function assignmentPlanLinkAvailable(): bool
    {
        return in_array('development_plan_id', $this->columns('lms_assignments'), true);
    }

    private function syncPlan(int $planId, int $tenant, int $userId, string $reason): void
    {
        $plan = DB::table(self::PLAN_TABLE)->where('id', $planId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first();
        if (!$plan) {
            return;
        }
        $actions = DB::table(self::ACTION_TABLE)->where('plan_id', $planId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->orderBy('sequence')->get();
        if ($actions->isEmpty()) {
            return;
        }
        $level = null;
        if ($plan->competency_id) {
            try {
                $level = app(ProficiencyService::class)->rollUp($tenant, $userId, [(int) $plan->competency_id])[(int) $plan->competency_id]['level'] ?? null;
            } catch (\Throwable $e) {
                Log::warning('automatic capability plan could not read proficiency', ['plan_id' => $planId, 'error' => $e->getMessage()]);
            }
        }
        $target = property_exists($plan, 'target_level') && $plan->target_level !== null ? (int) $plan->target_level : null;
        $targetReached = $target !== null && $level !== null && $level >= $target;
        $completed = 0;
        foreach ($actions as $action) {
            $done = (string) $action->status === 'completed';
            if ((string) $action->action_type === 'milestone') {
                $milestoneTarget = property_exists($action, 'target_level') && $action->target_level !== null ? (int) $action->target_level : $target;
                $done = $milestoneTarget !== null && $level !== null && $level >= $milestoneTarget;
            }
            if ($done) {
                $completed++;
                if ((string) $action->status !== 'completed') {
                    $this->completeAction((int) $action->id, $tenant);
                }
            }
        }
        $progress = (int) round(($completed / max(1, $actions->count())) * 100);
        $close = $target === null ? $progress === 100 : $targetReached;
        $update = ['progress' => $progress, 'updated_at' => now()];
        if ($close) {
            $update['status'] = 'completed';
            $update['completed_at'] = now();
        } elseif ((string) $plan->status === 'completed') {
            $update['status'] = 'active';
            $update['completed_at'] = null;
        }
        DB::table(self::PLAN_TABLE)->where('id', $planId)->where('sub_institute_id', $tenant)->update($update);
        if ($close) {
            $this->emit('development_plan.completed', $tenant, $planId, $userId, ['plan_id' => $planId, 'progress' => $progress, 'reason' => $reason, 'verified_target_reached' => $target === null || $targetReached]);
        } else {
            $this->emit('development_plan.progressed', $tenant, $planId, $userId, ['plan_id' => $planId, 'progress' => $progress, 'reason' => $reason, 'awaiting_evidence' => $target !== null && !$targetReached]);
        }
    }

    private function ensureTrainingAction(int $tenant, int $planId, int $userId, int $competencyId, int $courseId, ?int $actorId): void
    {
        $columns = $this->columns(self::ACTION_TABLE);
        $query = DB::table(self::ACTION_TABLE)->where('sub_institute_id', $tenant)->where('plan_id', $planId)->where('action_type', 'training')->whereNull('deleted_at');
        if (in_array('course_id', $columns, true)) {
            $query->where('course_id', $courseId);
        } else {
            $query->where('title', 'Complete course #' . $courseId);
        }
        if ($query->exists()) {
            return;
        }
        $row = ['sub_institute_id' => $tenant, 'plan_id' => $planId, 'title' => 'Complete course #' . $courseId, 'description' => 'Complete the assigned course; this alone never raises proficiency.', 'action_type' => 'training', 'status' => 'pending', 'competency_id' => $competencyId, 'owner_id' => $userId, 'sequence' => 1, 'created_by' => $actorId, 'updated_by' => $actorId, 'created_at' => now(), 'updated_at' => now()];
        if (in_array('course_id', $columns, true)) $row['course_id'] = $courseId;
        if (in_array('auto_managed', $columns, true)) $row['auto_managed'] = 1;
        DB::table(self::ACTION_TABLE)->insert(array_intersect_key($row, array_flip($columns)));
    }

    private function ensureMilestoneAction(int $tenant, int $planId, int $userId, int $competencyId, int $requiredLevel, ?int $actorId): void
    {
        if ($requiredLevel <= 0 || DB::table(self::ACTION_TABLE)->where('sub_institute_id', $tenant)->where('plan_id', $planId)->where('action_type', 'milestone')->whereNull('deleted_at')->exists()) return;
        $columns = $this->columns(self::ACTION_TABLE);
        $row = ['sub_institute_id' => $tenant, 'plan_id' => $planId, 'title' => 'Reach level ' . $requiredLevel . ' (verified)', 'description' => 'This milestone completes only when the capability roll-up reaches the target from valid evidence.', 'action_type' => 'milestone', 'status' => 'pending', 'competency_id' => $competencyId, 'owner_id' => $userId, 'sequence' => 2, 'created_by' => $actorId, 'updated_by' => $actorId, 'created_at' => now(), 'updated_at' => now()];
        if (in_array('target_level', $columns, true)) $row['target_level'] = $requiredLevel;
        if (in_array('auto_managed', $columns, true)) $row['auto_managed'] = 1;
        DB::table(self::ACTION_TABLE)->insert(array_intersect_key($row, array_flip($columns)));
    }

    private function reconcileOpenAssignment(int $tenant, int $userId, int $courseId, int $competencyId, int $planId): void
    {
        if ($planId <= 0 || !$this->assignmentPlanLinkAvailable()) {
            return;
        }

        $columns = $this->columns('lms_assignments');
        if (!in_array('id', $columns, true) || !in_array('status', $columns, true)) {
            return;
        }

        $select = array_values(array_intersect([
            'id', 'status', 'source', 'competency_id', 'development_plan_id',
        ], $columns));
        $assignment = DB::table('lms_assignments')
            ->where('sub_institute_id', $tenant)
            ->where('user_id', $userId)
            ->where('course_id', $courseId)
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['Completed', 'completed'])
            ->orderByDesc('id')
            ->first($select);

        if (!$assignment) {
            return;
        }

        // An assignment explicitly tied to another competency is not ours to
        // take over. A null legacy competency is safe to fill because the
        // course map supplied this exact competency to the gap responder.
        $assignmentCompetency = property_exists($assignment, 'competency_id') && $assignment->competency_id !== null
            ? (int) $assignment->competency_id
            : null;
        if ($assignmentCompetency !== null && $assignmentCompetency !== $competencyId) {
            return;
        }

        $source = property_exists($assignment, 'source') ? (string) ($assignment->source ?? '') : '';
        if ($source !== '' && !in_array($source, ['competency', 'capability_gap'], true)) {
            return;
        }

        $currentPlanId = property_exists($assignment, 'development_plan_id') && $assignment->development_plan_id !== null
            ? (int) $assignment->development_plan_id
            : null;
        if ($currentPlanId === $planId && $assignmentCompetency === $competencyId) {
            return;
        }

        if ($currentPlanId !== null && $currentPlanId !== $planId) {
            $currentPlan = DB::table(self::PLAN_TABLE)
                ->where('id', $currentPlanId)
                ->where('sub_institute_id', $tenant)
                ->whereNull('deleted_at')
                ->first(['competency_id', 'status']);
            if ($currentPlan && (string) $currentPlan->status !== 'completed' && (int) $currentPlan->competency_id !== $competencyId) {
                return;
            }
        }

        $update = ['development_plan_id' => $planId, 'updated_at' => now()];
        if (in_array('competency_id', $columns, true)) {
            $update['competency_id'] = $competencyId;
        }
        DB::table('lms_assignments')->where('id', (int) $assignment->id)->where('sub_institute_id', $tenant)->update($update);
    }

    private function completeAction(int $actionId, int $tenant): void
    {
        $columns = $this->columns(self::ACTION_TABLE);
        $update = array_intersect_key(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()], array_flip($columns));
        DB::table(self::ACTION_TABLE)->where('id', $actionId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->update($update);
    }

    private function courseOutcomeIsComplete(int $tenant, int $userId, int $courseId): bool
    {
        $assignment = DB::table('lms_assignments')->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('course_id', $courseId)->whereNull('deleted_at')->whereIn('status', ['Completed', 'completed'])->exists();
        if (!$assignment) return false;
        if (!$this->tableExists('lms_quiz_attempt')) return true;
        return !DB::table('lms_quiz_attempt')->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('course_id', $courseId)->exists()
            || DB::table('lms_quiz_attempt')->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('course_id', $courseId)->where('passed', 1)->exists();
    }

    private function emit(string $type, int $tenant, int $planId, int $userId, array $payload): void
    {
        try { $this->events->record($type, $tenant, 'development_plan', $planId, null, $payload, null, $type . ':' . $tenant . ':' . $planId . ':' . ($payload['progress'] ?? 'created')); } catch (\Throwable $e) { Log::warning('automatic capability plan event failed', ['plan_id' => $planId, 'error' => $e->getMessage()]); }
    }

    private function tablesExist(): bool { return $this->tableExists(self::PLAN_TABLE) && $this->tableExists(self::ACTION_TABLE); }

    private function tableExists(string $table): bool { try { return DB::connection()->getDriverName() === 'sqlite' ? DB::getSchemaBuilder()->hasTable($table) : DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== []; } catch (\Throwable) { return false; } }

    /** @return list<string> */
    private function columns(string $table): array { try { if (!$this->tableExists($table)) return []; if (DB::connection()->getDriverName() === 'sqlite') return Schema::getColumnListing($table); return array_map(fn ($row) => (string) $row->COLUMN_NAME, DB::select('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])); } catch (\Throwable) { return []; } }
}
