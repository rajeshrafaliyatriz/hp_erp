<?php
/**
 * LEAD: the independent verification of Platform Services > Onboarding, API level (21 Dec 2026). DEV database + a REAL HTTP server (php artisan serve on a port of my own).
 *
 *   php Docs/platform-services/onboarding/_evidence/lead/onb_oracle.php <session-file.json> <base-url, e.g. http://127.0.0.1:8070> [--out=<file>]
 *
 * Nothing here calls the engine's decision code (RightsGate, MenuRight, StepEvaluator, the proofs). The catalogue is read as DATA (step key, gate link, right, audience). Three
 * independent oracles judge the HTTP answers:
 *   P1  the SIDEBAR endpoint (the product's own menu code, `GET /user/ajax_sidebar_menu_g2g`) says which screens a person holds view/add/edit on;
 *   P2  hand-written SQL on tblmenumaster_g2g + tblgroupwise_rights_g2g re-derives the visibility rule from CONTRACT.md section 2;
 *   D   hand-written SQL counts re-derive "done" for a handful of steps in the two sentinel organisations.
 * Plus an attack matrix (refusals). Every line prints PASS or FAIL; the exit code is the number of failures. Tokens are read from the session file and never printed.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$sessionFile = $argv[1] ?? null;
$base = rtrim($argv[2] ?? '', '/');
if (! $sessionFile || ! $base || ! is_file($sessionFile)) {
    fwrite(STDERR, "usage: php onb_oracle.php <session-file.json> <base-url> [--out=file]\n");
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

/** @return array{0:int,1:?array,2:string} status, decoded body, raw body */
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

// ── the catalogue as DATA ────────────────────────────────────────────────────
$steps = [];
foreach (CatalogueRegistry::default()->steps() as $s) {
    $steps[$s->key] = ['journey' => $s->module(), 'right' => $s->gate->right, 'link' => $s->gate->link, 'audience' => $s->audience, 'kind' => $s->kind, 'scope' => $s->scope, 'skippable' => $s->skippable, 'derived' => $s->isDerived()];
}
$modules = array_values(array_unique(array_column($steps, 'journey')));
echo count($steps), " steps in ", count($modules), " journeys: ", implode(', ', $modules), "\n";

function isAnchor(string $link): bool
{
    return str_starts_with($link, '/platform-services/') || in_array($link, ['/platform-services', '/settings?s=audit', '/documents'], true);
}

/** The profile's right on one menu row: the stamped row wins over a legacy one; an individual deny refuses. */
function holds(int $profile, int $menuId, int $tenant, string $right): bool
{
    $rights = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->where('menu_id', $menuId)->get();
    $row = $rights->first(fn ($r) => (string) $r->sub_institute_id === (string) $tenant) ?? $rights->first();
    $col = 'can_' . $right;
    $ind = 'right_' . $right;

    return $row && (int) $row->$col === 1 && (! property_exists($row, $ind) || $row->$ind !== 'deny');
}

/** The row itself and every ancestor up to parent_id 0: status 1, not deleted, visible to the tenant, viewable by the profile. No loop, a missing parent breaks the chain. */
function chainOpen(int $menuId, int $profile, int $tenant): bool
{
    $seen = [];
    $id = $menuId;
    while (true) {
        if (isset($seen[$id])) {
            return false;
        }
        $seen[$id] = true;
        $row = DB::selectOne(
            "SELECT id, parent_id FROM tblmenumaster_g2g WHERE id = ? AND deleted_at IS NULL AND status = 1 AND (sub_institute_id IS NULL OR sub_institute_id = '' OR FIND_IN_SET(?, sub_institute_id))",
            [$id, $tenant]
        );
        if (! $row || ! holds($profile, $id, $tenant, 'view')) {
            return false;
        }
        if ($row->parent_id === null) {
            return false;
        }
        if ((int) $row->parent_id === 0) {
            return true;
        }
        $id = (int) $row->parent_id;
    }
}

/** P2: the rule of CONTRACT section 2, from raw SQL. */
function expectedSteps(int $userId, array $steps): array
{
    $user = DB::table('tbluser')->where('id', $userId)->first();
    $tenant = (int) $user->sub_institute_id;
    $profile = (int) $user->user_profile_id;
    $role = $profile > 0 ? DB::table('tbluserprofilemaster')->where('id', $profile)->value('role_key') : null;
    if ($profile <= 0 || $role === null) {
        return [];
    }
    $out = [];
    foreach ($steps as $key => $s) {
        if (! in_array('*', $s['audience'], true) && ! in_array($role, $s['audience'], true)) {
            continue;
        }
        $rows = DB::select(
            "SELECT id FROM tblmenumaster_g2g WHERE access_link = ? AND deleted_at IS NULL AND (status = 1 OR ?) AND (sub_institute_id IS NULL OR sub_institute_id = '' OR FIND_IN_SET(?, sub_institute_id))",
            [$s['link'], isAnchor($s['link']) ? 1 : 0, $tenant]
        );
        foreach ($rows as $menu) {
            if (! holds($profile, (int) $menu->id, $tenant, $s['right'])) {
                continue;
            }
            // CONTRACT section 2: a screen outside the hidden anchors is reachable only through a chain of switched-on, tenant-visible, viewable parents (what the sidebar does).
            if (isAnchor($s['link']) || chainOpen((int) $menu->id, $profile, $tenant)) {
                $out[$key] = true;
                break;
            }
        }
    }

    return $out;
}

/** P1: every node of the product's own sidebar, link => [can_view, can_add, can_edit]. */
function sidebarRights(string $base, string $token): array
{
    [$st, $body] = http('GET', $base . '/user/ajax_sidebar_menu_g2g', $token);
    if ($st !== 200 || ! is_array($body)) {
        return [];
    }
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

$api = $base . '/api/platform/onboarding';
$report = ['people' => []];

foreach ($session as $who => $p) {
    $token = $p['token'];
    echo "\n── $who (tenant {$p['tenant']}, profile {$p['profile_id']}) ──\n";

    [$st, $ov] = http('GET', "$api/overview", $token);
    if ($who === 'a_off') {
        // A switched-off account (tbluser.status = 0) must not be able to use the API at all, onboarding included.
        check($st === 401, "$who (switched off) is refused: overview answers 401", "got $st");
        continue;
    }
    check($st === 200, "$who overview answers 200", "got $st");
    if ($st !== 200) {
        continue;
    }
    $data = $ov['data'] ?? [];
    $returned = [];
    foreach (($data['journeys'] ?? []) as $j) {
        [$st2, $jb] = http('GET', "$api/journeys/" . $j['module'], $token);
        check($st2 === 200, "$who journey {$j['module']} answers 200", "got $st2");
        foreach (($jb['data']['steps'] ?? []) as $s) {
            $returned[$s['key']] = $s;
        }
    }
    $report['people'][$who] = ['journeys' => array_column($data['journeys'] ?? [], 'module'), 'steps' => count($returned), 'notice' => $data['viewer']['notice'] ?? null, 'role' => $data['viewer']['role'] ?? null, 'canManage' => $data['viewer']['canManage'] ?? null];
    echo "   role=", $data['viewer']['role'] ?? 'null', " canManage=", json_encode($data['viewer']['canManage'] ?? null), " journeys=", implode(',', array_column($data['journeys'] ?? [], 'module')), " steps=", count($returned), " notice=", json_encode($data['viewer']['notice'] ?? null), "\n";

    // P2: raw SQL says exactly which steps this person may see.
    $expected = expectedSteps((int) $p['user_id'], $steps);
    $extra = array_values(array_diff(array_keys($returned), array_keys($expected)));
    $missing = array_values(array_diff(array_keys($expected), array_keys($returned)));
    check($extra === [], "$who P2: nothing is shown that the rights SQL does not allow", 'EXTRA ' . implode(',', $extra));
    check($missing === [], "$who P2: nothing the rights SQL allows is missing", 'MISSING ' . implode(',', $missing));

    // P1: the product's own sidebar.
    $side = sidebarRights($base, $token);
    $bad = [];
    $absent = [];
    foreach ($steps as $key => $s) {
        if (isAnchor($s['link'])) {
            continue;
        }
        $audienceOk = in_array('*', $s['audience'], true) || in_array($data['viewer']['role'] ?? '', $s['audience'], true);
        $sidebarSays = $audienceOk && (($side[$s['link']][$s['right']] ?? 0) === 1);
        if (isset($returned[$key]) && ! $sidebarSays) {
            $bad[] = $key;
        }
        if (! isset($returned[$key]) && $sidebarSays) {
            $absent[] = $key;
        }
    }
    check($bad === [], "$who P1: every step shown is a screen the sidebar grants (right included)", 'SHOWN-BUT-NOT-IN-SIDEBAR ' . implode(',', $bad));
    check($absent === [], "$who P1: every sidebar-granted screen of the audience has its step", 'SIDEBAR-GRANTS-BUT-HIDDEN ' . implode(',', $absent));

    // Nothing about a journey the person may not see: its endpoint is a 404, not a 403 and not an empty 200.
    foreach ($modules as $m) {
        if (! in_array($m, array_column($data['journeys'] ?? [], 'module'), true)) {
            [$s404, $b404, $raw404] = http('GET', "$api/journeys/$m", $token);
            check($s404 === 404, "$who hidden journey $m answers 404", "got $s404");
            check(! str_contains($raw404, '"steps"'), "$who hidden journey $m leaks no steps", 'body had steps');
        }
    }

    // The overview and the journey endpoint agree on the numbers.
    foreach (($data['journeys'] ?? []) as $j) {
        [, $jb] = http('GET', "$api/journeys/" . $j['module'], $token);
        $st = $jb['data']['steps'] ?? [];
        $setup = array_filter($st, fn ($x) => $x['scope'] === 'org');
        $mine = array_filter($st, fn ($x) => $x['scope'] === 'user');
        $count = fn (array $group, string $status) => count(array_filter($group, fn ($x) => $x['status'] === $status));
        check(
            ($j['setup']['done'] ?? -1) === $count($setup, 'done') && ($j['setup']['skipped'] ?? -1) === $count($setup, 'skipped') && ($j['setup']['total'] ?? -1) === count($setup) - $count($setup, 'skipped'),
            "$who {$j['module']} overview.setup agrees with the step list (scope org)",
            json_encode($j['setup'] ?? null) . ' vs done=' . $count($setup, 'done') . ' total=' . count($setup)
        );
        check(
            ($j['mine']['done'] ?? -1) === $count($mine, 'done') && ($j['mine']['total'] ?? -1) === count($mine) - $count($mine, 'skipped'),
            "$who {$j['module']} overview.mine agrees with the step list (scope user)",
            json_encode($j['mine'] ?? null)
        );
    }
}

// ── D: data oracle, hand-written SQL, sentinel organisations only ─────────────
echo "\n── D: data oracle ──\n";
$byTenant = [];
foreach ($session as $who => $p) {
    $byTenant[$p['tenant']][] = $who;
}
$answer = function (string $who, string $key) use ($session, $api) {
    [, $o] = http('GET', "$api/overview", $session[$who]['token']);
    foreach (($o['data']['journeys'] ?? []) as $j) {
        [, $jb] = http('GET', "$api/journeys/" . $j['module'], $session[$who]['token']);
        foreach (($jb['data']['steps'] ?? []) as $s) {
            if ($s['key'] === $key) {
                return $s;
            }
        }
    }

    return null;
};
foreach ($byTenant as $tenant => $whos) {
    $admin = array_values(array_filter($whos, fn ($w) => str_ends_with($w, '_admin')))[0] ?? null;
    if (! $admin) {
        continue;
    }
    $sqlDepartments = DB::table('hrms_departments')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->count();
    $sqlPeople = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->when(Schema::hasColumn('tbluser', 'group_home_user_id'), fn ($q) => $q->whereNull('group_home_user_id'))->count();
    $org = DB::table('org_details')->where('sub_institute_id', $tenant)->first();
    $sqlProfileDone = $org && trim((string) $org->legal_name) !== '' && trim((string) $org->registered_address) !== '' && trim((string) $org->industry) !== '';
    $sqlRoles = DB::table('tbluserprofilemaster')->where('sub_institute_id', $tenant)->whereNotNull('role_key')->where('role_key', '!=', '')->whereNull('deleted_at')->distinct()->count('role_key');
    $expect = [
        'organization.departments' => $sqlDepartments >= 1,
        'organization.people' => $sqlPeople >= 2,
        'organization.profile' => $sqlProfileDone,
        'organization.roles' => $sqlRoles >= 9,
    ];
    foreach ($expect as $key => $done) {
        $s = $answer($admin, $key);
        if ($s === null) {
            say('SKIP', "tenant $tenant $key: the administrator cannot see this step (P2 above proved that is right), so there is nothing to compare");
            continue;
        }
        check(($s['status'] === 'done') === $done, "tenant $tenant $key: API says " . $s['status'] . ", SQL says " . ($done ? 'done' : 'not done'), json_encode($s));
    }
    echo "   tenant $tenant: SQL departments=$sqlDepartments people=$sqlPeople roles=$sqlRoles profileDone=" . ($sqlProfileDone ? 'yes' : 'no') . "\n";
}

// ── attack matrix ────────────────────────────────────────────────────────────
echo "\n── attack matrix ──\n";
[$s0] = http('GET', "$api/overview", null);
check($s0 === 401, 'no token: overview answers 401', "got $s0");
[$s1] = http('GET', "$api/overview", 'not-a-real-token');
check($s1 === 401, 'a made-up token answers 401', "got $s1");
foreach ($session as $who => $p) {
    if ($who === 'a_off') {
        continue;
    }
    $token = $p['token'];
    [$sp, $bp] = http('GET', "$api/people", $token);
    // a_admin's rights were COPIED from an existing administrator profile, which the migration granted the hidden People right. b_admin belongs to an organisation made by the
    // real provisioner AFTER that migration, so it starts without the right (the same as every other Platform Services row): 403 until an administrator grants it in Role &
    // Permissions (the lifecycle script does exactly that and expects 200 afterwards).
    $isAdmin = $who === 'a_admin';
    check($isAdmin ? $sp === 200 : $sp === 403, "$who people: " . ($isAdmin ? '200 for the administrator who holds the right' : '403 for everyone who does not hold the right'), "got $sp");
    if ($isAdmin && $sp === 200) {
        $tenantOfRows = array_unique(array_map(fn ($r) => (int) DB::table('tbluser')->where('id', $r['id'])->value('sub_institute_id'), $bp['data']['people'] ?? []));
        check($tenantOfRows === [] || $tenantOfRows === [(int) $p['tenant']], "$who people lists only their own organisation", json_encode($tenantOfRows));
        $names = array_column($bp['data']['people'] ?? [], 'id');
        $off = $session['a_off']['user_id'] ?? 0;
        check(! in_array($off, $names, true), "$who people leaves the switched-off person out", 'a_off listed');
    }
    [$sx] = http('POST', "$api/steps/nothing.such_step", $token, ['action' => 'skip']);
    check($sx === 404, "$who skip of an unknown step is 404", "got $sx");
    [$sy] = http('POST', "$api/seen", $token, ['modules' => 'hrms']);
    check($sy === 422, "$who seen with a bad body is 422", "got $sy");
}
// a derived step cannot be completed by hand, a step the person cannot see answers like an unknown one
if (isset($session['a_admin'])) {
    $derivedKey = null;
    [, $ovA] = http('GET', "$api/overview", $session['a_admin']['token']);
    foreach (($ovA['data']['journeys'] ?? []) as $j) {
        [, $jbA] = http('GET', "$api/journeys/" . $j['module'], $session['a_admin']['token']);
        foreach (($jbA['data']['steps'] ?? []) as $x) {
            if (! $x['canAcknowledge'] && ! $x['canSkip'] && $x['status'] === 'todo') {
                $derivedKey = $x['key'];
                break 2;
            }
        }
    }
    [$sd, $bd] = http('POST', "$api/steps/" . ($derivedKey ?? 'none'), $session['a_admin']['token'], ['action' => 'acknowledge']);
    check($derivedKey !== null && $sd === 422, "acknowledging the derived step $derivedKey is 422", "got $sd " . json_encode($bd));
}
if (isset($session['a_emp'])) {
    [$sh, $bh, $rawh] = http('POST', "$api/steps/hrms.leave_types", $session['a_emp']['token'], ['action' => 'skip']);
    [$su, $bu, $rawu] = http('POST', "$api/steps/nothing.such_step", $session['a_emp']['token'], ['action' => 'skip']);
    check($sh === 404 && $sh === $su && ($bh['message'] ?? '') === ($bu['message'] ?? ''), 'a step the employee cannot see answers exactly like an unknown step', "hidden=$sh unknown=$su");
}
if (isset($session['b_admin'], $session['a_admin'])) {
    // an administrator of one organisation never gets another's data: B's overview must not contain A's numbers or names.
    [, $ob] = http('GET', "$api/people", $session['b_admin']['token']);
    $namesB = json_encode($ob['data']['people'] ?? []);
    check(! str_contains($namesB, 'AdminA') && ! str_contains($namesB, 'SalesA'), 'organisation B people never name organisation A people', $namesB);
}

echo "\n== $fails failure(s) ==\n";
if ($outFile) {
    file_put_contents($outFile, implode("\n", $lines) . "\n\n== $fails failure(s) ==\n");
}
exit($fails);
