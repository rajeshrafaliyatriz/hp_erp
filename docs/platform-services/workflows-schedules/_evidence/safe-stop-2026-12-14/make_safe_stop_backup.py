r"""Back up the uncommitted work of the Workflows and Schedules session outside both repositories (D:\dev\wf-safe-stop-2026-12-14): zips of the NEW files, patches of the changed tracked files, and a SHA-256 manifest. Re-runnable.

Restore: unzip each zip over the root of its repository (g2gv0 or hp_erp); then, in the right repository, git apply --check <patch> and git apply <patch>."""
import hashlib
import os
import subprocess
import zipfile

BS = chr(92)
FE = r'C:\Users\MILAN\Downloads\g2gv0'
HP = r'C:\Users\MILAN\Downloads\hp_erp'
DEST = r'D:\dev\wf-safe-stop-2026-12-14'
os.makedirs(DEST, exist_ok=True)

T3_TRACKED = ['app/Http/Controllers/Platform/WorkflowController.php', 'app/Http/Controllers/Platform/SchedulerController.php', 'app/Services/Platform/ApprovalEngine.php',
              'app/Services/Platform/WorkflowChainSelector.php', 'app/Services/Platform/TenantTaskSchedule.php', 'app/Services/Platform/ScheduleReader.php',
              'app/Services/Platform/SchedulerGuards.php', 'app/Services/Platform/TaskRunLedger.php', 'app/Console/Commands/RecomputeReadinessGates.php']
FE_TRACKED = ['lib/platform/scheduler.ts', 'app/platform-services/scheduler/page.tsx']


def patch(repo, files, out):
    done = subprocess.run(['git', 'diff', '--'] + files, cwd=repo, capture_output=True)
    open(os.path.join(DEST, out), 'wb').write(done.stdout)


def collect(root, rels):
    found = []
    for rel in rels:
        full = os.path.join(root, rel)
        if os.path.isdir(full):
            for d, _, files in os.walk(full):
                found += [os.path.join(d, f) for f in files]
        elif os.path.isfile(full):
            found.append(full)
    return found


patch(HP, T3_TRACKED, 'hp_erp-T3-tracked-changes.patch')
patch(FE, FE_TRACKED, 'g2gv0-frontend-tracked-changes.patch')

groups = {
    'g2gv0-frontend-new-files.zip': (FE, ['components/domain/automation', 'lib/automation', 'app/platform-services/workflow/engine', 'lib/platform/automations.ts', 'lib/platform/automations.test.ts']),
    'hp_erp-T3-new-tests.zip': (HP, ['tests/Feature/Platform']),
}
manifest, problems = [], []
for name, (root, rels) in groups.items():
    with zipfile.ZipFile(os.path.join(DEST, name), 'w', zipfile.ZIP_DEFLATED) as z:
        for full in collect(root, rels):
            try:
                data = open(full, 'rb').read()
            except OSError as e:
                problems.append((full, str(e)[:80]))
                continue
            z.writestr(os.path.relpath(full, root).replace(BS, '/'), data)
            manifest.append('%s  %s' % (hashlib.sha256(data).hexdigest(), full[3:]))
open(os.path.join(DEST, 'MANIFEST-sha256.txt'), 'w', encoding='utf-8').write('\n'.join(sorted(manifest)) + '\n')
print('files backed up:', len(manifest), '| could not read:', problems)
for f in sorted(os.listdir(DEST)):
    print('  %-42s %8d bytes' % (f, os.path.getsize(os.path.join(DEST, f))))
