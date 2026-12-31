<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\ModuleAutomation\G2gRoleTaskDoer;
use App\Services\Ai\AiRequestScope;
use App\Services\Competency\EsoRunService;
use App\Services\Competency\EsoTaskAgent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * "Let the agent do this task", from the My Tasks drawer.
 *
 * Open to the person the task is assigned to, and to administrators. Nothing here changes the task: submitting the result
 * goes through the application's own My Tasks status update, with its own rules.
 */
class EsoTaskController extends AiController
{
    public function __construct(private readonly EsoTaskAgent $agent, private readonly EsoRunService $esos)
    {
    }

    public function show(Request $request, int $taskId)
    {
        return $this->onTask($request, $taskId, function (AiRequestScope $scope, object $task, ?array $eso) {
            $reason = EsoTaskAgent::refusal($eso, $eso['mode'] ?? null);

            return ['available' => $reason === null, 'reason' => $reason, 'mine' => (int) $task->task_allocated_to === $scope->userId,
                'run' => $this->agent->last($scope->selectedInstituteId, (int) $task->id)];
        });
    }

    public function run(Request $request, int $taskId)
    {
        return $this->onTask($request, $taskId, function (AiRequestScope $scope, object $task, ?array $eso) use ($request) {
            @set_time_limit(180);

            return ['run' => $this->esos->run(
                $eso ?? throw new InvalidArgumentException(EsoTaskAgent::refusal(null, null)),
                ['id' => (int) $task->id, 'title' => $task->task_title, 'description' => $task->task_description, 'acceptance' => $task->acceptance_criteria],
                $this->facts($scope, $task),
                (string) $request->input('note'),
                $scope->selectedInstituteId,
                $scope->userId,
            )];
        });
    }

    public function submitted(Request $request, int $taskId)
    {
        return $this->onTask($request, $taskId, function (AiRequestScope $scope, object $task) {
            // Only recorded once the application itself says the task is completed.
            if (strtoupper((string) $task->status) !== 'COMPLETED') {
                throw new InvalidArgumentException('The task is not completed yet.');
            }

            return ['run' => $this->agent->submitted($scope->selectedInstituteId, (int) $task->id, $scope->userId)];
        });
    }

    /**
     * What the agent may read: the assignee's own tasks, never other people's. An administrator running it also gets the
     * organisation data related to the task.
     *
     * @return array<string,mixed>
     */
    private function facts(AiRequestScope $scope, object $task): array
    {
        $mine = DB::table('task')->where('sub_institute_id', $scope->selectedInstituteId)->where('task_allocated_to', $task->task_allocated_to)->whereNull('deleted_at');
        $open = (clone $mine)->where(fn ($w) => $w->whereNull('status')->orWhere('status', '<>', 'COMPLETED'));

        $facts = [
            'today' => date('Y-m-d'),
            'assignee_task_counts_by_status' => (clone $mine)->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all(),
            'assignee_open_tasks_total' => (clone $open)->count(),
            'assignee_open_tasks_oldest_first' => $open->orderBy('task_date')->limit(50)->get(['task_title', 'status', 'task_date'])->map(fn ($r) => (array) $r)->all(),
        ];
        if ($scope->isAdmin) {
            $facts['organisation_data_related_to_the_task'] = (new G2gRoleTaskDoer())->dataFor($scope, $task->task_title . ' ' . $task->task_description);
        }

        return $facts;
    }

    private function onTask(Request $request, int $taskId, \Closure $work)
    {
        try {
            $scope = $this->scope($request);
            $sid = $scope->selectedInstituteId;
            $task = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $sid)->whereNull('deleted_at')
                ->first(['id', 'task_title', 'task_description', 'acceptance_criteria', 'status', 'jobrole_task_id', 'task_allocated_to']);
            if ($task === null || ((int) $task->task_allocated_to !== $scope->userId && ! $scope->isAdmin)) {
                return $this->failure('That task is not yours, or does not exist.', 404);
            }

            $eso = $task->jobrole_task_id ? $this->esos->forDuty($sid, (int) $task->jobrole_task_id) : null;

            return $this->success('Done.', $work($scope, $task, $eso));
        } catch (InvalidArgumentException | RuntimeException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }
}
