<?php
/**
 * S1 / D4: THE REAL ROUTE, ON THE REAL DEVELOPMENT DATA, ROLLED BACK. Gives one person of one organisation a grade through `PUT /api/employees-management/{id}` (sent in-process, with a token of that
 * organisation's administrator) and shows, for EVERY person of the organisation, the probation and notice answer of the real engine before and after: exactly one row differs.
 *
 *   python -I docs/talent-management/_evidence/2026-12-26-interviewer/w4-review/live-tools/w4db.py dev -- php <absolute path of this file> <org> [--out=<file>]
 *
 * SAFE BY CONSTRUCTION: everything this writes (the grade ladder and two probation rules, so that a grade means something to the engine; the token; the grade rows; the audit entries) happens inside ONE
 * database transaction that is ROLLED BACK at the end, so nothing is left on dev; the live host is refused; no password or token is ever printed; a person is a number (no name, e-mail or other
 * personal detail is written).
 */
$root = dirname(__DIR__, 5);
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
// the HTTP kernel, not the console one: it does not load every artisan command, so another session's unfinished command cannot stop this tool
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Domain\MasterSetup\Version;
use App\Models\auth\tbluserModel;
use App\Services\People\DesignationGrades;
use App\Services\People\ProbationNoticePolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

if (! str_contains((string) config('database.connections.mysql.host'), '202.47.117.220')) {
    fwrite(STDERR, "REFUSED: this tool runs against the development database only (the host is not the development host).\n");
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
    fwrite(STDERR, "usage: php grade-dev-proof.php <organisation id> [--out=file]\n");
    exit(2);
}

$lines = [];
$say = function (string $t) use (&$lines): void {
    $lines[] = $t;
    echo $t . "\n";
};

$day = TenantClock::today($org);
$kernel = app(Illuminate\Contracts\Http\Kernel::class);
$send = function (string $method, string $uri, string $token, array $body = []) use ($kernel): array {
    Auth::forgetGuards();
    $request = Request::create($uri, $method, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], $body === [] ? null : json_encode($body));
    try {
        $response = $kernel->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true) ?: []];
    } catch (Throwable $e) {
        return [-1, ['exception' => class_basename($e)]];   // reported as such, not hidden
    }
};

$say('# D4: a grade through the real route on dev data, rolled back (organisation ' . $org . ', day ' . $day . ')');
$say('');
$say('The table the grade lives in (`org_designation`), columns only:');
foreach (DB::select('SHOW COLUMNS FROM org_designation') as $c) {
    $say('  ' . $c->Field . ' ' . $c->Type . ' ' . ($c->Null === 'NO' ? 'NOT NULL' : 'null') . ($c->Default !== null ? ' default ' . $c->Default : ''));
}
$say('');

$people = DB::table('tbluser')->where('sub_institute_id', $org)->whereNull('deleted_at')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
$holders = DB::table('org_designation')->where('sub_institute_id', $org)->whereNull('deleted_at')->orderBy('id')->get(['user_id', 'level'])->groupBy('user_id');
// the role of a person is read the way the product reads it (RoleKey), because `tbluserprofilemaster.role_key` is empty on some rows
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
$noRow = null;
$withText = null;
foreach ($people as $id) {
    if ($id === $plain) {
        continue;
    }
    $rows = $holders->get($id);
    // a person with no grade row yet: somebody else when there is one, the administrator themselves when they are the only one
    if ($rows === null && ($noRow === null || ($noRow === $actor && $id !== $actor))) {
        $noRow = $id;
    }
    if ($id !== $actor && $rows !== null && trim((string) $rows->first()->level) !== '' && $withText === null) {
        $withText = $id;
    }
}
$stranger = (int) DB::table('tbluser')->where('sub_institute_id', '!=', $org)->whereNull('deleted_at')->orderBy('id')->value('id');
if ($actor <= 0 || $plain <= 0 || $noRow === null) {
    $roles = [];
    foreach ($active as $id) {
        $key = (string) (\App\Support\RoleKey::forUserId($id) ?? 'none');
        $roles[$key] = ($roles[$key] ?? 0) + 1;
    }
    $say('Not enough people to run this on organisation ' . $org . ' (an administrator, a plain employee and a person with no grade row are needed). Found: administrator ' . $actor . ', employee ' . $plain . ', person with no row ' . json_encode($noRow) . '; roles of the active people: ' . json_encode($roles));
    exit(3);
}
$say('People of the organisation: ' . count($people) . '. Actor: the administrator, id ' . $actor . '. Person A (no grade row yet): id ' . $noRow . '. Person B (a row with text): ' . ($withText !== null ? 'id ' . $withText : 'none') . '.');
$say('');

$answers = function () use ($org, $people, $day): array {
    $table = [];
    foreach ($people as $id) {
        $r = (new ProbationNoticePolicy())->forPerson($org, $id, $day);
        $table[$id] = ($r['probation_months'] ?? '-') . ' months / ' . $r['notice_days'] . ' days / ' . $r['source'];
    }

    return $table;
};
$diff = fn (array $a, array $b): array => array_keys(array_filter($b, fn ($v, $k) => $v !== $a[$k], ARRAY_FILTER_USE_BOTH));
$rowCount = fn (int $id): int => DB::table('org_designation')->where('user_id', $id)->where('sub_institute_id', $org)->whereNull('deleted_at')->count();
$entries = fn (): int => DB::table('g2g_event')->where('sub_institute_id', $org)->where('type', 'employee.grade_changed')->count();

$tokensBefore = DB::table('personal_access_tokens')->where('name', 's1-grade-proof')->count();
$rowsBeforeAll = DB::table('org_designation')->where('sub_institute_id', $org)->count();
$versionsBefore = DB::table('g2g_ms_policy_version')->where('sub_institute_id', $org)->count();
$eventsBefore = $entries();

DB::beginTransaction();
try {
    $store = new PolicyStore();
    $ladder = (new DesignationGradesArea())->normalise($org, ['grades' => [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => 'Manager']]]);
    $store->append($org, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $ladder, $day, $day, null, $actor);
    $store->append($org, ProbationNoticePolicy::AREA, Scope::ORGANISATION, '', Version::SET, ['probation_months' => 6, 'notice_days' => 30], $day, $day, null, $actor);
    $store->append($org, ProbationNoticePolicy::AREA, Scope::GRADE, 'g2', Version::SET, ['probation_months' => 3, 'notice_days' => 45], $day, $day, null, $actor);
    $say('Set up inside the transaction (rolled back below): a ladder G1 Trainee, G2 Executive, G3 Manager; probation 6 months and 30 days of notice for everybody; 3 months and 45 days for a G2.');

    $adminToken = tbluserModel::find($actor)->createToken('s1-grade-proof', ['*'])->plainTextToken;
    $employeeToken = tbluserModel::find($plain)->createToken('s1-grade-proof', ['*'])->plainTextToken;

    $before = $answers();
    $say('Before: ' . count(array_unique($before)) . ' distinct answer(s) across ' . count($before) . ' people: ' . json_encode(array_count_values($before)));

    [$status, $body] = $send('PUT', '/api/employees-management/' . $noRow, $adminToken, ['grade' => 'g2']);
    $after = $answers();
    $changed = $diff($before, $after);
    $say('');
    $say('PUT grade g2 for person A (id ' . $noRow . '): HTTP ' . $status . ', grade_code ' . json_encode($body['data']['grade_code'] ?? null) . ', grade_text ' . json_encode($body['data']['grade_text'] ?? null));
    $say('After: the answers that differ: ' . json_encode($changed) . ' (' . ($changed === [$noRow] ? 'EXACTLY ONE person, the one that was given the grade' : 'NOT exactly one person') . ')');
    $say('  person ' . $noRow . ': ' . $before[$noRow] . '  ->  ' . $after[$noRow]);
    $say('  rows for person A: ' . $rowCount($noRow) . '; audit entries employee.grade_changed in this organisation: ' . ($entries() - $eventsBefore));

    [$status2, ] = $send('PUT', '/api/employees-management/' . $noRow, $adminToken, ['grade' => 'g2']);
    $say('The same grade again: HTTP ' . $status2 . ', rows for person A: ' . $rowCount($noRow) . ', audit entries: ' . ($entries() - $eventsBefore) . ' (no second row, no second entry)');

    if ($withText !== null) {
        $textBefore = (string) $holders->get($withText)->first()->level;
        $b0 = $answers();
        [$status3, ] = $send('PUT', '/api/employees-management/' . $withText, $adminToken, ['grade' => 'g3']);
        $levelNow = (string) DB::table('org_designation')->where('user_id', $withText)->where('sub_institute_id', $org)->whereNull('deleted_at')->orderBy('id')->value('level');
        $say('');
        $say('PUT grade g3 for person B (id ' . $withText . ', whose row said ' . json_encode($textBefore) . '): HTTP ' . $status3 . ', the SAME row now says ' . json_encode($levelNow) . ', rows for person B: ' . $rowCount($withText) . '; answers that differ from before this step: ' . json_encode($diff($b0, $answers())) . '.');
    }

    [$bad, $badBody] = $send('PUT', '/api/employees-management/' . $noRow, $adminToken, ['grade' => 'g9']);
    $say('');
    $say('A step that is not on the ladder (g9): HTTP ' . $bad . ' - ' . json_encode($badBody['message'] ?? null));
    [$denied, ] = $send('PUT', '/api/employees-management/' . $noRow, $employeeToken, ['grade' => 'g1']);
    $say('A plain employee tries to give a grade: HTTP ' . $denied);
    if ($stranger > 0) {
        [$other, ] = $send('PUT', '/api/employees-management/' . $stranger, $adminToken, ['grade' => 'g1']);
        $say('A person of another organisation (id ' . $stranger . '): HTTP ' . $other);
    }
    [$clear, ] = $send('PUT', '/api/employees-management/' . $noRow, $adminToken, ['grade' => null]);
    $say('Clearing the grade of person A: HTTP ' . $clear . ', its answer is back to: ' . $answers()[$noRow] . ', rows: ' . $rowCount($noRow));
} finally {
    DB::rollBack();
}

$say('');
$say('Rolled back. Grade rows of the organisation: ' . $rowsBeforeAll . ' before, ' . DB::table('org_designation')->where('sub_institute_id', $org)->count() . ' now. Policy versions: ' . $versionsBefore . ' before, '
    . DB::table('g2g_ms_policy_version')->where('sub_institute_id', $org)->count() . ' now. Audit entries employee.grade_changed: ' . $eventsBefore . ' before, ' . $entries() . ' now. Test tokens left: '
    . DB::table('personal_access_tokens')->where('name', 's1-grade-proof')->count() . ' (before: ' . $tokensBefore . ').');

if ($out !== null) {
    file_put_contents($out, implode("\n", $lines) . "\n");
    echo 'wrote ' . $out . "\n";
}
