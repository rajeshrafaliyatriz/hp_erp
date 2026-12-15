<?php
// READ ONLY: are the database objects of the Workflows and Schedules effort physically the same on dev (mysql) and db3 (live)?
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\{DB, Schema};
$out = [];
foreach (['mysql', 'live'] as $c) {
    $db = DB::connection($c); $db->statement('SET SESSION TRANSACTION READ ONLY');
    $s = Schema::connection($c);
    $r = [];
    foreach (['g2g_automation', 'g2g_automation_version', 'g2g_automation_schedule', 'g2g_automation_run', 'g2g_automation_run_step', 'g2g_automation_heartbeat'] as $t) {
        $cols = $s->hasTable($t) ? count($s->getColumnListing($t)) : null;
        $r["table $t"] = $cols === null ? 'MISSING' : "$cols columns";
    }
    foreach (['talent_workflows', 'talent_workflow_stages', 'talent_workflow_approvers'] as $t) { $r["dropped $t"] = $s->hasTable($t) ? 'STILL THERE' : 'gone'; }
    foreach (['/platform-services/my-workflows', '/platform-services/my-approvals'] as $link) {
        $row = $db->table('tblmenumaster_g2g')->where('access_link', $link)->first(['id', 'status', 'level', 'parent_id']);
        $r["menu row $link"] = $row ? 'id ' . $row->id . ' status ' . $row->status : 'MISSING';
        $r["  grants for it"] = $row ? $db->table('tblgroupwise_rights_g2g')->where('menu_id', $row->id)->count() : 0;
    }
    $out[$c] = $r;
}
printf("%-52s | %-22s | %-22s\n", 'object', 'dev (mysql)', 'db3 (live)');
foreach ($out['mysql'] as $k => $v) { printf("%-52s | %-22s | %-22s %s\n", $k, $v, $out['live'][$k], $v === $out['live'][$k] ? '' : '<-- differs'); }
