<?php

namespace App\Http\Controllers\Platform\ProcessBuilder;

use App\Domain\Process\Authority\Actor;
use App\Domain\Process\Authority\ProcessForbidden;
use App\Domain\Process\Authority\ProcessScopeAuthority;
use App\Domain\Process\Engine\ProcessCaller;
use App\Domain\Process\Engine\ProcessRunEngine;
use App\Domain\Process\Library\PlainText;
use App\Domain\Process\Library\ProcessInvalid;
use App\Domain\Process\Library\ProcessNotFound;
use App\Domain\Process\Library\RunQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Starting a process and working a run (Docs/platform-services/process-builder/CONTRACT.md sections 4, 5 and 6).
 *
 * TOKEN ONLY: no menu right gates these routes, because the people who do the work are ordinary employees who hold no Platform Services row at all. What a person may do is
 * decided here by ProcessScopeAuthority (the step's assignee, the starter, the head of the department, a holder of Edit, an administrator), and what they may not see is
 * "not found".
 *
 * THIN OVER THE ENGINE. Every action is one call into `ProcessRunEngine`, which owns the run: this class works out WHO the person is to the run and whether they may, passes
 * that in (`ProcessCaller`), and answers with the run as it is afterwards. A refusal the engine words ("Choose the outcome: Yes or No") reaches the person as written.
 */
class RunController extends ProcessBuilderController
{
    private const OPEN = ['pending', 'in_progress'];

    public function __construct(
        private readonly RunQuery $runs,
        private readonly ProcessScopeAuthority $authority,
    ) {
    }

    // ─── reading ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function startable(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $actor = $this->actor($request);
            $page = $this->page($request);
            $limit = $this->limit($request);
            [$rows, $total] = $this->runs->startable($actor, $request->only(['module', 'department', 'q']), $page, $limit);

            return $this->paged($rows, $total, $page, $limit);
        }, 'Processes you can start.');
    }

    public function index(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $actor = $this->actor($request);
            $page = $this->page($request);
            $limit = $this->limit($request);
            [$rows, $total] = $this->runs->list($actor, $request->only(['process_id', 'process', 'status', 'module', 'department', 'q', 'mine']), $page, $limit);

            return $this->paged($rows, $total, $page, $limit);
        }, 'Runs.');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $actor = $this->actor($request);

            return $this->runs->show($actor, $this->runs->find($actor, $id));
        }, 'Run.');
    }

    public function queue(Request $request): JsonResponse
    {
        return $this->answer(fn () => ['rows' => $this->runs->queue($this->actor($request))], 'Steps waiting for your role.');
    }

    // ─── starting ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Start a run of a published process. Idempotent per `idempotency_key`: a second click with the same key returns the run the first one started instead of a second run.
     * The key is made specific to the person and the process, so one person's key can never hand back another's run.
     */
    public function start(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $actor = $this->actor($request);

            // Looked up in the person's organisation only, NOT through the viewing rule: an employee who holds no process right may still start a process anybody may start.
            $process = DB::table('department_processes')->where('id', $id)->where('sub_institute_id', $actor->tenantId)->whereNull('deleted_at')->first()
                ?? throw new ProcessNotFound('That process was not found.');
            if (($notYet = $this->authority->notStartable($process)) !== null) {
                throw new ProcessInvalid($notYet);   // a state of the process: nobody could start it just now
            }
            if (($refusal = $this->authority->startRefusal($actor, $process)) !== null) {
                throw new ProcessForbidden($refusal);   // a right this person lacks
            }

            $input = $this->startInput($request, $actor);
            $startKey = $input['start_key'] === null ? null : substr('u' . $actor->userId . '-p' . $process->id . '-' . sha1($input['start_key']), 0, 100);
            $input['start_key'] = $startKey;
            $replayed = $startKey !== null && DB::table('department_process_runs')->where('sub_institute_id', $actor->tenantId)->where('start_key', $startKey)->exists();

            $runId = app(ProcessRunEngine::class)->start($process, $this->caller($actor, $process), $input, $input['syear']);

            return new Reply(
                $this->runs->show($actor, $this->runs->find($actor, $runId)),
                $replayed ? 'This run was already started.' : 'Process started.',
                $replayed ? 200 : 201
            );
        });
    }

    // ─── working a run ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function complete(Request $request, int $id, string $node): JsonResponse
    {
        return $this->answer(function () use ($request, $id, $node) {
            $actor = $this->actor($request);
            $run = $this->runs->find($actor, $id);
            $step = $this->openStep($run, $node);

            $who = $this->authority->completion($actor, $run, $step);
            if ($who === null) {
                throw new ProcessForbidden('This step is not yours to complete.');
            }
            // Doing it for somebody else is allowed to the people who run the process, and must say why. The reason is kept in the process's history.
            $reason = $this->text($request->input('override_reason'), 500);
            if ($who === 'override' && $reason === '') {
                throw new ProcessInvalid('Say why you are completing this step for somebody else.', ['override_reason' => ['Required.']]);
            }

            app(ProcessRunEngine::class)->completeStep(
                $actor->tenantId, (int) $run->id, $node, $this->caller($actor, $run),
                $this->outcome($request->input('outcome')), $this->notes($request->input('notes')), $who === 'override' ? $reason : null
            );

            return $this->afterwards($actor, (int) $run->id);
        }, 'Step completed.');
    }

    public function claim(Request $request, int $id, string $node): JsonResponse
    {
        return $this->answer(function () use ($request, $id, $node) {
            $actor = $this->actor($request);
            $run = $this->runs->find($actor, $id);
            $step = $this->openStep($run, $node);

            if ($step->assignee_user_id !== null) {
                throw new ProcessInvalid('This step already has somebody.');
            }
            $definition = $this->runs->snapshot((int) $run->process_id, (int) $run->process_version)['steps'][$node] ?? null;
            if (($refusal = $this->authority->claimRefusal($actor, $step, $definition)) !== null) {
                throw new ProcessForbidden($refusal);
            }

            app(ProcessRunEngine::class)->claimStep($actor->tenantId, (int) $run->id, $node, $this->caller($actor, $run));

            return $this->afterwards($actor, (int) $run->id);
        }, 'You took this step.');
    }

    public function skip(Request $request, int $id, string $node): JsonResponse
    {
        return $this->answer(function () use ($request, $id, $node) {
            $actor = $this->actor($request);
            $run = $this->runs->find($actor, $id);
            $step = $this->openStep($run, $node);

            if ($this->authority->completion($actor, $run, $step) === null) {
                throw new ProcessForbidden('This step is not yours to skip.');
            }

            app(ProcessRunEngine::class)->skipStep($actor->tenantId, (int) $run->id, $node, $this->caller($actor, $run));

            return $this->afterwards($actor, (int) $run->id);
        }, 'Step skipped.');
    }

    /** Hand a step to somebody else: the person who started the run, the head of its department, a holder of Edit, an administrator. */
    public function reassign(Request $request, int $id, string $node): JsonResponse
    {
        return $this->answer(function () use ($request, $id, $node) {
            $actor = $this->actor($request);
            $run = $this->runs->find($actor, $id);
            $this->openStep($run, $node);

            if (! $this->authority->managesRun($actor, $run)) {
                throw new ProcessForbidden('You are not allowed to hand this step to somebody else.');
            }
            $user = $this->intOrNull($request->input('user_id'));
            $member = $user !== null && DB::table('tbluser')->where('id', $user)->where('sub_institute_id', $actor->tenantId)->where('status', 1)->whereNull('deleted_at')->exists();
            if (! $member) {
                throw new ProcessInvalid('Choose an active person of this organisation.', ['user_id' => ['Not an active member.']]);
            }

            app(ProcessRunEngine::class)->reassignStep(
                $actor->tenantId, (int) $run->id, $node, $this->caller($actor, $run), $user, ($reason = $this->text($request->input('reason'), 500)) === '' ? null : $reason
            );

            return $this->afterwards($actor, (int) $run->id);
        }, 'Step handed over.');
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $actor = $this->actor($request);
            $run = $this->runs->find($actor, $id);

            if (! $this->authority->managesRun($actor, $run)) {
                throw new ProcessForbidden('You are not allowed to cancel this run.');
            }
            if ($run->status !== 'running') {
                throw new ProcessInvalid('Only a run that is still going can be cancelled.');
            }

            app(ProcessRunEngine::class)->cancelRun(
                $actor->tenantId, (int) $run->id, $this->caller($actor, $run), ($reason = $this->text($request->input('reason'), 500)) === '' ? null : $reason
            );

            return $this->afterwards($actor, (int) $run->id);
        }, 'Run cancelled.');
    }

    // ─── plumbing ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The run step a person acts on: it must exist (the step has been reached), the run must be going, and the step must be waiting. */
    private function openStep(object $run, string $node): object
    {
        if ($run->status !== 'running') {
            throw new ProcessInvalid('This run is no longer going.');
        }
        $step = DB::table('department_process_run_steps')->where('run_id', $run->id)->where('step_node_key', $node)->where('sub_institute_id', $run->sub_institute_id)->first();
        if ($step === null) {
            throw new ProcessInvalid('This step has not started yet.');
        }
        if (! in_array($step->status, self::OPEN, true)) {
            throw new ProcessInvalid('This step is not waiting for anybody.');
        }

        return $step;
    }

    /** The run as it is after the engine has acted, as the person who acted may see it. @return array<string, mixed> */
    private function afterwards(Actor $actor, int $runId): array
    {
        return $this->runs->show($actor, $this->runs->find($actor, $runId));
    }

    /**
     * Who the person is to this run, as the engine needs to know: an administrator, the head of the run's department, a holder of Edit for its place.
     *
     * @param  object  $place  a run or a process: both carry `scope_type`, `module_key` and `department_id`
     */
    private function caller(Actor $actor, object $place): ProcessCaller
    {
        $scope = (string) ($place->scope_type ?? 'department');

        return new ProcessCaller(
            $actor->userId,
            $actor->tenantId,
            $actor->isAdministrator(),
            $scope === 'department' && $this->authority->isDepartmentHead($actor, (int) $place->department_id),
            $this->authority->can($actor, 'edit', $scope, $place->module_key ?? null),
        );
    }

    private function outcome(mixed $value): ?string
    {
        $outcome = $this->text($value, 1000);
        if (mb_strlen($outcome) > 100) {
            throw new ProcessInvalid('The answer can be at most 100 characters.', ['outcome' => ['Too long.']]);
        }

        return $outcome === '' ? null : $outcome;
    }

    private function notes(mixed $value): ?string
    {
        $notes = PlainText::block(is_scalar($value) ? (string) $value : '', 2000);

        return $notes === '' ? null : $notes;
    }

    /**
     * What the person sent to start a run, checked. The subject is one of an allowed list (it decides who `subject_manager` means); the context is a few plain values (a field
     * a step can read a person from); the school year, when given, must be one this organisation has (a run in a year nobody sees is a run nobody can do).
     *
     * @return array{subject_type: ?string, subject_id: ?int, subject_label: ?string, name: ?string, context: array<string, mixed>, syear: ?string, start_key: ?string}
     */
    private function startInput(Request $request, Actor $actor): array
    {
        $type = $request->input('subject_type');
        $type = is_string($type) && trim($type) !== '' ? trim($type) : null;
        if ($type !== null && ! array_key_exists($type, (array) config('process_builder_templates.subject_types', []))) {
            throw new ProcessInvalid('Choose what this is about from the list.', ['subject_type' => ['Not one of the choices.']]);
        }

        $label = $this->text($request->input('subject_label'), 1000);
        $name = $this->text($request->input('name'), 1000);
        if (mb_strlen($label) > 191 || mb_strlen($name) > 191) {
            throw new ProcessInvalid('A name can be at most 191 characters.', [mb_strlen($label) > 191 ? 'subject_label' : 'name' => ['Too long.']]);
        }

        $context = $request->input('context', []);
        if (! is_array($context) || count($context) > 20) {
            throw new ProcessInvalid('The details of a run must be a short list of values.', ['context' => ['Too many or not a list.']]);
        }
        $clean = [];
        foreach ($context as $key => $value) {
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key) !== 1 || ! (is_int($value) || is_bool($value) || is_string($value))) {
                throw new ProcessInvalid('Each detail needs a short name and a plain value.', ['context' => ['Invalid detail "' . (is_string($key) ? $key : '#' . $key) . '".']]);
            }
            $clean[$key] = is_string($value) ? PlainText::line($value, 191) : $value;
        }

        $key = $request->input('idempotency_key') ?? $request->header('Idempotency-Key');

        return [
            'subject_type' => $type,
            'subject_id' => $this->intOrNull($request->input('subject_id')),
            'subject_label' => $label === '' ? null : $label,
            'name' => $name === '' ? null : $name,
            'context' => $clean,
            'syear' => $this->syear($request->input('syear'), $actor),
            'start_key' => is_string($key) && trim($key) !== '' ? mb_substr(trim($key), 0, 200) : null,
        ];
    }

    /** A school year the person named: well-formed, and one the organisation has. Left out, the engine takes the organisation's own. */
    private function syear(mixed $value, Actor $actor): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $year = trim((string) $value);
        if (preg_match('/^\d{4}(?:[-\/]\d{2,4})?$/', $year) !== 1) {
            throw new ProcessInvalid('The school year looks wrong. Use a year such as 2025.', ['syear' => ['Not a school year.']]);
        }

        // With no school years on record there is nothing to check against: the engine falls back to the organisation's own.
        try {
            $known = DB::table('academic_year')->where('sub_institute_id', $actor->tenantId)->whereNull('deleted_at')->pluck('syear')->map(fn ($y) => (string) $y)->all();
        } catch (\Throwable) {
            $known = [];
        }
        if ($known !== [] && ! in_array($year, $known, true)) {
            throw new ProcessInvalid('This organisation has no school year ' . $year . '.', ['syear' => ['Unknown school year.']]);
        }

        return $year;
    }
}
