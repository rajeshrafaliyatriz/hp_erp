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


# ============ PASS 8: the places where an older mutation no longer applies because the code changed after it (the year in a spoken date, the batch body) ============
K = "lib/gantt/keyboard.ts"
P = "lib/gantt/deps.ts"
m(K, "the year in a spoken date", "return referenceYear !== undefined && civilFromDays(day).year !== referenceYear ? formatLong(day) : formatShort(day)", "return formatShort(day)", T_KEYS)
m(K, "no reference year, no year", "return referenceYear !== undefined && civilFromDays(day).year !== referenceYear ? formatLong(day) : formatShort(day)", "return civilFromDays(day).year !== referenceYear ? formatLong(day) : formatShort(day)", T_KEYS)
m(K, "the same year is short", "return referenceYear !== undefined && civilFromDays(day).year !== referenceYear ? formatLong(day) : formatShort(day)", "return referenceYear !== undefined ? formatLong(day) : formatShort(day)", T_KEYS)
m(P, "the batch sends a start only for a task that has one", "if (move.to.start !== null) body.planned_start_date = move.to.start", "body.planned_start_date = move.to.start", T_DEPS)
m(P, "the batch sends a due date only for a task that has one", "if (move.to.due !== null) body.due_date = move.to.due", "body.due_date = move.to.due", T_DEPS)
m(P, "the batch says what the screen last saw", "const body: ScheduleBatchMove = { task_id: move.taskId, expected: versionOf(move.taskId) }", "const body: ScheduleBatchMove = { task_id: move.taskId } as ScheduleBatchMove", T_DEPS)
m(P, "the batch says where it comes from", "return { via: 'gantt', moves }", "return { via: 'calendar', moves } as unknown as ScheduleBatchBody", T_DEPS)
m(P, "the batch keeps the moves it was given", "return { via: 'gantt', moves }", "return { via: 'gantt', moves: moves.slice(1) }", T_DEPS)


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
