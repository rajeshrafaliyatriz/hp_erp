<?php

namespace App\Http\Controllers\Platform\ProcessBuilder;

use App\Domain\Process\Import\ListImporter;
use App\Domain\Process\Library\GraphInput;
use App\Domain\Process\Library\ProcessInvalid;
use App\Domain\Process\Library\ProcessQuery;
use App\Domain\Process\Library\ProcessStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The process definitions (Docs/platform-services/process-builder/CONTRACT.md section 5): list, open, make, change, replace the steps, check, publish, restore, copy, remove, and
 * read a pasted list without storing it.
 *
 * One verb per route (the gate in routes/process.php), and the exact rights of the process's own place are asked again inside `ProcessStore`: a holder of one module's row
 * passes the gate and still cannot touch another module's process. What a person may not see is "not found".
 */
class DefinitionController extends ProcessBuilderController
{
    public function __construct(
        private readonly ProcessQuery $query,
        private readonly ProcessStore $store,
        private readonly ListImporter $importer,
    ) {
    }

    // ─── view ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $actor = $this->actor($request);
            $page = $this->page($request);
            $limit = $this->limit($request);
            [$rows, $total] = $this->query->list($actor, $request->only(['scope', 'module', 'submodule', 'department', 'group', 'status', 'q', 'templates']), $page, $limit);

            return $this->paged($rows, $total, $page, $limit);
        }, 'Processes.');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $actor = $this->actor($request);

            return $this->query->detail($actor, $this->query->find($actor, $id));
        }, 'Process.');
    }

    /**
     * The problems with a process, without saving anything. With `steps` and `edges` in the body they are checked as sent (the editor's unsaved list); without, the stored ones.
     */
    public function validateProcess(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $actor = $this->actor($request);
            $process = $this->query->find($actor, $id);

            if ($request->has('steps') || $request->has('edges')) {
                $graph = GraphInput::normalise($this->list($request, 'steps'), $this->list($request, 'edges'));
                [$steps, $edges] = [$graph['steps'], $graph['edges']];
            } else {
                [$steps, $edges] = $this->query->graph($process);
            }
            $validation = $this->query->validation($actor->tenantId, $process, $steps, $edges);

            return ['ok' => $validation === [], 'validation' => $validation];
        }, 'Checked.');
    }

    public function versions(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $actor = $this->actor($request);

            return $this->query->versions($actor, $this->query->find($actor, $id));
        }, 'Versions.');
    }

    // ─── add ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Make a process: blank, from a template, from a copy of another, or from a pasted list. What a pasted list could not give (`issues`) comes back with the process.
     */
    public function store(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $actor = $this->actor($request);
            $made = $this->store->create($actor, $request->only(['name', 'scope_type', 'module_key', 'submodule_key', 'department_id', 'group_key', 'code', 'description', 'from']));

            return $this->query->detail($actor, $made['process']) + ['import_issues' => $made['issues']];
        }, 'Process created.', 201);
    }

    /** Read a pasted list into steps and say what could not be read. Nothing is stored. */
    public function importPreview(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $actor = $this->actor($request);
            $text = $request->input('source_text');
            if (! is_string($text) || trim($text) === '') {
                throw new ProcessInvalid('Paste the list first.', ['source_text' => ['Required.']]);
            }
            if (mb_strlen($text) > 20000) {
                throw new ProcessInvalid('That list is too long. Paste up to 20,000 characters at a time.', ['source_text' => ['Too long.']]);
            }

            $scope = strtolower(trim((string) $request->input('scope_type', 'department')));
            if (! in_array($scope, ['organization', 'module', 'department'], true)) {
                throw new ProcessInvalid('Where it belongs can be the whole organisation, a module or a department.', ['scope_type' => ['Unknown place.']]);
            }
            $departmentId = 0;
            if ($scope === 'department' && $request->filled('department_id')) {
                $departmentId = (int) $request->input('department_id');
                $exists = $departmentId > 0 && DB::table('hrms_departments')->where('id', $departmentId)->where('sub_institute_id', $actor->tenantId)->whereNull('deleted_at')->exists();
                if (! $exists) {
                    throw new ProcessInvalid('That department does not exist.', ['department_id' => ['Unknown department.']]);
                }
            }

            return $this->importer->preview($text, $scope, $departmentId);
        }, 'Read.');
    }

    public function duplicate(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $actor = $this->actor($request);
            $copy = $this->store->duplicate($actor, $this->query->find($actor, $id), $request->filled('name') ? (string) $request->input('name') : null);

            return $this->query->detail($actor, $copy);
        }, 'Process copied.', 201);
    }

    // ─── edit ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $actor = $this->actor($request);
            $process = $this->store->updateMeta($actor, $this->query->find($actor, $id), $request->all());

            return $this->query->detail($actor, $process);
        }, 'Saved.');
    }

    /** Replace the steps and connections. A graph with problems is saved and the problems come back with it (`validation`); only one that cannot be stored is refused. */
    public function graph(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $actor = $this->actor($request);
            $process = $this->store->replaceGraph($actor, $this->query->find($actor, $id), $this->list($request, 'steps'), $this->list($request, 'edges'), $request->input('etag'));
            $detail = $this->query->detail($actor, $process);

            $n = count($detail['validation']);

            return new Reply($detail, $n === 0 ? 'Saved.' : 'Saved. ' . $n . ($n === 1 ? ' thing needs' : ' things need') . ' fixing before you can publish.');
        });
    }

    public function publish(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $actor = $this->actor($request);
            $made = $this->store->publish($actor, $this->query->find($actor, $id), $request->filled('etag') ? (string) $request->input('etag') : null);

            return new Reply($this->query->detail($actor, $made['process']) + ['version' => $made['version'], 'changes' => $made['summary']], 'Published as version ' . $made['version'] . '.');
        });
    }

    public function restore(Request $request, int $id, int $version): JsonResponse
    {
        return $this->answer(function () use ($request, $id, $version) {
            $actor = $this->actor($request);
            $process = $this->store->restore($actor, $this->query->find($actor, $id), $version);

            return new Reply($this->query->detail($actor, $process), 'Version ' . $version . ' is back on screen as a draft. Publish it to use it.');
        });
    }

    // ─── delete ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function destroy(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $actor = $this->actor($request);
            $result = $this->store->delete($actor, $this->query->find($actor, $id));

            return new Reply($result, $result['archived'] ? 'This process has runs, so it was archived instead of deleted.' : 'Process deleted.');
        });
    }

    // ─── plumbing ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A list from the body: absent is empty; present but not a list is refused. @return array<int, mixed> */
    private function list(Request $request, string $key): array
    {
        $value = $request->input($key, []);
        if (! is_array($value)) {
            throw new ProcessInvalid('"' . $key . '" must be a list.', [$key => ['Must be a list.']]);
        }

        return $value;
    }
}
