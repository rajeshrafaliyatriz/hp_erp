<?php
/*
 * READ ONLY, counts and column names only: the Talent tables of one host, so the data-quality sweep can be written against the real columns.
 *   php sweep_schema.php <mysql|live>        (NO e2e env: the repository's own .env)
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$name = $argv[1] ?? '';
if (!in_array($name, ['mysql', 'live'], true)) {
    fwrite(STDERR, "usage: php sweep_schema.php <mysql|live>\n");
    exit(2);
}
$db = DB::connection($name);
$cfg = config("database.connections.$name");
echo "host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}, server " . $db->selectOne('select version() as v')->v . "\n";
$db->statement('SET SESSION max_statement_time = 20');
$db->unprepared('START TRANSACTION READ ONLY');

foreach (['talent_job_applications', 'talent_offers', 'talent_offer_acceptances', 'talent_onboarding_journeys', 'talent_candidates', 'talent_offboarding_cases'] as $table) {
    $exists = $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->n;
    if (!$exists) {
        echo "$table: NOT ON THIS HOST\n";
        continue;
    }
    $rows = $db->select('SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]);
    echo $table . ' (' . $db->table($table)->count() . " rows): " . implode(', ', array_map(fn ($c) => $c->COLUMN_NAME, $rows)) . "\n";
}
$db->unprepared('ROLLBACK');
