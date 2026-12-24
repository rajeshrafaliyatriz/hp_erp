<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;

/**
 * The Organization sidebar as one flat list of eight pages, in the order the owner asked for (Organisation Management build, Track C, CONTRACT section 10).
 *
 * TODAY the eight pages sit inside three folders (Organization Setup, User Management, Compliance and Discipline) under the module row. The Sales module is a flat list
 * of pages with no icons; this file makes Organization look the same:
 *
 *    10 Organization Profile      20 Department Management    30 Centers                  40 My Department Documents
 *    50 Employee Directory        60 Role and Permissions     70 Compliance Library       80 Disciplinary Library
 *
 * WHAT IT CHANGES: four columns of tblmenumaster_g2g (sort_order, parent_id, level, icon), on rows matched by access_link. Never by id: the ids differ between hosts.
 *   - each of the eight pages: parent_id = the module row, level = the module row's level + 1, icon = NULL (the shell draws an icon only for a row directly under the module
 *     and only when the row has one, so a page moved up gets none, exactly as the Sales cleanup did), sort_order = 10 ... 80;
 *   - each of the three folders: sort_order = 900, 910, 920 and icon = NULL, so that they trail the list. They are NOT deleted and NOT hidden: status, access_link and every right stay.
 *     (Process Builder reads the module's second-level rows as its sub-modules, and Role and Permissions still lists them, so they must stay.)
 *
 * WHAT IT NEVER CHANGES: status (no row is ever hidden, so no right can be wiped by a later Role and Permissions save), access_link (the tests pin Employee Directory's), any
 * right, any other row, any table or column. No id appears in this file. Readiness Gates, Guided Setup and Shift Master were retired on 22 Dec 2026 (2027_01_23_110000): this file only
 * says so if one of them is still there, and does nothing to it.
 *
 * ONE THING THE DATABASE ALONE CANNOT FIX: the server's tree drops a row that HAS child rows when none of them is visible, but a row with NO child rows at all is a page. Once the
 * three folders are empty they are served as three pages that go nowhere, at the bottom of the list. CONTRACT 10 assumed the tree hides them; it does not. They need a one-line fold in
 * the front end (the Signals entry is folded in code the same way, hooks/use-sidebar-navigation.ts), or the owner may prefer to keep the folders; the dry run shows both lists.
 *
 * WHO CAN SEE WHAT AFTER IT. Today a page shows only when the role holds View on the module row, on the folder AND on the page. Flat, it needs the module row and the page. Nobody loses
 * an entry. A role that holds View on a page and on the module but NOT on its folder would newly see that page. Before it changes anything this file replays the served menu for every
 * role (and organisation) that holds a right on the module, the way displaySidebarMenu builds it, and REFUSES (nothing changed) when anyone would lose an entry or newly see one.
 * To go ahead knowing who would newly see what, set ORG_SIDEBAR_ACCEPT_REVEALS=1 in the environment of that one command. Rights are not touched in either case.
 *
 * UNDO. Before changing a row it writes a before-image (JSON, format organisation-sidebar-reorder-before-image/1: every touched row with all its columns, the rights held on them, and a
 * fingerprint of everything else) to storage/app/organisation-sidebar/ (override the folder with ORG_SIDEBAR_IMAGE_DIR). If the image cannot be written, nothing is changed.
 * down() puts the four columns of those rows back from the image and files the image away; with no image it refuses plainly. Keep the image with the deploy notes.
 *
 * NEVER APPLIED BY THE BUILD. The owner names this file; then, one host at a time, with --path (pretend shows no rows, so look first with the dry run below):
 *
 *   php docs/organization-management/_evidence/sidebar/sidebar_plan.php dry          (read-only; the connection comes from OM_DB_* in the environment of that command)
 *   php artisan migrate --pretend --path=database/migrations/2027_01_27_110000_reorder_organisation_sidebar_rows.php
 *   php artisan migrate --force --path=database/migrations/2027_01_27_110000_reorder_organisation_sidebar_rows.php
 *   php artisan migrate --force --database=live --path=database/migrations/2027_01_27_110000_reorder_organisation_sidebar_rows.php
 *   php docs/organization-management/_evidence/sidebar/sidebar_plan.php verify --before=<the image>        (after: rows as planned, everything else untouched)
 *
 * MariaDB 10.1 (live): plain selects and updates only; the table is looked up in information_schema; the fingerprint and the replay run in PHP; no JSON column or function.
 */
return new class extends Migration
{
    public const MODULE = '/module/organizational-management';

    public const IMAGE_FORMAT = 'organisation-sidebar-reorder-before-image/1';

    /** The eight pages, top to bottom: access_link => sort_order. */
    public const LEAVES = [
        '/module/organizational-management/organization-setup/organization-profile' => 10,
        '/module/organizational-management/organization-setup/department-management' => 20,
        '/module/organizational-management/organization-setup/centers' => 30,
        '/module/organizational-management/organization-setup/my-department-documents' => 40,
        '/module/organizational-management/user-management/employee-directory' => 50,
        '/module/organizational-management/user-management/role-and-permissions' => 60,
        '/module/organizational-management/compliance-and-discipline/compliance-library' => 70,
        '/module/organizational-management/compliance-and-discipline/disciplinary-library' => 80,
    ];

    /** The three folders: they stay, and trail the list. access_link => sort_order. */
    public const GROUPS = [
        '/module/organizational-management/organization-setup' => 900,
        '/module/organizational-management/user-management' => 910,
        '/module/organizational-management/compliance-and-discipline' => 920,
    ];

    /** Retired on 22 Dec 2026 by 2027_01_23_110000: only looked for, never touched. */
    public const RETIRED = [
        '/organization/setup',
        '/module/organizational-management/organization-setup/shift-master',
        '/module/organizational-management/readiness-gates',
    ];

    /** The only columns this file ever writes. */
    public const COLUMNS = ['sort_order', 'parent_id', 'level', 'icon'];

    // ── up / down ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function up(): void
    {
        $db = $this->db();

        if ($db->pretending()) {
            $this->say('Pretend mode reads no rows, so it cannot show what this file would do. Run docs/organization-management/_evidence/sidebar/sidebar_plan.php dry against the host.');

            return;
        }
        if (! $this->tableExists($db, 'tblmenumaster_g2g') || ! $this->tableExists($db, 'tblgroupwise_rights_g2g')) {
            $this->say('The menu tables are not on this database: nothing to do.');

            return;
        }

        $menu = $this->menuRows($db);
        $plan = $this->plan($menu);

        if ($plan['module'] === 'ambiguous') {
            throw new RuntimeException('Nothing was changed: more than one live row has the address '.self::MODULE.', so the module cannot be told apart. Fix that first.');
        }
        if ($plan['module'] === 'absent') {
            $this->say('This host has no Organization module row ('.self::MODULE.'): nothing to do.');

            return;
        }

        foreach ($plan['retired_present'] as $link) {
            $this->say('Still on this host, and not touched by this file (it was meant to be retired on 22 Dec 2026): '.$link);
        }
        foreach ($plan['absent'] as $link) {
            $this->say('Not on this host, skipped: '.$link);
        }
        foreach ($plan['notes'] as $note) {
            $this->say($note);
        }
        if ($plan['changes'] === []) {
            $this->say('The Organization rows are already in this order: nothing changed.');

            return;
        }

        $rights = $this->rightsRows($db);
        $check = $this->preflight($menu, $this->applyChanges($menu, $plan['changes']), $rights);

        if ($check['lost'] !== []) {
            throw new RuntimeException('Nothing was changed: '.count($check['lost']).' role and organisation pair(s) would lose a menu entry (for example '.$this->example($check['lost']).'). That should not happen; stop and ask before going on.');
        }
        if ($check['revealed'] !== [] && getenv('ORG_SIDEBAR_ACCEPT_REVEALS') !== '1') {
            throw new RuntimeException(
                'Nothing was changed: '.count($check['revealed']).' role and organisation pair(s) would newly see a menu entry they cannot see now (for example '.$this->example($check['revealed']).'). '
                .'That happens when a role holds View on a page and on the module but not on the folder that held the page, or when a page comes in from another module. '
                .'Run docs/organization-management/_evidence/sidebar/sidebar_plan.php dry to see them all. To go ahead anyway, set ORG_SIDEBAR_ACCEPT_REVEALS=1 for this command.'
            );
        }
        if ($check['revealed'] !== []) {
            $this->say(count($check['revealed']).' role and organisation pair(s) will newly see a menu entry (accepted by ORG_SIDEBAR_ACCEPT_REVEALS=1).');
        }

        $imagePath = $this->saveImage($db, $menu, $rights, $plan);
        $this->apply($db, $menu, $rights, $plan);

        $this->say('Moved '.count($plan['changes']).' Organization row(s); checked '.$check['pairs'].' role and organisation pair(s): no entry lost. Before-image: '.$imagePath);
    }

    public function down(): void
    {
        $db = $this->db();

        if ($db->pretending()) {
            $this->say('Pretend mode reads no rows, so it cannot show what this file would put back.');

            return;
        }
        if (! $this->tableExists($db, 'tblmenumaster_g2g')) {
            return;
        }

        $path = $this->imagePath();
        $menu = $this->menuRows($db);

        if (! is_file($path)) {
            $plan = $this->plan($menu);
            if ($plan['module'] !== 'found' || $plan['in_place'] === []) {
                $this->say('Nothing to put back: no row is in the new order and there is no before-image.');

                return;
            }

            throw new RuntimeException(
                'Nothing was changed: some rows are in the new order but the before-image is not at '.$path.', so they cannot be put back from here. '
                .'Use the image taken before the first run (sidebar_plan.php before --out=FILE), or put sort_order, parent_id, level and icon back by hand.'
            );
        }

        $image = json_decode((string) file_get_contents($path), true);
        if (! is_array($image) || ($image['format'] ?? '') !== self::IMAGE_FORMAT || ! is_array($image['menu_rows'] ?? null)) {
            throw new RuntimeException('Nothing was changed: '.$path.' is not a before-image of this file.');
        }
        if (($image['host'] ?? '') !== $this->hostName($db)) {
            throw new RuntimeException('Nothing was changed: the before-image at '.$path." was taken on '".($image['host'] ?? '?')."', not on '".$this->hostName($db)."'.");
        }

        $skipped = [];
        $db->transaction(function () use ($db, $image, &$skipped) {
            foreach ($image['menu_rows'] as $row) {
                $restored = $db->table('tblmenumaster_g2g')
                    ->where('id', $row['id'])
                    ->where('access_link', $row['access_link'])
                    ->update(array_intersect_key($row, array_flip(self::COLUMNS)));

                if ($restored === 0 && ! $this->rowIs($db, $row)) {
                    $skipped[] = (string) $row['access_link'];
                }
            }

            foreach ($this->menuRows($db) as $now) {
                foreach ($image['menu_rows'] as $row) {
                    if ((int) $now['id'] === (int) $row['id'] && (string) $now['access_link'] === (string) $row['access_link']) {
                        foreach (self::COLUMNS as $column) {
                            if (! $this->same($now[$column] ?? null, $row[$column] ?? null)) {
                                throw new RuntimeException('Rolled back: '.$row['access_link'].' did not come back to its old '.$column.'.');
                            }
                        }
                    }
                }
            }
        });

        foreach ($skipped as $link) {
            $this->say('Not on this host any more, skipped: '.$link);
        }

        $archived = $this->archive($path, 'restored');
        $this->say('Put back '.(count($image['menu_rows']) - count($skipped)).' Organization row(s) from the before-image, now filed as '.$archived);
    }

    // ── the plan: pure, shared with the dry-run helper ─────────────────────────────────────────────────────────────────────────────────

    /**
     * What this file would change, from the menu rows as read (arrays, all columns, any status). Reads nothing and writes nothing.
     *
     * @return array{module:string, root?:array, changes:list<array>, in_place:list<string>, absent:list<string>, retired_present:list<string>, notes:list<string>}
     */
    public function plan(array $rows): array
    {
        $byLink = [];
        $childrenOf = [];
        foreach ($rows as $row) {
            if (($row['deleted_at'] ?? null) !== null) {
                continue;
            }
            $link = (string) ($row['access_link'] ?? '');
            if ($link !== '') {
                $byLink[$link][] = $row;
            }
            $childrenOf[(int) ($row['parent_id'] ?? 0)][] = $row;
        }

        $plan = ['module' => 'found', 'changes' => [], 'in_place' => [], 'absent' => [], 'retired_present' => [], 'notes' => []];

        foreach (self::RETIRED as $link) {
            if (isset($byLink[$link])) {
                $plan['retired_present'][] = $link;
            }
        }

        $roots = $byLink[self::MODULE] ?? [];
        if (count($roots) !== 1) {
            $plan['module'] = $roots === [] ? 'absent' : 'ambiguous';

            return $plan;
        }
        $root = $roots[0];
        $level = is_numeric($root['level'] ?? null) ? (int) $root['level'] + 1 : 2;
        $plan['root'] = ['id' => (int) $root['id'], 'level' => $level - 1, 'name' => (string) ($root['menu_name'] ?? '')];

        $targets = [];
        foreach (self::LEAVES as $link => $order) {
            $targets[$link] = ['kind' => 'page', 'to' => ['sort_order' => $order, 'parent_id' => (int) $root['id'], 'level' => $level, 'icon' => null]];
        }
        foreach (self::GROUPS as $link => $order) {
            $targets[$link] = ['kind' => 'folder', 'to' => ['sort_order' => $order, 'icon' => null]];
        }

        foreach ($targets as $link => $target) {
            if (! isset($byLink[$link])) {
                $plan['absent'][] = $link;

                continue;
            }
            foreach ($byLink[$link] as $row) {
                $from = [];
                $differs = false;
                foreach ($target['to'] as $column => $want) {
                    $from[$column] = $row[$column] ?? null;
                    if (! $this->same($from[$column], $want)) {
                        $differs = true;
                    }
                }

                if (! $differs) {
                    $plan['in_place'][] = $link;

                    continue;
                }
                $plan['changes'][] = [
                    'id' => (int) $row['id'],
                    'access_link' => $link,
                    'menu_name' => (string) ($row['menu_name'] ?? ''),
                    'kind' => $target['kind'],
                    'from' => $from,
                    'to' => $target['to'],
                ];
                if ($target['kind'] === 'page' && ! empty($childrenOf[(int) $row['id']])) {
                    $plan['notes'][] = ($row['menu_name'] ?? $link).' has rows of its own under it; they move with it and keep their own level.';
                }
            }
        }

        return $plan;
    }

    /** The menu rows after the plan: every change applied to a copy (the rows as read stay as they were). */
    public function applyChanges(array $rows, array $changes): array
    {
        $byId = [];
        foreach ($changes as $change) {
            $byId[(int) $change['id']] = $change['to'];
        }
        foreach ($rows as $i => $row) {
            if (isset($byId[(int) $row['id']])) {
                $rows[$i] = array_merge($row, $byId[(int) $row['id']]);
            }
        }

        return $rows;
    }

    // ── the served menu, replayed: pure, shared with the dry-run helper ──────────────────────────────────────────────────────────────────

    /**
     * What displaySidebarMenu serves to one profile in one organisation, rebuilt from rows. The same steps in the same order as the controller (tblmenumasterG2gController):
     * rows with status 1 that are not soft-deleted and are open to the organisation (visibleToTenant: an empty list is open to everyone, otherwise FIND_IN_SET), ordered by sort_order;
     * the profile's rights collapsed to one per menu (the row stamped with this organisation wins, else the first read); a node needs its own View; a node that HAS child rows but shows
     * none is dropped; a node with no child rows at all is a page.
     *
     * @param  list<array>  $menuRows  every menu row (any status)
     * @param  list<array>  $profileRights  the rights rows of ONE profile, in the order the database returns them (id)
     */
    public function served(array $menuRows, array $profileRights, string $tenant): array
    {
        $open = [];
        foreach ($menuRows as $row) {
            if (($row['deleted_at'] ?? null) !== null || (int) ($row['status'] ?? 0) !== 1) {
                continue;
            }
            $list = $row['sub_institute_id'] ?? null;
            if ($list === null || $list === '' || ($tenant !== '' && in_array($tenant, explode(',', (string) $list), true))) {
                $open[] = $row;
            }
        }
        usort($open, fn (array $a, array $b) => [$this->orderOf($a), (int) $a['id']] <=> [$this->orderOf($b), (int) $b['id']]);

        $byParent = [];
        foreach ($open as $row) {
            $byParent[$row['parent_id'] ?? ''][] = $row;
        }

        $rightsByMenu = [];
        foreach ($profileRights as $right) {
            $existing = $rightsByMenu[$right['menu_id']] ?? null;
            $isExact = (string) ($right['sub_institute_id'] ?? '') === $tenant;
            if ($existing === null || $isExact) {
                $rightsByMenu[$right['menu_id']] = $right;
            }
        }

        $data = [];
        foreach ($byParent[0] ?? [] as $module) {
            if (! $this->canView($module['id'], $rightsByMenu)) {
                continue;
            }
            $nodes = $this->tree($module['id'], $byParent, $rightsByMenu);
            if (isset($byParent[$module['id']]) && $nodes === []) {
                continue;
            }
            $node = $this->node($module, $rightsByMenu);
            $node['menus'] = $nodes;
            $data[] = $node;
        }

        return $data;
    }

    /**
     * Every access_link the Organization module serves in a tree from served(): the module row's own and each page's (a row without one is named by its label).
     *
     * @return list<string>
     */
    public function moduleLinks(array $data): array
    {
        return $this->linksOf(array_values(array_filter($data, fn (array $module) => ($module['access_link'] ?? null) === self::MODULE)));
    }

    /** Every access_link of a whole served tree, all modules: a page that leaves another module for this one is a loss there. */
    public function allLinks(array $data): array
    {
        return $this->linksOf($data);
    }

    private function linksOf(array $nodes): array
    {
        $links = [];
        $walk = function (array $level) use (&$walk, &$links) {
            foreach ($level as $node) {
                $links[] = (string) ($node['access_link'] ?? '') !== '' ? (string) $node['access_link'] : 'label:'.$node['label'];
                $walk($node['menus'] ?? $node['submenus'] ?? []);
            }
        };
        $walk($nodes);
        sort($links);

        return $links;
    }

    /**
     * Who would lose or newly see an entry. For every profile that holds a right on any menu row, in every organisation it is stamped with (and every organisation a
     * restricted menu row names), the whole served menu (every module) before and after. The three folders are left out of the comparison: a folder that is drawn as a page after the move, or is
     * dropped because the one row left under it shows nothing, is not a page anybody was given. (The module row itself is compared: if it would newly appear, that is reported.)
     *
     * @return array{pairs:int, lost:list<array>, revealed:list<array>}
     */
    public function preflight(array $menuBefore, array $menuAfter, array $rights): array
    {
        $byProfile = [];
        foreach ($rights as $right) {
            $byProfile[(int) $right['profile_id']][] = $right;
        }
        ksort($byProfile);

        $named = [];
        foreach ([$menuBefore, $menuAfter] as $rows) {
            foreach ($rows as $row) {
                foreach (array_filter(explode(',', (string) ($row['sub_institute_id'] ?? ''))) as $id) {
                    $named[trim($id)] = true;
                }
            }
        }

        $result = ['pairs' => 0, 'lost' => [], 'revealed' => []];
        foreach ($byProfile as $profile => $rows) {
            usort($rows, fn (array $a, array $b) => (int) $a['id'] <=> (int) $b['id']);

            $tenants = [];
            foreach ($rows as $right) {
                $stamp = (string) ($right['sub_institute_id'] ?? '');
                if ($stamp !== '') {
                    $tenants[$stamp] = true;
                }
            }
            $tenants = array_keys($tenants + $named) ?: [''];

            foreach ($tenants as $tenant) {
                $tenant = (string) $tenant;
                $result['pairs']++;
                $folders = array_keys(self::GROUPS);
                $was = array_values(array_diff($this->allLinks($this->served($menuBefore, $rows, $tenant)), $folders));
                $will = array_values(array_diff($this->allLinks($this->served($menuAfter, $rows, $tenant)), $folders));

                if ($lost = array_values(array_diff($was, $will))) {
                    $result['lost'][] = ['profile' => $profile, 'tenant' => $tenant, 'links' => $lost];
                }
                if ($new = array_values(array_diff($will, $was))) {
                    $result['revealed'][] = ['profile' => $profile, 'tenant' => $tenant, 'links' => $new];
                }
            }
        }

        return $result;
    }

    // ── the before-image and the fingerprint: pure, shared with the dry-run helper ───────────────────────────────────────────────────────

    /** The before-image of this file's plan: the rows it touches (all columns), the rights held on them, and a fingerprint of everything else. */
    public function image(array $menuRows, array $rightsRows, array $plan, string $host, string $takenAt): array
    {
        $ids = array_map(fn (array $change) => (int) $change['id'], $plan['changes']);

        $touched = array_values(array_filter($menuRows, fn (array $row) => in_array((int) $row['id'], $ids, true)));
        $links = [];
        foreach ($touched as $row) {
            $links[(string) $row['access_link']] = (string) ($row['menu_name'] ?? '');
        }

        return [
            'format' => self::IMAGE_FORMAT,
            'host' => $host,
            'taken_at' => $takenAt,
            'links' => $links,
            'menu_rows' => $touched,
            'rights_rows' => array_values(array_filter($rightsRows, fn (array $right) => in_array((int) $right['menu_id'], $ids, true))),
            'others_fingerprint' => $this->fingerprint($menuRows, $rightsRows, $ids),
        ];
    }

    /**
     * A checksum of every menu row except $skipMenuIds, and of every rights row. All columns but updated_at / created_at, every value as text, so the same rows give the same number
     * whichever driver read them.
     *
     * @return array{menu:array{n:int,crc:string}, rights:array{n:int,crc:string}}
     */
    public function fingerprint(array $menuRows, array $rightsRows, array $skipMenuIds = []): array
    {
        $skip = array_flip(array_map('intval', $skipMenuIds));
        $sum = fn (array $row) => crc32((string) json_encode(array_map(fn ($v) => $v === null ? null : (string) $v, $row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));

        $menu = ['n' => 0, 'crc' => 0];
        foreach ($menuRows as $row) {
            if (isset($skip[(int) $row['id']])) {
                continue;
            }
            unset($row['updated_at']);
            $menu['n']++;
            $menu['crc'] += $sum($row);
        }
        $rights = ['n' => 0, 'crc' => 0];
        foreach ($rightsRows as $row) {
            unset($row['created_at'], $row['updated_at']);
            $rights['n']++;
            $rights['crc'] += $sum($row);
        }

        return [
            'menu' => ['n' => $menu['n'], 'crc' => (string) $menu['crc']],
            'rights' => ['n' => $rights['n'], 'crc' => (string) $rights['crc']],
        ];
    }

    // ── writing ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Saves the before-image BEFORE any row changes; throws (so nothing changes) when it cannot be written and read back. Returns its path. */
    private function saveImage($db, array $menu, array $rights, array $plan): string
    {
        $path = $this->imagePath();

        if (is_file($path)) {
            $old = json_decode((string) file_get_contents($path), true);
            $unused = is_array($old) && ($old['format'] ?? '') === self::IMAGE_FORMAT && $this->nothingAppliedFrom($old, $menu);
            if (! $unused) {
                throw new RuntimeException(
                    'Nothing was changed: a before-image from an earlier run is already at '.$path.' and some rows are still outside the new order. '
                    .'Run down() first (it puts the old order back and files the image away), or move the image away if you are sure it is stale.'
                );
            }
            $this->archive($path, 'unused');
        }

        $directory = dirname($path);
        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Nothing was changed: the before-image folder '.$directory.' could not be created.');
        }

        $image = $this->image($menu, $rights, $plan, $this->hostName($db), date('c'));
        $json = json_encode($image, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($json === false || @file_put_contents($path, $json, LOCK_EX) === false || json_decode((string) @file_get_contents($path), true) === null) {
            throw new RuntimeException('Nothing was changed: the before-image could not be written to '.$path.'.');
        }

        return $path;
    }

    /** One transaction: the four columns of each planned row, then the checks; any failed check rolls everything back. */
    private function apply($db, array $menu, array $rights, array $plan): void
    {
        $ids = array_map(fn (array $change) => (int) $change['id'], $plan['changes']);
        $wasFingerprint = $this->fingerprint($menu, $rights, $ids);

        $db->transaction(function () use ($db, $menu, $plan, $ids, $wasFingerprint) {
            foreach ($plan['changes'] as $change) {
                $db->table('tblmenumaster_g2g')
                    ->where('id', $change['id'])
                    ->where('access_link', $change['access_link'])
                    ->update($change['to']);
            }

            $now = $this->menuRows($db);
            $rightsNow = $this->rightsRows($db);

            $left = $this->plan($now);
            if ($left['changes'] !== []) {
                throw new RuntimeException('Rolled back: '.count($left['changes']).' row(s) are not where the plan put them.');
            }
            if ($this->fingerprint($now, $rightsNow, $ids) !== $wasFingerprint) {
                throw new RuntimeException('Rolled back: something other than the planned rows changed while this ran (or a right did).');
            }

            $statusOf = fn (array $rows) => array_column(array_map(fn ($r) => ['id' => (int) $r['id'], 'status' => (string) ($r['status'] ?? '')], $rows), 'status', 'id');
            if ($statusOf($now) !== $statusOf($menu)) {
                throw new RuntimeException('Rolled back: a row\'s status changed.');
            }
        });
    }

    // ── small things ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function db(): Connection
    {
        return DB::connection($this->getConnection());
    }

    /** The connection's name, as the image's host (dev and live are told apart by it, as in the earlier before-images). */
    private function hostName($db): string
    {
        return (string) ($this->getConnection() ?? config('database.default') ?? $db->getName());
    }

    private function imagePath(): string
    {
        $directory = getenv('ORG_SIDEBAR_IMAGE_DIR') ?: storage_path('app/organisation-sidebar');

        return rtrim((string) $directory, '/\\').DIRECTORY_SEPARATOR.'organisation-sidebar-before-image.json';
    }

    private function archive(string $path, string $why): string
    {
        $target = preg_replace('/\.json$/', '', $path).'.'.$why.'-'.date('Ymd-His').'.json';
        for ($n = 2; is_file($target); $n++) {
            $target = preg_replace('/\.json$/', '', $path).'.'.$why.'-'.date('Ymd-His').'-'.$n.'.json';
        }
        if (! @rename($path, $target)) {
            throw new RuntimeException('The before-image at '.$path.' could not be filed away.');
        }

        return $target;
    }

    /** True when every row of an image still has the values the image holds: the earlier run did not get as far as changing anything. */
    private function nothingAppliedFrom(array $image, array $menu): bool
    {
        $byId = [];
        foreach ($menu as $row) {
            $byId[(int) $row['id']] = $row;
        }
        foreach ($image['menu_rows'] ?? [] as $old) {
            $now = $byId[(int) ($old['id'] ?? 0)] ?? null;
            if ($now === null) {
                return false;
            }
            foreach (self::COLUMNS as $column) {
                if (! $this->same($now[$column] ?? null, $old[$column] ?? null)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function rowIs($db, array $row): bool
    {
        $now = $db->table('tblmenumaster_g2g')->where('id', $row['id'])->where('access_link', $row['access_link'])->first();
        if ($now === null) {
            return false;
        }
        foreach (self::COLUMNS as $column) {
            if (! $this->same($now->$column ?? null, $row[$column] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /** Two column values as the database would hold them: NULL only equals NULL; numbers compare as numbers. */
    private function same(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return (int) $a === (int) $b;
        }

        return (string) $a === (string) $b;
    }

    private function orderOf(array $row): int
    {
        return ($row['sort_order'] ?? null) === null ? PHP_INT_MIN : (int) $row['sort_order'];
    }

    private function canView(mixed $menuId, array $rightsByMenu): bool
    {
        return ($rightsByMenu[$menuId]['can_view'] ?? 0) == 1;
    }

    private function tree(mixed $parentId, array $byParent, array $rightsByMenu): array
    {
        $nodes = [];
        foreach ($byParent[$parentId] ?? [] as $menu) {
            if (! $this->canView($menu['id'], $rightsByMenu)) {
                continue;
            }
            $sub = $this->tree($menu['id'], $byParent, $rightsByMenu);
            if (isset($byParent[$menu['id']]) && $sub === []) {
                continue;
            }
            $node = $this->node($menu, $rightsByMenu);
            $node['submenus'] = $sub;
            $nodes[] = $node;
        }

        return $nodes;
    }

    private function node(array $row, array $rightsByMenu): array
    {
        $right = $rightsByMenu[$row['id']] ?? [];

        return [
            'id' => $row['id'],
            'label' => $row['menu_name'] ?? null,
            'icon' => $row['icon'] ?? null,
            'access_link' => $row['access_link'] ?? null,
            'page_type' => $row['page_type'] ?? null,
            'sort_order' => $row['sort_order'] ?? null,
            'can_view' => (int) ($right['can_view'] ?? 0),
            'can_add' => (int) ($right['can_add'] ?? 0),
            'can_edit' => (int) ($right['can_edit'] ?? 0),
            'can_delete' => (int) ($right['can_delete'] ?? 0),
            'dashboard_right' => (int) ($right['dashboard_right'] ?? 0),
            'is_mobile' => (int) ($right['is_mobile'] ?? 0),
        ];
    }

    private function example(array $pairs): string
    {
        $first = $pairs[0];

        return 'profile '.$first['profile'].($first['tenant'] !== '' ? ' of organisation '.$first['tenant'] : '').': '.implode(', ', array_slice($first['links'], 0, 2));
    }

    private function menuRows($db): array
    {
        return $db->table('tblmenumaster_g2g')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    private function rightsRows($db): array
    {
        return $db->table('tblgroupwise_rights_g2g')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /** information_schema directly: live is MariaDB 10.1. (sqlite, which the tests use, has no information_schema.) */
    private function tableExists($db, string $table): bool
    {
        if ($db->getDriverName() === 'sqlite') {
            return Schema::connection($db->getName())->hasTable($table);
        }

        return $db->select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }

    /** One line to the person running the migration; silent under PHPUnit. */
    private function say(string $line): void
    {
        if (class_exists(TestCase::class, false)) {
            return;
        }
        fwrite(STDOUT, '  '.$line.PHP_EOL);
    }
};
