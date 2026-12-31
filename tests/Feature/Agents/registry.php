<?php

// php tests/Feature/Agents/registry.php : every module is wired up completely, and the browser allows exactly its changes. No figures, no model, no names.
require __DIR__.'/boot.php';

use App\Support\Agents\Modules;
use App\Support\Agents\Scope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$sets = require __DIR__.'/questions.php';
$links = DB::table('tblmenumaster_g2g')->where('status', 1)->pluck('access_link')->map(fn ($l) => Scope::link((string) $l))->flip()->all();
$keys = $tools = $writes = [];
foreach (Modules::ALL as $m) {
    $name = $m::TITLE;
    $defined = array_map(fn ($d) => $d['function']['name'], $m::definitions());
    check("{$name}: every tool has a label and a method", ! array_diff($defined, array_keys($m::LABELS)) && ! array_diff(array_keys($m::LABELS), $defined) && ! array_filter($defined, fn ($t) => ! method_exists($m, lcfirst(str_replace('_', '', ucwords($t, '_'))))));
    check("{$name}: changes and the one-person tool are its own", ! array_diff([...$m::ACTIONS, ...($m::PERSON ? [$m::PERSON] : [])], $defined) && ($m::ACTIONS === [] || defined($m.'::WRITES')));
    $lost = array_filter(array_keys($m::PAGES), fn ($l) => ! isset($links[Scope::link($l)]));
    check("{$name}: every page it names is in the ERP's menu", ! $lost, implode(', ', $lost));
    $asks = (new ReflectionClassConstant($m, 'ASKS'))->getValue();
    check("{$name}: words, about and records are there, and its expressions are valid", $m::WORDS !== '' && $m::ABOUT !== '' && $m::RECORDS !== '' && ! array_diff(array_keys($asks), $defined) && ! array_filter([$m::WORDS, $m::WEAK ?: 'x', ...array_values($asks), ...array_values((new ReflectionClassConstant($m, 'STATES'))->getValue())], fn ($e) => @preg_match('/(?:'.$e.')/iu', '') === false));
    $asked = array_column($sets[$m::KEY]['ask'] ?? [], 0);
    $lost = array_filter($asked, fn ($q) => ($named = Modules::named(str_replace('@name', 'Xyzab', $q))) && ! in_array($m, $named, true));
    check("{$name}: twenty real questions, none taken by another module", count($asked) >= 20 && ! $lost, implode(', ', $lost));
    $size = strlen(json_encode([$m::definitions(), $m::guidance()]));
    check("{$name}: small enough for the offline model", $size < 9000, round($size / 1000, 1).' kB');
    $keys[] = $m::KEY;
    array_push($tools, ...$defined);
    $writes += defined($m.'::WRITES') ? constant($m.'::WRITES') : [];
}
check('Keys and tool names are used once', count($keys) === count(array_unique($keys)) && count($tools) === count(array_unique($tools)));

// every change goes to an endpoint the ERP really has, behind its own sign-in check
$open = $missing = [];
foreach ($writes as $action => [$method, $path]) {
    try {
        app('router')->getRoutes()->match(Request::create('/api/'.str_replace('{id}', '0', $path), $method));
        // signed out, with nothing in it, on a read-only connection
        in_array(erp(str_replace('{id}', '0', $path), $method)[0], [401, 403], true) || $open[] = $action;
    } catch (Throwable) {
        $missing[] = $action;
    }
}
check('Every change has its endpoint in the ERP', ! $missing, $missing ? implode(', ', $missing) : count($writes).' changes');
check('Every one of them asks for a sign-in', ! $open, implode(', ', $open));
// the browser's allow-list for this ERP is exactly the changes the modules prepare
$file = dirname(__DIR__, 5).'/next/hyper_agents/lib/actions/g2g.ts';
if (is_file($file)) {
    preg_match_all('/^\s*(\w+): \{ method: "(\w+)", path: "([^"]+)" \}/m', (string) file_get_contents($file), $found, PREG_SET_ORDER);
    $allowed = array_combine(array_column($found, 1), array_map(fn ($a) => $a[2].' '.$a[3], $found));
    $want = array_map(fn ($w) => implode(' ', $w), $writes);
    ksort($allowed);
    ksort($want);
    check('The browser allows exactly the changes the modules prepare', $allowed === $want, count($allowed).' changes');
} else {
    echo "SKIP  hyper_agents has no lib/actions/g2g.ts: its allow-list was not compared\n";
}

foreach (['agents', 'agents/bootstrap', 'agents/models'] as $path) {
    check("Signed out: {$path} is refused", erp('v1/'.$path)[0] === 401);
}
check('Signed out: the chat is refused', chat('hi')['status'] === 401);
$roles = ['administrator', 'hr_manager', 'hr_executive', 'reporting_manager', 'department_head', 'executive', 'auditor', 'recruiter', 'employee'];
foreach ($roles as $role) {
    actAs($id = someone(7, $role));
    [$status, $list] = erp('v1/agents');
    $shown = [];
    foreach ($list['modules'] ?? [] as $module) {
        $shown = [...$shown, ...array_keys($module['tools']), ...array_keys($module['changes'])];
    }
    // what is offered is what may be used, and every ready-made agent's question is one that is answered
    $refused = array_filter($shown, fn ($t) => $t !== 'erp_help' && ! Modules::of($t)::may(scope(), $t));
    $lost = array_filter(array_merge([], ...array_map(fn ($a) => $a['prompts'], array_merge([], ...array_column($list['modules'], 'agents')))), fn ($q) => ! Modules::named($q));
    check("Role {$role}: offered only what it may use", $status === 200 && $shown && ! $refused && ! $lost, count($shown).' tools');
}
[$status, $first] = erp('v1/agents/bootstrap');
check('Another organisation or year in the address changes nothing', erp('v1/agents/bootstrap', 'GET', ['sub_institute_id' => 3, 'org_id' => 3, 'syear' => 2017, 'user_id' => 1])[1] === $first && $first['instituteId'] === 7);
check('A year that is not the organisation\'s own is replaced', erp('v1/agents/bootstrap', 'GET', [], ['X-Academic-Year' => 1999])[1]['syear'] === $first['syear']);
if ($folder = getenv('AGENT_SAMPLES')) { // the list the browser gets, for hyper_agents/tests/browser.mjs
    actAs(someone(7, 'administrator'));
    @mkdir($folder, 0775, true);
    file_put_contents($folder.'/modules.json', json_encode(erp('v1/agents')[1]['modules'], JSON_UNESCAPED_UNICODE));
}
finish('registry');
