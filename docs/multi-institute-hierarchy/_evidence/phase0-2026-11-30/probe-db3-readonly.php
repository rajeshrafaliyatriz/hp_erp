<?php
// READ-ONLY probe of the `live` (= db3) connection. SELECT / SHOW only, aggregates only, no PII, no writes.
use Illuminate\Support\Facades\DB;

$c = DB::connection('live');
try { $c->statement('SET SESSION TRANSACTION READ ONLY'); echo "session set READ ONLY\n"; }
catch (\Throwable $e) { echo "could not set read only: " . substr($e->getMessage(), 0, 120) . "\n"; }

$q = function ($label, $sql) use ($c) {
    try {
        echo "== $label\n";
        foreach ($c->select($sql) as $r) echo json_encode($r) . "\n";
    } catch (\Throwable $e) {
        echo "ERR: " . substr($e->getMessage(), 0, 200) . "\n";
    }
};

echo "host=" . config('database.connections.live.host') . " db=" . config('database.connections.live.database') . "\n";
$q('version / sql_mode', "SELECT VERSION() v, @@sql_mode m");
$q('tblclient: multischool', "SELECT multischool, COUNT(*) n FROM tblclient GROUP BY multischool");
$q('school_setup total / not deleted', "SELECT COUNT(*) total, SUM(deleted_at IS NULL) active FROM school_setup");
$q('clients owning >1 school', "SELECT client_id, COUNT(*) schools FROM school_setup WHERE deleted_at IS NULL GROUP BY client_id HAVING COUNT(*)>1 ORDER BY schools DESC LIMIT 15");
$q('schools with NULL client_id', "SELECT COUNT(*) n FROM school_setup WHERE client_id IS NULL AND deleted_at IS NULL");
$q('tbluser is_admin x status', "SELECT is_admin, status, COUNT(*) n FROM tbluser GROUP BY is_admin, status");
$q('tbluser.client_id set (status=1)', "SELECT SUM(client_id IS NOT NULL) with_client, SUM(client_id IS NULL) without_client FROM tbluser WHERE status=1");
$q('tbluser tenant null/0', "SELECT COUNT(*) n FROM tbluser WHERE sub_institute_id IS NULL OR sub_institute_id=0");
$q('platform_owners active', "SELECT COUNT(*) n FROM platform_owners WHERE revoked_at IS NULL");
$q('personal_access_tokens columns', "SHOW COLUMNS FROM personal_access_tokens");
$q('tbluser email index', "SHOW INDEX FROM tbluser WHERE Column_name='email'");
$q('row format tbluser/school_setup', "SELECT TABLE_NAME, ROW_FORMAT, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('tbluser','school_setup','personal_access_tokens')");

echo "\n-- new objects must NOT exist yet --\n";
foreach (['group_admins','group_delegates','group_switch_audit'] as $t) {
    $q("table $t exists?", "SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t'");
}
$q('school_setup.parent_sub_institute_id exists?', "SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='school_setup' AND COLUMN_NAME='parent_sub_institute_id'");
$q('tbluser.group_home_user_id exists?', "SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbluser' AND COLUMN_NAME='group_home_user_id'");

echo "\n-- what the demo seeder (TenantProvisioner) needs on live --\n";
$need = [
    'school_setup' => ['SchoolName','ShortCode','client_id','syear','institute_type','is_lms','SortOrder','expire_date','outbound_email_enabled','deleted_at'],
    'tbluserprofilemaster' => ['role_key','data_scope','is_system','client_id'],
    'tbluser' => ['user_profile_id','is_admin','status','client_id','employee_no','email'],
    'academic_year' => ['syear','start_date','end_date','sub_institute_id','title','sort_order'],
    'org_details' => ['legal_name','sub_institute_id'],
    'tblgroupwise_rights_g2g' => ['profile_id','menu_id','sub_institute_id'],
    'tblclient' => ['client_name'],
];
foreach ($need as $table => $cols) {
    $have = array_map(fn ($r) => $r->Field, $c->select("SHOW COLUMNS FROM `$table`"));
    $missing = array_values(array_diff($cols, $have));
    echo "$table: " . (empty($missing) ? 'all present' : 'MISSING ' . implode(',', $missing)) . "\n";
}
foreach (['platform_owners','tenant_setting','user_two_factor','org_details','academic_year','tblmenumaster_g2g'] as $t) {
    $q("table $t exists?", "SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t'");
}
$q('newest 5 recorded migrations', "SELECT migration, batch FROM migrations ORDER BY id DESC LIMIT 5");
$q('migrations rows total', "SELECT COUNT(*) n FROM migrations");
$q('this connection is read-only?', "SELECT @@session.tx_read_only ro");
