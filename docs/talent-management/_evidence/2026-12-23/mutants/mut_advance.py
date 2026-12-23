"""Mutants for 'advance() does not type the employee's own rating unless HR' (23 Dec 2026). The controller is restored from a byte copy and compared."""
import hashlib
import subprocess

ROOT = 'C:/Users/MILAN/Downloads/hp_erp/'
P = ROOT + 'app/Http/Controllers/Api/Performance/PerformanceReviewController.php'
TEST = 'tests/Feature/Performance/AdvanceDoesNotWriteTheEmployeesRatingTest.php'

orig = open(P, 'rb').read()
sha = hashlib.sha256(orig).hexdigest()
text = orig.decode('utf-8')
GUARD = "if ($rating !== null && $this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {\n                $review->self_rating = $rating;"

M = [
    ('everybody who advances writes the employee\'s rating (the old behaviour)', GUARD, "if ($rating !== null) {\n                $review->self_rating = $rating;"),
    ('nobody writes it, HR included', GUARD, "if (false) {\n                $review->self_rating = $rating;"),
    ('the rule is inverted: only non-HR writes it', GUARD, "if ($rating !== null && !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {\n                $review->self_rating = $rating;"),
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
