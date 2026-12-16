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


# ============ PASS 2: the survivors of pass 1 after their tests were added, and further probes ============
D = "lib/gantt/dates.ts"
S = "lib/gantt/scale.ts"
O = "lib/gantt/model.ts"
L = "lib/gantt/layout.ts"
P = "lib/gantt/deps.ts"
I = "lib/gantt/intents.ts"
Q = "lib/gantt/pending.ts"
K = "lib/gantt/keyboard.ts"
F = "lib/gantt/feed-query.ts"

# survivors of pass 1, now guarded by new tests
m(L, "inverted test", "inverted = raw.start !== null && raw.due !== null && raw.start > raw.due", "inverted = raw.start !== null && raw.due !== null && raw.start >= raw.due", T_LAYOUT)
m(P, "the feed is believed when nothing moved", "} else if (untouched && edge.state !== 'violated') {\n      return 0\n    } else {", "} else {", T_DEPS)
m(P, "only violated edges ask for a move", "if (state !== 'violated' || implied === null) return 0", "if (implied === null) return 0", T_DEPS)
m(I, "refusal code of a finished task", "const code: RefusalCode = isCompleted(task.status) ? 'completed' : task.lock ? 'locked' : 'no-permission'", "const code: RefusalCode = task.lock ? 'locked' : isCompleted(task.status) ? 'completed' : 'no-permission'", T_INTENTS)
# the sloppy pass-1 mutation of the extent, done properly: group windows must not count as work
m(L, "extent is work only", "    if (row.kind === 'milestone') {\n      const day = row.due === null ? null : parseDay(row.due)\n      return day === null ? null : { start: day, end: day }\n    }\n    return null\n  }", "    if (row.kind === 'milestone') {\n      const day = row.due === null ? null : parseDay(row.due)\n      return day === null ? null : { start: day, end: day }\n    }\n    return isGroup(row) && row.start !== null && row.due !== null ? windowSpan({ start: row.start, due: row.due }) : null\n  }", T_LAYOUT)

# new code
m(I, "milestone: a finished one is not moved", "if (isCompleted(row.status)) return refuse('completed', 'This milestone is completed. Reopen it first to change its date.')", "void 0", T_INTENTS)
m(I, "milestone: the target", "return { ok: true, milestoneId: row.id, from: row.due, target: formatDay(from + deltaDays) }", "return { ok: true, milestoneId: row.id, from: row.due, target: formatDay(from + deltaDays + 1) }", T_INTENTS)
m(I, "milestone: no change", "if (!Number.isInteger(deltaDays) || deltaDays === 0) return refuse('unchanged', 'The date is the same.')", "if (!Number.isInteger(deltaDays)) return refuse('unchanged', 'The date is the same.')", T_INTENTS)
m(S, "dateToX checks its input", "if (day === null || !Number.isInteger(day)) throw new RangeError(`Not a day: ${JSON.stringify(date)}`)", "if (day === null) throw new RangeError(`Not a day`)", T_SCALE)
m(S, "xToDate is the column of x", "return formatDay(xToDay(timeline, x))", "return formatDay(xToDay(timeline, x) + 1)", T_SCALE)
m(S, "xToDate checks x", "if (!Number.isFinite(x)) throw new RangeError(`Not a position: ${String(x)}`)", "void 0", T_SCALE)

# probes
m(L, "end handle position", "end: hasHandles ? { x: x + width - HANDLE_WIDTH, y: top, width: HANDLE_WIDTH, height: rowHeight } : null,", "end: hasHandles ? { x: x + width, y: top, width: HANDLE_WIDTH, height: rowHeight } : null,", T_LAYOUT)
m(L, "start handle position", "start: hasHandles ? { x, y: top, width: HANDLE_WIDTH, height: rowHeight } : null,", "start: hasHandles ? { x: x - HANDLE_WIDTH, y: top, width: HANDLE_WIDTH, height: rowHeight } : null,", T_LAYOUT)
m(L, "add-start zone position", "addStart: moves.canMove ? { x: point.hit.x - HIT_SIZE, y: top, width: HIT_SIZE, height: rowHeight } : null,", "addStart: moves.canMove ? { x: point.hit.x, y: top, width: HIT_SIZE, height: rowHeight } : null,", T_LAYOUT)
m(L, "anchor height", "const y = top + rowHeight / 2\n  switch (geometry.type) {", "const y = top\n  switch (geometry.type) {", T_LAYOUT)
m(L, "summary basis", "basis: work ? 'work' : 'window',", "basis: 'work',", T_LAYOUT)
m(L, "also in: the other project's name", "alsoIn.push({ projectId, title: project ? project.title : null })", "alsoIn.push({ projectId, title: null })", T_LAYOUT)
m(L, "tray path order", "const path = ancestorKeys(feed, key).reverse().map(", "const path = ancestorKeys(feed, key).map(", T_LAYOUT)
m(L, "completed wording", "parts.push(item.completed ? 'completed' : `${Math.round(task.progress)} percent`)", "parts.push(item.completed ? `${Math.round(task.progress)} percent` : 'completed')", T_LAYOUT)
m(L, "one day late", "parts.push(`overdue ${late} ${late === 1 ? 'day' : 'days'}`)", "parts.push(`overdue ${late} days`)", T_LAYOUT)
m(L, "tray follows the feed", "for (const key of feed.unscheduled) {\n    const row = feed.byKey.get(key)", "for (const key of [...feed.unscheduled].reverse()) {\n    const row = feed.byKey.get(key)", T_LAYOUT)
m(L, "milestone lock", "? { canMove: false, reason: row.lock.reason }", "? { canMove: true, reason: null }", T_LAYOUT)
m(O, "week starts on Monday by default", "let weekStart = MONDAY", "let weekStart = 0", T_MODEL)
m(O, "progress lower bound", "return Math.min(100, Math.max(0, raw))", "return Math.min(100, raw)", T_MODEL)
m(O, "a ticket's task is a task", "return row.kind === 'task' || row.kind === 'ticket' ? row.task : null", "return row.kind === 'task' ? row.task : null", T_MODEL + T_LAYOUT)
m(O, "unscheduled list entries resolve to rows", "const keys = id === null ? undefined : keysByTaskId.get(id)", "const keys = id === null ? undefined : undefined", T_MODEL)
m(O, "a task listed under every row it is on", "if (task) keysByTaskId.set(task.taskId, [...(keysByTaskId.get(task.taskId) ?? []), row.key])", "if (task) keysByTaskId.set(task.taskId, [row.key])", T_MODEL)
m(O, "parent given as a bare id of a group", "groupsById.set(row.id, [...(groupsById.get(row.id) ?? []), row.key])", "groupsById.set(row.id, [row.key])", T_MODEL)
m(S, "day containment", "return day >= timeline.startDay && day <= timeline.endDay", "return day > timeline.startDay && day <= timeline.endDay", T_SCALE)
m(S, "clamp low end", "return Math.min(Math.max(day, timeline.startDay), timeline.endDay)", "return Math.min(day, timeline.endDay)", T_SCALE)
m(S, "snap", "return dayToX(timeline, xToDay(timeline, x))", "return x", T_SCALE)
m(S, "narrowest fit", "const min = options.minPxPerDay ?? 1", "const min = options.minPxPerDay ?? 2", T_SCALE)
m(P, "arrow direction", "arrow: { x: b.x, y: b.y, direction: into > 0 ? 'right' : 'left' },", "arrow: { x: b.x, y: b.y, direction: into > 0 ? 'left' : 'right' },", T_DEPS)
m(P, "because: strictest first", ".sort((a, b) => b[1] - a[1]).map(([id]) => id)", ".sort((a, b) => a[1] - b[1]).map(([id]) => id)", T_DEPS)
m(P, "moves in the order of the rows", "const reach = [...downstream].sort((a, b) => position(a) - position(b))", "const reach = [...downstream]", T_DEPS)
m(P, "incomplete wording", "' The dates are incomplete.'", "' Incomplete.'", T_DEPS)
m(P, "edges to hidden rows are not drawn", "if (!from || !to || !from.anchors || !to.anchors) continue", "if (!from || !to) continue", T_DEPS)
m(P, "the lag counts", "return anchor + lagDays + (type === 'FS' ? 1 : 0)", "return anchor + (type === 'FS' ? 1 : 0)", T_DEPS)
m(Q, "retry takes a new sequence number", "const request: PendingRequest = { ...entry.retry, seq }", "const request: PendingRequest = { ...entry.retry }", T_PENDING)
m(Q, "a settled move is remembered until the next list", "return { state: withEntry(state, action.taskId, settled, clock), send: [] }", "return { state: withEntry(state, action.taskId, null, clock), send: [] }", T_PENDING)
m(Q, "failure message is kept", "return { state: withEntry(state, action.taskId, { phase: 'failed', retry, message: action.message }, state.clock + 1), send: [] }", "return { state: withEntry(state, action.taskId, { phase: 'failed', retry, message: '' }, state.clock + 1), send: [] }", T_PENDING)
m(Q, "the conflict names who", "updatedBy: action.updatedBy ?? null,", "updatedBy: null,", T_PENDING)
m(I, "a changed start key", "if (target.start !== from.start && target.start !== null) write.planned_start_date = target.start", "if (target.start !== null) write.planned_start_date = target.start", T_INTENTS)
m(I, "a changed due key", "if (target.due !== from.due && target.due !== null) write.due_date = target.due", "if (target.due !== null) write.due_date = target.due", T_INTENTS)
m(I, "a drop on a dated task", "if (due !== null) return refuse('already-scheduled', 'This task already has a due date. Move it instead.')", "void 0", T_INTENTS)
m(K, "home in a cell", "return at(focus.row, 0)\n    case 'End':", "return at(focus.row)\n    case 'End':", T_KEYS)
m(K, "roving default", "const current = active ?? { row: 0, cell: null }", "const current = active ?? { row: -1, cell: null }", T_KEYS)
m(K, "focus clamp cell", "const cell = focus.cell === null ? null : cellCount < 1 ? null : Math.min(Math.max(0, focus.cell), cellCount - 1)", "const cell = focus.cell", T_KEYS)
m(K, "conflict names who", "const by = outcome.updatedBy ? outcome.updatedBy : 'Someone'", "const by = 'Someone'", T_KEYS)
m(K, "year in a message", "return referenceYear !== undefined && civilFromDays(day).year !== referenceYear ? formatSpan(day, day, referenceYear) : formatShort(day)", "return formatShort(day)", T_KEYS)
m(F, "a blank department is no filter", "if (params.departmentId !== undefined && params.departmentId !== null && String(params.departmentId).trim() !== '') {", "if (params.departmentId !== undefined && params.departmentId !== null) {", T_CLIENT)
m(F, "three keys", "const query: Record<string, string> = { token: context.token, sub_institute_id: context.subInstituteId, syear: context.syear }", "const query: Record<string, string> = { token: context.token, sub_institute_id: context.subInstituteId }", T_CLIENT)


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
