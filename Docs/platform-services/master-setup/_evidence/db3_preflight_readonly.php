<?php
/** READ-ONLY pre-flight against db3 (the `live` connection): SELECTs only. Prints counts and names, never a credential. */
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

$c = DB::connection('live');
echo 'host: ', config('database.connections.live.host'), PHP_EOL;
echo 'version: ', $c->selectOne('select version() v')->v, PHP_EOL;
echo 'sql_mode: ', $c->selectOne('select @@sql_mode m')->m ?: '(empty = non-strict)', PHP_EOL;
echo 'default charset/collation: ', json_encode($c->selectOne('select @@character_set_database cs, @@collation_database co')), PHP_EOL;

foreach (['g2g_ms_policy_version', 'hrms_leave_ledger', 'g2g_ms_leave_stamp', 'tblmenumaster_g2g', 'tblgroupwise_rights_g2g', 'tbluserprofilemaster', 'hrms_emp_leaves', 'hrms_leave_allocation', 'hrms_leave_types', 'tenant_setting'] as $t) {
    $n = $c->selectOne('select count(*) n from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME = ?', [$t])->n;
    echo str_pad($t, 28), $n ? 'EXISTS' : 'absent', PHP_EOL;
}

echo 'migrations table, my four: ', json_encode($c->table('migrations')->where('migration', 'like', '2027_01_22_10%')->pluck('migration')), PHP_EOL;
echo 'last batch: ', $c->table('migrations')->max('batch'), '   last 3: ', json_encode($c->table('migrations')->orderByDesc('id')->limit(3)->pluck('migration')), PHP_EOL;
echo 'menu row /platform-services/master-setup: ', json_encode($c->table('tblmenumaster_g2g')->where('access_link', '/platform-services/master-setup')->get(['id', 'status'])), PHP_EOL;
echo 'root menu 1: ', json_encode($c->table('tblmenumaster_g2g')->where('id', 1)->first(['id', 'access_link', 'status'])), PHP_EOL;

$profiles = $c->table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name']);
$admins = $profiles->filter(fn ($p) => RoleKey::fromProfile($p) === 'administrator');
echo 'profiles: ', $profiles->count(), '   Administrator profiles the migration would grant: ', $admins->count(), PHP_EOL;
echo 'organisations holding one: ', $admins->pluck('sub_institute_id')->unique()->count(), PHP_EOL;
echo 'rights rows that would be written: ', $admins->count(), ' (one per Administrator profile; updateOrInsert, never overwrites)', PHP_EOL;

echo 'leave rows on db3 (the engine stays OFF everywhere): requests ', $c->table('hrms_emp_leaves')->count(), ', allocation rows ', $c->table('hrms_leave_allocation')->count(), PHP_EOL;
echo 'tenant_setting engine keys now: ', json_encode($c->table('tenant_setting')->where('setting_key', 'like', 'ms.leave%')->count()), '   payroll.leave_count_from rows: ', $c->table('tenant_setting')->where('setting_key', 'payroll.leave_count_from')->count(), PHP_EOL;
