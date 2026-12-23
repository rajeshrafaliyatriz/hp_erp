"""Mutants for 'a person does not rate their own review' (23 Dec 2026). The controller is restored from a byte copy and compared."""
import hashlib
import subprocess

ROOT = 'C:/Users/MILAN/Downloads/hp_erp/'
P = ROOT + 'app/Http/Controllers/Api/Performance/PerformanceReviewController.php'
TEST = 'tests/Feature/Performance/ManagerCannotRateOwnReviewTest.php'

orig = open(P, 'rb').read()
sha = hashlib.sha256(orig).hexdigest()
text = orig.decode('utf-8')

M = [
    ('the subject gets the manager keys again (update)', "if (($isRowManager || $isManager) && !$ratesItThemselves) {", "if (($isRowManager || $isManager)) {"),
    ('HR is held to the rule too (update)', "$ratesItThemselves = $isSubject && !$isHr;", "$ratesItThemselves = $isSubject;"),
    ('nobody is held to the rule (update)', "$ratesItThemselves = $isSubject && !$isHr;", "$ratesItThemselves = false;"),
    ('advance asks nobody again', "if ((int) $review->user_id === (int) ($context['user_id'] ?? 0) && !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {\n            return $this->performanceError('You may not move your own review along.', 403);",
     "if (false) {\n            return $this->performanceError('You may not move your own review along.', 403);"),
    ('advance refuses HR too', "if ((int) $review->user_id === (int) ($context['user_id'] ?? 0) && !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {\n            return $this->performanceError('You may not move your own review along.', 403);",
     "if ((int) $review->user_id === (int) ($context['user_id'] ?? 0)) {\n            return $this->performanceError('You may not move your own review along.', 403);"),
    ('advance refuses everybody', "if ((int) $review->user_id === (int) ($context['user_id'] ?? 0) && !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {\n            return $this->performanceError('You may not move your own review along.', 403);",
     "if (true) {\n            return $this->performanceError('You may not move your own review along.', 403);"),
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
