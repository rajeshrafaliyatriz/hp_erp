<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Takes the "Support Projects" row out of the menu, with a way back (DB-RULES item 8). The Support Projects sub-module was removed (owner decision, 22 Dec 2026: Project Management stays as
 * it was, plus the Gantt): its screens and routes are gone from the code, and this command takes its menu row and the rights hung on it out of the database. It is NOT run by a deploy: the
 * lead runs it once per host (dry run, then --apply with a before-image), and THIS COMMAND AND ITS TEST ARE DELETED AFTER THAT RUN. (The drop migration of 2027_01_2x deletes the same row
 * if it is still there, so a host that never ran this command ends in the same state.)
 *
 *   php artisan support-projects:retire-menu                                   DRY RUN (the default): prints the menu row and the rights it would delete; only SELECT statements are sent
 *   php artisan support-projects:retire-menu --apply --before-image=<file>     saves the JSON before-image of every row it will delete to <file> FIRST (required; it will not overwrite
 *                                                                              a file that is already there), then deletes the rights, then the menu row, in ONE transaction, and
 *                                                                              forgets the cached menu id
 *   php artisan support-projects:retire-menu --restore=<file>                  puts the rows of a before-image back with their own ids; refuses (and writes nothing) when one of those
 *                                                                              ids or the address is taken; when every row is already back it does nothing
 *   --connection=<name>                                                        without it only the dev host (or the sqlite test database) is used; any other host must be NAMED
 *
 * It looks at ONE address: the menu rows whose `access_link` is exactly `/module/crm/support/projects` (tblmenumaster_g2g) and every right granted on them (tblgroupwise_rights_g2g). A row
 * with any other address is never selected and never deleted (the delete statement repeats the address). A row that still has children is left alone and reported: deleting it would orphan
 * them. Idempotent: when no row has the address there is nothing to do and no before-image is written. No table, column or other row is touched: the Support Root, the Tickets and FAQ rows,
 * the project tables and the ticket links all stay, and so does every other right.
 *
 * Exit code: 0 done or nothing to do, 1 the delete or the restore could not be completed, 2 the command could not run (bad option, refused host, missing or foreign file, missing table).
 */
class SupportProjectsRetireMenu extends Command
{
    public const FORMAT = 'support-projects-retire-menu-before-image/1';

    /** The menu row the removed Support Projects screens hung their rights on (matched by access_link, never by id: the ids differ between hosts). */
    public const MENU_LINK = '/module/crm/support/projects';

    protected $signature = 'support-projects:retire-menu
        {--apply : Delete the Support Projects menu row and its rights (default: show what would be deleted)}
        {--before-image= : With --apply: the file the JSON before-image is written to (required; an existing file is not overwritten)}
        {--restore= : A before-image file written by an --apply run: put its rows back}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}';

    protected $description = 'Dry run by default: remove the Support Projects menu row and its rights (it moved into Project Management). --apply saves a before-image first; --restore puts the rows back.';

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
        $restore = $this->option('restore');
        $restore = is_string($restore) && $restore !== '' ? $restore : null;
        $image = $this->option('before-image');
        $image = is_string($image) && $image !== '' ? $image : null;
        if ($apply && $restore !== null) {
            $this->error('--apply and --restore are two different runs: do one, check, then the other.');

            return self::INVALID;
        }
        if ($apply && $image === null) {
            $this->error('--apply needs --before-image=<file>: the rows are saved there first, and nothing is deleted without it.');

            return self::INVALID;
        }

        $db = DB::connection($explicit);
        $schema = $db->getSchemaBuilder();
        if (! $schema->hasTable('tblmenumaster_g2g') || ! $schema->hasTable('tblgroupwise_rights_g2g')) {
            $this->error('This connection has no tblmenumaster_g2g / tblgroupwise_rights_g2g. Nothing was done.');

            return self::INVALID;
        }

        $this->line('support-projects:retire-menu - ' . ($restore !== null ? 'RESTORE of ' . $restore : ($apply ? 'APPLY' : 'DRY RUN (nothing is written)')) . ' on connection ' . ($explicit ?? config('database.default')));

        return $restore !== null ? $this->undo($db, $restore) : $this->retire($db, $apply, $image, $explicit ?? (string) config('database.default'));
    }

    // ------------------------------------------------------------------ dry run and apply

    private function retire($db, bool $apply, ?string $imagePath, string $connection): int
    {
        $menu = $db->table('tblmenumaster_g2g')->where('access_link', self::MENU_LINK)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $ids = array_map(fn (array $r) => (int) $r['id'], $menu);
        if ($ids === []) {
            $this->line('Nothing to do: no menu row has the address ' . self::MENU_LINK . '.');

            return self::SUCCESS;
        }
        $children = $db->table('tblmenumaster_g2g')->whereIn('parent_id', $ids)->orderBy('id')->get(['id', 'menu_name', 'access_link', 'parent_id'])->all();
        $rights = $db->table('tblgroupwise_rights_g2g')->whereIn('menu_id', $ids)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        foreach ($menu as $r) {
            $this->line(sprintf('  menu row %d "%s" (parent %s, status %s, organisation scope "%s", access_link %s)', $r['id'], $r['menu_name'] ?? '', $r['parent_id'] ?? '-', $r['status'] ?? '-', $r['sub_institute_id'] ?? '', $r['access_link']));
        }
        foreach ($rights as $r) {
            $this->line(sprintf('  right %d on menu row %d: profile %s, organisation %s, view/add/edit/delete %s/%s/%s/%s', $r['id'], $r['menu_id'], $r['profile_id'] ?? '-', $r['sub_institute_id'] ?? '-',
                $r['can_view'] ?? '-', $r['can_add'] ?? '-', $r['can_edit'] ?? '-', $r['can_delete'] ?? '-'));
        }
        $this->line(sprintf('  %d menu row(s) [ids %s] and %d right(s) [ids %s] (tblmenumaster_g2g, tblgroupwise_rights_g2g)', count($menu), implode(', ', $ids), count($rights), $rights === [] ? '-' : implode(', ', array_map(fn (array $r) => (string) $r['id'], $rights))));

        if ($children !== []) {
            foreach ($children as $c) {
                $this->line(sprintf('  REFUSED: row %d "%s" (%s) is a child of a row to delete; it would be orphaned', $c->id, $c->menu_name ?? '', $c->access_link ?? ''));
            }
            $this->line('Nothing was written: move or delete the children first.');

            return $apply ? self::FAILURE : self::SUCCESS;
        }
        if (! $apply) {
            $this->line(sprintf('%d menu row(s) and %d right(s) would be deleted. Nothing was written. Add --apply --before-image=<file> to delete them (the before-image is saved first).', count($menu), count($rights)));

            return self::SUCCESS;
        }

        if (is_file($imagePath) && filesize($imagePath) > 0) {
            $this->error("{$imagePath} is already there: it may be the before-image of an earlier run, so it is not overwritten and nothing was deleted. Name another file.");

            return self::INVALID;
        }
        $image = ['format' => self::FORMAT, 'taken_at' => now()->toIso8601String(), 'connection' => $connection, 'link' => self::MENU_LINK, 'menu' => $menu, 'rights' => $rights];
        if (! $this->save($imagePath, $image)) {
            $this->error("The before-image could not be saved to {$imagePath}, so nothing was deleted.");

            return self::FAILURE;
        }
        $this->line(sprintf('Before-image of %d menu row(s) and %d right(s) saved to %s (undo with --restore=%s)', count($menu), count($rights), $imagePath, $imagePath));

        try {
            $db->transaction(function () use ($db, $ids): void {
                $db->table('tblgroupwise_rights_g2g')->whereIn('menu_id', $ids)->delete();
                // The address is repeated: whatever the ids say, a row with another address is never deleted.
                $db->table('tblmenumaster_g2g')->whereIn('id', $ids)->where('access_link', self::MENU_LINK)->delete();
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was deleted)');

            return self::FAILURE;
        }
        $this->forgetMenuId();
        $left = $db->table('tblmenumaster_g2g')->where('access_link', self::MENU_LINK)->count() + $db->table('tblgroupwise_rights_g2g')->whereIn('menu_id', $ids)->count();
        $this->line($left === 0
            ? sprintf('DONE: menu row(s) %s and %d right(s) are gone. Running it again changes nothing.', implode(', ', $ids), count($rights))
            : "INCOMPLETE: {$left} row(s) are still there.");

        return $left === 0 ? self::SUCCESS : self::FAILURE;
    }

    // ------------------------------------------------------------------ the way back

    private function undo($db, string $path): int
    {
        $image = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($image) || ($image['format'] ?? null) !== self::FORMAT || ! is_array($image['menu'] ?? null) || ! is_array($image['rights'] ?? null)) {
            $this->error("{$path} is not a before-image written by this command.");

            return self::INVALID;
        }
        $menu = $image['menu'];
        $rights = $image['rights'];
        foreach ($menu as $r) {
            if (! is_array($r) || ($r['access_link'] ?? null) !== self::MENU_LINK) {
                $this->error('REFUSED: the file holds a menu row with another address; this command restores only ' . self::MENU_LINK . '. Nothing was restored.');

                return self::FAILURE;
            }
        }
        $ids = array_map(fn (array $r) => (int) $r['id'], $menu);
        $rightIds = array_map(fn (array $r) => (int) $r['id'], $rights);
        foreach ($rights as $r) {
            if (! is_array($r) || ! in_array((int) ($r['menu_id'] ?? 0), $ids, true)) {
                $this->error('REFUSED: the file holds a right that is not on one of its menu rows. Nothing was restored.');

                return self::FAILURE;
            }
        }

        // Already back, exactly as the image says: nothing to do, and nothing is written.
        $present = $db->table('tblmenumaster_g2g')->whereIn('id', $ids)->where('access_link', self::MENU_LINK)->count();
        $presentRights = $rightIds === [] ? 0 : $db->table('tblgroupwise_rights_g2g')->whereIn('id', $rightIds)->count();
        if ($ids !== [] && $present === count($ids) && $presentRights === count($rightIds)) {
            $this->line('Nothing to do: every row of the before-image is already there.');

            return self::SUCCESS;
        }

        $taken = $db->table('tblmenumaster_g2g')->where(fn ($q) => $q->whereIn('id', $ids)->orWhere('access_link', self::MENU_LINK))->count();
        if ($taken > 0 || $presentRights > 0) {
            $this->line(sprintf('REFUSED: %d menu row(s) and %d right(s) already hold these ids or this address; nothing was restored.', $taken, $presentRights));

            return self::FAILURE;
        }

        try {
            $db->transaction(function () use ($db, $menu, $rights): void {
                foreach ($menu as $r) {
                    $db->table('tblmenumaster_g2g')->insert($r);
                }
                foreach ($rights as $r) {
                    $db->table('tblgroupwise_rights_g2g')->insert($r);
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was restored)');

            return self::FAILURE;
        }
        $this->forgetMenuId();
        $this->line(sprintf('RESTORED: menu row(s) %s and %d right(s) put back with their own ids.', implode(', ', $ids), count($rights)));

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ plumbing

    /** MenuRight::idForAccessLink() remembers a menu id for five minutes: forget it so a deleted or restored row is seen at once. */
    private function forgetMenuId(): void
    {
        try {
            Cache::forget('menu_id_for_link:' . self::MENU_LINK);
        } catch (\Throwable) {
            // a cache that cannot be reached only means the old id is remembered until it expires
        }
    }

    private function save(string $path, array $image): bool
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }

        return @file_put_contents($path, json_encode($image, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false
            && json_decode((string) file_get_contents($path), true) === json_decode(json_encode($image), true);
    }
}
