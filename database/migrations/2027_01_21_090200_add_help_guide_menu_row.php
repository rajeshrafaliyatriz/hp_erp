<?php

use App\Support\RoleKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HELP GUIDE / SUPPORT, migration 3 of 3 (Docs/platform-services/help-guide/02-CONTRACT.md section 2.3): the right to use Platform Services > Help Guide, `/platform-services/help-guide`.
 *
 * Checked against: PHPUnit (in-memory sqlite) and RUN on dev (`mysql`, MariaDB 10.11) on 21 Dec 2026 (142 rights rows for 142 profiles). NOT run on db3 (`live`, MariaDB 10.1.48): the lead applies it, one file at a time, with the
 * owner's "go" for db3 (runbook: Docs/platform-services/help-guide/04-DB3-ROLLOUT-RUNBOOK.md). DATA, in its own file (DB-RULES 8). Menu ids differ per host, so the row is found by `access_link`.
 *
 * Why a row of its own: the Help API asks for a right per verb (view reads and records what was read; add places a guide; edit changes a placement and reads the insights; delete takes
 * one off). The seven `?module=` rows of Platform Services seed add, edit and delete as 0 and the matrix has no administrator bypass, so the row of this screen is the gate
 * (`platformright:/platform-services/help-guide,<verb>`), shaped like its siblings (`/platform-services/communication`, `/platform-services/fields-configuration`): a hidden leaf
 * (`status = 0`) under the central root. A hidden `/platform-services/%` row is listed by Role and Permissions (RoleRightsService::editableMenuIds), so a Role and Permissions save does not
 * wipe what is written here.
 *
 * What it grants:
 *   - VIEW to every profile that exists (precedent `2026_10_21_120000_grant_document_library_menu_right_to_all_profiles`): help is for everybody who is signed in. A profile created
 *     later has no row and so sees no Help until an administrator gives it one; that is the same gap the Document Library backfill documents and it is not solved here.
 *   - ADD, EDIT and DELETE to administrator profiles only. Every other role opts in later through Role and Permissions.
 * It never overwrites a row somebody already set: a profile that already has a row on this menu is left exactly as it is.
 *
 * `down()` removes EXACTLY what `up()` wrote. `up()` saves a snapshot (`<work dir>/menu-grant-<connection>.json`: the menu id, whether the row was created here, and for each rights row
 * the profile and the four flags it wrote) in the same transaction as the writes, and `down()` deletes a rights row only while it still has the flags that were written (a row an
 * administrator has since changed is theirs), and the menu row only when `up()` created it and nothing else grants on it any more. With no snapshot file (another machine) `down()` falls
 * back to the administrators' full grant only, and never touches the other rows.
 *
 *   php artisan migrate --path=database/migrations/2027_01_21_090200_add_help_guide_menu_row.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_21_090200_add_help_guide_menu_row.php
 */
return new class extends Migration
{
    private const ROOT_ID = 1;                       // "Organizational Management", the parent of Event Bus, Platform Administration, My workflows, Communication and Field settings

    private const ACCESS_LINK = '/platform-services/help-guide';

    public function up(): void
    {
        if (! $this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        DB::transaction(function () {
            [$menuId, $created] = $this->createRow();
            $written = $this->grant($menuId);
            $this->saveSnapshot($menuId, $created, $written);
        });
    }

    public function down(): void
    {
        if (! $this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $menuId = DB::table('tblmenumaster_g2g')->where('access_link', self::ACCESS_LINK)->value('id');
        if ($menuId === null) {
            $this->forgetSnapshot();

            return;
        }

        $snapshot = $this->readSnapshot();
        $hasRights = $this->tableExists('tblgroupwise_rights_g2g');

        DB::transaction(function () use ($menuId, $snapshot, $hasRights) {
            if ($hasRights) {
                if ($snapshot !== null && (int) ($snapshot['menu_id'] ?? 0) === (int) $menuId) {
                    foreach ((array) ($snapshot['rights'] ?? []) as $right) {
                        DB::table('tblgroupwise_rights_g2g')
                            ->where('menu_id', $menuId)->where('profile_id', (int) $right['profile_id'])
                            ->where('can_view', (int) $right['can_view'])->where('can_add', (int) $right['can_add'])
                            ->where('can_edit', (int) $right['can_edit'])->where('can_delete', (int) $right['can_delete'])
                            ->delete();
                    }
                } elseif ($this->tableExists('tbluserprofilemaster')) {
                    // no snapshot: only the administrators' full grant is recognisable as ours
                    $administrators = DB::table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name'])
                        ->filter(fn ($profile) => RoleKey::fromProfile($profile) === 'administrator')->pluck('id')->all();
                    if ($administrators !== []) {
                        DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->whereIn('profile_id', $administrators)
                            ->where('can_view', 1)->where('can_add', 1)->where('can_edit', 1)->where('can_delete', 1)->delete();
                    }
                }

                if (DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->exists()) {
                    return;   // somebody else grants on it now: the row stays, and so do their grants
                }
            }

            if ($snapshot === null || (bool) ($snapshot['menu_created'] ?? false)) {
                DB::table('tblmenumaster_g2g')->where('id', $menuId)->delete();
            }
        });

        $this->forgetSnapshot();
    }

    /** @return array{0: int, 1: bool} the row's id and whether this run created it */
    private function createRow(): array
    {
        $existing = DB::table('tblmenumaster_g2g')->where('access_link', self::ACCESS_LINK)->value('id');
        if ($existing !== null) {
            return [(int) $existing, false];
        }

        $nextSort = (int) DB::table('tblmenumaster_g2g')->where('parent_id', self::ROOT_ID)->max('sort_order');

        $id = (int) DB::table('tblmenumaster_g2g')->insertGetId([
            'menu_name' => 'Help Guide',
            'parent_id' => self::ROOT_ID,
            'level' => 2,
            'page_type' => null,
            'access_link' => self::ACCESS_LINK,
            'icon' => '',
            'status' => 0,
            'sort_order' => $nextSort + 1,
            'sub_institute_id' => null,
            'menu_type' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$id, true];
    }

    /**
     * View for every profile, add / edit / delete for administrators; never over a row that exists.
     *
     * @return list<array{profile_id: int, can_view: int, can_add: int, can_edit: int, can_delete: int}> what was written
     */
    private function grant(int $menuId): array
    {
        if (! $this->tableExists('tblgroupwise_rights_g2g') || ! $this->tableExists('tbluserprofilemaster')) {
            return [];
        }

        $columns = ['id', 'sub_institute_id', 'role_key', 'name'];
        if (Schema::hasColumn('tbluserprofilemaster', 'deleted_at')) {
            $columns[] = 'deleted_at';
        }
        $profiles = DB::table('tbluserprofilemaster')->get($columns);
        $written = [];

        foreach ($profiles as $profile) {
            if (isset($profile->deleted_at) && $profile->deleted_at !== null) {
                continue;
            }

            if (DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->where('profile_id', $profile->id)->exists()) {
                continue;   // never overwrite what somebody already set
            }

            $administrator = RoleKey::fromProfile($profile) === 'administrator';
            $flags = ['can_view' => 1, 'can_add' => $administrator ? 1 : 0, 'can_edit' => $administrator ? 1 : 0, 'can_delete' => $administrator ? 1 : 0];

            DB::table('tblgroupwise_rights_g2g')->insert([
                'sub_institute_id' => $profile->sub_institute_id,
                'menu_id' => $menuId,
                'profile_id' => $profile->id,
                'dashboard_right' => 0,
                'is_mobile' => 0,
                'created_at' => now(),
            ] + $flags);

            $written[] = ['profile_id' => (int) $profile->id] + $flags;
        }

        return $written;
    }

    private function snapshotPath(): string
    {
        $dir = (string) (config('help_guides.work_dir') ?: storage_path('app/help-guides'));

        return rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'menu-grant-' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string) DB::getDefaultConnection()) . '.json';
    }

    /** Merged with an earlier snapshot of the same host, so a second run of up() (new profiles since) adds to it and never loses what the first wrote. */
    private function saveSnapshot(int $menuId, bool $created, array $written): void
    {
        $path = $this->snapshotPath();
        if (! is_dir(dirname($path)) && ! @mkdir(dirname($path), 0775, true) && ! is_dir(dirname($path))) {
            throw new RuntimeException('The snapshot folder could not be made: ' . dirname($path));
        }

        $previous = $this->readSnapshot();
        $same = $previous !== null && (int) ($previous['menu_id'] ?? 0) === $menuId;
        $snapshot = [
            'format' => 'help-guide-menu-grant/1',
            'connection' => (string) DB::getDefaultConnection(),
            'menu_id' => $menuId,
            'menu_created' => $created || ($same && (bool) ($previous['menu_created'] ?? false)),
            'rights' => array_merge($same ? (array) ($previous['rights'] ?? []) : [], $written),
            'written_at' => now()->toDateTimeString(),
        ];

        if (@file_put_contents($path, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
            throw new RuntimeException('The snapshot could not be written: ' . $path);
        }
    }

    private function readSnapshot(): ?array
    {
        $path = $this->snapshotPath();
        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function forgetSnapshot(): void
    {
        @unlink($this->snapshotPath());
    }

    /** information_schema directly: older code in this repo found Schema::hasTable() throwing on live. sqlite (the PHPUnit database) has no information_schema. */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
