<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Puts the Social Posts screen where the owner wants it in the sidebar: Sales & Marketing > Marketing > Social Media Publishing. The 2027_02_06_090100 migration put the row directly
 * under the Sales & Marketing root; the Marketing group (/module/crm/marketing) already holds Leads, Campaigns and the other marketing screens.
 *
 * The row is the SAME row (same id, same access_link, so every right granted on it and the screen's own route checks carry over); only its parent, level, order and label change.
 * The sidebar shows a row only when its parent is shown too (tblmenumasterG2gController::buildMenuTree), so the row is moved only if nobody who can see it today would lose it:
 * a profile that can see the row AND the root but cannot see the Marketing group would lose it, and then nothing is changed. No right is granted here (an ancestor is never granted).
 * Guarded and repeatable; down() puts the row back under the root with its old label.
 */
return new class extends Migration
{
    private const LINK = '/module/crm/marketing/social-posts';

    private const ROOT = '/module/crm';

    private const GROUP = '/module/crm/marketing';

    private const OLD_NAME = 'Social Posts';

    private const NEW_NAME = 'Social Media Publishing';

    public function up(): void
    {
        if (! Schema::hasTable('tblmenumaster_g2g')) {
            return;
        }
        $rootId = (int) DB::table('tblmenumaster_g2g')->where('access_link', self::ROOT)->value('id');
        $groupId = $rootId === 0 ? 0 : (int) DB::table('tblmenumaster_g2g')->where('access_link', self::GROUP)->where('parent_id', $rootId)->value('id');
        $row = DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->first();
        if ($groupId === 0 || ! $row || (int) $row->parent_id === $groupId) {
            // No Marketing group on this host, no Social Posts row yet, or already moved: nothing to do (a changed label still gets applied below).
            $row && $this->rename($row);

            return;
        }
        if ($this->wouldHideFromAnyone((int) $row->id, $rootId, $groupId)) {
            return;
        }
        DB::table('tblmenumaster_g2g')->where('id', $row->id)->update([
            'parent_id' => $groupId, 'level' => 3, 'sort_order' => 3, 'menu_name' => $row->menu_name === self::OLD_NAME ? self::NEW_NAME : $row->menu_name, 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('tblmenumaster_g2g')) {
            return;
        }
        $rootId = (int) DB::table('tblmenumaster_g2g')->where('access_link', self::ROOT)->value('id');
        $row = DB::table('tblmenumaster_g2g')->where('access_link', self::LINK)->first();
        if ($rootId === 0 || ! $row) {
            return;
        }
        DB::table('tblmenumaster_g2g')->where('id', $row->id)->update([
            'parent_id' => $rootId, 'level' => 2, 'sort_order' => 72, 'menu_name' => $row->menu_name === self::NEW_NAME ? self::OLD_NAME : $row->menu_name, 'updated_at' => now(),
        ]);
    }

    private function rename(object $row): void
    {
        if ($row->menu_name === self::OLD_NAME) {
            DB::table('tblmenumaster_g2g')->where('id', $row->id)->update(['menu_name' => self::NEW_NAME, 'updated_at' => now()]);
        }
    }

    /** True when some profile sees the row and the root today but has no view right on the Marketing group, so moving the row would hide it from them. */
    private function wouldHideFromAnyone(int $menuId, int $rootId, int $groupId): bool
    {
        if (! Schema::hasTable('tblgroupwise_rights_g2g')) {
            return false;
        }
        $sees = fn (int $id) => DB::table('tblgroupwise_rights_g2g')->where('menu_id', $id)->where('can_view', 1)->pluck('profile_id')->all();
        $affected = array_intersect($sees($menuId), $sees($rootId));

        return array_diff($affected, $sees($groupId)) !== [];
    }
};
