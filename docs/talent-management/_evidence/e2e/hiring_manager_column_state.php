<?php
/*
 * READ ONLY. The state of talent_job_postings.hiring_manager_id on one database host: is the column there, its type, the index, how many postings (and how many are not deleted).
 *   php hiring_manager_column_state.php <mysql|live>        (the connection names of config/database.php: mysql = dev 202.47.117.220, live = 128.199.17.97)
 * Only SHOW and SELECT. Prints no personal data (no names, no addresses), and never a password. It is the before-image and the readback of the migration
 * 2026_12_21_100000_add_hiring_manager_to_talent_job_postings.php (23 Dec 2026, applied after the owner's "haa").
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$name = $argv[1] ?? '';
if (!in_array($name, ['mysql', 'live'], true)) {
    fwrite(STDERR, "usage: php hiring_manager_column_state.php <mysql|live>\n");
    exit(2);
}

$cfg = config("database.connections.$name");
echo "connection $name -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";

$db = DB::connection($name);
echo 'server: ' . $db->selectOne('select version() as v')->v . "\n";

$column = $db->select("SHOW COLUMNS FROM `talent_job_postings` LIKE 'hiring_manager_id'");
echo $column === [] ? "column hiring_manager_id: ABSENT\n" : 'column hiring_manager_id: PRESENT ' . json_encode($column[0]) . "\n";

$index = $db->select("SHOW INDEX FROM `talent_job_postings` WHERE Key_name = 'tjp_hiring_manager_idx'");
echo $index === [] ? "index tjp_hiring_manager_idx: ABSENT\n" : "index tjp_hiring_manager_idx: PRESENT\n";

$all = (int) $db->selectOne('select count(*) as n from talent_job_postings')->n;
$live = (int) $db->selectOne('select count(*) as n from talent_job_postings where deleted_at is null')->n;
echo "postings: $all rows ($live not deleted)\n";

if ($column !== []) {
    $filled = (int) $db->selectOne('select count(*) as n from talent_job_postings where hiring_manager_id is not null')->n;
    echo "postings with a hiring manager: $filled (a new column starts with none)\n";
}
