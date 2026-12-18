"""Mutation proof for the SERVER safeguards of Field settings (15 Dec 2026): put each safeguard back to how it would look if it were lost, one at a time, expect the tests that are
meant to guard it to go red, and always restore every file byte for byte (checked by hash at the end). The list filter has its own harness (mutate_fields_listfilter.py).

    python -u Docs/platform-services/field-settings/_evidence/mutation/mutate_fields_server.py [S1 S5 ...]

Each mutant runs only the test files that are meant to guard it (a few seconds each), taking the shared PHPUnit lock (`D:/g2g-wpa1-work/phpunit.lock`, the same mkdir protocol as
`phpunit-lock.sh`) for that one run only, so other sessions are never kept waiting for the whole series.
"""
import hashlib
import json
import os
import re
import subprocess
import sys
import time

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
PHP = r'C:\xampp\php\php.exe'
LOCKDIR = r'D:\g2g-wpa1-work\phpunit.lock'
OUT = os.path.join(ROOT, 'Docs', 'platform-services', 'field-settings', '_evidence', 'mutation', 'mutate_fields_server-results.json')

STORE = 'app/Services/Fields/ValueStore.php'
SERVICE = 'app/Services/Fields/FieldService.php'
RESOLVER = 'app/Domain/Fields/FieldResolver.php'
GUARDV = 'app/Domain/Fields/GuardValidation.php'
ANSWER = 'app/Domain/Fields/AnswerValidator.php'
POLICY = 'app/Domain/Fields/Policy/RoleSetPolicy.php'
MIDDLE = 'app/Http/Middleware/CustomFieldsGuard.php'
ROUTES = 'routes/fields.php'
REPORTS = 'app/Services/Fields/ReportFields.php'
REGISTRY = 'app/Domain/Reports/ReportModuleRegistry.php'

VALUES = 'tests/Feature/Fields/FieldValuesApiTest.php'
DEFS = 'tests/Feature/Fields/FieldDefinitionApiTest.php'
GUARD = 'tests/Feature/Fields/FieldGuardTest.php'
MATRIX = 'tests/Feature/Fields/FieldRouteMatrixTest.php'
REPORT = 'tests/Feature/Fields/ReportFieldsTest.php'
UNIT = 'tests/Unit/Fields'
LEAVE = 'tests/Feature/Fields/LeaveFieldsTest.php'
CRMGUARD = 'tests/Feature/Fields/FieldCrmGuardTest.php'

MUTATIONS = [
    ('S1 an answer can be read or written through a record of another organisation', STORE,
     "if ($this->records->orgOf($entity, $recordId) !== $org) {", "if (false) {", [VALUES, MATRIX]),
    ('S2 an answer row of another organisation is read as this one\'s', STORE,
     "            ->where('record_table', $entity->table)\n            ->where('sub_institute_id', $org)\n            ->whereIn('record_id', $recordIds)",
     "            ->where('record_table', $entity->table)\n            ->whereIn('record_id', $recordIds)", [VALUES]),
    ('S3 a person may see or change a record their role does not allow', STORE,
     "        if (! $allowed) {\n            throw FieldRefusal::forbidden($verb === 'edit'", "        if (false) {\n            throw FieldRefusal::forbidden($verb === 'edit'", [VALUES]),
    ('S4 an answer that has not changed is refused again for being old', STORE,
     "if ($now === $was) {", "if (false) {", [VALUES]),
    ('S5 anybody can offer a field to every organisation', SERVICE,
     "        if (! $actor->isPlatformOwner) {\n            throw FieldRefusal::forbidden('Only a platform owner can offer a field to every organisation.');",
     "        if (false) {\n            throw FieldRefusal::forbidden('Only a platform owner can offer a field to every organisation.');", [DEFS]),
    ('S6 [EQUIVALENT while `manageable` holds: the first layer refuses a non-owner before this check is reached; S24 mutates the first layer] anybody can take an offered field back', SERVICE,
     "        if (! $actor->isPlatformOwner) {\n            throw FieldRefusal::forbidden('Only a platform owner can take an offered field back.');",
     "        if (false) {\n            throw FieldRefusal::forbidden('Only a platform owner can take an offered field back.');", [DEFS]),
    ('S7 a required answer is not asked for when a record is made', GUARDV,
     "if ($surface === Surface::CREATE && $field->required) {", "if (false) {", [GUARD, UNIT]),
    ('S8 a pattern may run for ever (the backtrack limit is not lowered)', ANSWER,
     "$previous = ini_set('pcre.backtrack_limit', self::PATTERN_BACKTRACK_LIMIT);", "$previous = ini_set('pcre.backtrack_limit', '100000000');", [UNIT]),
    ('S9 an organisation\'s own field no longer wins a clash of names', RESOLVER,
     "        if (isset($ownKeys[self::keyOf($d)])) {\n            return null;\n        }", "        if (false) {\n            return null;\n        }", [UNIT, DEFS]),
    ('S10 a field limited to some roles is shown to every role', RESOLVER,
     "if (! $forEditor && ! $owner && $d->viewRoles !== [] && ! $actor->hasAnyRole($d->viewRoles)) {", "if (false) {", [UNIT, VALUES]),
    ('S11 the role rule lets a person of another organisation see a record', POLICY,
     "        if (! self::sameOrg($actor, $orgId)) {\n            return false;\n        }\n\n        if ($actor->hasAnyRole($this->viewRoles)) {",
     "        if (false) {\n            return false;\n        }\n\n        if ($actor->hasAnyRole($this->viewRoles)) {", [UNIT, VALUES]),
    ('S12 the answers a request carries are checked but never saved after the host answers', MIDDLE,
     "        if ($answers === [] || ! $response->isSuccessful()) {\n            return $response;\n        }",
     "        if (true) {\n            return $response;\n        }", [GUARD]),
    ('S13 a refused answer no longer stops the host from running', MIDDLE,
     "        if ($check['errors'] !== []) {\n            $errors = [];", "        if (false) {\n            $errors = [];", [GUARD]),
    ('S14 the editor\'s routes are gated by a lesser right (hide, show, move, offer, switch need only `view`)', ROUTES,
     "Route::middleware($gate('edit'))->group(function () {", "Route::middleware($gate('view'))->group(function () {", [MATRIX, DEFS]),
    ('S15 the API is open to a caller with no token', ROUTES,
     "->middleware(['api', AiAuth::class, AiRateLimit::class . ':platform', AiContextHydrator::class])", "->middleware(['api', AiRateLimit::class . ':platform', AiContextHydrator::class])", [MATRIX]),
    ('S16 a sensitive field is offered to every report', 'app/Domain/Fields/FieldResolver.php',
     "&& ! $definition->sensitive && $definition->viewRoles === []", "&& $definition->viewRoles === []", [REPORT]),
    ('S17 a field limited to some roles is offered to every report', 'app/Domain/Fields/FieldResolver.php',
     "&& ! $definition->sensitive && $definition->viewRoles === []", "&& ! $definition->sensitive", [REPORT]),
    ('S18 an offered field is in the reports of organisations that never switched it on', REPORTS,
     "$parent, $this->fields->orgStates($orgId));", "$parent, array_fill_keys(array_map(static fn ($d) => $d->id, $this->fields->candidates($entity, $orgId, $parent)), true));", [REPORT]),
    ('S19 a group field is not in the reports of its branches', REPORTS,
     "        $parent = $this->actors->parentOf($orgId);\n", "        $parent = null;\n", [REPORT]),
    ('S20 the report builder goes back to asking the table itself', REGISTRY,
     "        if ($governed !== null) {", "        if (false) {", [REPORT]),
    ('S24 an organisation can change a field offered by the platform (its owner check is the only thing between them)', 'app/Domain/Fields/FieldAuthority.php',
     "            Scope::PLATFORM => $actor->isPlatformOwner,", "            Scope::PLATFORM => true,", [DEFS]),
    ('S25 an organisation can change a field made by another organisation (the same-organisation check is dropped)', 'app/Domain/Fields/FieldAuthority.php',
     "        $sameOrg = $requestOrgId !== null && $d->ownerOrgId !== null && $requestOrgId === $d->ownerOrgId;", "        $sameOrg = true;", [DEFS, MATRIX]),
    ('S21 a create route can write into a request that already has answers', STORE,
     "if ($this->records->orgOf($entity, $recordId) === $org && ! $this->records->hasAnswers($entity, $recordId, $org)) {", "if ($this->records->orgOf($entity, $recordId) === $org) {", [LEAVE]),
    ('S22 a create route can write into a record of another organisation', STORE,
     "if ($this->records->orgOf($entity, $recordId) === $org && ! $this->records->hasAnswers($entity, $recordId, $org)) {", "if (! $this->records->hasAnswers($entity, $recordId, $org)) {", [LEAVE]),
    ('S23 the guard no longer knows a create from an edit (a person who may add but not edit loses their fields)', MIDDLE,
     "($entry['surface'] ?? '') === 'create');", "false);", [CRMGUARD]),
]

files = sorted({m[1] for m in MUTATIONS})
originals = {f: open(os.path.join(ROOT, f), 'rb').read() for f in files}
digests = {f: hashlib.sha256(b).hexdigest() for f, b in originals.items()}


def acquire_lock():
    for _ in range(3600):
        try:
            os.mkdir(LOCKDIR)
            return
        except FileExistsError:
            try:
                if time.time() - os.path.getmtime(LOCKDIR) > 20 * 60:
                    os.rmdir(LOCKDIR)
            except OSError:
                pass
            time.sleep(1)
    raise SystemExit('could not take the phpunit lock in an hour')


def release_lock():
    try:
        os.rmdir(LOCKDIR)
    except OSError:
        pass


def run_tests(tests):
    acquire_lock()
    try:
        result = subprocess.run([PHP, 'vendor/phpunit/phpunit/phpunit', '--colors=never', '--no-progress', *tests], cwd=ROOT, capture_output=True, text=True, timeout=900)
    finally:
        release_lock()
    out = re.sub(r'\x1b\[[0-9;]*m', '', result.stdout + result.stderr)
    ok = re.search(r'OK \((\d+) tests, (\d+) assertions\)', out)
    names = re.findall(r'^\d+\) (?:Tests\\(?:Feature|Unit)\\(?:Fields\\)?)?(\w+::\w+)', out, re.M)
    return (not ok), names, out


def restore():
    for f, b in originals.items():
        with open(os.path.join(ROOT, f), 'wb') as handle:
            handle.write(b)


selected = [m for m in MUTATIONS if not sys.argv[1:] or m[0].split()[0] in sys.argv[1:]]
results = []

try:
    # A baseline of every file used, so a red means something.
    every = sorted({t for m in selected for t in m[4]})
    red, names, out = run_tests(every)
    if red:
        print('BASELINE IS RED, nothing mutated:\n' + out[-1800:])
        sys.exit(2)
    print('baseline green:', ', '.join(every), flush=True)

    for title, path, old, new, tests in selected:
        text = originals[path].decode('utf-8')
        crlf = '\r\n' in text
        needle = old.replace('\n', '\r\n') if crlf else old
        if text.count(needle) != 1:
            results.append({'mutation': title, 'verdict': 'ANCHOR PROBLEM', 'found': text.count(needle)})
            print('ANCHOR PROBLEM:', title, 'found', text.count(needle), flush=True)
            continue
        replacement = new.replace('\n', '\r\n') if crlf else new
        with open(os.path.join(ROOT, path), 'wb') as handle:
            handle.write(text.replace(needle, replacement).encode('utf-8'))
        started = time.time()
        try:
            red, names, out = run_tests(tests)
        finally:
            restore()
        verdict = 'KILLED' if red else ('EQUIVALENT (documented)' if '[EQUIVALENT' in title else 'SURVIVED')
        results.append({'mutation': title, 'verdict': verdict, 'tests_run': tests, 'failing': names[:6], 'seconds': round(time.time() - started, 1)})
        print(verdict, '-', title, '-', ', '.join(names[:2]), flush=True)
finally:
    restore()

intact = all(hashlib.sha256(open(os.path.join(ROOT, f), 'rb').read()).hexdigest() == d for f, d in digests.items())
print('files restored byte for byte:', intact)
survived = [r for r in results if r['verdict'] not in ('KILLED', 'EQUIVALENT (documented)')]
with open(OUT, 'w', encoding='utf-8') as handle:
    json.dump({'restored': intact, 'results': results}, handle, indent=2)
print(len(results) - len(survived), 'of', len(results), 'killed;', 'SURVIVORS:' if survived else 'no survivors', [r['mutation'] for r in survived])
sys.exit(0 if intact and not survived else 1)
