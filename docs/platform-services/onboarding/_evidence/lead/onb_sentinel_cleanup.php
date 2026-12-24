<?php
/**
 * LEAD: removes exactly the rows onb_sentinel_seed.php wrote, and the rows the verification passes created for those two organisations. Dev database only.
 *
 *   php Docs/platform-services/onboarding/_evidence/lead/onb_sentinel_cleanup.php
 *
 * Reads onb_sentinel_manifest.json (ids, no secrets). Organisation ids come ONLY from that manifest, so another session's sentinels (99501-99504, 99601-99610) can never be
 * matched. Prints a before/after count per table and deletes the manifest at the end.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$file = __DIR__ . '/onb_sentinel_manifest.json';
if (! is_file($file)) {
    fwrite(STDERR, "no manifest, nothing to clean\n");
    exit(0);
}
$m = json_decode(file_get_contents($file), true);
$tenants = array_map('intval', $m['organisations'] ?? []);
$users = array_map('intval', array_values($m['users'] ?? []));
if ($tenants === [] || array_intersect($tenants, [99501, 99502, 99503, 99504, 99601, 99602, 99603, 99604, 99605, 99606, 99610]) !== []) {
    fwrite(STDERR, "refusing: the manifest names an organisation that belongs to another session\n");
    exit(3);
}

// Every profile of these organisations (the manifest lists the ones made by hand; the provisioner made nine more for B).
// THE NAME GUARD. A tenant is touched only while school_setup still carries MY name. If another session has taken the id over (it happened on 21 Dec 2026: another session
// seeded tenant 99701 a minute after mine and rewrote its name), the tenant is skipped and said so, never deleted.
$mine = DB::table('school_setup')->whereIn('id', $tenants)->where('SchoolName', 'like', 'ONB TEST ORG %')->pluck('id')->map(fn ($i) => (int) $i)->all();
$skipped = array_values(array_diff($tenants, $mine));
if ($skipped !== []) {
    fwrite(STDERR, 'SKIPPED (the name is not mine any more, or the row is gone): ' . implode(',', $skipped) . "
");
}
$tenants = $mine;
if ($tenants === []) {
    fwrite(STDERR, "nothing of mine left to clean
");
    @unlink($file);
    exit(0);
}
$profiles = DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', $tenants)->pluck('id')->all();
$allUsers = DB::table('tbluser')->whereIn('sub_institute_id', $tenants)->pluck('id')->all();
$clients = DB::table('school_setup')->whereIn('id', $tenants)->whereNotNull('client_id')->pluck('client_id')->all();

$out = [];
$del = function (string $table, string $column, array $ids) use (&$out) {
    if ($ids === [] || ! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
        return;
    }
    $out[$table . '.' . $column] = DB::table($table)->whereIn($column, $ids)->delete();
};

$del('personal_access_tokens', 'tokenable_id', $allUsers);
$del('tblgroupwise_rights_g2g', 'profile_id', $profiles);
// Everything stamped with the tenant, discovered from the schema instead of a hand-kept list, so a table another migration added is not missed.
foreach (DB::select("SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'sub_institute_id'") as $row) {
    $table = $row->TABLE_NAME;
    if (in_array($table, ['tbluser', 'tbluserprofilemaster', 'tblgroupwise_rights_g2g', 'school_setup', 'personal_access_tokens'], true)) {
        continue;
    }
    $del($table, 'sub_institute_id', $tenants);
}
$del('tbluser', 'id', $allUsers);
$del('tbluserprofilemaster', 'id', $profiles);
$del('school_setup', 'id', $tenants);
$del('tblclient', 'id', $clients);

echo json_encode(['status' => 'cleaned', 'organisations' => $tenants, 'deleted' => array_filter($out)], JSON_PRETTY_PRINT), "\n";
@unlink($file);
