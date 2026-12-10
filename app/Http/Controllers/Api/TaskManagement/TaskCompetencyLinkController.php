<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\TaskManagement\Concerns\ResolvesTaskContext;
use App\Http\Controllers\Controller;
use App\Services\Competency\EvidenceSettings;
use App\Services\Competency\TaskCompetencyLinks;
use App\Services\Competency\TaskEvidenceRecorder;
use App\Support\SubjectAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * THE TASK FORM'S "WHAT THIS TASK SHOWS" - which competencies a task is evidence of (Track EV-C, 7 Dec 2026; docs: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md section 3.3 point 1).
 *
 *   GET  /task-management/workspace/{id}/competencies            the task's links, what its duty suggests, whether this person may edit, the organisation's rule in words
 *   PUT  /task-management/workspace/{id}/competencies            replace the set (several competencies, each with an optional level 1 to 4); post it, then read it back
 *   POST /task-management/workspace/{id}/competencies/from-duty  copy the duty's competencies (origin `duty`, no level); adds what is missing, never resurrects a removed link
 *
 * (The routes are the lead's: REQUESTS in the track HANDOFF.)
 *
 * WHO MAY DO WHAT, and why it is not the same as editing the task
 *   read   the person the task is assigned to, the one who assigned it, the one who created it, and the elevated task roles (SubjectAuthority::TASK_PRIVILEGED).
 *   write  the one who assigned it, the one who created it, and the elevated task roles - NEVER the assignee, because the link decides what counts as evidence of them: a person choosing
 *          what their own work proves would defeat the verification the approve route stands for. (A task somebody assigned to themselves is assigned BY them, so they may.)
 *
 * TENANCY: the organisation is the token's own (ResolvesTaskContext); a task of another organisation answers 404, never 403, so an id cannot be probed. The competency ids in a save are
 * checked against the organisation inside TaskCompetencyLinks. Who linked a row (`created_by`) is the caller from the token, never a body field.
 *
 * EVIDENCE FOLLOWS THE LINKS: after a save that changed anything the recorder (after commit, catching everything) withdraws the evidence of competencies taken off and records or verifies
 * the evidence of the ones now linked on a task that is already completed. A failure there never stops the save.
 */
class TaskCompetencyLinkController extends Controller
{
    use ResolvesTaskContext;

    public function __construct(private readonly TaskCompetencyLinks $links)
    {
    }

    public function index(Request $request, int $id)
    {
        $found = $this->open($request, $id, false);
        if (! is_array($found)) {
            return $found;
        }

        return $this->ok('Task competencies.', $this->payload($found['tenant'], $id, $found['can_edit']));
    }

    public function save(Request $request, int $id)
    {
        $found = $this->open($request, $id, true);
        if (! is_array($found)) {
            return $found;
        }

        if (! $request->has('competencies') || ! is_array($request->input('competencies'))) {
            return $this->fail('Send the whole list of competencies, which may be empty.', 422);
        }

        $result = $this->links->sync($found['tenant'], $id, array_values((array) $request->input('competencies')), $found['user']);
        if (! $result['ok']) {
            return $this->fail((string) (reset($result['errors']) ?: 'The competencies could not be saved.'), 422, $result['errors']);
        }

        if ($result['added'] !== [] || $result['updated'] !== [] || $result['removed'] !== []) {
            $this->followLinks($found['tenant'], $id, $result['removed']);
        }

        return $this->ok('Competencies saved.', $this->payload($found['tenant'], $id, true) + [
            'added' => $result['added'], 'updated' => $result['updated'], 'removed' => $result['removed'],
        ]);
    }

    public function fromDuty(Request $request, int $id)
    {
        $found = $this->open($request, $id, true);
        if (! is_array($found)) {
            return $found;
        }

        $result = $this->links->copyFromDuty($found['tenant'], $id, $found['user']);
        if ($result['added'] !== []) {
            $this->followLinks($found['tenant'], $id, []);
        }

        return $this->ok($result['added'] === [] ? 'The duty has nothing new to add.' : 'The duty\'s competencies were added.', $this->payload($found['tenant'], $id, true) + ['added' => $result['added']]);
    }

    /**
     * The caller and the task, or the response to send. $forWrite = the stricter rule.
     *
     * @return array{tenant:int, user:int, can_edit:bool}|\Illuminate\Http\JsonResponse
     */
    private function open(Request $request, int $id, bool $forWrite)
    {
        $context = $this->taskContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $tenant = (int) $context['sub_institute_id'];
        $user = (int) $context['user_id'];

        $task = DB::table('task')->where('id', $id)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first(['id', 'task_allocated', 'task_allocated_to', 'created_by']);
        if (! $task) {
            return $this->fail('Task not found.', 404);
        }

        $canEdit = (int) $task->task_allocated === $user
            || (int) $task->created_by === $user
            || SubjectAuthority::userSatisfies($user, SubjectAuthority::TASK_PRIVILEGED);
        $canRead = $canEdit || (int) $task->task_allocated_to === $user;

        if ($forWrite ? ! $canEdit : ! $canRead) {
            return $this->fail($forWrite ? 'Only the person who assigned this task, or a manager, can choose what it is evidence of.' : 'You cannot see the competencies of this task.', 403);
        }

        return ['tenant' => $tenant, 'user' => $user, 'can_edit' => $canEdit];
    }

    /** @return array<string, mixed> */
    private function payload(int $tenant, int $taskId, bool $canEdit): array
    {
        $rule = (new EvidenceSettings())->for($tenant);

        return [
            'task_id' => $taskId,
            'ready' => TaskCompetencyLinks::ready(),
            'can_edit' => $canEdit,
            'max_level' => TaskCompetencyLinks::MAX_LEVEL,
            'links' => $this->links->listFor($tenant, $taskId),
            'suggestions' => $this->links->suggestions($tenant, $taskId),
            // the picker's choices are for the people who can use it
            'available' => $canEdit ? $this->links->available($tenant, $taskId) : [],
            'rule' => [
                'task_moves_level' => (bool) $rule[EvidenceSettings::TASK_MOVES_LEVEL],
                'min_verified' => (int) $rule[EvidenceSettings::TASK_MIN_VERIFIED],
                'window_days' => (int) $rule[EvidenceSettings::TASK_WINDOW_DAYS],
            ],
        ];
    }

    /** @param list<int> $removed */
    private function followLinks(int $tenant, int $taskId, array $removed): void
    {
        try {
            app(TaskEvidenceRecorder::class)->afterLinksChanged($tenant, $taskId, $removed);
        } catch (\Throwable $e) {
            Log::warning('task evidence hook failed', ['task_id' => $taskId, 'error' => $e->getMessage()]);
        }
    }
}
