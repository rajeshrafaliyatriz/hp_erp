<?php
/** READ ONLY. What the sentinel tenant looks like today and the columns of the tables the rehearsal seeds / reads. */
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__ . '/qas_lib.php';
qas_boot();
$facts = qas_guard('probe');

$cols = function (string $t) {
    if (! Schema::hasTable($t)) {
        return null;
    }
    return array_map(fn ($c) => $c->Field . ' ' . $c->Type . ($c->Null === 'NO' ? ' NOT NULL' : '') . ($c->Default !== null ? ' DEFAULT ' . $c->Default : ''), DB::select("SHOW COLUMNS FROM `$t`"));
};
$out = ['database' => $facts];
foreach (['g2g_signal_products', 'g2g_product_offers', 'g2g_social_agents', 'g2g_social_agent_runs', 'ai_usage_events', 'g2g_agent_autonomy', 'tblsub_institute'] as $t) {
    $out['columns'][$t] = $cols($t);
}
$out['social_posts_has_agent_run_id'] = Schema::hasColumn('g2g_social_posts', 'agent_run_id');
$out['tenant_counts'] = qas_tenant_counts();
$out['profiles'] = DB::table('tbluserprofilemaster')->where('sub_institute_id', QAS_TENANT)->get(['id', 'name', 'role_key', 'status'])->all();
$out['users'] = DB::table('tbluser')->where('sub_institute_id', QAS_TENANT)->get(['id', 'user_name', 'user_profile_id', 'status', 'first_name', 'last_name'])->all();
$out['outsider_users'] = DB::table('tbluser')->where('sub_institute_id', QAS_OUTSIDER)->count();
$out['autonomy_rows_all'] = Schema::hasTable('g2g_agent_autonomy') ? DB::table('g2g_agent_autonomy')->get()->map(fn ($r) => (array) $r)->all() : 'no table';
$out['menu'] = qas_menu_ids();
$out['org'] = Schema::hasTable('tblsub_institute') ? DB::table('tblsub_institute')->where('id', QAS_TENANT)->first() : null;
$out['social_agent_tables_present'] = [Schema::hasTable('g2g_social_agents'), Schema::hasTable('g2g_social_agent_runs')];
$out['agent_rows_all_tenants'] = [DB::table('g2g_social_agents')->count(), DB::table('g2g_social_agent_runs')->count()];
$out['product_isolation_builtin_owner_tenants'] = config('product_isolation.builtin_owner_tenants');
$out['require_second_approver'] = config('social_publishing.require_second_approver');
$out['agent_config_keys'] = array_keys(config('social_agent'));
$out['agent_spawn_config'] = config('social_agent.spawn', 'KEY-ABSENT');
qas_out($out);
