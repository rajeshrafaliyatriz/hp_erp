<?php
// READ ONLY. After two migrations were run on db3 (live): what is there now.
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$db = DB::connection('live');
$db->statement('SET SESSION TRANSACTION READ ONLY');
echo 'db3 ' . $db->selectOne('SELECT VERSION() v')->v . ' now ' . $db->selectOne('SELECT NOW() n')->n . "\n";
echo "--- eb_crossref_sync_state ---\n";
foreach ($db->select('SHOW COLUMNS FROM eb_crossref_sync_state') as $c) { echo '  ' . $c->Field . ' ' . $c->Type . ' ' . ($c->Null === 'YES' ? 'NULL' : 'NOT NULL') . ' ' . ($c->Key ?: '') . "\n"; }
echo '  rows: ' . $db->table('eb_crossref_sync_state')->count() . "\n";
echo "--- menu row ---\n";
$row = $db->table('tblmenumaster_g2g')->where('access_link', '/ai/knowledge-graph/enterprise-brain')->get(['id', 'menu_name', 'parent_id', 'level', 'status', 'sub_institute_id', 'deleted_at'])->all();
echo '  ' . json_encode($row, JSON_UNESCAPED_UNICODE) . "\n";
if ($row) {
    $id = $row[0]->id;
    $rights = $db->table('tblgroupwise_rights_g2g as r')->join('tbluserprofilemaster as p', 'p.id', '=', 'r.profile_id')->where('r.menu_id', $id)->get(['p.id as profile', 'p.name', 'p.sub_institute_id', 'r.can_view', 'r.can_add', 'r.can_edit', 'r.can_delete']);
    echo '  rights rows for it: ' . $rights->count() . '; profiles named: ' . json_encode($rights->pluck('name')->unique()->values()->all()) . "\n";
    echo '  any rights row for a profile that is not an administrator: ' . json_encode($rights->filter(fn ($r) => stripos((string) $r->name, 'admin') === false)->pluck('name')->unique()->values()->all()) . "\n";
}
echo "--- migrations table ---\n";
echo '  ' . json_encode($db->table('migrations')->whereIn('migration', ['2026_12_09_000000_create_eb_crossref_sync_state', '2026_12_09_000100_add_enterprise_brain_knowledge_graph_menu_entry', '2026_12_28_110000_drop_g2g_partners_table', '2026_12_04_000000_codify_g2g_graph_outbox_schema'])->get(['migration', 'batch'])->all()) . "\n";
echo "--- not run, still as before ---\n";
foreach (['g2g_partners', 'g2g_graph_outbox', 'g2g_graph_backfill_state'] as $t) {
    $e = (int) $db->selectOne('SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$t])->n === 1;
    echo '  ' . $t . ': ' . ($e ? 'exists, rows ' . $db->table($t)->count() : 'absent') . "\n";
}
echo '  triggers named g2g_kg_%: ' . (int) $db->selectOne("SELECT COUNT(*) n FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name LIKE 'g2g\\_kg\\_%'")->n . "\n";
