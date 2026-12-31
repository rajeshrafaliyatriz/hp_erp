<?php
/*
 * S1 / taking the grade system out, 30 Dec 2026: the DATA side of `2027_02_10_090000_remove_the_grade_system_columns`. The columns themselves go with that migration; this tool does what a migration must not:
 * it COPIES every value the migration would drop, shows what is there before and after, deletes the Master Setup versions of the removed area, and can put the copies back.
 *
 *   python -I w4db.py <dev|live> -- php grade-removal-data.php <dev|live> inventory
 *   python -I w4db.py <dev|live> -- php grade-removal-data.php <dev|live> backup  <absolute output folder>
 *   python -I w4db.py <dev|live> -- php grade-removal-data.php <dev|live> policy-rows <absolute backup folder> [--apply [--owner-go]]
 *   python -I w4db.py <dev|live> -- php grade-removal-data.php <dev|live> restore     <absolute backup folder> [--apply [--owner-go]]
 *
 *   inventory    READ ONLY. Every grade column that is still there (rows, rows holding a value, the values), the policy versions of the removed area, any version scoped to a grade.
 *   backup       READ ONLY on the database, writes files in the folder: one CSV per table (row id, organisation, the value of each grade column, rows that hold one) and policy_rows.jsonl (the whole
 *                row of each version of the removed area or of a grade scope). Nobody is named: a row is a number.
 *   policy-rows  DRY RUN unless --apply: the versions of the area `org.grades` and any version whose scope is `grade`. --apply deletes exactly the ids the backup folder holds, in one transaction, and
 *                refuses when the backup does not hold every one of them. On live it also needs --owner-go (a flag that says the owner's word for THIS step was given: the script cannot know it).
 *   restore      DRY RUN unless --apply: after the migration's down(), puts the values of the backup back into columns that are empty (never over a value), and the deleted versions back with their ids.
 *
 * The host is proved from the address before anything is read (the label must match). The session is READ ONLY in every mode but an --apply. Nothing here prints a name, a password or a token.
 */
$label = $argv[1] ?? '';
$mode = $argv[2] ?? '';
$folder = $argv[3] ?? '';
$apply = in_array('--apply', $argv, true);
$ownerGo = in_array('--owner-go', $argv, true);

$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
$h = (string) getenv('DB_HOST');
if (! isset($expect[$label]) || strpos($h, $expect[$label]) === false) { fwrite(STDERR, "WRONG HOST for label '$label'\n"); exit(1); }
if (! in_array($mode, ['inventory', 'backup', 'policy-rows', 'restore'], true)) { fwrite(STDERR, "usage: <dev|live> inventory | backup <folder> | policy-rows <folder> [--apply] | restore <folder> [--apply]\n"); exit(2); }
if ($mode !== 'inventory' && ($folder === '' || $folder[0] === '-' || ! preg_match('~^([A-Za-z]:[\\\\/]|/)~', $folder))) { fwrite(STDERR, "the folder must be an absolute path\n"); exit(2); }
if ($apply && $label === 'live' && ! $ownerGo) { fwrite(STDERR, "REFUSED: --apply on live needs --owner-go (the owner's word for this exact step)\n"); exit(3); }

try {
    $pdo = new PDO('mysql:host=' . $h . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE') . ';charset=utf8mb4', getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15]);
} catch (PDOException $e) {
    // the message only: a stack trace would carry the connection arguments
    fwrite(STDERR, "cannot connect to $label: SQLSTATE " . $e->getCode() . "\n");
    exit(6);
}
if (! $apply) {
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
}
$pdo->exec('SET SESSION lock_wait_timeout = 20');
echo "host: $label (" . ($apply ? 'WRITE session: --apply' : 'READ ONLY session') . ") mode: $mode\n";

/** The columns the migration drops, by table: the grade system's, nobody else's (the school ERP's standard.grade_id and the like are NOT in this list). */
const SPEC = [
    'talent_job_postings'      => ['designation_id', 'grade_id'],
    's_mobility_jobs'          => ['grade'],
    's_mobility_promotions'    => ['current_grade', 'proposed_grade'],
    's_performance_appraisals' => ['current_grade', 'proposed_grade'],
    'talent_internal_jobs'     => ['grade'],
    'talent_succession_plans'  => ['grade'],
    'org_designation'          => ['level'],
];
const POLICY_TABLE = 'g2g_ms_policy_version';
const POLICY_WHERE = "area_key = 'org.grades' OR scope_type = 'grade'";

function hasTable(PDO $pdo, string $table): bool
{
    $st = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
    $st->execute([$table]);

    return (bool) $st->fetchColumn();
}

function hasColumn(PDO $pdo, string $table, string $column): bool
{
    $st = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
    $st->execute([$table, $column]);

    return (bool) $st->fetchColumn();
}

/** The grade columns of this table that are still on this host. @return list<string> */
function presentColumns(PDO $pdo, string $table): array
{
    if (! hasTable($pdo, $table)) {
        return [];
    }

    return array_values(array_filter(SPEC[$table], fn (string $column) => hasColumn($pdo, $table, $column)));
}

/** SQL for "this column holds a value": not NULL and not blank. The word NULL that an import left in `org_designation.level` IS a value here: nothing is dropped without a copy. */
function holds(string $column): string
{
    return "(`$column` IS NOT NULL AND TRIM(`$column`) <> '')";
}

function policyRows(PDO $pdo): array
{
    if (! hasTable($pdo, POLICY_TABLE)) {
        return [];
    }

    return $pdo->query('SELECT * FROM `' . POLICY_TABLE . '` WHERE ' . POLICY_WHERE . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

// ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
if ($mode === 'inventory') {
    foreach (SPEC as $table => $_) {
        $columns = presentColumns($pdo, $table);
        if (! hasTable($pdo, $table)) {
            echo "-- $table: no such table on this host\n";
            continue;
        }
        $total = (int) $pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        echo "-- $table: $total rows; grade columns still here: " . ($columns ? implode(', ', $columns) : '(none)') . "\n";
        foreach ($columns as $column) {
            $n = (int) $pdo->query("SELECT COUNT(*) FROM `$table` WHERE " . holds($column))->fetchColumn();
            echo "   $column: $n rows hold a value\n";
            if ($n > 0) {
                $rows = $pdo->query("SELECT sub_institute_id AS org, `$column` AS value, COUNT(*) AS n FROM `$table` WHERE " . holds($column) . ' GROUP BY sub_institute_id, `' . $column . '` ORDER BY n DESC, org LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    echo '      ' . json_encode($row, JSON_UNESCAPED_UNICODE) . "\n";
                }
            }
        }
    }

    echo '-- ' . POLICY_TABLE . ": versions of the removed area, or scoped to a grade\n";
    $rows = policyRows($pdo);
    if (! $rows) {
        echo "   (none)\n";
    }
    $tally = [];
    foreach ($rows as $row) {
        $key = $row['area_key'] . ' / ' . $row['scope_type'] . ' / org ' . $row['sub_institute_id'];
        $tally[$key] = ($tally[$key] ?? 0) + 1;
    }
    ksort($tally);
    foreach ($tally as $key => $n) {
        echo "   $key: $n version(s)\n";
    }

    echo "-- menu rows whose name or link mentions grade (the school ERP has its own; they are listed to be looked at, nothing here touches a menu)\n";
    if (hasTable($pdo, 'tblmenumaster_g2g')) {
        $menus = $pdo->query("SELECT id, menu_name, access_link, status FROM tblmenumaster_g2g WHERE (menu_name LIKE '%grade%' OR access_link LIKE '%grade%') AND deleted_at IS NULL ORDER BY id LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($menus as $row) {
            echo '   ' . json_encode($row, JSON_UNESCAPED_UNICODE) . "\n";
        }
        echo $menus ? '' : "   (none)\n";
    }
    echo "done (nothing was written)\n";
    exit(0);
}

// ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
if ($mode === 'backup') {
    if (! is_dir($folder) && ! mkdir($folder, 0777, true)) { fwrite(STDERR, "cannot make the folder\n"); exit(2); }
    $folder = rtrim(str_replace('\\', '/', $folder), '/');
    $written = 0;
    foreach (SPEC as $table => $_) {
        $columns = presentColumns($pdo, $table);
        if (! $columns) {
            echo "-- $table: nothing to copy (no table, or the columns are gone already)\n";
            continue;
        }
        $any = implode(' OR ', array_map('holds', $columns));
        $rows = $pdo->query('SELECT id, sub_institute_id, ' . implode(', ', array_map(fn ($c) => "`$c`", $columns)) . " FROM `$table` WHERE $any ORDER BY id")->fetchAll(PDO::FETCH_NUM);
        $file = "$folder/$table.csv";
        $fh = fopen($file, 'w');
        fputcsv($fh, array_merge(['id', 'sub_institute_id'], $columns), ',', '"', '\\');
        foreach ($rows as $row) {
            fputcsv($fh, $row, ',', '"', '\\');
        }
        fclose($fh);
        echo "-- $table: " . count($rows) . " row(s) hold a value -> $table.csv (columns: " . implode(', ', $columns) . ")\n";
        $written += count($rows);
    }

    $policy = policyRows($pdo);
    $file = "$folder/policy_rows.jsonl";
    $fh = fopen($file, 'w');
    foreach ($policy as $row) {
        fwrite($fh, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n");
    }
    fclose($fh);
    echo '-- ' . POLICY_TABLE . ': ' . count($policy) . " version(s) -> policy_rows.jsonl\n";
    echo "copied " . ($written + count($policy)) . " row(s) into $folder; nothing was written to the database\n";
    exit(0);
}

// ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
$folder = rtrim(str_replace('\\', '/', $folder), '/');

if ($mode === 'policy-rows') {
    $rows = policyRows($pdo);
    echo '-- ' . POLICY_TABLE . ': ' . count($rows) . " version(s) of the removed area or of a grade scope\n";
    foreach ($rows as $row) {
        echo '   id ' . $row['id'] . ': org ' . $row['sub_institute_id'] . ', ' . $row['area_key'] . ' / ' . $row['scope_type'] . ', version ' . $row['version_no'] . ', state ' . $row['state'] . "\n";
    }
    $file = "$folder/policy_rows.jsonl";
    $held = [];
    if (is_file($file)) {
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $copy = json_decode($line, true);
            $held[(int) $copy['id']] = $copy;
        }
    }
    $missing = array_values(array_filter(array_map(fn ($row) => (int) $row['id'], $rows), fn (int $id) => ! isset($held[$id])));
    echo '   the backup folder holds ' . count($held) . ' version(s)' . ($missing ? '; NOT in the backup: ' . implode(', ', $missing) : '; every one of them is in it') . "\n";

    if (! $apply) {
        echo "DRY RUN: nothing was deleted. Add --apply" . ($label === 'live' ? ' --owner-go' : '') . " to delete exactly these ids.\n";
        exit(0);
    }
    if ($missing) { fwrite(STDERR, "REFUSED: take the backup first; " . count($missing) . " version(s) are not in it\n"); exit(4); }
    if (! $rows) { echo "nothing to delete\n"; exit(0); }

    $pdo->beginTransaction();
    $ids = array_map(fn ($row) => (int) $row['id'], $rows);
    $st = $pdo->prepare('DELETE FROM `' . POLICY_TABLE . '` WHERE id = ? AND (' . POLICY_WHERE . ')');
    $deleted = 0;
    foreach ($ids as $id) {
        $st->execute([$id]);
        $deleted += $st->rowCount();
    }
    $left = (int) $pdo->query('SELECT COUNT(*) FROM `' . POLICY_TABLE . '` WHERE ' . POLICY_WHERE)->fetchColumn();
    if ($deleted !== count($ids) || $left !== 0) { $pdo->rollBack(); fwrite(STDERR, "ROLLED BACK: expected " . count($ids) . " deleted and 0 left, got $deleted and $left\n"); exit(5); }
    $pdo->commit();
    echo "DELETED $deleted version(s); 0 left. Every other area's versions are untouched.\n";
    exit(0);
}

// restore ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
$would = 0;
foreach (SPEC as $table => $_) {
    $file = "$folder/$table.csv";
    if (! is_file($file)) {
        echo "-- $table: no CSV in the backup\n";
        continue;
    }
    $columns = presentColumns($pdo, $table);
    $fh = fopen($file, 'r');
    $head = fgetcsv($fh, 0, ',', '"', '\\');
    $put = array_values(array_intersect(array_slice($head, 2), $columns));
    echo "-- $table: columns back on this host: " . ($put ? implode(', ', $put) : '(none: run down() of the migration first)') . "\n";
    $n = 0;
    $pdo->beginTransaction();
    while (($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
        $data = array_combine($head, $row);
        foreach ($put as $column) {
            $value = $data[$column];
            if ($value === '' || $value === null) {
                continue;
            }
            $st = $pdo->prepare("UPDATE `$table` SET `$column` = ? WHERE id = ? AND (`$column` IS NULL OR TRIM(`$column`) = '')");
            if ($apply) {
                $st->execute([$value, (int) $data['id']]);
                $n += $st->rowCount();
            } else {
                $n++;
            }
        }
    }
    fclose($fh);
    $apply ? $pdo->commit() : $pdo->rollBack();
    echo '   ' . ($apply ? 'restored' : 'would restore') . " $n value(s) into empty cells\n";
    $would += $n;
}

$file = "$folder/policy_rows.jsonl";
if (is_file($file) && hasTable($pdo, POLICY_TABLE)) {
    $n = 0;
    $pdo->beginTransaction();
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $row = json_decode($line, true);
        $exists = $pdo->prepare('SELECT 1 FROM `' . POLICY_TABLE . '` WHERE id = ?');
        $exists->execute([(int) $row['id']]);
        if ($exists->fetchColumn()) {
            continue;
        }
        if ($apply) {
            $names = array_keys($row);
            $st = $pdo->prepare('INSERT INTO `' . POLICY_TABLE . '` (' . implode(', ', array_map(fn ($c) => "`$c`", $names)) . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')');
            $st->execute(array_values($row));
        }
        $n++;
    }
    $apply ? $pdo->commit() : $pdo->rollBack();
    echo '-- ' . POLICY_TABLE . ': ' . ($apply ? 'put back' : 'would put back') . " $n version(s) that are gone\n";
    $would += $n;
}
echo $apply ? "restored $would item(s)\n" : "DRY RUN: nothing was written ($would item(s) would be restored)\n";
