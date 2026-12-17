<?php

/** Read-only dev EXPLAIN for the S8 custom-field list sort. Never use this with db3/live. */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$db = DB::connection('mysql');
$db->statement('SET SESSION TRANSACTION READ ONLY');
$version = $db->selectOne('SELECT VERSION() AS version')->version;
$field = $db->table('tblcustom_fields')
    ->where('table_name', 'tbluser')
    ->where('status', 1)
    ->where('is_deleted', 'N')
    ->whereIn('field_type', ['number', 'date', 'text'])
    ->whereNotNull('sub_institute_id')
    ->orderBy('id')
    ->first(['id', 'table_name', 'sub_institute_id', 'field_type']);

if ($field === null) {
    fwrite(STDERR, "No active employee number/date/text field exists on dev.\n");
    exit(2);
}

$value = '(SELECT cfv.value FROM g2g_custom_field_values as cfv'
    . ' WHERE cfv.record_table = ?'
    . ' AND cfv.sub_institute_id = ?'
    . ' AND cfv.field_id = ?'
    . ' AND cfv.record_id = u.id'
    . ' LIMIT 1)';
$sort = $field->field_type === 'number' ? 'CAST(' . $value . ' AS DECIMAL(30, 10))' : $value;
$sql = 'SELECT u.id FROM tbluser as u WHERE u.sub_institute_id = ? AND u.deleted_at IS NULL ORDER BY ' . $sort . ' ASC, u.first_name ASC LIMIT 10';
$plan = $db->select('EXPLAIN ' . $sql, [$field->sub_institute_id, $field->table_name, $field->sub_institute_id, $field->id]);

echo "connection=mysql\n";
echo "server=" . $version . "\n";
echo "field_type=" . $field->field_type . " field_id=" . $field->id . " organisation=" . $field->sub_institute_id . "\n";
echo "plan_rows=" . count($plan) . "\n";
foreach ($plan as $row) {
    $safe = (array) $row;
    unset($safe['filtered'], $safe['Extra']);
    echo json_encode($safe, JSON_UNESCAPED_SLASHES) . "\n";
}
