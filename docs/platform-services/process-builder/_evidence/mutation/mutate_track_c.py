"""
The lead's OWN mutation proof of Track C (Process builder screens, g2gv0), 15 Dec 2026. These mutants were chosen by the lead after reading the code; none of them is one of the
agent's 25.

For each mutant: break ONE line in the g2gv0 source, run the whole Process builder front-end suite, require that at least one test FAILS (and record which), restore the file.
The original bytes are written back in a `finally`, and a final byte-for-byte comparison is part of the result.

    python -I mutate_track_c.py        (takes about 6 minutes: the suite is about 36 seconds a run)
"""
import json
import os
import re
import subprocess
import sys

ROOT = "C:/Users/MILAN/Downloads/g2gv0"
SUITE = ["--import", "tsx", "--test", "lib/process/**/*.test.ts", "lib/process/**/*.test.tsx"]

MUTANTS = [
    ("a save no longer carries the etag it was opened with", "components/domain/process/workspace/use-editor.ts",
     "const result = await saveGraph(detail.id, toPayload(sent), etag)", "const result = await saveGraph(detail.id, toPayload(sent), '')"),
    ("a 409 is no longer recognised as somebody else saving first", "lib/process/errors.ts",
     "export const isStale = (cause: unknown): boolean => statusOf(cause) === 409", "export const isStale = (cause: unknown): boolean => statusOf(cause) === 412"),
    ("starting a run no longer sends the idempotency key", "lib/process/client.ts",
     "const body: Record<string, unknown> = { idempotency_key: input.idempotency_key }", "const body: Record<string, unknown> = {}"),
    ("a task step with nobody to do it is no longer a problem", "lib/process/validate.ts",
     "if (isHumanStep(step.step_type) && hasNobody(step)) {", "if (false && isHumanStep(step.step_type) && hasNobody(step)) {"),
    ("a decision with only one way out passes the screen's own check", "lib/process/validate.ts",
     "(out.length < 2 || out.some((edge) => !edge.label?.trim()))) {\n      found.push(problem('decision_branches', key, `${label} needs at least two ways out, each with a name.`))",
     "(out.length < 1 || out.some((edge) => !edge.label?.trim()))) {\n      found.push(problem('decision_branches', key, `${label} needs at least two ways out, each with a name.`))"),
    ("the button that moves a step up is dead (the click alternative to dragging)", "components/domain/process/workspace/step-row.tsx",
     "disabled={number === 1} onClick={() => onMove(-1)}", "disabled={true} onClick={() => onMove(-1)}"),
    ("the vocabulary guard forgets the word 'workflow'", "lib/process/labels.ts",
     "|nodes?|workflows?)\\b/i", "|nodes?)\\b/i"),
    ("the head of a department is allowed as the doer of a step in a process that has no department", "lib/process/validate.ts",
     "if (step.assignee_type === 'department_head' && scope !== 'department') {", "if (step.assignee_type === 'department_head' && scope === 'department') {"),
]


def run_suite(limit=360):
    """Runs the suite; a run that does not end within `limit` seconds is a HANG (a mutant can make a test spin): the whole process tree is killed and the run counts as failed."""
    env = dict(os.environ, NODE_OPTIONS="--max-old-space-size=4096")
    proc = subprocess.Popen(["node", *SUITE], cwd=ROOT, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, env=env)
    hung = False
    try:
        out, _ = proc.communicate(timeout=limit)
    except subprocess.TimeoutExpired:
        hung = True
        subprocess.run(["taskkill", "/T", "/F", "/PID", str(proc.pid)], capture_output=True)
        out, _ = proc.communicate()
    out = out or ""
    fail = re.search(r"^# fail (\d+)", out, re.M)
    tests = re.search(r"^# tests (\d+)", out, re.M)
    failing = [m.group(1).strip() for m in re.finditer(r"^\s*not ok \d+ - (.+)$", out, re.M)][:4]
    if hung:
        failing = ["HUNG: the suite did not finish in %d seconds and was killed" % limit] + failing
    return (1 if hung else proc.returncode), int(tests.group(1)) if tests else None, (int(fail.group(1)) if fail else 0) + (1 if hung else 0), failing


def main():
    files = {m[1] for m in MUTANTS}
    originals = {f: open(f"{ROOT}/{f}", "rb").read() for f in files}
    results = []
    try:
        rc, tests, fail, failing = run_suite()
        results.append({"mutant": "BASELINE (no mutation)", "tests": tests, "failed": fail, "rc": rc})
        if rc != 0 or fail != 0:
            raise SystemExit(f"baseline is not green: tests={tests} fail={fail}")
        only = {int(x) for x in os.environ.get('PB_ONLY', '').split(',') if x.strip()}
        for number, (name, rel, old, new) in enumerate(MUTANTS, start=1):
            if only and number not in only:
                continue
            text = originals[rel].decode("utf-8")
            if text.count(old) != 1:
                results.append({"mutant": name, "file": rel, "error": f"the snippet to break was found {text.count(old)} times, not once"})
                continue
            try:
                open(f"{ROOT}/{rel}", "wb").write(text.replace(old, new).encode("utf-8"))
                rc, tests, fail, failing = run_suite()
                results.append({"number": number, "mutant": name, "file": rel, "caught": (fail or 0) > 0 or rc != 0, "tests": tests, "failed": fail, "first_failing_tests": failing})
            finally:
                open(f"{ROOT}/{rel}", "wb").write(originals[rel])
            print(("CAUGHT " if results[-1].get("caught") else "MISSED ") + "-", name, results[-1].get("first_failing_tests"), flush=True)
    finally:
        for rel, data in originals.items():
            open(f"{ROOT}/{rel}", "wb").write(data)
    restored = all(open(f"{ROOT}/{rel}", "rb").read() == data for rel, data in originals.items())
    mutants = [r for r in results if "caught" in r]
    summary = {"mutants": len(mutants), "caught": sum(1 for r in mutants if r["caught"]), "files_restored_byte_for_byte": restored, "results": results}
    out = os.path.join(os.path.dirname(os.path.abspath(__file__)), "track-c-lead-mutation-result" + ("-part-" + os.environ["PB_ONLY"].replace(",", "") if os.environ.get("PB_ONLY") else "") + ".json")
    open(out, "w", encoding="utf-8").write(json.dumps(summary, indent=2))
    print(json.dumps({k: summary[k] for k in ("mutants", "caught", "files_restored_byte_for_byte")}))
    sys.exit(0 if summary["mutants"] == summary["caught"] and restored else 1)


main()
