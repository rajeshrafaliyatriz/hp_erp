<?php
/**
 * S2 / E: "DONE WHEN" REHEARSAL ON THE DEVELOPMENT DATABASE, in ONE transaction that is ROLLED BACK at the end, through the REAL application (HTTP kernel, real route table, real middleware,
 * real Sanctum tokens), never the live host.
 *
 *   php Docs/week-2026-12-28/evidence-s2/tools/e3_dev_rehearsal.php [--org=ID] [--out=file.md]
 *
 * Story, in the order the brief says it must hold ("an exit case with a last working day in the past closes Door 1 by the job and by the button, the person keeps only payslips and documents,
 * after the window their old token is refused, and the Directory shows them as a former employee"):
 *   1  an ordinary employee of a real organisation gets an exit case whose last working day passed 3 days ago;
 *   2  an Employee's own token cannot read or press anything on the exit case (403);
 *   3  the daily command's dry run lists the case and writes nothing;
 *   4  HR presses "Close work access": the person's old token now gets 403 on work routes and 200 on My HR; the Directory hides them and `former=only` shows them as a former employee;
 *   5  the clock moves on (the last working day is made 40 days ago): the DAILY JOB switches the login off and ends the sign-ins: the old token gets 401 everywhere;
 *   6  access:audit-leavers (the independent check) reads 0 problems;
 *   7  everything is rolled back; the rows are exactly as they were.
 * Nothing is sent; no mail, no message. Rows are shown as ids only.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use App\Domain\MasterSetup\TenantClock;
use App\Models\auth\tbluserModel;
use App\Services\Talent\ExitAccessService;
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
$call = function (string $method, string $uri, string $token, array $body = []) use ($kernel): array {
    $request = Request::create($uri, $method, $body, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT' => 'application/json']);
    try {
        $response = $kernel->handle($request);
        $json = json_decode((string) $response->getContent(), true);

        return [$response->getStatusCode(), is_array($json) ? $json : []];
    } catch (Throwable $e) {
        return [-1, ['message' => class_basename($e) . ': ' . $e->getMessage()]];
    }
};
$cell = fn (array $r) => $r[0] . (isset($r[1]['code']) ? ' ' . $r[1]['code'] : '');

// ── pick a real organisation: an HR/administrator, and an ordinary employee who is nobody's last administrator
$profiles = DB::table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name']);
$roleOf = [];
foreach ($profiles as $p) {
    $roleOf[(int) $p->id] = RoleKey::fromProfile($p);
}
$pick = null;
foreach (isset($opt['org']) ? [(int) $opt['org']] : DB::table('tbluser')->where('status', 1)->whereNull('deleted_at')->distinct()->orderBy('sub_institute_id')->pluck('sub_institute_id')->map(fn ($o) => (int) $o)->all() as $org) {
    $people = DB::table('tbluser')->where('sub_institute_id', $org)->where('status', 1)->whereNull('deleted_at')->whereNull('group_home_user_id')->get(['id', 'user_profile_id', 'terminated_date']);
    $hr = $people->first(fn ($u) => in_array($roleOf[(int) $u->user_profile_id] ?? null, ['hr_manager', 'hr_executive', 'administrator'], true));
    $worker = $people->first(fn ($u) => ($roleOf[(int) $u->user_profile_id] ?? null) === 'employee' && ($u->terminated_date === null || $u->terminated_date < '1000-01-01'));
    $other = $people->first(fn ($u) => ($roleOf[(int) $u->user_profile_id] ?? null) === 'employee' && $worker && $u->id !== $worker->id);
    if ($hr && $worker && $other) {
        $pick = [$org, (int) $hr->id, (int) $worker->id, (int) $other->id];
        break;
    }
}
if ($pick === null) {
    fwrite(STDERR, "no organisation on dev has an HR person and two ordinary employees\n");
    exit(2);
}
[$org, $hrId, $workerId, $otherId] = $pick;
$today = TenantClock::today($org);
$ago = fn (int $d) => gmdate('Y-m-d', strtotime($today . ' 00:00:00 UTC') - $d * 86400);

$say('# E: the two doors on dev, end to end, rolled back (' . date('Y-m-d H:i') . ' server time)');
$say('');
$say("Organisation $org (its own day today: $today). Roles: HR person id $hrId, the person who leaves id $workerId, a colleague id $otherId (an ordinary employee who stays). Real HTTP kernel, real tokens, ONE transaction, rolled back.");
$say('');

$before = [
    'worker' => (array) DB::table('tbluser')->where('id', $workerId)->first(['status', 'terminated_date', 'relieving_date', 'deleted_at']),
    'tokens' => DB::table('personal_access_tokens')->where('tokenable_id', $workerId)->count(),
    'cases' => DB::table('talent_offboarding_cases')->count(),
    'events' => DB::table('g2g_event')->count(),
];

DB::beginTransaction();
try {
    $hrToken = tbluserModel::find($hrId)->createToken('s2-e3', ['*'])->plainTextToken;
    $workerToken = tbluserModel::find($workerId)->createToken('s2-e3', ['*'])->plainTextToken;
    $otherToken = tbluserModel::find($otherId)->createToken('s2-e3', ['*'])->plainTextToken;

    $caseId = (int) DB::table('talent_offboarding_cases')->insertGetId([
        'sub_institute_id' => $org, 'employee_id' => $workerId, 'exit_type' => 'voluntary', 'status' => 'Notice Period', 'exit_reason' => 'Rehearsal',
        'notice_date' => $ago(33), 'last_working_day' => $ago(3), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
    ]);
    $say("Exit case $caseId opened for person $workerId: notice " . $ago(33) . ', last working day ' . $ago(3) . '.');
    $say('');

    $routes = ['work route  GET /api/me/talent/interviews' => '/api/me/talent/interviews', 'My HR  GET /api/my-hr/summary' => '/api/my-hr/summary', 'My HR  GET /api/my-hr/payslips' => '/api/my-hr/payslips'];
    $table = function (string $title, string $token) use ($call, $routes, $say, $cell) {
        $say("**$title**");
        $say('');
        $say('| route | answer |');
        $say('|---|---|');
        foreach ($routes as $label => $uri) {
            $say('| ' . $label . ' | ' . $cell($call('GET', $uri, $token)) . ' |');
        }
        $say('');
    };

    $say('## 1. Before anything is closed');
    $say('');
    $table('the person who is about to leave', $workerToken);

    $say('## 2. An ordinary employee on the exit case endpoints');
    $say('');
    $say('| call (with the colleague\'s own token) | answer |');
    $say('|---|---|');
    $say('| GET  .../cases/' . $caseId . '/access | ' . $cell($call('GET', "/api/offboarding/cases/$caseId/access", $otherToken)) . ' |');
    $say('| POST .../cases/' . $caseId . '/access/close-work | ' . $cell($call('POST', "/api/offboarding/cases/$caseId/access/close-work", $otherToken)) . ' |');
    $say('');

    $say('## 3. The card as HR sees it, and the daily command\'s dry run');
    $say('');
    [$status, $card] = $call('GET', "/api/offboarding/cases/$caseId/access", $hrToken);
    $d = $card['data'] ?? [];
    $say("GET .../access as HR: HTTP $status; available " . json_encode($d['available'] ?? null) . '; work access `' . ($d['work_access']['state'] ?? '?') . '`; login `' . ($d['login']['state'] ?? '?') . '`; can: ' . json_encode($d['can'] ?? null));
    $dry = app(ExitAccessService::class)->applyDue($org, true);
    $mine = array_values(array_filter($dry['rows'], fn ($r) => $r['case_id'] === $caseId));
    $say('applyDue(dry) for organisation ' . $org . ': ' . json_encode($dry['counts']) . '; our case: ' . json_encode(array_map(fn ($r) => $r['door'] . ' ' . $r['action'], $mine)));
    $say('Written by the dry run: person status ' . DB::table('tbluser')->where('id', $workerId)->value('status') . ', leaving date ' . json_encode(DB::table('tbluser')->where('id', $workerId)->value('terminated_date')) . ' (must be unchanged).');
    $say('');

    $say('## 4. HR presses "Close work access"');
    $say('');
    [$status, $body] = $call('POST', "/api/offboarding/cases/$caseId/access/close-work", $hrToken);
    $leaverName = trim(implode(' ', array_map('strval', array_values((array) DB::table('tbluser')->where('id', $workerId)->first(['first_name', 'last_name'])))));
    $say("POST .../access/close-work: HTTP $status. " . str_replace($leaverName, '<name>', (string) ($body['message'] ?? '')));   // no real name goes into the evidence file
    $table('the same person\'s OLD token after Door 1', $workerToken);
    $say('| Directory call (HR) | the person is... |');
    $say('|---|---|');
    foreach (['former=hide (the default)' => '', 'former=show' => '?former=show', 'former=only' => '?former=only'] as $label => $qs) {
        [$st, $dir] = $call('GET', '/api/employees-management' . $qs, $hrToken);
        $row = collect($dir['data'] ?? [])->firstWhere('id', $workerId);
        $say('| ' . $label . ' | ' . ($row ? 'listed, is_former ' . json_encode($row['is_former'] ?? null) . ', last_working_day ' . json_encode($row['last_working_day'] ?? null) : 'not listed') . ' (HTTP ' . $st . ') |');
    }
    $say('');

    $say('## 5. Time passes: the last working day is now 40 days ago, the window is 30 days; the DAILY JOB runs');
    $say('');
    DB::table('talent_offboarding_cases')->where('id', $caseId)->update(['last_working_day' => $ago(40), 'access_closed_at' => null, 'access_closed_by' => null, 'access_before' => null]);
    DB::table('tbluser')->where('id', $workerId)->update(['terminated_date' => null, 'relieving_date' => null]);
    $run = app(ExitAccessService::class)->applyDue($org);
    $mine = array_values(array_filter($run['rows'], fn ($r) => $r['case_id'] === $caseId));
    $say('applyDue(real) for organisation ' . $org . ': ' . json_encode($run['counts']) . '; our case: ' . json_encode(array_map(fn ($r) => $r['door'] . ' ' . $r['action'], $mine)));
    $person = DB::table('tbluser')->where('id', $workerId)->first(['status', 'terminated_date', 'deleted_at']);
    $say('Person row: status ' . $person->status . ', leaving date ' . $person->terminated_date . ', deleted_at ' . json_encode($person->deleted_at) . ' (the person is kept); sign-in tokens left: ' . DB::table('personal_access_tokens')->where('tokenable_id', $workerId)->count());
    $table('the same person\'s old token after Door 2', $workerToken);
    $say('The colleague who stays: `GET /api/me/talent/interviews` -> ' . $cell($call('GET', '/api/me/talent/interviews', $otherToken)) . ' (must still work).');
    $say('');

    $say('## 6. The independent check');
    $say('');
    $audit = new Symfony\Component\Console\Output\BufferedOutput();
    $code = Illuminate\Support\Facades\Artisan::call('access:audit-leavers', ['--tenant' => $org], $audit);
    $say('`php artisan access:audit-leavers --tenant=' . $org . '` exit code ' . $code . ":\n\n```\n" . trim($audit->fetch()) . "\n```");
    $say('');
} finally {
    DB::rollBack();
}

$after = [
    'worker' => (array) DB::table('tbluser')->where('id', $workerId)->first(['status', 'terminated_date', 'relieving_date', 'deleted_at']),
    'tokens' => DB::table('personal_access_tokens')->where('tokenable_id', $workerId)->count(),
    'cases' => DB::table('talent_offboarding_cases')->count(),
    'events' => DB::table('g2g_event')->count(),
];
$say('## 7. Rolled back');
$say('');
$say('Person row, tokens, exit cases and audit lines before and after: ' . ($before === $after ? '**identical** ' : '**DIFFERENT** ') . json_encode($before === $after ? $after : ['before' => $before, 'after' => $after]));

if (isset($opt['out'])) {
    file_put_contents($opt['out'], implode("\n", $lines) . "\n");
    echo 'wrote ' . $opt['out'] . "\n";
}
