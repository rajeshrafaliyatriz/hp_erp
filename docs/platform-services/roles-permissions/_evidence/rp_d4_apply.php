<?php
/**
 * D4, the data corrections of the Roles and Permissions review, on ONE database (14 Dec 2026). Authorised by the owner in chat: "d4 haa" (after "db3 ma pan change kari de je karvanu hoi ee").
 *
 *   php Docs/platform-services/roles-permissions/_evidence/rp_d4_apply.php --connection=db3            # DRY RUN: prints the plan, writes nothing
 *   php Docs/platform-services/roles-permissions/_evidence/rp_d4_apply.php --connection=db3 --apply    # writes, in ONE transaction, and saves the before-image and the undo
 *   (the same with --connection=mysql for the DEV database, 202.47.117.220)
 *
 * No schema change. Four guarded steps; each finds nothing to do on a second run (idempotent). It supersedes rp_db3_apply.php (steps A and B are that script's two changes).
 *
 *   A. ADDITIVE. An Administrator profile with no View on the Role and Permissions screen (and the menus above it) is given View on the missing ones (view only, stamped with the profile's
 *      own organisation, never overwriting an existing row). Profiles 37 and 40.
 *   B. ONE GUARDED UPDATE (RP-017). User 55 (organisation 9, the only person there) moves from organisation 7's Administrator profile (19) to organisation 9's OWN (25).
 *   C. ONE GUARDED UPDATE (RP-017). User 23 (organisation 1, INACTIVE) moves from organisation 6's Administrator profile (16) to organisation 1's own Administrator profile (1): the account
 *      keeps the role it had, inside its own organisation. Guard: the person is inactive, not deleted, and the organisation has exactly one Administrator profile.
 *   D. ADDITIVE. An active profile that grants NO screen at all and has no rights row of any kind, with at least one active person on it, is given the same rows as its organisation's
 *      Employee profile (the baseline every member gets: on db3 organisation 18's Executive role gets "Main Dashboard", View only), so those people can sign in to something. Only
 *      standard roles (role_key set); the legacy roles with no key are left to the owner. Never overwrites a row.
 *
 * NOT done here, on purpose (the owner's call, 02-DECISIONS-GUJARATI.md): user 3's is_admin flag (a legacy flag the modern code does not use: 46 of 60 administrators do not carry it),
 * the roles that have nobody on them, the rights under hidden parents, orphan and duplicate rows.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

const SCREEN_LINK = '/module/organizational-management/user-management/role-and-permissions';
const HOSTS = ['db3' => '128.199.17.97', 'mysql' => '202.47.117.220'];

$apply = in_array('--apply', $argv, true);
$conn = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--connection=')) {
        $conn = substr($arg, strlen('--connection='));
    }
}
if (!isset(HOSTS[$conn ?? ''])) {
    fwrite(STDERR, "usage: --connection=db3|mysql [--apply]\n");
    exit(2);
}

$db = DB::connection($conn);
$host = config('database.connections.' . $conn . '.host');
if ($host !== HOSTS[$conn]) {
    fwrite(STDERR, "refusing: connection $conn points at $host, not " . HOSTS[$conn] . "\n");
    exit(2);
}

$plan = ['mode' => $apply ? 'APPLY' : 'DRY RUN', 'connection' => $conn, 'host' => $host, 'at' => date('c'), 'inserts' => [], 'updates' => [], 'skipped' => []];

$hasRow = fn (int $profile, int $menu) => $db->table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->where('menu_id', $menu)->exists();

// ---- A. Administrator profiles without View on the screen and the menus above it ------------------------------------------------------------------------------------------------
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

$profiles = $db->table('tbluserprofilemaster as p')->where('p.role_key', 'administrator')->whereNull('p.deleted_at')->where('p.status', 1)
    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('tblgroupwise_rights_g2g as r')->whereColumn('r.profile_id', 'p.id')->where('r.menu_id', $screen->id)->where('r.can_view', 1))
    ->orderBy('p.id')->get(['p.id', 'p.sub_institute_id']);

foreach ($profiles as $profile) {
    foreach ($chain as $menuId) {
        $existing = $db->table('tblgroupwise_rights_g2g')->where('profile_id', $profile->id)->where('menu_id', $menuId)->get(['id', 'can_view']);
        if ($existing->contains(fn ($r) => (int) $r->can_view === 1)) {
            continue;
        }
        if ($existing->isNotEmpty()) {
            $plan['skipped'][] = ['step' => 'A', 'profile' => (int) $profile->id, 'menu' => $menuId, 'why' => 'a row exists with View off: not overwritten'];
            continue;
        }
        $plan['inserts'][] = ['step' => 'A', 'profile_id' => (int) $profile->id, 'menu_id' => $menuId, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0,
            'sub_institute_id' => (string) $profile->sub_institute_id];
    }
}

// ---- B and C. one person each, on another organisation's Administrator profile ------------------------------------------------------------------------------------------------------
$move = function (string $step, int $userId, int $tenant, int $fromProfile, bool $mustBeInactive) use ($db, &$plan) {
    $person = $db->table('tbluser')->where('id', $userId)->first(['id', 'sub_institute_id', 'user_profile_id', 'status', 'is_admin', 'deleted_at']);
    $own = $db->table('tbluserprofilemaster')->where('sub_institute_id', $tenant)->where('role_key', 'administrator')->whereNull('deleted_at')->pluck('id')->all();
    $fromTenant = (int) $db->table('tbluserprofilemaster')->where('id', $fromProfile)->value('sub_institute_id');

    $holds = $person && (int) $person->sub_institute_id === $tenant && (int) $person->user_profile_id === $fromProfile && $person->deleted_at === null
        && count($own) === 1 && $fromTenant !== $tenant && (!$mustBeInactive || (int) $person->status === 0);

    if ($holds) {
        $plan['updates'][] = ['step' => $step, 'table' => 'tbluser', 'id' => $userId, 'column' => 'user_profile_id', 'from' => $fromProfile, 'to' => (int) $own[0], 'tenant' => $tenant,
            'before_image' => ['id' => (int) $person->id, 'sub_institute_id' => (int) $person->sub_institute_id, 'user_profile_id' => (int) $person->user_profile_id, 'status' => (int) $person->status, 'is_admin' => (int) $person->is_admin]];
    } else {
        $plan['skipped'][] = ['step' => $step, 'user' => $userId, 'why' => 'already corrected, or a guard does not hold (person, organisation, profile, inactive where required, exactly one own Administrator profile)'];
    }
};
$move('B', 55, 9, 19, false);
$move('C', 23, 1, 16, true);

// ---- D. active standard-role profiles with people on them and no right at all: the organisation's Employee baseline --------------------------------------------------------------------
$empty = $db->table('tbluserprofilemaster as p')->where('p.status', 1)->whereNull('p.deleted_at')->whereNotNull('p.role_key')->where('p.role_key', '<>', 'employee')
    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('tblgroupwise_rights_g2g as r')->whereColumn('r.profile_id', 'p.id'))
    ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('tbluser as u')->whereColumn('u.user_profile_id', 'p.id')->whereNull('u.deleted_at')->where('u.status', 1))
    ->orderBy('p.id')->get(['p.id', 'p.sub_institute_id', 'p.role_key']);

foreach ($empty as $profile) {
    $baselineProfiles = $db->table('tbluserprofilemaster')->where('sub_institute_id', $profile->sub_institute_id)->where('role_key', 'employee')->whereNull('deleted_at')->where('status', 1)->pluck('id')->all();
    if (count($baselineProfiles) !== 1) {
        $plan['skipped'][] = ['step' => 'D', 'profile' => (int) $profile->id, 'why' => 'the organisation has no single Employee profile to take the baseline from'];
        continue;
    }
    $rows = $db->table('tblgroupwise_rights_g2g')->where('profile_id', $baselineProfiles[0])->where('can_view', 1)->get(['menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile']);
    if ($rows->isEmpty()) {
        $plan['skipped'][] = ['step' => 'D', 'profile' => (int) $profile->id, 'why' => 'the Employee profile grants nothing either'];
        continue;
    }
    foreach ($rows as $row) {
        $plan['inserts'][] = ['step' => 'D', 'profile_id' => (int) $profile->id, 'menu_id' => (int) $row->menu_id, 'can_view' => (int) $row->can_view, 'can_add' => (int) $row->can_add, 'can_edit' => (int) $row->can_edit,
            'can_delete' => (int) $row->can_delete, 'dashboard_right' => (int) $row->dashboard_right, 'is_mobile' => (int) $row->is_mobile, 'sub_institute_id' => (string) $profile->sub_institute_id,
            'baseline_from_profile' => (int) $baselineProfiles[0]];
    }
}

if (!$apply) {
    echo json_encode($plan, JSON_PRETTY_PRINT), "\n\nDRY RUN: nothing was written. Run again with --apply to write.\n";
    exit(0);
}

// ---- APPLY: one transaction ---------------------------------------------------------------------------------------------------------------------------------------------------------
$insertedIds = [];
$db->transaction(function () use ($db, $plan, &$insertedIds) {
    foreach ($plan['inserts'] as $row) {
        $columns = array_diff_key($row, ['step' => 1, 'baseline_from_profile' => 1]);
        $insertedIds[] = (int) $db->table('tblgroupwise_rights_g2g')->insertGetId($columns + ['created_at' => now()]);
    }
    foreach ($plan['updates'] as $u) {
        $changed = $db->table($u['table'])->where('id', $u['id'])->where($u['column'], $u['from'])->where('sub_institute_id', $u['tenant'])->update([$u['column'] => $u['to']]);
        if ($changed !== 1) {
            throw new RuntimeException('a guarded update changed ' . $changed . ' rows instead of 1: everything is rolled back');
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
$file = __DIR__ . '/d4-change-' . $conn . '-20261214.json';
file_put_contents($file, json_encode($record, JSON_PRETTY_PRINT));
echo json_encode($record, JSON_PRETTY_PRINT), "\n\nAPPLIED in one transaction on $conn. Before-image and undo saved to $file\n";
