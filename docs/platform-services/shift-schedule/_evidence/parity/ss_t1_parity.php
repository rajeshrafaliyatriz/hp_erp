<?php
declare(strict_types=1);

/**
 * ss_t1_parity.php - T1 pay parity harness for the Shift / Attendance / Schedule merge. READ-ONLY on every database.
 *
 * WHAT IT PROVES (three independent checks per host; all must pass for exit 0):
 *   1. FROZEN FILES    the B-*.csv files in `_evidence/stage0/` still hash to the sha256 values written in `B-baseline-manifest.md`.
 *   2. CODE            PayrollController.php (the old payroll engine) is byte-identical to the git blob the baseline ran (db9e73bc...). Contract D2(a): no payroll code changes.
 *   3. LIVE INPUTS     the rows payroll reads (`hrms_attendances`, `tbluser.saturday_in_date/status/department_id`, leaves, holidays, weekdays) on the host still
 *                      match the frozen input CSVs: exact sha256 of the manifest SELECTs, plus a ROW-LEVEL classification so a legitimate change (new punches in the open
 *                      month, a new user) is told apart from drift inside the frozen window (a back-dated punch, a changed Saturday time, a disabled user).
 *   4. RECOMPUTE       the EXISTING PayrollController::getTotalDays / getSaturdayLateCount are run for every frozen tenant-month and the CSV is compared with
 *                      `B-recompute-<host>.csv` byte for byte (sha256) and, when different, row by row and column by column.
 *
 * SAFETY (every statement the harness can send):
 *   - the connection class `SsReadOnlyMySqlConnection` REFUSES, in PHP and before anything reaches the network, every statement that is not SELECT/SHOW/EXPLAIN
 *     (and every SELECT ... FOR UPDATE / INTO OUTFILE); insert/update/delete/affectingStatement/unprepared are refused unconditionally;
 *   - the PDO session is opened with `SET SESSION TRANSACTION READ ONLY` as the init command (so it is re-applied on every reconnect) and
 *     `@@session.tx_read_only = 1` is asserted before and after the run;
 *   - a self-test at start tries to send a DELETE and a CREATE through the wrapper and requires both to be refused.
 *   - credentials are parsed from `.env` at run time and are never printed.
 *
 * USAGE (from anywhere; PHP 8.2 CLI with pdo_mysql, vendor/ installed):
 *   php ss_t1_parity.php dev            # dev   (DB_*  keys)    about 1.5 min
 *   php ss_t1_parity.php db3            # db3   (DB3_* keys)    about 10 min (remote latency)
 *   php ss_t1_parity.php both           # dev then db3, one after the other (never in parallel)
 *   options: --out-dir=DIR  --frozen-dir=DIR  --only-tenant=N  --only-ym=YYYY-MM  --skip-recompute  --skip-inputs
 *   php ss_t1_parity.php --diff EXPECTED.csv ACTUAL.csv     # offline row-level diff of two recompute CSVs (no database, no vendor)
 *   php ss_t1_parity.php --check-frozen [--frozen-dir=DIR]  # offline: only check 1 (use it on a COPY of the frozen folder to prove the checker catches a flipped byte)
 * Exit code: 0 all hard checks pass, 1 a check failed, 2 a guard or setup problem.
 */

date_default_timezone_set('UTC'); // exactly as the baseline run (B-recompute-method.md)
@set_time_limit(0);
ini_set('memory_limit', '1G');

const SS_FIRST_OPEN_MONTH = '2026-12';        // the baseline excluded Dec 2026 on (the screen uses now() for the current month)
const SS_FIRST_OPEN_DAY = '2026-12-01';
const SS_PAYROLL_BLOB = 'db9e73bccd456e3fff128a4c7eed5be22909d021'; // PayrollController.php at HEAD a79f05cf0 (B-baseline-manifest.md)

$SS_ROOT = getenv('HP_ERP_ROOT') ?: dirname(__DIR__, 5);

// ------------------------------------------------------------------------------------------------------------------------------------------------------------
// small helpers
// ------------------------------------------------------------------------------------------------------------------------------------------------------------
function ss_say(string $line = ''): void { echo $line, "\n"; }
function ss_tag(bool $ok, string $what): bool { ss_say(($ok ? '[PASS] ' : '[FAIL] ') . $what); return $ok; }
function ss_info(string $what): void { ss_say('[INFO] ' . $what); }

function ss_env(string $root): array
{
    $out = [];
    $lines = @file($root . '/.env', FILE_IGNORE_NEW_LINES);
    if ($lines === false) { fwrite(STDERR, "cannot read .env under $root\n"); exit(2); }
    foreach ($lines as $l) {
        $l = trim($l);
        if ($l === '' || $l[0] === '#' || strpos($l, '=') === false) continue;
        [$k, $v] = explode('=', $l, 2);
        $v = trim($v);
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) $v = substr($v, 1, -1);
        $out[trim($k)] = $v;
    }
    return $out;
}

function ss_cfg(string $root, string $host): array
{
    $e = ss_env($root);
    if ($host === 'dev') return ['h' => $e['DB_HOST'] ?? '', 'p' => $e['DB_PORT'] ?? '3306', 'd' => $e['DB_DATABASE'] ?? '', 'u' => $e['DB_USERNAME'] ?? '', 'w' => $e['DB_PASSWORD'] ?? ''];
    if ($host === 'db3') return ['h' => $e['DB3_HOST'] ?? '', 'p' => $e['DB3_PORT'] ?? '3306', 'd' => $e['DB3_DATABASE'] ?? '', 'u' => $e['DB3_USERNAME'] ?? '', 'w' => $e['DB3_PASSWORD'] ?? ''];
    fwrite(STDERR, "unknown host $host\n"); exit(2);
}

/** CSV text exactly as PHP's fputcsv writes it (the baseline files were written that way: LF line ends, fields quoted only when needed). */
function ss_csv_text(array $header, array $rows): string
{
    $fh = fopen('php://memory', 'w+');
    if ($header !== []) fputcsv($fh, $header, ',', '"', '\\');
    foreach ($rows as $r) fputcsv($fh, array_values($r), ',', '"', '\\');
    rewind($fh);
    $t = stream_get_contents($fh);
    fclose($fh);
    return $t;
}

/** @return array{header:string[],rows:list<array<string,string>>} */
function ss_csv_load(string $path): array
{
    $fh = fopen($path, 'r');
    if (!$fh) return ['header' => [], 'rows' => []];
    $header = fgetcsv($fh, 0, ',', '"', '\\') ?: [];
    $rows = [];
    while (($r = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
        if ($r === [null]) continue;
        $assoc = [];
        foreach ($header as $i => $h) $assoc[$h] = (string) ($r[$i] ?? '');
        $rows[] = $assoc;
    }
    fclose($fh);
    return ['header' => $header, 'rows' => $rows];
}

function ss_manifest(string $path): array
{
    $txt = (string) @file_get_contents($path);
    $sha = [];
    if (preg_match_all('/\|\s*`(B-[A-Za-z0-9_.-]+\.csv)`\s*\|\s*(\d+)\s*\|\s*`([0-9a-f]{64})`/', $txt, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) $sha[$x[1]] = ['rows' => (int) $x[2], 'sha256' => $x[3]];
    }
    $blob = preg_match('/`PayrollController\.php`\s+git blob\s+`([0-9a-f]{40})`/', $txt, $b) ? $b[1] : (preg_match('/git blob `([0-9a-f]{40})`/', $txt, $b2) ? $b2[1] : null);
    return ['files' => $sha, 'blob' => $blob];
}

function ss_git_blob(string $path): ?string
{
    $c = @file_get_contents($path);
    return $c === false ? null : sha1('blob ' . strlen($c) . "\0" . $c);
}

// ------------------------------------------------------------------------------------------------------------------------------------------------------------
// offline diff of two recompute CSVs (also used after the live recompute)
// ------------------------------------------------------------------------------------------------------------------------------------------------------------
/**
 * Row-level comparison of a recompute CSV with the frozen one. A baseline row is identified by host|tenant|ym|user_id.
 *  - changed          a baseline row whose cells differ                         -> HARD (a pay or classification difference)
 *  - missing_hard     a baseline row with activity that is gone                  -> HARD
 *  - missing_idle     an idle control row (user with no activity, 0 days) gone   -> informational (user disabled/removed after the freeze)
 *  - extra_new_tenant a row of a tenant that is not in the baseline              -> informational (new data after the freeze)
 *  - extra_idle       an idle control row of a baseline tenant (a new user)      -> informational
 *  - extra_other      any other extra row of a baseline tenant                   -> HARD
 * `preserved` = no HARD class. `identical` = the two files are byte-identical.
 * @return array<string,mixed>
 */
function ss_diff_recompute(string $expected, string $actual, int $show = 20): array
{
    $e = ss_csv_load($expected);
    $a = ss_csv_load($actual);
    $key = fn(array $r) => $r['host'] . '|' . $r['tenant'] . '|' . $r['ym'] . '|' . $r['user_id'];
    $em = []; foreach ($e['rows'] as $r) $em[$key($r)] = $r;
    $am = []; foreach ($a['rows'] as $r) $am[$key($r)] = $r;
    $tenants = []; foreach ($e['rows'] as $r) $tenants[$r['tenant']] = true;
    $idle = fn(array $r) => ($r['is_control'] ?? '') === '1' && (float) ($r['total_days_screen'] ?? 1) == 0.0 && ($r['att_rows'] ?? '') === '0' && ($r['leave_rows'] ?? '') === '0' && ($r['stored_rows'] ?? '') === '0';
    $cls = ['changed' => 0, 'missing_hard' => 0, 'missing_idle' => 0, 'extra_new_tenant' => 0, 'extra_idle' => 0, 'extra_other' => 0];
    $cells = 0; $lines = [];
    foreach ($em as $k => $r) {
        if (!isset($am[$k])) {
            if ($idle($r)) $cls['missing_idle']++; else { $cls['missing_hard']++; if (count($lines) < $show) $lines[] = "  MISSING in actual: $k"; }
            continue;
        }
        $d = [];
        foreach ($e['header'] as $col) {
            if (($r[$col] ?? '') !== ($am[$k][$col] ?? '')) { $d[] = $col . ' ' . ($r[$col] ?? '') . ' -> ' . ($am[$k][$col] ?? ''); $cells++; }
        }
        if ($d) { $cls['changed']++; if (count($lines) < $show) $lines[] = "  CHANGED $k: " . implode('; ', $d); }
    }
    foreach ($am as $k => $r) {
        if (isset($em[$k])) continue;
        if (!isset($tenants[$r['tenant']])) $cls['extra_new_tenant']++;
        elseif ($idle($r)) $cls['extra_idle']++;
        else { $cls['extra_other']++; if (count($lines) < $show) $lines[] = "  EXTRA in actual (not idle, baseline tenant): $k"; }
    }
    $headerSame = $e['header'] === $a['header'];
    $identical = $headerSame && array_sum($cls) === 0 && @sha1_file($expected) === @sha1_file($actual);
    $preserved = $headerSame && $cls['changed'] === 0 && $cls['missing_hard'] === 0 && $cls['extra_other'] === 0;
    ss_say(sprintf('  rows expected %d, actual %d; header %s; changed rows %d (cells %d); missing %d hard + %d idle; extra %d other + %d idle-new-user + %d new-tenant',
        count($e['rows']), count($a['rows']), $headerSame ? 'same' : 'DIFFERENT', $cls['changed'], $cells, $cls['missing_hard'], $cls['missing_idle'], $cls['extra_other'], $cls['extra_idle'], $cls['extra_new_tenant']));
    foreach ($lines as $l) ss_say($l);
    return $cls + ['identical' => $identical, 'preserved' => $preserved, 'cells' => $cells, 'rows_expected' => count($e['rows']), 'rows_actual' => count($a['rows'])];
}

// ------------------------------------------------------------------------------------------------------------------------------------------------------------
// option parsing
// ------------------------------------------------------------------------------------------------------------------------------------------------------------
$argv0 = $argv ?? [];
array_shift($argv0);
$opt = ['out-dir' => __DIR__ . '/run', 'frozen-dir' => dirname(__DIR__) . '/stage0'];
$flags = []; $pos = [];
foreach ($argv0 as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) $opt[$m[1]] = $m[2];
    elseif (str_starts_with($a, '--')) $flags[substr($a, 2)] = true;
    else $pos[] = $a;
}

if (isset($flags['diff'])) {
    if (count($pos) < 2) { fwrite(STDERR, "usage: --diff EXPECTED.csv ACTUAL.csv\n"); exit(2); }
    $r = ss_diff_recompute($pos[0], $pos[1]);
    ss_tag($r['preserved'], 'every baseline row reproduced exactly: ' . ($r['preserved'] ? 'yes' : 'NO'));
    ss_info('byte-identical files: ' . ($r['identical'] ? 'yes' : 'no'));
    exit($r['preserved'] ? 0 : 1);
}

// ------------------------------------------------------------------------------------------------------------------------------------------------------------
// check 1: frozen files vs manifest (offline)
// ------------------------------------------------------------------------------------------------------------------------------------------------------------
function ss_check_frozen(string $frozenDir, array $manifest): bool
{
    ss_say('== 1. frozen baseline files vs B-baseline-manifest.md (sha256 of every B-*.csv file)');
    $ok = true; $n = 0;
    if (!$manifest['files']) { ss_tag(false, 'manifest has no checksum rows (cannot parse B-baseline-manifest.md)'); return false; }
    foreach ($manifest['files'] as $file => $m) {
        $p = $frozenDir . '/' . $file;
        $actual = is_file($p) ? hash_file('sha256', $p) : null;
        $good = $actual === $m['sha256'];
        $ok = $ok && $good; $n++;
        if (!$good) ss_tag(false, "$file: manifest {$m['sha256']} actual " . ($actual ?? 'FILE MISSING'));
    }
    ss_tag($ok, "$n frozen files checked against the manifest" . ($ok ? ': all sha256 values match' : ''));
    return $ok;
}

$manifest = ss_manifest($opt['frozen-dir'] . '/B-baseline-manifest.md');
if (isset($flags['check-frozen'])) {
    $ok = ss_check_frozen($opt['frozen-dir'], $manifest);
    exit($ok ? 0 : 1);
}

$hosts = $pos === [] ? [] : ($pos[0] === 'both' ? ['dev', 'db3'] : [$pos[0]]);
foreach ($hosts as $h) if (!in_array($h, ['dev', 'db3'], true)) { fwrite(STDERR, "host must be dev, db3 or both\n"); exit(2); }
if (!$hosts) { fwrite(STDERR, "usage: php ss_t1_parity.php <dev|db3|both> [--skip-recompute] [--skip-inputs] [--only-tenant=N] [--only-ym=YYYY-MM] [--out-dir=DIR]\n"); exit(2); }

require $SS_ROOT . '/vendor/autoload.php';

use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

/** A MySQL connection that cannot write: it refuses, in PHP, everything that is not a plain read. */
class SsReadOnlyMySqlConnection extends MySqlConnection
{
    /** @var array<string,int> */
    public array $verbs = [];
    public int $refused = 0;

    private function ssGuard(string $sql): void
    {
        $verb = strtoupper((string) strtok(ltrim($sql), " \t\r\n("));
        $bad = !in_array($verb, ['SELECT', 'SHOW', 'EXPLAIN'], true)
            || preg_match('/\b(INTO\s+(OUTFILE|DUMPFILE)|FOR\s+UPDATE|LOCK\s+IN\s+SHARE\s+MODE)\b/i', $sql);
        if ($bad) { $this->refused++; throw new RuntimeException('T1 harness refused a non-read statement: ' . substr(preg_replace('/\s+/', ' ', $sql), 0, 60)); }
        // Only statements that PASSED the guard are tallied: this is what the server is sent (refused ones never leave PHP).
        $this->verbs[$verb] = ($this->verbs[$verb] ?? 0) + 1;
    }
    public function select($query, $bindings = [], $useReadPdo = true) { $this->ssGuard($query); return parent::select($query, $bindings, $useReadPdo); }
    public function cursor($query, $bindings = [], $useReadPdo = true) { $this->ssGuard($query); return parent::cursor($query, $bindings, $useReadPdo); }
    public function selectResultSets($query, $bindings = [], $useReadPdo = true) { $this->ssGuard($query); return parent::selectResultSets($query, $bindings, $useReadPdo); }
    public function statement($query, $bindings = []) { $this->ssGuard($query); return parent::statement($query, $bindings); }
    public function affectingStatement($query, $bindings = []) { $this->refused++; throw new RuntimeException('T1 harness refused an affecting statement'); }
    public function unprepared($query) { $this->refused++; throw new RuntimeException('T1 harness refused an unprepared statement'); }
}

Connection::resolverFor('mysql', fn($pdo, $database, $prefix, $config) => new SsReadOnlyMySqlConnection($pdo, $database, $prefix, $config));

function ss_connect(string $root, string $host): array
{
    $c = ss_cfg($root, $host);
    $container = new Container();
    $capsule = new Capsule($container);
    $capsule->addConnection([
        'driver' => 'mysql', 'host' => $c['h'], 'port' => $c['p'], 'database' => $c['d'], 'username' => $c['u'], 'password' => $c['w'],
        'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => false,
        'options' => [PDO::ATTR_EMULATE_PREPARES => true, PDO::ATTR_TIMEOUT => 60, PDO::MYSQL_ATTR_INIT_COMMAND => 'SET SESSION TRANSACTION READ ONLY'],
    ]);
    $capsule->setEventDispatcher(new Dispatcher($container));
    $capsule->setAsGlobal();
    $container->instance('db', $capsule->getDatabaseManager());
    Facade::setFacadeApplication($container);
    // The DB facade caches the manager it resolved first. Without this line the second host of a `both` run would read through the FIRST host's connection
    // (found in the first attempt: db3's payroll recompute silently read dev's rows and showed 14 false diffs).
    Facade::clearResolvedInstances();
    return [$capsule, $capsule->getConnection()];
}

function ss_guard_selftest(SsReadOnlyMySqlConnection $conn): bool
{
    $ok = true;
    foreach (["DELETE FROM tbluser WHERE 1=0", "CREATE TABLE ss_probe_never (id int)", "UPDATE tbluser SET status=status WHERE 1=0", "SELECT id FROM tbluser FOR UPDATE", "INSERT INTO general_data (id) VALUES (1)"] as $sql) {
        try { $conn->select($sql); $ok = false; ss_say("  guard did NOT refuse: $sql"); }
        catch (RuntimeException $e) { /* refused before the network: this is the expected outcome */ }
    }
    foreach (['unprepared' => fn() => $conn->unprepared('DROP TABLE x'), 'affecting' => fn() => $conn->affectingStatement('DELETE FROM x'), 'delete' => fn() => $conn->delete('DELETE FROM x'), 'update' => fn() => $conn->update('UPDATE x SET a=1'), 'insert' => fn() => $conn->insert('INSERT INTO x VALUES (1)')] as $name => $call) {
        try { $call(); $ok = false; ss_say("  guard did NOT refuse $name"); } catch (RuntimeException $e) {}
    }
    return $ok;
}

// ------------------------------------------------------------------------------------------------------------------------------------------------------------
// check 3: live inputs vs frozen inputs
// ------------------------------------------------------------------------------------------------------------------------------------------------------------
function ss_input_specs(): array
{
    // SQL and column lists are the manifest's, verbatim (B-baseline-manifest.md "SQL used").
    return [
        'attendance' => ['SELECT id, sub_institute_id, user_id, day, punchin_time, punchout_time, status, deleted_at FROM hrms_attendances ORDER BY sub_institute_id, user_id, day, id',
            ['id', 'sub_institute_id', 'user_id', 'day', 'punchin_time', 'punchout_time', 'status', 'deleted_at']],
        'leaves' => ['SELECT id, sub_institute_id, user_id, department_id, leave_type_id, day_type, slot, from_date, to_date, chargeable_days, status, deleted_at FROM hrms_emp_leaves ORDER BY id',
            ['id', 'sub_institute_id', 'user_id', 'department_id', 'leave_type_id', 'day_type', 'slot', 'from_date', 'to_date', 'chargeable_days', 'status', 'deleted_at']],
        'holidays' => ['SELECT id, sub_institute_id, day_type, department, from_date, to_date, deleted_at FROM hrms_holidays ORDER BY sub_institute_id, from_date, id',
            ['id', 'sub_institute_id', 'day_type', 'department', 'from_date', 'to_date', 'deleted_at']],
        'roster' => ['SELECT id, sub_institute_id, status, department_id, shift_id, saturday, monday_in_date, monday_out_date, tuesday_in_date, tuesday_out_date, wednesday_in_date, wednesday_out_date, thursday_in_date, thursday_out_date, friday_in_date, friday_out_date, saturday_in_date, saturday_out_date, sunday_in_date, sunday_out_date FROM tbluser WHERE sub_institute_id IN (SELECT DISTINCT sub_institute_id FROM hrms_attendances UNION SELECT DISTINCT sub_institute_id FROM employee_monthly_salary_data UNION SELECT DISTINCT sub_institute_id FROM hrms_emp_leaves) ORDER BY sub_institute_id, id',
            ['id', 'sub_institute_id', 'status', 'department_id', 'shift_id', 'saturday', 'monday_in_date', 'monday_out_date', 'tuesday_in_date', 'tuesday_out_date', 'wednesday_in_date', 'wednesday_out_date', 'thursday_in_date', 'thursday_out_date', 'friday_in_date', 'friday_out_date', 'saturday_in_date', 'saturday_out_date', 'sunday_in_date', 'sunday_out_date']],
        'weekdays' => ['SELECT id, sub_institute_id, day, day_type, deleted_at FROM hrms_weekdays ORDER BY sub_institute_id, id',
            ['id', 'sub_institute_id', 'day', 'day_type', 'deleted_at']],
        'settings' => ["SELECT 'general_data' src, sub_institute_id, fieldname k, fieldvalue v FROM general_data UNION ALL SELECT 'tenant_setting', sub_institute_id, setting_key, setting_value FROM tenant_setting WHERE setting_key LIKE 'payroll%' OR setting_key LIKE '%leave_count%' OR setting_key LIKE 'attendance%' OR setting_key LIKE 'hrit%' OR setting_key LIKE '%shift%' OR setting_key LIKE '%grace%'",
            ['src', 'sub_institute_id', 'k', 'v']],
    ];
}

/** Rows as lists of strings the way the baseline export wrote them (NULL = empty field). */
function ss_rows_as_strings(array $objs, array $cols): array
{
    $out = [];
    foreach ($objs as $o) {
        $row = [];
        foreach ($cols as $c) { $v = $o->$c ?? null; $row[$c] = $v === null ? '' : (string) $v; }
        $out[] = $row;
    }
    return $out;
}

function ss_check_inputs(SsReadOnlyMySqlConnection $conn, string $host, string $frozenDir, array $manifest): bool
{
    ss_say("== 3. live inputs on $host vs the frozen input files (read-only SELECTs)");
    $hard = true;
    $frozenTenants = [];
    foreach (ss_csv_load($frozenDir . "/B-inputs-roster-$host.csv")['rows'] as $r) $frozenTenants[$r['sub_institute_id']] = true;
    ss_info('baseline tenants on ' . $host . ': ' . implode(',', array_keys($frozenTenants)) . ' (rows of any other tenant are new data: informational)');
    foreach (ss_input_specs() as $name => [$sql, $cols]) {
        $file = "B-inputs-$name-$host.csv";
        $live = ss_rows_as_strings($conn->select($sql), $cols);
        $text = $live === [] ? ss_csv_text([], [['(no rows)']]) : ss_csv_text($cols, $live);
        $liveSha = hash('sha256', $text);
        $want = $manifest['files'][$file] ?? null;
        $exact = $want !== null && $want['sha256'] === $liveSha;
        $frozen = ss_csv_load($frozenDir . '/' . $file);
        $fRows = $live === [] && $frozen['header'] === ['(no rows)'] ? [] : $frozen['rows'];
        $fById = []; foreach ($fRows as $r) if (isset($r['id'])) $fById[$r['id']] = $r;
        $lById = []; foreach ($live as $r) if (isset($r['id'])) $lById[$r['id']] = $r;

        // row-level classification (settings has no id: exact sha only)
        $changed = []; $removed = []; $addedHard = []; $addedInfo = [];
        if ($name !== 'settings') {
            foreach ($fById as $id => $fr) {
                if (!isset($lById[$id])) { $removed[] = $id; continue; }
                $d = []; foreach ($cols as $c) if (($fr[$c] ?? '') !== ($lById[$id][$c] ?? '')) $d[] = $c;
                if ($d) $changed[$id] = $d;
            }
            foreach ($lById as $id => $lr) {
                if (isset($fById[$id])) continue;
                $inWindow = isset($frozenTenants[$lr['sub_institute_id'] ?? '']) && match ($name) {
                    'attendance' => ($lr['day'] ?? '') < SS_FIRST_OPEN_DAY,
                    'leaves' => ($lr['from_date'] ?? '') < SS_FIRST_OPEN_DAY,
                    'holidays' => ($lr['from_date'] ?? '') < SS_FIRST_OPEN_DAY,
                    'weekdays' => true,
                    'roster' => false, // new users are informational: they only add idle (zero) control rows
                    default => true,
                };
                if ($inWindow) $addedHard[] = $id; else $addedInfo[] = $id;
            }
        }
        // For the roster only the three payroll-read columns are hard; every other column change is informational.
        $payrollCols = ['status', 'department_id', 'saturday_in_date'];
        $hardChanged = $changed; $infoChanged = [];
        if ($name === 'roster') {
            $hardChanged = [];
            foreach ($changed as $id => $d) {
                $h = array_values(array_intersect($d, $payrollCols));
                if ($h) $hardChanged[$id] = $h;
                $o = array_values(array_diff($d, $payrollCols));
                if ($o) $infoChanged[$id] = $o;
            }
        }
        $rowsOk = !$removed && !$hardChanged && !$addedHard;
        $line = sprintf('%s: live %d rows, frozen %d rows; exact sha256 %s; removed %d, changed %d%s, added in the frozen window of a baseline tenant %d, added after freeze (new tenant, open month, new user: informational) %d',
            $name, count($live), count($fRows), $exact ? 'MATCHES manifest' : 'differs from manifest', count($removed), count($hardChanged),
            $name === 'roster' ? sprintf(' (payroll-read columns status/department_id/saturday_in_date; %d other-column changes informational)', count($infoChanged)) : '',
            count($addedHard), count($addedInfo));
        // Window hash: baseline tenants, months before the open month; for the roster only the rows the baseline had and only the payroll-read columns.
        $winOk = true; $winLine = null;
        if ($name !== 'settings') {
            $inWin = function (array $r) use ($name, $frozenTenants, $fById): bool {
                if (!isset($frozenTenants[$r['sub_institute_id'] ?? ''])) return false;
                return match ($name) {
                    'attendance' => ($r['day'] ?? '') < SS_FIRST_OPEN_DAY,
                    'leaves', 'holidays' => ($r['from_date'] ?? '') < SS_FIRST_OPEN_DAY,
                    'roster' => isset($fById[$r['id'] ?? '']),
                    default => true,
                };
            };
            $proj = fn(array $r) => $name === 'roster' ? [$r['id'], $r['sub_institute_id'], $r['status'], $r['department_id'], $r['saturday_in_date']] : array_values($r);
            $win = fn(array $rows) => hash('sha256', json_encode(array_map($proj, array_values(array_filter($rows, $inWin)))));
            $wl = $win($live); $wf = $win($fRows);
            $winOk = $wl === $wf;
            $winLine = sprintf('    frozen-window sha256 (%s): live %s, frozen %s -> %s', $name === 'roster' ? 'id,tenant,status,department,saturday_in_date' : 'all columns', substr($wl, 0, 16), substr($wf, 0, 16), $winOk ? 'MATCH' : 'DIFFER');
        }
        // The exact sha is the strongest statement; when it differs, the row-level result AND the window hash decide (differences outside the frozen window are new data).
        $pass = ($exact || $rowsOk) && $winOk;
        ss_tag($pass, $line);
        if ($winLine !== null) ss_say($winLine);
        if (!$exact && $pass) ss_info("  $name: the exact sha256 differs only by rows outside the frozen window (new tenants, open month, new users) or by columns payroll does not read; no baseline row moved");
        foreach (array_slice($removed, 0, 10) as $id) ss_say("    removed id $id");
        foreach (array_slice(array_keys($hardChanged), 0, 15) as $id) ss_say("    changed id $id: " . implode(',', $hardChanged[$id]));
        foreach (array_slice($addedHard, 0, 10) as $id) ss_say("    added in window id $id");
        if ($addedInfo) {
            $per = [];
            foreach ($addedInfo as $id) { $t = $lById[$id]['sub_institute_id'] ?? '?'; $per[$t] = ($per[$t] ?? 0) + 1; }
            ksort($per);
            ss_say('    added after freeze, rows per tenant: ' . json_encode($per));
        }
        $hard = $hard && $pass;
    }
    return $hard;
}

// ------------------------------------------------------------------------------------------------------------------------------------------------------------
// check 4: the recompute (copy of B-recompute-method.md ss_b_recompute.php, run through the read-only connection)
// ------------------------------------------------------------------------------------------------------------------------------------------------------------
function ss_recompute(Capsule $capsule, SsReadOnlyMySqlConnection $db, string $host, string $out, ?string $onlyT, ?string $onlyYm): array
{
    $ctl = new \App\Http\Controllers\Payroll\PayrollController();
    $tm = [];
    $add = function ($t, $ym, $why) use (&$tm) { $tm["$t|$ym"][$why] = 1; };
    foreach ($db->select("SELECT DISTINCT sub_institute_id t, DATE_FORMAT(day,'%Y-%m') ym FROM hrms_attendances") as $r) $add($r->t, $r->ym, 'attendance');
    $mnum = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'july' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
    foreach ($db->select("SELECT DISTINCT sub_institute_id t, month m, year y FROM employee_monthly_salary_data") as $r) $add($r->t, sprintf('%04d-%02d', $r->y, $mnum[strtolower($r->m)]), 'stored');
    foreach ($db->select("SELECT sub_institute_id t, from_date f, to_date e FROM hrms_emp_leaves WHERE status IS NOT NULL AND status<>'cancelled'") as $r) {
        $d = Carbon::parse($r->f)->startOfMonth(); $e = Carbon::parse($r->e)->startOfMonth();
        for (; $d->lte($e); $d->addMonth()) $add($r->t, $d->format('Y-m'), 'leave');
    }
    ksort($tm);
    $excluded = [];
    $fh = fopen($out, 'w');
    fputcsv($fh, ['host', 'tenant', 'ym', 'user_id', 'active', 'dept_id', 'att_rows', 'att_days', 'leave_rows', 'stored_rows', 'is_control',
        'att_plus', 'holidays_plus', 'weekoff_plus', 'tot_leave_plus', 'sandwich_minus', 'lwp_minus', 'sat_late_minus', 'sat_late_count', 'sat_cutoff', 'total_days_screen', 'total_days_pdf', 'stored_total_day', 'stored_vs_screen_diff', 'screen_vs_pdf_diff']);
    $n = 0;
    foreach ($tm as $key => $why) {
        [$t, $ym] = explode('|', $key);
        if ($onlyT !== null && (string) $t !== (string) $onlyT) continue;
        if ($onlyYm !== null && $ym !== $onlyYm) continue;
        if ($ym >= SS_FIRST_OPEN_MONTH) { $excluded[] = "$t $ym (" . implode('+', array_keys($why)) . ")"; continue; }
        $from = Carbon::parse($ym . '-01')->startOfMonth(); $to = $from->copy()->endOfMonth();
        $f = $from->format('Y-m-d'); $e = $to->format('Y-m-d');
        $mn = $from->format('M');
        $att = []; foreach ($db->select("SELECT user_id u, COUNT(*) n, COUNT(DISTINCT day) dd FROM hrms_attendances WHERE sub_institute_id=? AND day BETWEEN ? AND ? GROUP BY user_id", [$t, $f, $e]) as $r) $att[(int) $r->u] = [(int) $r->n, (int) $r->dd];
        $lv = []; foreach ($db->select("SELECT user_id u, COUNT(*) n FROM hrms_emp_leaves WHERE sub_institute_id=? AND status IS NOT NULL AND status<>'cancelled' AND from_date<=? AND to_date>=? GROUP BY user_id", [$t, $e, $f]) as $r) $lv[(int) $r->u] = (int) $r->n;
        $st = []; foreach ($db->select("SELECT employee_id u, COUNT(*) n, MAX(total_day) td FROM employee_monthly_salary_data WHERE sub_institute_id=? AND year=? AND LOWER(month) IN (?,?) GROUP BY employee_id", [$t, (int) $from->format('Y'), strtolower($mn), strtolower($from->format('F'))]) as $r) $st[(int) $r->u] = [(int) $r->n, (float) $r->td];
        $users = []; foreach ($db->select("SELECT id, status, department_id FROM tbluser WHERE sub_institute_id=?", [$t]) as $r) $users[(int) $r->id] = ['a' => (int) $r->status, 'd' => $r->department_id];
        $ids = array_unique(array_merge(array_keys($att), array_keys($lv), array_keys($st)));
        $ctrl = [];
        $zeros = array_values(array_filter(array_keys($users), fn($i) => $users[$i]['a'] === 1 && !in_array($i, $ids, true)));
        sort($zeros); foreach ($zeros as $z) { $ctrl[$z] = 1; }
        $all = array_merge($ids, array_keys($ctrl)); sort($all);
        $cut = $db->table('general_data')->where('sub_institute_id', $t)->where('fieldname', 'sat_late_day')->value('fieldvalue');
        foreach ($all as $uid) {
            if (!isset($users[$uid])) continue;
            $dept = $users[$uid]['d'];
            $sf = Carbon::createFromDate((int) $from->format('Y'), (int) $from->format('n'), 1); $se = $sf->copy()->endOfMonth();
            $r1 = $ctl->getTotalDays(new Request(['type' => 'API', 'sub_institute_id' => $t, 'syear' => null, 'from_date' => $sf, 'to_date' => $se, 'department_id' => $dept, 'emp_id' => $uid]), (int) $t);
            $r2 = $ctl->getTotalDays(new Request(['type' => 'API', 'sub_institute_id' => $t, 'syear' => null, 'from_date' => $f, 'to_date' => $e, 'department_id' => $dept, 'emp_id' => $uid]), (int) $t);
            $j = json_decode($r1['json'], true);
            $cnt = $ctl->getSaturdayLateCount($f, $e, $uid);
            $sd = isset($st[$uid]) ? $st[$uid][1] : '';
            fputcsv($fh, [$host, $t, $ym, $uid, $users[$uid]['a'], $dept, $att[$uid][0] ?? 0, $att[$uid][1] ?? 0, $lv[$uid] ?? 0, $st[$uid][0] ?? 0, isset($ctrl[$uid]) ? 1 : 0,
                $j['att_+'], $j['holidays_+'], $j['weekoff_+'], $j['tot_leave_+'], $j['sandwich_-'], $j['lwp_-'], $j['sat_late-'], $cnt, $cut ?? '',
                $r1['totalDays'], $r2['totalDays'], $sd, ($sd === '' ? '' : round($r1['totalDays'] - $sd, 2)), round($r1['totalDays'] - $r2['totalDays'], 2)]);
            $n++;
        }
    }
    fclose($fh);
    return ['rows' => $n, 'excluded' => $excluded];
}

// ------------------------------------------------------------------------------------------------------------------------------------------------------------
// main
// ------------------------------------------------------------------------------------------------------------------------------------------------------------
@mkdir($opt['out-dir'], 0777, true);
ss_say('ss_t1_parity.php  T1 pay parity, READ-ONLY. started ' . gmdate('Y-m-d H:i:s') . ' UTC; PHP ' . PHP_VERSION);
ss_say('frozen dir: ' . realpath($opt['frozen-dir']));
$allOk = true;

$allOk = ss_check_frozen($opt['frozen-dir'], $manifest) && $allOk;

ss_say('== 2. payroll code vs the baseline blob');
$payrollPath = $SS_ROOT . '/app/Http/Controllers/Payroll/PayrollController.php';
$blob = ss_git_blob($payrollPath);
$want = $manifest['blob'] ?? SS_PAYROLL_BLOB;
$allOk = ss_tag($blob === $want, "PayrollController.php git blob $blob vs baseline $want") && $allOk;
foreach (['app/Services/Payroll/LeaveCountingPolicy.php', 'app/Services/Leave/LeaveDayCounter.php', 'app/Helpers/helpers.php'] as $rel) {
    ss_info("$rel blob " . (ss_git_blob($SS_ROOT . '/' . $rel) ?? 'missing') . ' (not in the manifest; recorded for the report)');
}

foreach ($hosts as $host) {
    ss_say('');
    ss_say("######## HOST $host ########");
    [$capsule, $conn] = ss_connect($SS_ROOT, $host);
    /** @var SsReadOnlyMySqlConnection $conn */
    $guardSelf = ss_guard_selftest($conn);
    $allOk = ss_tag($guardSelf, 'wrapper refuses DELETE/CREATE/UPDATE/INSERT/FOR UPDATE/unprepared/affecting before any network traffic') && $allOk;
    if (!$guardSelf) exit(2);
    $ro = (int) $conn->select('select @@session.tx_read_only as ro')[0]->ro;
    if ($ro !== 1) { ss_tag(false, 'session is NOT read-only (tx_read_only=' . $ro . '): abort'); exit(2); }
    ss_tag(true, "session READ ONLY on $host (@@session.tx_read_only=1)");
    // The payroll code reads through the DB facade, the harness through $conn: they must be the same connection, or the recompute reads another host.
    $sameConn = \Illuminate\Support\Facades\DB::connection() === $conn;
    $allOk = ss_tag($sameConn, "the DB facade used by PayrollController is the $host connection under test (same object)") && $allOk;
    if (!$sameConn) exit(2);

    if (!isset($flags['skip-inputs'])) $allOk = ss_check_inputs($conn, $host, $opt['frozen-dir'], $manifest) && $allOk;

    if (!isset($flags['skip-recompute'])) {
        ss_say("== 4. recompute with the existing PayrollController on $host, compared with B-recompute-$host.csv");
        $out = $opt['out-dir'] . "/T1-recompute-$host.csv";
        $t0 = microtime(true);
        $res = ss_recompute($capsule, $conn, $host, $out, $opt['only-tenant'] ?? null, $opt['only-ym'] ?? null);
        ss_say(sprintf('  recomputed %d user-months in %.0f s; excluded open/future tenant-months: %s', $res['rows'], microtime(true) - $t0, $res['excluded'] ? implode('; ', $res['excluded']) : 'none'));
        $want = $opt['frozen-dir'] . "/B-recompute-$host.csv";
        $sha = hash_file('sha256', $out); $wsha = hash_file('sha256', $want);
        ss_say("  actual sha256   $sha\n  baseline sha256 $wsha");
        $partial = isset($opt['only-tenant']) || isset($opt['only-ym']);
        if ($partial) {
            ss_info('partial run (--only-*): not a verdict (most baseline rows are absent by design); rows compared below');
            ss_diff_recompute($want, $out);
        } else {
            $d = ss_diff_recompute($want, $out);
            if ($d['identical'] && $sha === $wsha) {
                ss_tag(true, "recompute BYTE-IDENTICAL to B-recompute-$host.csv (sha256 equal, {$d['rows_actual']} rows, 0 diffs)");
            } else {
                $allOk = ss_tag($d['preserved'], "every one of the {$d['rows_expected']} baseline rows of B-recompute-$host.csv reproduced exactly (changed {$d['changed']}, missing {$d['missing_hard']}, unexplained extra {$d['extra_other']})") && $allOk;
                ss_info("strict byte-identity does NOT hold: the file differs by new data only (idle-user rows gone {$d['missing_idle']}, idle rows of users added after the freeze {$d['extra_idle']}, rows of tenants not in the baseline {$d['extra_new_tenant']}); investigate if any of these is unexpected");
            }
        }
        $verbs = $conn->verbs; ksort($verbs);
        ss_say('  statements the server was sent, by verb: ' . json_encode($verbs) . '; refused by the wrapper: ' . $conn->refused);
        $bad = array_diff(array_keys($verbs), ['SELECT']);
        $allOk = ss_tag(!$bad, $bad ? 'NON-READ VERBS SEEN: ' . implode(',', $bad) : 'only SELECT statements were issued') && $allOk;
    }
    $ro2 = (int) $conn->select('select @@session.tx_read_only as ro')[0]->ro;
    $allOk = ss_tag($ro2 === 1, "session still READ ONLY at the end (tx_read_only=$ro2)") && $allOk;
}

ss_say('');
ss_say($allOk ? 'T1 RESULT: PASS (every hard check passed)' : 'T1 RESULT: FAIL (see [FAIL] lines above)');
ss_say('finished ' . gmdate('Y-m-d H:i:s') . ' UTC');
exit($allOk ? 0 : 1);
