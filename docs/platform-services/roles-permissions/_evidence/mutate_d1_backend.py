"""Mutation proof for D1 (menu rights on the write routes, shadow and enforce): put each lost safeguard back, one at a time, expect the tests to go red,
and always restore every file byte for byte.

    python Docs/platform-services/roles-permissions/_evidence/mutate_d1_backend.py [D1 D5 ...]

A mutation is a list of edits, because the engine protects some things twice (the service and the middleware each catch an error): removing one layer alone proves nothing.
"""
import hashlib
import os
import re
import subprocess
import sys

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
TESTS = ['tests/Feature/MenuRightsEnforcementTest.php', 'tests/Feature/MenuRightsEnforcementRulesTest.php']

SERVICE = 'app/Support/MenuRightsEnforcement.php'
MIDDLEWARE = 'app/Http/Middleware/EnforceMenuRights.php'
REPORT = 'app/Console/Commands/MenuRightsShadowReport.php'
BOOT = 'bootstrap/app.php'
CONFIG = 'config/menu_rights_enforcement.php'

MUTATIONS = [
    ('D1 the middleware is not registered', [(BOOT,
        "        $middleware->append(\\App\\Http\\Middleware\\EnforceMenuRights::class);",
        "        // $middleware->append(\\App\\Http\\Middleware\\EnforceMenuRights::class);")]),
    ('D2 shadow refuses (a refusal is enforced whatever the mode)', [(MIDDLEWARE,
        "if ($refusal !== null && $mode === MenuRightsEnforcement::ENFORCE) {", "if ($refusal !== null) {")]),
    ('D3 enforce never refuses', [(MIDDLEWARE,
        "if ($refusal !== null && $mode === MenuRightsEnforcement::ENFORCE) {", "if (false) {")]),
    ('D4 a mistyped mode enforces instead of measuring', [(SERVICE,
        "return in_array($mode, [self::OFF, self::ENFORCE], true) ? $mode : self::SHADOW;", "return in_array($mode, [self::OFF], true) ? $mode : self::ENFORCE;")]),
    ('D5 an administrator is judged like anyone else', [(SERVICE,
        "if ((bool) config('menu_rights_enforcement.administrator_bypass', true) && RolePolicy::isAdministratorUser($identity['user'])) {", "if (false) {")]),
    ('D6 a rule whose menu row is missing refuses', [(SERVICE,
        "        if ($menuIds === []) {\n            return null;   // no menu row to ask: a missing row is never a reason to refuse\n        }\n", "")]),
    ('D7 a POST needs Add only (a role that may Edit is refused a save)', [(SERVICE,
        "'POST' => ['add', 'edit']", "'POST' => ['add']")]),
    ('D8 a DELETE needs Edit instead of Delete', [(SERVICE,
        "'DELETE' => ['delete']", "'DELETE' => ['edit']")]),
    ('D9 self-service paths are judged', [(SERVICE,
        "if (self::matchesAny($request, (array) ($rule['except'] ?? []))) {", "if (false) {")]),
    ('D10 the hold list no longer holds a rule in shadow', [(SERVICE,
        "if (in_array($rule, self::names('hold_rules'), true)) {", "if (false) {")]),
    ('D11 the enforce list no longer enforces a rule', [(SERVICE,
        "if (in_array($rule, self::names('enforce_rules'), true)) {", "if (false) {")]),
    ('D12 a refusal in shadow is never written to the log', [(MIDDLEWARE,
        "$succeeded ? $pending['refusal'] : null,", "null,")]),
    ('D13 a request that failed is counted as a refusal', [(MIDDLEWARE,
        "$succeeded ? $pending['refusal'] : null,", "$pending['refusal'],")]),
    ('D14 the counter does not count (one row per hit)', [(SERVICE,
        "'hits' => DB::raw('hits + 1'),", "'hits' => 1,")]),
    ('D15 record ids are kept in the route', [(SERVICE,
        "$path = preg_replace('#/[0-9]+(?=/|$)#', '/{id}', $path);", "")]),
    ('D16 an internal error in enforce refuses everybody', [(MIDDLEWARE,
        "            report($e);   // never a refusal, never a failure: the request goes on\n",
        "            report($e);\n            return response()->json(['status' => false], 403);\n")]),
    ('D17 the evaluated-writes counter is not kept', [(SERVICE,
        "            self::bump($day, $tenant, 0, 0, $rule, null, '*', '*', '*', self::SEEN, $status);\n", "")]),
    ('D18 a log that cannot be written breaks the request', [(SERVICE,
        "        } catch (\\Throwable $e) {\n            if (! self::$reported) {", "        } catch (\\InvalidArgumentException $e) {\n            if (! self::$reported) {"),
        (MIDDLEWARE,
        "            report($e);\n        }\n    }\n}", "            throw $e;\n        }\n    }\n}")]),
    ('D19 the first matching rule no longer wins', [(SERVICE,
        "        foreach (self::rules() as $name => $rule) {\n            if (! self::matchesAny($request, (array) ($rule['paths'] ?? []))) {",
        "        foreach (array_reverse(self::rules(), true) as $name => $rule) {\n            if (! self::matchesAny($request, (array) ($rule['paths'] ?? []))) {")]),
    ('D20 action_paths are ignored', [(SERVICE,
        "foreach ((array) ($rule['action_paths'] ?? []) as $pattern => $actions) {", "foreach ([] as $pattern => $actions) {")]),
    ('D21 the enforced refusal answers without its code', [(SERVICE,
        "'code' => 'menu_right_denied',", "'code' => 'forbidden',")]),
    ('D22 the report calls a silent rule clean', [(REPORT,
        "        if ($evaluated === 0) {", "        if (false) {")]),
    ('D23 the kill switch still reads the rights', [(MIDDLEWARE,
        "if (MenuRightsEnforcement::globalMode() === MenuRightsEnforcement::OFF) {\n                return $next($request);\n            }\n", ""),
        (SERVICE,
        "        if ($global === self::OFF) {\n            return self::OFF;\n        }\n", "")]),
    ('D24 a pattern led by methods judges every method', [(SERVICE,
        "if (in_array($request->method(), explode('|', $parts[1]), true) && $request->is($parts[2])) {", "if ($request->is($parts[2])) {")]),
    ('D25 a rule with several screens asks only the first', [(SERVICE,
        "array_map(fn ($link) => self::menuIdsFor($link), $menus)", "array_map(fn ($link) => self::menuIdsFor($link), array_slice($menus, 0, 1))")]),
    ('D26 the Task Calendar colour write is judged as an Employee Directory edit', [(CONFIG,
        "'except' => ['api/employees-management/*/task-card-color', 'api/employees-management/*/documents/*/restore'],", "'except' => ['api/employees-management/*/documents/*/restore'],")]),
    ('D27 a rule pattern with a typo (the rule goes silent)', [(CONFIG,
        "'api/leave/holidays', 'api/leave/holidays/*', 'api/leave/weekdays'", "'api/leave/holidayz', 'api/leave/holidays/*', 'api/leave/weekdays'")]),
    ('D28 the self-rating of an employee (PUT on a review) is judged', [(CONFIG,
        "'DELETE api/performance/reviews/*', 'api/performance/reviews/*/advance',", "'api/performance/reviews/*', 'api/performance/reviews/*/advance',")]),
    ('D29 a rule ships pinned to enforce', [(CONFIG,
        "'paths' => ['api/organization/profile'],", "'paths' => ['api/organization/profile'], 'mode' => 'enforce',")]),
    ('D30 two rules judge the same route (shifts/assign)', [(CONFIG,
        "'except' => ['api/shifts/assign'],   // sent from the Employee Directory's bulk bar: its own rule", "")]),
]

files = sorted({edit[0] for m in MUTATIONS for edit in m[1]})
originals = {f: open(os.path.join(ROOT, f), 'rb').read() for f in files}
digests = {f: hashlib.sha256(b).hexdigest() for f, b in originals.items()}


def run_tests():
    # `vendor/bin/phpunit` is a shell script, which Windows cannot start from Python: run the PHP file it points to.
    result = subprocess.run(['php', 'vendor/phpunit/phpunit/phpunit', *TESTS], cwd=ROOT, capture_output=True, text=True, timeout=600)
    out = re.sub(r'\x1b\[[0-9;]*m', '', result.stdout + result.stderr)
    ok = re.search(r'OK \((\d+) tests', out)
    names = re.findall(r'^\d+\) Tests\\Feature\\\w+::(\w+)', out, re.M)
    return (not ok), names


selected = [m for m in MUTATIONS if not sys.argv[1:] or m[0].split()[0] in sys.argv[1:]]
caught = 0
try:
    for name, edits in selected:
        written = {}
        skipped = False
        for path, old, new in edits:
            text = originals[path].decode('utf-8')
            crlf = '\r\n' in text
            norm = text.replace('\r\n', '\n')
            if norm.count(old) != 1:
                print(f'{name}: SKIPPED (pattern in {path} found {norm.count(old)} times)')
                skipped = True
                break
            mutated = norm.replace(old, new)
            written[path] = (mutated.replace('\n', '\r\n') if crlf else mutated).encode('utf-8')
        if skipped:
            continue
        for path, data in written.items():
            open(os.path.join(ROOT, path), 'wb').write(data)
        red, names = run_tests()
        # another session shares this working tree: if a file is no longer exactly what this script wrote, somebody else has edited it - do not overwrite their work
        for path, data in written.items():
            if open(os.path.join(ROOT, path), 'rb').read() != data:
                print(f'WARNING: {path} was changed by someone else during the run; NOT restoring it. Merge by hand.')
                sys.exit(2)
        for path in written:
            open(os.path.join(ROOT, path), 'wb').write(originals[path])
        caught += 1 if red else 0
        print(f'{name}: {"CAUGHT" if red else "NOT CAUGHT (the tests are too weak)"}' + ('' if not red else ' by ' + ', '.join(names[:4]) + (' ...' if len(names) > 4 else '')))
finally:
    if sys.exc_info()[0] is SystemExit:
        pass   # the guard above refused to overwrite someone else's edit: leave the files as they are
    else:
        for f, b in originals.items():
            open(os.path.join(ROOT, f), 'wb').write(b)
    ok = all(hashlib.sha256(open(os.path.join(ROOT, f), 'rb').read()).hexdigest() == digests[f] for f in files)
    print(f'{caught} of {len(selected)} caught; every file restored byte for byte: {ok}')
    sys.exit(0 if ok else 1)
