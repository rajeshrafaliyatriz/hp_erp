"""
Mutation proofs for track C1. For each mutant: prove the baseline is green, break ONE line on purpose, run the named test files, show the tests that failed, restore the file byte for byte
and compare it with a copy taken before the mutation (cmp). A mutant that is not caught is reported as SURVIVED.

    python mutate.py            (all)       python mutate.py 3,5     (by number)
"""
import filecmp
import pathlib
import re
import shutil
import subprocess
import sys

ROOT = pathlib.Path(r'C:\Users\MILAN\Downloads\g2gv0')
BACKUP = pathlib.Path(r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\c1\backup')
BACKUP.mkdir(exist_ok=True)
LF = chr(10)
CR = chr(13)

PURE = [
    'lib/social/calendar-model.test.ts', 'lib/social/workspace-filters.test.ts', 'lib/social/workspace-accounts.test.ts',
    'lib/social/workspace-actions.test.ts', 'lib/social/workspace-events.test.ts',
]
SCREEN = ['lib/social-posts.behavior.test.tsx', 'lib/social/workspace-moves.behavior.test.tsx']
PURE.append('lib/social/workspace-errors.test.ts')
BASELINES = {}

# (file, find, replace, test files to run, what it breaks); a LF in find / replace is turned into CRLF for a file that uses Windows line endings
MUTANTS = [
    ('lib/social/calendar-model.ts', "return viewer.canDecide ? { allowed: true, via: 'schedule', reason: null } : {", "return true ? { allowed: true, via: 'schedule', reason: null } : {", PURE, 'a writer may drag a scheduled post'),
    ('lib/social/calendar-model.ts', "return start.getTime() > now.getTime() ? { ok: true }", "return start.getTime() >= now.getTime() ? { ok: true }", PURE, 'a drop at exactly now is accepted'),
    ('lib/social/calendar-model.ts', "return isSameDay(later, day) ? later : null", "return later", PURE, 'a day that is over can start a post (and so can tomorrow, late tonight)'),
    ('lib/social/calendar-model.ts', "  if (kind === 'planned') return 'planned'\n  if (status === 'draft'", "  if (status === 'draft'", PURE, 'a scheduled-looking post stops looking planned'),
    ('lib/social/workspace-actions.ts', "approve: admin && status === 'pending_approval' && !needsAnotherApprover && !blocker,", "approve: status === 'pending_approval' && !needsAnotherApprover && !blocker,", PURE + SCREEN, 'a writer is offered Approve'),
    ('components/domain/crm/social/social-drawer-actions.tsx', "{ content_hash: post.content_hash }", "{ content_hash: 'not-what-was-read' }", SCREEN, 'approval sends something other than the content that was read'),
    ('components/domain/crm/social/social-drawer-state.ts', "  }, [context])\n\n  // Opening a different post starts clean.", "  }, [context, handlers])\n\n  // Opening a different post starts clean.", SCREEN, 'the open post resets whenever the workspace redraws'),
    ('lib/social/workspace-actions.ts', "if (post.media?.kind === 'video' && (post.status === 'scheduled' || post.status === 'publishing')) return QUEUED_SENTENCE", "if (false) return QUEUED_SENTENCE", PURE + SCREEN, 'a queued video is no longer called a success'),
    ('components/domain/crm/social/use-social-data.ts', "      if (mine !== sequence.current) return\n      setState({ data, loading: false", "      setState({ data, loading: false", SCREEN, 'a late answer to an old question fills the list'),
    ('components/domain/crm/social/social-workspace-moves.ts', "    } catch (reason) {\n      replaceItem(before.id, before)\n", "    } catch (reason) {\n", SCREEN, 'a refused move leaves the post at the new time'),
    ('components/domain/crm/social/social-drawer-track.tsx', "{canDecide && target.status === 'failed' && (advice.fix", "{target.status === 'failed' && (advice.fix", SCREEN, 'a writer is offered Retry'),
    ('lib/social/workspace-filters.ts', "return { ...filters, platforms: toggle(filters.platforms, platform), connectorIds: [] }", "return { ...filters, platforms: toggle(filters.platforms, platform) }", PURE, 'a network choice keeps the account choice'),
    ('components/domain/crm/social/use-social-data.ts', "    window.addEventListener('focus', refresh)\n    document.addEventListener(", "    document.addEventListener(", SCREEN, 'coming back to the window no longer refreshes the screen'),
    ('lib/social/workspace-errors.ts', "if (reasons.length > 1) return reasons.join(' ')", "if (false) return reasons.join(' ')", PURE, 'only the first reason of a refused post is shown'),
    ('lib/social/calendar-model.ts', "if (!Number.isNaN(at.getTime())) start = Math.min(start, at.getHours() * 60 + at.getMinutes() - 60)", "if (false) start = 0", PURE, 'the week grid hides an early post above the fold'),
    ('lib/social/workspace-actions.ts', "due <= now.getTime() + WATCH_AHEAD_MS", "due <= now.getTime()", PURE, 'the drawer stops watching a post that is due within the minute'),
    ('components/domain/crm/social/social-drawer-state.ts', "if (!current || !shouldWatch(current, new Date())) return", "if (true) return", SCREEN, 'the open drawer never notices a queued video going live'),
    ('components/domain/crm/social/social-workspace.tsx', "if (strandedOnPage) queueMicrotask(() => setPage(lastPage))", "if (false) queueMicrotask(() => setPage(lastPage))", SCREEN, 'the list stays on a page that no longer exists'),
]


def run(files):
    out = subprocess.run(['node', '--max-old-space-size=1536', '--import', 'tsx', '--test', *files], cwd=ROOT, capture_output=True, text=True, timeout=600)
    text = out.stdout + out.stderr
    failed = re.findall(r'^\s*not ok \d+ - (.+)$', text, re.M)
    counts = {key: int(value) for key, value in re.findall(r'^# (tests|pass|fail) (\d+)', text, re.M)}
    return out.returncode, counts, failed


def main():
    wanted = [int(n) for n in sys.argv[1].split(',')] if len(sys.argv) > 1 else list(range(1, len(MUTANTS) + 1))
    survived = []
    for number in wanted:
        file, find, replace, files, what = MUTANTS[number - 1]
        path = ROOT / file
        original = path.read_bytes()
        if original.count(find.encode()) == 0 and (CR + LF).encode() in original:
            find, replace = find.replace(LF, CR + LF), replace.replace(LF, CR + LF)
        if original.count(find.encode()) != 1:
            print(f'#{number} {file}: the line to break was found {original.count(find.encode())} times (needs exactly 1): SKIPPED')
            continue
        key = tuple(files)
        if key not in BASELINES:   # the baseline of each set of test files is proved once (green), right before its first mutant
            code, counts, failed = run(files)
            if code != 0:
                print(f'#{number}: BASELINE NOT GREEN {counts} {failed[:3]}')
                return 1
            BASELINES[key] = counts.get('pass')
        baseline = BASELINES[key]
        copy = BACKUP / f'{number}-{path.name}'
        shutil.copyfile(path, copy)
        try:
            path.write_bytes(original.replace(find.encode(), replace.encode()))
            code, counts, failed = run(files)
        finally:
            path.write_bytes(original)
        same = filecmp.cmp(path, copy, shallow=False)
        verdict = 'CAUGHT' if code != 0 and failed else 'SURVIVED'
        if verdict == 'SURVIVED':
            survived.append(number)
        print(f'#{number} [{verdict}] {what}\n    file: {file}\n    baseline green ({baseline} tests); mutant run: {counts}; restored byte for byte (cmp): {same}')
        for name in failed[:4]:
            print(f'    failing: {name}')
    print('survivors:', survived or 'none')
    return 0


sys.exit(main())
