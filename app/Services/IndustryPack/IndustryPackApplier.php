<?php

namespace App\Services\IndustryPack;

use App\Services\Competency\CompetencyTaxonomy;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * COPIES AN INDUSTRY PACK INTO ONE ORGANISATION (industry packs, step 3).
 *
 * ── WHAT THIS REPLACES, AND WHY IT IS NOT THE OLD COPY ─────────────────────
 *
 * Until August 2026 signup copied the whole catalogue into every new organisation: 11,921 rows (276 roles, 5,876 tasks, 98 flat departments in
 * 49 duplicate-name groups) for one employee, joined through another organisation's free-text column, with no preview, no record and no way back.
 * This is the opposite on each count:
 *
 *   - ONE INDUSTRY'S frozen, cleaned, versioned PACK (`industry_packs`), never the catalogue, and only the components somebody ticked.
 *   - A PREVIEW THAT IS THE WRITE: `$dryRun` runs the same code and writes nothing.
 *   - ONE TRANSACTION PER COMPONENT and a ledger row for each (`industry_pack_applications`), so a failure leaves earlier components in place
 *     and a closed browser leaves a state that can be resumed, not half an organisation.
 *   - A MAP of every row it made (`industry_pack_map`, `created` = 1) or only linked (`created` = 0): a re-run changes nothing, a row the
 *     organisation deleted is never brought back, and a run can be taken back by its `run_id` without touching what the organisation made itself.
 *   - A COLLISION IS REPORTED, NEVER MERGED. A role, a competency or a department... see below.
 *
 * ── WHAT COUNTS AS THE SAME THING ──────────────────────────────────────────
 *
 *   departments, skills, KASBA items   are a flat VOCABULARY: a live row with the same name is reused (linked, not copied), so the organisation never
 *                                      ends up with two "Operations". Reported as `existing`.
 *   job roles                          the row that already carries the pack role's `catalogue_jobrole_id` is the same role (provenance, not a guess) and is
 *                                      linked. A role that merely has the same NAME is a COLLISION: it may be a different job, so it is left alone, its tasks,
 *                                      skills and requirements are not added to it, and it is listed.
 *   competencies                       the same CODE or the same NAME is a collision: left alone and listed.
 *   tasks, skill links, requirements   are children. A role that already has children keeps exactly what it has; one with none receives the pack's.
 *
 * ── HOW THE PRODUCT FINDS THE COPIES (so the copies show up where people look) ──
 *
 *   A role's tasks and skill links are found by the role's NAME (text), its department by `department_id` AND the `department` text, its competencies by id,
 *   and the job-opening dropdown by `industries` = the organisation's `institute_type`. So every row sets BOTH the id and the text, and `industries` is the
 *   organisation's own industry. A KASBA item is a tenant-owned library row (`competency_kasba_item.item_id`) AND a label (the AI assessment reads only the
 *   label).
 *
 * The pack content itself is built by {@see PackBuilder}; this class only copies it.
 */
final class IndustryPackApplier
{
    /** The six ticks of the form, in the order they are applied. */
    public const COMPONENTS = ['departments', 'roles', 'tasks', 'skills', 'kasba', 'competencies', 'taxonomy', 'frameworks', 'levels'];

    /** What a component needs before it can be applied. */
    public const NEEDS = ['roles' => ['departments'], 'tasks' => ['roles'], 'competencies' => ['kasba'], 'taxonomy' => ['competencies'], 'frameworks' => ['competencies']];

    private const COLLISION_LIMIT = 50;

    private const ITEM_TABLES = [
        'skill' => 's_users_skills',
        'knowledge' => 's_user_knowledge',
        'ability' => 's_user_ability',
        'attitude' => 's_user_attitude',
        'behaviour' => 's_user_behaviour',
    ];

    public function __construct(private readonly ?string $connection = null)
    {
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    // ── what can be offered ───────────────────────────────────────────────────────────────────────

    /**
     * Every industry of the list with the components its published pack offers (only components with content).
     *
     * @return list<array{industry:string, pack_id:?int, version:?int, components:array<string,int>}>
     */
    public function industries(): array
    {
        $names = [];

        foreach ($this->db()->table('s_industries')->pluck('industries') as $name) {
            $name = PackBuilder::clean($name);

            if (! PackBuilder::isPlaceholder($name)) {
                $names[$name] = true;
            }
        }

        $names = array_keys($names);
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        $out = [];

        foreach ($names as $name) {
            $pack = $this->publishedPack($name);
            $out[] = [
                'industry' => $name,
                'pack_id' => $pack ? (int) $pack->id : null,
                'version' => $pack ? (int) $pack->version : null,
                'components' => $pack ? $this->components($pack) : [],
            ];
        }

        return $out;
    }

    /** The newest PUBLISHED pack of an industry (a draft is never offered), or null. */
    public function publishedPack(string $industry): ?object
    {
        return $this->db()->table('industry_packs')
            ->where('industry', PackBuilder::clean($industry))
            ->where('status', 'published')
            ->orderByDesc('version')
            ->first();
    }

    /**
     * The components a pack offers and how many rows each would add to an empty organisation. A component with nothing in it is absent.
     *
     * @return array<string,int>
     */
    public function components(object $pack): array
    {
        $counts = [
            'departments' => (int) $pack->departments_count,
            'roles' => (int) $pack->roles_count,
            'tasks' => (int) $pack->tasks_count,
            'skills' => (int) $pack->skills_count,
            'kasba' => (int) $pack->items_count,
            'competencies' => (int) $pack->competencies_count,
            'taxonomy' => (int) $pack->taxonomy_count,
            'frameworks' => (int) $pack->frameworks_count,
            'levels' => (int) $pack->levels_count,
        ];

        return array_filter($counts, static fn (int $n) => $n > 0);
    }

    /**
     * Checks a request and returns the components in the order they must be applied.
     *
     * @param  list<string>|string  $requested  component keys, or "all"
     * @return list<string>
     *
     * @throws \InvalidArgumentException  with a message a person can act on
     */
    public function order(int $tenant, object $pack, array|string $requested): array
    {
        $offered = $this->components($pack);

        if ($requested === 'all') {
            $requested = array_keys($offered);
        }

        $requested = array_values(array_unique((array) $requested));

        if ($requested === []) {
            throw new \InvalidArgumentException('The ' . $pack->industry . ' pack has nothing to add.');
        }

        foreach ($requested as $key) {
            if (! in_array($key, self::COMPONENTS, true)) {
                throw new \InvalidArgumentException("\"{$key}\" is not something a pack can add.");
            }

            if (! isset($offered[$key])) {
                throw new \InvalidArgumentException('The ' . $pack->industry . ' pack has nothing to add for "' . $key . '".');
            }
        }

        $ordered = array_values(array_filter(self::COMPONENTS, static fn (string $c) => in_array($c, $requested, true)));

        foreach ($ordered as $key) {
            foreach (self::NEEDS[$key] ?? [] as $need) {
                if (! in_array($need, $ordered, true) && ! $this->alreadyHas($tenant, $need)) {
                    throw new \InvalidArgumentException("\"{$key}\" needs \"{$need}\": tick it too, or add it to this organisation first.");
                }
            }
        }

        return $ordered;
    }

    /** True when the organisation holds what a component adds: a ledger row marked done, or live rows of its own. */
    private function alreadyHas(int $tenant, string $component): bool
    {
        $done = $this->db()->table('industry_pack_applications')
            ->where('sub_institute_id', $tenant)->where('component', $component)->where('status', 'done')->exists();

        if ($done) {
            return true;
        }

        return match ($component) {
            'departments' => $this->live('hrms_departments', $tenant)->exists(),
            'roles' => $this->live('s_user_jobrole', $tenant)->exists(),
            'competencies' => $this->live('competency', $tenant)->exists(),
            'kasba' => collect(self::ITEM_TABLES)->contains(fn (string $table) => $this->live($table, $tenant)->exists()),
            default => false,
        };
    }

    private function live(string $table, int $tenant)
    {
        return $this->db()->table($table)->where('sub_institute_id', $tenant)->whereNull('deleted_at');
    }

    // ── what an organisation has received ─────────────────────────────────────────────────────────

    /**
     * @return array{applied:list<array<string,mixed>>, overall:string}
     */
    public function status(int $tenant, ?object $pack = null): array
    {
        $rows = $this->db()->table('industry_pack_applications')->where('sub_institute_id', $tenant)->get()->keyBy('component');

        $applied = [];

        foreach (self::COMPONENTS as $component) {
            if (! isset($rows[$component])) {
                continue;
            }

            $r = $rows[$component];
            $applied[] = [
                'component' => $component,
                'status' => $r->status,
                'created' => (int) $r->created_count,
                'existing' => (int) $r->existing_count,
                'collisions' => (int) $r->collisions_count,
                'run_id' => $r->run_id,
                'applied_at' => $r->applied_at,
                'error' => $r->error,
            ];
        }

        if ($applied === []) {
            return ['applied' => [], 'overall' => 'none'];
        }

        $wanted = $pack ? array_keys($this->components($pack)) : array_column($applied, 'component');
        $done = array_column(array_filter($applied, static fn (array $a) => $a['status'] === 'done'), 'component');
        $complete = $wanted !== [] && array_diff($wanted, $done) === [];

        return ['applied' => $applied, 'overall' => $complete ? 'complete' : 'partial'];
    }

    /** Overall status of every organisation in one query, for the roster. @return array<int,string> tenant => partial|complete */
    public function overallByTenant(): array
    {
        $out = [];

        foreach ($this->db()->table('industry_pack_applications')->get(['sub_institute_id', 'status']) as $r) {
            $t = (int) $r->sub_institute_id;
            $out[$t] = ($out[$t] ?? 'complete') === 'partial' || $r->status !== 'done' ? 'partial' : 'complete';
        }

        return $out;
    }

    // ── applying ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Applies components, in the order given (use {@see order()}), each in its own transaction. Stops at the first failure.
     * With $dryRun nothing is written, and a component sees the rows an earlier one WOULD have made, so one "all" preview is meaningful for an empty organisation.
     *
     * @param  list<string>  $components
     * @return list<array<string,mixed>>
     */
    public function apply(int $tenant, object $pack, array $components, ?int $actorId, bool $dryRun): array
    {
        $runId = 'ip_' . date('Ymd') . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
        $results = [];
        $s = $this->start($tenant, $pack, $actorId, $dryRun, $runId);

        foreach ($components as $component) {
            if (! $dryRun) {
                // A failed component rolled its map back with it; start from what is really stored.
                $s['map'] = $this->loadMap($tenant);
            }

            $s['pending'] = [];

            try {
                $work = function () use (&$s, $component): array {
                    $result = $this->{'do' . ucfirst($component)}($s);
                    $this->flushMap($s);

                    return $result;
                };
                $r = $dryRun ? $work() : $this->db()->transaction($work);
                $status = $dryRun ? 'dry_run' : 'done';
                $error = null;
            } catch (\Throwable $e) {
                $r = ['created' => 0, 'existing' => 0, 'collisions' => [], 'notes' => []];
                $status = 'failed';
                $error = mb_substr($e->getMessage(), 0, 480);
                report($e);
            }

            $collisions = $r['collisions'];
            $results[] = [
                'component' => $component,
                'status' => $status,
                'created' => (int) $r['created'],
                'existing' => (int) $r['existing'],
                'collisions' => array_slice($collisions, 0, self::COLLISION_LIMIT),
                'collisions_total' => count($collisions),
                'run_id' => $runId,
                'notes' => array_values($r['notes']),
                'error' => $error,
            ];

            if (! $dryRun) {
                $this->record($tenant, $pack, $component, $status === 'done' ? 'done' : 'failed', $r, $runId, $error, $actorId);
            }

            if ($status === 'failed') {
                break;
            }
        }

        return $results;
    }

    /** @return array<string,mixed> */
    private function start(int $tenant, object $pack, ?int $actorId, bool $dryRun, string $runId): array
    {
        $org = $this->db()->table('school_setup')->where('id', $tenant)->first(['id', 'institute_type']);
        $type = PackBuilder::clean($org->institute_type ?? '');

        return [
            'tenant' => $tenant, 'pack' => $pack, 'actor' => $actorId, 'dry' => $dryRun, 'run' => $runId, 'now' => now(),
            // `industries` on a role must equal the organisation's own industry; an organisation with none takes the pack's.
            'industry' => $type !== '' ? $type : (string) $pack->industry,
            'fillIndustry' => $type === '',
            'map' => $this->loadMap($tenant), 'virtual' => 0, 'cache' => [], 'pending' => [],
        ];
    }

    /** @return array<string, array<string, array{id:int, created:int}>> */
    private function loadMap(int $tenant): array
    {
        $map = [];

        foreach ($this->db()->table('industry_pack_map')->where('sub_institute_id', $tenant)->get(['entity', 'pack_ref', 'new_id', 'created']) as $r) {
            $map[$r->entity][$r->pack_ref] = ['id' => (int) $r->new_id, 'created' => (int) $r->created];
        }

        return $map;
    }

    /** Remember (and, unless a dry run, store) where a pack row went. */
    private function link(array &$s, string $entity, string $ref, string $table, int $id, int $created): void
    {
        $s['map'][$entity][$ref] = ['id' => $id, 'created' => $created];

        if ($s['dry']) {
            return;
        }

        // Written in one go by flushMap(): one INSERT per row would cost a round trip each on a remote database.
        $s['pending'][] = [
            'sub_institute_id' => $s['tenant'], 'pack_id' => $s['pack']->id, 'entity' => $entity, 'pack_ref' => $ref,
            'new_table' => $table, 'new_id' => $id, 'created' => $created, 'run_id' => $s['run'], 'created_at' => $s['now'],
        ];
    }

    /** Store the map rows a component collected. Called inside that component's transaction, so the map and the rows it describes commit or roll back together. */
    private function flushMap(array &$s): void
    {
        foreach (array_chunk($s['pending'], 500) as $chunk) {
            $this->db()->table('industry_pack_map')->insertOrIgnore($chunk);
        }

        $s['pending'] = [];
    }

    /** @return int a number no real row has, for a dry run */
    private function virtual(array &$s): int
    {
        return -(++$s['virtual']);
    }

    /**
     * One distinct virtual id for each key of $rows. A plain loop on purpose: an arrow function captures $s by value, so every call would start the count again at -1
     * and a department, a role and a competency of one preview would share an id.
     *
     * @param  array<string,mixed>  $rows
     * @return array<string,int>
     */
    private function virtualIds(array &$s, array $rows): array
    {
        $ids = [];

        foreach (array_keys($rows) as $ref) {
            $ids[$ref] = $this->virtual($s);
        }

        return $ids;
    }

    /** @param  array<string,mixed>  $r */
    private function record(int $tenant, object $pack, string $component, string $status, array $r, string $runId, ?string $error, ?int $actorId): void
    {
        $now = now();
        $values = [
            'pack_id' => $pack->id, 'status' => $status, 'created_count' => (int) $r['created'], 'existing_count' => (int) $r['existing'],
            'collisions_count' => count($r['collisions']), 'run_id' => $runId, 'error' => $error, 'actor_id' => $actorId,
            'applied_at' => $now, 'updated_at' => $now,
        ];
        $key = ['sub_institute_id' => $tenant, 'component' => $component];

        if ($this->db()->table('industry_pack_applications')->where($key)->exists()) {
            $this->db()->table('industry_pack_applications')->where($key)->update($values);
        } else {
            $this->db()->table('industry_pack_applications')->insert(array_merge($key, $values, ['created_at' => $now]));
        }
    }

    /** Insert rows in chunks of 500 and give back the id of every row inserted for this tenant, as [key column value => id]. */
    private function insertFetch(string $table, array $rows, int $tenant, string $keyColumn, callable $keyOf): array
    {
        $found = [];

        foreach (array_chunk($rows, 500) as $chunk) {
            $before = (int) ($this->db()->table($table)->max('id') ?? 0);
            $this->db()->table($table)->insert($chunk);

            foreach ($this->db()->table($table)->where('sub_institute_id', $tenant)->where('id', '>', $before)->get(['id', $keyColumn]) as $r) {
                $found[$keyOf($r->{$keyColumn})] = (int) $r->id;
            }
        }

        return $found;
    }

    private function collision(array &$list, string $name, string $reason): void
    {
        $list[] = ['name' => $name, 'reason' => $reason];
    }

    // ── 1. departments ────────────────────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function doDepartments(array &$s): array
    {
        $created = $existing = 0;
        $mine = $this->tenantDepartments($s);
        $base = (int) ($this->db()->table('hrms_departments')->where('sub_institute_id', $s['tenant'])->max('sort_order') ?? 0);
        $new = [];

        foreach ($this->db()->table('industry_pack_departments')->where('pack_id', $s['pack']->id)->orderBy('sort_order')->get() as $d) {
            if (isset($s['map']['department'][$d->ref])) {
                $existing++;

                continue;
            }

            $key = PackBuilder::norm($d->name);

            if (isset($mine[$key])) {
                $this->link($s, 'department', $d->ref, 'hrms_departments', $mine[$key], 0);
                $existing++;

                continue;
            }

            $new[$d->ref] = [
                'department' => $d->name, 'parent_id' => 0, 'status' => 1, 'is_calculated' => 0, 'sort_order' => $base + (int) $d->sort_order,
                'sub_institute_id' => $s['tenant'], 'created_by' => $s['actor'], 'created_at' => $s['now'], 'updated_at' => $s['now'],
            ];
        }

        if ($new !== []) {
            if ($s['dry']) {
                $ids = $this->virtualIds($s, $new);
            } else {
                $byName = $this->insertFetch('hrms_departments', array_values($new), $s['tenant'], 'department', static fn ($n) => PackBuilder::norm($n));
                $ids = [];

                foreach ($new as $ref => $row) {
                    $ids[$ref] = $byName[PackBuilder::norm($row['department'])] ?? 0;
                }
            }

            foreach ($ids as $ref => $id) {
                if ($id === 0) {
                    throw new \RuntimeException('A department was written but its id could not be read back.');
                }

                $this->link($s, 'department', $ref, 'hrms_departments', $id, 1);
                $created++;
            }
        }

        return ['created' => $created, 'existing' => $existing, 'collisions' => [], 'notes' => []];
    }

    /** @return array<string,int> normalised name => id of the live departments of the organisation (the lowest id wins) */
    private function tenantDepartments(array $s): array
    {
        $out = [];

        foreach ($this->live('hrms_departments', $s['tenant'])->orderBy('id')->get(['id', 'department']) as $r) {
            $out[PackBuilder::norm($r->department)] ??= (int) $r->id;
        }

        return $out;
    }

    /** The organisation's department for a pack department ref: from the map, else by name; null when it has none. */
    private function departmentId(array &$s, ?string $ref): ?int
    {
        if ($ref === null || $ref === '') {
            return null;
        }

        if (isset($s['map']['department'][$ref])) {
            return $s['map']['department'][$ref]['id'];
        }

        $name = $this->db()->table('industry_pack_departments')->where('pack_id', $s['pack']->id)->where('ref', $ref)->value('name');
        $id = $name !== null ? ($this->tenantDepartments($s)[PackBuilder::norm($name)] ?? null) : null;

        if ($id !== null) {
            $this->link($s, 'department', $ref, 'hrms_departments', $id, 0);
        }

        return $id;
    }

    // ── 2. job roles ──────────────────────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function doRoles(array &$s): array
    {
        $created = $existing = 0;
        $collisions = [];
        $notes = [];
        $byCatalogue = [];
        $byName = [];

        foreach ($this->live('s_user_jobrole', $s['tenant'])->orderBy('id')->get(['id', 'jobrole', 'catalogue_jobrole_id']) as $r) {
            if ($r->catalogue_jobrole_id) {
                $byCatalogue[(int) $r->catalogue_jobrole_id] ??= (int) $r->id;
            }

            $byName[PackBuilder::norm($r->jobrole)] ??= (int) $r->id;
        }

        $new = [];
        $noDepartment = 0;

        // The "responsibilities" field is empty in every organisation of the product and the catalogue has no such column; the nearest thing it holds is the role's critical work functions
        // (what the role detail already groups the tasks under). Written only on a role the pack creates, never on one the organisation already had.
        $responsibilities = [];

        foreach ($this->db()->table('industry_pack_tasks')->where('pack_id', $s['pack']->id)->whereNotNull('critical_work_function')->orderBy('id')->get(['role_ref', 'critical_work_function']) as $t) {
            $responsibilities[$t->role_ref][PackBuilder::norm($t->critical_work_function)] ??= $t->critical_work_function;
        }

        foreach ($this->db()->table('industry_pack_roles')->where('pack_id', $s['pack']->id)->orderBy('id')->get() as $r) {
            if (isset($s['map']['role'][$r->ref])) {
                $existing++;

                continue;
            }

            if ($r->catalogue_jobrole_id && isset($byCatalogue[(int) $r->catalogue_jobrole_id])) {
                $this->link($s, 'role', $r->ref, 's_user_jobrole', $byCatalogue[(int) $r->catalogue_jobrole_id], 0);
                $existing++;

                continue;
            }

            if (isset($byName[PackBuilder::norm($r->jobrole)])) {
                $this->collision($collisions, $r->jobrole, 'a job role with this name already exists in this organisation');

                continue;
            }

            $departmentId = $this->departmentId($s, $r->department_ref);

            if ($departmentId === null) {
                $noDepartment++;

                continue;
            }

            $deptName = $this->departmentName($s, $r->department_ref);
            $new[$r->ref] = [
                'industries' => $s['industry'], 'department' => $deptName, 'sub_department' => $r->track, 'department_id' => $departmentId > 0 ? $departmentId : null,
                'jobrole' => $r->jobrole, 'description' => $r->description, 'jobrole_category' => $r->jobrole_category,
                'performance_expectation' => $r->performance_expectation, 'related_jobrole' => $r->related_jobrole,
                'education' => $r->education, 'experience' => $r->experience, 'training' => $r->training, 'status' => 'Active',
                'responsibilities' => isset($responsibilities[$r->ref]) ? implode("\n", array_values($responsibilities[$r->ref])) : null,
                'sub_institute_id' => $s['tenant'], 'created_by' => $s['actor'], 'catalogue_jobrole_id' => $r->catalogue_jobrole_id,
                'created_at' => $s['now'], 'updated_at' => $s['now'],
            ];
        }

        if ($noDepartment > 0) {
            $notes[] = $noDepartment . ' job role(s) were not added because their department is not in this organisation yet.';
        }

        if ($new !== []) {
            if ($s['dry']) {
                $ids = $this->virtualIds($s, $new);
            } else {
                $byCat = $this->insertFetch('s_user_jobrole', array_values($new), $s['tenant'], 'catalogue_jobrole_id', static fn ($c) => (int) $c);
                $ids = [];

                foreach ($new as $ref => $row) {
                    $ids[$ref] = $byCat[(int) $row['catalogue_jobrole_id']] ?? 0;
                }
            }

            foreach ($ids as $ref => $id) {
                if ($id === 0) {
                    throw new \RuntimeException('A job role was written but its id could not be read back.');
                }

                $this->link($s, 'role', $ref, 's_user_jobrole', $id, 1);
                $created++;
            }
        }

        if ($s['fillIndustry'] && ! $s['dry']) {
            $this->fillIndustry($s, $notes);
        }

        return ['created' => $created, 'existing' => $existing, 'collisions' => $collisions, 'notes' => $notes];
    }

    private function departmentName(array $s, ?string $ref): ?string
    {
        return $this->db()->table('industry_pack_departments')->where('pack_id', $s['pack']->id)->where('ref', $ref)->value('name');
    }

    /** An organisation with no industry of its own takes the pack's, so its roles appear in the job-opening dropdown; one that has an industry is never changed. */
    private function fillIndustry(array &$s, array &$notes): void
    {
        $industry = (string) $s['pack']->industry;
        $this->db()->table('school_setup')->where('id', $s['tenant'])->where(fn ($q) => $q->whereNull('institute_type')->orWhere('institute_type', ''))->update(['institute_type' => $industry]);
        $this->db()->table('org_details')->where('sub_institute_id', $s['tenant'])->where(fn ($q) => $q->whereNull('industry')->orWhere('industry', ''))->update(['industry' => $industry]);
        $notes[] = 'The organisation had no industry set, so it now reads "' . $industry . '".';
        $s['fillIndustry'] = false;
    }

    // ── 3. tasks ──────────────────────────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function doTasks(array &$s): array
    {
        $created = $existing = 0;
        $notes = [];
        $roleIds = [];

        foreach ($s['map']['role'] ?? [] as $ref => $m) {
            $roleIds[$ref] = $m['id'];
        }

        $real = array_values(array_filter($roleIds, static fn (int $id) => $id > 0));
        $haveTasks = $real === [] ? [] : array_flip($this->live('s_user_jobrole_task', $s['tenant'])->whereIn('jobrole_id', $real)->distinct()->pluck('jobrole_id')->map(fn ($v) => (int) $v)->all());
        $names = $this->roleNames($s, $roleIds);
        $rows = [];
        $perRole = [];
        $notMapped = 0;

        foreach ($this->db()->table('industry_pack_tasks')->where('pack_id', $s['pack']->id)->orderBy('id')->cursor() as $t) {
            $id = $roleIds[$t->role_ref] ?? null;

            if ($id === null) {
                $notMapped++;

                continue;
            }

            if (isset($haveTasks[$id])) {
                $existing++;

                continue;
            }

            $perRole[$t->role_ref] = true;
            $created++;

            if (! $s['dry']) {
                $rows[] = [
                    'sector' => $t->sector, 'track' => $t->track, 'jobrole' => $names[$t->role_ref] ?? '', 'critical_work_function' => $t->critical_work_function,
                    'task' => $t->task, 'task_type' => $t->task_type, 'jobrole_id' => $id, 'catalogue_task_id' => $t->catalogue_task_id,
                    'sub_institute_id' => $s['tenant'], 'created_by' => $s['actor'], 'created_at' => $s['now'], 'updated_at' => $s['now'],
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $this->db()->table('s_user_jobrole_task')->insert($chunk);
        }

        foreach (array_keys($perRole) as $ref) {
            $this->link($s, 'task_set', $ref, 's_user_jobrole_task', $roleIds[$ref], 1);
        }

        if ($notMapped > 0) {
            $notes[] = $notMapped . ' task(s) were not added because their job role is not in this organisation.';
        }

        return ['created' => $created, 'existing' => $existing, 'collisions' => [], 'notes' => $notes];
    }

    /**
     * The organisation's own name for each mapped role (it may differ in case or spacing from the pack's), by pack role ref.
     *
     * @param  array<string,int>  $roleIds
     * @return array<string,string>
     */
    private function roleNames(array $s, array $roleIds): array
    {
        $packNames = $this->db()->table('industry_pack_roles')->where('pack_id', $s['pack']->id)->pluck('jobrole', 'ref')->all();
        $real = array_values(array_filter($roleIds, static fn (int $id) => $id > 0));
        $own = $real === [] ? [] : $this->db()->table('s_user_jobrole')->whereIn('id', $real)->pluck('jobrole', 'id')->all();
        $out = [];

        foreach ($roleIds as $ref => $id) {
            $out[$ref] = $own[$id] ?? $packNames[$ref] ?? '';
        }

        return $out;
    }

    // ── 4. skills, and which role needs which ─────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function doSkills(array &$s): array
    {
        $created = $existing = 0;
        $notes = [];
        $index = $this->skillIndex($s);
        $new = [];

        foreach ($this->db()->table('industry_pack_skills')->where('pack_id', $s['pack']->id)->orderBy('id')->get() as $k) {
            if (isset($s['map']['skill'][$k->ref])) {
                $existing++;

                continue;
            }

            $hit = ($k->catalogue_skill_id && isset($index['cat'][(int) $k->catalogue_skill_id])) ? $index['cat'][(int) $k->catalogue_skill_id] : ($index['title'][PackBuilder::norm($k->title)] ?? null);

            if ($hit !== null) {
                $this->link($s, 'skill', $k->ref, 's_users_skills', $hit, 0);
                $existing++;

                continue;
            }

            $new[$k->ref] = [
                'category' => $k->category, 'sub_category' => $k->sub_category, 'micro_category' => $k->micro_category, 'skill_code' => $k->skill_code,
                'title' => $k->title, 'description' => $k->description, 'status' => 'Active', 'sub_institute_id' => $s['tenant'], 'created_by' => $s['actor'],
                'catalogue_skill_id' => $k->catalogue_skill_id, 'created_at' => $s['now'], 'updated_at' => $s['now'],
            ];
        }

        $created += $this->createSkills($s, $new);

        // The role -> skill links: only for roles this organisation has, and only for a role that has none yet.
        $linked = $this->doRoleSkillLinks($s, $notes);

        // `created` counts the SKILLS, the number the form showed beside the tick; the links are children and are said in a sentence.
        if ($linked['created'] > 0) {
            $notes[] = number_format($linked['created']) . ' skill link(s) between job roles and skills were added.';
        }

        return ['created' => $created, 'existing' => $existing, 'collisions' => [], 'notes' => $notes];
    }

    /**
     * Writes new skill rows and maps them. @param array<string,array<string,mixed>> $new pack ref => row
     */
    private function createSkills(array &$s, array $new): int
    {
        if ($new === []) {
            return 0;
        }

        if ($s['dry']) {
            $ids = $this->virtualIds($s, $new);
        } else {
            $byTitle = $this->insertFetch('s_users_skills', array_values($new), $s['tenant'], 'title', static fn ($t) => PackBuilder::norm($t));
            $ids = [];

            foreach ($new as $ref => $row) {
                $ids[$ref] = $byTitle[PackBuilder::norm($row['title'])] ?? 0;
            }
        }

        foreach ($ids as $ref => $id) {
            if ($id === 0) {
                throw new \RuntimeException('A skill was written but its id could not be read back.');
            }

            $this->link($s, 'skill', $ref, 's_users_skills', $id, 1);
            $s['cache']['skills']['title'][PackBuilder::norm($new[$ref]['title'])] = $id;
        }

        return count($new);
    }

    /** @return array{title:array<string,int>, cat:array<int,int>} the organisation's live skills by normalised title and by catalogue id (the lowest id wins) */
    private function skillIndex(array &$s): array
    {
        if (isset($s['cache']['skills'])) {
            return $s['cache']['skills'];
        }

        $title = [];
        $cat = [];

        foreach ($this->live('s_users_skills', $s['tenant'])->orderBy('id')->get(['id', 'title', 'catalogue_skill_id']) as $r) {
            $title[PackBuilder::norm($r->title)] ??= (int) $r->id;

            if ($r->catalogue_skill_id) {
                $cat[(int) $r->catalogue_skill_id] ??= (int) $r->id;
            }
        }

        return $s['cache']['skills'] = ['title' => $title, 'cat' => $cat];
    }

    /** @return array{created:int, existing:int} */
    private function doRoleSkillLinks(array &$s, array &$notes): array
    {
        $roleIds = [];

        foreach ($s['map']['role'] ?? [] as $ref => $m) {
            $roleIds[$ref] = $m['id'];
        }

        $real = array_values(array_filter($roleIds, static fn (int $id) => $id > 0));
        $have = $real === [] ? [] : array_flip($this->live('s_user_skill_jobrole', $s['tenant'])->whereIn('jobrole_id', $real)->distinct()->pluck('jobrole_id')->map(fn ($v) => (int) $v)->all());
        $names = $this->roleNames($s, $roleIds);
        $skillTitle = $this->db()->table('industry_pack_skills')->where('pack_id', $s['pack']->id)->pluck('title', 'ref')->all();
        $created = $existing = $noRole = $noSkill = 0;
        $rows = [];
        $reference = [];
        $perRole = [];

        foreach ($this->db()->table('industry_pack_role_skills')->where('pack_id', $s['pack']->id)->orderBy('id')->cursor() as $l) {
            $roleId = $roleIds[$l->role_ref] ?? null;

            if ($roleId === null) {
                $noRole++;

                continue;
            }

            $skillId = $s['map']['skill'][$l->skill_ref]['id'] ?? null;

            if ($skillId === null) {
                $noSkill++;

                continue;
            }

            if (isset($have[$roleId])) {
                $existing++;

                continue;
            }

            $created++;
            $perRole[$l->role_ref] = true;

            if ($s['dry']) {
                continue;
            }

            $rows[] = [
                'sector' => $l->sector, 'track' => $l->track, 'jobrole' => $names[$l->role_ref] ?? '', 'skill' => $skillTitle[$l->skill_ref] ?? $l->skill, 'type' => $l->type,
                'proficiency_level' => $l->proficiency_level, 'skill_code' => $l->skill_code, 'jobrole_id' => $roleId, 'skill_id' => $skillId,
                'sub_institute_id' => $s['tenant'], 'created_by' => $s['actor'], 'created_at' => $s['now'], 'updated_at' => $s['now'],
            ];

            // The employee's "job role skills" tab reads the id table first: a numeric level 1-6 (6 counts as 5); a word for a level stays in the text row only.
            if ($l->proficiency_level !== null && ctype_digit((string) $l->proficiency_level) && (int) $l->proficiency_level >= 1) {
                $key = $roleId . ':' . $skillId;
                $level = min(5, (int) $l->proficiency_level);
                $reference[$key] = ['jobrole_id' => $roleId, 'skill_item_id' => $skillId, 'required_level' => max($level, $reference[$key]['required_level'] ?? 0)];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $this->db()->table('s_user_skill_jobrole')->insert($chunk);
        }

        $refRows = [];

        foreach ($reference as $r) {
            $refRows[] = $r + ['sub_institute_id' => $s['tenant'], 'source_framework' => null, 'source_code' => null, 'run_id' => $s['run'], 'created_at' => $s['now'], 'updated_at' => $s['now']];
        }

        foreach (array_chunk($refRows, 500) as $chunk) {
            $this->db()->table('role_skill_reference')->insertOrIgnore($chunk);
        }

        foreach (array_keys($perRole) as $ref) {
            $this->link($s, 'link_set', $ref, 's_user_skill_jobrole', $roleIds[$ref], 1);
        }

        if ($noRole > 0) {
            $notes[] = $noRole . ' skill link(s) were not added because their job role is not in this organisation.';
        }

        if ($noSkill > 0) {
            $notes[] = $noSkill . ' skill link(s) were not added because the skill is not in this organisation.';
        }

        return ['created' => $created, 'existing' => $existing];
    }

    // ── 5. KASBA items ────────────────────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function doKasba(array &$s): array
    {
        $created = $existing = 0;
        $new = [];   // type => [ref => row]

        foreach ($this->db()->table('industry_pack_items')->where('pack_id', $s['pack']->id)->orderBy('id')->get() as $i) {
            if (isset($s['map']['item'][$i->ref])) {
                $existing++;

                continue;
            }

            $hit = $this->itemByTitle($s, $i->kasba_type, $i->title);

            if ($hit !== null) {
                $this->link($s, 'item', $i->ref, self::ITEM_TABLES[$i->kasba_type], $hit, 0);
                $existing++;

                continue;
            }

            $new[$i->kasba_type][$i->ref] = $this->itemRow($s, $i->kasba_type, $i->title, $i->description);
        }

        foreach ($new as $type => $rows) {
            $table = self::ITEM_TABLES[$type];

            if ($s['dry']) {
                $ids = $this->virtualIds($s, $rows);
            } else {
                $byTitle = $this->insertFetch($table, array_values($rows), $s['tenant'], 'title', static fn ($t) => PackBuilder::norm($t));
                $ids = [];

                foreach ($rows as $ref => $row) {
                    $ids[$ref] = $byTitle[PackBuilder::norm($row['title'])] ?? 0;
                }
            }

            foreach ($ids as $ref => $id) {
                if ($id === 0) {
                    throw new \RuntimeException('An item was written but its id could not be read back.');
                }

                $this->link($s, 'item', $ref, $table, $id, 1);
                $this->rememberItem($s, $type, $rows[$ref]['title'], $id);
                $created++;
            }
        }

        return ['created' => $created, 'existing' => $existing, 'collisions' => [], 'notes' => []];
    }

    /** @return array<string,mixed> */
    private function itemRow(array $s, string $type, string $title, ?string $description): array
    {
        $row = ['title' => $title, 'description' => $description, 'sub_institute_id' => $s['tenant'], 'created_by' => $s['actor'], 'created_at' => $s['now'], 'updated_at' => $s['now']];

        return $type === 'skill' ? $row + ['status' => 'Active'] : $row;
    }

    /** The id of a live library row of the organisation with this title, for a KASBA type. */
    private function itemByTitle(array &$s, string $type, string $title): ?int
    {
        $key = PackBuilder::norm($title);

        if ($type === 'skill') {
            return $this->skillIndex($s)['title'][$key] ?? null;
        }

        if (! isset($s['cache']['items'][$type])) {
            $s['cache']['items'][$type] = [];

            foreach ($this->live(self::ITEM_TABLES[$type], $s['tenant'])->orderBy('id')->get(['id', 'title']) as $r) {
                $s['cache']['items'][$type][PackBuilder::norm($r->title)] ??= (int) $r->id;
            }
        }

        return $s['cache']['items'][$type][$key] ?? null;
    }

    private function rememberItem(array &$s, string $type, string $title, int $id): void
    {
        $key = PackBuilder::norm($title);

        if ($type === 'skill') {
            $this->skillIndex($s);
            $s['cache']['skills']['title'][$key] ??= $id;
        } else {
            $s['cache']['items'][$type][$key] ??= $id;
        }
    }

    /**
     * The organisation's library row for a KASBA item (skill, knowledge, ability, attitude or behaviour): from the map, else a live row with the same title,
     * else a new one. Used by the items component and by competencies, so a competency never ends up with a label-only item.
     */
    private function ensureItem(array &$s, string $ref, string $type, string $title, ?string $description): ?int
    {
        if (isset($s['map']['item'][$ref])) {
            return $s['map']['item'][$ref]['id'];
        }

        $table = self::ITEM_TABLES[$type];
        $hit = $this->itemByTitle($s, $type, $title);

        if ($hit !== null) {
            $this->link($s, 'item', $ref, $table, $hit, 0);

            return $hit;
        }

        $id = $s['dry'] ? $this->virtual($s) : (int) $this->db()->table($table)->insertGetId($this->itemRow($s, $type, $title, $description));
        $this->rememberItem($s, $type, $title, $id);
        $this->link($s, 'item', $ref, $table, $id, 1);

        return $id;
    }

    // ── 6. competencies, and what each role requires ──────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function doCompetencies(array &$s): array
    {
        $created = $existing = 0;
        $collisions = [];
        $notes = [];
        $codes = [];
        $names = [];

        foreach ($this->live('competency', $s['tenant'])->get(['id', 'code', 'name']) as $c) {
            $codes[PackBuilder::norm($c->code)] = (int) $c->id;
            $names[PackBuilder::norm($c->name)] = (int) $c->id;
        }

        $items = $this->db()->table('industry_pack_items')->where('pack_id', $s['pack']->id)->get()->keyBy('ref');
        $itemsOf = $this->db()->table('industry_pack_competency_items')->where('pack_id', $s['pack']->id)->orderBy('id')->get()->groupBy('competency_code');
        $levelsOf = $this->db()->table('industry_pack_competency_levels')->where('pack_id', $s['pack']->id)->orderBy('level')->get()->groupBy('competency_code');
        $itemRows = [];
        $levelRows = [];

        foreach ($this->db()->table('industry_pack_competencies')->where('pack_id', $s['pack']->id)->orderBy('id')->get() as $c) {
            if (isset($s['map']['competency'][$c->code])) {
                $existing++;

                continue;
            }

            if (isset($codes[PackBuilder::norm($c->code)]) || isset($names[PackBuilder::norm($c->name)])) {
                $this->collision($collisions, $c->code . ' ' . $c->name, 'a competency with this code or name already exists in this organisation');

                continue;
            }

            $id = $s['dry'] ? $this->virtual($s) : (int) $this->db()->table('competency')->insertGetId([
                'sub_institute_id' => $s['tenant'], 'code' => $c->code, 'name' => $c->name, 'description' => $c->description,
                'competency_type' => $c->competency_type, 'criticality' => $c->criticality, 'requires_assessment' => (int) $c->requires_assessment,
                'status' => 'active', 'approve_status' => 'Approved', 'version' => 1, 'created_by' => $s['actor'],
                'created_at' => $s['now'], 'updated_at' => $s['now'],
            ]);
            $this->link($s, 'competency', $c->code, 'competency', $id, 1);
            $created++;

            $seen = [];

            foreach ($itemsOf[$c->code] ?? [] as $ci) {
                $item = $items[$ci->item_ref] ?? null;
                $itemId = $item ? $this->ensureItem($s, $item->ref, $item->kasba_type, $item->title, $item->description) : null;
                $dedupe = $ci->kasba_type . ':' . ($itemId ?? $ci->item_label);

                if (isset($seen[$dedupe])) {
                    continue;
                }

                $seen[$dedupe] = true;
                $itemRows[] = [
                    'sub_institute_id' => $s['tenant'], 'competency_id' => $id, 'kasba_type' => $ci->kasba_type, 'item_id' => $itemId, 'item_label' => $ci->item_label,
                    'weight' => $ci->weight ?? 1, 'created_at' => $s['now'], 'updated_at' => $s['now'],
                ];
            }

            foreach ($levelsOf[$c->code] ?? [] as $lv) {
                $levelRows[] = [
                    'sub_institute_id' => $s['tenant'], 'competency_id' => $id, 'level' => $lv->level, 'descriptor' => $lv->descriptor, 'indicators' => $lv->indicators,
                    'created_by' => $s['actor'], 'created_at' => $s['now'], 'updated_at' => $s['now'],
                ];
            }
        }

        if (! $s['dry']) {
            foreach (array_chunk($itemRows, 500) as $chunk) {
                $this->db()->table('competency_kasba_item')->insert($chunk);
            }

            foreach (array_chunk($levelRows, 500) as $chunk) {
                $this->db()->table('competency_proficiency_levels')->insert($chunk);
            }
        }

        $req = $this->doRequirements($s, $notes);

        // `created` counts the COMPETENCIES (the number beside the tick); what each role requires is a child and is said in a sentence.
        if ($req['created'] > 0) {
            $notes[] = number_format($req['created']) . ' requirement(s) saying which job role needs which competency were added.';
        }

        return ['created' => $created, 'existing' => $existing, 'collisions' => $collisions, 'notes' => $notes];
    }

    /**
     * What each role requires. A competency that already has requirement rows keeps exactly what it has; one with none receives the pack's.
     * A role is the organisation's role the pack role was mapped to, else a live role of the same name.
     *
     * @return array{created:int, existing:int}
     */
    private function doRequirements(array &$s, array &$notes): array
    {
        $compIds = [];

        foreach ($s['map']['competency'] ?? [] as $code => $m) {
            $compIds[$code] = $m['id'];
        }

        $real = array_values(array_filter($compIds, static fn (int $id) => $id > 0));
        $have = $real === [] ? [] : array_flip($this->db()->table('jobrole_competency_map')->where('sub_institute_id', $s['tenant'])->whereIn('competency_id', $real)->distinct()->pluck('competency_id')->map(fn ($v) => (int) $v)->all());
        $packRoleName = $this->db()->table('industry_pack_roles')->where('pack_id', $s['pack']->id)->pluck('jobrole', 'ref')->all();
        $byName = [];

        foreach ($this->live('s_user_jobrole', $s['tenant'])->orderBy('id')->get(['id', 'jobrole']) as $r) {
            $byName[PackBuilder::norm($r->jobrole)] ??= (int) $r->id;
        }

        $rows = [];
        $created = $existing = $noRole = 0;
        $pairs = [];

        foreach ($this->db()->table('industry_pack_role_competencies')->where('pack_id', $s['pack']->id)->orderBy('id')->cursor() as $q) {
            $competencyId = $compIds[$q->competency_code] ?? null;

            if ($competencyId === null) {
                continue;
            }

            if (isset($have[$competencyId])) {
                $existing++;

                continue;
            }

            $roleId = $s['map']['role'][$q->role_ref]['id'] ?? ($byName[PackBuilder::norm($packRoleName[$q->role_ref] ?? '')] ?? null);

            if ($roleId === null) {
                $noRole++;

                continue;
            }

            if (isset($pairs[$roleId . ':' . $competencyId])) {
                continue;
            }

            $pairs[$roleId . ':' . $competencyId] = true;
            $created++;
            $rows[] = [
                'sub_institute_id' => $s['tenant'], 'jobrole_id' => $roleId, 'competency_id' => $competencyId, 'required_proficiency' => $q->required_proficiency,
                'is_mandatory' => (int) $q->is_mandatory, 'remediation_days' => $q->remediation_days, 'created_by' => $s['actor'],
                'created_at' => $s['now'], 'updated_at' => $s['now'],
            ];
        }

        if (! $s['dry']) {
            foreach (array_chunk($rows, 500) as $chunk) {
                $this->db()->table('jobrole_competency_map')->insertOrIgnore($chunk);
            }
        }

        if ($noRole > 0) {
            $notes[] = $noRole . ' role requirement(s) were left out because the job role is not in this organisation.';
        }

        return ['created' => $created, 'existing' => $existing];
    }


    // ── 7. taxonomy: the competency groups and categories, and which competency is filed where ───────────────────

    /** @return array<string,mixed> */
    private function doTaxonomy(array &$s): array
    {
        $created = $existing = 0;
        $notes = [];
        $mine = [];   // parent id | folded name => id, over everything the organisation holds

        foreach ($this->db()->table('competency_taxonomy')->where('sub_institute_id', $s['tenant'])->orderBy('id')->get(['id', 'parent_id', 'name']) as $n) {
            $mine[(int) $n->parent_id . '|' . CompetencyTaxonomy::foldName($n->name)] ??= (int) $n->id;
        }

        // What would be filed where: only the competencies THIS pack made, and only one that has no category yet (a competency is never moved). The groups and categories are made only for
        // those: an organisation whose competencies were all its own (tenant 6, whose competencies the IT pack was frozen from) must not be left with empty categories it never asked for.
        $filed = [];
        $real = [];
        $refOf = [];

        foreach ($this->db()->table('industry_pack_competencies')->where('pack_id', $s['pack']->id)->whereNotNull('taxonomy_ref')->get(['code', 'taxonomy_ref']) as $c) {
            $competencyId = $s['map']['competency'][$c->code]['id'] ?? null;

            if ($competencyId === null) {
                continue;
            }

            $refOf[$competencyId] = $c->taxonomy_ref;

            if ($competencyId > 0) {
                $real[] = $competencyId;
            }
        }

        $linked = $real === [] ? [] : array_flip($this->db()->table('competency_taxonomy_link')->where('sub_institute_id', $s['tenant'])->whereIn('competency_id', $real)->pluck('competency_id')->map(fn ($v) => (int) $v)->all());
        $needed = [];

        foreach ($refOf as $competencyId => $ref) {
            if (! isset($linked[$competencyId])) {
                $filed[$competencyId] = $ref;
                $needed[$ref] = true;
            }
        }

        $parentOf = $this->db()->table('industry_pack_taxonomy')->where('pack_id', $s['pack']->id)->pluck('parent_ref', 'ref')->all();

        foreach (array_keys($needed) as $ref) {
            if (($parentOf[$ref] ?? null) !== null) {
                $needed[$parentOf[$ref]] = true;
            }
        }

        // Groups first, then their categories. A node is found by its FOLDED name under its parent, the rule the Competency Library and `capability:taxonomy-seed` use, so a group the seed (or a
        // person) already made is reused and never written twice ("Technical" and "technical" are one node; the table's own unique key only stops that by luck of the collation).
        $nodes = $this->db()->table('industry_pack_taxonomy')->where('pack_id', $s['pack']->id)->orderByRaw('parent_ref is not null')->orderBy('sort_order')->orderBy('id')->get();

        foreach ($nodes as $n) {
            if (isset($s['map']['taxonomy'][$n->ref])) {
                $existing++;

                continue;
            }

            if (! isset($needed[$n->ref])) {
                continue;
            }

            $parentId = $n->parent_ref === null ? 0 : ($s['map']['taxonomy'][$n->parent_ref]['id'] ?? null);

            if ($parentId === null) {
                continue;
            }

            $key = $parentId . '|' . CompetencyTaxonomy::foldName($n->name);

            if (isset($mine[$key])) {
                $this->link($s, 'taxonomy', $n->ref, 'competency_taxonomy', $mine[$key], 0);
                $existing++;

                continue;
            }

            $id = $s['dry'] ? $this->virtual($s) : (int) $this->db()->table('competency_taxonomy')->insertGetId([
                'sub_institute_id' => $s['tenant'], 'parent_id' => max($parentId, 0), 'name' => CompetencyTaxonomy::cleanName($n->name), 'created_by' => $s['actor'],
                'created_at' => $s['now'], 'updated_at' => $s['now'],
            ]);
            $mine[$key] = $id;
            $this->link($s, 'taxonomy', $n->ref, 'competency_taxonomy', $id, 1);
            $created++;
        }

        // Filing: now that the categories exist.
        $rows = [];
        $count = 0;

        foreach ($filed as $competencyId => $ref) {
            $categoryId = $s['map']['taxonomy'][$ref]['id'] ?? null;

            if ($categoryId === null) {
                continue;
            }

            $count++;
            $rows[] = ['sub_institute_id' => $s['tenant'], 'competency_id' => $competencyId, 'taxonomy_id' => $categoryId, 'created_by' => $s['actor'], 'created_at' => $s['now'], 'updated_at' => $s['now']];
        }

        if (! $s['dry']) {
            foreach (array_chunk($rows, 500) as $chunk) {
                $this->db()->table('competency_taxonomy_link')->insert($chunk);
            }
        }

        if ($count > 0) {
            $notes[] = number_format($count) . ' competency(ies) were filed under their category.';
        } elseif ($created === 0) {
            $notes[] = 'No competency of this pack is waiting for a category in this organisation, so no group or category was added.';
        }

        return ['created' => $created, 'existing' => $existing, 'collisions' => [], 'notes' => $notes];
    }

    // ── 8. frameworks ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A framework is a named bundle of competencies, optionally for one job role. The product has NO unique key on it, so this is the only thing between a re-run and a duplicate: a framework of the
     * same name is a COLLISION (left alone and listed), and a competency that already belongs to a framework is never moved into this one (a competency has exactly one framework).
     *
     * @return array<string,mixed>
     */
    private function doFrameworks(array &$s): array
    {
        $created = $existing = 0;
        $collisions = [];
        $notes = [];
        $byName = [];

        foreach ($this->live('s_competency_frameworks', $s['tenant'])->orderBy('id')->get(['id', 'name']) as $f) {
            $byName[PackBuilder::norm($f->name)] ??= (int) $f->id;
        }

        $itemsOf = $this->db()->table('industry_pack_framework_items')->where('pack_id', $s['pack']->id)->orderBy('id')->get()->groupBy('framework_ref');
        $filed = 0;
        $skipped = 0;

        foreach ($this->db()->table('industry_pack_frameworks')->where('pack_id', $s['pack']->id)->orderBy('sort_order')->get() as $f) {
            if (isset($s['map']['framework'][$f->ref])) {
                $existing++;

                continue;
            }

            if (isset($byName[PackBuilder::norm($f->name)])) {
                $this->collision($collisions, $f->name, 'a framework with this name already exists in this organisation');

                continue;
            }

            // The members this organisation has, that no framework holds yet.
            $members = [];

            foreach ($itemsOf[$f->ref] ?? [] as $item) {
                $competencyId = $s['map']['competency'][$item->competency_code]['id'] ?? null;

                if ($competencyId !== null) {
                    $members[$competencyId] = $item->required_proficiency;
                }
            }

            $real = array_values(array_filter(array_keys($members), static fn (int $id) => $id > 0));
            $taken = $real === [] ? [] : array_flip($this->db()->table('competency')->where('sub_institute_id', $s['tenant'])->whereIn('id', $real)->where('framework_id', '>', 0)->pluck('id')->map(fn ($v) => (int) $v)->all());
            $members = array_diff_key($members, $taken);

            if ($members === []) {
                $skipped++;

                continue;
            }

            $roleId = $f->role_ref !== null ? ($s['map']['role'][$f->role_ref]['id'] ?? null) : null;
            $roleName = $f->jobrole;

            if ($roleId !== null && $roleId > 0) {
                $roleName = $this->db()->table('s_user_jobrole')->where('id', $roleId)->value('jobrole') ?? $roleName;
            }

            $id = $s['dry'] ? $this->virtual($s) : (int) $this->db()->table('s_competency_frameworks')->insertGetId([
                'sub_institute_id' => $s['tenant'], 'name' => $f->name, 'description' => $f->description, 'version' => 'v' . ltrim((string) ($f->version ?: '1.0'), 'vV'), 'status' => 'active',
                'department_id' => null, 'jobrole_id' => $roleId !== null && $roleId > 0 ? $roleId : null, 'jobrole' => $roleName, 'created_by' => $s['actor'],
                'created_at' => $s['now'], 'updated_at' => $s['now'],
            ]);
            $byName[PackBuilder::norm($f->name)] = $id;
            $this->link($s, 'framework', $f->ref, 's_competency_frameworks', $id, 1);
            $created++;

            if (! $s['dry']) {
                $this->db()->table('competency')->where('sub_institute_id', $s['tenant'])->whereIn('id', array_filter(array_keys($members), static fn (int $c) => $c > 0))
                    ->where(fn ($q) => $q->whereNull('framework_id')->orWhere('framework_id', 0))->update(['framework_id' => $id]);
                $this->db()->table('s_competency_framework_items')->insert(array_map(fn ($competencyId, $level) => [
                    'sub_institute_id' => $s['tenant'], 'framework_id' => $id, 'competency_id' => $competencyId, 'required_proficiency' => $level,
                    'created_by' => $s['actor'], 'created_at' => $s['now'], 'updated_at' => $s['now'],
                ], array_keys($members), array_values($members)));
            }

            $filed += count($members);
        }

        if ($filed > 0) {
            $notes[] = number_format($filed) . ' competency(ies) were put into their framework.';
        }

        if ($skipped > 0) {
            $notes[] = $skipped . ' framework(s) were not added because every competency in them already belongs to a framework or is not in this organisation.';
        }

        return ['created' => $created, 'existing' => $existing, 'collisions' => $collisions, 'notes' => $notes];
    }

    // ── 9. the standard proficiency levels ────────────────────────────────────────────────────────────────────

    /**
     * The organisation's five-level scale (`s_proficiency_levels`, no skill) and the five-level descriptors of knowledge, ability, attitude and behaviour. None of these tables has a unique key,
     * and the product reads the lowest id it finds, so a second copy would be silently ignored: each is written only when the organisation holds NONE of it. (Until they exist the product shows the
     * five default words with no description, and the reword pencil does nothing because it needs a stored row.)
     *
     * @return array<string,mixed>
     */
    private function doLevels(array &$s): array
    {
        $created = $existing = 0;
        $notes = [];
        $byScale = $this->db()->table('industry_pack_levels')->where('pack_id', $s['pack']->id)->orderBy('level')->get()->groupBy('scale');
        $descriptors = 0;

        foreach (['org' => 's_proficiency_levels', 'knowledge' => 's_proficiency_knowledge', 'ability' => 's_proficiency_ability', 'attitude' => 's_proficiency_attitude', 'behaviour' => 's_proficiency_behaviour'] as $scale => $table) {
            $pack = $byScale[$scale] ?? collect();

            if ($pack->isEmpty()) {
                continue;
            }

            $has = $scale === 'org'
                ? $this->live($table, $s['tenant'])->whereNull('skill_id')->exists()
                : $this->db()->table($table)->where('sub_institute_id', $s['tenant'])->exists();

            if ($has) {
                if ($scale === 'org') {
                    $existing += $pack->count();
                }

                continue;
            }

            $rows = [];

            foreach ($pack as $l) {
                $rows[$l->level] = $scale === 'org'
                    ? ['skill_id' => null, 'proficiency_level' => 'Level ' . $l->level, 'description' => $l->description, 'proficiency_type' => (string) $l->level, 'type_description' => $l->word,
                        'sub_institute_id' => $s['tenant'], 'created_by' => $s['actor'], 'created_at' => $s['now'], 'updated_at' => $s['now']]
                    : ['level' => (string) $l->level, 'descriptor' => mb_substr($l->word, 0, 50), 'indicators' => $l->description, 'sub_institute_id' => $s['tenant']];
            }

            $key = $scale === 'org' ? 'proficiency_type' : 'level';

            if ($s['dry']) {
                $ids = $this->virtualIds($s, $rows);
            } else {
                $found = $this->insertFetch($table, array_values($rows), $s['tenant'], $key, static fn ($v) => (int) $v);
                $ids = [];

                foreach ($rows as $level => $_) {
                    $ids[$level] = $found[(int) $level] ?? 0;
                }
            }

            foreach ($ids as $level => $id) {
                if ($id === 0) {
                    throw new \RuntimeException('A proficiency level was written but its id could not be read back.');
                }

                $this->link($s, 'level', $scale . ':' . $level, $table, $id, 1);
            }

            if ($scale === 'org') {
                $created += count($rows);
            } else {
                $descriptors += count($rows);
            }
        }

        if ($descriptors > 0) {
            $notes[] = 'The five-level descriptions of knowledge, ability, attitude and behaviour (' . $descriptors . ' rows) were added.';
        }

        return ['created' => $created, 'existing' => $existing, 'collisions' => [], 'notes' => $notes];
    }

    // ── taking a run back ─────────────────────────────────────────────────────────────────────────

    /**
     * Removes exactly what one run created (map rows with `created` = 1), newest dependants first. Rows the organisation already held (`created` = 0) and rows
     * it made itself are never touched. A dry run only counts.
     *
     * @return array<string,int> what was (or would be) removed, by table
     */
    public function rollback(string $runId, bool $dryRun = true): array
    {
        $db = $this->db();
        $rows = $db->table('industry_pack_map')->where('run_id', $runId)->get();
        $by = [];

        foreach ($rows as $r) {
            $by[$r->entity][] = $r;
        }

        $plan = function () use ($db, $by, $dryRun, $runId): array {
            $count = [];
            $del = function (string $table, $query) use (&$count, $dryRun): void {
                $n = $dryRun ? $query->count() : $query->delete();
                $count[$table] = ($count[$table] ?? 0) + (int) $n;
            };

            // A framework goes first: its members are released (a competency of a created framework is filed nowhere afterwards), then its items and the row.
            foreach ($by['framework'] ?? [] as $r) {
                if (! $r->created) {
                    continue;
                }

                if (! $dryRun) {
                    $db->table('competency')->where('sub_institute_id', $r->sub_institute_id)->where('framework_id', $r->new_id)->update(['framework_id' => null]);
                }

                $del('s_competency_framework_items', $db->table('s_competency_framework_items')->where('sub_institute_id', $r->sub_institute_id)->where('framework_id', $r->new_id));
                $del('s_competency_frameworks', $db->table('s_competency_frameworks')->where('sub_institute_id', $r->sub_institute_id)->where('id', $r->new_id));
            }

            foreach ($by['competency'] ?? [] as $r) {
                if (! $r->created) {
                    continue;
                }

                $t = $r->sub_institute_id;
                $del('jobrole_competency_map', $db->table('jobrole_competency_map')->where('sub_institute_id', $t)->where('competency_id', $r->new_id));
                $del('competency_taxonomy_link', $db->table('competency_taxonomy_link')->where('sub_institute_id', $t)->where('competency_id', $r->new_id));
                $del('competency_kasba_item', $db->table('competency_kasba_item')->where('sub_institute_id', $t)->where('competency_id', $r->new_id));
                $del('competency_proficiency_levels', $db->table('competency_proficiency_levels')->where('competency_id', $r->new_id));
                $del('competency', $db->table('competency')->where('sub_institute_id', $t)->where('id', $r->new_id));
            }

            // Categories the run made, and only while nothing is filed in them or under them (a category a person has since used stays); then the groups.
            foreach ([true, false] as $categories) {
                foreach ($by['taxonomy'] ?? [] as $r) {
                    if (! $r->created) {
                        continue;
                    }

                    $node = $db->table('competency_taxonomy')->where('sub_institute_id', $r->sub_institute_id)->where('id', $r->new_id)->first(['parent_id']);

                    if (! $node || ((int) $node->parent_id > 0) !== $categories) {
                        continue;
                    }

                    $query = $db->table('competency_taxonomy')->where('sub_institute_id', $r->sub_institute_id)->where('id', $r->new_id)
                        ->whereNotExists(fn ($q) => $q->select($db->raw('1'))->from('competency_taxonomy_link as l')->whereColumn('l.taxonomy_id', 'competency_taxonomy.id'))
                        ->whereNotExists(fn ($q) => $q->select($db->raw('1'))->from('competency_taxonomy as c')->whereColumn('c.parent_id', 'competency_taxonomy.id'));
                    $del('competency_taxonomy', $query);
                }
            }

            foreach ($by['level'] ?? [] as $r) {
                if ($r->created) {
                    $del($r->new_table, $db->table($r->new_table)->where('sub_institute_id', $r->sub_institute_id)->where('id', $r->new_id));
                }
            }

            foreach ($by['item'] ?? [] as $r) {
                if ($r->created) {
                    $del($r->new_table, $db->table($r->new_table)->where('sub_institute_id', $r->sub_institute_id)->where('id', $r->new_id));
                }
            }

            foreach ($by['link_set'] ?? [] as $r) {
                $del('s_user_skill_jobrole', $db->table('s_user_skill_jobrole')->where('sub_institute_id', $r->sub_institute_id)->where('jobrole_id', $r->new_id));
            }

            $del('role_skill_reference', $db->table('role_skill_reference')->where('run_id', $runId));

            foreach ($by['task_set'] ?? [] as $r) {
                $del('s_user_jobrole_task', $db->table('s_user_jobrole_task')->where('sub_institute_id', $r->sub_institute_id)->where('jobrole_id', $r->new_id));
            }

            foreach (['skill', 'role', 'department'] as $entity) {
                foreach ($by[$entity] ?? [] as $r) {
                    if ($r->created) {
                        $del($r->new_table, $db->table($r->new_table)->where('sub_institute_id', $r->sub_institute_id)->where('id', $r->new_id));
                    }
                }
            }

            return $count;
        };

        if ($dryRun) {
            return $plan();
        }

        return $db->transaction(function () use ($plan, $db, $runId) {
            $count = $plan();
            $db->table('industry_pack_map')->where('run_id', $runId)->delete();
            $db->table('industry_pack_applications')->where('run_id', $runId)->delete();

            return $count;
        });
    }
}
