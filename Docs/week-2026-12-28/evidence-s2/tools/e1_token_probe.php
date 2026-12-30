<?php
/**
 * S2 / E1: WHAT DOES A LEAVER'S OLD TOKEN STILL OPEN? Sent to the running application in-process, one request per route family, as an ACTIVE person (the control), as the same
 * person with `status` 0, as soft-deleted, and as "inside the grace window" (terminated_date in the past, status 1) and "past the grace window".
 *
 *   php Docs/week-2026-12-28/evidence-s2/tools/e1_token_probe.php [--user=ID] [--out=file.md]
 *
 * SAFE BY CONSTRUCTION: everything the probe changes (the person's status, a token row, last_used_at) happens inside ONE database transaction that is ROLLED BACK at the end,
 * so nothing is left on dev; every request is a GET; the live host is refused; a password or token is never printed (the token is only ever sent, in memory). Rows are ids only.
 * The route families: the bare resolver gate (`api.token`), Sanctum's own guard (`auth:sanctum`, "My HR": the payslips), a controller that looks the token up with Sanctum
 * itself and carries on, and the exit gate itself (`/api/auth` style endpoints are left alone).
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
// the HTTP kernel, not the console one: it does not load every artisan command, so another session's unfinished command cannot stop this probe
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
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

// a quiet person of a small test organisation, unless one is named
$userId = isset($opt['user']) ? (int) $opt['user'] : (int) DB::table('tbluser')->where('status', 1)->whereNull('deleted_at')->where('sub_institute_id', 4)->orderBy('id')->value('id');
if ($userId <= 0) {
    fwrite(STDERR, "no person to probe with\n");
    exit(2);
}
$tenant = (int) DB::table('tbluser')->where('id', $userId)->value('sub_institute_id');

$kernel = app(Illuminate\Contracts\Http\Kernel::class);
$hit = function (string $uri, string $token) use ($kernel): int {
    $request = Request::create($uri, 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT' => 'application/json']);
    try {
        return $kernel->handle($request)->getStatusCode();
    } catch (Throwable $e) {
        return -1;   // an exception that never became a response: reported as such, not hidden
    }
};

$routes = [
    'resolver gate (`api.token`)  GET /api/me/talent/interviews' => '/api/me/talent/interviews',
    'Sanctum guard (`auth:sanctum`, My HR payslips)  GET /api/my-hr/summary' => '/api/my-hr/summary',
    'Sanctum guard, the payslip list  GET /api/my-hr/payslips' => '/api/my-hr/payslips',
    'controller that checks with Sanctum itself  GET /api/attendance-weekly' => '/api/attendance-weekly?type=API&sub_institute_id=' . $tenant,
];

$states = [
    'active (control)'                          => ['status' => 1, 'deleted_at' => null, 'terminated_date' => null],
    'status 0'                                  => ['status' => 0, 'deleted_at' => null, 'terminated_date' => null],
    'soft-deleted (status 1)'                   => ['status' => 1, 'deleted_at' => date('Y-m-d H:i:s'), 'terminated_date' => null],
    'left 5 days ago, status 1 (Door 1 window)' => ['status' => 1, 'deleted_at' => null, 'terminated_date' => date('Y-m-d', strtotime('-5 days'))],
    'left 90 days ago, status 1 (past the window)' => ['status' => 1, 'deleted_at' => null, 'terminated_date' => date('Y-m-d', strtotime('-90 days'))],
];

$lines = [];
$say = function (string $t) use (&$lines) {
    $lines[] = $t;
    echo $t . "\n";
};
$say('# E1: what a leaver\'s old token opens (dev, ' . date('Y-m-d H:i') . ' server time, rolled back)');
$say('');
$say("Probe person: id $userId of organisation $tenant. Each cell is the HTTP status the running application answered. -1 = an exception that never became a response.");
$say('');
$say('| route family | ' . implode(' | ', array_keys($states)) . ' |');
$say('|---|' . str_repeat('---|', count($states)));

$table = [];
DB::beginTransaction();
try {
    $user = tbluserModel::find($userId);
    $token = $user->createToken('s2-e1-probe', ['*'])->plainTextToken;
    $before = DB::table('tbluser')->where('id', $userId)->first(['status', 'deleted_at', 'terminated_date']);

    foreach ($states as $label => $state) {
        DB::table('tbluser')->where('id', $userId)->update($state);
        foreach ($routes as $name => $uri) {
            $table[$name][$label] = $hit($uri . (str_contains($uri, '?') ? '&' : '?') . 'token=' . urlencode($token), $token);
        }
    }
    DB::table('tbluser')->where('id', $userId)->update((array) $before);
} finally {
    DB::rollBack();
}

foreach ($table as $name => $cells) {
    $say('| ' . $name . ' | ' . implode(' | ', $cells) . ' |');
}
$say('');
$say('Rolled back: person ' . $userId . ' is as it was (status ' . DB::table('tbluser')->where('id', $userId)->value('status') . ', tokens named s2-e1-probe: ' . DB::table('personal_access_tokens')->where('name', 's2-e1-probe')->count() . ').');

if (isset($opt['out'])) {
    file_put_contents($opt['out'], implode("\n", $lines) . "\n");
    echo 'wrote ' . $opt['out'] . "\n";
}
