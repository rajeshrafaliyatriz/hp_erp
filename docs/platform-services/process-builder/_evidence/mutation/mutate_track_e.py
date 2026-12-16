"""
The lead's OWN mutation proof of Track E (first-time-user polish of the Process builder screens, front end), 15 Dec 2026. These nine mutants were chosen by the lead after reading the
final code; none of them is one of the agent's own 19.

For each: break ONE thing, run the whole `lib/process` test set (about 50 s when it is healthy), require that at least one test FAILS (a run that does not end inside the time limit is
counted as caught AND said so: a failing bare `assert.ok` makes Node's runner spin, the agent met it, and the whole process tree is then killed), restore the file, compare bytes.

    python -I mutate_track_e.py        (about 8 minutes)
"""
import json
import os
import re
import subprocess
import sys
import time

ROOT = "C:/Users/MILAN/Downloads/g2gv0"
COMP = f"{ROOT}/components/domain/process"
LIB = f"{ROOT}/lib/process"
LIMIT = 240   # seconds a healthy run is nowhere near (50 s)

MUTANTS = [
    ("a draft with nothing unsaved and nothing changed keeps Publish quiet (the 'not published yet' reason is gone)", f"{COMP}/workspace/process-workspace.tsx",
     "const publishIsLoud = detail.status !== 'active' || editor.dirty", "const publishIsLoud = false || editor.dirty"),
    ("'Your turn' marks every step of mine, not only the one that is waiting", f"{LIB}/run-state.ts",
     "return isRunning(run) && step.state === 'now' && isHolder(step, viewer)", "return isRunning(run) && isHolder(step, viewer)"),
    ("'Your turn' is still shown after the run has been cancelled or finished", f"{LIB}/run-state.ts",
     "return isRunning(run) && step.state === 'now' && isHolder(step, viewer)", "return step.state === 'now' && isHolder(step, viewer)"),
    ("every assigned person is told 'Waiting on you' (anybody with a person on the step counts as the viewer)", f"{LIB}/run-state.ts",
     "const yours = (who: number | null) => isHolder({ assignee_user_id: who }, { id: viewerId })", "const yours = (who: number | null) => who !== null"),
    ("'Waiting on Ravi Nair and you' (the person looking is no longer named first)", f"{LIB}/run-state.ts",
     "const names = you ? ['you', ...others] : others", "const names = you ? [...others, 'you'] : others"),
    ("the Restore confirmation stops saying that runs already going are not affected", f"{COMP}/workspace/history-tab.tsx",
     "come back as the working copy, nothing is published, and runs already going are not affected.", "come back as the working copy, nothing is published."),
    ("a department's process is placed under the name with no 'In the department'", f"{LIB}/catalog.ts",
     "`In the department ${process.department_name}`", "`${process.department_name}`"),
    ("a person who may not add a process anywhere is still shown the New process button (the catalogue's answer is ignored)", f"{COMP}/hub/process-hub.tsx",
     "const mayCreate = canManage && (catalogData?.can_add ?? true)", "const mayCreate = canManage"),
    ("the first version's line in History reads something other than 'The first version'", f"{COMP}/workspace/history-tab.tsx",
     ": 'The first version')", ": 'Version')"),
]


def run_tests():
    args = ["node", "--import", "tsx", "--test", "lib/process/**/*.test.ts", "lib/process/**/*.test.tsx"]
    started = time.time()
    p = subprocess.Popen(args, cwd=ROOT, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    try:
        raw, _ = p.communicate(timeout=LIMIT)
        hung = False
    except subprocess.TimeoutExpired:
        subprocess.run(["taskkill", "/PID", str(p.pid), "/T", "/F"], capture_output=True)
        raw, _ = p.communicate()
        hung = True
    out = (raw or b"").decode("utf-8", "replace")
    fail = re.search(r"^# fail (\d+)", out, re.M)
    ok = re.search(r"^# pass (\d+)", out, re.M)
    names = re.findall(r"^not ok \d+ - (.+)$", out, re.M)[:4]
    return {"returncode": p.returncode, "pass": int(ok.group(1)) if ok else None, "fail": int(fail.group(1)) if fail else None, "hung": hung, "seconds": round(time.time() - started), "first_failing": names}


def main():
    files = sorted({m[1] for m in MUTANTS})
    originals = {f: open(f, "rb").read() for f in files}
    results = []
    try:
        base = run_tests()
        results.append({"mutant": "BASELINE (no mutation)", **base})
        print("BASELINE", base, flush=True)
        if base["fail"] != 0 or base["hung"]:
            raise SystemExit("baseline is not green")
        for number, (name, path, old, new) in enumerate(MUTANTS, start=1):
            text = originals[path].decode("utf-8")
            crlf = "\r\n" in text
            probe = text.replace("\r\n", "\n") if crlf else text
            if probe.count(old) != 1:
                results.append({"number": number, "mutant": name, "error": f"the snippet to break was found {probe.count(old)} times, not once"})
                print("ERROR  -", name, flush=True)
                continue
            mutated = probe.replace(old, new)
            try:
                open(path, "wb").write((mutated.replace("\n", "\r\n") if crlf else mutated).encode("utf-8"))
                r = run_tests()
                caught = r["hung"] or (r["fail"] or 0) > 0 or r["returncode"] != 0
                results.append({"number": number, "mutant": name, "file": os.path.basename(path), "caught": caught, **r})
            finally:
                open(path, "wb").write(originals[path])
            print(("CAUGHT " if results[-1]["caught"] else "MISSED ") + f"{number}/{len(MUTANTS)} - {name[:90]}", results[-1]["first_failing"], f"fail={results[-1]['fail']}", "(hung)" if results[-1]["hung"] else "", f"({results[-1]['seconds']} s)", flush=True)
    finally:
        for f, data in originals.items():
            open(f, "wb").write(data)
    restored = all(open(f, "rb").read() == data for f, data in originals.items())
    mutants = [r for r in results if "caught" in r]
    summary = {"mutants": len(mutants), "caught": sum(1 for r in mutants if r["caught"]), "errors": sum(1 for r in results if "error" in r), "files_restored_byte_for_byte": restored, "results": results}
    out = os.path.join(os.path.dirname(os.path.abspath(__file__)), "track-e-lead-mutation-result" + os.environ.get("PB_SUFFIX", "") + ".json")
    open(out, "w", encoding="utf-8").write(json.dumps(summary, indent=2))
    print(json.dumps({k: summary[k] for k in ("mutants", "caught", "errors", "files_restored_byte_for_byte")}))
    sys.exit(0 if summary["mutants"] == summary["caught"] and summary["errors"] == 0 and restored else 1)


main()
