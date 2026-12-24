<?php
// READ ONLY. Before running four migrations on db3 (live): what exists today on dev (mysql) and db3 (live) for each of them. Saves the SHOW CREATE TABLE of g2g_partners (the before-image).
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$names = [
    '2026_12_04_000000_codify_g2g_graph_outbox_schema',
    '2026_12_09_000000_create_eb_crossref_sync_state',
    '2026_12_09_000100_add_enterprise_brain_knowledge_graph_menu_entry',
    '2026_12_28_110000_drop_g2g_partners_table',
];
foreach (['live', 'mysql'] as $c) {
    $db = DB::connection($c);
    try {
        $db->statement('SET SESSION TRANSACTION READ ONLY');
        echo "===== $c " . $db->selectOne('SELECT VERSION() v')->v . ' | db ' . $db->selectOne('SELECT DATABASE() d')->d . "\n";
        $has = fn (string $t) => (int) $db->selectOne('SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$t])->n === 1;
        foreach (['g2g_graph_outbox', 'g2g_graph_backfill_state', 'eb_crossref_sync_state', 'g2g_partners'] as $t) {
            echo sprintf("  table %-26s %s", $t, $has($t) ? 'EXISTS' : 'absent');
            if ($has($t)) { echo ' rows=' . $db->table($t)->count(); }
            echo "\n";
        }
        $rows = $db->table('tblmenumaster_g2g')->where('access_link', '/ai/knowledge-graph/enterprise-brain')->get(['id', 'menu_name', 'status', 'parent_id']);
        echo '  menu row /ai/knowledge-graph/enterprise-brain: ' . ($rows->isEmpty() ? 'absent' : json_encode($rows->all())) . "\n";
        echo '  parent row id 1: ' . json_encode($db->table('tblmenumaster_g2g')->where('id', 1)->get(['id', 'menu_name', 'access_link'])->all()) . "\n";
        echo '  migrations table: max batch ' . $db->table('migrations')->max('batch') . '; recorded of the four: ' . json_encode($db->table('migrations')->whereIn('migration', $names)->pluck('migration')->all()) . "\n";
        if ($c === 'live' && $has('g2g_partners')) {
            $ddl = $db->selectOne('SHOW CREATE TABLE `g2g_partners`');
            $arr = (array) $ddl;
            file_put_contents('C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/60f32e57-53eb-46c1-bda1-4f061667104b/scratchpad/lead/g2g_partners_before_image_live_20261221.sql', ($arr['Create Table'] ?? json_encode($arr)) . ";\n-- rows at the time: " . $db->table('g2g_partners')->count() . "\n");
            echo "  before-image of g2g_partners saved (SHOW CREATE TABLE)\n";
            $refs = $db->select("SELECT table_name, column_name FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND referenced_table_name = 'g2g_partners'");
            echo '  foreign keys pointing at g2g_partners: ' . json_encode($refs) . "\n";
        }
    } catch (Throwable $e) {
        echo "  ERROR on $c: " . substr($e->getMessage(), 0, 200) . "\n";
    }
}
