<?php
/**
 * READ-ONLY: a checksum of every row that belongs to each sentinel organisation, per table, so "editing B changed nothing of A, C, D" and "a policy change left history alone" are
 * shown by numbers and not by my say-so.
 *
 *   php ms_checksums.php save <name>          write the checksums to D:/dev/ms-sessions/checksums-<name>.json (outside the repo) and print a one-line count per organisation
 *   php ms_checksums.php diff <a> <b>         print, per organisation and table, whether the rows changed between two saves (and how many rows each had)
 *   php ms_checksums.php diff <a> <b> A,C     the same, only those organisations
 *
 * Reads ids from ms_sentinel_manifest.json. Refuses the live host. Prints counts and short hashes only; never a token or a row.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: this is the live host\n");
    exit(2);
}

const DIR = 'D:/dev/ms-sessions';
// table => column that holds the organisation id
const TABLES = [
    'g2g_ms_policy_version' => 'sub_institute_id',
    'hrms_leave_ledger' => 'sub_institute_id',
    'g2g_ms_leave_stamp' => 'sub_institute_id',
    'hrms_leave_types' => 'sub_institute_id',
    'hrms_leave_allocation' => 'sub_institute_id',
    'hrms_emp_leaves' => 'sub_institute_id',
    'tenant_setting' => 'sub_institute_id',
    'tbluser' => 'sub_institute_id',
];

$manifest = json_decode((string) file_get_contents(__DIR__ . '/ms_sentinel_manifest.json'), true);
$tenants = [];
foreach ($manifest['orgs'] as $letter => $org) {
    $tenants[$letter] = (int) $org['tenant'];
}

function checksums(array $tenants): array
{
    $out = [];
    foreach ($tenants as $letter => $tenant) {
        foreach (TABLES as $table => $column) {
            try {
                $rows = DB::table($table)->where($column, $tenant)->orderBy('id')->get();
            } catch (Throwable $e) {
                $out[$letter][$table] = ['rows' => null, 'hash' => 'no table'];
                continue;
            }
            // the volatile columns are left out: the leave session columns and `last_login` change when somebody merely signs in
            $lines = $rows->map(function ($row) {
                $row = (array) $row;
                unset($row['updated_at'], $row['last_login'], $row['remember_token']);

                return json_encode($row);
            })->all();
            $out[$letter][$table] = ['rows' => count($lines), 'hash' => substr(md5(implode("\n", $lines)), 0, 10)];
        }
    }

    return $out;
}

[$script, $mode, $a, $b, $only] = $argv + [null, '', '', '', ''];

if ($mode === 'save' && $a !== '') {
    $sums = checksums($tenants);
    file_put_contents(DIR . "/checksums-{$a}.json", json_encode($sums, JSON_PRETTY_PRINT));
    foreach ($sums as $letter => $perTable) {
        echo $letter . ' (' . $tenants[$letter] . '): ' . implode(' ', array_map(fn ($t, $v) => $t . '=' . ($v['rows'] ?? '-'), array_keys($perTable), $perTable)) . "\n";
    }
    exit(0);
}

if ($mode === 'diff' && $a !== '' && $b !== '') {
    $x = json_decode((string) file_get_contents(DIR . "/checksums-{$a}.json"), true);
    $y = json_decode((string) file_get_contents(DIR . "/checksums-{$b}.json"), true);
    $keep = $only === '' ? array_keys($tenants) : array_map('trim', explode(',', strtoupper($only)));
    $changed = 0;
    foreach ($keep as $letter) {
        $line = [];
        foreach (array_keys(TABLES) as $table) {
            $same = ($x[$letter][$table] ?? null) === ($y[$letter][$table] ?? null);
            if (! $same) {
                $changed++;
                $line[] = $table . ' CHANGED (' . ($x[$letter][$table]['rows'] ?? '-') . ' -> ' . ($y[$letter][$table]['rows'] ?? '-') . ' rows)';
            }
        }
        echo $letter . ': ' . ($line === [] ? 'identical in every table' : implode('; ', $line)) . "\n";
    }
    echo $changed === 0 ? "NOTHING CHANGED\n" : "{$changed} table(s) changed\n";
    exit(0);
}

fwrite(STDERR, "usage: php ms_checksums.php save <name> | diff <a> <b> [A,C]\n");
exit(1);
