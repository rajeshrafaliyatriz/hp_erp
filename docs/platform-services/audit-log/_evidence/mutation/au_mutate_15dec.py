"""
MUTATION CHECKS of 15 Dec 2026 (Audit Log). For each protecting line: break it, run the test that must notice, expect a FAILURE, restore the file byte for byte.
A mutation the tests do NOT notice is reported as SURVIVED (a gap in the tests, not a pass). The file is restored in a `finally`, whatever happens.

  python docs/platform-services/audit-log/_evidence/mutation/au_mutate_15dec.py
"""
import json
import os
import subprocess
import sys
import time

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
os.chdir(ROOT)

MUTATIONS = [
    # (id, file, old, new, test file, what it protects)
    ('M1', 'app/Domain/Audit/Floor/ChangeFloor.php', ' || AuditContext::recordedThisRequest()', '', 'tests/Unit/Audit/AuditChangeFloorTest.php',
     'the floor stays silent when the request wrote its own event'),
    ('M2', 'app/Domain/Audit/Floor/ChangeFloor.php', "$response->getStatusCode() >= 300", "$response->getStatusCode() >= 500", 'tests/Unit/Audit/AuditChangeFloorTest.php',
     'a refused request (4xx) leaves no floor line'),
    ('M3', 'app/Domain/Audit/Floor/ChangeFloor.php', 'if (self::skippedPath($uri) || self::readsOnly($action)) {', 'if (self::skippedPath($uri)) {', 'tests/Unit/Audit/AuditChangeFloorTest.php',
     'a POST that only reads is not a change'),
    ('M4', 'app/Domain/Audit/Floor/ChangeFloor.php', "&& trim((string) ($request->bearerToken() ?: $request->input('token'))) !== ''", '', 'tests/Unit/Audit/AuditChangeFloorTest.php',
     'a request with no token is not recorded'),
    ('M5', 'app/Domain/Audit/Floor/ChangeFloor.php', "in_array($request->getMethod(), self::WRITE_METHODS, true)", 'true', 'tests/Unit/Audit/AuditChangeFloorTest.php',
     'a GET is not a change'),
    ('M6', 'app/Domain/Audit/AuditViewer.php', 'return SubjectAuthority::roleSatisfies($this->roleKey, self::FULL_TIER);', 'return RoleKey::satisfies($this->roleKey, self::FULL_TIER);', 'tests/Unit/Audit/AuditCoreTest.php',
     'a real administrator is in the full tier'),
    ('M7', 'config/audit.php', ", 'employee.role_changed']", ']', 'tests/Unit/Audit/AuditCoreTest.php',
     'AU-012: a role change fails closed'),
    ('M8', 'app/Domain/Audit/Visibility.php', "if ($mode === 'history' || $viewer->isFullTier()) {", 'if (true) {', 'tests/Unit/Audit/AuditCoreTest.php',
     'a person with no wider role sees only their own events on the central list'),
]


def run(test):
    started = time.time()
    p = subprocess.run(['php', 'vendor/bin/phpunit', test], capture_output=True, text=True, timeout=170)
    return p.returncode, time.time() - started, (p.stdout + p.stderr)


results = []
for mid, path, old, new, test, protects in MUTATIONS:
    full = os.path.join(ROOT, path)
    original = open(full, 'rb').read()
    text = original.decode('utf-8')
    if text.count(old) != 1:
        results.append({'id': mid, 'file': path, 'protects': protects, 'verdict': 'NOT APPLIED (pattern found %d times)' % text.count(old)})
        continue
    try:
        open(full, 'wb').write(text.replace(old, new).encode('utf-8'))
        code, secs, out = run(test)
        verdict = 'KILLED (the test failed, as it must)' if code != 0 else 'SURVIVED (the tests did not notice)'
        results.append({'id': mid, 'file': path, 'protects': protects, 'test': test, 'verdict': verdict, 'seconds': round(secs, 1)})
    finally:
        open(full, 'wb').write(original)

    # the restored file must be the original, and the test must pass again
    assert open(full, 'rb').read() == original

code, secs, out = run('tests/Unit/Audit')
summary = {'mutations': results, 'after_restore_unit_audit_exit_code': code, 'tail': out.strip().splitlines()[-3:]}
open(os.path.join(ROOT, 'Docs/platform-services/audit-log/_evidence/mutation/results-audit-20261215.json'), 'w', encoding='utf-8').write(json.dumps(summary, indent=1))
for r in results:
    print(r['id'], r['verdict'], '-', r['protects'])
print('after restore, tests/Unit/Audit exit code:', code)
sys.exit(0 if all(r['verdict'].startswith('KILLED') for r in results) and code == 0 else 1)
