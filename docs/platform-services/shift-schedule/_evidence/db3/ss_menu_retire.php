<?php
/**
 * Retire menu rows for good: the lead's safety tool around migrations 2027_01_23_110000 (set `organisation`: Guided Setup, Shift Master, Readiness Gates) and 2027_01_23_110100 (set `enterprise-brain`).
 *
 *   Every command takes --set=organisation (the default) or --set=enterprise-brain.
 *   php ss_menu_retire.php <dev|db3> dry                          READ-ONLY. The rows and the rights that the migration would delete, and what else mentions their ids.
 *   php ss_menu_retire.php <dev|db3> before --out=FILE            READ-ONLY. Saves a before-image of every such row and right (all columns) plus a checksum of everything else. Will not overwrite FILE.
 *   php ss_menu_retire.php <dev|db3> verify --before=FILE         READ-ONLY. After the migration: the three addresses are gone, their rights are gone, EVERYTHING ELSE is byte-for-byte as it was.
 *   php ss_menu_retire.php <dev|db3> restore --from=FILE [--apply]  Puts the rows and rights of a before-image back with their own ids. Dry run unless --apply. One transaction. Refuses when an id or address is taken.
 *
 * Matched by access_link, never by id (ids differ between hosts). The two sets never overlap: the Enterprise Brain row is a permission, not only a sidebar entry, so it has its own set.
 * Credentials come from hp_erp/.env at run time and are never printed.
 */
if (PHP_SAPI !== 'cli') exit(2);

const SETS = [
    'organisation' => [
        '/organization/setup'                                                  => 'Guided Setup',
        '/module/organizational-management/organization-setup/shift-master'    => 'Shift Master',
        '/module/organizational-management/readiness-gates'                    => 'Readiness Gates',
    ],
    'enterprise-brain' => [
        '/ai/knowledge-graph/enterprise-brain'                                 => 'Knowledge Graph - Enterprise Brain',
    ],
];
/** The access_links of the chosen set (--set=, default organisation). */
function links(): array { return SETS[$GLOBALS['set']]; }

[$host, $mode] = [$argv[1] ?? '', $argv[2] ?? ''];
$opt = [];
foreach (array_slice($argv, 3) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
}
$set = (string) ($opt['set'] ?? 'organisation');
if (!isset(SETS[$set])) { fwrite(STDERR, "unknown --set=$set (organisation | enterprise-brain)\n"); exit(2); }
$GLOBALS['set'] = $set;
if (!in_array($host, ['dev', 'db3'], true) || !in_array($mode, ['dry', 'before', 'verify', 'restore'], true)) {
    fwrite(STDERR, "usage: php ss_menu_retire.php <dev|db3> <dry|before|verify|restore> [--out=F|--before=F|--from=F] [--apply]\n");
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
echo "host=$host server=$ver mode=$mode set=$set\n";
if ($host === 'db3' && !str_starts_with($ver, '10.1.')) { fwrite(STDERR, "db3 is expected to be MariaDB 10.1: refusing\n"); exit(2); }
$writes = $mode === 'restore' && !empty($opt['apply']);
if (!$writes) $pdo->exec('SET SESSION TRANSACTION READ ONLY');

function rows(PDO $pdo, string $sql, array $a = []): array { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); }
function menuRows(PDO $pdo): array {
    $in = implode(',', array_fill(0, count(links()), '?'));
    return rows($pdo, "SELECT * FROM tblmenumaster_g2g WHERE access_link IN ($in) ORDER BY id", array_keys(links()));
}
function rightsOf(PDO $pdo, array $ids): array {
    if ($ids === []) return [];
    $in = implode(',', array_map('intval', $ids));
    return rows($pdo, "SELECT * FROM tblgroupwise_rights_g2g WHERE menu_id IN ($in) ORDER BY id");
}
function fingerprintOthers(PDO $pdo, array $ids): array {
    $x = $ids === [] ? '0' : implode(',', array_map('intval', $ids));
    $m = rows($pdo, "SELECT COUNT(*) n, SUM(CRC32(CONCAT_WS('|', id, menu_name, COALESCE(parent_id,''), COALESCE(access_link,''), COALESCE(status,''), COALESCE(sort_order,''), COALESCE(sub_institute_id,'')))) crc FROM tblmenumaster_g2g WHERE id NOT IN ($x)")[0];
    $r = rows($pdo, "SELECT COUNT(*) n, SUM(CRC32(CONCAT_WS('|', id, menu_id, profile_id, COALESCE(can_view,''), COALESCE(can_add,''), COALESCE(can_edit,''), COALESCE(can_delete,''), COALESCE(sub_institute_id,'')))) crc FROM tblgroupwise_rights_g2g WHERE menu_id NOT IN ($x)")[0];
    return ['menu' => $m, 'rights' => $r];
}

if ($mode === 'dry') {
    $menu = menuRows($pdo);
    $ids = array_column($menu, 'id');
    foreach ($menu as $r) {
        $c = rows($pdo, 'SELECT COUNT(*) n FROM tblmenumaster_g2g WHERE parent_id = ?', [$r['id']])[0]['n'];
        $rt = rows($pdo, 'SELECT COUNT(*) n, COUNT(DISTINCT profile_id) p FROM tblgroupwise_rights_g2g WHERE menu_id = ?', [$r['id']])[0];
        printf("  id %-4s %-18s status=%s children=%s rights rows=%s (profiles %s)  %s\n", $r['id'], links()[$r['access_link']], $r['status'], $c, $rt['n'], $rt['p'], $r['access_link']);
    }
    if ($set === 'organisation') {
        $enterprise = rows($pdo, "SELECT id FROM tblmenumaster_g2g WHERE access_link = '/ai/knowledge-graph/enterprise-brain'");
        echo "Enterprise Brain row (NOT in this set): " . json_encode(array_column($enterprise, 'id')) . "\n";
    }
    echo "totals: menu rows=" . rows($pdo, 'SELECT COUNT(*) n FROM tblmenumaster_g2g')[0]['n'] . " rights rows=" . rows($pdo, 'SELECT COUNT(*) n FROM tblgroupwise_rights_g2g')[0]['n'] . "\n";
    exit(0);
}

if ($mode === 'before') {
    $out = $opt['out'] ?? '';
    if (!is_string($out) || $out === '') { fwrite(STDERR, "--out=FILE is required\n"); exit(2); }
    if (file_exists($out)) { fwrite(STDERR, "refusing to overwrite $out\n"); exit(2); }
    $menu = menuRows($pdo);
    $ids = array_map('intval', array_column($menu, 'id'));
    $image = [
        'format' => 'organisation-menu-retire-before-image/1', 'host' => $host, 'taken_at' => date('c'),
        'links' => links(), 'set' => $set, 'menu_rows' => $menu, 'rights_rows' => rightsOf($pdo, $ids),
        'others_fingerprint' => fingerprintOthers($pdo, $ids),
    ];
    file_put_contents($out, json_encode($image, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    printf("saved %s: %d menu rows, %d rights rows; others fingerprint menu n=%s rights n=%s\n", basename($out), count($image['menu_rows']), count($image['rights_rows']), $image['others_fingerprint']['menu']['n'], $image['others_fingerprint']['rights']['n']);
    exit(0);
}

$file = $opt['before'] ?? $opt['from'] ?? '';
if (!is_string($file) || !is_file($file)) { fwrite(STDERR, "--before=FILE / --from=FILE is required\n"); exit(2); }
$image = json_decode(file_get_contents($file), true);
if (($image['format'] ?? '') !== 'organisation-menu-retire-before-image/1' || ($image['host'] ?? '') !== $host) { fwrite(STDERR, "not a before-image of this host\n"); exit(2); }
if (($image['set'] ?? 'organisation') !== $set) { fwrite(STDERR, "this before-image is of the set '" . ($image['set'] ?? 'organisation') . "', not '$set': pass the matching --set=\n"); exit(2); }
$imgIds = array_map('intval', array_column($image['menu_rows'], 'id'));

if ($mode === 'verify') {
    $bad = [];
    $left = menuRows($pdo);
    if ($left !== []) $bad[] = 'rows still present: ' . json_encode(array_column($left, 'access_link'));
    $rights = rightsOf($pdo, $imgIds);
    if ($rights !== []) $bad[] = count($rights) . ' rights rows still hang on the old ids';
    $now = fingerprintOthers($pdo, $imgIds);
    if ($now !== $image['others_fingerprint']) $bad[] = 'something ELSE changed: before=' . json_encode($image['others_fingerprint']) . ' now=' . json_encode($now);
    $total = (int) rows($pdo, 'SELECT COUNT(*) n FROM tblmenumaster_g2g')[0]['n'];
    $expect = (int) $image['others_fingerprint']['menu']['n'];
    if ($total !== $expect) $bad[] = "menu total $total, expected $expect";
    echo "three addresses gone: " . ($left === [] ? 'yes' : 'NO') . " | rights on the old ids: " . count($rights) . " | all other menu rows and rights identical: " . ($now === $image['others_fingerprint'] ? 'yes' : 'NO') . "\n";
    echo $bad === [] ? "VERIFY PASS\n" : "VERIFY FAIL:\n - " . implode("\n - ", $bad) . "\n";
    exit($bad === [] ? 0 : 1);
}

// restore
$present = menuRows($pdo);
if ($present !== []) {
    $same = array_column($present, 'id') == array_column($image['menu_rows'], 'id');
    echo $same ? "the rows are already back: nothing to do\n" : "REFUSED: an address of the image is taken by other row(s): " . json_encode(array_column($present, 'id')) . "\n";
    exit($same ? 0 : 1);
}
$taken = rows($pdo, 'SELECT id FROM tblmenumaster_g2g WHERE id IN (' . implode(',', $imgIds) . ')');
if ($taken !== []) { echo "REFUSED: id(s) " . json_encode(array_column($taken, 'id')) . " are taken by other rows\n"; exit(1); }
$rightIds = array_map('intval', array_column($image['rights_rows'], 'id'));
if ($rightIds !== []) {
    $tk = rows($pdo, 'SELECT id FROM tblgroupwise_rights_g2g WHERE id IN (' . implode(',', $rightIds) . ')');
    if ($tk !== []) { echo "REFUSED: rights id(s) taken: " . json_encode(array_column($tk, 'id')) . "\n"; exit(1); }
}
printf("would put back %d menu rows and %d rights rows%s\n", count($image['menu_rows']), count($image['rights_rows']), $writes ? '' : ' (dry run: add --apply)');
if (!$writes) exit(0);
$ins = function (string $table, array $r) use ($pdo) {
    $cols = array_keys($r);
    $sql = 'INSERT INTO `' . $table . '` (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
    $pdo->prepare($sql)->execute(array_values($r));
};
$pdo->beginTransaction();
try {
    foreach ($image['menu_rows'] as $r) $ins('tblmenumaster_g2g', $r);
    foreach ($image['rights_rows'] as $r) $ins('tblgroupwise_rights_g2g', $r);
    $pdo->commit();
} catch (Throwable $e) { $pdo->rollBack(); fwrite(STDERR, 'RESTORE FAILED, rolled back: ' . $e->getMessage() . "\n"); exit(1); }
echo "restored " . count($image['menu_rows']) . " menu rows and " . count($image['rights_rows']) . " rights rows\n";
