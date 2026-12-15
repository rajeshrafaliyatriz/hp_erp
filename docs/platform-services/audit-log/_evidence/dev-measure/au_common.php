<?php
// SELECT/SHOW only
/**
 * Audit Log, track P1-A. Shared helpers for au_schema_truth.php, au_data_truth.php and au_endpoint_baseline.php.
 *
 * Nothing in this folder writes to the database. Every statement goes through au_q(), which refuses anything that does
 * not start with SELECT, SHOW or EXPLAIN. The only connection used is the app's own default `mysql` connection (dev);
 * au_conn() aborts if that connection points at the live (db3) host. No host, user, password or .env value is printed.
 */

use Illuminate\Support\Facades\DB;

const AU_NAME_RE = '/audit|activity|event|history|log|trail|feed|journey|ledger/i';
const AU_EXCLUDE_RE = '/^(jobs|failed_jobs|sessions|migrations|personal_access_tokens|cache.*|password_reset.*)$/i';
/** Named by the brief in addition to the pattern. */
const AU_EXTRA = ['g2g_event', 'g2g_event_delivery', 'g2g_audit_log', 'g2g_platform_task_runs', 'task_status_history', 'group_switch_audit'];
const AU_LIVE_HOST = '128.199.17.97';

function au_root(): string
{
    // from Docs/platform-services/audit-log/_evidence/dev-measure the repo root is five levels up
    return str_replace('\\', '/', realpath(__DIR__ . '/../../../../..'));
}

function au_boot(): void
{
    $root = au_root();
    require_once $root . '/vendor/autoload.php';
    $app = require_once $root . '/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
}

/** Date stamp used in output file names: today, or the first CLI argument (YYYYMMDD). */
function au_stamp(): string
{
    global $argv;
    $a = $argv[1] ?? '';

    return preg_match('/^\d{8}$/', (string) $a) ? $a : date('Ymd');
}

function au_conn()
{
    static $checked = false;
    $conn = DB::connection('mysql');
    if (!$checked) {
        $host = (string) (config('database.connections.mysql.host') ?? '');
        $live = (string) (config('database.connections.live.host') ?? '');
        $resolved = $host !== '' ? gethostbyname($host) : '';
        if ($host === AU_LIVE_HOST || $resolved === AU_LIVE_HOST || ($live !== '' && ($host === $live || $resolved === $live))) {
            fwrite(STDERR, "REFUSING: the default `mysql` connection points at the live (db3) host. Nothing was run.\n");
            exit(9);
        }
        $checked = true;
    }

    return $conn;
}

/** The only door to the database. SELECT, SHOW and EXPLAIN, one statement, no INTO OUTFILE, no locking reads. */
function au_q(string $sql, array $bindings = []): array
{
    $t = ltrim($sql);
    if (!preg_match('/^(SELECT|SHOW|EXPLAIN)\b/i', $t)) {
        throw new RuntimeException('SELECT/SHOW/EXPLAIN only. Refused: ' . substr($t, 0, 60));
    }
    if (preg_match('/;\s*\S/', $t) || preg_match('/\bINTO\s+(OUTFILE|DUMPFILE)\b/i', $t) || preg_match('/\bFOR\s+UPDATE\b|\bLOCK\s+IN\s+SHARE\s+MODE\b/i', $t)) {
        throw new RuntimeException('Refused (stacked statement, INTO OUTFILE or locking read): ' . substr($t, 0, 60));
    }

    return au_conn()->select($sql, $bindings);
}

function au_ident(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

function au_out(string $file): string
{
    return str_replace('\\', '/', __DIR__) . '/' . $file;
}

function au_write(string $path, string $content): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    file_put_contents($path, str_replace("\r\n", "\n", $content));
    echo "wrote $path (" . strlen($content) . " bytes)\n";
}

function au_iso(): string
{
    return date('c');
}

function au_scratchpad(): string
{
    return 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/c7689b02-6bcc-4fb8-9952-8a1e780073e0/scratchpad';
}

/**
 * The tables in scope for the Audit Log evidence.
 *
 * "Named in database/migrations" is read two ways and both are used:
 *   strict : a Schema::create / Schema::table / Schema::rename call, or a raw CREATE TABLE, with a literal table name;
 *   loose  : any quoted identifier in a migration file that is also a table on dev (catches names held in variables).
 * The name filter is the brief's own regular expression. Only tables that exist on dev are kept.
 *
 * @return array{tables: list<string>, source: array<string,string>, views: list<string>, absent_on_dev: list<string>, dev_only_pattern: list<string>, dev_table_count: int, migration_files: int}
 */
function au_scope(): array
{
    $mig = au_root() . '/database/migrations';
    $strict = [];
    $quoted = [];
    $files = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($mig, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') {
            continue;
        }
        $files++;
        $src = (string) file_get_contents($f->getPathname());
        if (preg_match_all('/Schema::(?:connection\([^)]*\)->)?(create|table|rename)\(\s*[\'"]([A-Za-z0-9_]+)[\'"](?:\s*,\s*[\'"]([A-Za-z0-9_]+)[\'"])?/', $src, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $strict[$x[2]] = true;
                if ($x[1] === 'rename' && isset($x[3])) {
                    $strict[$x[3]] = true;
                }
            }
        }
        if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $src, $m2)) {
            foreach ($m2[1] as $n) {
                $strict[$n] = true;
            }
        }
        if (preg_match_all('/[\'"`]([A-Za-z][A-Za-z0-9_]{2,63})[\'"`]/', $src, $m3)) {
            foreach ($m3[1] as $n) {
                $quoted[$n] = true;
            }
        }
    }

    $dev = [];
    $views = [];
    foreach (au_q('SHOW FULL TABLES') as $r) {
        $a = array_values((array) $r);
        $dev[$a[0]] = true;
        if (isset($a[1]) && strtoupper((string) $a[1]) === 'VIEW') {
            $views[] = $a[0];
        }
    }

    $keep = function (string $n): bool {
        return preg_match(AU_NAME_RE, $n) === 1 && preg_match(AU_EXCLUDE_RE, $n) !== 1;
    };

    $source = [];
    foreach (array_keys($strict) as $n) {
        if ($keep($n)) {
            $source[$n] = 'migration-create';
        }
    }
    foreach (array_keys($quoted) as $n) {
        if (isset($dev[$n]) && $keep($n) && !isset($source[$n])) {
            $source[$n] = 'migration-literal';
        }
    }
    foreach (AU_EXTRA as $n) {
        $source[$n] = isset($source[$n]) ? $source[$n] . '+brief' : 'brief';
    }

    $tables = [];
    $absent = [];
    foreach ($source as $n => $why) {
        if (isset($dev[$n])) {
            $tables[] = $n;
        } else {
            $absent[] = $n;
        }
    }
    sort($tables);
    sort($absent);

    $devOnly = [];
    foreach (array_keys($dev) as $n) {
        if ($keep($n) && !isset($strict[$n]) && !isset($quoted[$n]) && !in_array($n, AU_EXTRA, true)) {
            $devOnly[] = $n;
        }
    }
    sort($devOnly);

    return [
        'tables' => $tables,
        'source' => $source,
        'views' => $views,
        'absent_on_dev' => $absent,
        'dev_only_pattern' => $devOnly,
        'dev_table_count' => count($dev),
        'migration_files' => $files,
    ];
}

/**
 * The column that says WHEN a row of a log table happened, chosen by name and type (a heuristic, so it is reported with the result).
 *
 * @param array<string,string> $types column name => column type (lower case, as SHOW COLUMNS prints it)
 */
function au_date_column(array $types): ?string
{
    $pref = ['occurred_at', 'changed_at', 'logged_at', 'received_at', 'started_at', 'entered_at', 'ran_at', 'last_seen_at', 'created_at', 'created_date', 'timestamp', 'completed_at', 'updated_at'];
    $isDate = fn (string $t) => (bool) preg_match('/^(datetime|timestamp|date)\b/i', $t);
    foreach ($pref as $p) {
        if (isset($types[$p]) && $isDate($types[$p])) {
            return $p;
        }
    }
    foreach ($types as $name => $type) {
        if ($isDate($type)) {
            return $name;
        }
    }

    return null;
}

/** Percentile by the nearest-rank method on an unsorted list of numbers. */
function au_pct(array $values, float $p): float
{
    sort($values);
    $n = count($values);
    if ($n === 0) {
        return NAN;
    }
    $rank = (int) ceil($p / 100 * $n);

    return (float) $values[max(0, min($n - 1, $rank - 1))];
}

function au_median(array $values): float
{
    sort($values);
    $n = count($values);
    if ($n === 0) {
        return NAN;
    }

    return $n % 2 ? (float) $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
}

/** Markdown table from a header row and rows. Cells are flattened to one line; pipes are escaped. */
function au_md_table(array $header, array $rows): string
{
    $esc = fn ($v) => str_replace(['|', "\n", "\r"], ['\\|', ' ', ''], (string) $v);
    $out = '| ' . implode(' | ', array_map($esc, $header)) . " |\n";
    $out .= '|' . str_repeat(' --- |', count($header)) . "\n";
    foreach ($rows as $r) {
        $out .= '| ' . implode(' | ', array_map($esc, $r)) . " |\n";
    }

    return $out;
}
