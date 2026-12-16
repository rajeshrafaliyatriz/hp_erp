"""READ ONLY. Did a mutant of my mutation scripts leak into a commit?
For every file those scripts can touch (and everything under my own folders), compare the committed blob
(HEAD and origin/main) with the working copy, which a finished mutation run has restored byte for byte.
A DIFF is either a later edit (mine or another session's) or a leaked mutant: each one is looked at by hand."""
import os
import subprocess
import sys


def git(repo, *args):
    return subprocess.run(['git', '-C', repo] + list(args), capture_output=True, text=True)


def compare(repo, label, paths, refs):
    print('==', label, '|', git(repo, 'rev-parse', '--abbrev-ref', 'HEAD').stdout.strip(), git(repo, 'rev-parse', '--short', 'HEAD').stdout.strip())
    same = 0
    odd = []
    for p in sorted(set(paths)):
        full = os.path.join(repo, p)
        if not os.path.isfile(full):
            odd.append(('absent in the working copy', p))
            continue
        w = git(repo, 'hash-object', '--path=' + p, full).stdout.strip()
        verdict = []
        for ref in refs:
            h = git(repo, 'rev-parse', ref + ':' + p).stdout.strip()
            verdict.append(ref + ('=same' if h == w else '=DIFF' if len(h) == 40 else '=not-in-ref'))
        if all(v.endswith('=same') for v in verdict):
            same += 1
        else:
            odd.append((' '.join(verdict), p))
    print('   files compared:', same + len(odd), '| identical to every ref:', same, '| to look at:', len(odd))
    for v, p in odd:
        print('   ', v, p)


HP = r'C:\Users\MILAN\Downloads\hp_erp'
FE = r'C:\Users\MILAN\Downloads\g2gv0'
D = 'app/Domain/Automation/'

hp = git(HP, 'ls-files', 'app/Domain/Automation', 'tests/Feature/Automation', 'tests/Unit/Automation').stdout.split()
hp += [
    'app/Http/Controllers/Platform/AutomationController.php',
    'app/Http/Controllers/Platform/WorkflowController.php',
    'app/Http/Controllers/Platform/AutomationRunController.php',
    'routes/platform.php',
    'app/Services/Platform/ApprovalEngine.php',
    'app/Services/Platform/PlatformRegistry.php',
    'app/Services/Talent/OnboardingJourneyFactory.php',
    'app/Services/Events/OnboardingLauncher.php',
    'config/automation.php',
    'tests/Feature/Talent/OnboardingLauncherCharacterisationTest.php',
    'tests/Support/BuildsOnboardingWorld.php',
    'tests/Feature/Platform/Ws025ChainWriteGateTest.php',
    'tests/Feature/Platform/Ws021ChainVoidedTest.php',
    'tests/Feature/Platform/OfferedEscalationActionsTest.php',
]
compare(HP, 'hp_erp (back end)', hp, ['HEAD', 'origin/main'])

fe = git(FE, 'ls-files', 'lib/automation', 'components/domain/automation', 'services/platform', 'app/platform-services/workflow', 'app/platform-services/my-approvals').stdout.split()
fe += [
    'lib/platform/approvals.ts',
    'lib/platform/workflow-tabs.ts',
]
compare(FE, 'g2gv0 (front end)', fe, ['HEAD', 'origin/main'])
sys.exit(0)
