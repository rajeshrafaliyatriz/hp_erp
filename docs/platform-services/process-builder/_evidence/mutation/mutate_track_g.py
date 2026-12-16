"""
The lead's OWN mutation proof of Tracks G and H (the design-audit fixes of the Process builder screens and the tests that prove them), 16 Dec 2026. The mutants were chosen by the lead after
reading the final code; none is one of H's ten reverts.

For each: break ONE thing, run the test files that guard it (a run that does not end inside the time limit is counted as caught AND said so), restore the file, compare bytes. One sweep at
a time; nothing else may run in the g2gv0 working tree meanwhile.

    python -I mutate_track_g.py        (about 12 minutes; MG_ONLY=3,5 runs only some; MG_SUFFIX keeps an earlier result file)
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
LIMIT = 300

W = "lib/process/workspace-screen.test.tsx"
C = "lib/process/controls-screen.test.tsx"
R = "lib/process/run-screen.test.tsx"
H = "lib/process/hub-screen.test.tsx"
S = "lib/process/create-sheet-screen.test.tsx"
M = "lib/process/map-screen.test.tsx"

MUTANTS = [
    ("F-02: when the page is clean and published, Start a run is no longer the one filled button", f"{COMP}/workspace/process-workspace.tsx",
     ": canStart ? 'start' : null", ": null", [W]),
    ("F-01: closing the tab or refreshing with unsaved steps no longer asks (the unsaved guard is switched off)", f"{LIB}/../../components/domain/process/workspace/use-editor.ts",
     "useUnsavedGuard(dirty)", "useUnsavedGuard(false)", [W]),
    ("F-01: Start a run, Make a copy, Delete and the back link never ask, even with unsaved edits", f"{COMP}/workspace/process-workspace.tsx",
     "(editor.dirty ? confirm(question) : Promise.resolve(true))", "Promise.resolve(true)", [C]),
    ("Notify: 'Anyone with a role' is offered again for the person a Notify step tells", f"{COMP}/workspace/assignee-editor.tsx",
     " && !(told && choice.value === 'role')", "", [C]),
    ("F-08: 'Open my tasks' is shown to every viewer who can see a task, not only the holder", f"{LIB}/run-state.ts",
     "openTask: holds && step.task !== null,", "openTask: step.task !== null,", ["lib/process/run-state.test.ts", R]),
    ("Notify: the screen's own check no longer asks for a person to tell", f"{LIB}/validate.ts",
     "if (step.step_type === 'notification' && nobodyToTell(step)) {", "if (false) {", ["lib/process/validate.test.ts", C]),
    ("F-22: the sentence about what was just done never clears itself", f"{COMP}/use-notice.ts",
     "const timer = setTimeout(() => setSaid(null), ms)", "const timer = setTimeout(() => undefined, ms)", [R, W]),
    ("F-04: a long step title is cut in the middle of a word again", f"{LIB}/steps.ts",
     "const whole = /\\s/.test(text.charAt(limit)) ? head : head.replace(/\\s+\\S*$/, '')", "const whole = head", ["lib/process/steps.test.ts"]),
    ("F-07: a run is titled by its process name before the person or thing it is about", f"{LIB}/run-state.ts",
     "return run.subject_label?.trim() || run.name?.trim() || run.process_name", "return run.name?.trim() || run.subject_label?.trim() || run.process_name", ["lib/process/run-state.test.ts", R]),
    ("F-12: the paste-a-list count says 'not read' for every note as well as every problem", f"{COMP}/hub/import-dialog.tsx",
     ".filter((issue) => issue.severity === 'problem')", ".filter(() => true)", [S]),
    ("F-03: the title of a step no longer stretches over the whole card", f"{COMP}/workspace/step-row.tsx",
     "after:absolute after:inset-0 after:rounded-lg ", "", [W]),
    ("F-06: the administrator's 'Complete for them' is the loudest button again", f"{COMP}/run/process-run-view.tsx",
     "variant={actions.complete ? 'default' : 'outline'}", "variant=\"default\"", [R]),
    ("F-06: the person whose turn it is sees 'Now' and 'Your turn' together again", f"{COMP}/run/process-run-view.tsx",
     "{yours ? <YourTurnChip /> : <StepStateChip state={step.state} />}", "{yours ? <><StepStateChip state={step.state} /><YourTurnChip /></> : <StepStateChip state={step.state} />}", [R]),
    ("F-10: the Map frame is a fixed 512 px again whatever the number of steps", f"{LIB}/map-layout.ts",
     "return Math.min(Math.max(MAP_FRAME_MIN, chainHeight(Math.max(0, steps))), MAP_FRAME_MAX)", "return MAP_FRAME_MIN", ["lib/process/map-layout.test.ts", M]),
    ("the role-step line no longer tells people that nobody is told by themselves", f"{LIB}/labels.ts",
     "'Nobody is told by themselves. People who can open the Process builder see this step waiting and take it. To tell one person, name them.'", "'People who can open the Process builder see this step waiting and take it.'", [C]),
]


def run_tests(files):
    args = ["node", "--import", "tsx", "--test", *files]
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
    names = re.findall(r"^\s*not ok \d+ - (.+)$", out, re.M)[:4]
    return {"returncode": p.returncode, "pass": int(ok.group(1)) if ok else None, "fail": int(fail.group(1)) if fail else None, "hung": hung, "seconds": round(time.time() - started), "first_failing": names}


def main():
    paths = {os.path.normpath(m[1]): m[1] for m in MUTANTS}
    files = sorted(set(paths.values()))
    originals = {f: open(f, "rb").read() for f in files}
    results = []
    all_tests = sorted({t for m in MUTANTS for t in m[4]})
    only = {int(n) for n in os.environ.get("MG_ONLY", "").split(",") if n.strip()}
    try:
        base = run_tests(all_tests)
        results.append({"mutant": "BASELINE (the test files the mutants use, unmutated)", **base})
        print("BASELINE", base, flush=True)
        if base["fail"] != 0 or base["hung"]:
            raise SystemExit("baseline is not green")
        for number, (name, path, old, new, tests) in enumerate(MUTANTS, start=1):
            if only and number not in only:
                continue
            text = originals[path].decode("utf-8")
            crlf = "\r\n" in text
            probe = text.replace("\r\n", "\n") if crlf else text
            if probe.count(old) != 1:
                results.append({"number": number, "mutant": name, "error": f"the snippet to break was found {probe.count(old)} times, not once"})
                print("ERROR  -", number, name, flush=True)
                continue
            mutated = probe.replace(old, new)
            try:
                open(path, "wb").write((mutated.replace("\n", "\r\n") if crlf else mutated).encode("utf-8"))
                r = run_tests(tests)
                caught = r["hung"] or (r["fail"] or 0) > 0 or r["returncode"] != 0
                results.append({"number": number, "mutant": name, "file": os.path.basename(path), "caught": caught, "tests": tests, **r})
            finally:
                open(path, "wb").write(originals[path])
            print(("CAUGHT " if results[-1]["caught"] else "MISSED ") + f"{number}/{len(MUTANTS)} - {name[:90]}", results[-1]["first_failing"], f"fail={results[-1]['fail']}", "(hung)" if results[-1]["hung"] else "", f"({results[-1]['seconds']} s)", flush=True)
    finally:
        for f, data in originals.items():
            open(f, "wb").write(data)
    restored = all(open(f, "rb").read() == data for f, data in originals.items())
    mutants = [r for r in results if "caught" in r]
    summary = {"mutants": len(mutants), "caught": sum(1 for r in mutants if r["caught"]), "errors": sum(1 for r in results if "error" in r), "files_restored_byte_for_byte": restored, "results": results}
    out = os.path.join(os.path.dirname(os.path.abspath(__file__)), "track-g-lead-mutation-result" + os.environ.get("MG_SUFFIX", "") + ".json")
    open(out, "w", encoding="utf-8").write(json.dumps(summary, indent=2))
    print(json.dumps({k: summary[k] for k in ("mutants", "caught", "errors", "files_restored_byte_for_byte")}))
    sys.exit(0 if summary["mutants"] == summary["caught"] and summary["errors"] == 0 and restored else 1)


main()
