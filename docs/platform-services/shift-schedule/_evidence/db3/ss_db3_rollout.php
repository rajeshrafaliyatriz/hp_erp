<?php
/**
 * Shift / Attendance / Schedule merge: db3 (live) rollout helper. Run by the lead only.
 *
 *   php ss_db3_rollout.php <dev|db3> before   [--out=FILE]   READ-ONLY. Snapshot + checksums of everything the merge must not move.
 *   php ss_db3_rollout.php <dev|db3> rehearse               WRITES ONLY zz_probe_ss_* scratch tables (created, exercised, dropped). db3 only after `before` was saved.
 *   php ss_db3_rollout.php <dev|db3> after    --before=FILE READ-ONLY. Compares with the saved snapshot; exits 1 on any unexpected difference.
 *
 * Credentials come from hp_erp/.env at run time (DB_* = dev, DB3_* = db3) and are never printed.
 * The real migrations are NOT run here: they are run one file at a time with artisan (see 00-PROGRESS.md section 10).
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$hostKey = $argv[1] ?? '';
$mode    = $argv[2] ?? '';
$opts    = [];
foreach (array_slice($argv, 3) as $arg) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    }
}

if (!in_array($hostKey, ['dev', 'db3'], true) || !in_array($mode, ['before', 'rehearse', 'after'], true)) {
    fwrite(STDERR, "usage: php ss_db3_rollout.php <dev|db3> <before|rehearse|after> [--out=FILE|--before=FILE]\n");
    exit(2);
}

// --- env + connection ------------------------------------------------------------------------------
$envFile = realpath(__DIR__ . '/../../../../../.env');
if (!$envFile || !is_file($envFile)) {
    fwrite(STDERR, "cannot find hp_erp/.env\n");
    exit(2);
}
$env = [];
foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if ($line[0] === '#' || !str_contains($line, '=')) {
        continue;
    }
    [$k, $v] = explode('=', $line, 2);
    $env[trim($k)] = trim($v, " \t\"'");
}
$p = $hostKey === 'db3' ? 'DB3_' : 'DB_';
foreach (['HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD'] as $need) {
    if (!isset($env[$p . $need])) {
        fwrite(STDERR, "missing {$p}{$need} in .env\n");
        exit(2);
    }
}
$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $env[$p . 'HOST'], $env[$p . 'PORT'], $env[$p . 'DATABASE']);
$pdo = new PDO($dsn, $env[$p . 'USERNAME'], $env[$p . 'PASSWORD'], [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$ver = $pdo->query('SELECT VERSION() v, DATABASE() d')->fetch();
echo "host={$hostKey} database={$ver['d']} server={$ver['v']} mode={$mode}\n";
if ($hostKey === 'db3' && !str_starts_with($ver['v'], '10.1.')) {
    fwrite(STDERR, "db3 is expected to be MariaDB 10.1.x, got {$ver['v']}: refusing to continue\n");
    exit(2);
}

$readOnly = $mode !== 'rehearse';
if ($readOnly) {
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
}

function one(PDO $pdo, string $sql, array $args = [])
{
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetch();
}
function all(PDO $pdo, string $sql, array $args = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}
function tableExists(PDO $pdo, string $t): bool
{
    return one($pdo, 'SELECT 1 x FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$t]) !== false;
}
function columnExists(PDO $pdo, string $t, string $c): bool
{
    return one($pdo, 'SELECT 1 x FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [$t, $c]) !== false;
}

$days   = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
$rosterCols = [];
foreach ($days as $d) {
    $rosterCols[] = $d;
    $rosterCols[] = $d . '_in_date';
    $rosterCols[] = $d . '_out_date';
}

function snapshot(PDO $pdo, array $rosterCols): array
{
    $snap = [];

    // Everything payroll and the attendance screens read, as one order-independent checksum + count.
    $parts = implode(",'|',", array_map(fn ($c) => "COALESCE(`$c`,'~')", array_merge(['id', 'status', 'department_id', 'joined_date', 'sub_institute_id'], $rosterCols)));
    $snap['tbluser_core'] = one($pdo, "SELECT COUNT(*) n, SUM(CRC32(CONCAT($parts))) crc FROM tbluser");

    $snap['tbluser_shift_id'] = columnExists($pdo, 'tbluser', 'shift_id')
        ? one($pdo, "SELECT COUNT(*) n, SUM(CRC32(CONCAT(id,'|',COALESCE(shift_id,'~')))) crc FROM tbluser")
        : null;

    $snap['hrms_attendances'] = one($pdo, "SELECT COUNT(*) n, SUM(CRC32(CONCAT_WS('|',id,COALESCE(user_id,'~'),COALESCE(day,'~'),COALESCE(punchin_time,'~'),COALESCE(punchout_time,'~'),COALESCE(status,'~'),COALESCE(timestamp_diff,'~'),COALESCE(sub_institute_id,'~')))) crc FROM hrms_attendances");

    foreach (['hrms_attendance_edits', 'hrms_attendance_regularisations', 'hrms_employee_roster_provenance', 'hrms_department_schedules', 'hrms_employee_schedule_requests', 'hrms_employee_schedule_request_days', 'hrms_holidays', 'hrms_weekdays', 'general_data', 'tenant_setting'] as $t) {
        $snap['count_' . $t] = tableExists($pdo, $t) ? (int) one($pdo, "SELECT COUNT(*) n FROM `$t`")['n'] : null;
    }

    // The before-image of the one existing table the merge touches (its existing columns only).
    $snap['hrms_shifts_rows'] = tableExists($pdo, 'hrms_shifts')
        ? all($pdo, 'SELECT id, sub_institute_id, name, code, start_time, end_time, is_overnight, break_minutes, grace_minutes, color, description, status, created_by, updated_by, created_at, updated_at, deleted_at FROM hrms_shifts ORDER BY id')
        : null;

    $snap['has_hrms_shifts_category'] = columnExists($pdo, 'hrms_shifts', 'category');
    foreach (['hrms_shift_days', 'hrms_shift_assignments', 'hrms_department_shift_defaults'] as $t) {
        $snap['has_' . $t] = tableExists($pdo, $t);
    }

    $snap['migrations_recorded'] = array_column(all($pdo, "SELECT migration FROM migrations WHERE migration LIKE '2027_01_23_10%' ORDER BY migration"), 'migration');
    $snap['leftover_zz_probe_ss'] = array_column(all($pdo, "SELECT TABLE_NAME t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'zz\\_probe\\_ss\\_%'"), 't');

    return $snap;
}

if ($mode === 'before') {
    $snap = snapshot($pdo, $rosterCols);
    $snap['_taken_at'] = date('c');
    $snap['_host']     = $hostKey;
    $out = $opts['out'] ?? (__DIR__ . "/before-{$hostKey}.json");
    file_put_contents($out, json_encode($snap, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    echo "saved " . basename($out) . "\n";
    printf("tbluser n=%s crc=%s | attendances n=%s crc=%s | shifts=%d | has category=%s days=%s assignments=%s defaults=%s | migrations recorded=%d | leftover zz_probe_ss=%d\n",
        $snap['tbluser_core']['n'], $snap['tbluser_core']['crc'], $snap['hrms_attendances']['n'], $snap['hrms_attendances']['crc'],
        count($snap['hrms_shifts_rows'] ?? []), json_encode($snap['has_hrms_shifts_category']), json_encode($snap['has_hrms_shift_days']),
        json_encode($snap['has_hrms_shift_assignments']), json_encode($snap['has_hrms_department_shift_defaults']),
        count($snap['migrations_recorded']), count($snap['leftover_zz_probe_ss']));
    exit(0);
}

if ($mode === 'after') {
    $beforeFile = $opts['before'] ?? '';
    if (!is_file($beforeFile)) {
        fwrite(STDERR, "--before=FILE is required\n");
        exit(2);
    }
    $before = json_decode(file_get_contents($beforeFile), true);
    $now    = snapshot($pdo, $rosterCols);
    $bad    = [];

    // These must be byte-for-byte what they were (pay-neutral, decision D2).
    foreach (['tbluser_core', 'tbluser_shift_id', 'hrms_attendances'] as $key) {
        if ($before[$key] !== $now[$key]) {
            $bad[] = "$key changed: before=" . json_encode($before[$key]) . ' after=' . json_encode($now[$key]);
        }
    }
    foreach (array_filter(array_keys($before), fn ($k) => str_starts_with($k, 'count_')) as $key) {
        if ($before[$key] !== $now[$key]) {
            $bad[] = "$key changed: {$before[$key]} -> {$now[$key]}";
        }
    }
    // hrms_shifts: every existing column of every row is unchanged.
    if ($before['hrms_shifts_rows'] !== null) {
        $nowRows = [];
        foreach (all($pdo, 'SELECT id, sub_institute_id, name, code, start_time, end_time, is_overnight, break_minutes, grace_minutes, color, description, status, created_by, updated_by, created_at, updated_at, deleted_at FROM hrms_shifts ORDER BY id') as $r) {
            $nowRows[] = $r;
        }
        if ($before['hrms_shifts_rows'] !== $nowRows) {
            $bad[] = 'hrms_shifts existing columns changed';
        }
    }
    if ($now['leftover_zz_probe_ss'] !== []) {
        $bad[] = 'scratch tables left behind: ' . implode(',', $now['leftover_zz_probe_ss']);
    }

    echo "new objects: category=" . json_encode($now['has_hrms_shifts_category']) . ' shift_days=' . json_encode($now['has_hrms_shift_days'])
        . ' assignments=' . json_encode($now['has_hrms_shift_assignments']) . ' defaults=' . json_encode($now['has_hrms_department_shift_defaults'])
        . ' recorded=' . json_encode($now['migrations_recorded']) . "\n";
    if (tableExists($pdo, 'hrms_shift_days')) {
        $r = one($pdo, 'SELECT COUNT(*) n, COUNT(DISTINCT shift_id) s FROM hrms_shift_days');
        $s = one($pdo, 'SELECT COUNT(*) n FROM hrms_shifts');
        echo "hrms_shift_days rows={$r['n']} for {$r['s']} shifts (hrms_shifts has {$s['n']}; expect 7 x shifts)\n";
        if ((int) $r['n'] !== 7 * (int) $s['n']) {
            $bad[] = 'hrms_shift_days is not 7 rows per shift';
        }
    }
    if ($bad === []) {
        echo "AFTER == BEFORE for everything the merge must not move: PASS\n";
        exit(0);
    }
    echo "FAIL:\n - " . implode("\n - ", $bad) . "\n";
    exit(1);
}

// --- rehearse: scratch tables only ----------------------------------------------------------------
$created = [];
$drop = function () use ($pdo, &$created) {
    foreach (array_reverse($created) as $t) {
        $pdo->exec("DROP TABLE IF EXISTS `$t`");
    }
};
try {
    $fail = [];

    // 1. category on a copy of hrms_shifts (exactly the migration's ALTER + UPDATE).
    $pdo->exec('CREATE TABLE zz_probe_ss_hrms_shifts LIKE hrms_shifts');
    $created[] = 'zz_probe_ss_hrms_shifts';
    $pdo->exec('INSERT INTO zz_probe_ss_hrms_shifts SELECT * FROM hrms_shifts');
    $copied = (int) one($pdo, 'SELECT COUNT(*) n FROM zz_probe_ss_hrms_shifts')['n'];
    $orig   = (int) one($pdo, 'SELECT COUNT(*) n FROM hrms_shifts')['n'];
    if ($copied !== $orig) {
        $fail[] = "copy has $copied rows, original $orig";
    }
    $pdo->exec('ALTER TABLE zz_probe_ss_hrms_shifts ADD COLUMN category varchar(16) NULL AFTER color');
    $pdo->exec("UPDATE zz_probe_ss_hrms_shifts SET category = CASE
                WHEN is_overnight = 1 THEN 'night'
                WHEN start_time < '12:00:00' AND end_time <= '17:00:00' THEN 'morning'
                WHEN start_time >= '12:00:00' THEN 'evening'
                ELSE 'general' END
             WHERE category IS NULL");
    echo "[1] category: ALTER + UPDATE ran on a copy of {$orig} shift rows: " . json_encode(all($pdo, 'SELECT id, name, category FROM zz_probe_ss_hrms_shifts ORDER BY id')) . "\n";

    // 2-4. the three new tables, DDL exactly as `SHOW CREATE TABLE` printed it on dev (names prefixed).
    $ddl = [
        'zz_probe_ss_hrms_shift_days' => "CREATE TABLE `zz_probe_ss_hrms_shift_days` (
          `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT, `sub_institute_id` bigint(20) unsigned NOT NULL, `shift_id` bigint(20) unsigned NOT NULL,
          `weekday` varchar(9) NOT NULL, `is_working` tinyint(1) NOT NULL DEFAULT 1, `start_time` time DEFAULT NULL, `end_time` time DEFAULT NULL,
          `created_at` timestamp NULL DEFAULT NULL, `updated_at` timestamp NULL DEFAULT NULL, PRIMARY KEY (`id`),
          UNIQUE KEY `hshiftday_shift_weekday_uq` (`shift_id`,`weekday`), KEY `hshiftday_tenant_idx` (`sub_institute_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'zz_probe_ss_hrms_shift_assignments' => "CREATE TABLE `zz_probe_ss_hrms_shift_assignments` (
          `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT, `sub_institute_id` bigint(20) unsigned NOT NULL, `user_id` bigint(20) unsigned NOT NULL,
          `shift_id` bigint(20) unsigned DEFAULT NULL, `kind` varchar(10) NOT NULL, `week` text NOT NULL, `valid_from` date NOT NULL, `valid_to` date DEFAULT NULL,
          `source` varchar(24) NOT NULL, `set_by` bigint(20) unsigned DEFAULT NULL, `note` varchar(191) DEFAULT NULL,
          `created_at` timestamp NULL DEFAULT NULL, `updated_at` timestamp NULL DEFAULT NULL, PRIMARY KEY (`id`),
          KEY `hshiftasg_tenant_user_to_idx` (`sub_institute_id`,`user_id`,`valid_to`), KEY `hshiftasg_tenant_shift_idx` (`sub_institute_id`,`shift_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'zz_probe_ss_hrms_department_shift_defaults' => "CREATE TABLE `zz_probe_ss_hrms_department_shift_defaults` (
          `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT, `sub_institute_id` bigint(20) unsigned NOT NULL, `department_id` bigint(20) unsigned NOT NULL,
          `shift_id` bigint(20) unsigned NOT NULL, `updated_by` bigint(20) unsigned DEFAULT NULL,
          `created_at` timestamp NULL DEFAULT NULL, `updated_at` timestamp NULL DEFAULT NULL, PRIMARY KEY (`id`),
          UNIQUE KEY `hdeptshift_tenant_dept_uq` (`sub_institute_id`,`department_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    foreach ($ddl as $name => $sql) {
        $pdo->exec($sql);
        $created[] = $name;
    }
    // The seed of hrms_shift_days: the usual working mask SELECT of the migration must run on 10.1 (positional GROUP BY).
    $rows = all($pdo, 'SELECT COALESCE(monday,0) AS d1, COALESCE(tuesday,0) AS d2, COALESCE(wednesday,0) AS d3, COALESCE(thursday,0) AS d4, COALESCE(friday,0) AS d5,
                COALESCE(saturday,0) AS d6, COALESCE(sunday,0) AS d7, COUNT(*) AS people FROM tbluser WHERE sub_institute_id = ? AND status = 1 AND deleted_at IS NULL
                GROUP BY 1, 2, 3, 4, 5, 6, 7 ORDER BY people DESC LIMIT 3', [6]);
    echo "[5] usual-working-mask SELECT ran on 10.1 for tenant 6: " . json_encode($rows) . "\n";
    // Insert + the unique key + a duplicate refusal, on the scratch copies.
    $pdo->exec("INSERT INTO zz_probe_ss_hrms_shift_days (sub_institute_id, shift_id, weekday, is_working, start_time, end_time, created_at, updated_at) VALUES (6, 1, 'monday', 1, '09:00:00', '18:00:00', NOW(), NOW())");
    try {
        $pdo->exec("INSERT INTO zz_probe_ss_hrms_shift_days (sub_institute_id, shift_id, weekday, is_working, created_at, updated_at) VALUES (6, 1, 'monday', 1, NOW(), NOW())");
        $fail[] = 'duplicate (shift_id, weekday) was accepted';
    } catch (PDOException $e) {
        echo "[2] unique (shift_id, weekday) refused the duplicate, as designed\n";
    }
    $pdo->exec("INSERT INTO zz_probe_ss_hrms_shift_assignments (sub_institute_id, user_id, shift_id, kind, week, valid_from, source, created_at, updated_at) VALUES (6, 1, 1, 'shift', '[]', CURDATE(), 'rehearsal', NOW(), NOW())");
    $pdo->exec("INSERT INTO zz_probe_ss_hrms_department_shift_defaults (sub_institute_id, department_id, shift_id, created_at, updated_at) VALUES (6, 1, 1, NOW(), NOW())");
    echo "[3,4] assignments + department defaults tables accept rows on this server\n";

    $drop();
    $created = [];
    $left = all($pdo, "SELECT TABLE_NAME t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'zz\\_probe\\_ss\\_%'");
    if ($left !== []) {
        $fail[] = 'scratch tables left: ' . json_encode($left);
    }
    if ($fail === []) {
        echo "REHEARSAL PASS: all four migration statements run on this server; scratch tables dropped (0 left)\n";
        exit(0);
    }
    echo "REHEARSAL FAIL:\n - " . implode("\n - ", $fail) . "\n";
    exit(1);
} catch (Throwable $e) {
    $drop();
    fwrite(STDERR, 'REHEARSAL ERROR: ' . get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
