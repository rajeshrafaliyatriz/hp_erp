<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\ModuleAutomation\G2gAutomationService;
use App\Domain\AI\ModuleAutomation\G2gAutomationStore;
use App\Domain\AI\ModuleAutomation\G2gChangeService;
use App\Domain\AI\ModuleAutomation\G2gEngine;
use App\Domain\AI\ModuleAutomation\G2gRequirementRouter;
use App\Domain\AI\ModuleAutomation\G2gModuleCatalogue;
use Illuminate\Http\Request;
use Throwable;

/**
 * Autonomous development for G2G, phase A: study a module before anything is built for it. Both calls only READ (routes,
 * controller source, table and column names); they create no agent, write no row and call no AI.
 */
class ModuleAutomationController extends AiController
{
    public function __construct(
        private readonly G2gModuleCatalogue $catalogue,
        private readonly G2gAutomationService $service,
        private readonly G2gAutomationStore $store,
        private readonly G2gChangeService $changes,
        private readonly G2gRequirementRouter $router,
        private readonly G2gEngine $engine,
    ) {
    }

    /** The institute's automations (any state), newest first, without the bulky blueprint internals. */
    public function index(Request $request)
    {
        return $this->guarded($request, fn ($scope) => ['Automations loaded.', ['automations' => array_map(
            static fn (array $a) => [
                'id' => $a['id'], 'module' => $a['module'], 'status' => $a['status'], 'instruction' => $a['blueprint']['instruction'] ?? '',
                'agents' => array_map(static fn ($x) => ['name' => $x['name'], 'role' => $x['role'], 'responsibility' => $x['responsibility']], (array) ($a['blueprint']['agents'] ?? [])),
                'validation' => $a['validation'], 'preview' => $a['preview'], 'notes' => $a['blueprint']['notes'] ?? [],
                'writable_tables' => array_values(array_map(static fn ($t) => ['name' => $t['name'], 'columns' => $t['columns']], array_filter((array) ($a['blueprint']['tables'] ?? []), static fn ($t) => ($t['access'] ?? '') === 'read_write' && ($t['tenant_column'] ?? null) !== null))),
                'changes' => array_map(static fn ($c) => array_diff_key($c, ['backup' => 1]) + ['backed_up_rows' => count($c['backup']['rows'] ?? [])], (array) ($a['changes'] ?? [])),
                'created_at' => $a['created_at'], 'history' => $a['history'] ?? [],
            ],
            $this->store->all($scope->selectedInstituteId)
        )]]);
    }

    /**
     * "Tell me what you need": the AI decides, from the module's real tables and real agents, whether to use an existing agent,
     * ask a question, or build a read-only proposal. Writes nothing in the module; a proposal is only a stored file.
     */
    public function ask(Request $request)
    {
        $v = $request->validate([
            'module' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_\-]+$/i'], 'requirement' => ['nullable', 'string', 'max:2000'],
            'answers' => ['nullable', 'array', 'max:6'], 'answers.*.question' => ['required', 'string', 'max:400'], 'answers.*.answer' => ['required', 'string', 'max:400'],
            'build_anyway' => ['nullable', 'boolean'],
        ]);

        return $this->guarded($request, fn ($scope) => ['Done.', $this->router->route($v['module'], (string) ($v['requirement'] ?? ''), $v['answers'] ?? [], $scope, (bool) ($v['build_anyway'] ?? false))]);
    }

    /**
     * The one front door: say what you need, for any module (or none: the engine finds the module). Returns a run report: steps,
     * agents used (existing / new), the model asked, and either the answer, a question, a permission request, or the exact reason.
     */
    public function engineRun(Request $request)
    {
        $v = $request->validate([
            'requirement' => ['required', 'string', 'min:3', 'max:2000'], 'module' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9_\-]*$/i'],
            'answers' => ['nullable', 'array', 'max:6'], 'answers.*.question' => ['required', 'string', 'max:400'], 'answers.*.answer' => ['required', 'string', 'max:400'],
            'build_anyway' => ['nullable', 'boolean'], 'use_agent' => ['nullable', 'string', 'max:120'], 'skip_choice' => ['nullable', 'boolean'],
        ]);

        return $this->guarded($request, fn ($scope) => ['Done.', $this->engine->run($v['requirement'], $v['module'] ?? null, $v['answers'] ?? [], $scope, (bool) ($v['build_anyway'] ?? false), $v['use_agent'] ?? null, (bool) ($v['skip_choice'] ?? false))]);
    }

    /**
     * The course autopilot of one module (`source`: competency by default, or skill): what it is set to, which of its records still
     * have no course, which requirements it is working on, and which courses it made.
     */
    public function autopilotStatus(Request $request)
    {
        return $this->guarded($request, fn ($scope) => ['Loaded.', $this->autopilot($request)->status($scope)]);
    }

    /** The modules course automation can read from, each with how many records, whether it is on, and its requirements. */
    public function courseSources(Request $request)
    {
        return $this->guarded($request, function ($scope) {
            $inst = $scope->selectedInstituteId;
            $out = [];
            foreach (\App\Services\Lms\Builder\CourseSources\CourseSources::all() as $key => $src) {
                $pilot = new \App\Services\Lms\Builder\G2gCompetencyAutopilot(null, null, $src);
                $s = $pilot->settings($inst);
                $out[] = ['source' => $key, 'label' => $src->label(), 'noun' => $src->noun(), 'note' => $src->describe(), 'records' => count($src->items($inst)),
                    'enabled' => (bool) $s['enabled'], 'requirements' => count((array) $s['jobs']), 'made' => count(array_filter((array) $s['attempts'], static fn ($a) => ($a['status'] ?? '') === 'created')),
                    // what was asked for and how far each request is, so "my automations" can be shown without opening each screen
                    'jobs' => (array) ($s['jobs'] === [] ? [] : $pilot->status($scope)['jobs'])];
            }

            return ['Loaded.', ['sources' => $out]];
        });
    }

    /**
     * Switch the autopilot on/off, set its size, add a requirement (`job`) or take one away (`remove_job`). Administrators only.
     * A requirement's filters must be real values of this organisation or the call is refused.
     */
    public function autopilotConfigure(Request $request)
    {
        $v = $request->validate([
            'enabled' => ['nullable', 'boolean'], 'retry_failed' => ['nullable', 'boolean'], 'department_id' => ['nullable', 'integer', 'min:0'], 'batch' => ['nullable', 'integer', 'min:1', 'max:3'],
            'modules' => ['nullable', 'integer', 'min:1', 'max:3'], 'lessons' => ['nullable', 'integer', 'min:1', 'max:3'], 'questions' => ['nullable', 'integer', 'min:0', 'max:5'],
            'language' => ['nullable', 'string', 'max:40'], 'source' => ['nullable', 'string', 'max:30'],
            'job' => ['nullable', 'array'], 'job.requirement' => ['nullable', 'string', 'max:600'], 'job.filters' => ['nullable', 'array', 'max:6'], 'job.filters.*' => ['nullable', 'string', 'max:191'],
            'job.language' => ['nullable', 'string', 'max:40'], 'remove_job' => ['nullable', 'string', 'max:20'],
        ]);

        return $this->guarded($request, fn ($scope) => ['Saved.', $this->autopilot($request)->configure($v, $scope)]);
    }

    /** One cycle now (administrators only), for the chosen module's records that were asked for. */
    public function autopilotRun(Request $request)
    {
        return $this->guarded($request, function ($scope) use ($request) {
            if (! \App\Services\Lms\Builder\G2gCompetencyAutopilot::mayManage($scope)) {
                throw new \InvalidArgumentException('Only an administrator can run the course autopilot.');
            }
            @set_time_limit(300);

            return ['Done.', $this->autopilot($request)->start($scope->selectedInstituteId, $scope)];
        });
    }

    /** The task to job role mapping agent: status, next suggestions, save the ticked links, undo, on/off. */
    public function taskMapping(Request $request, string $step = 'status')
    {
        $v = $request->validate([
            'task_ids' => [$step === 'apply' ? 'required' : 'nullable', 'array', 'max:200'], 'task_ids.*' => ['integer', 'min:1'],
            'on' => [$step === 'auto' ? 'required' : 'nullable', 'boolean'], 'include_old' => ['nullable', 'boolean'],
        ]);

        return $this->guarded($request, function ($scope) use ($step, $v) {
            if (! \App\Services\Lms\Builder\G2gCompetencyAutopilot::mayManage($scope)) {
                throw new \InvalidArgumentException('Only an administrator can use the task mapping agent.');
            }
            @set_time_limit(240);
            $mapper = app(\App\Domain\AI\ModuleAutomation\G2gTaskRoleMapper::class);

            return ['Done.', match ($step) {
                'suggest' => $mapper->suggest($scope),
                'activate' => $mapper->activate($scope),
                'apply' => $mapper->apply($v['task_ids'], $scope),
                'undo' => $mapper->undo($scope),
                'auto' => $mapper->setAuto((bool) $v['on'], $scope, (bool) ($v['include_old'] ?? true)),
                'old' => $mapper->linkOld($scope),
                default => $mapper->status($scope),
            }];
        });
    }

    /** The task check agent: status, a preview that writes nothing, and the one approval that switches it on. */
    public function taskReview(Request $request, string $step = 'status')
    {
        $v = $request->validate(['on' => [$step === 'auto' ? 'required' : 'nullable', 'boolean'], 'send_back' => ['nullable', 'boolean'],
            'include_old' => ['nullable', 'boolean'],
            'task_ids' => [$step === 'approve' ? 'required' : 'nullable', 'array', 'max:50'], 'task_ids.*' => ['integer', 'min:1']]);

        return $this->guarded($request, function ($scope) use ($step, $v) {
            if (! \App\Services\Lms\Builder\G2gCompetencyAutopilot::mayManage($scope)) {
                throw new \InvalidArgumentException('Only an administrator can use the task check agent.');
            }
            @set_time_limit(240);
            $reviewer = app(\App\Domain\AI\ModuleAutomation\G2gTaskReviewer::class);

            return ['Done.', match ($step) {
                'preview' => $reviewer->preview($scope),
                'activate' => $reviewer->activate($scope),
                'approve' => $reviewer->approveChecked($v['task_ids'], $scope),
                'auto' => $reviewer->setAuto((bool) $v['on'], (bool) ($v['send_back'] ?? false), $scope, (bool) ($v['include_old'] ?? true)),
                default => $reviewer->status($scope),
            }];
        });
    }

    /** "Run this every day": list, add (the person's approval), run now, on or off. */
    public function dailyAgents(Request $request, string $step = 'list')
    {
        $v = $request->validate([
            'requirement' => [$step === 'add' ? 'required' : 'nullable', 'string', 'max:1400'],
            'id' => [in_array($step, ['run', 'switch'], true) ? 'required' : 'nullable', 'integer', 'min:1'],
            'on' => [$step === 'switch' ? 'required' : 'nullable', 'boolean'],
        ]);

        return $this->guarded($request, function ($scope) use ($step, $v) {
            if (! \App\Services\Lms\Builder\G2gCompetencyAutopilot::mayManage($scope)) {
                throw new \InvalidArgumentException('Only an administrator can set up daily agents.');
            }
            @set_time_limit(240);
            $daily = app(\App\Domain\AI\ModuleAutomation\G2gDailyAgents::class);
            if ($step === 'run') {
                $daily->runDue($scope->selectedInstituteId, (int) $v['id']);
            }

            return ['Done.', match ($step) {
                'add' => $daily->add($scope, $v['requirement']),
                'switch' => $daily->setOn((int) $v['id'], (bool) $v['on'], $scope),
                default => $daily->list($scope),
            }];
        });
    }

    /** The agents this organisation can use again. */
    public function taskAgents(Request $request)
    {
        return $this->guarded($request, fn ($scope) => ['Loaded.', ['agents' => $this->tasks()->agents($scope->selectedInstituteId)]]);
    }

    /** Starts a task, optionally with a saved agent's tools. */
    public function taskStart(Request $request)
    {
        $v = $request->validate(['requirement' => ['required', 'string', 'min:3', 'max:2000'], 'agent_id' => ['nullable', 'string', 'max:20']]);

        return $this->guarded($request, fn ($scope) => ['Started.', $this->tasks()->start($v['requirement'], $scope, $v['agent_id'] ?? null)]);
    }

    /** The person's verdict on a finished task; "wrong" sends it back to be redone. */
    public function taskFeedback(Request $request, string $id)
    {
        $v = $request->validate(['right' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:500']]);

        return $this->guarded($request, fn ($scope) => ['Noted.', $this->tasks()->feedback($id, (bool) $v['right'], (string) ($v['note'] ?? ''), $scope)]);
    }

    /** Moves a task on by a few steps; the screen calls this while the task says "working". */
    public function taskContinue(Request $request, string $id)
    {
        return $this->guarded($request, function ($scope) use ($request, $id) {
            @set_time_limit(180);

            return ['Done.', $this->tasks()->advance($id, $scope, (string) $request->bearerToken())];
        });
    }

    public function taskAnswer(Request $request, string $id)
    {
        $v = $request->validate(['answers' => ['required', 'array', 'max:3'], 'answers.*.question' => ['required', 'string', 'max:400'], 'answers.*.answer' => ['required', 'string', 'max:500']]);

        return $this->guarded($request, fn ($scope) => ['Saved.', $this->tasks()->answer($id, $v['answers'], $scope)]);
    }

    /** The person's yes or no to the one change that is waiting. */
    public function taskDecide(Request $request, string $id)
    {
        $v = $request->validate(['key' => ['required', 'string', 'max:20'], 'approve' => ['required', 'boolean']]);

        return $this->guarded($request, function ($scope) use ($request, $id, $v) {
            @set_time_limit(180);

            return ['Done.', $this->tasks()->decide($id, $v['key'], (bool) $v['approve'], $scope, (string) $request->bearerToken())];
        });
    }

    public function taskResume(Request $request, string $id)
    {
        return $this->guarded($request, fn ($scope) => ['Resumed.', $this->tasks()->resume($id, $scope)]);
    }

    /** Works on the next few tasks of a "do the tasks of a job role" run; the screen calls this while it says "working". */
    public function roleTasksContinue(Request $request, string $id)
    {
        return $this->guarded($request, function ($scope) use ($id) {
            @set_time_limit(180);

            return ['Done.', app(\App\Domain\AI\ModuleAutomation\G2gRoleTaskDoer::class)->advance($id, $scope)];
        });
    }

    /** The person picked one job role: its draft agent is built from the role's own data. */
    public function engineRoleAgent(Request $request)
    {
        $v = $request->validate(['job_role_id' => ['required', 'integer', 'min:1']]);

        return $this->guarded($request, fn ($scope) => ['Built.', app(\App\Domain\AI\ModuleAutomation\G2gRoleAgentBuilder::class)->build($scope, (int) $v['job_role_id'])]);
    }

    /** Every agent made from a job role in this organisation. */
    public function engineRoleAgents(Request $request)
    {
        return $this->guarded($request, fn ($scope) => ['Loaded.', ['agents' => app(\App\Domain\AI\ModuleAutomation\G2gRoleAgentBuilder::class)->agents($scope)]]);
    }

    /** The agent made from a job role is given its job: all the tasks of its role, reported one by one. */
    public function roleAgentTasks(Request $request, int $id)
    {
        return $this->guarded($request, function ($scope) use ($id) {
            $a = app(\App\Domain\AI\ModuleAutomation\G2gRoleAgentBuilder::class)->find($scope, $id) ?? throw new \InvalidArgumentException('That agent is not in this organisation.');
            if (! $a['active']) {
                throw new \InvalidArgumentException('"' . $a['name'] . '" is not switched on yet. Switch it on first; then it can work.');
            }
            if ($a['job_role_id'] < 1) {
                throw new \InvalidArgumentException('This agent was not made from a job role.');
            }

            return ['Started.', app(\App\Domain\AI\ModuleAutomation\G2gRoleTaskDoer::class)->start($scope, $a['job_role_id'])];
        });
    }

    /** The agent made from a job role is given a request in plain words; it works with the application's own APIs and asks before any change. */
    public function roleAgentWork(Request $request, int $id)
    {
        $v = $request->validate(['request' => ['required', 'string', 'min:3', 'max:1400']]);

        return $this->guarded($request, function ($scope) use ($id, $v) {
            $a = app(\App\Domain\AI\ModuleAutomation\G2gRoleAgentBuilder::class)->find($scope, $id) ?? throw new \InvalidArgumentException('That agent is not in this organisation.');
            if (! $a['active']) {
                throw new \InvalidArgumentException('"' . $a['name'] . '" is not switched on yet. Switch it on first; then it can work.');
            }

            return ['Started.', $this->tasks()->start($a['brief'] . "\n\nRequest: " . trim($v['request']), $scope)];
        });
    }

    /** The administrator's yes to switching a job-role agent on, or to pausing it. */
    public function roleAgentStatus(Request $request, int $id)
    {
        $v = $request->validate(['active' => ['required', 'boolean']]);

        return $this->guarded($request, fn ($scope) => ['Saved.', app(\App\Domain\AI\ModuleAutomation\G2gRoleAgentBuilder::class)->setActive($scope, $id, (bool) $v['active'])]);
    }

    /** The runs already made by a job-role agent, so what it did can be opened again. */
    public function roleAgentRuns(Request $request, int $id)
    {
        return $this->guarded($request, function ($scope) use ($id) {
            $a = app(\App\Domain\AI\ModuleAutomation\G2gRoleAgentBuilder::class)->find($scope, $id) ?? throw new \InvalidArgumentException('That agent is not in this organisation.');

            return ['Loaded.', ['runs' => app(\App\Domain\AI\ModuleAutomation\G2gRoleTaskDoer::class)->recent($scope, $a['job_role_id'])]];
        });
    }

    public function roleTasksShow(Request $request, string $id)
    {
        return $this->guarded($request, fn ($scope) => ['Loaded.', app(\App\Domain\AI\ModuleAutomation\G2gRoleTaskDoer::class)->get($id, $scope)]);
    }

    private function tasks(): \App\Domain\AI\ModuleAutomation\G2gTaskAgent
    {
        return app(\App\Domain\AI\ModuleAutomation\G2gTaskAgent::class);
    }

    /** The person's permission to file the bugs a test run found as tickets for the development team. */
    public function engineFileBugs(Request $request, string $id)
    {
        return $this->guarded($request, fn ($scope) => ['Done.', $this->engine->fileBugs($id, $scope)]);
    }

    /** The administrator's yes to a course automation the engine described: stores the requirement, switches it on, starts the first cycle. */
    public function engineCourseApprove(Request $request)
    {
        $v = $request->validate([
            'source' => ['required', 'string', 'max:30'], 'requirement' => ['nullable', 'string', 'max:600'], 'filters' => ['nullable', 'array', 'max:6'], 'filters.*' => ['nullable', 'string', 'max:191'],
            'language' => ['nullable', 'string', 'max:40'], 'run_now' => ['nullable', 'boolean'],
        ]);

        return $this->guarded($request, fn ($scope) => ['Done.', $this->engine->approveCourseAutomation($v, $scope, (bool) ($v['run_now'] ?? true))]);
    }

    /** The autopilot of the module the request names (competency when it names none), so what already runs for competencies is unchanged. */
    private function autopilot(Request $request): \App\Services\Lms\Builder\G2gCompetencyAutopilot
    {
        $key = strtolower(trim((string) $request->input('source', 'competency')));
        if ($key === '' || $key === 'competency') {
            return app(\App\Services\Lms\Builder\G2gCompetencyAutopilot::class);
        }

        return new \App\Services\Lms\Builder\G2gCompetencyAutopilot(null, null, \App\Services\Lms\Builder\CourseSources\CourseSources::get($key));
    }

    /** The person's permission: approve the tried automation, switch it on, run it. */
    public function engineApprove(Request $request, string $id)
    {
        return $this->guarded($request, fn ($scope) => ['Done.', $this->engine->approveAndRun($id, $scope)]);
    }

    /** Turns a requirement into a proposed, validated, READ-ONLY automation. Writes only the proposal file. */
    public function propose(Request $request)
    {
        $v = $request->validate(['module' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_\-]+$/i'], 'instruction' => ['required', 'string', 'min:10', 'max:2000']]);

        return $this->guarded($request, fn ($scope) => ['Proposal created. Nothing was registered or changed in the module.', $this->service->propose($v['module'], $v['instruction'], $scope)]);
    }

    /** Runs the proposal on this institute's real data (SELECT only; counts, never row content) and records that it worked. */
    public function preview(Request $request, string $id)
    {
        return $this->guarded($request, fn ($scope) => ['Preview ready. Nothing was stored in the module.', $this->service->preview($id, $scope)]);
    }

    public function approve(Request $request, string $id)
    {
        return $this->guarded($request, fn ($scope) => ['Approved.', $this->store->approve($scope->selectedInstituteId, $id, $scope->userId)]);
    }

    public function activate(Request $request, string $id)
    {
        return $this->guarded($request, fn ($scope) => ['Activated. It now appears in the agent list.', $this->store->activate($scope->selectedInstituteId, $id, $scope->userId)]);
    }

    public function pause(Request $request, string $id)
    {
        return $this->guarded($request, fn ($scope) => ['Paused.', $this->store->pause($scope->selectedInstituteId, $id, $scope->userId)]);
    }

    public function resume(Request $request, string $id)
    {
        return $this->guarded($request, fn ($scope) => ['Resumed.', $this->store->resume($scope->selectedInstituteId, $id, $scope->userId)]);
    }

    public function destroy(Request $request, string $id)
    {
        return $this->guarded($request, function ($scope) use ($id) {
            $this->store->destroy($scope->selectedInstituteId, $id, $scope->userId);

            return ['Removed. The file was kept in the archive folder.', ['id' => $id]];
        });
    }

    /** Proposes setting one column on some rows (an ACTIVE automation only). Writes nothing in the module. */
    public function proposeChange(Request $request, string $id)
    {
        $v = $request->validate([
            'table' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9_]+$/'], 'column' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9_]+$/'],
            'value' => ['nullable'], 'where' => ['required', 'array', 'min:1', 'max:5'], 'where.*.column' => ['required', 'string', 'max:80'],
            'where.*.op' => ['required', 'in:empty,eq'], 'where.*.value' => ['nullable'],
        ]);

        return $this->guarded($request, fn ($scope) => ['Change proposed. Nothing was written.', $this->changes->propose($id, $v['table'], $v['column'], $v['value'] ?? null, $v['where'], $scope)]);
    }

    public function previewChange(Request $request, string $id, string $change)
    {
        return $this->guarded($request, fn ($scope) => ['Preview ready. Nothing was written.', $this->changes->preview($id, $change, $scope)]);
    }

    public function approveChange(Request $request, string $id, string $change)
    {
        return $this->guarded($request, fn ($scope) => ['Approved.', $this->changes->approve($id, $change, $scope)]);
    }

    public function applyChange(Request $request, string $id, string $change)
    {
        return $this->guarded($request, fn ($scope) => ['Change applied. The old values are saved, so it can be undone.', $this->changes->apply($id, $change, $scope)]);
    }

    public function undoChange(Request $request, string $id, string $change)
    {
        return $this->guarded($request, fn ($scope) => ['Change undone.', $this->changes->undo($id, $change, $scope)]);
    }

    /** Administrator/HR gate and one error handling for every call. @param \Closure(\App\Services\Ai\AiRequestScope): array{0:string,1:mixed} $fn */
    private function guarded(Request $request, \Closure $fn)
    {
        try {
            $scope = $this->scope($request);
            if (! $this->mayStudy($scope)) {
                return $this->failure('Only an administrator or HR can manage automations.', 403);
            }
            [$message, $data] = $fn($scope);

            return $this->success($message, $data);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** Modules someone can choose, each with the agents it already has. */
    public function modules(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if (! $this->mayStudy($scope)) {
                return $this->failure('Only an administrator or HR can study a module.', 403);
            }

            return $this->success('Modules loaded.', ['modules' => $this->catalogue->modules($scope->selectedInstituteId)]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** How the module works today: its screens, the tables it uses (names and columns only) and whether it is tenant-isolated. */
    public function analyze(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if (! $this->mayStudy($scope)) {
                return $this->failure('Only an administrator or HR can study a module.', 403);
            }
            $v = $request->validate(['module' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_\-]+$/i']]);
            $module = strtolower($v['module']);

            if (! $this->catalogue->exists($module, $scope->selectedInstituteId)) {
                return $this->failure("'{$module}' is not a module of this application.", 422);
            }

            return $this->success(
                'Module studied. Nothing was generated or registered.',
                $this->catalogue->analyzer($scope->selectedInstituteId)->analyze($module)
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    private function mayStudy(\App\Services\Ai\AiRequestScope $scope): bool
    {
        return $scope->isAdmin || in_array(strtolower((string) $scope->role), ['admin', 'administrator', 'hr'], true);
    }
}
