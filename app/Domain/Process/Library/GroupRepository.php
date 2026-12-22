<?php

namespace App\Domain\Process\Library;

use App\Domain\Process\Scope\ModuleKeys;
use App\Domain\Process\Scope\ScopeCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Process groups: the labels a process is filed under, and the ones an organisation adds for itself (Docs/platform-services/process-builder/CONTRACT.md sections 1 and 5).
 *
 * TWO KINDS, ONE COLUMN. A process's `category` column is an open string. A SYSTEM group is a key of config('department_processes.categories') or of the extra groups in
 * config/process_builder_templates.php: fixed, the same for everybody, never edited here. A CUSTOM group is a row of `process_groups` of ONE organisation, with a key of its own
 * making, `u_<slug>`. The prefix is what keeps an organisation's group from ever being mistaken for (or colliding with) a system key, now or when a system key is added later.
 *
 * A KEY IS NEVER REUSED. `process_groups` is soft-deleted and its UNIQUE key covers deleted rows too, so the key of a deleted group stays taken: a process that still carries it
 * (an archived one, an old version's snapshot) can never be silently re-filed under a different group that happens to pick the same words. Renaming changes the LABEL only.
 */
class GroupRepository
{
    /** The longest label, the column's width. */
    public const LABEL_MAX = 191;

    /** A custom key is `u_` and at most 60 characters of slug, leaving room for a `_2` suffix well inside the column's 100. */
    private const SLUG_MAX = 60;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $systemCache = null;

    /**
     * Every system group, in the order the picker lists them.
     *
     * @return list<array{key: string, label: string, heading: ?string, module_key: ?string, is_custom: bool, id: null}>
     */
    public function systemGroups(): array
    {
        if ($this->systemCache === null) {
            $groups = [];
            foreach ((array) config('department_processes.categories', []) as $category) {
                $groups[(string) $category['key']] = [
                    'id' => null, 'key' => (string) $category['key'], 'label' => (string) $category['label'], 'heading' => $category['group'] ?? null,
                    'module_key' => null, 'is_custom' => false,
                ];
            }
            foreach ((array) config('process_builder_templates.groups', []) as $group) {
                $groups[(string) $group['key']] = [
                    'id' => null, 'key' => (string) $group['key'], 'label' => (string) $group['label'], 'heading' => $group['heading'] ?? null,
                    'module_key' => $group['module'] ?? null, 'is_custom' => false,
                ];
            }
            $this->systemCache = $groups;
        }

        return array_values($this->systemCache);
    }

    /**
     * Everything an organisation can file a process under, with how many of its processes use each. System groups first, then its own.
     *
     * @return list<array<string, mixed>>
     */
    public function all(int $tenant): array
    {
        $used = $this->usage($tenant);
        $groups = [];

        foreach ($this->systemGroups() as $group) {
            $groups[] = $group + ['sort_order' => 0, 'in_use' => $used[$group['key']] ?? 0];
        }
        foreach ($this->customRows($tenant) as $row) {
            $groups[] = $this->present($row, $used[$row->group_key] ?? 0);
        }

        return $groups;
    }

    /** True when a process of this organisation may be filed under the key: a system group, or one of its own custom groups that has not been deleted. */
    public function isKnownKey(int $tenant, ?string $key): bool
    {
        if ($key === null || $key === '') {
            return false;
        }
        $this->systemGroups();
        if (isset($this->systemCache[$key])) {
            return true;
        }

        return DB::table('process_groups')->where('sub_institute_id', $tenant)->where('group_key', $key)->whereNull('deleted_at')->exists();
    }

    /**
     * The words to show for a group key: its system label, or its custom label, or (for a key an old process was filed under by hand) the key itself, because a free-typed
     * category has always been its own label. Null for no group.
     *
     * @param  array<string, array<string, mixed>>|null  $index  the result of `index()`, to ask for many keys with one read
     */
    public function labelFor(int $tenant, ?string $key, ?array $index = null): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }
        $index ??= $this->index($tenant);

        return $index[$key]['label'] ?? $key;
    }

    /**
     * Every group the organisation can see, keyed by its key: the one read behind a list of processes.
     *
     * @return array<string, array<string, mixed>>
     */
    public function index(int $tenant): array
    {
        $index = [];
        $this->systemGroups();
        foreach ($this->systemCache as $key => $group) {
            $index[$key] = $group;
        }
        foreach (DB::table('process_groups')->where('sub_institute_id', $tenant)->get() as $row) {
            // A deleted group still labels the processes that carry its key; it is just no longer offered (`customRows` hides it).
            $index[$row->group_key] = $this->present($row, 0);
        }

        return $index;
    }

    public function find(int $tenant, int $id): ?object
    {
        return DB::table('process_groups')->where('sub_institute_id', $tenant)->where('id', $id)->whereNull('deleted_at')->first();
    }

    /**
     * A new custom group.
     *
     * @return array<string, mixed> the group as `all()` lists it
     */
    public function create(int $tenant, int $actor, string $label, ?string $moduleKey = null): array
    {
        $label = $this->cleanLabel($label);
        $moduleKey = $this->checkModule($tenant, $moduleKey);
        $this->refuseDuplicateLabel($tenant, $label, null);

        for ($attempt = 1; $attempt <= 25; $attempt++) {
            $key = $this->freeKey($tenant, $label, $attempt);
            try {
                $id = (int) DB::table('process_groups')->insertGetId([
                    'sub_institute_id' => $tenant, 'group_key' => $key, 'label' => $label, 'module_key' => $moduleKey, 'sort_order' => 0,
                    'created_by' => $actor, 'updated_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
                ]);

                return $this->present(DB::table('process_groups')->where('id', $id)->first(), 0);
            } catch (QueryException $e) {
                // Two people created a group with the same words at the same moment: the unique key let one in. Take the next free key.
                if (! $this->isDuplicateKey($e)) {
                    throw $e;
                }
            }
        }

        throw new ProcessInvalid('Could not find a free name for this group. Try different words.');
    }

    /**
     * Rename a group, or move it to another module, or both. The KEY never changes: every process filed under it stays filed under it.
     *
     * @param  array{label?: string, module_key?: ?string}  $changes
     * @return array<string, mixed>
     */
    public function update(int $tenant, int $actor, int $id, array $changes): array
    {
        $row = $this->find($tenant, $id) ?? throw new ProcessNotFound('That group was not found.');
        $values = [];

        if (array_key_exists('label', $changes)) {
            $label = $this->cleanLabel((string) $changes['label']);
            $this->refuseDuplicateLabel($tenant, $label, (int) $row->id);
            $values['label'] = $label;
        }
        if (array_key_exists('module_key', $changes)) {
            $values['module_key'] = $this->checkModule($tenant, $changes['module_key'] === null ? null : (string) $changes['module_key']);
        }
        if ($values !== []) {
            DB::table('process_groups')->where('id', $row->id)->update($values + ['updated_by' => $actor, 'updated_at' => now()]);
        }

        return $this->present(DB::table('process_groups')->where('id', $row->id)->first(), $this->usage($tenant)[$row->group_key] ?? 0);
    }

    /** Delete a group nobody uses. The row stays (soft delete) so its key stays taken for ever. */
    public function delete(int $tenant, int $actor, int $id): void
    {
        $row = $this->find($tenant, $id) ?? throw new ProcessNotFound('That group was not found.');

        $inUse = $this->usage($tenant)[$row->group_key] ?? 0;
        if ($inUse > 0) {
            throw new ProcessInvalid(
                'This group is used by ' . $inUse . ($inUse === 1 ? ' process' : ' processes') . '. Move ' . ($inUse === 1 ? 'it' : 'them') . ' to another group first.',
                ['group' => [$inUse]]
            );
        }

        DB::table('process_groups')->where('id', $row->id)->update(['deleted_by' => $actor, 'deleted_at' => now(), 'updated_at' => now()]);
    }

    /** How many of the organisation's processes (not deleted, archived ones included) are filed under each key. @return array<string, int> */
    public function usage(int $tenant): array
    {
        return DB::table('department_processes')
            ->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereNotNull('category')
            ->selectRaw('category, COUNT(*) as n')->groupBy('category')
            ->pluck('n', 'category')->map(fn ($n) => (int) $n)->all();
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function customRows(int $tenant)
    {
        return DB::table('process_groups')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('label')->orderBy('id')->get();
    }

    /** @return array<string, mixed> */
    private function present(object $row, int $inUse): array
    {
        return [
            'id' => (int) $row->id,
            'key' => (string) $row->group_key,
            'label' => (string) $row->label,
            'heading' => null,
            'module_key' => $row->module_key,
            'is_custom' => true,
            'sort_order' => (int) $row->sort_order,
            'in_use' => $inUse,
        ];
    }

    /** Words a person typed, made safe to store and show: no tags, one space between words, within the column. */
    private function cleanLabel(string $label): string
    {
        $clean = PlainText::line($label, PHP_INT_MAX);
        if ($clean === '') {
            throw new ProcessInvalid('Give the group a name.', ['label' => ['Required.']]);
        }
        // Refused, not cut: a name that was shortened behind the person's back is a different name from the one they typed.
        if (mb_strlen($clean) > self::LABEL_MAX) {
            throw new ProcessInvalid('A group name can be at most ' . self::LABEL_MAX . ' characters.', ['label' => ['Too long.']]);
        }

        return $clean;
    }

    /** A group is "about" a module only if the organisation has that module; null means any. */
    private function checkModule(int $tenant, ?string $moduleKey): ?string
    {
        $moduleKey = ModuleKeys::normalise($moduleKey);
        if ($moduleKey === null) {
            return null;
        }
        if (ScopeCatalog::place($tenant, $moduleKey) === null) {
            throw new ProcessInvalid('That module is not available to this organisation.', ['module_key' => ['Unknown module.']]);
        }

        return $moduleKey;
    }

    /** Two groups with the same words in one picker cannot be told apart, whichever kind they are. */
    private function refuseDuplicateLabel(int $tenant, string $label, ?int $exceptId): void
    {
        $needle = mb_strtolower($label);
        foreach ($this->systemGroups() as $group) {
            if (mb_strtolower($group['label']) === $needle) {
                throw new ProcessInvalid('"' . $label . '" is already a built-in group. Choose it from the list.', ['label' => ['Already a built-in group.']]);
            }
        }
        foreach ($this->customRows($tenant) as $row) {
            if ((int) $row->id !== $exceptId && mb_strtolower((string) $row->label) === $needle) {
                throw new ProcessInvalid('You already have a group called "' . $row->label . '".', ['label' => ['Already exists.']]);
            }
        }
    }

    /**
     * `u_` + the label's words. A key is free when no row of this organisation (deleted ones included: that is the point) and no system group has it. Words the slug cannot keep
     * (a script it does not transliterate) fall back to a short fingerprint of the label, so the group still gets a stable key.
     */
    private function freeKey(int $tenant, string $label, int $attempt): string
    {
        $slug = Str::limit(Str::slug($label, '_'), self::SLUG_MAX, '');
        $slug = trim($slug, '_');
        if ($slug === '') {
            $slug = 'g' . substr(sha1($label), 0, 8);
        }

        for ($n = $attempt; ; $n++) {
            $key = 'u_' . $slug . ($n > 1 ? '_' . $n : '');
            if (! DB::table('process_groups')->where('sub_institute_id', $tenant)->where('group_key', $key)->exists()) {
                return $key;
            }
        }
    }

    private function isDuplicateKey(QueryException $e): bool
    {
        $code = (string) ($e->errorInfo[0] ?? $e->getCode());
        $message = $e->getMessage();

        return $code === '23000' || $code === '23505' || str_contains($message, 'UNIQUE constraint failed') || str_contains($message, 'Duplicate entry');
    }
}
