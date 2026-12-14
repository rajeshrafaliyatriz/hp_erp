<?php
/**
 * THE db3 CHANGE of the Roles and Permissions review (14 Dec 2026). Authorised by the owner in chat: "db3 ma pan change kari de je karvanu hoi ee".
 *
 *   php Docs/platform-services/roles-permissions/_evidence/rp_db3_apply.php            # DRY RUN: prints the plan, writes nothing
 *   php Docs/platform-services/roles-permissions/_evidence/rp_db3_apply.php --apply    # writes, in ONE transaction, and saves the before-image and the undo
 *
 * db3 only (the connection named `db3` = `live`, 128.199.17.97, MariaDB 10.1.48, not strict). No schema change: every table and column the new code needs is already there
 * (checked with rp_db_schema_check.php). What it changes, and nothing else:
 *
 *   A. ADDITIVE. An Administrator profile that has no View on the Role and Permissions screen (and on the menus above it) is given View on the missing ones. The new back end
 *      refuses to save the Administrator role without that View (RP-011), and an administrator without it cannot open the screen at all: profiles 37 (tenant 13) and 40
 *      (tenant 14) were in that state. View only, stamped with the profile's own organisation, and only where there is no row at all for that (profile, menu): an existing row
 *      is never overwritten.
 *   B. ONE GUARDED UPDATE (RP-017). A person of organisation 9 whose profile is organisation 7's Administrator profile is moved to organisation 9's OWN Administrator profile:
 *      user 55, the only person of organisation 9, active, never signed in. The two profiles grant the same menus with the same flags except menu 481 (Simulation Learning),
 *      which is organisation 7's. Guarded: it runs only if the person is still on profile 19 in organisation 9 and organisation 9 has exactly one Administrator profile.
 *
 * Not touched on purpose (they need the owner's word, see 02-DECISIONS-GUJARATI.md D4): the inactive user 23 on another organisation's profile, user 3's is_admin flag, the
 * roles that grant no screen, the rights under hidden parents, duplicate and orphan rows.
 *
 * Idempotent: a second run finds nothing to do.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

const CONN = 'db3';
const SCREEN_LINK = '/module/organizational-management/user-management/role-and-permissions';
const PERSON = 55;
const FROM_PROFILE = 19;
const PERSON_TENANT = 9;

$apply = in_array('--apply', $argv, true);
$db = DB::connection(CONN);
$host = config('database.connections.' . CONN . '.host');

if ($host !== '128.199.17.97') {
    fwrite(STDERR, "refusing: connection " . CONN . " points at $host, not the db3 host\n");
    exit(2);
}

$plan = ['mode' => $apply ? 'APPLY' : 'DRY RUN', 'connection' => CONN, 'host' => $host, 'at' => date('c'), 'inserts' => [], 'updates' => [], 'skipped' => []];

// ---- A. Administrator profiles without View on the screen and the menus above it ---------------------------------------------------------------------------------------
$screen = $db->table('tblmenumaster_g2g')->where('access_link', SCREEN_LINK)->whereNull('deleted_at')->first(['id', 'parent_id']);
if (!$screen) {
    fwrite(STDERR, "the screen's menu row was not found\n");
    exit(3);
}

$chain = [];
$id = (int) $screen->id;
while ($id > 0 && count($chain) < 10) {
    $chain[] = $id;
    $id = (int) $db->table('tblmenumaster_g2g')->where('id', $id)->value('parent_id');
}
$plan['menu_chain_screen_to_root'] = $chain;

$profiles = $db->table('tbluserprofilemaster as p')
    ->where('p.role_key', 'administrator')->whereNull('p.deleted_at')->where('p.status', 1)
    ->whereNotExists(function ($q) use ($screen) {
        $q->select(DB::raw(1))->from('tblgroupwise_rights_g2g as r')->whereColumn('r.profile_id', 'p.id')->where('r.menu_id', $screen->id)->where('r.can_view', 1);
    })
    ->orderBy('p.id')->get(['p.id', 'p.sub_institute_id']);

foreach ($profiles as $profile) {
    foreach ($chain as $menuId) {
        $existing = $db->table('tblgroupwise_rights_g2g')->where('profile_id', $profile->id)->where('menu_id', $menuId)->get(['id', 'can_view']);

        if ($existing->contains(fn ($r) => (int) $r->can_view === 1)) {
            continue;   // already viewable
        }
        if ($existing->isNotEmpty()) {
            $plan['skipped'][] = ['profile' => (int) $profile->id, 'menu' => $menuId, 'why' => 'a row exists with View off: not overwritten, needs a person to decide'];
            continue;
        }
        $plan['inserts'][] = [
            'profile_id' => (int) $profile->id, 'menu_id' => $menuId, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0,
            'sub_institute_id' => (string) $profile->sub_institute_id,
        ];
    }
}

// ---- B. one person on another organisation's Administrator profile ---------------------------------------------------------------------------------------------------
$person = $db->table('tbluser')->where('id', PERSON)->first(['id', 'sub_institute_id', 'user_profile_id', 'status', 'is_admin']);
$own = $db->table('tbluserprofilemaster')->where('sub_institute_id', PERSON_TENANT)->where('role_key', 'administrator')->whereNull('deleted_at')->pluck('id')->all();
$fromTenant = (int) $db->table('tbluserprofilemaster')->where('id', FROM_PROFILE)->value('sub_institute_id');

if ($person && (int) $person->sub_institute_id === PERSON_TENANT && (int) $person->user_profile_id === FROM_PROFILE && count($own) === 1 && $fromTenant !== PERSON_TENANT) {
    $plan['updates'][] = ['table' => 'tbluser', 'id' => PERSON, 'column' => 'user_profile_id', 'from' => FROM_PROFILE, 'to' => (int) $own[0], 'before_image' => (array) $person];
} else {
    $plan['skipped'][] = ['person' => PERSON, 'why' => 'already corrected, or the guard does not hold (person, organisation, profile, exactly one own Administrator profile)'];
}

if (!$apply) {
    echo json_encode($plan, JSON_PRETTY_PRINT), "\n";
    echo "\nDRY RUN: nothing was written. Run again with --apply to write.\n";
    exit(0);
}

// ---- APPLY: one transaction ------------------------------------------------------------------------------------------------------------------------------------------------
$insertedIds = [];
$db->transaction(function () use ($db, $plan, &$insertedIds) {
    foreach ($plan['inserts'] as $row) {
        $insertedIds[] = (int) $db->table('tblgroupwise_rights_g2g')->insertGetId($row + ['created_at' => now()]);
    }
    foreach ($plan['updates'] as $u) {
        $changed = $db->table($u['table'])->where('id', $u['id'])->where($u['column'], $u['from'])->where('sub_institute_id', PERSON_TENANT)->update([$u['column'] => $u['to']]);
        if ($changed !== 1) {
            throw new RuntimeException('the guarded update changed ' . $changed . ' rows instead of 1: rolled back');
        }
    }
});

$undo = [];
if ($insertedIds) {
    $undo[] = 'DELETE FROM tblgroupwise_rights_g2g WHERE id IN (' . implode(',', $insertedIds) . ');';
}
foreach ($plan['updates'] as $u) {
    $undo[] = "UPDATE {$u['table']} SET {$u['column']} = {$u['from']} WHERE id = {$u['id']} AND {$u['column']} = {$u['to']};";
}

$record = $plan + ['inserted_rights_row_ids' => $insertedIds, 'undo_sql' => $undo];
$file = __DIR__ . '/db3-change-20261214.json';
file_put_contents($file, json_encode($record, JSON_PRETTY_PRINT));
echo json_encode($record, JSON_PRETTY_PRINT), "\n";
echo "\nAPPLIED in one transaction. Before-image and undo saved to $file\n";
