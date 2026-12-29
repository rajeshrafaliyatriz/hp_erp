"""
Mutation proofs for the composer's safeguards. For each mutation: prove the baseline of its test files is green, copy the file, break it on purpose, run ONLY the named test files,
read which tests failed, put the file back byte for byte and compare it with the copy (sha256). A mutation counts as caught only when at least one of the NAMED tests fails.
Usage: python mutate.py [id ...]   (no argument = all). Writes the log to the evidence folder.
"""
import hashlib, os, re, shutil, subprocess, sys, time

ROOT = r'C:\Users\MILAN\Downloads\g2gv0'
SCRATCH = r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\c2'
EVIDENCE = r'C:\Users\MILAN\Downloads\hp_erp\Docs\agentic-crm\_evidence\social-2026-12-29\c2'
COPIES = os.path.join(SCRATCH, 'mutation-copies')
os.makedirs(COPIES, exist_ok=True)

LOGIC = ['lib/social/content-rules.test.ts', 'lib/social/composer-checks.test.ts', 'lib/social/composer-state.test.ts', 'lib/social/composer-actions.test.ts',
         'lib/social/composer-dates.test.ts', 'lib/social/composer-media.test.ts', 'lib/social/composer-preview.test.ts', 'lib/social/composer-result.test.ts', 'lib/social/composer-storage.test.ts']
BEHAVIOUR = ['lib/social/composer-behavior.test.tsx']
CR, CHK, ST, ACT, DT, MED, RES, STO, PRE = (f'lib/social/{n}.test.ts' for n in ('content-rules', 'composer-checks', 'composer-state', 'composer-actions', 'composer-dates', 'composer-media', 'composer-result', 'composer-storage', 'composer-preview'))
BEH = BEHAVIOUR[0]
CTRL = 'components/domain/crm/social/social-composer-controller.ts'
VIEW = 'components/domain/crm/social/social-composer.tsx'

# id, file, old, new, test files to run, names of tests (substrings) of which at least one must fail
M = [
    ('M01', 'lib/social/content-rules.ts', "instagram_business: { text: false, image: true, video: true, link: false, max_chars: 2200", "instagram_business: { text: true, image: true, video: true, link: false, max_chars: 2200", [CR], ['text only is NOT fine on Instagram', "server's table"]),
    ('M02', 'lib/social/content-rules.ts', "return Array.from(value).length", "return value.length", [CR], ['emoji count once', 'trims only what PHP trims']),
    ('M03', 'lib/social/content-rules.ts', "(platform === 'instagram_business' || hasMedia)", "(hasMedia)", [CR], ['adds the link to the words', 'the link is part of the Instagram caption']),
    ('M04', 'lib/social/content-rules.ts', "if (length > rules.max_chars) {", "if (length >= rules.max_chars) {", [CR], ['text of exactly 2,200 is fine on Instagram']),
    ('M05', 'lib/social/content-rules.ts', "else if (!rules.video_types.includes(media.mime ?? '')) {", "else if (false) {", [CR], ['a MOV video: LinkedIn takes MP4 only', 'WebM']),
    ('M06', 'lib/social/content-rules.ts', "(media.sizeBytes ?? 0) > maxMb * MB", "(media.sizeBytes ?? 0) >= maxMb * MB", [CR], ['Instagram video of exactly 300 MB is fine']),
    ('M07', 'lib/social/content-rules.ts', "  return value.slice(start, end)\n}", "  return value.trim()\n}", [CR], ['trims only what PHP trims']),
    # M08 (round 2): the server now counts a line break as one character; "\r\n" and a lone "\r" are turned into "\n" first
    ('M08', 'lib/social/content-rules.ts', "return value.replace(/\\r\\n?/g, '\\n')", "return value", [CR, CHK], ['counts a line break as ONE character', 'trims only what PHP trims']),
    ('M09', 'lib/social/content-rules.ts', "return length >= limit * 0.9 ? 'near' : 'ok'", "return length >= limit * 0.95 ? 'near' : 'ok'", [CR], ['goes amber at 90 %']),
    ('M10', 'lib/social/content-rules.ts', "return HOST.test(host) ||", "return HOST.test(host) || host === 'localhost' ||", [CR], ['accepts an empty link']),
    ('M11', 'lib/social/composer-actions.ts', "if (!viewer.canDecide || mustHaveSecondApprover(", "if (mustHaveSecondApprover(", [ACT, BEH], ['submits a new post or a draft for approval', 'submits for approval, and is never offered']),
    ('M12', 'lib/social/composer-actions.ts', "return createdBy === null || contentChanged || (", "return createdBy === null || (", [ACT], ['changing somebody else']),
    ('M13', 'lib/social/composer-actions.ts', "if (status === 'failed' && !contentChanged) return none(", "if (false) return none(", [ACT], ['cannot send a failed post that has not been changed']),
    ('M14', 'lib/social/composer-state.ts', "[...form.connectorIds].sort((a, b) => a - b), mediaKey(form)])", "[...form.connectorIds].sort((a, b) => a - b), mediaKey(form), plannedFor(form, viewer)])", [ST], ['a date alone does not']),
    ('M15', 'lib/social/composer-state.ts', "removeMedia: !form.picked && !form.saved && hadSavedFile,", "removeMedia: false,", [ST, BEH], ['takes the saved file off only when', 'taking the file off a saved post sends removeMedia']),
    ('M16', 'lib/social/composer-state.ts', "|| ids.length >= max) return [...ids]", ") return [...ids]", [ST], ['never past the limit']),
    ('M17', 'lib/social/composer-state.ts', "  if (!account.ready) {", "  if (false) {", [ST, BEH], ['disabled with ONE plain sentence', 'cannot be chosen, with its reason']),
    ('M18', 'lib/social/composer-checks.ts', "add({ id: 'media-reading', level: 'blocker',", "add({ id: 'media-reading', level: 'advice',", [CHK], ['still being read cannot be sent yet']),
    ('M19', 'lib/social/composer-checks.ts', "const decides = viewer.canDecide && !needsOtherApprover", "const decides = viewer.canDecide", [CHK, BEH], ['only suggests a date', 'is stopped by a second approver rule']),
    ('M20', 'lib/social/composer-checks.ts', "level: 'blocker', target: 'when', text: 'Choose a time in the future.'", "level: 'advice', target: 'when', text: 'Choose a time in the future.'", [CHK], ['an administrator who schedules needs a time in the future']),
    ('M21', 'lib/social/composer-dates.ts', "export const MIN_LEAD_MS = 60_000", "export const MIN_LEAD_MS = 0", [DT], ['wants a time at least a minute away']),
    ('M22', 'lib/social/composer-dates.ts', "date: atHour(nextMonday(now), QUICK_HOUR) }", "date: atHour(addDays(now, 7), QUICK_HOUR) }", [DT], ['Tomorrow 9:00 am and Next Monday', 'next Monday']),
    ('M23', 'lib/social/composer-result.ts', "if (did === 'publish_now' && post.status === 'scheduled') {", "if (false) {", [RES, BEH], ['comes back scheduled for this moment', 'is queued, not published']),
    ('M24', 'lib/social/composer-media.ts', "if (limit > 0 && file.size > limit * MB) {", "if (limit > 0 && file.size >= limit * MB) {", [MED], ['refuses a file over the limit']),
    ('M25', CTRL, "const needsSave = current === null || (sends ? changes.content : changes.any)", "const needsSave = current === null", [BEH], ['offers Update schedule for a scheduled post']),
    ('M26', CTRL, "const leave = () => { if (dirty && !outcome) setDialog('leave'); else onClose() }", "const leave = () => { onClose() }", [BEH], ['asks before leaving with unsaved changes']),
    ('M27', CTRL, "      onSaved(saved)\n", "      void saved\n", [BEH], ['Save draft keeps the person in the composer']),
    ('M28', CTRL, "const canSend = !frozen && !outcome && action.kind !== 'none' && !action.idle && checks.ready", "const canSend = !frozen && !outcome && action.kind !== 'none' && !action.idle", [BEH], ['Instagram with no photo or video']),
    ('M29', CTRL, "const locked = Boolean(current?.locked) || (status !== null && LOCKED_STATUSES.includes(status))", "const locked = false", [BEH], ['reached an account is shown read-only']),
    ('M30', CTRL, "const guard = (event: BeforeUnloadEvent) => { event.preventDefault(); event.returnValue = '' }", "const guard = (event: BeforeUnloadEvent) => { void event }", [BEH], ['guards the browser']),
    ('M31', 'lib/social/composer-state.ts', "removedAccounts = post.targets.filter((target) => !exists(target.connector_id))", "removedAccounts = []", [ST, BEH], ['no longer connected is reported', 'no longer connected is named']),
    ('M32', VIEW, "if (c.action.kind === 'publish_now') {", "if (false) {", [BEH], ['publishes now only after a question']),
    ('M33', VIEW, "if (session.propId !== propId) setSession(", "if (false) setSession(", [BEH], ['keeps the editor when the post it just created']),
    ('M34', 'lib/social/composer-actions.ts', "const idle = context.changed === false", "const idle = false", [ACT, BEH], ['has nothing to update until something changes', 'offers Update schedule for a scheduled post']),
    # M35 (round 2): the most a post may hold is checked as the person sees the text
    ('M35', 'lib/social/composer-checks.ts', "plain > maxChars && !broken", "plain > maxChars + 100000 && !broken", [CHK], ['a text with many line breaks counts as the person sees it']),
    ('M36', 'lib/social/composer-dates.ts', "if (isFarEnough(joinLocal(today, time), now)) return today", "if (true) return today", [DT], ['a time typed before any date']),
    ('M37', 'lib/social/composer-storage.ts', "Number.isInteger(value) && value > 0", "true", [STO], ['reads nothing sensible as nothing']),
    ('M38', 'lib/social/composer-preview.ts', "if (characters.length <= max) return { shown: text, cut: false }", "if (characters.length < max) return { shown: text, cut: false }", [PRE], ['leaves a short caption alone']),
    ('M39', 'lib/social/composer-preview.ts', "if (used + needs <= maxLines) {", "if (used + needs < maxLines) {", [PRE], ['leaves a short text alone', 'exactly three lines fit']),
    ('M40', 'lib/social/composer-state.ts', "export function accountState(account: SocialAccount, now: Date, warnDays = 7): AccountState {", "export function accountState(account: SocialAccount, now: Date, warnDays = 0): AccountState {", [ST], ['warning when its permission ends within a week']),
    ('M42', CTRL, "const canSend = !frozen && !outcome && action.kind !== 'none' && !action.idle && checks.ready", "const canSend = !frozen && !outcome && action.kind !== 'none' && checks.ready", [BEH], ['offers Update schedule for a scheduled post']),
    ('M41', 'lib/social/composer-media.ts', "(orgMaxVideoMb === undefined || own < orgMaxVideoMb)", "(orgMaxVideoMb === undefined || own > orgMaxVideoMb)", [MED], ["tighter than the organisation's"]),
    # ---- round 2 (the coordinator's follow-up): one character per line break, the new duration sentence, and every rule of a refusal ----
    ('M43', 'lib/social/composer-checks.ts', "const plain = characterCount(phpTrim(normaliseNewlines(form.message)))", "const plain = characterCount(phpTrim(normaliseNewlines(form.message)).replace(/\\n/g, '\\r\\n'))", [CHK], ['a text with many line breaks counts as the person sees it']),
    ('M44', 'lib/social/content-rules.ts', "minutes${rest > 0 ? ` ${rest} seconds` : ''}`", "minutes`", [CR], ['formats numbers and durations like the server', 'says the minutes and the seconds left over']),
    ('M45', 'lib/social/content-rules.ts', "if (seconds < 120) return", "if (seconds <= 120) return", [CR], ['formats numbers and durations like the server']),
    ('M46', 'lib/social/composer-result.ts', "return lines.length > 1 ? lines : []", "return lines.length > 0 ? lines : []", [RES, BEH], ['a refusal of one rule', 'shows every rule the server lists']),
    ('M47', 'lib/social/composer-result.ts', "if (sentence !== '' && !lines.includes(sentence)) lines.push(sentence)", "if (sentence !== '') lines.push(sentence)", [RES], ['lists the rules the server names']),
    ('M48', CTRL, "setError(describeRefusal(reason, fallback, { savedFirst, withFile }))", "setError(describeRefusal(reason instanceof Error ? new Error(reason.message) : reason, fallback, { savedFirst, withFile }))", [BEH], ['shows every rule the server lists']),
    ('M49', 'components/domain/crm/social/social-composer-actions.tsx', "{error.lines && error.lines.length > 0 && (", "{false && error.lines && error.lines.length > 0 && (", [BEH], ['shows every rule the server lists']),
    ('M50', 'lib/social/composer-result.ts', "`${where.savedFirst ? SAVED_NOT_SENT : fallback} ${lines.length} things stop it:`", "`${fallback} ${lines.length} things stop it:`", [RES, BEH], ['says how many things stop the post', 'shows every rule the server lists']),
]


def sha(path):
    with open(path, 'rb') as f:
        return hashlib.sha256(f.read()).hexdigest()


def run_tests(files):
    started = time.time()
    proc = subprocess.run(['node', '--max-old-space-size=1536', '--import', 'tsx', '--test', '--test-timeout=60000', *files], cwd=ROOT, capture_output=True, text=True, timeout=420)
    out = proc.stdout + proc.stderr
    failed = [m.group(2).strip() for m in re.finditer(r'^(\s+)not ok \d+ - (.*)$', out, re.M)]   # indented = a test, not a suite or a file
    summary = {k: int(v) for k, v in re.findall(r'^# (tests|pass|fail) (\d+)', out, re.M)}
    return failed, summary, out, time.time() - started


def dry():
    bad = 0
    for ident, rel, old, new, files, expected in M:
        with open(os.path.join(ROOT, rel), 'rb') as f:
            count = f.read().count(old.encode())
        if count != 1:
            bad += 1
        print('%s %-3s occurrences of the text to break in %s' % (ident, count, rel))
    return 1 if bad else 0


def main():
    if '--dry' in sys.argv:
        return dry()
    wanted = sys.argv[1:] or [m[0] for m in M]
    lines = []
    log = lambda s: (print(s), lines.append(s))
    log('Mutation proofs of Track C2, %s' % time.strftime('%Y-%m-%d %H:%M:%S'))
    baselines = {}
    for name, files in (('logic', LOGIC), ('behaviour', BEHAVIOUR)):
        failed, summary, out, secs = run_tests(files)
        baselines[name] = (failed, summary)
        log('baseline %-9s: %s, failed=%s (%.0fs)' % (name, summary, failed, secs))
        if failed or summary.get('fail', 1) != 0:
            log('BASELINE IS NOT GREEN: no mutation result can be trusted. Stopping.')
            return 2
    caught, missed = 0, []
    for ident, rel, old, new, files, expected in M:
        if ident not in wanted:
            continue
        path = os.path.join(ROOT, rel)
        copy = os.path.join(COPIES, ident + '-' + os.path.basename(rel))
        shutil.copyfile(path, copy)
        before = sha(path)
        with open(path, 'rb') as f:
            data = f.read()
        old_b, new_b = old.encode(), new.encode()
        count = data.count(old_b)
        if count != 1:
            log('%s  SETUP ERROR: the text to break occurs %d times in %s' % (ident, count, rel))
            missed.append(ident)
            continue
        try:
            with open(path, 'wb') as f:
                f.write(data.replace(old_b, new_b))
            failed, summary, out, secs = run_tests(files)
        finally:
            shutil.copyfile(copy, path)
        restored = sha(path) == before and open(path, 'rb').read() == open(copy, 'rb').read()
        hit = [name for name in failed if any(e.lower() in name.lower() for e in expected)]
        status = 'CAUGHT' if hit else ('FAILED OTHER TESTS ONLY' if failed else 'SURVIVED')
        if hit:
            caught += 1
        else:
            missed.append(ident)
        log('%s  %-22s %s' % (ident, status, rel))
        log('      broke: %s' % old.replace('\n', '\\n')[:110])
        log('      named test that failed: %s' % (hit[:2] or '-'))
        log('      all failures (%d): %s' % (len(failed), [n[:60] for n in failed[:4]]))
        log('      file restored byte for byte (cmp): %s' % ('yes' if restored else 'NO !!!'))
        if not restored:
            log('RESTORE FAILED for %s: stopping.' % rel)
            return 3
    log('')
    log('caught %d of %d; not caught: %s' % (caught, caught + len(missed), missed or 'none'))
    with open(os.path.join(EVIDENCE, 'mutations.txt'), 'w', encoding='utf-8') as f:
        f.write('\n'.join(lines) + '\n')
    return 0 if not missed else 1


if __name__ == '__main__':
    sys.exit(main())
