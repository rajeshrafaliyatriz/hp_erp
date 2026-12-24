<?php
/**
 * COLUMNS OF TABLES, from the dev database's schema (read-only: information_schema only).
 *
 *   php au_columns.php <table> [<table> ...]
 *
 * Prints each table's columns in order and says plainly whether it has an organisation column (`sub_institute_id`), because a route declaration may only read values from a table
 * that has one (RouteDeclarations: values are read inside the caller's own organisation only).
 */
require __DIR__ . '/au_module_common.php';

use Illuminate\Support\Facades\DB;

au_boot(false);
$tables = array_slice($argv, 1);

if ($tables === []) {
    fwrite(STDERR, "usage: php au_columns.php <table> [...]\n");
    exit(2);
}

foreach ($tables as $table) {
    $columns = DB::select('SELECT COLUMN_NAME c, DATA_TYPE d FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]);

    if ($columns === []) {
        echo "$table: NO SUCH TABLE\n";
        continue;
    }

    $names = array_column($columns, 'c');
    echo $table, ': ', in_array('sub_institute_id', $names, true) ? 'has sub_institute_id (values can be recorded)' : 'NO sub_institute_id (declare it without a table: no values)', "\n  ",
        implode(', ', array_map(fn ($c) => $c->c . ':' . $c->d, $columns)), "\n";
}
