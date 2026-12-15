"""
Mutation check for the D10 front end: put each safeguard out of the source one at a time, run the new tests, and see whether they go red. Every file is put back
from its original bytes afterwards and its SHA-256 compared with the one taken before the run.

Usage: python d10_mutate.py [only-ids ...]
"""
import hashlib
import json
import os
import re
import subprocess
import sys
import time

ROOT = r"C:\Users\MILAN\Downloads\g2gv0"
SP = r"C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\b719bdc8-f43b-44d7-a9ba-7b82ee4960a1\scratchpad"

SHELL = "components/shell/gtg-app-shell.tsx"
GATE = "components/shell/content-gate.tsx"
NOACCESS = "components/shell/no-access-screen.tsx"
HOOK = "hooks/use-screen-access.ts"
RP = "hooks/use-role-permissions.ts"
SIDEBAR = "hooks/use-sidebar-navigation.ts"
LIB = "lib/screen-access.ts"

TESTS = [
    "lib/screen-access/screen-access.test.ts",
    "lib/screen-access/screen-access-service.test.ts",
    "lib/screen-access/use-screen-access.test.tsx",
    "lib/screen-access/content-gate.test.tsx",
    "lib/screen-access/sidebar-loaded.test.tsx",
    "lib/screen-access/shell.test.tsx",
]

# (id, what the safeguard is, [(file, old, new), ...])
MUTATIONS = [
    ("M01", "denied no longer blocks (the gate opens a screen the server refused)", [
        (GATE, "if (access.status === 'ready' && access.isDenied(accessLink)) return", "if (false && access.status === 'ready' && access.isDenied(accessLink)) return")]),
    ("M02", "fail-open removed in the gate: an unavailable answer blocks (placeholder for ever)", [
        (GATE, "if (access.status === 'loading') return <GateSkeleton />", "if (access.status !== 'ready') return <GateSkeleton />")]),
    ("M03", "fail-open removed in the hook: a failed call stays 'loading'", [
        (HOOK, "else status = query.data.denied === null ? 'unavailable' : 'ready'", "else status = query.data.denied === null ? 'loading' : 'ready'")]),
    ("M04", "loading no longer waits: the screen is mounted before the server has answered", [
        (GATE, "if (access.status === 'loading') return <GateSkeleton />", "if (false) return <GateSkeleton />")]),
    ("M05", "the empty-state condition ignores the sidebar error (sidebarSucceeded dropped)", [
        (LIB, "return !state.hasChildren && !state.hasActive && state.sidebarSucceeded && state.moduleCount === 0", "return !state.hasChildren && !state.hasActive && state.moduleCount === 0")]),
    ("M06", "the sidebar flag lies: loaded is always true", [
        (SIDEBAR, "loaded: query.isSuccess,", "loaded: true,")]),
    ("M07", "the sidebar flag is 'not loading': a failed menu counts as read", [
        (SIDEBAR, "loaded: query.isSuccess,", "loaded: !(ready && query.isLoading),")]),
    ("M08", "the shell ignores the sidebar flag", [
        (SHELL, "sidebarSucceeded: loaded,", "sidebarSucceeded: true,")]),
    ("M09", "the admin's denied list is honoured (flag no longer wins)", [
        (LIB, "  if (administrator === true) return new Set()\n", "")]),
    ("M10", "any admin flag but an explicit false exempts (the flag is read loosely)", [
        (LIB, "if (administrator === true) return new Set()", "if (administrator !== false && administrator !== undefined) return new Set()")]),
    ("M11", "the role save no longer invalidates the screen-access answer", [
        (RP, "      queryClient.invalidateQueries({ queryKey: ['screen-access'] })\n", "")]),
    ("M12", "links are compared with their query string and hash", [
        (LIB, "  const end = path.search(/[?#]/)\n  if (end !== -1) path = path.slice(0, end)\n", "")]),
    ("M13", "links are compared with their trailing slash", [
        (LIB, "while (path.length > 1 && path.endsWith('/'))", "while (false && path.length > 1 && path.endsWith('/'))")]),
    ("M14", "links are compared case-insensitively", [
        (LIB, "let path = link.trim()", "let path = link.trim().toLowerCase()")]),
    ("M15", "a screen with no address still asks the server", [
        (GATE, "  if (!accessLink) return <>{children}</>\n", "")]),
    ("M16", "the cache key leaves out the role", [
        (HOOK, "queryKey: ['screen-access', context.token, context.subInstituteId, context.profileId],", "queryKey: ['screen-access', context.token, context.subInstituteId],")]),
    ("M17", "the cache key leaves out the organisation", [
        (HOOK, "queryKey: ['screen-access', context.token, context.subInstituteId, context.profileId],", "queryKey: ['screen-access', context.token, context.profileId],")]),
    ("M18", "the answer is not kept for a minute (staleTime 0)", [
        (HOOK, "staleTime: 60 * 1000,", "staleTime: 0,")]),
    ("M19", "the call is made with nobody signed in (enabled dropped)", [
        (HOOK, "    enabled: ready,\n", "")]),
    ("M20", "a 200 that says it failed is believed", [
        (HOOK, "if (response?.status_code !== undefined && Number(response.status_code) !== 1) return { denied: null }\n", "")]),
    ("M21", "a failed call is thrown instead of kept as an answer (not remembered for the minute)", [
        (HOOK, "      } catch {\n        return { denied: null }\n      }", "      } catch (error) {\n        throw error\n      }")]),
    ("M22", "nothing is ever denied (isScreenDenied always false)", [
        (LIB, "return screen !== '' && denied.has(screen)", "return false")]),
    ("M23", "a body that is not an answer is read as 'refuse nothing' instead of 'no answer'", [
        (LIB, "  if (!Array.isArray(links)) return null\n", "  if (!Array.isArray(links)) return new Set()\n")]),
    ("M24", "the shell no longer puts the gate in front of a screen", [
        (SHELL, "<ContentGate accessLink={route?.accessLink ?? pathname} homeHref={homeHref}>", "<>"),
        (SHELL, "</ContentGate>", "</>")]),
    ("M25", "the shell judges only a found screen's link, not the address when nothing is found", [
        (SHELL, "accessLink={route?.accessLink ?? pathname}", "accessLink={route?.accessLink}")]),
    ("M26", "the shell keeps the grey blocks for an empty menu", [
        (SHELL, "noScreensYet ? <NoScreensYetScreen /> : <ContentSkeleton />", "<ContentSkeleton />")]),
    ("M27", "'Back to my screens' always goes to the dashboard", [
        (SHELL, "const homeHref = firstScreenPath(sidebarModules) ?? '/dashboard'", "const homeHref = '/dashboard'")]),
    ("M28", "'first screen' stops at a heading's own address", [
        (LIB, "const children = node.children ?? []", "const children: readonly LinkNode[] = []")]),
    ("M29", "the no-access link ignores where it was told to go", [
        (NOACCESS, "<Link href={homeHref}", "<Link href=\"/dashboard\"")]),
    ("M30", "the gate's placeholder drifts from the shell's", [
        (GATE, "        <div className=\"h-24 rounded-lg bg-muted/40\" />\n        <div className=\"h-24 rounded-lg bg-muted/40\" />\n        <div className=\"h-24 rounded-lg bg-muted/40\" />", "        <div className=\"h-20 rounded-lg bg-muted/40\" />\n        <div className=\"h-24 rounded-lg bg-muted/40\" />\n        <div className=\"h-24 rounded-lg bg-muted/40\" />")]),
    ("M31", "the empty-state sentence also replaces a page's own content", [
        (LIB, "return !state.hasChildren && !state.hasActive", "return !state.hasActive")]),
    ("M32", "the no-access screen forgets the screen's name", [
        (NOACCESS, "const subject = screenName ? `\"${screenName}\"` : 'this screen'", "const subject = 'this screen'")]),
]


def sha(path):
    with open(os.path.join(ROOT, path), "rb") as handle:
        return hashlib.sha256(handle.read()).hexdigest()


def run_tests():
    # --test-timeout: a test that never finishes fails after a minute instead of holding the run; --test-force-exit: a process left alive by a failed test is ended.
    command = ["node", "--max-old-space-size=1536", "--import", "tsx", "--test", "--test-timeout=60000", "--test-force-exit"] + TESTS
    started = time.time()
    try:
        done = subprocess.run(command, cwd=ROOT, capture_output=True, text=True, timeout=420)
        output = done.stdout + done.stderr
    except subprocess.TimeoutExpired as expired:
        output = (expired.stdout or b"").decode("utf-8", "replace") + (expired.stderr or b"").decode("utf-8", "replace") + "\n# fail 999\n"
    counts = {name: int(m.group(1)) for name in ("tests", "pass", "fail", "cancelled") if (m := re.search(rf"^# {name} (\d+)", output, re.M))}
    failing = re.findall(r"^\s{4,}not ok \d+ - (.*)$", output, re.M)
    errors = re.findall(r"^\s+error: (.*)$", output, re.M)
    return counts, failing, errors, round(time.time() - started, 1), output


def main(only):
    before = {}
    for _, _, edits in MUTATIONS:
        for path, _, _ in edits:
            before.setdefault(path, sha(path))

    results = []
    for mutation_id, what, edits in MUTATIONS:
        if only and mutation_id not in only:
            continue
        originals = {}
        try:
            for path, old, new in edits:
                full = os.path.join(ROOT, path)
                if path not in originals:
                    with open(full, "rb") as handle:
                        originals[path] = handle.read()
                crlf = b"\r\n" in originals[path]
                old_b, new_b = old.encode("utf-8"), new.encode("utf-8")
                if crlf:
                    old_b, new_b = old_b.replace(b"\n", b"\r\n"), new_b.replace(b"\n", b"\r\n")
                current = open(full, "rb").read()
                assert current.count(old_b) == 1, f"{mutation_id}: expected exactly one match in {path}, found {current.count(old_b)}"
                with open(full, "wb") as handle:
                    handle.write(current.replace(old_b, new_b))
            counts, failing, errors, seconds, output = run_tests()
        finally:
            for path, data in originals.items():
                with open(os.path.join(ROOT, path), "wb") as handle:
                    handle.write(data)
        restored = all(sha(path) == before[path] for path in originals)
        caught = counts.get("fail", 0) > 0 or counts.get("cancelled", 0) > 0
        results.append({
            "id": mutation_id, "what": what, "caught": caught, "restored_byte_for_byte": restored,
            "tests": counts.get("tests"), "pass": counts.get("pass"), "fail": counts.get("fail"), "seconds": seconds,
            "first_failures": failing[:4], "first_errors": errors[:2],
        })
        print(f"{mutation_id} {'CAUGHT ' if caught else 'MISSED '} fail={counts.get('fail')} restored={restored} {what}", flush=True)
        if not restored:
            print("!! file not restored, stopping", flush=True)
            break

    after = {path: sha(path) for path in before}
    with open(os.path.join(SP, "d10_mutation_results.json"), "w") as handle:
        json.dump({"before": before, "after": after, "identical": before == after, "results": results}, handle, indent=1)
    print("sha before == after:", before == after)
    print("tried", len(results), "caught", sum(1 for r in results if r["caught"]))


if __name__ == "__main__":
    main(set(sys.argv[1:]))
