"""Runs the first-workflow mutants one at a time through the shared PHPUnit lock and prints one verdict line each (helper H2, 30 Dec 2026).

usage: python fw_run_mutants.py <scratch dir> <mutant ids separated by commas, or a family letter such as A, B, C, D, F, P, or ALL> [behaviour]

`behaviour` runs only the tests that drive the real engine from an event to a notice and a task (not the tests that read the template's or the trigger's structure), to show which
mutants are caught by what the workflow DOES and not only by what it is declared to be.

For each mutant: `FW_ID=<id> bash D:/g2g-wpa1-work/phpunit-lock.sh --bootstrap fw_mutant_bootstrap.php --stop-on-failure --exclude-group live-guard [--filter ...] <tests>`.
CAUGHT = PHPUnit reported a failure or an error, SURVIVED = the whole run was OK, NOT RUN = the mutant could not be built (the text did not occur exactly once).
The test group `live-guard` is always left out, so a mutant that weakens the live-connection guard can never make a test reach for a real connection.
Nothing in the repository is written: the broken class is defined in memory by the bootstrap.
"""
import os
import re
import subprocess
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, '..', '..', '..', '..'))


def load_mutants():
    code = ("$l = require %s; echo json_encode(array_map(fn($m) => ['id' => $m['id'], 'family' => $m['family'], 'label' => $m['label'], 'tests' => $m['tests'], 'filter' => $m['filter']], $l));"
            % repr(os.path.join(HERE, 'fw_mutants.php').replace('\\', '/')))
    out = subprocess.run(['php', '-r', code], capture_output=True, text=True, cwd=ROOT)
    import json
    return json.loads(out.stdout)


# The tests that run the clock; a plain name pattern (PHPUnit wraps it in a regular expression), because Git Bash rewrites an argument that starts with a slash.
BEHAVIOUR = 'test_(every_overdue_plan|every_person_who_holds|a_person_with_no_manager|an_organisation_with_nobody|two_organisations|two_clocks|from_a_plan_row)'


def main():
    scratch = sys.argv[1]
    wanted = sys.argv[2] if len(sys.argv) > 2 else 'ALL'
    mutants = load_mutants()
    if wanted != 'ALL':
        keys = [w.strip() for w in wanted.split(',') if w.strip()]
        mutants = [m for m in mutants if m['id'] in keys or m['id'][0] in keys]
    bootstrap = os.path.join(HERE, 'fw_mutant_bootstrap.php').replace('\\', '/')
    caught = survived = other = 0
    for m in mutants:
        env = dict(os.environ, FW_ID=m['id'], FW_SCRATCH=scratch)
        cmd = ['bash', 'D:/g2g-wpa1-work/phpunit-lock.sh', '--bootstrap', bootstrap, '--stop-on-failure', '--exclude-group', 'live-guard']
        if m['filter']:
            cmd += ['--filter', m['filter']]
        elif len(sys.argv) > 3 and sys.argv[3] == 'behaviour':
            cmd += ['--filter', BEHAVIOUR]
        cmd += m['tests']
        run = subprocess.run(cmd, capture_output=True, text=True, env=env, cwd=ROOT)
        text = run.stdout + run.stderr
        if re.search(r'^OK \(', text, re.M):
            verdict = 'SURVIVED'
            survived += 1
        elif re.search(r'^(FAILURES!|ERRORS!)', text, re.M) or re.search(r'^Tests: \d+', text, re.M):
            verdict = 'CAUGHT'
            caught += 1
        else:
            verdict = 'NOT RUN'
            other += 1
        summary = ' '.join(re.findall(r'^(?:OK \(.*\)|Tests: .*|mutant .*)$', text, re.M))
        first = re.findall(r'^\d+\) (.+)$', text, re.M)
        first = re.sub(r'^Tests\\Feature\\Automation\\', '', first[0])[:110] if first else ''
        print('%-8s %-4s %-30s %s | %s' % (verdict, m['id'], m['family'][:30], m['label'], summary))
        if first:
            print('         first red test: ' + first)
        sys.stdout.flush()
    print('caught %d, survived %d, not run %d, of %d' % (caught, survived, other, len(mutants)))


main()
