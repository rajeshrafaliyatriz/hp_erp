<?php
/**
 * S2 / D: THE FINAL DUES ENDPOINT ON DEV, through the REAL HTTP kernel, real route table, real middleware and real tokens, in ONE transaction that is ROLLED BACK (never the live host).
 *
 *   php Docs/week-2026-12-28/evidence-s2/tools/d_endpoint_probe.php [--out=file.md]
 *
 *   an HR person of the organisation       200 and the draft of the real exit case (ids and numbers, no names)
 *   an ordinary employee                   403
 *   an administrator of ANOTHER organisation   404 (the case is not theirs)
 *   no token                               401
 *   every statement the request ran is a SELECT (a write listener), and the rows are as they were
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: never the live host.\n");
    exit(2);
}
$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) {
        $opt[$m[1]] = $m[2];
    }
}
$lines = [];
$say = function (string $t = '') use (&$lines) {
    $lines[] = $t;
    echo $t . "\n";
};
$kernel = app(Illuminate\Contracts\Http\Kernel::class);
$call = function (string $uri, ?string $token) use ($kernel): array {
    $server = ['HTTP_ACCEPT' => 'application/json'] + ($token !== null ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $token] : []);
    $response = $kernel->handle(Request::create($uri, 'GET', [], [], [], $server));

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?: []];
};

$case = DB::table('talent_offboarding_cases')->whereNull('deleted_at')->where('last_working_day', '>=', '1000-01-01')->orderBy('id')->first();
$org = (int) $case->sub_institute_id;
$roleOf = [];
foreach (DB::table('tbluserprofilemaster')->get(['id', 'role_key', 'name']) as $p) {
    $roleOf[(int) $p->id] = RoleKey::fromProfile($p);
}
$pick = fn (int $tenant, array $roles, ?int $not = null) => DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->orderBy('id')->get(['id', 'user_profile_id'])
    ->first(fn ($u) => in_array($roleOf[(int) $u->user_profile_id] ?? null, $roles, true) && (int) $u->id !== $not);
$hr = $pick($org, ['hr_manager', 'hr_executive', 'administrator']);
$employee = $pick($org, ['employee'], (int) $case->employee_id);
$otherOrg = (int) DB::table('tbluser')->where('status', 1)->whereNull('deleted_at')->where('sub_institute_id', '!=', $org)->orderBy('id')->value('sub_institute_id');
$foreign = $pick($otherOrg, ['administrator', 'hr_manager']);

$say('# D: the final dues endpoint on dev, end to end, rolled back (' . date('Y-m-d H:i') . ' server time)');
$say('');
$say("Exit case {$case->id} of organisation {$org} (person {$case->employee_id}). HR person {$hr->id}, ordinary employee " . ($employee->id ?? '-') . ", administrator of organisation {$otherOrg}: " . ($foreign->id ?? '-') . '.');
$say('');

$before = ['cases' => DB::table('talent_offboarding_cases')->count(), 'tokens' => DB::table('personal_access_tokens')->count(), 'events' => DB::table('g2g_event')->count(), 'tbluser_changed' => DB::table('tbluser')->where('updated_at', '>=', date('Y-m-d H:i:s', time() - 5))->count()];

$statements = [];
DB::beginTransaction();
try {
    $token = fn (int $id) => tbluserModel::find($id)->createToken('s2-d', ['*'])->plainTextToken;
    $hrToken = $token((int) $hr->id);
    $employeeToken = $employee ? $token((int) $employee->id) : null;
    $foreignToken = $foreign ? $token((int) $foreign->id) : null;

    DB::listen(function ($query) use (&$statements) {
        $statements[] = $query->sql;
    });
    $uri = '/api/offboarding/cases/' . $case->id . '/final-dues';
    $say('| call | answer |');
    $say('|---|---|');
    [$st, $body] = $call($uri, $hrToken);
    $say('| HR person | ' . $st . ' |');
    $say('| ordinary employee | ' . ($employeeToken ? $call($uri, $employeeToken)[0] : 'n/a') . ' |');
    $say('| administrator of another organisation | ' . ($foreignToken ? $call($uri, $foreignToken)[0] . ' ' . ($call($uri, $foreignToken)[1]['message'] ?? '') : 'n/a') . ' |');
    $say('| no token | ' . $call($uri, null)[0] . ' |');
    $say('| a case that does not exist (HR) | ' . $call('/api/offboarding/cases/99999999/final-dues', $hrToken)[0] . ' |');
    $say('');

    $d = $body['data'] ?? [];
    $say('The answer for HR: draft ' . json_encode($d['draft'] ?? null) . ', label "' . ($d['label'] ?? '') . '", exit type ' . ($d['exit_type'] ?? '') . ', notice ' . ($d['notice_date'] ?? '') . ', last working day ' . ($d['last_working_day'] ?? ''));
    foreach ($d['lines'] ?? [] as $line) {
        $say('- `' . $line['key'] . '` ' . $line['status'] . ($line['amount_text'] !== null ? ' ' . $line['amount_text'] : '') . ($line['needs'] ? ' needs: ' . implode(' | ', $line['needs']) : ''));
    }
    $say('- total ' . json_encode($d['total'] ?? null));
    $say('');
} finally {
    DB::rollBack();
}

$notReads = array_values(array_filter($statements, fn ($sql) => ! preg_match('/^\s*(select|set|savepoint|release)\b/i', $sql)));
$touch = array_values(array_filter($notReads, fn ($sql) => preg_match('/^update `personal_access_tokens` set `last_used_at`/i', $sql) === 1));   // the framework noting that a token was used: every request does this, whatever it asks
$writes = array_values(array_diff($notReads, $touch));
$say('Statements the requests ran: ' . count($statements) . '; the framework noting that a token was used: ' . count($touch) . '; every other statement is a plain read: ' . ($writes === [] ? 'yes (no other write)' : 'NO -> ' . implode(' || ', array_map(fn ($s) => substr($s, 0, 90), $writes))));
$after = ['cases' => DB::table('talent_offboarding_cases')->count(), 'tokens' => DB::table('personal_access_tokens')->count(), 'events' => DB::table('g2g_event')->count(), 'tbluser_changed' => DB::table('tbluser')->where('updated_at', '>=', date('Y-m-d H:i:s', time() - 5))->count()];
$say('Rolled back: cases, tokens, audit lines and people before and after are ' . ($before === $after ? '**identical**' : '**DIFFERENT**') . ' ' . json_encode($after));

if (isset($opt['out'])) {
    file_put_contents($opt['out'], implode("\n", $lines) . "\n");
    echo 'wrote ' . $opt['out'] . "\n";
}
