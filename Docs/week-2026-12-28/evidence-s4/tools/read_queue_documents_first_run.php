<?php
/*
 * READ-ONLY (S4, 30 Dec 2026): the first-run count of a documents queue worker. Which of the waiting `documents` jobs still point at a document that exists, how many would need an OCR
 * call (no text yet), and how old they are. Counts only: no document id, title, name or text is printed.
 *   python -I s4_run.py <dev|live> <absolute path>/s4_read5.php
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

$jobs = DB::select("select id, queue, attempts, reserved_at, created_at, payload from jobs where queue = 'documents' order by id");
echo 'jobs in the documents queue: ' . count($jobs) . "\n";
$ids = [];
$byClass = [];
$oldest = null;
$newest = null;
foreach ($jobs as $j) {
    $p = json_decode($j->payload, true);
    $name = (string) ($p['displayName'] ?? '?');
    $byClass[$name] = ($byClass[$name] ?? 0) + 1;
    $cmd = (string) ($p['data']['command'] ?? '');
    if (preg_match('/s:\d+:"documentId";i:(\d+);/', $cmd, $m)) {
        $ids[(int) $j->id] = (int) $m[1];
    }
    $t = (int) $j->created_at;
    $oldest = $oldest === null ? $t : min($oldest, $t);
    $newest = $newest === null ? $t : max($newest, $t);
}
foreach ($byClass as $k => $n) echo "  class {$k}: {$n}\n";
echo '  created between ' . gmdate('Y-m-d', (int) $oldest) . ' and ' . gmdate('Y-m-d', (int) $newest) . " (UTC)\n";
echo '  with attempts above 0: ' . count(array_filter($jobs, fn ($j) => (int) $j->attempts > 0)) . '; reserved: ' . count(array_filter($jobs, fn ($j) => $j->reserved_at !== null)) . "\n";
echo '  document ids found in the payloads: ' . count($ids) . ' of ' . count($jobs) . "\n";

if ($ids !== []) {
    $list = implode(',', array_map('intval', array_values(array_unique($ids))));
    $cols = array_map(fn ($c) => $c->Field, DB::select('show columns from document_library'));
    echo 'document_library has: processing_status=' . (in_array('processing_status', $cols, true) ? 'yes' : 'no') . ', extracted_text=' . (in_array('extracted_text', $cols, true) ? 'yes' : 'no') . ', deleted_at=' . (in_array('deleted_at', $cols, true) ? 'yes' : 'no') . "\n";
    $rows = DB::select("select id, deleted_at is not null as gone, (extracted_text is null or trim(extracted_text) = '') as no_text, processing_status as st from document_library where id in ({$list})");
    $have = [];
    foreach ($rows as $r) $have[(int) $r->id] = $r;
    $exist = array_filter($have, fn ($r) => ! (int) $r->gone);
    $needOcr = array_filter($exist, fn ($r) => (int) $r->no_text === 1);
    $status = [];
    foreach ($exist as $r) $status[(string) $r->st] = ($status[(string) $r->st] ?? 0) + 1;
    echo '  of those documents: exist and not deleted ' . count($exist) . '; deleted ' . count(array_filter($have, fn ($r) => (int) $r->gone)) . '; no row at all ' . (count(array_unique($ids)) - count($have)) . "\n";
    echo '  among the existing: with no text yet (an OCR call would be made) ' . count($needOcr) . '; with text already (only the classification call) ' . (count($exist) - count($needOcr)) . "\n";
    ksort($status);
    echo '  their processing_status now: ' . json_encode($status) . "\n";
}

$f = DB::selectOne('select count(*) n, min(failed_at) a, max(failed_at) b from failed_jobs');
echo "failed_jobs: {$f->n} row(s)" . ($f->n ? " ({$f->a} to {$f->b})" : '') . "\n";
foreach (DB::select('select queue, count(*) n from failed_jobs group by queue') as $r) echo "  failed in queue {$r->queue}: {$r->n}\n";
echo "\n(done; read only)\n";
