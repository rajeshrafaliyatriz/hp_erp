"""Mutants for the employee home card hold-back (23 Dec 2026): each removes one guard; the dashboard test must then FAIL. The file is restored from a byte copy and compared."""
import hashlib
import subprocess

ROOT = 'C:/Users/MILAN/Downloads/hp_erp/'
P = ROOT + 'app/Services/Dashboard/MeDashboardService.php'
TEST = 'tests/Feature/Performance/MeDashboardOwnReviewHeldBackTest.php'

orig = open(P, 'rb').read()
sha = hashlib.sha256(orig).hexdigest()
text = orig.decode('utf-8')

M = [
    ('the card holds nothing back', "$held = $r->stage !== 'completed';", '$held = false;'),
    ('only the overall rating is held back, the words and the manager rating leak', "'label'   => $held ? null : $r->overall_rating_label,", "'label'   => $r->overall_rating_label,"),
    ('the manager rating leaks', "'manager' => $held || $r->manager_rating === null ? null : (float) $r->manager_rating,", "'manager' => $r->manager_rating === null ? null : (float) $r->manager_rating,"),
    ('the overall rating leaks', "'overall' => $held || $r->overall_rating === null ? null : (float) $r->overall_rating,", "'overall' => $r->overall_rating === null ? null : (float) $r->overall_rating,"),
    ('a completed review is held back too', "$held = $r->stage !== 'completed';", '$held = true;'),
    ('the person\'s own rating is held back', "'self'    => $r->self_rating === null ? null : (float) $r->self_rating,", "'self'    => null,"),
]

bad = 0
try:
    for index, (name, old, new) in enumerate(M):
        assert text.count(old) == 1, (name, text.count(old))
        open(P, 'wb').write(text.replace(old, new).encode('utf-8'))
        r = subprocess.run(['php', 'vendor/phpunit/phpunit/phpunit', '-c', 'phpunit.xml', TEST], capture_output=True, text=True, cwd=ROOT[:-1])
        killed = 'OK (' not in r.stdout
        print(('KILLED   ' if killed else 'SURVIVED '), index, name, flush=True)
        bad += 0 if killed else 1
finally:
    open(P, 'wb').write(orig)
    assert hashlib.sha256(open(P, 'rb').read()).hexdigest() == sha, 'NOT RESTORED'
print('survivors:', bad, '| file restored byte for byte')
