<?php
/**
 * READ-ONLY: the unique indexes on the number of an invoice, a quote and a sales order, and what holds the same number twice.
 *
 *   php Docs/platform-services/master-setup/_evidence/ms_doc_index_probe.php dev      # the default connection (dev)
 *   php Docs/platform-services/master-setup/_evidence/ms_doc_index_probe.php live     # db3, SELECT / SHOW only
 *
 * Used before and after migration 2027_01_25_100000_make_crm_document_numbers_unique_per_organisation (the before-image the database rules ask for). Prints names and counts, never a credential.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$which = $argv[1] ?? 'dev';
$c = $which === 'live' ? DB::connection('live') : DB::connection();
echo "== $which: host " . config('database.connections.' . $c->getName() . '.host') . ', database ' . $c->getDatabaseName() . ', version ' . $c->selectOne('select version() v')->v . PHP_EOL;

foreach (['crm_invoices' => 'invoice_no', 'crm_quotes' => 'quote_no', 'crm_sales_orders' => 'so_no'] as $table => $column) {
    echo "-- $table ($column): " . $c->table($table)->count() . ' rows' . PHP_EOL;
    $rows = $c->select(
        "select INDEX_NAME i, NON_UNIQUE nu, group_concat(COLUMN_NAME order by SEQ_IN_INDEX separator ',') cols
           from information_schema.STATISTICS where TABLE_SCHEMA = database() and TABLE_NAME = ? and (COLUMN_NAME = ? or INDEX_NAME in (select INDEX_NAME from information_schema.STATISTICS s2 where s2.TABLE_SCHEMA = database() and s2.TABLE_NAME = ? and s2.COLUMN_NAME = ?))
          group by INDEX_NAME, NON_UNIQUE order by INDEX_NAME",
        [$table, $column, $table, $column]
    );
    foreach ($rows as $r) {
        echo '     ' . str_pad($r->i, 52) . ($r->nu ? 'not unique' : 'UNIQUE    ') . '  (' . $r->cols . ')' . PHP_EOL;
    }
    $col = $c->selectOne('select COLUMN_TYPE ct, COLLATION_NAME co, IS_NULLABLE nl from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ?', [$table, $column]);
    echo "     column: {$col->ct} {$col->co} nullable={$col->nl}" . PHP_EOL;
    $dups = $c->table($table)->select($column)->groupBy($column)->havingRaw('count(*) > 1')->count();
    echo "     numbers held by more than one row: $dups" . PHP_EOL;
    $orgs = $c->table($table)->select('sub_institute_id')->distinct()->count();
    echo "     organisations holding documents: $orgs; rows with a NULL organisation: " . $c->table($table)->whereNull('sub_institute_id')->count() . PHP_EOL;
}
echo 'migration recorded: ' . json_encode($c->table('migrations')->where('migration', 'like', '2027_01_25_100000%')->get(['migration', 'batch'])->all()) . PHP_EOL;
echo 'counters (g2g_number_sequences): ' . json_encode($c->table('g2g_number_sequences')->pluck('next_value', 'seq_key')->all()) . PHP_EOL;
