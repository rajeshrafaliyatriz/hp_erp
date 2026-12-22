<?php
/**
 * Shared helpers for the T2/T3 probe of the Shift / Attendance / Schedule merge (22 Dec 2026). DEV database only.
 * Sentinel organisations: 99904 (target) and 99905 (foreign admin). Nothing here sends mail: the script refuses to run unless
 * MAIL_MAILER=log and QUEUE_CONNECTION=sync, and refuses the deployed host / production.
 *
 * Run ONE script at a time (the API server on 8090 is single-threaded).
 */
const SS_ORG = 99904;
const SS_FOREIGN = 99905;
const SS_BASE = 'http://127.0.0.1:8090';

putenv('MAIL_MAILER=log');
putenv('QUEUE_CONNECTION=sync');
putenv('G2G_NOTIFY_EMAIL=false');

require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97') || config('app.env') === 'production') { fwrite(STDERR, "REFUSED: not the dev database\n"); exit(2); }
if (config('database.connections.mysql.host') !== '202.47.117.220') { fwrite(STDERR, "REFUSED: DEV host expected\n"); exit(2); }
if (config('mail.default') !== 'log' || config('queue.default') !== 'sync') { fwrite(STDERR, "REFUSED: run with MAIL_MAILER=log QUEUE_CONNECTION=sync\n"); exit(2); }

const SS_SCRATCH = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/18313b05-1cb8-41a3-9216-a538fe425692/scratchpad';
const SS_STATE = SS_SCRATCH . '/ss_t23_state.json';   // ids + tokens: scratchpad ONLY, never the repo

const SS_DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

$GLOBALS['ss_pass'] = 0;
$GLOBALS['ss_fail'] = 0;
$GLOBALS['ss_log'] = null;

function ss_open_log(string $name): void { $GLOBALS['ss_log'] = fopen(SS_SCRATCH . '/' . $name, 'w'); }
function ss_say(string $line = ''): void { echo $line . "\n"; if ($GLOBALS['ss_log']) { fwrite($GLOBALS['ss_log'], $line . "\n"); } }

function ss_assert(string $label, bool $ok, string $detail = ''): bool
{
    $GLOBALS[$ok ? 'ss_pass' : 'ss_fail']++;
    ss_say(($ok ? 'PASS ' : 'FAIL ') . $label . ($detail !== '' ? '  [' . $detail . ']' : ''));

    return $ok;
}

function ss_state(): array { return is_file(SS_STATE) ? (json_decode(file_get_contents(SS_STATE), true) ?: []) : []; }
function ss_state_save(array $s): void { file_put_contents(SS_STATE, json_encode($s, JSON_PRETTY_PRINT)); }

function ss_cols(string $t): array { static $c = []; return $c[$t] ??= array_flip(Schema::getColumnListing($t)); }
function ss_put(string $t, array $row): int { return (int) DB::table($t)->insertGetId(array_intersect_key($row, ss_cols($t))); }

/** One HTTP call to the 8090 server. $opts: json (body), query. Never prints the token. */
function ss_http(string $method, string $path, ?string $token = null, array $opts = []): array
{
    $req = Http::withHeaders(['Accept' => 'application/json'])->timeout(240);
    if ($token !== null && $token !== '') { $req = $req->withToken($token); }
    $options = [];
    if (isset($opts['json'])) { $options['json'] = $opts['json']; }
    if (isset($opts['query'])) { $options['query'] = $opts['query']; }
    $t0 = microtime(true);
    try {
        $res = $req->send(strtoupper($method), SS_BASE . '/' . ltrim($path, '/'), $options);
    } catch (\Throwable $e) {
        return ['status' => 0, 'json' => null, 'raw' => 'EXC ' . $e->getMessage(), 'ms' => (int) ((microtime(true) - $t0) * 1000)];
    }

    return ['status' => $res->status(), 'json' => $res->json(), 'raw' => $res->body(), 'ms' => (int) ((microtime(true) - $t0) * 1000)];
}

/** Week of a tbluser row from the RAW columns (independent of ShiftWeek): ['monday' => '06:00-14:00' | '-'] */
function ss_raw_week(object|array $row): array
{
    $row = (object) $row;
    $out = [];
    foreach (SS_DAYS as $d) {
        $flag = (int) ($row->{$d} ?? 0);
        $in = $row->{$d . '_in_date'} ?? null;
        $outT = $row->{$d . '_out_date'} ?? null;
        $has = fn ($t) => $t !== null && $t !== '' && $t !== '00:00:00';
        $out[$d] = $flag === 1 ? (($has($in) ? substr($in, 0, 5) : '?') . '-' . ($has($outT) ? substr($outT, 0, 5) : '?')) : '-';
    }

    return $out;
}

function ss_week_str(array $w): string
{
    $s = [];
    foreach (SS_DAYS as $d) { $s[] = ucfirst(substr($d, 0, 3)) . ' ' . ($w[$d] ?? '-'); }

    return implode(' | ', $s);
}

/** A ShiftWeek-shaped list (7 entries weekday/is_working/in_time/out_time) -> the same raw map. */
function ss_list_week(?array $list): array
{
    $out = array_fill_keys(SS_DAYS, '-');
    foreach ((array) $list as $e) {
        $d = $e['weekday'] ?? null;
        if ($d && ($e['is_working'] ?? false)) { $out[$d] = ($e['in_time'] ? substr($e['in_time'], 0, 5) : '?') . '-' . ($e['out_time'] ? substr($e['out_time'], 0, 5) : '?'); }
    }

    return $out;
}

const SS_USER_COLS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', 'monday_in_date', 'monday_out_date', 'tuesday_in_date', 'tuesday_out_date', 'wednesday_in_date', 'wednesday_out_date', 'thursday_in_date', 'thursday_out_date', 'friday_in_date', 'friday_out_date', 'saturday_in_date', 'saturday_out_date', 'sunday_in_date', 'sunday_out_date'];

/** Every table that carries a tenant id, with the number of rows for the given organisations. @return array<string,array<int,int>> only non-zero */
function ss_scan(array $orgs): array
{
    $db = config('database.connections.mysql.database');
    $cols = DB::select("select c.table_name tn, c.column_name cn, c.data_type dt from information_schema.columns c join information_schema.tables t on t.table_schema=c.table_schema and t.table_name=c.table_name and t.table_type='BASE TABLE' where c.table_schema=? and c.column_name in ('sub_institute_id','tenant_id')", [$db]);
    $found = [];
    foreach ($cols as $c) {
        $numeric = in_array($c->dt, ['bigint', 'int', 'smallint', 'mediumint', 'tinyint'], true);
        foreach ($orgs as $org) {
            try {
                $n = DB::table($c->tn)->where($c->cn, $numeric ? $org : (string) $org)->count();
            } catch (\Throwable $e) {
                $n = -1;
            }
            if ($n !== 0) { $found[$c->tn . '.' . $c->cn][$org] = $n; }
        }
    }
    ksort($found);

    return ['tables_scanned' => count($cols), 'nonzero' => $found];
}
