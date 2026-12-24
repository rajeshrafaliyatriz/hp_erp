<?php
/**
 * READ-ONLY (SELECT and SHOW only), Help Guide Phase 0, 21 Dec 2026.
 * What does ONE database look like for the Help Guide build: document tables and columns, which organisation owns documents,
 * the menu rows we will sit next to, who holds the Document Library right, and which migrations have run.
 *
 *   php Docs/platform-services/help-guide/_evidence/p0_measure.php --connection=mysql   (dev, 202.47.117.220)
 *   php Docs/platform-services/help-guide/_evidence/p0_measure.php --connection=db3     (db3 = live connection, 128.199.17.97)
 *
 * Counts and organisation names only: no person names, e-mails or phone numbers.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--connection=')) {
        $conn = substr($arg, strlen('--connection='));
    }
}
$hosts = ['db3' => '128.199.17.97', 'mysql' => '202.47.117.220'];
if (!isset($hosts[$conn ?? ''])) {
    fwrite(STDERR, "usage: --connection=db3|mysql\n");
    exit(2);
}
if (config('database.connections.' . $conn . '.host') !== $hosts[$conn]) {
    fwrite(STDERR, "refusing: connection $conn does not point at {$hosts[$conn]}\n");
    exit(2);
}
$db = DB::connection($conn);

function show(string $title, $rows): void
{
    echo "\n== $title\n";
    foreach ((array) $rows as $r) {
        echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
    }
    if (count((array) $rows) === 0) {
        echo "(no rows)\n";
    }
}

$server = $db->selectOne('select version() as v, database() as d');
echo "connection=$conn host={$hosts[$conn]} database={$server->d} server={$server->v} taken=" . gmdate('Y-m-d H:i') . "Z\n";

// A. tables and columns
foreach (['document_library', 'document_library_links', 'document_folders', 'document_library_history', 'help_guide_entries'] as $t) {
    // MariaDB 10.1 (db3) cannot prepare SHOW statements, so ask information_schema instead
    $exists = $db->selectOne('select count(*) as c from information_schema.tables where table_schema = database() and table_name = ?', [$t])->c;
    if (!$exists) {
        echo "\n== table $t: MISSING\n";
        continue;
    }
    $cols = array_map(fn($c) => $c->Field . ':' . $c->Type . ($c->Null === 'NO' ? ' NOT NULL' : ''), $db->select("show columns from `$t`"));
    echo "\n== table $t (" . count($cols) . " columns, rows=" . $db->selectOne("select count(*) c from `$t`")->c . ")\n" . implode("\n", $cols) . "\n";
}

// B. organisations
$schoolCols = array_map(fn($c) => $c->Field, $db->select('show columns from school_setup'));
$nameCol = in_array('SchoolName', $schoolCols, true) ? 'SchoolName' : (in_array('name', $schoolCols, true) ? 'name' : $schoolCols[1]);
$statusCol = in_array('Status', $schoolCols, true) ? 'Status' : (in_array('status', $schoolCols, true) ? 'status' : null);
echo "\nschool_setup columns: " . implode(',', array_slice($schoolCols, 0, 40)) . "\n";
$orgs = $db->select("select Id, `$nameCol` as name" . ($statusCol ? ", `$statusCol` as st" : '') . ' from school_setup order by Id');
echo 'organisations=' . count($orgs) . "\n";
show('organisations (id, name, status)', $orgs);

// C. documents per organisation
show('document_library rows per organisation (not deleted)', $db->select(
    'select sub_institute_id, count(*) as docs, sum(document_type = ?) as help_guides, sum(visibility = ?) as org_visible from document_library where deleted_at is null group by sub_institute_id order by docs desc limit 30',
    ['help_guide', 'organization']
));
show('document_type values (top 20)', $db->select('select document_type, count(*) as n from document_library where deleted_at is null group by document_type order by n desc limit 20'));
show('document_library federation keys in use (source_system)', $db->select('select source_system, source_table, count(*) as n from document_library where source_system is not null group by source_system, source_table order by n desc limit 20'));

// D. menu rows next to us
show('menu: root and platform-services rows', $db->select(
    "select id, parent_id, level, menu_name, access_link, status, sub_institute_id from tblmenumaster_g2g where id = 1 or access_link = '/documents' or access_link like '/platform-services/%' or access_link like '/settings%' order by id limit 60"
));
show('menu: level-1 modules (status, tenant column shape)', $db->select(
    'select id, parent_id, level, menu_name, access_link, status, sub_institute_id from tblmenumaster_g2g where level = 1 order by id limit 40'
));

// E. who holds the Document Library right
// the Document Library row is a hidden leaf (status 0) like the other Platform Services rows, so do not filter on status
$docMenu = $db->selectOne("select id, status from tblmenumaster_g2g where access_link = '/documents' order by id limit 1");
if ($docMenu) {
    echo "\nDocument Library menu row id={$docMenu->id} status={$docMenu->status}\n";
    show('rights on /documents grouped by view/add/edit/delete', $db->select(
        'select can_view, can_add, can_edit, can_delete, count(*) as profiles from tblgroupwise_rights_g2g where menu_id = ? group by can_view, can_add, can_edit, can_delete',
        [$docMenu->id]
    ));
    show('rights columns', array_map(fn($c) => $c->Field, $db->select('show columns from tblgroupwise_rights_g2g')));
} else {
    echo "\n== rights on /documents: no menu row\n";
}

// F. migrations
show('latest migrations', $db->select('select migration, batch from migrations order by id desc limit 8'));
show('menu-row / document migrations present', $db->select(
    "select migration from migrations where migration like '%document_library%' or migration like '%menu_row%' order by id desc limit 20"
));
