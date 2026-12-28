"""Mutation proof of the front end of 'the paper comes with Start': each mutant must turn at least one test red. Every file is restored byte-for-byte afterwards (and checked)."""
import os
import subprocess
import sys

ROOT = 'D:/dev/w1-scratch/g2gv0'
PAGE = ROOT + '/app/assessment/[token]/page.tsx'
START = ROOT + '/components/domain/talent/candidate-assessment/assessment-start-screen.tsx'
TEST = 'lib/talent/assessment-timer-page.test.tsx'

MUTANTS = [
    ('F1 never asks for the paper', PAGE, "const drawn = paperWaitsForStart(paper) ? await assessmentApi.show(token) : null", "const drawn = null as CandidateAssessment | null"),
    ('F2 draws an empty paper', PAGE, "if (drawn && paperWaitsForStart(drawn)) throw new Error('The paper did not come with Start.')", ""),
    ('F3 a failed ask is told as a failed Start', PAGE, "} else if (clockStarted) {", "} else if (false) {"),
    ('F4 saved answers not restored', PAGE, "if (drawn) setAnswers(seedAnswers(drawn.questions))", ""),
    ('F5 the questions are not taken into the page', PAGE, "...(drawn ? { questions: drawn.questions, total_marks: drawn.total_marks, question_count: drawn.question_count } : {}),", "...({}),"),
    ('F6 the Start screen counts the questions that came', START, "const count = questionCountOf(paper)", "const count = paper.questions.length"),
]

originals = {}
for _, path, old, _new in MUTANTS:
    if path not in originals:
        originals[path] = open(path, 'rb').read()
    assert originals[path].decode('utf-8').count(old) == 1, 'not found exactly once: ' + old

env = dict(os.environ)


def run() -> str:
    res = subprocess.run(['node', '--import', 'tsx', '--test', '--test-concurrency=2', TEST], cwd=ROOT, env=env, capture_output=True, text=True)
    out = (res.stdout or '') + (res.stderr or '')
    keep = [ln for ln in out.splitlines() if ln.startswith(('# tests', '# pass', '# fail'))]
    return ' '.join(keep)


try:
    for name, path, old, new in MUTANTS:
        open(path, 'wb').write(originals[path].decode('utf-8').replace(old, new).encode('utf-8'))
        print(name + ': ' + run(), flush=True)
        open(path, 'wb').write(originals[path])
finally:
    for path, data in originals.items():
        open(path, 'wb').write(data)

ok = all(open(path, 'rb').read() == data for path, data in originals.items())
print('restored byte-for-byte:', ok)
sys.exit(0 if ok else 1)
