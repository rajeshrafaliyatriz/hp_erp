<?php

namespace App\Http\Controllers\Platform;

use App\Services\Platform\ProcedureParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Add Process — a written procedure, turned into tasks somebody can do.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * FROZEN (15 Dec 2026): THE WRITES MOVED TO THE PROCESS BUILDER
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Docs/platform-services/process-builder/CONTRACT.md. There is one process system now: the Department process model, with a place to belong to (organisation, module,
 * department), versions, runs and a task kept in step with Task Management. This table pair (`g2g_process`, `g2g_process_task`) is read-only: `php artisan
 * process:migrate-legacy` moves what is in it, and every row stays here untouched as the record of what was.
 *
 * `store`, `update`, `destroy` and `publish` therefore answer 422 and write nothing. They stay as routes so that a screen still holding the old address gets a sentence it can
 * show instead of a 404 (the routes are declared in routes/platform.php, which this change does not touch). `convert` stores nothing and so keeps working, and the reads
 * (`index`, `show`, `history`) answer exactly as before.
 *
 * What the writes used to do, and why, is in this file's history: `publish` raised every task at once behind two guards (a unique key on process and step, and an
 * idempotency key per task), and `destroy` deleted the record of what had been raised while leaving the tasks, which is where the orphaned tasks on live came from.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * THE PART THAT MAKES THIS WORTH HAVING IS `publish`
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Converting a procedure into structure is pleasant and, on its own, produces a
 * document. What changes anything is that the derived tasks become REAL ROWS in
 * task management, assigned to real people, appearing in their queues.
 *
 * LMS K-12 gets that half right — its publish creates genuine tasks with an
 * idempotency key — and the storage half wrong: the converted procedure goes to
 * `requirement_gathering` with `sub_institute_id` hardcoded to 0, so every school
 * overwrites the same rows, and publishing records nothing, so re-opening a
 * process cannot say whether its tasks exist.
 *
 * `g2g_process_task` is the table that fixes the second half. Because it records
 * what a publish created, a second publish raises only what is missing rather
 * than a duplicate set — and the screen can say "published, 4 tasks" instead of
 * offering the button again as though nothing had happened.
 */
class ProcessController extends PlatformController
{
    private const TABLE = 'g2g_process';
    private const TASKS = 'g2g_process_task';
    private const VERSIONS = 'g2g_process_version';

    /** The one spelling every completion check in this codebase already uses — see
     *  `ReportController`/`ProjectController`'s identical `UPPER(...) = 'COMPLETED'`. */
    private const COMPLETED_STATUS = 'COMPLETED';

    public function __construct(private readonly ProcedureParser $parser)
    {
    }

    /**
     * Read a procedure into structure WITHOUT storing anything.
     *
     * Separate from `store` on purpose: somebody pasting a procedure wants to see
     * what was understood before committing to it, and a convert that saved would
     * leave a trail of abandoned drafts from people who were only looking.
     */
    public function convert(Request $request): JsonResponse
    {
        try {
            $this->scope($request);

            $text = (string) $request->input('source_text', '');

            if (trim($text) === '') {
                return $this->failure('Paste the procedure first.', 422, [
                    'source_text' => ['Required.'],
                ]);
            }

            return $this->success('Converted.', [
                'spec' => $this->parser->parse($text, (string) $request->input('name', 'Untitled procedure')),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** This organisation's processes, newest first. */
    public function index(Request $request): JsonResponse
    {
        try {
            $scope = $this->scope($request);

            $rows = DB::table(self::TABLE)
                ->where('sub_institute_id', $scope->selectedInstituteId)
                ->orderByDesc('id')
                ->limit($this->limit($request, 50, 200))
                ->get();

            $published = DB::table(self::TASKS)
                ->where('sub_institute_id', $scope->selectedInstituteId)
                ->select('process_id', DB::raw('count(*) as total'))
                ->groupBy('process_id')
                ->pluck('total', 'process_id');

            $completed = $this->completedCounts($scope->selectedInstituteId);

            return $this->success('Processes.', [
                'rows' => $rows->map(fn ($row) => $this->present(
                    $row,
                    (int) ($published[$row->id] ?? 0),
                    (int) ($completed[$row->id] ?? 0)
                ))->all(),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * How many of each process's raised tasks are done, in ONE query rather than one
     * per row — the same reasoning as `EventBusReader::deliveryCountsFor()`.
     *
     * `g2g_process_task.task_id` is joined to the real `task` table and counted where
     * `UPPER(status) = 'COMPLETED'` — the exact predicate `ReportController` and
     * `ProjectController` already use for "is this task done", so this answers the
     * question the same way the rest of task management would.
     *
     * @return \Illuminate\Support\Collection<int, int> keyed by process_id
     */
    private function completedCounts(int $tenantId)
    {
        return DB::table(self::TASKS)
            ->join('task', 'task.id', '=', self::TASKS . '.task_id')
            ->where(self::TASKS . '.sub_institute_id', $tenantId)
            ->whereRaw("UPPER(COALESCE(task.status, '')) = ?", [self::COMPLETED_STATUS])
            ->select(self::TASKS . '.process_id', DB::raw('count(*) as total'))
            ->groupBy(self::TASKS . '.process_id')
            ->pluck('total', 'process_id');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $scope = $this->scope($request);
            $row = $this->own($scope->selectedInstituteId, $id);

            if ($row === null) {
                return $this->failure('That process no longer exists.', 404);
            }

            $tasks = DB::table(self::TASKS)
                ->where('process_id', $id)
                ->orderBy('id')
                ->get(['task_id', 'task_ref', 'title', 'assignee_id', 'created_at']);

            // Per-task completion, so the screen can show WHICH are done rather than
            // only how many — a count alone cannot answer "which one is stuck".
            $statuses = $tasks->isEmpty() ? collect() : DB::table('task')
                ->whereIn('id', $tasks->pluck('task_id')->all())
                ->pluck('status', 'id');

            $completedCount = $tasks->filter(
                fn ($task) => strtoupper((string) ($statuses[$task->task_id] ?? '')) === self::COMPLETED_STATUS
            )->count();

            return $this->success('Process.', [
                'process' => $this->present($row, $tasks->count(), $completedCount),
                // What the publish actually created, so the screen can link to the
                // tasks rather than claim they exist.
                'tasks' => $tasks->map(fn ($task) => [
                    'task_id' => (int) $task->task_id,
                    'task_ref' => $task->task_ref,
                    'title' => $task->title,
                    'assignee_id' => $task->assignee_id === null ? null : (int) $task->assignee_id,
                    'created_at' => $task->created_at,
                    'completed' => strtoupper((string) ($statuses[$task->task_id] ?? '')) === self::COMPLETED_STATUS,
                ])->all(),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Every prior version of this process, most recent edit first.
     *
     * Each row is the state that was OVERWRITTEN by that edit — see the migration's
     * note. There is deliberately no diff here the way `WorkflowController::history()`
     * computes one for chains: a procedure is prose, and a structural diff over
     * `spec.steps` would answer a narrower question than just re-reading the old text,
     * which this already returns in full.
     */
    public function history(Request $request, int $id): JsonResponse
    {
        try {
            $scope = $this->scope($request);

            $versions = DB::table(self::VERSIONS)
                ->where('process_id', $id)
                ->where('sub_institute_id', $scope->selectedInstituteId)
                ->orderByDesc('id')
                ->get();

            return $this->success('Process history.', [
                'versions' => $versions->map(fn ($row) => [
                    'id' => (int) $row->id,
                    'source_text' => $row->source_text,
                    'spec' => json_decode((string) $row->spec, true) ?: [],
                    'changed_by' => $row->changed_by,
                    'created_at' => $row->created_at,
                ])->all(),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /*
     * The four writes of the old Add process are closed: see the note at the top of the class. They answer one sentence and write nothing.
     */
    public function store(Request $request): JsonResponse
    {
        return $this->moved();
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->moved();
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        return $this->moved();
    }

    public function publish(Request $request, int $id): JsonResponse
    {
        return $this->moved();
    }

    private function moved(): JsonResponse
    {
        return $this->failure('Add process has moved to the Process builder.', 422);
    }

    private function own(int $tenantId, int $id): ?object
    {
        return DB::table(self::TABLE)
            ->where('sub_institute_id', $tenantId)
            ->where('id', $id)
            ->first();
    }

    /** @return array<string, mixed> */
    private function present(object $row, int $publishedCount, int $completedCount = 0): array
    {
        return [
            'id' => (int) $row->id,
            'name' => $row->name,
            'module' => $row->module,
            'status' => $row->status,
            'source_text' => $row->source_text,
            'spec' => json_decode((string) $row->spec, true) ?: [],
            // What it has actually raised. The number K-12 forgets.
            'published_tasks' => $publishedCount,
            // Of those, how many are done — the analytics gap Round 1 left. Null,
            // not a fraction, when nothing has been raised yet: "0 of 0" reads as a
            // stalled process, and this one has simply not been published.
            'completed_tasks' => $publishedCount > 0 ? $completedCount : null,
            'created_at' => $row->created_at,
            'created_by' => $row->created_by,
            'updated_at' => $row->updated_at,
            'updated_by' => $row->updated_by,
        ];
    }

}
