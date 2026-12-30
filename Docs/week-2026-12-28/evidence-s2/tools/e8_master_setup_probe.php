<?php
/**
 * S2 / E and D: THE MASTER SETUP AREA "Leaving the company" through the REAL API on dev, in ONE transaction that is ROLLED BACK (never the live host).
 *
 *   php Docs/week-2026-12-28/evidence-s2/tools/e8_master_setup_probe.php [--out=file.md]
 *
 * An administrator of an organisation: the list of areas carries `people.leaving_rules`; its description has the three settings and the readers each one names; a version is previewed (the
 * server's own sentences and examples), saved, read back as the organisation's policy and as the access gate's grace window; a mistake is refused with the box named. Everything is rolled back.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use App\Services\People\LeavingPolicy;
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
    $response = $kernel->handle($request);

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?: []];
};

$roleOf = [];
foreach (DB::table('tbluserprofilemaster')->get(['id', 'role_key', 'name']) as $p) {
    $roleOf[(int) $p->id] = RoleKey::fromProfile($p);
}
$admin = DB::table('tbluser')->where('status', 1)->whereNull('deleted_at')->orderBy('sub_institute_id')->orderBy('id')->get(['id', 'sub_institute_id', 'user_profile_id'])
    ->first(fn ($u) => ($roleOf[(int) $u->user_profile_id] ?? null) === 'administrator');
$org = (int) $admin->sub_institute_id;
$area = 'people.leaving_rules';

$say('# E and D: Master Setup > Leaving the company through the real API on dev, rolled back (' . date('Y-m-d H:i') . ' server time)');
$say('');
$say("Administrator {$admin->id} of organisation {$org}.");
$say('');

$versionsBefore = DB::table('g2g_ms_policy_version')->count();
DB::beginTransaction();
try {
    $token = tbluserModel::find((int) $admin->id)->createToken('s2-ms', ['*'])->plainTextToken;

    [$st, $body] = $call('GET', '/api/platform/master-setup/areas', $token);
    $listed = collect($body['data']['areas'] ?? $body['data'] ?? [])->firstWhere('key', $area);
    $say('GET areas: HTTP ' . $st . '; the list carries `' . $area . '`: ' . ($listed ? 'yes (title "' . ($listed['title'] ?? '') . '", module ' . ($listed['module'] ?? '') . ')' : 'NO'));

    [$st, $body] = $call('GET', "/api/platform/master-setup/areas/{$area}", $token);
    $d = $body['data'] ?? [];
    $say('GET area: HTTP ' . $st . '; scopes ' . json_encode($d['scopes'] ?? null) . '; settings: ' . implode(', ', array_map(fn ($s) => $s['key'] . ' (' . $s['type'] . ', default ' . json_encode($s['default']) . ', readers ' . (isset($s['readers']) ? count($s['readers']) : 'not sent to the screen') . ')', $d['settings'] ?? [])));
    $say('');

    $good = ['access_grace_days' => 14, 'day_of_pay_basis' => 'fixed_30', 'recover_unserved_notice' => 'basic'];
    [$st, $body] = $call('POST', "/api/platform/master-setup/areas/{$area}/preview", $token, ['payload' => $good, 'as_of' => '2026-12-18']);
    $say('POST preview of ' . json_encode($good) . ': HTTP ' . $st);
    foreach (($body['data']['sentences'] ?? []) as $sentence) {
        $say('- ' . ($sentence['label'] ?? '') . ': ' . ($sentence['sentence'] ?? ''));
    }
    $find = function (array $tree) use (&$find) {
        foreach ($tree as $key => $value) {
            if ($key === 'examples' && is_array($value)) {
                return $value;
            }
            if (is_array($value) && ($found = $find($value)) !== null) {
                return $found;
            }
        }

        return null;
    };
    foreach (($find($body) ?? []) as $example) {
        $say('- example `' . $example['key'] . '`: ' . $example['sentence']);
    }
    $say('');

    [$st, $body] = $call('POST', "/api/platform/master-setup/areas/{$area}/versions", $token, ['scope_type' => 'organisation', 'scope_id' => '', 'state' => 'set', 'payload' => $good, 'effective_from' => date('Y-m-d')]);
    $say('POST a version (organisation): HTTP ' . $st . ($st >= 400 ? ' ' . json_encode($body) : ''));
    $today = date('Y-m-d');
    $say('Read back by the code that obeys it, as of today (a version applies from its effective day, so as of an earlier day the defaults still answer): grace days ' . LeavingPolicy::graceDays($org, $today) . ', how a day is valued `' . LeavingPolicy::dayOfPayBasis($org, $today) . '`, unserved notice `' . json_encode(LeavingPolicy::recoverUnservedNotice($org, $today)) . '`; as of 18 Dec 2026: grace days ' . LeavingPolicy::graceDays($org, '2026-12-18') . ' (the default).');
    $say('');

    [$st, $body] = $call('POST', "/api/platform/master-setup/areas/{$area}/versions", $token, ['scope_type' => 'organisation', 'scope_id' => '', 'state' => 'set', 'payload' => ['access_grace_days' => 999, 'day_of_pay_basis' => 'weekly', 'recover_unserved_notice' => 'gross'], 'effective_from' => date('Y-m-d')]);
    $say('POST a version with three mistakes: HTTP ' . $st . '; the boxes named: ' . json_encode(array_keys($body['errors'] ?? $body['fields'] ?? [])));
} finally {
    DB::rollBack();
}
$say('');
$say('Rolled back: policy versions before ' . $versionsBefore . ', after ' . DB::table('g2g_ms_policy_version')->count() . '.');

if (isset($opt['out'])) {
    file_put_contents($opt['out'], implode("\n", $lines) . "\n");
    echo 'wrote ' . $opt['out'] . "\n";
}
