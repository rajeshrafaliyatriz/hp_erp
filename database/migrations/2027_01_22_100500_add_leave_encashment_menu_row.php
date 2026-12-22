<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The menu row of the page "Leave encashment" (docs/platform-services/master-setup/briefs/track-5-encashment.md, Track 5B): `/module/hrit-solutions/leave-management/leave-encashment`.
 *
 * Unlike the hidden Master setup row, this one is a VISIBLE leaf (`status = 1`) under "Leave management": every person who can open Leave Requests can open it, because the page is for the
 * person's own days (the back end decides who sees what: a request is always the caller's own; an approver sees the people of their leave scope). So its rights are COPIED from the
 * "Leave Requests" row (`/module/hrit-solutions/leave-management/leave-requests`): for every right that row has (one per profile, with its organisation stamp and its verbs: view, add, edit,
 * delete, dashboard right, mobile) the new row gets one the same. A profile that already has a right on the new row is never touched, so a second run adds nothing and a grant somebody
 * changed is theirs.
 *
 * Menu ids differ per host, so every row is found by `access_link`, never by id. If "Leave management" is not on the host there is nothing to hang the row under and nothing is made. If
 * "Leave Requests" is not there the row is made without rights (an administrator grants it in Roles and Permissions).
 *
 * DATA, in its own file (DB-RULES.md "Menu and rights"). Run it on dev with `--path`, one file at a time; live only on the owner's word and after a `zz_probe_` rehearsal:
 *
 *   php artisan migrate --path=database/migrations/2027_01_22_100500_add_leave_encashment_menu_row.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_22_100500_add_leave_encashment_menu_row.php
 *
 * `down()` removes the rights that `up()` copied (the new row's rights of every profile that "Leave Requests" also has) and then the row, unless somebody has since added a right for another
 * profile to it: then that right and the row stay.
 */
return new class extends Migration
{
    private const PARENT_LINK = '/module/hrit-solutions/leave-management';

    private const SIBLING_LINK = '/module/hrit-solutions/leave-management/leave-requests';

    private const ACCESS_LINK = '/module/hrit-solutions/leave-management/leave-encashment';

    public function up(): void
    {
        if (! $this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $parent = DB::table('tblmenumaster_g2g')->where('access_link', self::PARENT_LINK)->orderBy('id')->first();
        $sibling = DB::table('tblmenumaster_g2g')->where('access_link', self::SIBLING_LINK)->orderBy('id')->first();
        $existing = DB::table('tblmenumaster_g2g')->where('access_link', self::ACCESS_LINK)->orderBy('id')->value('id');

        if ($existing === null && $parent === null) {
            return;   // nothing to hang the row under
        }

        $menuId = $existing !== null ? (int) $existing : $this->createRow($parent, $sibling);
        if ($sibling !== null) {
            $this->copyRights((int) $sibling->id, $menuId);
        }
    }

    public function down(): void
    {
        if (! $this->tableExists('tblmenumaster_g2g')) {
            return;
        }

        $menuId = DB::table('tblmenumaster_g2g')->where('access_link', self::ACCESS_LINK)->orderBy('id')->value('id');
        if ($menuId === null) {
            return;
        }

        if ($this->tableExists('tblgroupwise_rights_g2g')) {
            $siblingId = DB::table('tblmenumaster_g2g')->where('access_link', self::SIBLING_LINK)->orderBy('id')->value('id');
            if ($siblingId !== null) {
                $copied = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $siblingId)->pluck('profile_id')->all();
                if ($copied !== []) {
                    DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->whereIn('profile_id', $copied)->delete();
                }
            }
            if (DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->exists()) {
                return;   // a right somebody added later is theirs: the row stays with it
            }
        }

        DB::table('tblmenumaster_g2g')->where('id', $menuId)->delete();
    }

    /** The visible leaf, one level under "Leave management", last among its children. Shaped like its sibling "Leave Requests" where that row exists. */
    private function createRow(object $parent, ?object $sibling): int
    {
        $nextSort = (int) DB::table('tblmenumaster_g2g')->where('parent_id', $parent->id)->max('sort_order');

        return (int) DB::table('tblmenumaster_g2g')->insertGetId([
            'menu_name' => 'Leave encashment',
            'parent_id' => $parent->id,
            'level' => ((int) ($parent->level ?? 0)) + 1,
            'page_type' => $sibling->page_type ?? null,
            'access_link' => self::ACCESS_LINK,
            'icon' => '',
            'status' => 1,
            'sort_order' => $nextSort + 1,
            'sub_institute_id' => $sibling->sub_institute_id ?? ($parent->sub_institute_id ?? null),
            'menu_type' => $sibling->menu_type ?? '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** One right on the new row for every right of the sibling, the same profile, organisation stamp and verbs. Never overwrites a right that is already there. */
    private function copyRights(int $siblingId, int $menuId): void
    {
        if (! $this->tableExists('tblgroupwise_rights_g2g')) {
            return;
        }

        foreach (DB::table('tblgroupwise_rights_g2g')->where('menu_id', $siblingId)->orderBy('id')->get() as $right) {
            $exists = DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->where('profile_id', $right->profile_id)->exists();
            if ($exists) {
                continue;   // never overwrite what somebody already set
            }

            $copy = (array) $right;
            unset($copy['id']);
            $copy['menu_id'] = $menuId;
            if (array_key_exists('created_at', $copy)) {
                $copy['created_at'] = now();
            }
            if (array_key_exists('updated_at', $copy)) {
                $copy['updated_at'] = null;
            }

            DB::table('tblgroupwise_rights_g2g')->insert($copy);
        }
    }

    /** information_schema directly: Schema::hasTable() throws on live's MariaDB 10.1. sqlite (the PHPUnit database) has no information_schema. */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
