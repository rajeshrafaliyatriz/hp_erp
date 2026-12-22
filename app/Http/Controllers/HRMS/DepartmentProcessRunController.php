<?php

namespace App\Http\Controllers\HRMS;

use App\Domain\Process\Authority\Actor;
use App\Domain\Process\Authority\OldDoors;
use App\Domain\Process\Authority\ProcessScopeAuthority;
use App\Domain\Process\Engine\ProcessCaller;
use App\Domain\Process\Engine\ProcessRefusal;
use App\Domain\Process\Engine\ProcessRunEngine;
use App\Domain\Process\Library\PlainText;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The Department tab's door to a running process: launch a published department process as a run, read it, and act on its steps.
 *
 * The engine itself - which step starts next, who may finish it, the task each step raises and how the task and the step follow each other - is
 * App\Domain\Process\Engine\ProcessRunEngine, shared with the Process Builder API and the task screens. This class is what is left: who is calling (the token), is the body
 * valid, and the `{status, message, data}` answer this route has always given. A refusal from the engine keeps the HTTP status and the sentence it has always had.
 *
 * A run always executes the PUBLISHED snapshot it started from (department_process_versions), never the live department_process_steps/edges, which may already be mid-edit
 * for the next version. Every transition is recorded twice (the run's own timeline and the organisation-wide event store); see the engine for why the `process.*` event
 * types are not in EventCatalogue::SHIPPED.
 *
 * Only runs of a DEPARTMENT are reachable here (`department_id > 0`): a run of an organisation- or module-level process belongs to the Process Builder API, and a token that
 * can use this route must not be able to read or act on it by guessing its id.
 *
 * WHO MAY DO WHAT (finding PB-35). These routes used to ask for a token and an organisation and nothing else, so anybody signed in could cancel or skip any department's run. They now
 * answer to `ProcessScopeAuthority`, the class the Process Builder API asks, through `OldDoors` (which fits it to the identity these routes have). Starting stays open to every
 * member of the organisation for a process that anybody may start, but asks `startRefusal`; a run a person may not see is "Run not found", the answer a run of another organisation
 * has always had; cancelling is for the people who manage the run, skipping for whoever the step is, and a step that is somebody else's is completed in their place only with a
 * reason. A refusal keeps this controller's `{status, message}`, and a call that is allowed behaves exactly as it did.
 */
class DepartmentProcessRunController extends Controller
{
    use ResolvesApiIdentity;

    public function __construct(
        private readonly ProcessRunEngine $engine,
        private readonly ProcessScopeAuthority $authority,
        private readonly OldDoors $doors,
    ) {
    }

    /**
     * Runs for a process (or a whole department), newest first.
     */
    public function index(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        $processId = (int) $request->query('process_id');
        $departmentId = (int) $request->query('department_id');

        if ($processId <= 0 && $departmentId <= 0) {
            return response()->json(['status' => 0, 'message' => 'process_id or department_id is required'], 422);
        }

        $query = DB::table('department_process_runs as r')
            ->leftJoin('department_processes as p', 'p.id', '=', 'r.process_id')
            ->where('r.sub_institute_id', $tenantId)
            ->where('r.department_id', '>', 0)
            ->select(['r.*', 'p.name as process_name']);

        if ($processId > 0) {
            $query->where('r.process_id', $processId);
        }
        if ($departmentId > 0) {
            $query->where('r.department_id', $departmentId);
        }
        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('r.status', $status);
        }

        // Only the runs the caller may see (the same rule as opening one), so the limit below counts those and not the organisation's.
        $this->doors->visibleRuns($query, OldDoors::actor($identity));

        return response()->json([
            'status' => 1,
            'data'   => $query->orderByDesc('r.id')->limit(200)->get(),
        ]);
    }

    /**
     * One run with its steps and recent activity - what the live monitor view loads.
     */
    public function show(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        $run = $this->findRun($id, OldDoors::actor($identity));
        if (!$run) {
            return response()->json(['status' => 0, 'message' => 'Run not found'], 404);
        }

        $steps = DB::table('department_process_run_steps as rs')
            ->leftJoin('tbluser as u', 'u.id', '=', 'rs.assignee_user_id')
            ->where('rs.run_id', $run->id)
            ->select([
                'rs.*',
                DB::raw("COALESCE(NULLIF(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), ''), u.user_name) as assignee_name"),
            ])
            ->orderBy('rs.id')
            ->get();

        $events = DB::table('department_process_run_events as e')
            ->leftJoin('tbluser as u', 'u.id', '=', 'e.actor_user_id')
            ->where('e.run_id', $run->id)
            ->select(['e.*', 'u.user_name as actor_name'])
            ->orderByDesc('e.id')
            ->limit(100)
            ->get();

        // The run_steps rows above are only the steps actually reached so
        // far. The monitor view draws the WHOLE process - pending steps
        // included - so it also gets the pinned published snapshot's full
        // step/edge list, the same definition the engine executes against.
        $version = DB::table('department_process_versions')
            ->where('process_id', $run->process_id)
            ->where('version_number', $run->process_version)
            ->first();
        $snapshot = $version ? (json_decode((string) $version->snapshot, true) ?: []) : [];

        $data = (array) $run;
        $data['steps'] = $steps;
        $data['events'] = $events;
        $data['definition'] = [
            'steps' => $snapshot['steps'] ?? [],
            'edges' => $snapshot['edges'] ?? [],
        ];

        return response()->json(['status' => 1, 'data' => $data]);
    }

    /**
     * Launch a run from a process's current PUBLISHED version.
     */
    public function start(Request $request, $processId)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        $actorId  = $identity['user_id'];

        $process = DB::table('department_processes')
            ->where('id', $processId)
            ->where('sub_institute_id', $tenantId)
            ->where('department_id', '>', 0)
            ->whereNull('deleted_at')
            ->first();

        if (!$process) {
            return response()->json(['status' => 0, 'message' => 'Process not found'], 404);
        }
        if ($process->status !== 'active' || (int) $process->current_version <= 0) {
            return response()->json(['status' => 0, 'message' => 'Publish the process before starting a run.'], 422);
        }
        // Starting stays open to every member of the organisation for a process anybody may start; one that only the people who build processes may start asks for them.
        if (($refusal = $this->authority->startRefusal(OldDoors::actor($identity), $process)) !== null) {
            return $this->forbidden($refusal);
        }

        $hasVersion = DB::table('department_process_versions')
            ->where('process_id', $process->id)
            ->where('version_number', $process->current_version)
            ->exists();

        if (!$hasVersion) {
            return response()->json(['status' => 0, 'message' => 'Published version could not be found.'], 500);
        }

        $validator = Validator::make($request->all(), [
            'subject_type' => 'nullable|string|max:60',
            'subject_id'   => 'nullable|integer',
            'name'         => 'nullable|string|max:191',
            'context'      => 'nullable|array',
            'start_key'    => 'nullable|string|max:100',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }

        try {
            $runId = $this->engine->start($process, new ProcessCaller($actorId, $tenantId), [
                'subject_type' => $request->input('subject_type'),
                'subject_id'   => $request->input('subject_id'),
                'name'         => $request->input('name'),
                'context'      => $request->input('context', []),
                'start_key'    => $request->input('start_key'),
            ]);
        } catch (ProcessRefusal $refusal) {
            return $this->refused($refusal);
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Process run started.',
            'data'    => $this->runPayload($runId, $tenantId),
        ], 201);
    }

    public function cancel(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        $actor = OldDoors::actor($identity);

        $run = $this->findRun($id, $actor);
        if (!$run) {
            return response()->json(['status' => 0, 'message' => 'Run not found'], 404);
        }
        // The person who started the run, and the people who may act in a step's place (an administrator, the head of the department, a holder of Edit).
        if (!$this->authority->managesRun($actor, $run)) {
            return $this->forbidden('You are not allowed to cancel this run.');
        }

        try {
            $this->engine->cancelRun($tenantId, (int) $run->id, $this->doors->caller($actor, $run));
        } catch (ProcessRefusal $refusal) {
            return $this->refused($refusal);
        }

        return response()->json(['status' => 1, 'message' => 'Run cancelled.', 'data' => $this->runPayload($run->id, $tenantId)]);
    }

    /**
     * Take an unassigned step. The only gate: a role-targeted step may only
     * be claimed by someone who actually holds that role (RoleKey::forUserId()
     * - never a raw role_key column read, per the resolver's own contract).
     * `ProcessScopeAuthority::claimRefusal` says so first, in the same words the
     * engine uses when it is asked directly.
     */
    public function claimStep(Request $request, $id, $nodeKey)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        $actor = OldDoors::actor($identity);

        $run = $this->findRun($id, $actor);
        if (!$run) {
            return response()->json(['status' => 0, 'message' => 'Run not found'], 404);
        }
        // A step nobody holds yet: the authority says who may take it. A step somebody already holds is the engine's to refuse, in the words this route has always used.
        $step = $this->doors->openStep($run, (string) $nodeKey);
        if ($step !== null && $step->assignee_user_id === null
            && ($refusal = $this->authority->claimRefusal($actor, $step, $this->doors->definitionOf($run, (string) $nodeKey))) !== null) {
            return $this->forbidden($refusal);
        }

        try {
            $this->engine->claimStep($tenantId, (int) $run->id, (string) $nodeKey, $this->doors->caller($actor, $run));
        } catch (ProcessRefusal $refusal) {
            return $this->refused($refusal);
        }

        return response()->json(['status' => 1, 'message' => 'Step claimed.', 'data' => $this->runPayload($run->id, $tenantId)]);
    }

    /**
     * Complete the current step and advance the run along the matching edge.
     *
     * Completing an unassigned step claims it for the caller in the same
     * action (subject to the same role check as claimStep()) rather than
     * forcing Claim then Complete as two separate clicks - the run's default
     * path should be the easy one.
     */
    public function completeStep(Request $request, $id, $nodeKey)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        $actor = OldDoors::actor($identity);

        $run = $this->findRun($id, $actor);
        if (!$run) {
            return response()->json(['status' => 0, 'message' => 'Run not found'], 404);
        }

        // Completing a step that is somebody else's is for the people who may act in their place (the caller says who they are), and the engine asks them WHY: without a reason it
        // refuses with "Say why you are completing this step for somebody else.", and with one it records the override. Everybody else is refused as they always were.
        $reason = PlainText::line(is_scalar($request->input('override_reason')) ? (string) $request->input('override_reason') : '', 500);

        try {
            $this->engine->completeStep(
                $tenantId, (int) $run->id, (string) $nodeKey, $this->doors->caller($actor, $run),
                $request->input('outcome') !== null ? (string) $request->input('outcome') : null,
                $request->input('notes') !== null ? (string) $request->input('notes') : null,
                $reason === '' ? null : $reason
            );
        } catch (ProcessRefusal $refusal) {
            return $this->refused($refusal);
        }

        return response()->json(['status' => 1, 'message' => 'Step completed.', 'data' => $this->runPayload($run->id, $tenantId)]);
    }

    /**
     * Skip a step the snapshot marked optional (is_required = false).
     * Decision/approval steps cannot be skipped - skipping which branch a
     * decision takes is not a meaningful action.
     */
    public function skipStep(Request $request, $id, $nodeKey)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        $actor = OldDoors::actor($identity);

        $run = $this->findRun($id, $actor);
        if (!$run) {
            return response()->json(['status' => 0, 'message' => 'Run not found'], 404);
        }
        // The step's own person, or somebody who may act in their place. (A run that is over or a step that is not waiting is the engine's to word, as it always was.)
        $step = $this->doors->openStep($run, (string) $nodeKey);
        if ($step !== null && $this->authority->completion($actor, $run, $step) === null) {
            return $this->forbidden('This step is not yours to skip.');
        }

        try {
            $this->engine->skipStep($tenantId, (int) $run->id, (string) $nodeKey, $this->doors->caller($actor, $run));
        } catch (ProcessRefusal $refusal) {
            return $this->refused($refusal);
        }

        return response()->json(['status' => 1, 'message' => 'Step skipped.', 'data' => $this->runPayload($run->id, $tenantId)]);
    }

    /**
     * System-initiated completion of a wait_delay step whose due_at has elapsed. Called only by process-runs:scan-due (never by an HTTP request), so it takes no Request and
     * checks no person: the passage of time is not somebody's action. Kept as the door it always was; the work is the engine's.
     */
    public function completeWaitStep(int $runId, string $nodeKey): bool
    {
        return $this->engine->completeWaitStep($runId, $nodeKey);
    }

    // ---------------------------------------------------------------------

    /** The answer this route has always given for something the engine refused: its sentence, and the status that kind of refusal has always had. */
    private function refused(ProcessRefusal $refusal)
    {
        return response()->json(
            ['status' => 0, 'message' => $refusal->getMessage()] + ($refusal->errors !== [] ? ['errors' => $refusal->errors] : []),
            $refusal->status
        );
    }

    private function runPayload(int $runId, int $tenantId): array
    {
        $run = DB::table('department_process_runs')->where('id', $runId)->first();
        $steps = DB::table('department_process_run_steps')->where('run_id', $runId)->orderBy('id')->get();
        $data = (array) $run;
        $data['steps'] = $steps;

        return $data;
    }

    /**
     * A run of a department, in the caller's organisation, that the caller may see. A run that belongs to no department (an organisation- or module-level process) is not reachable
     * from here, and neither is one the caller has no part in: what a person may not see is "not found", the answer another organisation's run gets, so the route does not say
     * which runs exist.
     */
    private function findRun($id, Actor $actor): ?object
    {
        $run = DB::table('department_process_runs')
            ->where('id', $id)
            ->where('sub_institute_id', $actor->tenantId)
            ->where('department_id', '>', 0)
            ->first();

        return $run !== null && $this->doors->canReach($actor, $run) ? $run : null;
    }

    private function forbidden(string $message)
    {
        return response()->json(['status' => 0, 'message' => $message], 403);
    }
}
