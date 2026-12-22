<?php
/**
 * Sentinel organisation C: an "Employee category" field of its own (Field Settings' `employee_category` on `tbluser`) with two choices, and an answer for three people, so the browser proof of
 * Master Setup > Probation and notice can set a rule "for Contract" and see it win over the organisation's rule. Dev only (refuses the live host). Idempotent.
 *
 *   php ms_sentinel_seed_category.php            add the field, the two choices and three answers (Priya: Contract, Meera: Contract, Ravi: Permanent)
 *   php ms_sentinel_seed_category.php --remove   remove exactly those rows again (the cleanup script does not know custom fields)
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) { fwrite(STDERR, "REFUSED\n"); exit(2); }

$manifest = json_decode(file_get_contents(__DIR__ . '/ms_sentinel_manifest.json'), true);
$o = $manifest['orgs']['C'];
$tenant = (int) $o['tenant'];
if ($tenant < 99000) { fwrite(STDERR, "not a sentinel tenant\n"); exit(2); }

$fieldIds = DB::table('tblcustom_fields')->where('sub_institute_id', $tenant)->where('table_name', 'tbluser')->where('field_name', 'employee_category')->pluck('id')->all();

if (in_array('--remove', $argv, true)) {
    foreach ($fieldIds as $id) {
        DB::table('g2g_custom_field_values')->where('sub_institute_id', $tenant)->where('field_id', $id)->delete();
        DB::table('tblfields_data')->where('field_id', $id)->delete();
        DB::table('tblcustom_fields')->where('id', $id)->where('sub_institute_id', $tenant)->delete();
    }
    echo "removed " . count($fieldIds) . " field(s) of tenant $tenant\n";
    exit(0);
}

if ($fieldIds === []) {
    $id = DB::table('tblcustom_fields')->insertGetId([
        'table_name' => 'tbluser', 'field_name' => 'employee_category', 'field_label' => 'Employee category', 'column_header' => 'Employee category',
        'field_type' => 'dropdown', 'status' => 1, 'required' => 0, 'is_deleted' => 'N', 'common_to_all' => 0, 'sub_institute_id' => $tenant, 'scope' => 'org',
        'created_at' => now(), 'updated_at' => now(),
    ]);
} else {
    $id = (int) $fieldIds[0];
}
foreach ([['permanent', 'Permanent'], ['contract', 'Contract']] as [$value, $text]) {
    DB::table('tblfields_data')->updateOrInsert(['field_id' => $id, 'display_value' => $value], ['display_text' => $text, 'is_active' => 1]);
}
foreach ([['priya', 'contract'], ['meera', 'contract'], ['ravi', 'permanent']] as [$who, $value]) {
    DB::table('g2g_custom_field_values')->updateOrInsert(
        ['sub_institute_id' => $tenant, 'field_id' => $id, 'record_table' => 'tbluser', 'record_id' => (int) $o['users'][$who]],
        ['value' => $value, 'created_at' => now(), 'updated_at' => now()]
    );
}
echo "field $id for tenant $tenant: choices permanent / contract; Priya + Meera = contract, Ravi = permanent\n";
