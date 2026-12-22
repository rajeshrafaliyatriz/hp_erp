<?php

namespace App\Services\Lms;

/**
 * THE LMS SIDEBAR, AS DATA (S5 / owner decision D5: "the sidebar is managed from the database, not static").
 *
 * What a person sees in the sidebar is decided by two tables and nothing else: the menu rows (`tblmenumaster_g2g`: name, parent, order, status) and the profile's
 * rights rows (`tblgroupwise_rights_g2g`: can_view). This class holds the TARGET tree of the LMS, a pure in-memory model of how
 * tblmenumasterG2gController::displaySidebarMenu decides who sees what, and the small helpers the two commands (lms:restructure-sidebar, lms:grant-team-learning)
 * share, so that "preserves visibility exactly" is MEASURED with the same rule the sidebar uses and not assumed.
 *
 * THE RULE, copied from displaySidebarMenu (do not "improve" it here, the sidebar is the authority):
 *   - only rows with status 1 whose `sub_institute_id` is empty, or lists the profile's organisation (FIND_IN_SET), are candidates;
 *   - a row shows when the profile's winning rights row has can_view = 1 AND, if the row has candidate children, at least one child shows. So a leaf whose parent
 *     is not viewable is invisible (the "leaf without its ancestor" case), and a parent shows nothing by itself;
 *   - where a profile holds two rows for one menu, the row stamped with the profile's organisation wins, else the first by id (F-151).
 *
 * Menu rows are found by `access_link`, never by id (the ids differ between hosts). The access links NEVER change, so every route, every screen and every right that is
 * keyed by link keeps working: only names, parents and order move.
 */
final class LmsSidebar
{
    public const ROOT = '/module/lms';
    public const LEARN = '/module/lms/learning';
    public const OVERVIEW = '/module/lms/learning/learning-dashboard';
    public const MY_LEARNING = '/module/lms/learning/my-learning';
    public const CATALOG = '/module/lms/learning/learning-catalog';
    public const SESSIONS = '/module/lms/training-and-records/sessions-and-calendar';
    public const CERTIFICATES = '/module/lms/training-and-records/certifications-and-records';
    public const SIMULATION = '/module/lms/simulation-learning';
    public const MY_ASSESSMENT = '/module/lms/learning/my-assessment';
    public const TEAM = '/module/lms/team-learning';
    public const TEAM_PROGRESS = '/module/lms/team-learning/team-progress';
    public const TRAINING = '/module/lms/training-and-records';
    public const ASSIGNMENTS = '/module/lms/training-and-records/assignments';
    public const GAP_INBOX = '/module/lms/training-and-records/capability-gap-inbox';
    public const ADMIN = '/module/lms/administration';
    public const COURSE_BUILDER = '/module/lms/administration/course-builder';
    public const GOVERNANCE = '/module/lms/administration/administration-and-governance';
    public const COMPETENCY = '/module/lms/assessments';

    /**
     * The target tree: [access link, parent's access link, name], parents before children, siblings in display order (this order becomes `sort_order`).
     * The hidden legacy rows (Assesment library 77, Skill Assessment 78, Career Explorer 79, Platform Services 327) are NOT here: they are never touched.
     *
     * @var list<array{0:string,1:string,2:string}>
     */
    public const TREE = [
        [self::LEARN, self::ROOT, 'Learn'],
        [self::OVERVIEW, self::LEARN, 'Overview'],
        [self::MY_LEARNING, self::LEARN, 'My Learning'],
        [self::CATALOG, self::LEARN, 'Learning Catalog'],
        [self::SESSIONS, self::LEARN, 'Sessions & Calendar'],
        [self::CERTIFICATES, self::LEARN, 'Certificates & Records'],
        [self::SIMULATION, self::LEARN, 'Simulation Learning'],
        [self::MY_ASSESSMENT, self::LEARN, 'My Competency Assessment'],
        [self::TEAM, self::ROOT, 'Team Learning'],
        [self::TEAM_PROGRESS, self::TEAM, 'Team Progress'],
        [self::TRAINING, self::ROOT, 'Training Operations'],
        [self::ASSIGNMENTS, self::TRAINING, 'Assignments'],
        [self::GAP_INBOX, self::TRAINING, 'Capability Gap Inbox'],
        [self::ADMIN, self::ROOT, 'Administration'],
        [self::COURSE_BUILDER, self::ADMIN, 'Course Builder'],
        [self::GOVERNANCE, self::ADMIN, 'Administration & Governance'],
        [self::COMPETENCY, self::ROOT, 'Competency Assessments'],
    ];

    /**
     * The two rows that do not exist yet. Same conventions as the rows around them: level = parent's + 1, status 1, global (`sub_institute_id` NULL), no menu_type
     * (the newest rows 155, 301, 475, 481 carry NULL), a group has no page and no icon like Learning / Training & Records / Administration, a leaf is a 'page' and takes
     * the bullet the Learning leaves (80, 182, 209) use.
     *
     * @var array<string, array{page_type: ?string, icon: string}>
     */
    public const NEW_ROWS = [
        self::TEAM => ['page_type' => null, 'icon' => ''],
        self::TEAM_PROGRESS => ['page_type' => 'page', 'icon' => 'mdi mdi-alpha-s-circle'],
    ];

    /** Without these three the restructure has nothing to hang the tree on. */
    public const REQUIRED = [self::ROOT, self::LEARN, self::TRAINING];

    /** The columns of a menu row this model reads (every one exists on both hosts). */
    private const MENU_COLUMNS = ['id', 'menu_name', 'parent_id', 'level', 'page_type', 'access_link', 'icon', 'status', 'sort_order', 'sub_institute_id', 'menu_type'];

    /**
     * Every live (not soft-deleted) menu row, by id, as plain arrays.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function rows($db): array
    {
        $out = [];
        foreach ($db->table('tblmenumaster_g2g')->whereNull('deleted_at')->orderBy('id')->get(self::MENU_COLUMNS) as $row) {
            $out[(int) $row->id] = (array) $row;
        }

        return $out;
    }

    /**
     * What the restructure would do, computed from the rows as they are. Writes nothing.
     *
     * @param  array<int, array<string, mixed>>  $rows  self::rows()
     * @return array{
     *   error: ?string,
     *   skipped: array<string,string>,
     *   updates: array<int, array{link:string, before: array<string,mixed>, after: array<string,mixed>}>,
     *   creates: list<array{link:string, tmp_id:int, parent_link:string, values: array<string,mixed>}>,
     *   after: array<int, array<string, mixed>>,
     *   root_id: ?int
     * }
     */
    public static function plan(array $rows): array
    {
        $out = ['error' => null, 'skipped' => [], 'updates' => [], 'creates' => [], 'after' => $rows, 'root_id' => null];

        $byLink = [];
        foreach ($rows as $row) {
            $link = (string) ($row['access_link'] ?? '');
            if ($link !== '') {
                $byLink[$link][] = $row;
            }
        }

        // One row per address, or nothing is done: re-parenting "the" row that has an address only makes sense when there is exactly one.
        $wanted = array_merge([self::ROOT], array_map(fn ($n) => $n[0], self::TREE));
        foreach ($wanted as $link) {
            if (count($byLink[$link] ?? []) > 1) {
                $out['error'] = "More than one menu row has the address {$link} on this connection. Nothing was done.";

                return $out;
            }
        }
        foreach (self::REQUIRED as $link) {
            if (! isset($byLink[$link])) {
                $out['error'] = "There is no menu row with the address {$link} on this connection. Nothing was done.";

                return $out;
            }
        }

        $root = $byLink[self::ROOT][0];
        $out['root_id'] = (int) $root['id'];
        $capabilityRootId = isset($byLink['/module/capability-intelligence']) ? (int) $byLink['/module/capability-intelligence'][0]['id'] : null;

        /** @var array<string, array{id:int, new:bool, parent_link:string, name:string}> $nodes */
        $nodes = [];
        $tmp = 0;
        foreach (self::TREE as [$link, $parentLink, $name]) {
            $parentKnown = $parentLink === self::ROOT || isset($nodes[$parentLink]);
            if (! $parentKnown) {
                $out['skipped'][$link] = "its parent {$parentLink} is not on this connection";

                continue;
            }
            // A screen that capability:group-sidebar has moved under Capability Intelligence (directly or inside one of its folders) is no longer part of the LMS: re-running this restructure must not pull it back (14 Dec 2026).
            if (isset($byLink[$link]) && $capabilityRootId !== null && in_array($capabilityRootId, self::ancestors($rows, (int) $byLink[$link][0]['id']), true)) {
                $out['skipped'][$link] = 'moved to Capability Intelligence';

                continue;
            }
            if (isset($byLink[$link])) {
                $nodes[$link] = ['id' => (int) $byLink[$link][0]['id'], 'new' => false, 'parent_link' => $parentLink, 'name' => $name];
            } elseif (isset(self::NEW_ROWS[$link])) {
                $nodes[$link] = ['id' => --$tmp, 'new' => true, 'parent_link' => $parentLink, 'name' => $name];
            } else {
                $out['skipped'][$link] = 'no menu row with this address on this connection';
            }
        }

        $idOf = fn (string $link): int => $link === self::ROOT ? (int) $root['id'] : $nodes[$link]['id'];
        $plannedIds = array_map(fn ($n) => $n['id'], $nodes);

        // Siblings are numbered 1, 2, 3 ... in tree order, skipping any number another (unplanned, e.g. hidden) sibling already uses, so that no two siblings of ANY status
        // share one (LMS-008).
        $sortOf = [];
        $levelOf = [(int) $root['id'] => (int) $root['level']];
        $byParent = [];
        foreach ($nodes as $link => $node) {
            $byParent[$idOf($node['parent_link'])][] = $link;
        }
        foreach ($byParent as $parentId => $links) {
            $used = [];
            foreach ($rows as $row) {
                if ((int) $row['parent_id'] === $parentId && ! in_array((int) $row['id'], $plannedIds, true)) {
                    $used[(int) $row['sort_order']] = true;
                }
            }
            $next = 1;
            foreach ($links as $link) {
                while (isset($used[$next])) {
                    $next++;
                }
                $sortOf[$link] = $next++;
            }
        }

        foreach ($nodes as $link => $node) {
            $parentId = $idOf($node['parent_link']);
            $levelOf[$node['id']] = ($levelOf[$parentId] ?? 1) + 1;
        }

        foreach ($nodes as $link => $node) {
            $parentId = $idOf($node['parent_link']);
            $want = ['menu_name' => $node['name'], 'parent_id' => $parentId, 'level' => $levelOf[$node['id']], 'sort_order' => $sortOf[$link]];

            if ($node['new']) {
                $values = $want + [
                    'page_type' => self::NEW_ROWS[$link]['page_type'], 'access_link' => $link, 'icon' => self::NEW_ROWS[$link]['icon'],
                    'status' => 1, 'sub_institute_id' => null, 'menu_type' => null,
                ];
                $out['creates'][] = ['link' => $link, 'tmp_id' => $node['id'], 'parent_link' => $node['parent_link'], 'values' => $values];
                $out['after'][$node['id']] = ['id' => $node['id']] + $values;

                continue;
            }

            $current = $rows[$node['id']];
            $before = [];
            $after = [];
            foreach ($want as $field => $value) {
                if ((string) ($current[$field] ?? '') !== (string) $value) {
                    $before[$field] = $current[$field] ?? null;
                    $after[$field] = $value;
                }
            }
            if ($after !== []) {
                $out['updates'][$node['id']] = ['link' => $link, 'before' => $before, 'after' => $after];
                $out['after'][$node['id']] = $after + $current;
            }
        }

        return $out;
    }

    /**
     * Whether `$link`'s menu rows are already in the target state on these rows (the plan has nothing left to do).
     */
    public static function isRestructured(array $plan): bool
    {
        return $plan['error'] === null && $plan['updates'] === [] && $plan['creates'] === [];
    }

    // ------------------------------------------------------------------ the visibility model

    /** The `tblmenumaster_g2gModel::scopeVisibleToTenant` rule: empty = for everybody, else the organisation must be in the comma list. */
    public static function visibleToTenant(mixed $subInstituteId, int $tenant): bool
    {
        if ($subInstituteId === null || $subInstituteId === '') {
            return true;
        }

        return in_array((string) $tenant, explode(',', (string) $subInstituteId), true);
    }

    /**
     * The menu ids a profile would hold VIEW on, from its rights rows: where it holds two rows for one menu, the row stamped with its organisation wins, else the first by id
     * (displaySidebarMenu, F-151).
     *
     * @param  iterable<array<string,mixed>>  $rightsRows  rows of ONE profile, any order
     * @return array<int,bool> menu id => true when the winning row has can_view = 1
     */
    public static function held(iterable $rightsRows, int $tenant): array
    {
        $rows = [];
        foreach ($rightsRows as $row) {
            $rows[] = (array) $row;
        }
        usort($rows, fn ($a, $b) => (int) $a['id'] <=> (int) $b['id']);

        $winner = [];
        foreach ($rows as $row) {
            $menu = (int) $row['menu_id'];
            $exact = (string) ($row['sub_institute_id'] ?? '') === (string) $tenant;
            if (! isset($winner[$menu]) || $exact) {
                $winner[$menu] = $row;
            }
        }

        $held = [];
        foreach ($winner as $menu => $row) {
            if ((int) ($row['can_view'] ?? 0) === 1) {
                $held[$menu] = true;
            }
        }

        return $held;
    }

    /**
     * The winning rights row of a profile for one menu (the one the sidebar reads), or null.
     *
     * @param  list<array<string,mixed>>  $rowsOfMenu  that profile's rows for that menu
     */
    public static function winner(array $rowsOfMenu, int $tenant): ?array
    {
        usort($rowsOfMenu, fn ($a, $b) => (int) $a['id'] <=> (int) $b['id']);
        $winner = null;
        foreach ($rowsOfMenu as $row) {
            if ($winner === null || (string) ($row['sub_institute_id'] ?? '') === (string) $tenant) {
                $winner = $row;
            }
        }

        return $winner;
    }

    /**
     * What the sidebar renders under `$rootId` for a profile: ['nodes' => visible menu ids (groups and leaves), 'leaves' => the visible ones with no candidate child].
     *
     * @param  array<int, array<string, mixed>>  $menuRows  rows by id (a plan's `after` for the target tree)
     * @param  array<int,bool>  $held  self::held()
     * @return array{nodes: array<int,true>, leaves: array<int,true>}
     */
    public static function visible(array $menuRows, array $held, int $tenant, int $rootId): array
    {
        $out = ['nodes' => [], 'leaves' => []];
        $root = $menuRows[$rootId] ?? null;
        if ($root === null || (int) $root['status'] !== 1 || ! self::visibleToTenant($root['sub_institute_id'] ?? null, $tenant)) {
            return $out;
        }

        $children = [];
        foreach ($menuRows as $row) {
            if ((int) $row['status'] === 1 && self::visibleToTenant($row['sub_institute_id'] ?? null, $tenant)) {
                $children[(int) $row['parent_id']][] = (int) $row['id'];
            }
        }

        $walk = function (int $id, int $depth) use (&$walk, $children, $held, &$out): bool {
            if (empty($held[$id]) || $depth > 12) {
                return false;
            }
            $kids = $children[$id] ?? [];
            if ($kids === []) {
                $out['nodes'][$id] = true;
                $out['leaves'][$id] = true;

                return true;
            }
            $any = false;
            foreach ($kids as $kid) {
                $any = $walk($kid, $depth + 1) || $any;
            }
            if ($any) {
                $out['nodes'][$id] = true;
            }

            return $any;
        };
        $walk($rootId, 0);

        return $out;
    }

    /**
     * The ancestors of a menu row, nearest first.
     *
     * @param  array<int, array<string, mixed>>  $menuRows
     * @return list<int>
     */
    public static function ancestors(array $menuRows, int $id): array
    {
        $out = [];
        for ($cur = (int) ($menuRows[$id]['parent_id'] ?? 0); $cur !== 0 && count($out) < 8; $cur = (int) ($menuRows[$cur]['parent_id'] ?? 0)) {
            $out[] = $cur;
        }

        return $out;
    }

    /**
     * What it takes to give a profile VIEW on one menu, from its rights rows for that menu (`$rowsOfMenu`, may be empty):
     *   already  - the sidebar already reads can_view = 1;
     *   override - the winning row carries an individual DENY: it stays and still wins, nothing is written;
     *   update   - the rows with can_view = 0 (and no deny) are turned on: `ids`;
     *   insert   - there is no row: a new view-only row is written.
     *
     * @param  list<array<string,mixed>>  $rowsOfMenu
     * @return array{state: string, ids: list<int>}
     */
    public static function viewGrant(array $rowsOfMenu, int $tenant): array
    {
        if ($rowsOfMenu === []) {
            return ['state' => 'insert', 'ids' => []];
        }
        $winner = self::winner($rowsOfMenu, $tenant);
        if ((int) ($winner['can_view'] ?? 0) === 1) {
            return ['state' => 'already', 'ids' => []];
        }
        if (($winner['right_view'] ?? null) === 'deny') {
            return ['state' => 'override', 'ids' => []];
        }
        $ids = [];
        foreach ($rowsOfMenu as $row) {
            if ((int) ($row['can_view'] ?? 0) !== 1 && ($row['right_view'] ?? null) !== 'deny') {
                $ids[] = (int) $row['id'];
            }
        }

        return ['state' => 'update', 'ids' => $ids];
    }

    /** A short label for a list of menu ids: "Sessions & Calendar (82), ...". */
    public static function names(array $menuRows, iterable $ids): string
    {
        $parts = [];
        foreach ($ids as $id) {
            $parts[] = ($menuRows[(int) $id]['menu_name'] ?? 'menu') . ' (' . (int) $id . ')';
        }

        return implode(', ', $parts);
    }

    /**
     * Whether a table has the given columns on this connection. SQLite (the test database) answers through the schema builder; MariaDB 10.1 is asked by selecting them.
     *
     * @param  list<string>  $columns
     */
    public static function canRead($db, string $table, array $columns): bool
    {
        try {
            if ($db->getDriverName() === 'sqlite') {
                $have = array_map('strtolower', $db->getSchemaBuilder()->getColumnListing($table));   // one query; an absent table lists nothing

                return $have !== [] && array_diff(array_map('strtolower', $columns), $have) === [];
            }
            $db->table($table)->select($columns)->limit(1)->get();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
