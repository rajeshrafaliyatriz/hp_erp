"""
The lead's OWN mutation proof of Track A (the run engine), 15 Dec 2026. These eight mutants were chosen by the lead after reading the final engine code; none of them is one of the
agent's own 23.

For each: break ONE thing in the engine, run the engine's tests, require that at least one FAILS (and record which), restore the file. The shared PHPUnit lock
(D:/g2g-wpa1-work/phpunit.lock) is taken ONCE for the whole run and released at the end; the originals are written back in a `finally`, and a byte-for-byte comparison is part of the
result. (Track A once stopped a sweep with TaskStop, which killed a process that held the lock and made every session wait 20 minutes: nothing here is ever stopped from outside.)

    python -I mutate_track_a.py        (about 10 minutes)
"""
import json
import os
import re
import subprocess
import sys
import time

ROOT = "C:/Users/MILAN/Downloads/hp_erp"
LOCK = "D:/g2g-wpa1-work/phpunit.lock"
ENG = f"{ROOT}/app/Domain/Process/Engine"
FILTER = "/(EngineTest|TaskSyncTest|EngineReconcileTest|EngineParallelTest|GraphJoinTest|EngineEventsTest|CharacterizationTest|EngineGuardsTest)/"

MUTANTS = [
    ("a step can be given to a person of ANOTHER organisation (tenant filter removed from 'is this an active member')", f"{ENG}/AssigneeResolver.php",
     "DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->exists();",
     "DB::table('tbluser')->where('id', $userId)->where('status', 1)->whereNull('deleted_at')->exists();"),
    ("a DISABLED person counts as an active member (status test removed)", f"{ENG}/AssigneeResolver.php",
     "DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->exists();",
     "DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->exists();"),
    ("the giver of every step's task is the assignee instead of the person who started the run", f"{ENG}/ProcessTasks.php",
     "$giver = (int) ($run->started_by ?? 0) ?: $assignee;", "$giver = $assignee;"),
    ("a step that is due in hours is due in days (and the other way round)", f"{ENG}/ProcessTasks.php",
     "=== 'hours' ? now()->addHours($value) : now()->addDays($value);", "=== 'hours' ? now()->addDays($value) : now()->addHours($value);"),
    ("a run never finishes by itself", f"{ENG}/ProcessRunEngine.php",
     "$finished = $open === [] && $ended && $run->status === 'running';", "$finished = false;"),
    ("a school year the request names is trusted even when it is not one of the organisation's own", f"{ENG}/ProcessRunEngine.php",
     "->where('syear', $hint)->whereNull('deleted_at')->exists() ? $hint : null;", "->where('syear', $hint)->whereNull('deleted_at')->exists() ? $hint : $hint;"),
    ("a step that was already reached can be started a second time", f"{ENG}/ProcessRunEngine.php",
     "if ($step === null || $this->stepRow((int) $run->id, $key, (int) $run->sub_institute_id)) {", "if ($step === null) {"),
    ("cancelling a run leaves its open tasks open", f"{ENG}/ProcessRunEngine.php",
     "                if ($step->task_id) {\n                    $work->closeFromSource((int) $step->task_id, $tenant, $by->userId, 'Cancelled with the process');\n                }\n", ""),
]


def foreign_mutants():
    """Another sweep's marker in the shared tree (Track B marks its mutants `MUTANT-...`): while one is there, the results of this sweep are contaminated and must not be trusted."""
    hits = []
    for base in ("app", "routes", "config"):
        for root, _dirs, files in os.walk(f"{ROOT}/{base}"):
            for name in files:
                if name.endswith(".php"):
                    try:
                        if "MUTANT" in open(os.path.join(root, name), encoding="utf-8", errors="replace").read():
                            hits.append(os.path.join(root, name).replace(ROOT + "/", ""))
                    except OSError:
                        pass
    return hits


def acquire():
    for _ in range(720):
        try:
            os.mkdir(LOCK)
            return
        except FileExistsError:
            try:
                if time.time() - os.path.getmtime(LOCK) > 20 * 60:
                    os.rmdir(LOCK)
            except OSError:
                pass
            time.sleep(5)
    raise SystemExit("could not get the PHPUnit lock")


def run():
    p = subprocess.run(["C:/xampp/php/php", "vendor/phpunit/phpunit/phpunit", "--colors=never", "--no-progress", "--filter", FILTER, "tests/Feature/ProcessBuilder"],
                       cwd=ROOT, capture_output=True, text=True, timeout=900)
    out = (p.stdout or "") + (p.stderr or "")
    ok = re.search(r"OK \((\d+) tests?, (\d+) assertions?\)", out)
    summary = re.search(r"Tests: (\d+), Assertions: (\d+)(?:, Errors: (\d+))?(?:, Failures: (\d+))?", out)
    failing = [m.group(1).strip() for m in re.finditer(r"^\d+\) (\S+)", out, re.M)][:4]
    return p.returncode, (ok.group(0) if ok else (summary.group(0) if summary else out.strip().splitlines()[-1][:160] if out.strip() else "")), failing


def main():
    files = {m[1] for m in MUTANTS}
    originals = {f: open(f, "rb").read() for f in files}
    results = []
    acquire()
    try:
        for _ in range(40):                      # up to ~7 minutes for somebody else's mutants to be restored
            if not foreign_mutants():
                break
            time.sleep(10)
        else:
            raise SystemExit("another sweep's MUTANT markers are still in the tree: " + str(foreign_mutants()))
        rc, tail, failing = run()
        results.append({"mutant": "BASELINE (no mutation)", "rc": rc, "output": tail})
        if rc != 0:
            raise SystemExit("baseline is not green: " + tail + " " + str(failing))
        for number, (name, path, old, new) in enumerate(MUTANTS, start=1):
            text = originals[path].decode("utf-8")
            if text.count(old) != 1:
                results.append({"number": number, "mutant": name, "error": f"the snippet to break was found {text.count(old)} times, not once"})
                continue
            try:
                open(path, "wb").write(text.replace(old, new).encode("utf-8"))
                rc, tail, failing = run()
                clean = not foreign_mutants()
                results.append({"number": number, "mutant": name, "file": os.path.basename(path), "caught": rc != 0, "tree_clean_of_other_mutants": clean, "output": tail, "first_failing": failing})
            finally:
                open(path, "wb").write(originals[path])
            print(("CAUGHT " if results[-1].get("caught") else "MISSED ") + ("" if results[-1].get("tree_clean_of_other_mutants", True) else "(CONTAMINATED by another sweep) ") + "-", name, results[-1].get("first_failing"), flush=True)
    finally:
        for f, data in originals.items():
            open(f, "wb").write(data)
        try:
            os.rmdir(LOCK)
        except OSError:
            pass
    restored = all(open(f, "rb").read() == data for f, data in originals.items())
    mutants = [r for r in results if "caught" in r]
    summary = {"mutants": len(mutants), "caught": sum(1 for r in mutants if r["caught"]), "files_restored_byte_for_byte": restored, "results": results}
    out = os.path.join(os.path.dirname(os.path.abspath(__file__)), "track-a-lead-mutation-result" + os.environ.get("PB_SUFFIX", "") + ".json")
    open(out, "w", encoding="utf-8").write(json.dumps(summary, indent=2))
    print(json.dumps({k: summary[k] for k in ("mutants", "caught", "files_restored_byte_for_byte")}))
    sys.exit(0 if summary["mutants"] == summary["caught"] and restored else 1)


main()
