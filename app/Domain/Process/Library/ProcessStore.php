<?php

namespace App\Domain\Process\Library;

use App\Domain\Process\Authority\Actor;
use App\Domain\Process\Authority\ProcessForbidden;
use App\Domain\Process\Authority\ProcessScopeAuthority;
use App\Domain\Process\Import\ListImporter;
use App\Domain\Process\Scope\ModuleKeys;
use App\Domain\Process\Scope\ScopeCatalog;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;

/**
 * Everything that WRITES a process definition (Docs/platform-services/process-builder/CONTRACT.md section 5): make one (blank, from a template, from another process, from a
 * pasted list), change its details, replace its steps, publish, restore, copy, delete or archive.
 *
 * THE RULES THAT HOLD FOR EVERY WRITE HERE
 *
 *   One transaction, and a lock on the process row. A save either happens whole or not at all, and two people saving at once take turns: the second finds the first's work
 *   and is told so (the `etag`) instead of silently overwriting it, which is what the old canvas did.
 *   Nothing is deleted before the new content is understood. A graph is checked as a whole (GraphInput) before the first row changes, and the old rows go in the same transaction
 *   as the new ones come in, so a failure at any point leaves the process as it was.
 *   `department_id` is written explicitly on every new process: 0 outside a department, never left to a default (a strict database refuses the omission, a lenient one hides it).
 *   The place a process belongs to is fixed when it is made. Changing it would orphan its runs; the answer is to copy it to the new place.
 *   Rights are asked for the process's own place (ProcessScopeAuthority), after the route's gate.
 *   Every change leaves an event (`process.definition.*`) through EventRecorder. A fault writing one is reported and never undoes the change.
 */
class ProcessStore
{
    public function __construct(
        private readonly ProcessScopeAuthority $authority,
        private readonly ProcessQuery $query,
        private readonly GroupRepository $groups,
        private readonly TemplateLibrary $templates,
        private readonly ListImporter $importer,
        private readonly EventRecorder $events,
    ) {
    }

    // ─── make ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $in  name, scope_type, module_key?, submodule_key?, department_id?, group_key?, code?, description?, from?: {kind, key|id|source_text|spec}
     * @return array{process: object, issues: list<array<string, mixed>>}
     */
    public function create(Actor $actor, array $in): array
    {
        $tenant = $actor->tenantId;
        $name = $this->name($in['name'] ?? null);
        $place = $this->place($tenant, $in);
        if (! $this->authority->can($actor, 'add', $place['scope_type'], $place['module_key'])) {
            throw new ProcessForbidden('You are not allowed to add processes here.');
        }

        $from = is_array($in['from'] ?? null) ? $in['from'] : ['kind' => 'blank'];
        $built = $this->graphFrom($actor, $from, $place);

        $description = array_key_exists('description', $in) && $in['description'] !== null ? PlainText::block($in['description'], 5000) : null;
        $description = $description === '' || $description === null ? $built['description'] : $description;
        $group = array_key_exists('group_key', $in) && $in['group_key'] !== null && $in['group_key'] !== '' ? $this->groupKey($tenant, $in['group_key']) : $built['group_key'];

        $id = DB::transaction(function () use ($actor, $tenant, $name, $place, $in, $built, $description, $group) {
            $id = (int) DB::table('department_processes')->insertGetId([
                'department_id' => $place['department_id'],   // 0 outside a department: never NULL, never a default
                'sub_institute_id' => $tenant,
                'name' => $name,
                'code' => $this->code($in['code'] ?? null),
                'category' => $group,
                'description' => $description,
                'status' => 'draft',
                'current_version' => 0,
                'trigger_type' => 'manual',
                'canvas_meta' => $built['canvas_meta'] === null ? null : json_encode($built['canvas_meta']),
                'scope_type' => $place['scope_type'],
                'module_key' => $place['module_key'],
                'submodule_key' => $place['submodule_key'],
                'module_label' => $place['module_label'],
                'submodule_label' => $place['submodule_label'],
                'start_policy' => 'builders',
                'is_template' => 0,
                'legacy_ref' => null,
                'created_by' => $actor->userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->insertGraph($id, $tenant, $actor->userId, $built['steps'], $built['edges']);
            $this->emit($actor, 'process.definition.created', $id, [
                'name' => $name, 'scope_type' => $place['scope_type'], 'module_key' => $place['module_key'], 'department_id' => $place['department_id'],
                'from' => $built['kind'], 'steps' => count($built['steps']),
            ]);

            return $id;
        });

        return ['process' => $this->query->find($actor, $id), 'issues' => $built['issues']];
    }

    /**
     * A copy of a process, in the same place, as a new draft. Its steps and connections come across; its versions, runs, code and (never) its migration mark do not.
     */
    public function duplicate(Actor $actor, object $source, ?string $name = null): object
    {
        if (! $this->authority->canProcess($actor, 'add', $source)) {
            throw new ProcessForbidden('You are not allowed to add processes here.');
        }
        $name = $this->name($name ?? mb_substr((string) $source->name, 0, 184) . ' (copy)');

        [$steps, $edges] = $this->query->graph($source);

        $id = DB::transaction(function () use ($actor, $source, $name, $steps, $edges) {
            $id = (int) DB::table('department_processes')->insertGetId([
                'department_id' => (int) $source->department_id,
                'sub_institute_id' => $actor->tenantId,
                'name' => $name, 'code' => null, 'category' => $source->category, 'description' => $source->description,
                'status' => 'draft', 'current_version' => 0, 'trigger_type' => 'manual',
                'trigger_config' => $source->trigger_config, 'canvas_meta' => $source->canvas_meta,
                'scope_type' => $source->scope_type, 'module_key' => $source->module_key, 'submodule_key' => $source->submodule_key,
                'module_label' => $source->module_label, 'submodule_label' => $source->submodule_label,
                'start_policy' => 'builders', 'is_template' => 0, 'legacy_ref' => null,
                'created_by' => $actor->userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->insertGraph($id, $actor->tenantId, $actor->userId, $steps, $edges);
            $this->emit($actor, 'process.definition.created', $id, ['name' => $name, 'scope_type' => $source->scope_type, 'from' => 'duplicate', 'copied_from' => (int) $source->id]);

            return $id;
        });

        return $this->query->find($actor, $id);
    }

    // ─── change ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Change a process's details (not its steps). The `etag` is the one the person's screen holds: a save made on top of somebody else's is refused.
     *
     * @param  array<string, mixed>  $in  name, code, description, group_key, start_policy, is_template, status ('archived', or 'active' to bring an archived process back), etag
     */
    public function updateMeta(Actor $actor, object $process, array $in): object
    {
        if (! $this->authority->canProcess($actor, 'edit', $process)) {
            throw new ProcessForbidden('You are not allowed to change this process.');
        }
        $etag = $this->requireEtag($in['etag'] ?? null);
        $this->refuseMove($process, $in);

        return DB::transaction(function () use ($actor, $process, $in, $etag) {
            $locked = $this->lock($process, $actor->tenantId);
            $this->assertFresh($locked, $etag);

            $values = [];
            $event = 'process.definition.updated';

            if (array_key_exists('name', $in)) {
                $values['name'] = $this->name($in['name']);
            }
            if (array_key_exists('code', $in)) {
                $values['code'] = $this->code($in['code']);
            }
            if (array_key_exists('description', $in)) {
                $text = $in['description'] === null ? '' : PlainText::block($in['description'], 5000);
                $values['description'] = $text === '' ? null : $text;
            }
            if (array_key_exists('group_key', $in)) {
                $values['category'] = $in['group_key'] === null || $in['group_key'] === '' ? null : $this->groupKey($actor->tenantId, $in['group_key']);
            }
            if (array_key_exists('start_policy', $in)) {
                if (! in_array($in['start_policy'], ['everyone', 'builders'], true)) {
                    throw new ProcessInvalid('Who may start it can be "everyone" or "builders".', ['start_policy' => ['Unknown choice.']]);
                }
                $values['start_policy'] = $in['start_policy'];
            }
            if (array_key_exists('is_template', $in)) {
                $values['is_template'] = filter_var($in['is_template'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            }
            if (array_key_exists('status', $in)) {
                [$values['status'], $event] = $this->statusChange($locked, (string) $in['status']);
            }

            if ($values !== []) {
                DB::table('department_processes')->where('id', $locked->id)->update($values + ['updated_by' => $actor->userId, 'updated_at' => now()]);
                $this->emit($actor, $event, (int) $locked->id, ['changed' => array_keys($values)]);
            }

            return $this->query->find($actor, (int) $locked->id);
        });
    }

    /**
     * Replace the process's steps and connections with these, in one transaction. A graph with problems is saved (it is a draft) and the problems are returned by the caller;
     * a graph that cannot be stored is refused before anything changes. Either way no step is ever lost: the old ones go in the same transaction the new ones come in.
     *
     * @param  array<int, mixed>  $steps
     * @param  array<int, mixed>  $edges
     */
    public function replaceGraph(Actor $actor, object $process, array $steps, array $edges, mixed $etag): object
    {
        if (! $this->authority->canProcess($actor, 'edit', $process)) {
            throw new ProcessForbidden('You are not allowed to change this process.');
        }
        $etag = $this->requireEtag($etag);
        $graph = GraphInput::normalise($steps, $edges);

        return DB::transaction(function () use ($actor, $process, $graph, $etag) {
            $locked = $this->lock($process, $actor->tenantId);
            $this->assertFresh($locked, $etag);
            if ($locked->status === 'archived') {
                throw new ProcessInvalid('This process is archived. Bring it back before changing its steps.');
            }

            DB::table('department_process_steps')->where('process_id', $locked->id)->delete();
            DB::table('department_process_edges')->where('process_id', $locked->id)->delete();
            $this->insertGraph((int) $locked->id, $actor->tenantId, $actor->userId, $graph['steps'], $graph['edges']);

            DB::table('department_processes')->where('id', $locked->id)->update(['updated_by' => $actor->userId, 'updated_at' => now()]);
            $this->emit($actor, 'process.definition.updated', (int) $locked->id, ['changed' => ['steps'], 'steps' => count($graph['steps'])]);

            return $this->query->find($actor, (int) $locked->id);
        });
    }

    // ─── publish and restore ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Make the steps on screen the next version, and the process active. Refused while ANY problem remains (the validator's, and the two that need the database): a version
     * is what runs start from, so it must be a graph a run can walk to the end. The version is the same snapshot the old publish wrote (Snapshot).
     *
     * @return array{process: object, version: int, summary: string}
     */
    public function publish(Actor $actor, object $process, ?string $etag = null): array
    {
        if (! $this->authority->canProcess($actor, 'edit', $process)) {
            throw new ProcessForbidden('You are not allowed to publish this process.');
        }

        $version = 0;
        $summary = '';
        DB::transaction(function () use ($actor, $process, $etag, &$version, &$summary) {
            $locked = $this->lock($process, $actor->tenantId);
            if ($etag !== null && $etag !== '') {
                $this->assertFresh($locked, $etag);
            }
            if ($locked->status === 'archived') {
                throw new ProcessInvalid('This process is archived. Bring it back before publishing it.');
            }

            [$steps, $edges] = $this->query->graph($locked);
            $problems = $this->query->validation($actor->tenantId, $locked, $steps, $edges);
            if ($problems !== []) {
                throw new ProcessInvalid('This process is not ready to publish.', $problems);
            }

            $version = (int) $locked->current_version + 1;
            [$json, $stepCount] = Snapshot::encode($locked);
            $previous = DB::table('department_process_versions')->where('process_id', $locked->id)->where('version_number', (int) $locked->current_version)->value('snapshot');
            $summary = VersionComparer::compare($previous === null ? null : Snapshot::decode($previous), ['steps' => $steps, 'edges' => $edges])['summary'];

            DB::table('department_process_versions')->insert([
                'process_id' => $locked->id, 'sub_institute_id' => $actor->tenantId, 'version_number' => $version, 'snapshot' => $json,
                'published_by' => $actor->userId, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('department_processes')->where('id', $locked->id)->update([
                'status' => 'active', 'current_version' => $version, 'updated_by' => $actor->userId, 'updated_at' => now(),
            ]);
            $this->emit($actor, 'process.definition.published', (int) $locked->id, ['version' => $version, 'steps' => $stepCount]);
        });

        return ['process' => $this->query->find($actor, (int) $process->id), 'version' => $version, 'summary' => $summary];
    }

    /**
     * Put an earlier version's steps back on screen as the draft. It does NOT publish by itself (the person reviews first), and it does NOT take the process out of service:
     * the version in force keeps running new runs while the restored draft waits (the old restore set the process to draft, and so blocked Start until somebody published).
     */
    public function restore(Actor $actor, object $process, int $version): object
    {
        if (! $this->authority->canProcess($actor, 'edit', $process)) {
            throw new ProcessForbidden('You are not allowed to change this process.');
        }

        return DB::transaction(function () use ($actor, $process, $version) {
            $locked = $this->lock($process, $actor->tenantId);
            if ($locked->status === 'archived') {
                throw new ProcessInvalid('This process is archived. Bring it back before restoring a version.');
            }
            $row = DB::table('department_process_versions')->where('process_id', $locked->id)->where('sub_institute_id', $actor->tenantId)->where('version_number', $version)->first();
            if ($row === null) {
                throw new ProcessNotFound('That version was not found.');
            }
            $snapshot = Snapshot::decode($row->snapshot);

            DB::table('department_process_steps')->where('process_id', $locked->id)->delete();
            DB::table('department_process_edges')->where('process_id', $locked->id)->delete();
            $this->insertSnapshot((int) $locked->id, $actor->tenantId, $actor->userId, $snapshot);

            // Status stays what it was: an active process stays active (its published version is untouched). Nothing here makes a never-published process active.
            DB::table('department_processes')->where('id', $locked->id)->update(['updated_by' => $actor->userId, 'updated_at' => now()]);
            $this->emit($actor, 'process.definition.updated', (int) $locked->id, ['changed' => ['steps'], 'restored_version' => $version]);

            return $this->query->find($actor, (int) $locked->id);
        });
    }

    // ─── remove ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Delete a process nobody has ever run; archive one that has been run. A run keeps the version it started from for as long as it lives, and the history of what was
     * done is worth more than a tidy list, so a process with runs is never removed: it is archived (kept, hidden from the list, no new runs).
     *
     * @return array{id: int, archived: bool, deleted: bool}
     */
    public function delete(Actor $actor, object $process): array
    {
        if (! $this->authority->canProcess($actor, 'delete', $process)) {
            throw new ProcessForbidden('You are not allowed to delete this process.');
        }

        return DB::transaction(function () use ($actor, $process) {
            $locked = $this->lock($process, $actor->tenantId);
            $hasRuns = DB::table('department_process_runs')->where('process_id', $locked->id)->where('sub_institute_id', $actor->tenantId)->exists();

            if ($hasRuns) {
                if ($locked->status !== 'archived') {
                    DB::table('department_processes')->where('id', $locked->id)->update(['status' => 'archived', 'updated_by' => $actor->userId, 'updated_at' => now()]);
                    $this->emit($actor, 'process.definition.archived', (int) $locked->id, ['reason' => 'has runs']);
                }

                return ['id' => (int) $locked->id, 'archived' => true, 'deleted' => false];
            }

            DB::table('department_processes')->where('id', $locked->id)->update(['deleted_by' => $actor->userId, 'deleted_at' => now(), 'updated_at' => now()]);
            $this->emit($actor, 'process.definition.deleted', (int) $locked->id, ['name' => $locked->name]);

            return ['id' => (int) $locked->id, 'archived' => false, 'deleted' => true];
        });
    }

    // ─── building a graph to start from ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $place
     * @return array{steps: list<array<string, mixed>>, edges: list<array<string, mixed>>, description: ?string, group_key: ?string, canvas_meta: ?array<string, mixed>, kind: string, issues: list<array<string, mixed>>}
     */
    private function graphFrom(Actor $actor, array $from, array $place): array
    {
        $kind = (string) ($from['kind'] ?? 'blank');
        $base = ['description' => null, 'group_key' => null, 'canvas_meta' => null, 'kind' => $kind, 'issues' => []];

        switch ($kind) {
            case 'blank':
                $start = GraphShape::step(['node_key' => GraphShape::newKey(), 'step_type' => 'start', 'title' => 'Start']);
                $end = GraphShape::step(['node_key' => GraphShape::newKey(), 'step_type' => 'end', 'title' => 'Done']);
                $steps = GraphShape::stacked([$start, $end]);

                return ['steps' => $steps, 'edges' => GraphShape::chain($steps)] + $base;

            case 'template':
                $built = $this->templates->build($actor->tenantId, (string) ($from['key'] ?? ''), $place['scope_type'] === 'department');
                $graph = GraphInput::normalise($built['steps'], $built['edges']);
                $group = $built['group_key'] !== null && $this->groups->isKnownKey($actor->tenantId, $built['group_key']) ? $built['group_key'] : null;

                return $graph + ['description' => $built['description'], 'group_key' => $group] + $base;

            case 'process':
                $source = $this->query->find($actor, (int) ($from['id'] ?? 0));
                [$steps, $edges] = $this->query->graph($source);

                return GraphInput::normalise($steps, $edges) + ['description' => $source->description] + $base;

            case 'import':
                return $this->fromImport($actor, $from, $place, $base);

            default:
                throw new ProcessInvalid('Start from a template, a copy, a pasted list or a blank process.', ['from' => ['Unknown way to start.']]);
        }
    }

    /**
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $place
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function fromImport(Actor $actor, array $from, array $place, array $base): array
    {
        // The pasted words come as `spec` (the key CONTRACT section 4 names, and the one the screen sends) or as `source_text` (what the preview call calls them); the steps a
        // person reviewed after the preview come as `spec: {steps, edges}`.
        $text = $from['source_text'] ?? (is_string($from['spec'] ?? null) ? $from['spec'] : null);
        if (is_string($text) && trim($text) !== '') {
            $read = $this->importer->preview($text, $place['scope_type'], (int) $place['department_id']);
            if (count(array_filter($read['steps'], fn (array $s) => ! in_array($s['step_type'], ['start', 'end'], true))) === 0) {
                throw new ProcessInvalid('No steps were found in that list.', $read['issues']);
            }
            $meta = $read['meta'];

            return GraphInput::normalise($read['steps'], $read['edges']) + [
                'description' => $meta['objective'] === null ? null : PlainText::block($meta['objective'], 5000),
                'canvas_meta' => ['import' => [
                    'source_text' => mb_substr($text, 0, 20000), 'trigger' => $meta['trigger'], 'completion' => $meta['completion'],
                    'preconditions' => $meta['preconditions'], 'inputs' => $meta['inputs'], 'outputs' => $meta['outputs'], 'handoffs' => $meta['handoffs'],
                ]],
                'issues' => $read['issues'],
            ] + $base;
        }

        $spec = $from['spec'] ?? null;
        if (! is_array($spec) || ! is_array($spec['steps'] ?? null) || ! is_array($spec['edges'] ?? null)) {
            throw new ProcessInvalid('Paste a list, or send the steps you reviewed.', ['from' => ['Nothing to import.']]);
        }

        return GraphInput::normalise($spec['steps'], $spec['edges']) + $base;
    }

    // ─── plumbing ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The place a process belongs to, checked against what this organisation has: a module it has switched on, a sub-module of that module, a department of its own.
     *
     * @param  array<string, mixed>  $in
     * @return array{scope_type: string, module_key: ?string, submodule_key: ?string, module_label: ?string, submodule_label: ?string, department_id: int}
     */
    private function place(int $tenant, array $in): array
    {
        $scope = strtolower(trim((string) ($in['scope_type'] ?? '')));
        $none = ['module_key' => null, 'submodule_key' => null, 'module_label' => null, 'submodule_label' => null, 'department_id' => 0];

        switch ($scope) {
            case 'organization':
                return ['scope_type' => 'organization'] + $none;

            case 'module':
                $found = ScopeCatalog::place($tenant, isset($in['module_key']) ? (string) $in['module_key'] : null, isset($in['submodule_key']) ? (string) $in['submodule_key'] : null);
                if ($found === null) {
                    $named = isset($in['submodule_key']) && trim((string) $in['submodule_key']) !== '';
                    throw new ProcessInvalid(
                        $named ? 'That sub-module does not belong to that module.' : 'That module is not available to this organisation.',
                        [$named ? 'submodule_key' : 'module_key' => ['Not available.']]
                    );
                }

                return ['scope_type' => 'module'] + $found + ['department_id' => 0];

            case 'department':
                $departmentId = (int) ($in['department_id'] ?? 0);
                $exists = $departmentId > 0 && DB::table('hrms_departments')->where('id', $departmentId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->exists();
                if (! $exists) {
                    throw new ProcessInvalid('That department does not exist.', ['department_id' => ['Unknown department.']]);
                }

                return ['scope_type' => 'department', 'department_id' => $departmentId] + $none;
        }

        throw new ProcessInvalid('Choose where this process belongs: the whole organisation, a module or a department.', ['scope_type' => ['Required.']]);
    }

    /** A save that names a different place than the process has is refused: moving a process would orphan its runs. Copy it to the new place instead. */
    private function refuseMove(object $process, array $in): void
    {
        $moved = (isset($in['scope_type']) && $in['scope_type'] !== $process->scope_type)
            || (isset($in['department_id']) && (int) $in['department_id'] !== (int) $process->department_id)
            || (isset($in['module_key']) && ModuleKeys::normalise((string) $in['module_key']) !== $process->module_key)
            || (isset($in['submodule_key']) && strtolower(trim((string) $in['submodule_key'])) !== (string) $process->submodule_key);
        if ($moved) {
            throw new ProcessInvalid('Where a process belongs cannot be changed. Copy it to the new place instead.', ['scope_type' => ['Cannot be changed.']]);
        }
    }

    /** @return array{0: string, 1: string}  the new status and the event that says so */
    private function statusChange(object $process, string $want): array
    {
        $want = strtolower(trim($want));

        if ($want === 'archived') {
            return ['archived', 'process.definition.archived'];
        }
        if ($want === 'active') {
            if ($process->status !== 'archived') {
                throw new ProcessInvalid('A process becomes active when it is published.', ['status' => ['Publish it instead.']]);
            }
            if ((int) $process->current_version <= 0) {
                throw new ProcessInvalid('This process was never published. Publish it to make it active.', ['status' => ['Never published.']]);
            }

            return ['active', 'process.definition.updated'];
        }

        throw new ProcessInvalid('A process can be archived, or brought back when it is archived.', ['status' => ['Unknown status.']]);
    }

    private function name(mixed $name): string
    {
        $clean = PlainText::line(is_string($name) ? $name : '', PHP_INT_MAX);
        if ($clean === '') {
            throw new ProcessInvalid('Give the process a name.', ['name' => ['Required.']]);
        }
        if (mb_strlen($clean) > 191) {
            throw new ProcessInvalid('A process name can be at most 191 characters.', ['name' => ['Too long.']]);
        }

        return $clean;
    }

    private function code(mixed $code): ?string
    {
        $clean = PlainText::line(is_scalar($code) ? (string) $code : '', PHP_INT_MAX);
        if ($clean === '') {
            return null;
        }
        if (mb_strlen($clean) > 50) {
            throw new ProcessInvalid('A process code can be at most 50 characters.', ['code' => ['Too long.']]);
        }

        return $clean;
    }

    private function groupKey(int $tenant, mixed $key): string
    {
        $key = is_string($key) ? trim($key) : '';
        if (! $this->groups->isKnownKey($tenant, $key)) {
            throw new ProcessInvalid('Choose a group from the list, or create it first.', ['group_key' => ['Unknown group.']]);
        }

        return $key;
    }

    private function requireEtag(mixed $etag): string
    {
        if (! is_string($etag) || $etag === '') {
            throw new ProcessInvalid('Open the process again before saving it.', ['etag' => ['Required.']]);
        }

        return $etag;
    }

    /** Refuses a save made on top of a newer one. */
    private function assertFresh(object $locked, string $etag): void
    {
        if (! hash_equals($this->query->etag($locked), $etag)) {
            throw new ProcessConflict('Somebody saved this process after you opened it.');
        }
    }

    /** The process row, locked for this transaction (a no-op on the in-memory test database), re-read so everything after is decided on what is really there. */
    private function lock(object $process, int $tenant): object
    {
        return DB::table('department_processes')->where('id', $process->id)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->lockForUpdate()->first()
            ?? throw new ProcessNotFound('That process was not found.');
    }

    /**
     * @param  list<array<string, mixed>>  $steps  already through GraphInput
     * @param  list<array<string, mixed>>  $edges
     */
    private function insertGraph(int $processId, int $tenant, int $actor, array $steps, array $edges): void
    {
        $rows = [];
        foreach ($steps as $step) {
            $rows[] = [
                'process_id' => $processId, 'sub_institute_id' => $tenant, 'node_key' => $step['node_key'], 'step_type' => $step['step_type'], 'title' => $step['title'],
                'description' => $step['description'], 'assignee_type' => $step['assignee_type'], 'assignee_value' => $step['assignee_value'],
                'sla_value' => $step['sla_value'], 'sla_unit' => $step['sla_unit'],
                'linked_sop_id' => $step['linked_sop_id'], 'linked_policy_id' => $step['linked_policy_id'], 'linked_rule_id' => $step['linked_rule_id'],
                'config' => $step['config'] === null ? null : json_encode($step['config']),
                'position_x' => $step['position_x'], 'position_y' => $step['position_y'], 'is_required' => $step['is_required'] ? 1 : 0,
                'created_by' => $actor, 'updated_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('department_process_steps')->insert($chunk);
        }

        $rows = [];
        foreach ($edges as $i => $edge) {
            $rows[] = [
                'process_id' => $processId, 'sub_institute_id' => $tenant, 'source_node_key' => $edge['source_node_key'], 'target_node_key' => $edge['target_node_key'],
                'label' => $edge['label'], 'condition' => ($edge['condition'] ?? null) === null ? null : json_encode($edge['condition']),
                'order' => $edge['order'] ?? $i, 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('department_process_edges')->insert($chunk);
        }
    }

    /**
     * An earlier version's rows back into the live tables. A version is read as it was stored (it may predate this code), so missing fields take their defaults and nothing
     * is re-validated: it was valid when it was published.
     *
     * @param  array{steps: list<array<string, mixed>>, edges: list<array<string, mixed>>}  $snapshot
     */
    private function insertSnapshot(int $processId, int $tenant, int $actor, array $snapshot): void
    {
        $steps = [];
        foreach ($snapshot['steps'] as $step) {
            $steps[] = GraphShape::step([
                'node_key' => (string) $step['node_key'], 'step_type' => (string) $step['step_type'], 'title' => (string) $step['title'], 'description' => $step['description'] ?? null,
                'assignee_type' => $step['assignee_type'] ?? null, 'assignee_value' => $step['assignee_value'] ?? null,
                'sla_value' => $step['sla_value'] ?? null, 'sla_unit' => $step['sla_unit'] ?? null,
                'linked_sop_id' => $step['linked_sop_id'] ?? null, 'linked_policy_id' => $step['linked_policy_id'] ?? null, 'linked_rule_id' => $step['linked_rule_id'] ?? null,
                'is_required' => (bool) ($step['is_required'] ?? true), 'config' => $step['config'] ?? null,
                'position_x' => $step['position_x'] ?? 0, 'position_y' => $step['position_y'] ?? 0,
            ]);
        }
        $edges = [];
        foreach ($snapshot['edges'] as $i => $edge) {
            $edges[] = GraphShape::edge((string) $edge['source_node_key'], (string) $edge['target_node_key'], $edge['label'] ?? null, (int) ($edge['order'] ?? $i), $edge['condition'] ?? null);
        }

        $this->insertGraph($processId, $tenant, $actor, $steps, $edges);
    }

    /** @param  array<string, mixed>  $payload */
    private function emit(Actor $actor, string $type, int $processId, array $payload): void
    {
        try {
            // The facts travel with the event (the Audit Log's own principle: a rename later must not change what an old line says). A person is only ever an id.
            $payload += ['process_id' => $processId, 'process_name' => (string) ($payload['name'] ?? DB::table('department_processes')->where('id', $processId)->value('name'))];
            $this->events->record($type, $actor->tenantId, 'process', $processId, $actor->userId, $payload);
        } catch (\Throwable $e) {
            report($e);   // an audit fault must never undo the change it describes
        }
    }
}
