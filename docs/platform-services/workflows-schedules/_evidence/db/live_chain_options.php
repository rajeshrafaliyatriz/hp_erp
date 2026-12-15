<?php
// READ-ONLY (session made read-only): the stored options of every approval chain, to see whether the old Approvals screen would be refused on save by the new dead-option rules.
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$db = DB::connection($argv[1] ?? 'live');
$db->statement('SET SESSION TRANSACTION READ ONLY');
echo 'host ', config('database.connections.' . ($argv[1] ?? 'live') . '.host'), "\n";
foreach ($db->select('SELECT * FROM g2g_platform_workflows ORDER BY id') as $w) {
    $row = (array) $w;
    $steps = json_decode((string) ($row['steps'] ?? '[]'), true) ?: [];
    echo "chain {$row['id']} org={$row['sub_institute_id']} {$row['flow_key']} [{$row['status']}]\n";
    foreach (['on_reject', 'notify_requester', 'reject_mode'] as $k) {
        if (array_key_exists($k, $row)) { echo "   column $k = ", var_export($row[$k], true), "\n"; }
    }
    foreach ($steps as $i => $step) {
        echo '   step ', $i + 1, ': ', json_encode(array_intersect_key((array) $step, array_flip(['name', 'approver_type', 'on_breach', 'allow_delegate', 'sla_hours', 'escalate_to']))), "\n";
    }
}
$cols = array_map(fn ($c) => $c->Field, $db->select('SHOW COLUMNS FROM g2g_platform_workflows'));
echo 'columns: ', implode(', ', $cols), "\n";
