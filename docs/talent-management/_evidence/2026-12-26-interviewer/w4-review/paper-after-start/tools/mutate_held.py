"""Mutation proof of the 'questions come with Start' rule: each mutant of the one condition must be CAUGHT (at least one test red). The original is restored after every run (and checked at the end)."""
import os
import subprocess
import sys

ROOT = 'D:/dev/w1-scratch/hp_erp'
FILE = ROOT + '/app/Http/Controllers/talent/CandidateAssessmentResponseController.php'
ORIGINAL_LINE = "$held = RoundSchema::sittings() && $timer['limit'] !== null && ! $timer['started'];"
MUTANTS = {
    'M1 never held': "$held = false;",
    'M2 no host guard': "$held = $timer['limit'] !== null && ! $timer['started'];",
    'M3 untimed held too': "$held = RoundSchema::sittings() && ! $timer['started'];",
    'M4 held after Start too': "$held = RoundSchema::sittings() && $timer['limit'] !== null;",
}
TARGETS = [
    'tests/Feature/Talent/AssessmentTimerRoutesTest.php',
    'tests/Feature/Talent/AssessmentTimerUnmigratedHostTest.php',
    'tests/Feature/Talent/TalentRoundInviteTest.php',
]

env = dict(os.environ)
env['APP_KEY'] = 'base64:' + 'QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVowMTIzNDU='

source = open(FILE, 'rb').read().decode('utf-8')
assert source.count(ORIGINAL_LINE) == 1, 'the original condition was not found exactly once'


def run() -> str:
    lines = []
    for target in TARGETS:
        res = subprocess.run(['php', '-d', 'memory_limit=1G', 'vendor/phpunit/phpunit/phpunit', target, '--no-coverage', '--colors=never'],
                             cwd=ROOT, env=env, capture_output=True, text=True)
        out = (res.stdout or '') + (res.stderr or '')
        summary = [ln for ln in out.splitlines() if ln.startswith(('OK', 'FAILURES', 'ERRORS', 'Tests:'))]
        lines.append(target.split('/')[-1] + ' => ' + ' '.join(summary[:2]))
    return '\n    '.join(lines)


try:
    for name, mutant in MUTANTS.items():
        open(FILE, 'wb').write(source.replace(ORIGINAL_LINE, mutant).encode('utf-8'))
        print(name + ':\n    ' + run(), flush=True)
finally:
    open(FILE, 'wb').write(source.encode('utf-8'))

restored = open(FILE, 'rb').read().decode('utf-8') == source
print('restored byte-for-byte:', restored)
sys.exit(0 if restored else 1)
