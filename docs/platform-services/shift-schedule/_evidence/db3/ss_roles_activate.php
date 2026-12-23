<?php
/**
 * The safety tool around migration 2027_01_24_100000_activate_standard_roles_of_tenants_6_and_7 (owner, 23 Dec 2026: "tenant 6 and 7, nobody else").
 * The migration sets status = 1 on the standard-role rows of organisations 6 and 7 whose status is NULL (12 rows today). This tool is how that is proved on a real database.
 *
 *   php ss_roles_activate.php <dev|db3> dry                            READ-ONLY. The rows the migration would change, who holds them, and what the Role & Permissions list returns now.
 *   php ss_roles_activate.php <dev|db3> before --out=FILE              READ-ONLY. Before-image of those rows (all columns) plus a fingerprint of everything that must not move. Will not overwrite FILE.
 *   php ss_roles_activate.php <dev|db3> verify --before=FILE           READ-ONLY. After the migration: exactly those rows changed (status, updated_at), everything else is byte-for-byte as it was.
 *   php ss_roles_activate.php <dev|db3> restore --from=FILE [--apply]  Puts status and updated_at of the image back. Dry run unless --apply. One transaction. Refuses if a row is not in the state the migration leaves.
 *
 * The migration itself is run with artisan, one file at a time (see the docblock of the migration). Matched by organisation + role key, never by id (the ids happen to be the same on dev and live: 46-57).
 * Credentials come from hp_erp/.env at run time (DB_* = dev, DB3_* = live) and are never printed.
 */
if (PHP_SAPI !== 'cli') exit(2);

const TENANTS = [6, 7];
const KEYS    = ['employee', 'reporting_manager', 'department_head', 'hr_executive', 'hr_manager', 'administrator', 'executive', 'auditor', 'recruiter'];
const EXPECT  = 12; // what the census found on both hosts on 23 Dec 2026; any other number means the data moved and the owner's "yes" no longer describes it: stop
const TABLE   = 'tbluserprofilemaster';

[$host, $mode] = [$argv[1] ?? '', $argv[2] ?? ''];
$opt = [];
foreach (array_slice($argv, 3) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
}
if (!in_array($host, ['dev', 'db3'], true) || !in_array($mode, ['dry', 'before', 'verify', 'restore'], true)) {
    fwrite(STDERR, "usage: php ss_roles_activate.php <dev|db3> <dry|before|verify|restore> [--out=F|--before=F|--from=F] [--apply]\n");
    exit(2);
}

$envFile = getenv('SS_ENV_FILE') ?: 'C:/Users/MILAN/Downloads/hp_erp/.env';
$env = [];
foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
    if ($l === '' || $l[0] === '#' || !str_contains($l, '=')) continue;
    [$k, $v] = explode('=', $l, 2);
    $env[trim($k)] = trim($v, " \t\"'");
}
$p = $host === 'db3' ? 'DB3_' : 'DB_';
$pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $env[$p . 'HOST'], $env[$p . 'PORT'], $env[$p . 'DATABASE']), $env[$p . 'USERNAME'], $env[$p . 'PASSWORD'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$ver = $pdo->query('SELECT VERSION() v')->fetch()['v'];
echo "host=$host server=$ver mode=$mode\n";
if ($host === 'db3' && !str_starts_with($ver, '10.1.')) { fwrite(STDERR, "db3 is expected to be MariaDB 10.1: refusing\n"); exit(2); }
$writes = $mode === 'restore' && !empty($opt['apply']);
if (!$writes) $pdo->exec('SET SESSION TRANSACTION READ ONLY');

function rows(PDO $pdo, string $sql, array $a = []): array { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); }
/** null stays null, everything else is compared as text (PDO returns ints or strings depending on the driver) */
function n($v): ?string { return $v === null ? null : (string) $v; }
function in_list(array $a): string { return implode(',', array_map('intval', $a)); }
function qs(array $a): string { return implode(',', array_map(fn ($x) => "'" . $x . "'", $a)); }

/** the rows the migration changes: same predicate as the migration */
function targets(PDO $pdo): array {
    return rows($pdo, 'SELECT * FROM ' . TABLE . ' WHERE sub_institute_id IN (' . in_list(TENANTS) . ') AND role_key IN (' . qs(KEYS) . ') AND status IS NULL AND deleted_at IS NULL ORDER BY id');
}

function columns(PDO $pdo, string $table = TABLE): array {
    return array_column(rows($pdo, "SELECT column_name c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '$table' ORDER BY ordinal_position"), 'c');
}

/** a checksum of one whole row of $table: every column, so no column can change unseen (nothing is assumed about the schema) */
function rowCrc(PDO $pdo, string $table = TABLE): string {
    $parts = array_map(fn ($c) => "IFNULL(CAST(`$c` AS CHAR),'~')", columns($pdo, $table));
    return "CRC32(CONCAT_WS('#'," . implode(',', $parts) . '))';
}

/** count + two checksums of every row of the table that is NOT one of $ids */
function rest(PDO $pdo, array $ids): array {
    $expr = rowCrc($pdo);
    $where = $ids ? 'WHERE id NOT IN (' . in_list($ids) . ')' : '';
    $r = rows($pdo, "SELECT COUNT(*) c, SUM($expr) s, BIT_XOR($expr) x FROM " . TABLE . " $where")[0];
    return ['rows' => (int) $r['c'], 'sum' => n($r['s']), 'xor' => n($r['x'])];
}

function listCounts(PDO $pdo): array {
    $out = [];
    foreach (TENANTS as $t) {
        // the query behind the Role & Permissions sidebar (tblmenumasterG2gController::displayUserProfilesG2g)
        $out[(string) $t] = (int) rows($pdo, 'SELECT COUNT(*) c FROM ' . TABLE . ' WHERE sub_institute_id = ? AND status = 1 AND deleted_at IS NULL', [$t])[0]['c'];
    }
    return $out;
}

function dependents(PDO $pdo, array $ids): array {
    if (!$ids) return [];
    $in = in_list($ids);
    $people = rows($pdo, "SELECT user_profile_id p, COUNT(*) c FROM tbluser WHERE user_profile_id IN ($in) AND deleted_at IS NULL GROUP BY user_profile_id ORDER BY user_profile_id");
    $rights = rows($pdo, 'SELECT profile_id p, COUNT(*) c, SUM(' . rowCrc($pdo, 'tblgroupwise_rights_g2g') . ") s FROM tblgroupwise_rights_g2g WHERE profile_id IN ($in) GROUP BY profile_id ORDER BY profile_id");
    return [
        'people_by_profile' => array_column($people, 'c', 'p'),
        'rights_by_profile' => array_map(fn ($r) => ['rows' => (int) $r['c'], 'sum' => n($r['s'])], array_column($rights, null, 'p')),
        'tbluser_total'     => (int) rows($pdo, 'SELECT COUNT(*) c FROM tbluser')[0]['c'],
        'rights_total'      => (int) rows($pdo, 'SELECT COUNT(*) c FROM tblgroupwise_rights_g2g')[0]['c'],
    ];
}

/**
 * The Knowledge Graph sync: an AFTER UPDATE trigger on the table queues one row per changed profile in g2g_graph_outbox. Dev has the triggers; live has the outbox table but NO trigger on
 * this table (checked 23 Dec 2026), so on live nothing is queued. Whether a row is expected is read from the host, not assumed.
 */
function outbox(PDO $pdo): ?array {
    $has = rows($pdo, "SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'g2g_graph_outbox' LIMIT 1");
    if (!$has) return null;
    $r = rows($pdo, "SELECT COUNT(*) c, IFNULL(MAX(id),0) m FROM g2g_graph_outbox WHERE source_table = '" . TABLE . "'")[0];
    $trig = (int) rows($pdo, "SELECT COUNT(*) c FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND event_object_table = '" . TABLE . "' AND event_manipulation = 'UPDATE'")[0]['c'];
    return ['rows' => (int) $r['c'], 'max_id' => (int) $r['m'], 'update_triggers' => $trig];
}

$pass = true;
function check(string $what, bool $ok, string $detail = ''): void { global $pass; if (!$ok) $pass = false; echo ($ok ? '  PASS ' : '  FAIL ') . $what . ($detail !== '' ? "  [$detail]" : '') . "\n"; }

function describe(array $t): void {
    foreach ($t as $r) {
        echo sprintf("   id %-4s org %-3s %-20s role_key=%-18s status=%-4s is_system=%-4s data_scope=%s\n", $r['id'], $r['sub_institute_id'], $r['name'], $r['role_key'], $r['status'] ?? 'NULL', $r['is_system'] ?? 'NULL', $r['data_scope'] ?? 'NULL');
    }
}

if ($mode === 'dry' || $mode === 'before') {
    $t = targets($pdo);
    $ids = array_map(fn ($r) => (int) $r['id'], $t);
    echo "rows the migration would change: " . count($t) . " (expected " . EXPECT . ")\n";
    describe($t);
    $dep = dependents($pdo, $ids);
    echo "people holding them (not changed by the migration): " . json_encode($dep['people_by_profile'] ?? []) . "\n";
    echo "rights rows on them (not changed): " . json_encode(array_map(fn ($x) => $x['rows'], $dep['rights_by_profile'] ?? [])) . "\n";
    $now = listCounts($pdo);
    echo "Role & Permissions list now returns: organisation 6 = {$now['6']}, organisation 7 = {$now['7']}; after the migration it would return " . ($now['6'] + count(array_filter($t, fn ($r) => (int) $r['sub_institute_id'] === 6))) . " and " . ($now['7'] + count(array_filter($t, fn ($r) => (int) $r['sub_institute_id'] === 7))) . "\n";
    $ob = outbox($pdo);
    if ($ob === null) echo "no g2g_graph_outbox table here: nothing is queued for the Knowledge Graph\n";
    else echo "g2g_graph_outbox rows for this table now: {$ob['rows']}; AFTER UPDATE triggers on the table: {$ob['update_triggers']} => the migration will " . ($ob['update_triggers'] > 0 ? 'queue one pending UPDATE row per changed profile (normal app behaviour, not switched off)' : 'queue nothing on this host') . "\n";
    if (count($t) !== EXPECT) { fwrite(STDERR, "REFUSED: " . count($t) . " rows match, the approval was for " . EXPECT . ". The data has moved: stop and ask the owner.\n"); exit(3); }
    if ($mode === 'dry') exit(0);

    $out = (string) ($opt['out'] ?? '');
    if ($out === '') { fwrite(STDERR, "before needs --out=FILE\n"); exit(2); }
    if (is_file($out)) { fwrite(STDERR, "REFUSED: $out already exists (a before-image is never overwritten)\n"); exit(2); }
    $image = [
        'host' => $host, 'server' => $ver, 'taken_at' => date('c'), 'tenants' => TENANTS, 'expected_rows' => EXPECT,
        'target_ids' => $ids, 'target_rows' => $t, 'columns' => columns($pdo),
        'rest_of_table' => rest($pdo, $ids), 'list_counts' => $now, 'dependents' => $dep, 'outbox' => $ob,
        'normal_status_as_char' => rows($pdo, 'SELECT DISTINCT CAST(status AS CHAR) s, HEX(status) h FROM ' . TABLE . ' WHERE status = 1'),
    ];
    file_put_contents($out, json_encode($image, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    echo "before-image saved: $out (" . count($t) . " rows, rest of the table: {$image['rest_of_table']['rows']} rows)\n";
    exit(0);
}

if ($mode === 'verify') {
    $f = (string) ($opt['before'] ?? '');
    if (!is_file($f)) { fwrite(STDERR, "verify needs --before=FILE\n"); exit(2); }
    $img = json_decode(file_get_contents($f), true);
    if (($img['host'] ?? '') !== $host) { fwrite(STDERR, "that image is from " . ($img['host'] ?? '?') . ", not $host\n"); exit(2); }
    $ids = array_map('intval', $img['target_ids']);
    echo "comparing with the before-image of " . $img['taken_at'] . " (" . count($ids) . " rows)\n";

    $now = [];
    foreach (rows($pdo, 'SELECT * FROM ' . TABLE . ' WHERE id IN (' . in_list($ids) . ') ORDER BY id') as $r) $now[(int) $r['id']] = $r;
    check('all ' . count($ids) . ' rows still exist', count($now) === count($ids));

    $allActive = true; $othersSame = true; $touched = true;
    foreach ($img['target_rows'] as $b) {
        $a = $now[(int) $b['id']] ?? null;
        if (!$a) { $allActive = $othersSame = $touched = false; continue; }
        if (n($a['status']) !== '1') $allActive = false;
        if (n($a['updated_at']) === n($b['updated_at']) || $a['updated_at'] === null) $touched = false;
        foreach ($b as $col => $val) {
            if ($col === 'status' || $col === 'updated_at') continue;
            if (n($a[$col] ?? null) !== n($val)) { $othersSame = false; echo "      difference in id {$b['id']} column $col: " . var_export($val, true) . ' -> ' . var_export($a[$col] ?? null, true) . "\n"; }
        }
    }
    check('status is 1 on every one of them', $allActive);
    check('updated_at moved on every one of them', $touched);
    check('every other column of those rows is unchanged', $othersSame);

    $a = rows($pdo, 'SELECT DISTINCT CAST(status AS CHAR) s, HEX(status) h FROM ' . TABLE . ' WHERE id IN (' . in_list($ids) . ')');
    check("stored the same way as the other active roles (text/hex of status)", $a == [['s' => '1', 'h' => '1']] && $img['normal_status_as_char'] == [['s' => '1', 'h' => '1']], json_encode($a));

    $rest = rest($pdo, $ids);
    check('every OTHER row of ' . TABLE . ' is byte-for-byte as it was', $rest == $img['rest_of_table'], "rows {$rest['rows']}/{$img['rest_of_table']['rows']}");

    $dep = dependents($pdo, $ids);
    foreach (['people_by_profile', 'rights_by_profile'] as $k) {
        check("$k unchanged (the migration touches neither people nor rights)", json_encode($dep[$k]) === json_encode($img['dependents'][$k]));
    }
    check('tbluser and rights tables have the same number of rows', $dep['tbluser_total'] === $img['dependents']['tbluser_total'] && $dep['rights_total'] === $img['dependents']['rights_total'],
        "tbluser {$dep['tbluser_total']}, rights {$dep['rights_total']}");

    $after = listCounts($pdo);
    $want = [];
    foreach (TENANTS as $t) $want[(string) $t] = $img['list_counts'][(string) $t] + count(array_filter($img['target_rows'], fn ($r) => (int) $r['sub_institute_id'] === $t));
    check('the Role & Permissions list now returns the extra roles', $after == $want, 'now ' . json_encode($after) . ', expected ' . json_encode($want));

    if ($img['outbox'] !== null) {
        $new = rows($pdo, "SELECT record_id r, operation o, status s, COUNT(*) c FROM g2g_graph_outbox WHERE source_table = '" . TABLE . "' AND id > ? AND record_id IN (" . in_list($ids) . ') GROUP BY record_id, operation, status ORDER BY record_id', [$img['outbox']['max_id']]);
        $seen = array_unique(array_column($new, 'r'));
        $ops = array_values(array_unique(array_column($new, 'o')));
        if ($img['outbox']['update_triggers'] > 0) {
            check('the Knowledge Graph sync queued an UPDATE for each of the ' . count($ids) . ' profiles', count($seen) === count($ids) && $ops === ['UPDATE'], 'queued for ' . count($seen) . ' profiles, operations ' . json_encode($ops));
        } else {
            check('no trigger on this host, so nothing was queued for the Knowledge Graph', count($new) === 0, count($new) . ' new outbox rows for these profiles');
        }
    }
    echo $pass ? "VERIFY PASS\n" : "VERIFY FAIL\n";
    exit($pass ? 0 : 1);
}

if ($mode === 'restore') {
    $f = (string) ($opt['from'] ?? '');
    if (!is_file($f)) { fwrite(STDERR, "restore needs --from=FILE\n"); exit(2); }
    $img = json_decode(file_get_contents($f), true);
    if (($img['host'] ?? '') !== $host) { fwrite(STDERR, "that image is from " . ($img['host'] ?? '?') . ", not $host\n"); exit(2); }
    $ids = array_map('intval', $img['target_ids']);
    $cur = [];
    foreach (rows($pdo, 'SELECT * FROM ' . TABLE . ' WHERE id IN (' . in_list($ids) . ') ORDER BY id') as $r) $cur[(int) $r['id']] = $r;
    $bad = [];
    foreach ($img['target_rows'] as $b) {
        $a = $cur[(int) $b['id']] ?? null;
        if (!$a) { $bad[] = "id {$b['id']} is gone"; continue; }
        if (n($a['status']) !== '1') { $bad[] = "id {$b['id']} is not status 1 (" . var_export($a['status'], true) . '): not in the state the migration leaves'; continue; }
        foreach ($b as $col => $val) {
            if ($col === 'status' || $col === 'updated_at') continue;
            if (n($a[$col] ?? null) !== n($val)) $bad[] = "id {$b['id']} column $col changed since the image";
        }
    }
    if ($bad) { fwrite(STDERR, "REFUSED:\n  " . implode("\n  ", $bad) . "\n"); exit(3); }
    echo "would put back, for " . count($ids) . " rows: status = NULL and updated_at = the image's value (ids " . implode(',', $ids) . ")\n";
    if (!$writes) { echo "dry run: nothing written (add --apply)\n"; exit(0); }
    $pdo->beginTransaction();
    $n = 0;
    $up = $pdo->prepare('UPDATE ' . TABLE . ' SET status = NULL, updated_at = ? WHERE id = ? AND status = 1');
    foreach ($img['target_rows'] as $b) { $up->execute([$b['updated_at'], (int) $b['id']]); $n += $up->rowCount(); }
    if ($n !== count($ids)) { $pdo->rollBack(); fwrite(STDERR, "ROLLED BACK: $n rows changed, expected " . count($ids) . "\n"); exit(4); }
    $pdo->commit();
    echo "restored $n rows.\n";

    // prove it: every row is exactly what the image says, and the rest of the table did not move
    $back = [];
    foreach (rows($pdo, 'SELECT * FROM ' . TABLE . ' WHERE id IN (' . in_list($ids) . ') ORDER BY id') as $r) $back[(int) $r['id']] = $r;
    $same = count($back) === count($ids);
    foreach ($img['target_rows'] as $b) {
        foreach ($b as $col => $val) {
            if (n($back[(int) $b['id']][$col] ?? null) !== n($val)) { $same = false; echo "      id {$b['id']} column $col: image " . var_export($val, true) . ' now ' . var_export($back[(int) $b['id']][$col] ?? null, true) . "\n"; }
        }
    }
    check('every restored row equals the before-image, column by column', $same);
    check('every OTHER row of ' . TABLE . ' is byte-for-byte as in the image', rest($pdo, $ids) == $img['rest_of_table']);
    check('the Role & Permissions list is back to what it was', listCounts($pdo) == $img['list_counts'], json_encode(listCounts($pdo)));
    echo $pass ? "RESTORE PASS\n" : "RESTORE FAIL\n";
    exit($pass ? 0 : 1);
}
