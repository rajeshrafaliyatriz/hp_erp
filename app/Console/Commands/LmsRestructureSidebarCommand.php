<?php

namespace App\Console\Commands;

use App\Services\Lms\LmsSidebar;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Re-groups the LMS sidebar by who uses it (S5, owner decision D5, 9 Dec 2026): Learn, Team Learning (new), Training Operations, Administration, Competency Assessments.
 * The sidebar is DATA (tblmenumaster_g2g + the rights rows), so this is a data change and it needs the owner's word per database.
 *
 *   LMS
 *    Learn                  (was "Learning")          Overview, My Learning, Learning Catalog, Sessions & Calendar*, Certificates & Records*, Simulation Learning*, My Competency Assessment
 *    Team Learning          NEW group                 Team Progress (NEW leaf)
 *    Training Operations    (was "Training & Records") Assignments, Capability Gap Inbox
 *    Administration         (unchanged)               Course Builder, Administration & Governance
 *    Competency Assessments (was "Assessments")       at the LMS level
 *   (* moved here from Training & Records / the LMS level.) The hidden legacy rows (77, 78, 79, 327) are never touched.
 *
 *   php artisan lms:restructure-sidebar                              DRY RUN (the default): the tree before and after, who sees what, every right it would write; only SELECT is sent
 *   php artisan lms:restructure-sidebar --apply                      saves a before-image, changes the rows in ONE transaction, saves a summary
 *   php artisan lms:restructure-sidebar --rollback=<image.json> --apply    puts back exactly what the image recorded
 *   --accept-drift                                                   apply even though some profile would lose (or newly gain) a leaf the dry run lists
 *   --connection=<name>                                              without it only the dev host (or the sqlite test database) is used; any other host must be named AND the owner must have said go
 *   --image-dir=<directory>                                          where the before-image and the summary are written (default Docs/lms-audit/_evidence/sidebar)
 *
 * It changes menu NAMES, PARENTS, LEVELS and ORDER, and creates the two Team Learning rows; access links never change, so every route and every right keyed by link keeps working.
 * Rows are found by access link (the ids differ between hosts) and ids are never assumed.
 *
 * VISIBILITY IS PRESERVED, AND MEASURED (not assumed): for every profile of every organisation the set of LMS leaves it sees is computed before and after with the rule
 * tblmenumasterG2gController::displaySidebarMenu uses (LmsSidebar::visible). A moved leaf's new parent is Learn; a profile that holds the leaf and its old parent but not Learn would
 * lose the leaf, so Learn is granted VIEW - but ONLY when that reveals nothing else (the leaf-only trap, memory g2g-leaf-only-grant: a dormant row under Learn would come alive). When it
 * would reveal something, Learn is NOT granted, the profile and the rows it would have revealed are listed, and --apply refuses unless --accept-drift is given. A profile that would newly see a
 * leaf (it holds Learn and the leaf but not the old parent) is listed the same way. Nothing is ever revoked and no right is written for the two new rows (lms:grant-team-learning does that).
 *
 * The other traps (memory g2g-rights-table-traps, g2g-role-key-null-on-app-host, g2g-menu-hide-wipes-rights):
 *   - A rights row is found by profile + menu ONLY. `sub_institute_id` on a rights row is text and is never used to find or scope anything; a NEW row is stamped with the text the profile's
 *     other rows carry (else the organisation id), like the rows the Role & Permissions screen writes.
 *   - It never hides a menu row (status 0 on a menu wipes its rights on the next Role & Permissions save); rollback DELETES the two rows it created, and only when nothing refers to them.
 *   - An individual override on the row (`right_view` deny) is never touched: a deny still wins. Those profiles are listed.
 *   - Re-running changes nothing.
 */
class LmsRestructureSidebarCommand extends Command
{
    public const FORMAT = 'lms-restructure-sidebar/1';

    protected $signature = 'lms:restructure-sidebar
        {--apply : Write the changes (default: show what would be written)}
        {--accept-drift : Apply even though some profile would lose or newly gain a leaf (they are listed in the dry run)}
        {--rollback= : Path of a before-image written by an earlier --apply: puts back exactly that (needs --apply)}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the before-image and the summary (default Docs/lms-audit/_evidence/sidebar)}';

    protected $description = 'Dry run by default: regroup the LMS sidebar (Learn / Team Learning / Training Operations / Administration / Competency Assessments) without changing who sees what. --apply writes (before-image first); --rollback restores.';

    public function handle(): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $apply = (bool) $this->option('apply');
        $db = DB::connection($explicit);
        foreach (['tblmenumaster_g2g' => ['id', 'menu_name', 'parent_id', 'level', 'access_link', 'status', 'sort_order'], 'tblgroupwise_rights_g2g' => ['id', 'menu_id', 'profile_id', 'can_view'], 'tbluserprofilemaster' => ['id', 'name', 'sub_institute_id']] as $table => $columns) {
            if (! LmsSidebar::canRead($db, $table, $columns)) {
                $this->error("This connection has no usable {$table}. Nothing was done.");

                return self::INVALID;
            }
        }

        $rollback = $this->option('rollback');
        if (is_string($rollback) && $rollback !== '') {
            return $this->rollback($db, $rollback, $apply);
        }

        $rows = LmsSidebar::rows($db);
        $plan = LmsSidebar::plan($rows);
        if ($plan['error'] !== null) {
            $this->error($plan['error']);

            return self::INVALID;
        }

        $this->line('lms:restructure-sidebar - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' on connection ' . ($explicit ?? config('database.default')));

        $rights = $this->plannedRights($db, $rows, $plan);
        $this->printTree('BEFORE', $rows, (int) $plan['root_id'], $rights['seen_before'], []);
        $this->printTree('AFTER', $plan['after'], (int) $plan['root_id'], $rights['seen_after'], array_map(fn ($c) => $c['tmp_id'], $plan['creates']));

        foreach ($plan['skipped'] as $link => $why) {
            $this->line("  skipped {$link}: {$why}");
        }
        $this->line(sprintf('Menu rows: %d to rename / move / re-order, %d to create, %d already as wanted.', count($plan['updates']), count($plan['creates']), count(LmsSidebar::TREE) - count($plan['skipped']) - count($plan['updates']) - count($plan['creates'])));
        foreach ($plan['updates'] as $id => $u) {
            $changes = [];
            foreach ($u['after'] as $field => $value) {
                $changes[] = "{$field}: " . json_encode($u['before'][$field] ?? null) . ' -> ' . json_encode($value);
            }
            $this->line(sprintf('    row %d %s  %s', $id, $u['link'], implode(', ', $changes)));
        }
        foreach ($plan['creates'] as $c) {
            $this->line(sprintf('    NEW row %s "%s" under %s (level %d, order %d)', $c['link'], $c['values']['menu_name'], $c['parent_link'], $c['values']['level'], $c['values']['sort_order']));
        }

        $this->line(sprintf(
            'Profiles: %d examined, %d see some of the LMS today; %d would keep every leaf as it is; %d need Learn (%d row(s) turned on, %d new view-only row(s)); %d cannot be repaired without revealing something else or over an individual deny; %d would newly see a leaf.',
            $rights['profiles'], $rights['seeing'], $rights['unchanged'], $rights['repaired'], count($rights['updates']), count($rights['inserts']), $rights['blocked'], $rights['gained_profiles']
        ));
        foreach ($rights['lines'] as $line) {
            $this->line('    ' . $line);
        }

        $changes = count($plan['updates']) + count($plan['creates']) + count($rights['updates']) + count($rights['inserts']);
        if ($changes === 0) {
            $this->line('Nothing to do. Nothing was written.');

            return self::SUCCESS;
        }
        $drift = $rights['blocked'] + $rights['gained_profiles'];
        if ($drift > 0 && ! (bool) $this->option('accept-drift')) {
            $this->line("{$drift} profile(s) would lose or newly gain a leaf (listed above)." . ($apply ? ' Nothing was written. Fix those rights first, or run again with --accept-drift if the owner accepts it.' : ' --apply will refuse until they are resolved or --accept-drift is given.'));
            if ($apply) {
                return self::FAILURE;
            }
        }
        if (! $apply) {
            $this->line('Nothing was written. Add --apply to write it; a before-image is saved first.');

            return self::SUCCESS;
        }

        // ---- apply: before-image, then ONE transaction
        $stamp = now()->format('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $beforePath = $this->folder() . "/restructure-sidebar-{$stamp}-before.json";
        $menuIds = array_keys($plan['updates']);
        $ruleIds = array_map(fn ($u) => $u['id'], $rights['updates']);
        $before = [
            'format' => self::FORMAT, 'kind' => 'before-image', 'taken_at' => now()->toIso8601String(), 'connection' => $explicit ?? config('database.default'),
            'menu_rows' => $menuIds === [] ? [] : $db->table('tblmenumaster_g2g')->whereIn('id', $menuIds)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'menu_inserts' => array_map(fn ($c) => $c['link'], $plan['creates']),
            'rights_rows' => $ruleIds === [] ? [] : $db->table('tblgroupwise_rights_g2g')->whereIn('id', $ruleIds)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'rights_inserts' => array_map(fn ($i) => ['profile_id' => $i['profile_id'], 'menu_id' => $i['menu_id']], $rights['inserts']),
        ];
        if (! $this->save($beforePath, $before)) {
            $this->error("The before-image could not be saved to {$beforePath}, so nothing was written.");

            return self::FAILURE;
        }
        $this->line("Before-image saved to {$beforePath}");

        $done = ['menu_updated' => 0, 'menu_created' => 0, 'rights_updated' => 0, 'rights_inserted' => 0];
        try {
            $db->transaction(function () use ($db, $plan, $rights, &$done): void {
                foreach ($plan['updates'] as $id => $u) {
                    $done['menu_updated'] += $db->table('tblmenumaster_g2g')->where('id', $id)->update($u['after'] + ['updated_at' => now()]);
                }
                $real = [];
                foreach ($plan['creates'] as $c) {
                    $values = $c['values'];
                    if ((int) $values['parent_id'] < 0) {
                        $values['parent_id'] = $real[(int) $values['parent_id']];
                    }
                    $real[$c['tmp_id']] = (int) $db->table('tblmenumaster_g2g')->insertGetId($values + ['created_at' => now(), 'updated_at' => now()]);
                    $done['menu_created']++;
                }
                foreach ($rights['updates'] as $u) {
                    $done['rights_updated'] += $db->table('tblgroupwise_rights_g2g')->where('id', $u['id'])->where('can_view', 0)->update(['can_view' => 1]);
                }
                foreach ($rights['inserts'] as $i) {
                    if ($db->table('tblgroupwise_rights_g2g')->where('profile_id', $i['profile_id'])->where('menu_id', $i['menu_id'])->exists()) {
                        continue;
                    }
                    $db->table('tblgroupwise_rights_g2g')->insert([
                        'menu_id' => $i['menu_id'], 'profile_id' => $i['profile_id'], 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0,
                        'sub_institute_id' => $i['stamp'], 'created_at' => now(),
                    ]);
                    $done['rights_inserted']++;
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was written)');

            return self::FAILURE;
        }

        $summaryPath = $this->folder() . "/restructure-sidebar-{$stamp}-summary.json";
        $this->save($summaryPath, [
            'format' => self::FORMAT, 'kind' => 'summary', 'written_at' => now()->toIso8601String(), 'connection' => $explicit ?? config('database.default'), 'done' => $done,
            'accepted_drift' => $drift, 'undo' => "php artisan lms:restructure-sidebar --rollback={$beforePath} --apply" . ($explicit ? " --connection={$explicit}" : ''),
        ]);
        $this->line("Summary saved to {$summaryPath}");
        $this->line(sprintf(
            'DONE: %d menu row(s) changed, %d created, %d right(s) turned on, %d inserted. Running it again changes nothing. To undo: --rollback=%s --apply',
            $done['menu_updated'], $done['menu_created'], $done['rights_updated'], $done['rights_inserted'], $beforePath
        ));

        return $done['menu_updated'] === count($plan['updates']) && $done['menu_created'] === count($plan['creates']) && $done['rights_updated'] === count($rights['updates']) && $done['rights_inserted'] <= count($rights['inserts'])
            ? self::SUCCESS : self::FAILURE;
    }

    /**
     * For every profile: the leaves it sees before and after, and the rights that keep them. Reads only.
     *
     * @param  array<int, array<string,mixed>>  $rows
     * @return array{profiles:int, seeing:int, unchanged:int, repaired:int, blocked:int, gained_profiles:int, updates:list<array>, inserts:list<array>, lines:list<string>, seen_before:array<int,int>, seen_after:array<int,int>}
     */
    private function plannedRights($db, array $rows, array $plan): array
    {
        $rootId = (int) $plan['root_id'];
        $after = $plan['after'];

        // every menu id that sits under the LMS root before or after, so the rights rows are read once
        $menuIds = [];
        foreach ([$rows, $after] as $tree) {
            foreach ($tree as $id => $row) {
                if ($id > 0 && ($id === $rootId || in_array($rootId, LmsSidebar::ancestors($tree, (int) $id), true))) {
                    $menuIds[$id] = true;
                }
            }
        }
        $menuIds = array_keys($menuIds);

        $profiles = $db->table('tbluserprofilemaster')->whereNull('deleted_at')->orderBy('id')->get(['id', 'name', 'role_key', 'sub_institute_id']);
        $byProfile = [];
        foreach (array_chunk($menuIds, 500) as $chunk) {
            foreach ($db->table('tblgroupwise_rights_g2g')->whereIn('menu_id', $chunk)->orderBy('id')->get() as $r) {
                $byProfile[(int) $r->profile_id][(int) $r->menu_id][] = (array) $r;
            }
        }
        $stamps = $this->stamps($db, $profiles->pluck('id')->map(fn ($v) => (int) $v)->all());

        $out = ['profiles' => 0, 'seeing' => 0, 'unchanged' => 0, 'repaired' => 0, 'blocked' => 0, 'gained_profiles' => 0, 'updates' => [], 'inserts' => [], 'lines' => [], 'seen_before' => [], 'seen_after' => []];

        foreach ($profiles as $profile) {
            $out['profiles']++;
            $pid = (int) $profile->id;
            $tenant = (int) ($profile->sub_institute_id ?? 0);
            $menus = $byProfile[$pid] ?? [];
            $flat = array_merge([], ...array_values($menus));
            $held = LmsSidebar::held($flat, $tenant);

            $b = LmsSidebar::visible($rows, $held, $tenant, $rootId);
            $a0 = LmsSidebar::visible($after, $held, $tenant, $rootId);
            if ($b['leaves'] !== []) {
                $out['seeing']++;
            }

            $lost = array_keys(array_diff_key($b['leaves'], $a0['leaves']));
            $final = $a0;
            $label = sprintf('tenant %d profile %d "%s"', $tenant, $pid, $profile->name);

            if ($lost !== []) {
                // the ancestors (in the NEW tree) a lost leaf is missing
                $candidates = [];
                foreach ($lost as $leaf) {
                    foreach (LmsSidebar::ancestors($after, (int) $leaf) as $anc) {
                        if (empty($held[$anc])) {
                            $candidates[$anc] = true;
                        }
                    }
                }
                $grants = [];
                $overridden = [];
                foreach (array_keys($candidates) as $anc) {
                    $g = LmsSidebar::viewGrant($menus[$anc] ?? [], $tenant);
                    $g['state'] === 'override' ? $overridden[] = $anc : $grants[$anc] = $g;
                }
                $held2 = $held;
                foreach (array_keys($grants) as $anc) {
                    $held2[$anc] = true;
                }
                $a2 = LmsSidebar::visible($after, $held2, $tenant, $rootId);
                $extras = array_keys(array_diff_key(array_diff_key($a2['leaves'], $a0['leaves']), array_flip($lost)));

                if ($overridden !== []) {
                    $out['blocked']++;
                    $out['lines'][] = "{$label}: NOT repaired - an individual deny on " . LmsSidebar::names($after, $overridden) . ' stays and still wins; it loses ' . LmsSidebar::names($rows, $lost);
                } elseif ($extras !== []) {
                    $out['blocked']++;
                    $out['lines'][] = "{$label}: Learn NOT granted - it would also reveal " . LmsSidebar::names($after, $extras) . '; it loses ' . LmsSidebar::names($rows, $lost);
                } else {
                    $out['repaired']++;
                    foreach ($grants as $anc => $g) {
                        if ($g['state'] === 'update') {
                            foreach ($g['ids'] as $rid) {
                                $out['updates'][] = ['id' => $rid, 'profile_id' => $pid, 'menu_id' => $anc];
                            }
                        } else {
                            $out['inserts'][] = ['profile_id' => $pid, 'menu_id' => $anc, 'stamp' => $stamps[$pid] ?? (string) $tenant];
                        }
                    }
                    $out['lines'][] = "{$label}: VIEW on " . LmsSidebar::names($after, array_keys($grants)) . ' (' . implode(', ', array_map(fn ($g) => $g['state'] === 'insert' ? 'new view-only row' : 'row turned on', $grants)) . ') keeps ' . LmsSidebar::names($rows, $lost);
                    $final = $a2;
                }
            }

            $gained = array_keys(array_diff_key($final['leaves'], $b['leaves']));
            if ($gained !== []) {
                $out['gained_profiles']++;
                $out['lines'][] = "{$label}: would newly see " . LmsSidebar::names($after, $gained) . ' (it holds the leaf and its new parent but not the old parent)';
            }
            if ($lost === [] && $gained === []) {
                $out['unchanged']++;
            }

            foreach (array_keys($b['nodes']) as $n) {
                $out['seen_before'][$n] = ($out['seen_before'][$n] ?? 0) + 1;
            }
            foreach (array_keys($final['nodes']) as $n) {
                $out['seen_after'][$n] = ($out['seen_after'][$n] ?? 0) + 1;
            }
        }

        return $out;
    }

    /** @return array<int,string> profile id => the organisation text its first rights row carries */
    private function stamps($db, array $profileIds): array
    {
        if ($profileIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($profileIds, 500) as $chunk) {
            $first = $db->table('tblgroupwise_rights_g2g')->whereIn('profile_id', $chunk)->selectRaw('profile_id, MIN(id) as first_id')->groupBy('profile_id')->pluck('first_id', 'profile_id');
            if ($first->isEmpty()) {
                continue;
            }
            $texts = $db->table('tblgroupwise_rights_g2g')->whereIn('id', $first->values()->all())->pluck('sub_institute_id', 'id');
            foreach ($first as $pid => $rid) {
                $text = $texts[$rid] ?? null;
                if ($text !== null && $text !== '') {
                    $out[(int) $pid] = (string) $text;
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<int, array<string,mixed>>  $rows
     * @param  array<int,int>  $seen  menu id => how many profiles see it
     * @param  list<int>  $new  ids of rows this command would create
     */
    private function printTree(string $title, array $rows, int $rootId, array $seen, array $new): void
    {
        $this->line("LMS sidebar {$title} (a row shows when the profile holds it and everything above it; the number is how many profiles see it)");
        $children = [];
        foreach ($rows as $row) {
            $children[(int) $row['parent_id']][] = $row;
        }
        $print = function (int $id, int $depth) use (&$print, $rows, $children, $seen, $new): void {
            $row = $rows[$id];
            $hidden = (int) $row['status'] !== 1 ? '  (hidden)' : '';
            $flag = in_array($id, $new, true) ? '  NEW' : '';
            $this->line(sprintf(
                '  %s%s [%s] order %d%s%s',
                str_repeat('  ', $depth), $row['menu_name'], $id > 0 ? $id : 'new', (int) $row['sort_order'], $hidden === '' ? '  seen by ' . ($seen[$id] ?? 0) : $hidden, $flag
            ));
            $kids = $children[$id] ?? [];
            usort($kids, fn ($a, $b) => [(int) $a['sort_order'], (int) $a['id']] <=> [(int) $b['sort_order'], (int) $b['id']]);
            foreach ($kids as $kid) {
                $print((int) $kid['id'], $depth + 1);
            }
        };
        $print($rootId, 0);
    }

    private function rollback($db, string $path, bool $apply): int
    {
        $image = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($image) || ($image['format'] ?? null) !== self::FORMAT || ($image['kind'] ?? null) !== 'before-image'
            || ! is_array($image['menu_rows'] ?? null) || ! is_array($image['menu_inserts'] ?? null) || ! is_array($image['rights_rows'] ?? null) || ! is_array($image['rights_inserts'] ?? null)) {
            $this->error("{$path} is not a before-image written by this command. Nothing was done.");

            return self::INVALID;
        }
        $this->line('lms:restructure-sidebar ROLLBACK - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - ' . count($image['menu_rows']) . ' menu row(s) to put back, ' . count($image['menu_inserts']) . ' created row(s) to remove, '
            . count($image['rights_rows']) . ' right(s) to put back and ' . count($image['rights_inserts']) . ' inserted right(s) to remove, from the image taken ' . ($image['taken_at'] ?? '?'));

        // the two rows this command created can only go when nothing refers to them: a right given to them (lms:grant-team-learning) has to be rolled back first
        $created = [];
        foreach ($image['menu_inserts'] as $link) {
            $id = $db->table('tblmenumaster_g2g')->where('access_link', $link)->whereNull('deleted_at')->value('id');
            if ($id !== null) {
                $created[(int) $id] = $link;
            }
        }
        if ($created !== [] && $db->table('tblgroupwise_rights_g2g')->whereIn('menu_id', array_keys($created))->exists()) {
            $this->error('Rights have been given on the Team Learning rows since (lms:grant-team-learning). Roll that back first, then this. Nothing was done.');

            return self::INVALID;
        }
        foreach ($image['menu_rows'] as $r) {
            $this->line(sprintf('  menu row %d: back to "%s", parent %s, level %s, order %s', $r['id'], $r['menu_name'], $r['parent_id'], $r['level'], $r['sort_order']));
        }
        foreach ($created as $id => $link) {
            $this->line("  menu row {$id} {$link}: removed (the row this command created)");
        }
        if (! $apply) {
            $this->line('Nothing was written. Add --apply to put it back.');

            return self::SUCCESS;
        }

        $restored = 0;
        $removed = 0;
        $rightsRestored = 0;
        $rightsRemoved = 0;
        try {
            $db->transaction(function () use ($db, $image, $created, &$restored, &$removed, &$rightsRestored, &$rightsRemoved): void {
                foreach ($image['rights_rows'] as $r) {
                    $rightsRestored += $db->table('tblgroupwise_rights_g2g')->where('id', $r['id'])->update(['can_view' => (int) $r['can_view']]);
                }
                foreach ($image['rights_inserts'] as $i) {
                    // only a row that is still exactly the view-only row this command wrote is removed; a row somebody has since edited stays
                    $rightsRemoved += $db->table('tblgroupwise_rights_g2g')->where('profile_id', $i['profile_id'])->where('menu_id', $i['menu_id'])
                        ->where('can_view', 1)->where('can_add', 0)->where('can_edit', 0)->where('can_delete', 0)->where('dashboard_right', 0)->whereNull('right_view')->delete();
                }
                foreach ($image['menu_rows'] as $r) {
                    $restored += $db->table('tblmenumaster_g2g')->where('id', $r['id'])->update([
                        'menu_name' => $r['menu_name'], 'parent_id' => $r['parent_id'], 'level' => $r['level'], 'sort_order' => $r['sort_order'], 'updated_at' => $r['updated_at'] ?? null,
                    ]);
                }
                if ($created !== []) {
                    $removed += $db->table('tblmenumaster_g2g')->whereIn('id', array_keys($created))->delete();
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was changed)');

            return self::FAILURE;
        }
        $this->line("DONE: {$restored} menu row(s) put back, {$removed} created row(s) removed, {$rightsRestored} right(s) put back, {$rightsRemoved} inserted right(s) removed.");

        return self::SUCCESS;
    }

    private function folder(): string
    {
        $given = $this->option('image-dir');

        return rtrim(is_string($given) && $given !== '' ? $given : base_path('Docs/lms-audit/_evidence/sidebar'), '/\\');
    }

    private function save(string $path, array $data): bool
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }

        return @file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false
            && json_decode((string) file_get_contents($path), true) === json_decode(json_encode($data), true);
    }
}
