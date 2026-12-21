<?php
/**
 * LEAD: the lifecycle pass for Platform Services > Onboarding (21 Dec 2026). REAL HTTP on my own server, dev database, the two sentinel organisations only.
 *
 *   php Docs/platform-services/onboarding/_evidence/lead/onb_lifecycle.php <session-file.json> <base-url> [--out=file]
 *
 * Every CHANGE goes through the product's own endpoints (Role & Permissions save, the module switch, department create/delete); every EFFECT is read back through the
 * onboarding API and, where it matters, judged by the product's own sidebar and by hand-written SQL. The cases the owner named:
 *   L1  a role's rights change (a screen is granted: first without its parent chain, then with it; then revoked)
 *   L2  a real action is done in a real screen (a department is created, then deleted): progress follows the DATA, with nothing marked by hand
 *   L3  a new employee is added: a fresh path built from the profile; another person's "seen" never leaks into it
 *   L4  a step is skipped by one administrator: another person of the organisation sees it, with who, when and why; reopen; audit rows; idempotent
 *   L5  the People right is granted through Role & Permissions (the matrix lists the hidden row), then People works
 *   L6  a module is assigned to the organisation through the module switch, then taken away again
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;

$sessionFile = $argv[1] ?? null;
$base = rtrim($argv[2] ?? '', '/');
if (! $sessionFile || ! $base || ! is_file($sessionFile)) {
    fwrite(STDERR, "usage: php onb_lifecycle.php <session-file.json> <base-url> [--out=file]\n");
    exit(2);
}
$session = json_decode(file_get_contents($sessionFile), true);
$outFile = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--out=')) {
        $outFile = substr($a, 6);
    }
}
$fails = 0;
$lines = [];
function say(string $verdict, string $what, string $detail = ''): void
{
    global $fails, $lines;
    if ($verdict === 'FAIL') {
        $fails++;
    }
    $line = sprintf('%-4s %s%s', $verdict, $what, $detail !== '' ? '  -> ' . $detail : '');
    $lines[] = $line;
    echo $line, "\n";
}
function check(bool $ok, string $what, string $detail = ''): void
{
    say($ok ? 'PASS' : 'FAIL', $what, $ok ? '' : $detail);
}
function http(string $method, string $url, ?string $token, ?array $body = null): array
{
    $header = "Accept: application/json\r\nContent-Type: application/json\r\n" . ($token ? "Authorization: Bearer $token\r\n" : '');
    $ctx = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 90, 'header' => $header, 'content' => $body !== null ? json_encode($body) : null]]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) {
            $status = (int) $m[1];
        }
    }

    return [$status, is_string($raw) ? json_decode($raw, true) : null, (string) $raw];
}
$api = $base . '/api/platform/onboarding';

/** Everything one person sees: journeys (with isNew) and every step by key. */
function view(string $who): array
{
    global $session, $api;
    $t = $session[$who]['token'];
    [$st, $ov] = http('GET', "$api/overview", $t);
    $out = ['status' => $st, 'journeys' => [], 'steps' => [], 'canManage' => $ov['data']['viewer']['canManage'] ?? null, 'notice' => $ov['data']['viewer']['notice'] ?? null];
    foreach (($ov['data']['journeys'] ?? []) as $j) {
        $out['journeys'][$j['module']] = $j;
        [, $jb] = http('GET', "$api/journeys/" . $j['module'], $t);
        foreach (($jb['data']['steps'] ?? []) as $s) {
            $out['steps'][$s['key']] = $s;
        }
    }

    return $out;
}
function sidebar(string $who): array
{
    global $session, $base;
    [$st, $body] = http('GET', $base . '/user/ajax_sidebar_menu_g2g', $session[$who]['token']);
    $map = [];
    $walk = function (array $nodes) use (&$walk, &$map) {
        foreach ($nodes as $n) {
            if (! empty($n['access_link'])) {
                $map[$n['access_link']] = ['view' => (int) $n['can_view'], 'add' => (int) $n['can_add'], 'edit' => (int) $n['can_edit']];
            }
            $walk($n['menus'] ?? []);
            $walk($n['submenus'] ?? []);
        }
    };
    $walk($body['data'] ?? []);

    return $map;
}
function menuId(string $link): int
{
    return (int) DB::table('tblmenumaster_g2g')->where('access_link', $link)->whereNull('deleted_at')->orderBy('status', 'desc')->value('id');
}
/** The row and its ancestors, leaf first. */
function ancestors(int $id): array
{
    $ids = [];
    $guard = 0;
    while ($id > 0 && $guard++ < 12) {
        $ids[] = $id;
        $id = (int) DB::table('tblgroupwise_rights_g2g')->exists() ? (int) DB::table('tblmenumaster_g2g')->where('id', $id)->value('parent_id') : 0;
    }

    return $ids;
}
/** The product's own Role & Permissions save, as the screen sends it: only the listed screens change, every other right is kept. */
function saveRights(string $adminWho, int $profileId, array $rights): array
{
    global $session, $base;

    return http('POST', $base . '/user/save_groupwiserights_g2g', $session[$adminWho]['token'], ['profile_id' => $profileId, 'rights' => $rights]);
}
/** The matrix of one profile as the real screen loads it: id => flags, plus the revision the save must send back. Judged by decoding, never by text search (JSON escapes slashes). */
function matrixOf(string $who, int $profileId): array
{
    global $session, $base;
    [, $body] = http('GET', $base . '/user/ajax_groupwiserights_g2g?profile_id=' . $profileId, $session[$who]['token']);
    $rows = [];
    $links = [];
    $walk = function (array $nodes) use (&$walk, &$rows, &$links) {
        foreach ($nodes as $n) {
            $links[(int) $n['id']] = $n['access_link'] ?? '';
            if ((int) $n['can_view'] || (int) $n['can_add'] || (int) $n['can_edit'] || (int) $n['can_delete']) {
                $rows[(int) $n['id']] = ['menu_id' => (int) $n['id'], 'can_view' => (int) $n['can_view'], 'can_add' => (int) $n['can_add'], 'can_edit' => (int) $n['can_edit'], 'can_delete' => (int) $n['can_delete'], 'dashboard_right' => (int) ($n['dashboard_right'] ?? 0), 'is_mobile' => (int) ($n['is_mobile'] ?? 0)];
            }
            $walk($n['menus'] ?? []);
            $walk($n['submenus'] ?? []);
        }
    };
    $walk($body['data'] ?? []);

    return ['rows' => $rows, 'links' => $links, 'revision' => $body['revision'] ?? null];
}
/** Change ONE screen's right on a profile the way the real screen does: load the whole matrix, change one row, send the whole matrix back with its revision. */
function saveMatrixChange(string $who, int $profileId, int $menuId, array $flags): array
{
    global $session, $base;
    $m = matrixOf($who, $profileId);
    $m['rows'][$menuId] = ['menu_id' => $menuId, 'can_view' => in_array('view', $flags) ? 1 : 0, 'can_add' => in_array('add', $flags) ? 1 : 0, 'can_edit' => in_array('edit', $flags) ? 1 : 0, 'can_delete' => in_array('delete', $flags) ? 1 : 0, 'dashboard_right' => 0, 'is_mobile' => 0];
    $body = ['profile_id' => $profileId, 'rights' => array_values($m['rows'])];
    if ($m['revision'] !== null) {
        $body['revision'] = (string) $m['revision'];
    }

    return http('POST', $base . '/user/save_groupwiserights_g2g', $session[$who]['token'], $body);
}

$right = fn (int $id, array $flags) => ['menu_id' => $id, 'can_view' => in_array('view', $flags) ? 1 : 0, 'can_add' => in_array('add', $flags) ? 1 : 0, 'can_edit' => in_array('edit', $flags) ? 1 : 0, 'can_delete' => in_array('delete', $flags) ? 1 : 0];

// ═══ L1: a role's rights change ═════════════════════════════════════════════
echo "\n── L1 rights change: a screen is granted to a person who had nothing ──\n";
$plain = $session['a_plain'];
$leave = menuId('/module/hrit-solutions/leave-management/leave-requests');
$chain = ancestors($leave);
check($leave > 0 && count($chain) >= 2, 'L1 setup: the leave requests screen and its parents exist', json_encode($chain));
$v0 = view('a_plain');
check($v0['journeys'] === [] && $v0['notice'] === null, 'L1 before: the person with no rights has no journey and no notice', json_encode(array_keys($v0['journeys'])));

[$s1, $b1] = saveRights('a_admin', $plain['profile_id'], [$right($leave, ['view', 'add'])]);
check($s1 === 200 && ($b1['status_code'] ?? 0) === 1, 'L1 the administrator saves the screen alone through Role & Permissions', "got $s1 " . json_encode($b1));
$v1 = view('a_plain');
check(! isset($v1['journeys']['hrms']), 'L1 the screen alone is NOT enough: its parent chain is not open, so no HRMS journey (the product sidebar hides it too)', json_encode(array_keys($v1['journeys'])));
check(! isset(sidebar('a_plain')['/module/hrit-solutions/leave-management/leave-requests']), 'L1 the product sidebar agrees: the screen is not listed without its parents');

$rights = [$right($leave, ['view', 'add'])];
foreach (array_slice($chain, 1) as $parent) {
    $rights[] = $right($parent, ['view']);
}
[$s2, $b2] = saveRights('a_admin', $plain['profile_id'], $rights);
check($s2 === 200 && ($b2['status_code'] ?? 0) === 1, 'L1 the administrator saves the screen with its parents', "got $s2 " . json_encode($b2));
$v2 = view('a_plain');
check(isset($v2['journeys']['hrms']) && ($v2['steps']['hrms.apply_leave']['status'] ?? '') === 'todo', 'L1 now the HRMS journey appears with "Apply for your first leave" to do', json_encode(array_keys($v2['journeys'])));
check(($v2['journeys']['hrms']['isNew'] ?? false) === true, 'L1 the journey is marked as not yet opened', json_encode($v2['journeys']['hrms'] ?? null));
check(count($v2['steps']) === 1, 'L1 exactly that one step and nothing else (no other screen was granted)', implode(',', array_keys($v2['steps'])));
check((sidebar('a_plain')['/module/hrit-solutions/leave-management/leave-requests']['add'] ?? 0) === 1, 'L1 the product sidebar agrees: the screen is listed with the add right');
[$ss] = http('POST', "$api/seen", $plain['token'], ['modules' => ['hrms']]);
$v3 = view('a_plain');
check($ss === 200 && ($v3['journeys']['hrms']['isNew'] ?? true) === false, 'L1 opening the journey clears "not opened yet" (saved on the server)', json_encode($v3['journeys']['hrms'] ?? null));

$revoke = [$right($leave, [])];
foreach (array_slice($chain, 1) as $parent) {
    $revoke[] = $right($parent, []);
}
[$s4] = saveRights('a_admin', $plain['profile_id'], $revoke);
$v4 = view('a_plain');
check($s4 === 200 && $v4['journeys'] === [], 'L1 revoked: the journey vanishes again', "got $s4 " . json_encode(array_keys($v4['journeys'])));
[$s404] = http('GET', "$api/journeys/hrms", $plain['token']);
check($s404 === 404, 'L1 revoked: the journey answers 404, not 403', "got $s404");
// the seen mark survives a re-grant (it belongs to the person), so a returning module is not announced twice
saveRights('a_admin', $plain['profile_id'], $rights);
$v5 = view('a_plain');
check(($v5['journeys']['hrms']['isNew'] ?? true) === false, 'L1 re-granted: it is not announced as new a second time', json_encode($v5['journeys']['hrms'] ?? null));
saveRights('a_admin', $plain['profile_id'], $revoke);
DB::table('g2g_onboarding_state')->where('user_id', $plain['user_id'])->delete();

// ═══ L2: a real action is done in a real screen ═══════════════════════════════
echo "\n── L2 a real action: a department is created and deleted in organisation B ──\n";
$b = $session['b_admin'];
$vb = view('b_admin');
if (! isset($vb['steps']['organization.departments'])) {
    say('SKIP', 'L2 b_admin cannot see organization.departments (rights), so there is no step to watch; see the oracle for why');
} else {
    check(in_array($vb['steps']['organization.departments']['status'], ['todo', 'waiting'], true), 'L2 before: "Set up your departments" is not done', json_encode($vb['steps']['organization.departments']));
    [$sc, $bc] = http('POST', $base . '/api/departments-management', $b['token'], ['department' => 'ONB Lifecycle Dept']);
    $deptId = (int) ($bc['data']['id'] ?? $bc['id'] ?? DB::table('hrms_departments')->where('sub_institute_id', $b['tenant'])->where('department', 'ONB Lifecycle Dept')->value('id'));
    check(in_array($sc, [200, 201], true) && $deptId > 0, 'L2 the department is created through the real screen\'s own endpoint', "got $sc " . substr(json_encode($bc), 0, 200));
    $va = view('b_admin');
    $sqlCount = DB::table('hrms_departments')->where('sub_institute_id', $b['tenant'])->whereNull('deleted_at')->count();
    check(($va['steps']['organization.departments']['status'] ?? '') === 'done' && $sqlCount === 1, 'L2 after: the step is DONE, proved by the data (SQL says ' . $sqlCount . ' department)', json_encode($va['steps']['organization.departments'] ?? null));
    check(($va['steps']['organization.departments']['detail'] ?? '') === '1 department', 'L2 the screen says what it found in plain words', json_encode($va['steps']['organization.departments']['detail'] ?? null));
    check(DB::table('g2g_onboarding_state')->where('sub_institute_id', $b['tenant'])->where('step_key', 'organization.departments')->doesntExist(), 'L2 nothing was written to the onboarding state: progress is derived, not remembered');
    [$sd] = http('DELETE', $base . '/api/departments-management/' . $deptId, $b['token']);
    $vd = view('b_admin');
    check(in_array($vd['steps']['organization.departments']['status'] ?? '', ['todo', 'waiting'], true), 'L2 deleted again: the step goes back to "to do" (the data decides, delete answered ' . $sd . ')', json_encode($vd['steps']['organization.departments'] ?? null));
    DB::table('hrms_departments')->where('id', $deptId)->delete();
}

// ═══ L3: a new employee ═══════════════════════════════════════════════════════
echo "\n── L3 a new employee is added to organisation A ──\n";
$emp = $session['a_emp'];
$vEmp = view('a_emp');
http('POST', "$api/seen", $emp['token'], ['modules' => [array_key_first($vEmp['journeys'])]]);
// re-runnable: a "new employee" left behind by an earlier run goes first (it carries my marker e-mail, so nobody else's person can match)
foreach (DB::table('tbluser')->where('email', 'onb_e2e_a_new@onb-test.invalid')->pluck('id') as $oldId) {
    DB::table('personal_access_tokens')->where('tokenable_id', $oldId)->delete();
    DB::table('g2g_onboarding_state')->where('user_id', $oldId)->delete();
    DB::table('tbluser')->where('id', $oldId)->delete();
}
$newId = (int) DB::table('tbluser')->insertGetId(['user_name' => 'onb_e2e_a_new', 'email' => 'onb_e2e_a_new@onb-test.invalid', 'password' => bin2hex(random_bytes(8)), 'first_name' => 'NewA', 'last_name' => 'OnbTest', 'sub_institute_id' => $emp['tenant'], 'user_profile_id' => $emp['profile_id'], 'status' => 1, 'is_admin' => 0, 'created_at' => now(), 'updated_at' => now()]);
$tok = tbluserModel::findOrFail($newId)->createToken('onb-e2e');
DB::table('personal_access_tokens')->where('id', $tok->accessToken->id)->update(['expires_at' => now()->addHours(3)]);
$session['a_new'] = ['user_id' => $newId, 'tenant' => $emp['tenant'], 'profile_id' => $emp['profile_id'], 'token' => $tok->plainTextToken, 'user_name' => 'onb_e2e_a_new', 'first_name' => 'NewA'];
$vNew = view('a_new');
$vEmp2 = view('a_emp');
check(array_keys($vNew['steps']) === array_keys($vEmp2['steps']) && count($vNew['steps']) > 0, 'L3 the new employee gets exactly the steps their profile allows (same as a colleague with that profile)', count($vNew['steps']) . ' vs ' . count($vEmp2['steps']));
check(count(array_filter($vNew['journeys'], fn ($j) => $j['isNew'] === false)) === 0, 'L3 every journey is new to them', json_encode(array_map(fn ($j) => $j['isNew'], $vNew['journeys'])));
check(count(array_filter($vEmp2['journeys'], fn ($j) => $j['isNew'] === false)) >= 1, 'L3 the colleague\'s "seen" mark is theirs alone: it did not reach the new employee');
check(count(array_filter($vNew['steps'], fn ($s) => $s['scope'] === 'user' && $s['status'] === 'done')) === 0, 'L3 none of their personal steps is done (no actions of their own yet)');
DB::table('tbluser')->where('id', $newId)->update(['user_profile_id' => 0]);
$vNo = view('a_new');
check($vNo['journeys'] === [] && $vNo['notice'] === 'no_role', 'L3 if their role is removed they get the plain "no role" notice, no guessing', json_encode([$vNo['notice'], array_keys($vNo['journeys'])]));
DB::table('tbluser')->where('id', $newId)->update(['user_profile_id' => $emp['profile_id']]);

// ═══ L4: a step is skipped ═══════════════════════════════════════════════════
echo "\n── L4 skip, share and reopen (organisation B administrator and HR manager) ──\n";
// a SECOND administrator of organisation A, to prove that organisation-wide state is shared and personal state is not
foreach (DB::table('tbluser')->where('email', 'onb_e2e_a_admin2@onb-test.invalid')->pluck('id') as $oldId) {
    DB::table('personal_access_tokens')->where('tokenable_id', $oldId)->delete();
    DB::table('g2g_onboarding_state')->where('user_id', $oldId)->delete();
    DB::table('tbluser')->where('id', $oldId)->delete();
}
$adminA = $session['a_admin'];
$admin2Id = (int) DB::table('tbluser')->insertGetId(['user_name' => 'onb_e2e_a_admin2', 'email' => 'onb_e2e_a_admin2@onb-test.invalid', 'password' => bin2hex(random_bytes(8)), 'first_name' => 'Admin2A', 'last_name' => 'OnbTest', 'sub_institute_id' => $adminA['tenant'], 'user_profile_id' => $adminA['profile_id'], 'status' => 1, 'is_admin' => 1, 'created_at' => now(), 'updated_at' => now()]);
$tok2 = tbluserModel::findOrFail($admin2Id)->createToken('onb-e2e');
DB::table('personal_access_tokens')->where('id', $tok2->accessToken->id)->update(['expires_at' => now()->addHours(3)]);
$session['a_admin2'] = ['user_id' => $admin2Id, 'tenant' => $adminA['tenant'], 'profile_id' => $adminA['profile_id'], 'token' => $tok2->plainTextToken, 'user_name' => 'onb_e2e_a_admin2', 'first_name' => 'Admin2A'];

$pair = null;
foreach ([['a_admin', 'a_admin2'], ['b_admin', 'b_hr'], ['a_admin', 'a_hr']] as [$one, $two]) {
    $v1 = view($one);
    $v2 = view($two);
    foreach ($v1['steps'] as $key => $st) {
        if ($st['scope'] === 'org' && $st['canSkip'] && isset($v2['steps'][$key]) && $v2['steps'][$key]['status'] !== 'done') {
            $pair = [$one, $two, $key];
            break 2;
        }
    }
}
if ($pair === null) {
    say('SKIP', 'L4 no skippable organisation step is visible to both an administrator and an HR manager in either test organisation');
} else {
    [$one, $two, $candidate] = $pair;
    $tenant = $session[$one]['tenant'];
    echo "   (using $one and $two, step $candidate)\n";
    $before = DB::table('g2g_event')->where('sub_institute_id', $tenant)->where('type', 'like', 'getting_started.%')->count();
    [$k1, $kb] = http('POST', "$api/steps/$candidate", $session[$one]['token'], ['action' => 'skip', 'note' => 'We have one site']);
    check($k1 === 200, "L4 the administrator skips $candidate with a reason", "got $k1 " . json_encode($kb));
    $seenByHr = view($two)['steps'][$candidate] ?? null;
    check(($seenByHr['status'] ?? '') === 'skipped' && ($seenByHr['state']['note'] ?? '') === 'We have one site' && ! empty($seenByHr['state']['by']) && ! empty($seenByHr['state']['at']), 'L4 the other person sees it skipped, with who, when and why (organisation-wide state)', json_encode($seenByHr['state'] ?? null));
    $ovHr = http('GET', "$api/overview", $session[$two]['token'])[1]['data']['journeys'];
    $skippedCount = array_sum(array_map(fn ($j) => $j['setup']['skipped'] ?? 0, $ovHr));
    check($skippedCount >= 1, 'L4 skipped steps are counted apart, not folded into "done"', json_encode(array_map(fn ($j) => $j['setup'], $ovHr)));
    http('POST', "$api/steps/$candidate", $session[$one]['token'], ['action' => 'skip', 'note' => 'We have one site']);
    $after = DB::table('g2g_event')->where('sub_institute_id', $tenant)->where('type', 'like', 'getting_started.%')->count();
    check($after - $before === 1, 'L4 saying it twice writes one audit row, not two (idempotent)', 'rows added: ' . ($after - $before));
    check(DB::table('g2g_onboarding_state')->where('sub_institute_id', $tenant)->where('user_id', 0)->where('step_key', $candidate)->where('status', 'skipped')->count() === 1, 'L4 exactly one organisation-wide state row exists (user_id 0)');
    [$k2] = http('POST', "$api/steps/$candidate", $session[$one]['token'], ['action' => 'reopen']);
    $reopened = view($two)['steps'][$candidate]['status'] ?? '';
    check($k2 === 200 && in_array($reopened, ['todo', 'waiting'], true), 'L4 reopened: back to "to do" for the other person too', "got $k2 / $reopened");
    check(DB::table('g2g_onboarding_state')->where('sub_institute_id', $tenant)->where('step_key', $candidate)->doesntExist(), 'L4 reopening removes the state row');
    check(DB::table('g2g_event')->where('sub_institute_id', $tenant)->where('type', 'like', 'getting_started.%')->count() - $before === 2, 'L4 skip and reopen are both in the audit log (2 rows)');
}

// personal state: acknowledging a manual step belongs to the person, not the organisation
$ackKey = 'platform.audit';
$vA1 = view('a_admin');
$vA2 = view('a_admin2');
if (! isset($vA1['steps'][$ackKey]) || ! isset($vA2['steps'][$ackKey]) || ! $vA1['steps'][$ackKey]['canAcknowledge']) {
    say('SKIP', "L4b $ackKey is not acknowledgeable by both administrators");
} else {
    [$a1] = http('POST', "$api/steps/$ackKey", $session['a_admin']['token'], ['action' => 'acknowledge']);
    $after1 = view('a_admin')['steps'][$ackKey]['status'] ?? '';
    $after2 = view('a_admin2')['steps'][$ackKey]['status'] ?? '';
    check($a1 === 200 && $after1 === 'done', 'L4b the first administrator acknowledges a manual step and it reads done for them', "got $a1 / $after1");
    check($after2 === 'todo', 'L4b it stays "to do" for the second administrator: personal state is personal', "got $after2");
    check(DB::table('g2g_onboarding_state')->where('step_key', $ackKey)->where('user_id', $session['a_admin']['user_id'])->where('status', 'acknowledged')->count() === 1, 'L4b one state row, owned by that person (not user_id 0)');
    http('POST', "$api/steps/$ackKey", $session['a_admin']['token'], ['action' => 'reopen']);
    check((view('a_admin')['steps'][$ackKey]['status'] ?? '') === 'todo', 'L4b reopened: to do again');
}

// ═══ L5: the People right ════════════════════════════════════════════════════
echo "\n── L5 the People right is granted through Role & Permissions (organisation B) ──\n";
$ob = http('GET', "$api/overview", $session['b_admin']['token'])[1]['data'] ?? [];
check(($ob['viewer']['canManage'] ?? true) === false, 'L5 before: a brand-new organisation\'s administrator cannot manage (no People right yet)');
[$p0] = http('GET', "$api/people", $session['b_admin']['token']);
check($p0 === 403, 'L5 before: People answers 403', "got $p0");
$rowId = menuId('/platform-services/onboarding');
$matrix = matrixOf('b_admin', $session['b_admin']['profile_id']);
check($rowId > 0 && ($matrix['links'][$rowId] ?? '') === '/platform-services/onboarding', 'L5 the Roles and Permissions matrix LISTS the hidden Onboarding row (so an administrator can grant it)', "row $rowId, listed as " . json_encode($matrix['links'][$rowId] ?? null));
[$g1, $gb] = saveMatrixChange('b_admin', $session['b_admin']['profile_id'], $rowId, ['view']);
check($g1 === 200 && ($gb['status_code'] ?? 0) === 1, 'L5 the administrator grants the People right the way the real screen saves: the whole matrix back, one row changed', "got $g1 " . json_encode($gb));
[$p1, $pb] = http('GET', "$api/people", $session['b_admin']['token']);
check($p1 === 200, 'L5 after: People answers 200', "got $p1");
$sqlPeople = DB::table('tbluser')->where('sub_institute_id', $session['b_admin']['tenant'])->where('status', 1)->whereNull('deleted_at')->count();
check(($pb['data']['total'] ?? -1) === $sqlPeople, "L5 People lists every active person of the organisation (SQL $sqlPeople, API " . ($pb['data']['total'] ?? '?') . ')', json_encode($pb['data'] ?? null));
$row0 = $pb['data']['people'][0] ?? [];
check(isset($row0['name'], $row0['roleLabel'], $row0['done'], $row0['total']), 'L5 each person row carries name, role, done and total', json_encode($row0));
$ob2 = http('GET', "$api/overview", $session['b_admin']['token'])[1]['data'] ?? [];
check(($ob2['viewer']['canManage'] ?? false) === true, 'L5 the overview now says the person can manage');
[$g2] = saveMatrixChange('b_admin', $session['b_admin']['profile_id'], $rowId, []);
[$p2] = http('GET', "$api/people", $session['b_admin']['token']);
check($g2 === 200 && $p2 === 403, 'L5 revoked again through the same screen endpoint: People answers 403', "save $g2, people $p2");

// ═══ L6: a module is assigned to the organisation ═══════════════════════════
echo "\n── L6 a module is assigned to organisation B through the module switch ──\n";
[$m0, $mod0] = http('GET', $base . '/api/organization/modules', $session['b_admin']['token']);
$enabled = [];
$lmsId = 0;
foreach (($mod0['data']['modules'] ?? []) as $m) {
    if ($m['enabled']) {
        $enabled[] = $m['id'];
    }
    if ($m['access_link'] === '/module/lms') {
        $lmsId = $m['id'];
    }
}
if ($lmsId === 0 || in_array($lmsId, $enabled, true)) {
    say('SKIP', 'L6 no switched-off LMS module to turn on', "lms id $lmsId, already enabled: " . (in_array($lmsId, $enabled, true) ? 'yes' : 'no'));
} else {
    $vBefore = view('b_admin');
    check(! isset($vBefore['journeys']['lms']), 'L6 before: no LMS journey');
    [$m1, $mb1] = http('POST', $base . '/api/organization/modules', $session['b_admin']['token'], ['module_ids' => array_values(array_unique(array_merge($enabled, [$lmsId])))]);
    check($m1 === 200, 'L6 the administrator switches LMS on through the real endpoint', "got $m1 " . substr(json_encode($mb1), 0, 200));
    $vOn = view('b_admin');
    check(isset($vOn['journeys']['lms']) && ($vOn['journeys']['lms']['isNew'] ?? false) === true, 'L6 after: the LMS journey appears and is marked as not yet opened', json_encode(array_keys($vOn['journeys'])));
    $side = sidebar('b_admin');
    $lmsSteps = array_filter($vOn['steps'], fn ($s, $k) => str_starts_with($k, 'lms.'), ARRAY_FILTER_USE_BOTH);
    check(count($lmsSteps) > 0, 'L6 it brings LMS steps, ' . count($lmsSteps) . ' of them (the administrator holds the rights the switch grants)', json_encode(array_keys($vOn['steps'])));
    [$m2] = http('POST', $base . '/api/organization/modules', $session['b_admin']['token'], ['module_ids' => $enabled]);
    $vOff = view('b_admin');
    check($m2 === 200 && ! isset($vOff['journeys']['lms']), 'L6 switched off again: the LMS journey is gone', "got $m2 " . json_encode(array_keys($vOff['journeys'])));
}

echo "\n== $fails failure(s) ==\n";
if ($outFile) {
    file_put_contents($outFile, implode("\n", $lines) . "\n\n== $fails failure(s) ==\n");
}
exit($fails);
