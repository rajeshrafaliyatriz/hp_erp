"""The lead's own mutants, THIRD set (24 Dec 2026): the guards the owner's decisions 2 and 4 added (a department head advances their team's reviews; an executive and an auditor read a review but do not write a person's
self-review, nor name its manager). Same runner and rules as bet_my_mutants2.py: the clean scratch tree D:/dev/push-scratch-bet with the final code, the text to change occurs EXACTLY once, byte copy + sha256,
a survivor of its focused test file is run again against the whole Performance folder.

  python bet_my_mutants3.py            all
  python bet_my_mutants3.py N21        some of them
"""
import hashlib
import re
import subprocess
import sys
import time

REPO = 'D:/dev/push-scratch-bet'
LOG = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/bet_my_mutants3.log'
REV = 'app/Http/Controllers/Api/Performance/PerformanceReviewController.php'
ROUTES = 'routes/api.php'
COLD = ['tests/Feature/Performance/TeamScopeColdReviewTest.php']
FOLDER = ['tests/Feature/Performance']

M = [
    ('N21', "only the people who keep the record (and the person) write a person's self-review", REV,
     "        if ($isSubject || $isOwner) {\n            $fields = array_merge($fields, ['self_rating', 'self_comments']);",
     "        if ($isSubject || $isHr) {   // MUTANT: the old tier\n            $fields = array_merge($fields, ['self_rating', 'self_comments']);", COLD),
    ('N22', 'an executive and an auditor still READ a review they may not write', REV,
     "if ($this->reviewFieldsOfCaller($context, $row) === [] && !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {",
     "if ($this->reviewFieldsOfCaller($context, $row) === []) {   // MUTANT: reading needs a field to write", COLD),
    ('N23', "advance is on the tier of the reminder: a department head advances their team's reviews", ROUTES,
     "->whereNumber('id')->middleware('subject:people_managers');\n// The person a review is about sends",
     "->whereNumber('id')->middleware('profile:admin,hr,manager');   // MUTANT: the old gate\n// The person a review is about sends", COLD),
    ('N24', 'only the people who keep the record move a due date or name a manager', REV,
     "        if ($isOwner) {\n            $fields = array_merge($fields, ['due_date', 'manager_id']);",
     "        if ($isHr) {   // MUTANT: the old tier\n            $fields = array_merge($fields, ['due_date', 'manager_id']);", COLD),
]


def sha(data):
    return hashlib.sha256(data).hexdigest()


def phpunit(args):
    run = subprocess.run(['php', 'vendor/phpunit/phpunit/phpunit', '-c', 'phpunit.xml'] + args, cwd=REPO, capture_output=True, text=True, timeout=1500)
    out = re.sub(r'\x1b\[[0-9;]*m', '', run.stdout + run.stderr)
    ok = re.search(r'OK \((\d+) tests?, (\d+) assertions?\)', out)
    bad = re.search(r'Tests: (\d+), Assertions: (\d+)(?:, Errors: (\d+))?(?:, Failures: (\d+))?', out)
    if ok:
        return 'SURVIVED', 'all %s tests passed' % ok.group(1)
    if bad:
        return 'KILLED', '%s tests, %s errors, %s failures' % (bad.group(1), bad.group(3) or 0, bad.group(4) or 0)
    return 'UNKNOWN', out.strip()[-200:].replace('\n', ' ')


wanted = sys.argv[1:]
for mid, guard, rel, old, new, args in M:
    if wanted and mid not in wanted:
        continue
    path = REPO + '/' + rel
    original = open(path, 'rb').read()
    before = sha(original)
    text = original.decode('utf-8')
    n = text.count(old)
    if n != 1:
        line = '%s | %s | NOT RUN: the text to mutate occurs %d times' % (mid, guard, n)
        print(line, flush=True)
        open(LOG, 'a').write(line + '\n')
        continue
    started = time.time()
    try:
        open(path, 'wb').write(text.replace(old, new).encode('utf-8'))
        lint = subprocess.run(['php', '-l', path], capture_output=True, text=True)
        if 'No syntax errors' not in lint.stdout:
            verdict, summary = 'INVALID', 'does not parse: ' + lint.stdout.strip()[:120]
        else:
            verdict, summary = phpunit(args)
            if verdict == 'SURVIVED' and args != FOLDER:
                v2, s2 = phpunit(FOLDER)
                verdict, summary = (v2 if v2 != 'SURVIVED' else 'SURVIVED'), 'focused test: ' + summary + '; whole Performance folder: ' + s2
    finally:
        open(path, 'wb').write(original)
    restored = 'yes' if sha(open(path, 'rb').read()) == before else 'NO !!!'
    line = '%s | %s | %s | %s | restored byte for byte: %s | %.0f s' % (mid, guard, verdict, summary, restored, time.time() - started)
    print(line, flush=True)
    open(LOG, 'a').write(line + '\n')
