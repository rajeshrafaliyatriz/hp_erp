"""
Self-mutation check for track B1. Runs ONLY in the sandbox mirror D:\\dev\\sp-scratch\\B1\\mirror (a copy of the files, node_modules junctioned), never in the repo.

For each mutation: apply one small change to one source file in the mirror, run the tests that are meant to guard it, record KILLED (a test failed) or SURVIVED (all passed, the tests
cannot see this change), and restore the file byte for byte. A mutation whose text is not found, or whose run crashes without a test summary, is reported as INVALID so it is not
counted as a kill.
"""
import json
import os
import shutil
import subprocess
import sys
import time

REPO = r"C:\Users\MILAN\Downloads\g2gv0"
OUT = sys.argv[1] if len(sys.argv) > 1 else r"D:\dev\sp-scratch\B1\mutation-results.json"
ONLY = sys.argv[2].split(",") if len(sys.argv) > 2 and sys.argv[2] else None
MIRROR = sys.argv[3] if len(sys.argv) > 3 else r"D:\dev\sp-scratch\B1\mirror"

# 1) the mirror is the repo's current files
SYNC = [
    "lib/gantt", "types/support-projects.ts", "services/support-projects", "services/task/index.ts",
]
for item in SYNC:
    src = os.path.join(REPO, item)
    dst = os.path.join(MIRROR, item)
    if os.path.isdir(src):
        for name in os.listdir(src):
            shutil.copyfile(os.path.join(src, name), os.path.join(dst, name)) if os.path.isfile(os.path.join(src, name)) else None
    else:
        shutil.copyfile(src, dst)

T_DATES = ["lib/gantt/dates.test.ts", "lib/gantt/scale.test.ts"]
T_SCALE = ["lib/gantt/scale.test.ts"]
T_MODEL = ["lib/gantt/model.test.ts"]
T_LAYOUT = ["lib/gantt/layout.test.ts"]
T_DEPS = ["lib/gantt/deps.test.ts"]
T_INTENTS = ["lib/gantt/intents.test.ts", "lib/gantt/keyboard.test.ts"]
T_PENDING = ["lib/gantt/pending.test.ts"]
T_KEYS = ["lib/gantt/keyboard.test.ts"]
T_CLIENT = ["lib/gantt/client.test.ts"]

M = []  # (id, file, old, new, tests)


def m(file, label, old, new, tests):
    M.append((f"{os.path.basename(file)}: {label}", file, old, new, tests))


# ============ PASS 5: the code written after reading the producer (GanttFeedService, ScheduleBatchController, SupportProjectPresenter ...) ============
O = "lib/gantt/model.ts"
L = "lib/gantt/layout.ts"
P = "lib/gantt/deps.ts"
F = "lib/gantt/feed-query.ts"
SC = "services/support-projects/schedule.ts"
SP = "services/support-projects/index.ts"

m(O, "the key a row says it has", "const key = typeof raw.key === 'string' && raw.key.trim() !== '' ? raw.key.trim() : rowKeyOf(kind, id)", "const key = rowKeyOf(kind, id)", T_MODEL)
m(O, "position decides the order", "const order = typeof raw.position === 'number' && Number.isFinite(raw.position) ? raw.position : typeof raw.order === 'number' && Number.isFinite(raw.order) ? raw.order : 0", "const order = typeof raw.order === 'number' && Number.isFinite(raw.order) ? raw.order : 0", T_MODEL)
m(O, "a number in order is a sibling order", ": typeof raw.order === 'number' && Number.isFinite(raw.order) ? raw.order : 0\n  const redacted", ": 0\n  const redacted", T_MODEL)
m(O, "the names of the other projects", "name: typeof entry.name === 'string' && entry.name.trim() !== '' ? entry.name.trim() : null }))", "name: null }))", T_MODEL)
m(O, "the home project", "const homeProjectId = toId(raw.project_id)", "const homeProjectId: string | null = null", T_MODEL)
m(O, "a ticket the viewer may not read", "const redacted = kind === 'ticket' && (raw.redacted === true || text(raw.title) === '')", "const redacted = false", T_MODEL)
m(O, "the title of a hidden ticket", "const title = (kind === 'ticket' && redacted ? 'Support ticket' : text(raw.title)) || `Untitled ${kind}`", "const title = text(raw.title) || `Untitled ${kind}`", T_MODEL)
m(O, "ticket_no is the ticket number", "const numberText = typeof raw.ticket_no === 'string' ? raw.ticket_no : typeof raw.number === 'string' ? raw.number : ''", "const numberText = typeof raw.number === 'string' ? raw.number : ''", T_MODEL)
m(O, "organization is the customer of a ticket", "const owner = isRecord(raw.organization) ? raw.organization : isRecord(raw.customer) ? raw.customer : null", "const owner = isRecord(raw.customer) ? raw.customer : null", T_MODEL)
m(O, "the viewer's privilege", "const privileged = isRecord(meta.viewer) && typeof meta.viewer.privileged === 'boolean' ? meta.viewer.privileged : null", "const privileged: boolean | null = null", T_MODEL)
m(O, "what a group counts", "tasks: isRecord(raw.counts) && typeof raw.counts.tasks === 'number' ? raw.counts.tasks : null,", "tasks: null,", T_MODEL)
m(O, "the version of a milestone", "targetVersion: isRecord(raw.version) ? (dateField(raw.version.target_date, 'version.target_date', where, problems, key) ?? null) : null,", "targetVersion: null,", T_MODEL)
m(O, "the workstream of a task", "workstreamId: toId(raw.workstream_id),", "workstreamId: null,", T_MODEL)

m(L, "the other project is named from the feed", "alsoIn.push({ projectId, title: named ?? (project ? project.title : null) })", "alsoIn.push({ projectId, title: project ? project.title : null })", T_LAYOUT)
m(L, "a hidden ticket in words", "(row.redacted ? 'Support ticket, details hidden' :", "(row.redacted ? 'Ticket' :", T_LAYOUT)

m(SC, "the sentence of a refused move", "reason: sentence(result.message) ?? sentence(result.reason) ?? 'This move could not be made.',", "reason: sentence(result.reason) ?? sentence(result.message) ?? 'This move could not be made.',", T_CLIENT)
m(SC, "the code of a refused move", "code: typeof result.code === 'string' && result.code !== '' ? result.code : null,", "code: null,", T_CLIENT)
m(SC, "the dates somebody else stored", "if (start !== undefined && due !== undefined) current = { start, due }\n    }\n    reasons.push({", "void 0\n    }\n    reasons.push({", T_CLIENT)
m(SC, "a refused move with no sentence", "?? 'This move could not be made.',", "?? '',", T_CLIENT)

m(P, "the most moves a batch takes", "export const MAX_BATCH_MOVES = 100", "export const MAX_BATCH_MOVES = 101", T_DEPS)
m(P, "a batch has a move", "return proposal.moves.length >= 1 && proposal.moves.length <= MAX_BATCH_MOVES", "return proposal.moves.length <= MAX_BATCH_MOVES", T_DEPS)
m(P, "a batch too long is refused", "if (proposal.moves.length > MAX_BATCH_MOVES) throw new RangeError", "if (false) throw new RangeError", T_DEPS)

m(F, "include none", "query.include = wanted.length === 0 ? 'none' : wanted.join(',')", "query.include = wanted.join(',')", T_CLIENT)
m(F, "include archived", "if (params.includeArchived === true) query.include_archived = '1'", "void 0", T_CLIENT)

m(SP, "the filter names the route reads", "{ customer: idParam(params.customerId, 'customerId') }", "{ customer_id: idParam(params.customerId, 'customerId') }", T_CLIENT)
m(SP, "archived projects on request", "...(params.includeArchived ? { include_archived: '1' } : {}),", "...({}),", T_CLIENT)


def run_tests(tests, timeout):
    """Run the node test runner in the mirror; on a timeout kill the whole process tree. Returns (output, hung)."""
    proc = subprocess.Popen(["node", "--import", "tsx", "--test", *tests], cwd=MIRROR, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    try:
        out, _ = proc.communicate(timeout=timeout)
        return out, False
    except subprocess.TimeoutExpired:
        subprocess.run(["taskkill", "/T", "/F", "/PID", str(proc.pid)], capture_output=True)
        out, _ = proc.communicate()
        return out or "", True


results = []
t0 = time.time()
for index, (label, file, old, new, tests) in enumerate(M):
    if ONLY and not any(label.startswith(o) for o in ONLY):
        continue
    path = os.path.join(MIRROR, file.replace("/", os.sep))
    with open(path, "rb") as handle:
        original = handle.read()
    text = original.decode("utf-8")
    if old not in text:
        results.append({"id": label, "result": "INVALID", "why": "old text not found"})
        print(f"[{index + 1}/{len(M)}] INVALID (text not found): {label}", flush=True)
        continue
    mutated = text.replace(old, new, 1)
    try:
        with open(path, "wb") as handle:
            handle.write(mutated.encode("utf-8"))
        out, hung = run_tests(tests, 120)
        if hung:
            out, hung = run_tests(tests, 300)  # once more, longer: a slow machine must not be taken for a hang
        if hung:
            out = "# tests 0\n# fail 1\n# pass 0\n"
            hang_note = True
        else:
            hang_note = False
        tests_line = [l for l in out.splitlines() if l.startswith("# tests ")]
        fail_line = [l for l in out.splitlines() if l.startswith("# fail ")]
        pass_line = [l for l in out.splitlines() if l.startswith("# pass ")]
        if not tests_line:
            result = {"id": label, "result": "INVALID", "why": "no test summary: " + out[-300:].replace("\n", " ")}
        else:
            failed = int(fail_line[0].split()[-1]) if fail_line else 0
            result = {"id": label, "result": "KILLED" if failed > 0 else "SURVIVED", "failed": failed, "passed": int(pass_line[0].split()[-1]) if pass_line else None}
            if hang_note:
                result["why"] = "the run hung (timeout twice): counted as a kill"
    finally:
        with open(path, "wb") as handle:
            handle.write(original)
        with open(path, "rb") as handle:
            assert handle.read() == original, f"RESTORE FAILED for {file}"
    results.append(result)
    print(f"[{index + 1}/{len(M)}] {result['result']:9s} {label}  ({time.time() - t0:.0f}s)", flush=True)
    with open(OUT, "w", encoding="utf-8") as handle:
        json.dump(results, handle, indent=2)

with open(OUT, "w", encoding="utf-8") as handle:
    json.dump(results, handle, indent=2)
killed = sum(1 for r in results if r["result"] == "KILLED")
survived = [r["id"] for r in results if r["result"] == "SURVIVED"]
invalid = [r for r in results if r["result"] == "INVALID"]
print(f"\nDONE: {len(results)} mutations; killed {killed}; survived {len(survived)}; invalid {len(invalid)}")
for s in survived:
    print("  SURVIVED:", s)
for r in invalid:
    print("  INVALID:", r["id"], "-", r["why"][:120])
