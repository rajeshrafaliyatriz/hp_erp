<?php
/*
 * READ-ONLY (S4, 30 Dec 2026): how many organisations have recorded a reporting manager for anybody? (H2 said: 7 of the 12 largest dev organisations have none.) Counts only: organisation
 * ids and numbers, no names.
 *   python -I s4_run.py <dev|live> <absolute path>/s4_read7.php
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$label = $argv[1] ?? '';
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
if (! isset($expect[$label])) { fwrite(STDERR, "usage\n"); exit(2); }
$cfg = config('database.connections.' . config('database.default'));
if (! str_contains((string) $cfg['host'], $expect[$label])) { fwrite(STDERR, "REFUSED: the host is not {$expect[$label]}\n"); exit(2); }
DB::statement('SET SESSION TRANSACTION READ ONLY');
echo "label {$label}, host {$cfg['host']}\n";

// tbluser.status is 1 or 0, never the word 'active' (memory g2g-tbluser-status-trap).
$rows = DB::select("select sub_institute_id t, count(*) people,
        sum(reporting_manager_id is not null and reporting_manager_id > 0) with_manager
    from tbluser where status = 1 and deleted_at is null and sub_institute_id is not null
    group by sub_institute_id order by people desc");
echo 'organisations with at least one active person: ' . count($rows) . "\n";
$top = array_slice($rows, 0, 12);
echo "the 12 largest by active people (organisation id: people, people with a manager recorded):\n";
$none = 0;
foreach ($top as $r) {
    echo sprintf("  %-6s %5d people, %5d with a manager recorded%s\n", $r->t, $r->people, $r->with_manager, (int) $r->with_manager === 0 ? '   <- none' : '');
    if ((int) $r->with_manager === 0) $none++;
}
echo "of the 12 largest, with NO manager recorded for anyone: {$none}\n";
$allNone = count(array_filter($rows, fn ($r) => (int) $r->with_manager === 0));
echo "of all " . count($rows) . " organisations, with no manager recorded for anyone: {$allNone}\n";
$all = DB::selectOne("select count(*) p, sum(reporting_manager_id is not null and reporting_manager_id > 0) m from tbluser where status = 1 and deleted_at is null and sub_institute_id is not null");
echo "in total: {$all->p} active people, {$all->m} with a manager recorded\n";
echo "\n(done; read only)\n";
