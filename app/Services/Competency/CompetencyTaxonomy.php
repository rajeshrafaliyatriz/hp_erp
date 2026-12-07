<?php

namespace App\Services\Competency;

use App\Support\Competency\CompetencyArchive;
use App\Support\Competency\TaxonomyRefusal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE COMPETENCY TAXONOMY - a small managed two-level tree (group, then category) that competencies are filed under (FO2; decisions DEC5 = A and DEC16 = A, 5 Dec 2026; point 3 of the owner's 23).
 *
 * WHY IT EXISTS. A competency had no taxonomy: its "category" was the free-text column `competency.competency_type` (live, measured: technical, Functional, clinical, leadership ..., a spelling pair
 * Behavior / behavioural, and the marker "migrated" on 199 rows - a provenance marker sitting in a category column). This class owns the tree that replaces it and the way a competency points at its place in it.
 * The old column is NEVER written here: the old name stays exactly as it was and stays visible until a category is assigned.
 *
 * THE MODEL (the DRAFT migration is Docs/capability-intelligence/tracks/2026-12-05/I-fo2/migration-draft/2027_01_10_090700_create_competency_taxonomy_tables.php)
 *   competency_taxonomy        the tree. parent_id 0 = a GROUP; otherwise a CATEGORY and parent_id is its group. Two levels, no more.
 *   competency_taxonomy_link   one row per competency: the CATEGORY it is filed under. A competency is filed under a category (the leaf), never directly under a group.
 *
 * THE RULES THIS CLASS KEEPS
 *  1. Back end first. The tables may not exist yet (a back end deployed before the migration; live waits for the owner's go). `available()` asks for BOTH tables and every column the code uses, so a
 *     missing table - or a same-named table of another shape - reads as "not there yet": reads answer "not available" and every write is refused with a sentence. Nothing here ever throws because a table is absent.
 *  2. One name, once. Two siblings cannot share a name even when only the capitals or the spacing differ ("Technical" and " technical ") - the same folding the seed uses to merge today's spellings. Checked
 *     here in PHP because the PHPUnit database compares case-sensitively; the unique index (utf8mb4_unicode_ci) is the second wall on MariaDB.
 *  3. Everything is inside one organisation. Every query carries the organisation; a node or competency of another organisation is "not found" (404), never "forbidden".
 *  4. Nothing is deleted that still means something. A group that holds categories, or a category that holds competencies, is refused (409) with the count; only an empty node is removed. A competency
 *     is never deleted or edited here: filing it is a link row, so its approval state, version and old text are untouched (a category change does not re-open approval).
 *  5. A link to a category that no longer exists (there are no foreign keys) counts as "not filed", never as "filed under nothing".
 *
 * Methods that write do NOT open their own transaction: the controller opens one around the change AND its audit row, so a change whose audit row cannot be written is not kept.
 * The queries use only joins, GROUP BY, COUNT and LIKE - valid on live's MariaDB 10.1 (no JSON, no CTE, no window functions).
 */
final class CompetencyTaxonomy
{
    public const TREE = 'competency_taxonomy';

    public const LINK = 'competency_taxonomy_link';

    public const MAX_NAME = 191;

    /** The most competencies one filing request may name. */
    public const MAX_BULK = 200;

    /** "Technical › General": how a group and its category are written for people. */
    public const SEPARATOR = ' › ';

    private const TREE_COLUMNS = ['id', 'sub_institute_id', 'parent_id', 'name', 'created_by', 'updated_by', 'created_at', 'updated_at'];

    private const LINK_COLUMNS = ['id', 'sub_institute_id', 'competency_id', 'taxonomy_id', 'created_by', 'updated_by', 'created_at', 'updated_at'];

    // ------------------------------------------------------------------ availability

    /** Are both tables there, with every column this code uses? Asked through information_schema on MySQL / MariaDB (Schema::hasTable() has thrown on live's 10.1). */
    public static function available(): bool
    {
        return self::hasColumns(self::TREE, self::TREE_COLUMNS) && self::hasColumns(self::LINK, self::LINK_COLUMNS);
    }

    /** @param list<string> $columns */
    private static function hasColumns(string $table, array $columns): bool
    {
        try {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $marks = implode(', ', array_fill(0, count($columns), '?'));
                $row = DB::selectOne(
                    "SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN ({$marks})",
                    [$table, ...$columns]
                );

                return (int) ($row->c ?? 0) === count($columns);
            }

            return Schema::hasColumns($table, $columns);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function requireAvailable(): void
    {
        if (! self::available()) {
            throw new TaxonomyRefusal('The competency taxonomy is not set up on this database yet. An administrator needs to run the database update for it first.', 409);
        }
    }

    // ------------------------------------------------------------------ names

    /** Outer spaces off, every run of spaces / tabs / line breaks one space. What is stored. */
    public static function cleanName(?string $name): string
    {
        $clean = preg_replace('/\s+/u', ' ', (string) $name);

        return trim($clean ?? '');
    }

    /** The comparison form of a name: cleaned, then lower case. "Technical" and " technical " are the same name. */
    public static function foldName(?string $name): string
    {
        return mb_strtolower(self::cleanName($name));
    }

    private static function requireName(mixed $name): string
    {
        $clean = self::cleanName(is_scalar($name) ? (string) $name : '');
        if ($clean === '') {
            throw new TaxonomyRefusal('Give it a name.', 422);
        }
        if (mb_strlen($clean) > self::MAX_NAME) {
            throw new TaxonomyRefusal('A name can be at most ' . self::MAX_NAME . ' characters.', 422);
        }

        return $clean;
    }

    /** Refuses when a sibling under $parentId already has this name (capitals and spacing ignored). $exceptId lets a node keep or re-case its own name. */
    private static function requireFree(int $sid, int $parentId, string $name, ?int $exceptId): void
    {
        $wanted = self::foldName($name);
        $siblings = DB::table(self::TREE)->where('sub_institute_id', $sid)->where('parent_id', $parentId)->get(['id', 'name']);
        foreach ($siblings as $sibling) {
            if ($exceptId !== null && (int) $sibling->id === $exceptId) {
                continue;
            }
            if (self::foldName($sibling->name) === $wanted) {
                throw new TaxonomyRefusal(
                    $parentId === 0
                        ? 'A group called "' . $sibling->name . '" already exists.'
                        : 'A category called "' . $sibling->name . '" already exists in this group.',
                    422
                );
            }
        }
    }

    // ------------------------------------------------------------------ reading

    /**
     * The tree: groups with their categories, each with how many (not deleted) competencies are filed there. Groups and categories in name order.
     *
     * @return list<array{id: int, name: string, competencies: int, categories: list<array{id: int, name: string, competencies: int}>}>
     */
    public static function tree(int $sid): array
    {
        $nodes = DB::table(self::TREE)->where('sub_institute_id', $sid)->get(['id', 'parent_id', 'name']);
        $counts = self::filedCounts($sid);

        $groups = [];
        $categories = [];
        foreach ($nodes as $node) {
            if ((int) $node->parent_id === 0) {
                $groups[(int) $node->id] = ['id' => (int) $node->id, 'name' => (string) $node->name, 'competencies' => 0, 'categories' => []];
            } else {
                $categories[] = $node;
            }
        }
        foreach ($categories as $category) {
            $groupId = (int) $category->parent_id;
            if (! isset($groups[$groupId])) {
                continue; // a category whose group is gone (no foreign keys) has nowhere to hang
            }
            $n = (int) ($counts[(int) $category->id] ?? 0);
            $groups[$groupId]['categories'][] = ['id' => (int) $category->id, 'name' => (string) $category->name, 'competencies' => $n];
            $groups[$groupId]['competencies'] += $n;
        }

        $byName = static fn (array $a, array $b): int => strcmp(mb_strtolower($a['name']), mb_strtolower($b['name'])) ?: strcmp($a['name'], $b['name']);
        foreach ($groups as &$group) {
            usort($group['categories'], $byName);
        }
        unset($group);
        $out = array_values($groups);
        usort($out, $byName);

        return $out;
    }

    /** @return array<int,int> category id => how many competencies that are not deleted are filed under it */
    private static function filedCounts(int $sid): array
    {
        return DB::table(self::LINK . ' as l')
            ->join('competency as c', function ($join) {
                $join->on('c.id', '=', 'l.competency_id')->on('c.sub_institute_id', '=', 'l.sub_institute_id');
            })
            ->where('l.sub_institute_id', $sid)
            ->whereNull('c.deleted_at')
            ->selectRaw('l.taxonomy_id as node, COUNT(*) as n')
            ->groupBy('l.taxonomy_id')
            ->pluck('n', 'node')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * The competencies that have no category: not deleted, not archived, and either no link or a link to a category that is gone. Both the queue and its count are built from THIS query,
     * so the number on the screen is the number of rows behind it.
     */
    private static function unfiledQuery(int $sid)
    {
        $query = DB::table('competency as c')
            ->leftJoin(self::LINK . ' as l', function ($join) {
                $join->on('l.competency_id', '=', 'c.id')->on('l.sub_institute_id', '=', 'c.sub_institute_id');
            })
            ->leftJoin(self::TREE . ' as n', function ($join) {
                $join->on('n.id', '=', 'l.taxonomy_id')->on('n.sub_institute_id', '=', 'c.sub_institute_id')->where('n.parent_id', '<>', 0);
            })
            ->where('c.sub_institute_id', $sid)
            ->whereNull('c.deleted_at')
            ->whereNull('n.id');

        return CompetencyArchive::scopeNotArchived($query, 'c.approve_status');
    }

    public static function needsCategoryCount(int $sid): int
    {
        return (int) self::unfiledQuery($sid)->count();
    }

    /** How many competencies could be filed at all (not deleted, not archived): the whole that "needs a category" is a part of. */
    public static function fileableCount(int $sid): int
    {
        $query = DB::table('competency as c')->where('c.sub_institute_id', $sid)->whereNull('c.deleted_at');

        return (int) CompetencyArchive::scopeNotArchived($query, 'c.approve_status')->count();
    }

    /**
     * Where each named competency is filed: one entry per competency that IS filed under a category that still exists (group and category names included). The others are simply absent.
     *
     * @param  list<int|string>  $competencyIds
     * @return list<array{competency_id: int, category_id: int, category: string, group_id: int, group: string}>
     */
    public static function assignmentsFor(int $sid, array $competencyIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $competencyIds), fn ($id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $out = [];
        foreach (array_chunk($ids, 400) as $chunk) {
            $rows = DB::table(self::LINK . ' as l')
                ->join(self::TREE . ' as cat', 'cat.id', '=', 'l.taxonomy_id')
                ->join(self::TREE . ' as grp', 'grp.id', '=', 'cat.parent_id')
                ->where('l.sub_institute_id', $sid)
                ->where('cat.sub_institute_id', $sid)
                ->where('grp.sub_institute_id', $sid)
                ->where('cat.parent_id', '<>', 0)
                ->where('grp.parent_id', 0)
                ->whereIn('l.competency_id', $chunk)
                ->get(['l.competency_id', 'cat.id as category_id', 'cat.name as category', 'grp.id as group_id', 'grp.name as group_name']);
            foreach ($rows as $row) {
                $out[(int) $row->competency_id] = [
                    'competency_id' => (int) $row->competency_id,
                    'category_id'   => (int) $row->category_id,
                    'category'      => (string) $row->category,
                    'group_id'      => (int) $row->group_id,
                    'group'         => (string) $row->group_name,
                ];
            }
        }
        ksort($out);

        return array_values($out);
    }

    /**
     * Competencies as library list rows: the queue (`none`: no category yet) or one category's members. The shape is the library list's own, plus `taxonomy` (null while unfiled), so the
     * screen's table can show them without a second kind of row.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int}
     */
    public static function competencies(int $sid, int|string $filter, string $search = '', int $page = 1, int $perPage = 25): array
    {
        self::requireAvailable();
        $perPage = min(max($perPage, 1), self::MAX_BULK);
        $page = max($page, 1);

        if ($filter === 'none') {
            $query = self::unfiledQuery($sid);
        } else {
            $category = self::category($sid, (int) $filter);
            if (! $category) {
                throw new TaxonomyRefusal('That category was not found.', 404);
            }
            $query = DB::table('competency as c')
                ->join(self::LINK . ' as l', function ($join) {
                    $join->on('l.competency_id', '=', 'c.id')->on('l.sub_institute_id', '=', 'c.sub_institute_id');
                })
                ->where('c.sub_institute_id', $sid)
                ->whereNull('c.deleted_at')
                ->where('l.taxonomy_id', (int) $category->id);
        }

        $search = trim($search);
        if ($search !== '') {
            $query->where(function ($w) use ($search) {
                $w->where('c.name', 'like', "%{$search}%")
                    ->orWhere('c.code', 'like', "%{$search}%")
                    ->orWhere('c.description', 'like', "%{$search}%");
            });
        }

        $total = (int) (clone $query)->count();
        $rows = $query
            ->leftJoin('s_competency_frameworks as f', 'f.id', '=', 'c.framework_id')
            ->orderBy('c.name')
            ->orderBy('c.id')
            ->forPage($page, $perPage)
            ->get([
                'c.id', 'c.name', 'c.code', 'c.description', 'c.competency_type', 'c.criticality', 'c.status', 'c.approve_status',
                'c.framework_id', 'c.created_by', 'c.created_at', 'c.updated_at', 'f.name as framework_name',
            ]);

        $where = array_column(self::assignmentsFor($sid, $rows->pluck('id')->all()), null, 'competency_id');

        return [
            'rows'      => $rows->map(fn ($r) => self::listRow($r, $where[(int) $r->id] ?? null))->values()->all(),
            'total'     => $total,
            'page'      => $page,
            'per_page'  => $perPage,
            'last_page' => max((int) ceil($total / $perPage), 1),
        ];
    }

    /**
     * The same keys the Competency Library's own list row carries (CompetencyLibraryCrudController::shape), so the table and the drawer treat both alike: the framework's name under
     * `category`, the old free-text type under `competency_type`, the criticality under `proficiency_level`.
     *
     * @param  array{category_id: int, category: string, group_id: int, group: string}|null  $filedAt
     */
    private static function listRow(object $r, ?array $filedAt): array
    {
        return [
            'id'                => (int) $r->id,
            'name'              => $r->name,
            'code'              => $r->code,
            'description'       => $r->description,
            'category'          => $r->framework_name,
            'sub_category'      => null,
            'competency_type'   => $r->competency_type,
            'proficiency_level' => $r->criticality,
            'department'        => null,
            'department_id'     => null,
            'status'            => $r->status !== null && $r->status !== '' ? ucfirst((string) $r->status) : null,
            'approve_status'    => $r->approve_status !== null && $r->approve_status !== '' ? (string) $r->approve_status : null,
            'owner'             => null,
            'created_at'        => $r->created_at,
            'updated_at'        => $r->updated_at,
            'created_by'        => $r->created_by !== null ? (int) $r->created_by : null,
            'framework_id'      => $r->framework_id !== null ? (int) $r->framework_id : null,
            'taxonomy'          => $filedAt === null ? null : [
                'category_id' => $filedAt['category_id'],
                'category'    => $filedAt['category'],
                'group_id'    => $filedAt['group_id'],
                'group'       => $filedAt['group'],
            ],
        ];
    }

    /** "Technical › General" for each category id that still exists in this organisation. @param list<int> $categoryIds @return array<int,string> */
    public static function labels(int $sid, array $categoryIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $categoryIds), fn ($id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $out = [];
        $rows = DB::table(self::TREE . ' as cat')
            ->join(self::TREE . ' as grp', 'grp.id', '=', 'cat.parent_id')
            ->where('cat.sub_institute_id', $sid)
            ->where('grp.sub_institute_id', $sid)
            ->whereIn('cat.id', $ids)
            ->get(['cat.id', 'cat.name as category', 'grp.name as group_name']);
        foreach ($rows as $row) {
            $out[(int) $row->id] = $row->group_name . self::SEPARATOR . $row->category;
        }

        return $out;
    }

    // ------------------------------------------------------------------ the tree: create, rename or move, delete

    private static function node(int $sid, int $id): ?object
    {
        return $id > 0 ? DB::table(self::TREE)->where('sub_institute_id', $sid)->where('id', $id)->first() : null;
    }

    /** A CATEGORY of this organisation (a node that sits inside a group), or null. */
    private static function category(int $sid, int $id): ?object
    {
        $node = self::node($sid, $id);

        return ($node && (int) $node->parent_id !== 0) ? $node : null;
    }

    /**
     * Add a group ($parentId 0) or a category inside a group.
     *
     * @return array{id: int, name: string, parent_id: int, level: string, group: ?string}
     */
    public static function createNode(int $sid, ?int $userId, mixed $name, int $parentId = 0): array
    {
        self::requireAvailable();
        $clean = self::requireName($name);

        $group = null;
        if ($parentId !== 0) {
            $group = self::node($sid, $parentId);
            if (! $group) {
                throw new TaxonomyRefusal('That group was not found.', 404);
            }
            if ((int) $group->parent_id !== 0) {
                throw new TaxonomyRefusal('A category cannot hold other categories: the taxonomy has two levels, a group and the categories inside it.', 422);
            }
        }
        self::requireFree($sid, $parentId, $clean, null);

        try {
            $id = (int) DB::table(self::TREE)->insertGetId([
                'sub_institute_id' => $sid,
                'parent_id'        => $parentId,
                'name'             => $clean,
                'created_by'       => $userId,
                'updated_by'       => $userId,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
        } catch (QueryException $e) {
            // Two people adding the same name at the same moment: the unique index is the second wall.
            if (str_contains((string) $e->getCode(), '23')) {
                throw new TaxonomyRefusal('That name already exists here.', 422);
            }
            throw $e;
        }

        return ['id' => $id, 'name' => $clean, 'parent_id' => $parentId, 'level' => $parentId === 0 ? 'group' : 'category', 'group' => $group?->name];
    }

    /**
     * Rename a node and / or move a category to another group. Only the keys present in $given are looked at; a key that is absent leaves that part as it is.
     * The competencies filed under a category follow it: they point at the category, not at its name or its group.
     *
     * @param  array{name?: mixed, parent_id?: mixed}  $given
     * @return array{changed: bool, id: int, level: string, name: string, was: string, changes: list<array{field: string, label: string, old: ?string, new: ?string}>, competencies: int}
     */
    public static function updateNode(int $sid, ?int $userId, int $id, array $given): array
    {
        self::requireAvailable();
        $node = self::node($sid, $id);
        if (! $node) {
            throw new TaxonomyRefusal('That group or category was not found.', 404);
        }
        $isGroup = (int) $node->parent_id === 0;

        $set = [];
        $changes = [];
        $newParent = (int) $node->parent_id;
        $newName = (string) $node->name;

        if (array_key_exists('parent_id', $given) && $given['parent_id'] !== null && $given['parent_id'] !== '' && (int) $given['parent_id'] !== (int) $node->parent_id) {
            if ($isGroup) {
                throw new TaxonomyRefusal('A group cannot be moved. Only a category moves, from one group to another.', 422);
            }
            $target = (int) $given['parent_id'];
            if ($target === 0) {
                throw new TaxonomyRefusal('A category has to stay inside a group.', 422);
            }
            $group = self::node($sid, $target);
            if (! $group) {
                throw new TaxonomyRefusal('That group was not found.', 404);
            }
            if ((int) $group->parent_id !== 0) {
                throw new TaxonomyRefusal('A category can only be moved into a group.', 422);
            }
            $oldGroup = self::node($sid, (int) $node->parent_id);
            $newParent = $target;
            $set['parent_id'] = $target;
            $changes[] = ['field' => 'group', 'label' => 'Group', 'old' => $oldGroup?->name, 'new' => (string) $group->name];
        }

        if (array_key_exists('name', $given)) {
            $clean = self::requireName($given['name']);
            if ($clean !== (string) $node->name) {
                $newName = $clean;
                $set['name'] = $clean;
                $changes[] = ['field' => 'name', 'label' => 'Name', 'old' => (string) $node->name, 'new' => $clean];
            }
        }

        $filed = $isGroup ? 0 : (int) (self::filedCounts($sid)[(int) $node->id] ?? 0);
        $result = ['changed' => false, 'id' => (int) $node->id, 'level' => $isGroup ? 'group' : 'category', 'name' => $newName, 'was' => (string) $node->name, 'changes' => $changes, 'competencies' => $filed];
        if ($set === []) {
            return $result;
        }

        self::requireFree($sid, $newParent, $newName, (int) $node->id);
        DB::table(self::TREE)->where('sub_institute_id', $sid)->where('id', (int) $node->id)->update($set + ['updated_by' => $userId, 'updated_at' => now()]);

        return ['changed' => true] + $result;
    }

    /**
     * Remove an EMPTY group or category. A group that still holds categories, or a category that still holds competencies, is refused with the count. Links that point at the category but belong
     * to deleted competencies are cleaned away with it (they filed nothing any more).
     *
     * @return array{id: int, name: string, level: string}
     */
    public static function deleteNode(int $sid, int $id): array
    {
        self::requireAvailable();
        $node = self::node($sid, $id);
        if (! $node) {
            throw new TaxonomyRefusal('That group or category was not found.', 404);
        }
        $isGroup = (int) $node->parent_id === 0;

        if ($isGroup) {
            $n = (int) DB::table(self::TREE)->where('sub_institute_id', $sid)->where('parent_id', (int) $node->id)->count();
            if ($n > 0) {
                throw new TaxonomyRefusal('This group still has ' . $n . ($n === 1 ? ' category' : ' categories') . '. Move or remove ' . ($n === 1 ? 'it' : 'them') . ' first.', 409);
            }
        } else {
            $n = (int) (self::filedCounts($sid)[(int) $node->id] ?? 0);
            if ($n > 0) {
                throw new TaxonomyRefusal(
                    $n . ($n === 1 ? ' competency is' : ' competencies are') . ' filed under this category. Move ' . ($n === 1 ? 'it' : 'them') . ' to another category first.',
                    409
                );
            }
            DB::table(self::LINK)->where('sub_institute_id', $sid)->where('taxonomy_id', (int) $node->id)->delete();
        }

        DB::table(self::TREE)->where('sub_institute_id', $sid)->where('id', (int) $node->id)->delete();

        return ['id' => (int) $node->id, 'name' => (string) $node->name, 'level' => $isGroup ? 'group' : 'category'];
    }

    // ------------------------------------------------------------------ filing competencies

    /**
     * File competencies under a category - or take them out of any ($categoryId null) so they are in the queue again. ALL-OR-NOTHING: one competency that is not this organisation's
     * (or not found) refuses the whole request, so a bulk request is never half-applied. Asking for what is already so changes nothing.
     *
     * @param  list<int|string>  $competencyIds
     * @return array{changed: list<array{competency_id: int, name: string, from: ?string, to: ?string}>, unchanged: int, category: ?string}
     */
    public static function assign(int $sid, ?int $userId, array $competencyIds, ?int $categoryId): array
    {
        self::requireAvailable();

        $ids = array_values(array_unique(array_filter(array_map('intval', $competencyIds), fn ($id) => $id > 0)));
        if ($ids === []) {
            throw new TaxonomyRefusal('Choose at least one competency.', 422);
        }
        if (count($ids) > self::MAX_BULK) {
            throw new TaxonomyRefusal('Choose at most ' . self::MAX_BULK . ' competencies at a time.', 422);
        }

        $found = DB::table('competency')->where('sub_institute_id', $sid)->whereNull('deleted_at')->whereIn('id', $ids)->get(['id', 'name'])->keyBy('id');
        if ($found->count() !== count($ids)) {
            $missing = count($ids) - $found->count();
            throw new TaxonomyRefusal(($missing === 1 ? '1 of the competencies was' : $missing . ' of the competencies were') . ' not found in your organisation. Nothing was changed.', 404);
        }

        $targetLabel = null;
        if ($categoryId !== null) {
            $node = self::node($sid, $categoryId);
            if (! $node) {
                throw new TaxonomyRefusal('That category was not found.', 404);
            }
            if ((int) $node->parent_id === 0) {
                throw new TaxonomyRefusal('Choose a category inside a group, not the group itself.', 422);
            }
            $targetLabel = self::labels($sid, [$categoryId])[$categoryId] ?? null;
            if ($targetLabel === null) {
                throw new TaxonomyRefusal('That category\'s group was not found.', 404); // a category whose group is gone
            }
        }

        $current = DB::table(self::LINK)->where('sub_institute_id', $sid)->whereIn('competency_id', $ids)->get(['id', 'competency_id', 'taxonomy_id'])->keyBy('competency_id');
        $oldLabels = self::labels($sid, $current->pluck('taxonomy_id')->map(fn ($v) => (int) $v)->all());

        $changed = [];
        $unchanged = 0;
        foreach ($ids as $competencyId) {
            $link = $current->get($competencyId);
            $from = $link ? (int) $link->taxonomy_id : null;
            $fromLabel = $from !== null ? ($oldLabels[$from] ?? null) : null;

            if ($categoryId === null) {
                if (! $link) {
                    $unchanged++;
                    continue;
                }
                DB::table(self::LINK)->where('id', (int) $link->id)->where('sub_institute_id', $sid)->delete();
            } else {
                if ($from === $categoryId) {
                    $unchanged++;
                    continue;
                }
                self::putLink($sid, $userId, $competencyId, $categoryId, $link);
            }

            $changed[] = ['competency_id' => $competencyId, 'name' => (string) $found[$competencyId]->name, 'from' => $fromLabel, 'to' => $targetLabel];
        }

        return ['changed' => $changed, 'unchanged' => $unchanged, 'category' => $targetLabel];
    }

    /** Write ONE link: update the competency's row, or add it. The unique key (organisation, competency) is the wall if two requests race. */
    private static function putLink(int $sid, ?int $userId, int $competencyId, int $categoryId, ?object $existing): void
    {
        $now = now();
        if ($existing) {
            DB::table(self::LINK)->where('id', (int) $existing->id)->where('sub_institute_id', $sid)->update(['taxonomy_id' => $categoryId, 'updated_by' => $userId, 'updated_at' => $now]);

            return;
        }
        try {
            DB::table(self::LINK)->insert([
                'sub_institute_id' => $sid, 'competency_id' => $competencyId, 'taxonomy_id' => $categoryId,
                'created_by' => $userId, 'updated_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (QueryException $e) {
            if (! str_contains((string) $e->getCode(), '23')) {
                throw $e;
            }
            DB::table(self::LINK)->where('sub_institute_id', $sid)->where('competency_id', $competencyId)->update(['taxonomy_id' => $categoryId, 'updated_by' => $userId, 'updated_at' => $now]);
        }
    }
}
