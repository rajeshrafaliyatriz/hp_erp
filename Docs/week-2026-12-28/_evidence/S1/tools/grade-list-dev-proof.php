<?php
/**
 * S1 / the grade in the Employee Directory list: THE REAL ROUTE, ON THE REAL DEVELOPMENT DATA (real MariaDB, real middleware), ROLLED BACK. Gives two people of one organisation a grade through
 * `PUT /api/employees-management/{id}` and then asks the real list `GET /api/employees-management` (sent in-process with the token of that organisation's administrator, and of a plain employee) what
 * it says for `?grade=<code>`, `?grade=_none` and no filter.
 *
 *   python -I docs/talent-management/_evidence/2026-12-26-interviewer/w4-review/live-tools/w4db.py dev -- php <absolute path of this file> <org> [--out=<file>]
 *
 * SAFE BY CONSTRUCTION: everything this writes (the two grades, their audit entries, the two tokens) happens inside ONE database transaction that is ROLLED BACK at the end, so nothing is left on dev;
 * the live host is refused; no password or token is ever printed; a person is a number (no name or e-mail is written). The organisation must already have a ladder (organisations 2 and 6 have the starter
 * list on dev since 30 Dec 2026).
 */
$root = dirname(__DIR__, 5);
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use App\Domain\MasterSetup\DbSubjectFacts;
use App\Models\auth\tbluserModel;
use App\Services\People\DesignationGrades;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

if (! str_contains((string) config('database.connections.mysql.host'), '202.47.117.220')) {
    fwrite(STDERR, "REFUSED: this tool runs against the development database only.\n");
    exit(2);
}
$org = (int) ($argv[1] ?? 0);
$out = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--out=')) {
        $out = substr($a, 6);
    }
}
if ($org <= 0) {
    fwrite(STDERR, "usage: php grade-list-dev-proof.php <organisation id> [--out=file]\n");
    exit(2);
}

$lines = [];
$say = function (string $t) use (&$lines): void {
    $lines[] = $t;
    echo $t . "\n";
};
$kernel = app(Illuminate\Contracts\Http\Kernel::class);
$send = function (string $method, string $uri, string $token, array $body = []) use ($kernel): array {
    Auth::forgetGuards();
    $request = Request::create($uri, $method, $method === 'GET' ? $body : [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], $method === 'GET' || $body === [] ? null : json_encode($body));
    try {
        $response = $kernel->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?: []];
    } catch (Throwable $e) {
        return [-1, ['exception' => class_basename($e)]];
    }
};

$steps = (new DesignationGrades())->steps($org);
$say('# the grade in the Employee Directory list: the real route on dev data, rolled back (organisation ' . $org . ')');
$say('');
if ($steps === []) {
    $say('This organisation has no grade ladder on dev: nothing to prove here.');
    exit(3);
}
$say('The ladder in force: ' . implode(', ', array_map(fn ($s) => $s['code'] . '=' . $s['grade'], $steps)));

$active = DB::table('tbluser')->where('sub_institute_id', $org)->where('status', 1)->whereNull('deleted_at')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
$actor = 0;
$plain = 0;
foreach ($active as $id) {
    $role = \App\Support\RoleKey::forUserId($id);
    if ($actor === 0 && $role === 'administrator') {
        $actor = $id;
    }
    if ($plain === 0 && $role === 'employee') {
        $plain = $id;
    }
}
// two people who hold no step of the ladder today (no row, a blank, the word NULL, or words on no step: the reader is the judge)
$alreadyHold = (new DbSubjectFacts())->grades($org, $active);
$holdsNone = array_values(array_filter($active, fn ($id) => $id !== $actor && $id !== $plain && ! isset($alreadyHold[$id])));
if ($actor <= 0 || $plain <= 0 || count($holdsNone) < 2) {
    $say('Not enough people (an administrator, a plain employee and two people who hold no step of the ladder are needed).');
    exit(3);
}
[$a, $b] = [$holdsNone[0], $holdsNone[1]];
$say('Actor: the administrator, id ' . $actor . '. A plain employee: id ' . $plain . '. Person A (id ' . $a . ') will be given ' . $steps[0]['code'] . ', person B (id ' . $b . ') ' . $steps[min(1, count($steps) - 1)]['code'] . '.');

$tokensBefore = DB::table('personal_access_tokens')->where('name', 's1-grade-list-proof')->count();
$rowsBefore = DB::table('org_designation')->where('sub_institute_id', $org)->count();
$eventsBefore = DB::table('g2g_event')->where('sub_institute_id', $org)->where('type', 'employee.grade_changed')->count();

$ids = fn (array $body): array => collect($body['data'] ?? [])->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();

DB::beginTransaction();
try {
    $adminToken = tbluserModel::find($actor)->createToken('s1-grade-list-proof', ['*'])->plainTextToken;
    $employeeToken = tbluserModel::find($plain)->createToken('s1-grade-list-proof', ['*'])->plainTextToken;

    [$s1] = $send('PUT', '/api/employees-management/' . $a, $adminToken, ['grade' => $steps[0]['code']]);
    [$s2] = $send('PUT', '/api/employees-management/' . $b, $adminToken, ['grade' => $steps[min(1, count($steps) - 1)]['code']]);
    $say('');
    $say('Gave the two grades through the real PUT: HTTP ' . $s1 . ' and ' . $s2 . '.');

    [$st, $all] = $send('GET', '/api/employees-management', $adminToken);
    $allIds = $ids($all);
    $say('');
    $say('GET the list as the administrator, no filter: HTTP ' . $st . ', ' . count($allIds) . ' people, meta.grade_filter = ' . json_encode($all['meta']['grade_filter'] ?? null) . ', meta.total = ' . json_encode($all['meta']['total'] ?? null));

    $mine = collect($all['data'] ?? [])->keyBy('id');
    $say('  person A on the list: grade_code ' . json_encode($mine[$a]['grade_code'] ?? 'MISSING') . ', grade ' . json_encode($mine[$a]['grade'] ?? 'MISSING'));
    $say('  person B on the list: grade_code ' . json_encode($mine[$b]['grade_code'] ?? 'MISSING') . ', grade ' . json_encode($mine[$b]['grade'] ?? 'MISSING'));

    // the list and the reader every module uses must agree for EVERY row
    $reader = (new DbSubjectFacts())->grades($org, $allIds);
    $disagree = [];
    foreach ($mine as $id => $row) {
        if (($row['grade_code'] ?? null) !== ($reader[(int) $id] ?? null)) {
            $disagree[] = (int) $id;
        }
    }
    $say('  rows where the list and the Master Setup reader (DbSubjectFacts::grades) disagree: ' . json_encode($disagree) . ' (' . ($disagree === [] ? 'none of ' . count($allIds) : 'MISMATCH') . ')');
    $holders = array_keys($reader);
    sort($holders);
    $say('  people who hold a step of the ladder, by the reader: ' . json_encode($holders));

    foreach ([$steps[0]['code'], $steps[min(1, count($steps) - 1)]['code']] as $code) {
        [$st, $body] = $send('GET', '/api/employees-management', $adminToken, ['grade' => $code]);
        $expected = array_keys(array_filter($reader, fn ($c) => $c === $code));
        sort($expected);
        $got = $ids($body);
        $say('GET ?grade=' . $code . ': HTTP ' . $st . ', ' . json_encode($got) . ' (the reader says ' . json_encode($expected) . ': ' . ($got === $expected ? 'the same' : 'DIFFERENT') . '), meta.total ' . json_encode($body['meta']['total'] ?? null));
    }

    [$st, $none] = $send('GET', '/api/employees-management', $adminToken, ['grade' => '_none']);
    $expectedNone = array_values(array_diff($allIds, $holders));
    $gotNone = $ids($none);
    $say('GET ?grade=_none: HTTP ' . $st . ', ' . count($gotNone) . ' people (everybody listed minus the holders = ' . count($expectedNone) . ': ' . ($gotNone === $expectedNone ? 'the same people' : 'DIFFERENT') . ')');

    [$st, $bad] = $send('GET', '/api/employees-management', $adminToken, ['grade' => 'g9']);
    $say('GET ?grade=g9 (not on the ladder): HTTP ' . $st . ' ' . json_encode($bad['message'] ?? null));

    [$st, $denied] = $send('GET', '/api/employees-management', $employeeToken, ['grade' => $steps[0]['code']]);
    $say('A plain employee asks ?grade=' . $steps[0]['code'] . ': HTTP ' . $st . ' ' . json_encode($denied['message'] ?? null));
    [$st, $plainList] = $send('GET', '/api/employees-management', $employeeToken);
    $leaks = collect($plainList['data'] ?? [])->filter(fn ($r) => array_key_exists('grade_code', $r) || array_key_exists('grade', $r))->count();
    $say('A plain employee asks the list with no filter: HTTP ' . $st . ', ' . count($plainList['data'] ?? []) . ' people, rows that carry a grade: ' . $leaks . ', meta.grade_filter = ' . json_encode($plainList['meta']['grade_filter'] ?? null));

    [$st, $hired] = $send('GET', '/api/employees-management/' . $a . '/hire-terms', $adminToken);
    $say('The "Hired on an offer" panel for person A: HTTP ' . $st . ', grade ' . json_encode($hired['data']['grade'] ?? null) . ' (the Grade box says ' . json_encode($steps[0]['grade']) . ')');
} finally {
    DB::rollBack();
}

$say('');
$say('Rolled back. Grade rows of the organisation: ' . $rowsBefore . ' before, ' . DB::table('org_designation')->where('sub_institute_id', $org)->count() . ' now. Audit entries employee.grade_changed: ' . $eventsBefore . ' before, '
    . DB::table('g2g_event')->where('sub_institute_id', $org)->where('type', 'employee.grade_changed')->count() . ' now. Test tokens left: ' . DB::table('personal_access_tokens')->where('name', 's1-grade-list-proof')->count() . ' (before: ' . $tokensBefore . ').');

if ($out !== null) {
    file_put_contents($out, implode("\n", $lines) . "\n");
    echo 'wrote ' . $out . "\n";
}
