<?php
/**
 * CONTROLLED TEST RECORDS for the module-view oracle (21 Dec 2026, track O). Writes to the DEV database only (the app's own connection, 202.47.117.220 hp_erp).
 *
 *   php au_module_seed.php <session-file.json OUTSIDE the repository>
 *
 * Creates TWO throwaway organisations with the sentinel ids 99701 ("A") and 99702 ("B"):
 *   A: an administrator (a_admin), an auditor (a_auditor) and a plain employee (a_employee)      B: an administrator (b_admin)
 * and mints a Sanctum token per person into the session file (never printed, never in the repository).
 * 99001..99610 belong to other sessions: never touched. Existing organisations, people and permissions are only READ (the rights of an existing Administrator profile are copied).
 *
 * BASELINE. Before it writes anything the script records every row that ALREADY carries a sentinel id (on 21 Dec there were 26 `g2g_graph_outbox` rows left by an earlier use of the
 * same ids, created 11:46: they are not ours) in au_module_manifest.json `baseline_rows`, and au_module_cleanup.php never deletes those. The seed's own writes are read back from
 * the binary log (the engine's view) and stored in the manifest `inserted`, so the cleanup can prove net zero per table.
 * Safe to run twice? No: it refuses when sentinel organisation/people/profile rows already exist.
 */

require __DIR__ . '/au_module_common.php';
require __DIR__ . '/au_binlog.php';

au_boot();

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

const SOURCE_ADMIN_PROFILE = 16; // an existing Administrator profile whose rights rows are COPIED (read only) as the test administrators' rights
const AUDIT_LINK = '/settings?s=audit';

$sessionFile = $argv[1] ?? null;
if (!$sessionFile) {
    fwrite(STDERR, "usage: php au_module_seed.php <session-file.json outside the repo>\n");
    exit(2);
}
$sessionDir = realpath(dirname($sessionFile));
if ($sessionDir === false || str_starts_with(strtolower(str_replace('\\', '/', $sessionDir)), strtolower(str_replace('\\', '/', au_root())) . '/')) {
    fwrite(STDERR, "refusing: the session file holds tokens and must be OUTSIDE the repository (got " . $sessionFile . ")\n");
    exit(2);
}

foreach (['school_setup' => 'id', 'tbluser' => 'sub_institute_id', 'tbluserprofilemaster' => 'sub_institute_id'] as $table => $column) {
    if (DB::table($table)->whereIn($column, AU_SENTINELS)->exists()) {
        fwrite(STDERR, "refusing to run: rows for the sentinel organisations already exist in $table. Run au_module_cleanup.php first.\n");
        exit(3);
    }
}
$source = DB::table('tbluserprofilemaster')->where('id', SOURCE_ADMIN_PROFILE)->first(['id', 'name', 'role_key']);
if (!$source || $source->role_key !== 'administrator') {
    fwrite(STDERR, 'refusing: profile ' . SOURCE_ADMIN_PROFILE . ' is not an Administrator profile here (' . json_encode($source) . ")\n");
    exit(3);
}

// ---- BASELINE: sentinel rows that exist BEFORE we write anything (not ours: never deleted)
$tenantTables = au_tenant_tables();
$baseline = ['rows' => [], 'sweep_seconds' => 0];
$sweep = au_sweep();
$baseline['sweep_seconds'] = $sweep['seconds'];
foreach ($sweep['counts'] as $table => $n) {
    $pk = array_map(static fn ($r) => $r->COLUMN_NAME, DB::select("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_KEY = 'PRI' ORDER BY ORDINAL_POSITION", [$table]));
    if (count($pk) !== 1) {
        fwrite(STDERR, "refusing: $table already holds $n sentinel rows and has no single-column primary key, so they cannot be told apart from ours later\n");
        exit(3);
    }
    [$column, $values] = au_tenant_predicate($tenantTables[$table]);
    $baseline['rows'][$table] = ['pk' => $pk[0], 'ids' => DB::table($table)->whereIn($column, $values)->pluck($pk[0])->all()];
}

/** Insert only the columns this host really has (a migration is not a schema). */
function put(string $table, array $row): int
{
    $columns = array_flip(Schema::getColumnListing($table));

    return (int) DB::table($table)->insertGetId(array_intersect_key($row, $columns));
}

$attach = AuBinlog::attach();
$mark = AuBinlog::mark();

$manifest = ['organisations' => AU_SENTINELS, 'profiles' => [], 'users' => [], 'baseline_rows' => $baseline['rows'], 'created_at' => date('c')];
$session = [];

DB::transaction(function () use (&$manifest, &$session) {
    [$A, $B] = AU_SENTINELS;
    foreach ([$A => 'AU MODULE ORG A (delete me)', $B => 'AU MODULE ORG B (delete me)'] as $id => $name) {
        DB::table('school_setup')->insert(['id' => $id, 'SchoolName' => $name]);
        put('academic_year', ['sub_institute_id' => $id, 'syear' => '2026', 'title' => '2026', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'created_at' => now(), 'updated_at' => now()]);
    }

    $profile = function (int $tenant, string $name, ?string $roleKey, int $system, string $scope) use (&$manifest) {
        $id = put('tbluserprofilemaster', ['parent_id' => null, 'name' => $name, 'description' => 'AU module test role', 'sort_order' => 1, 'status' => 1, 'sub_institute_id' => $tenant, 'client_id' => null, 'role_key' => $roleKey, 'is_system' => $system, 'data_scope' => $scope, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['profiles'][] = $id;

        return $id;
    };

    $p = [
        'A_admin' => $profile($A, 'Admin', 'administrator', 1, 'organization'),
        'A_auditor' => $profile($A, 'Auditor', 'auditor', 1, 'organization'),
        'A_employee' => $profile($A, 'Employee', 'employee', 1, 'self'),
        'B_admin' => $profile($B, 'Admin', 'administrator', 1, 'organization'),
    ];

    $person = function (string $key, int $tenant, int $profileId, string $first, string $last = 'AUMod') use (&$manifest, &$session) {
        $plain = bin2hex(random_bytes(12));
        $id = put('tbluser', [
            'user_name' => 'au_mod_' . $key, 'email' => 'au_mod_' . $key . '@au-test.invalid', 'password' => Hash::make($plain),
            'first_name' => $first, 'last_name' => $last, 'sub_institute_id' => $tenant, 'user_profile_id' => $profileId,
            'status' => 1, 'is_admin' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $manifest['users'][$key] = $id;
        $user = tbluserModel::findOrFail($id);
        $token = $user->createToken('au-module-oracle');
        DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['expires_at' => now()->addHours(8)]);
        $session[$key] = ['user_id' => $id, 'tenant' => $tenant, 'profile_id' => $profileId, 'token' => $token->plainTextToken, 'user_name' => 'au_mod_' . $key, 'first_name' => $first, 'last_name' => $last];
    };

    $person('a_admin', $A, $p['A_admin'], 'Mira');
    $person('a_auditor', $A, $p['A_auditor'], 'Anand');
    $person('a_employee', $A, $p['A_employee'], 'Esha');
    $person('b_admin', $B, $p['B_admin'], 'Bela');

    // The administrators of both organisations get a COPY of an existing Administrator's rights (the source is only read).
    $rights = DB::table('tblgroupwise_rights_g2g')->where('profile_id', SOURCE_ADMIN_PROFILE)->get(['menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile']);
    foreach ([[$p['A_admin'], $A], [$p['B_admin'], $B]] as [$profileId, $tenant]) {
        $batch = [];
        foreach ($rights as $row) {
            $batch[] = (array) $row + ['profile_id' => $profileId, 'sub_institute_id' => (string) $tenant, 'created_at' => now()];
        }
        foreach (array_chunk($batch, 150) as $chunk) {
            DB::table('tblgroupwise_rights_g2g')->insert($chunk); // a few statements, not hundreds: the dev database is remote
        }
    }

    $right = function (int $profileId, int $menuId, int $tenant) {
        if (!DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profileId)->where('menu_id', $menuId)->exists()) {
            DB::table('tblgroupwise_rights_g2g')->insert(['profile_id' => $profileId, 'menu_id' => $menuId, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) $tenant, 'created_at' => now()]);
        }
    };
    // A small menu (the first six listed rows) for the employee, plus the Audit view right for the auditor.
    $listed = DB::table('tblmenumaster_g2g')->where('status', 1)->whereNull('deleted_at')->orderBy('id')->limit(6)->pluck('id')->all();
    foreach ($listed as $menu) {
        $right($p['A_employee'], (int) $menu, $A);
    }
    $auditMenu = (int) DB::table('tblmenumaster_g2g')->where('access_link', AUDIT_LINK)->whereNull('deleted_at')->value('id');
    $manifest['audit_menu_id'] = $auditMenu;
    if ($auditMenu) {
        $right($p['A_auditor'], $auditMenu, $A);
    }
    $manifest['profile_ids'] = $p;
});

file_put_contents($sessionFile, json_encode($session, JSON_PRETTY_PRINT));

// ---- what the ENGINE says the seed wrote (the binary log, this process only)
$engine = ['status' => 'ok'];
try {
    $slice = AuBinlog::since($mark);
    $changes = au_changes_of($slice);
    $manifest['inserted'] = $changes['inserted'];
    $manifest['engine_totals'] = $changes['totals'];
    $manifest['engine_groups'] = count($slice['transactions']);
    $manifest['engine_warnings'] = $slice['warnings'];
    $engine += ['groups' => count($slice['transactions']), 'foreign_groups_in_slice' => $slice['foreign']['groups'], 'tables' => array_map(static fn ($ops) => $ops, $changes['totals']), 'warnings' => $slice['warnings']];
} catch (Throwable $e) {
    $engine = ['status' => 'FAILED: ' . $e->getMessage()];
    $manifest['inserted'] = [];
    $manifest['engine_proof'] = 'FAILED: ' . $e->getMessage();
}
au_write_json(au_manifest_path(), $manifest);

echo json_encode(['status' => 'seeded', 'organisations' => AU_SENTINELS, 'profiles' => $manifest['profile_ids'], 'users' => $manifest['users'], 'audit_menu_id' => $manifest['audit_menu_id'],
    'baseline_rows_not_ours' => array_map(static fn ($t) => count($t['ids']), $baseline['rows']), 'binlog_tag' => $attach['tag'], 'engine' => $engine, 'session_file' => $sessionFile], JSON_PRETTY_PRINT), "\n";
exit(($engine['status'] ?? '') === 'ok' ? 0 : 5);
