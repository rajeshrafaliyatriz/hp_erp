"""
The lead's OWN mutation proof of Track D (the old Department routes closed to the same rights, PB-35), 15 Dec 2026. These six mutants were chosen by the lead after reading the final code;
none of them is one of the agent's own 15.

For each: break ONE protecting thing, run Track D's tests plus the old-route characterization tests, require that at least one FAILS (and record which), restore the file. The shared PHPUnit
lock (D:/g2g-wpa1-work/phpunit.lock) is taken ONCE for the whole run and released at the end; the lock directory is touched before every mutant so the 20 minute stale-lock rule of
phpunit-lock.sh can never fire; the originals are written back in a `finally`, and a byte-for-byte comparison is part of the result. Nothing is ever stopped from outside.

    python -I mutate_track_d_lead.py        (about 8 minutes; PB_ONLY=2 PB_SUFFIX=-round2 re-runs just mutant 2)
"""
import json
import os
import re
import subprocess
import sys
import time

ROOT = "C:/Users/MILAN/Downloads/hp_erp"
LOCK = "D:/g2g-wpa1-work/phpunit.lock"
DOM = f"{ROOT}/app/Domain/Process"
HRMS = f"{ROOT}/app/Http/Controllers/HRMS"
FILTER = "/(OldDoorsTest|OldRoutesTest|CharacterizationFixedOnPurposeTest|CharacterizationTest)/"

MUTANTS = [
    ("a holder of the Department Management row alone is refused at the gate of the old definition routes (the second row is dropped from the gate)",
     f"{DOM}/Authority/OldDoors.php",
     "return 'platformright:' . ProcessScopeAuthority::ADD_PROCESS_LINK . '|' . ProcessScopeAuthority::DEPARTMENT_LINK . ',' . $verb;",
     "return 'platformright:' . ProcessScopeAuthority::ADD_PROCESS_LINK . ',' . $verb;"),
    ("a person whose role may take a step still opens the run after it has finished or been cancelled",
     f"{DOM}/Authority/OldDoors.php",
     "if ($actor->role === null || ($run->status ?? null) !== 'running') {", "if ($actor->role === null) {"),
    ("the old run list shows every run that has ANY assigned step, not only the ones that are the person's",
     f"{DOM}/Authority/OldDoors.php",
     "->whereColumn('mine.run_id', \"$alias.id\")->where('mine.assignee_user_id', $actor->userId);", "->whereColumn('mine.run_id', \"$alias.id\")->whereNotNull('mine.assignee_user_id');"),
    ("everybody is treated as a holder of Edit, so anybody who can see a run may complete a step for somebody else (with a reason)",
     f"{DOM}/Authority/OldDoors.php",
     "$this->authority->can($actor, 'edit', $scope, $place->module_key ?? null),", "true,"),
    ("an organisation-wide or module run can be reached through the old run routes (department_id > 0 dropped from findRun)",
     f"{HRMS}/DepartmentProcessRunController.php",
     "            ->where('sub_institute_id', $actor->tenantId)\n            ->where('department_id', '>', 0)\n            ->first();", "            ->where('sub_institute_id', $actor->tenantId)\n            ->first();"),
    ("a run can be started through the old route from an organisation-wide or module process (department_id > 0 dropped from start)",
     f"{HRMS}/DepartmentProcessRunController.php",
     "            ->where('department_id', '>', 0)\n            ->whereNull('deleted_at')\n            ->first();", "            ->whereNull('deleted_at')\n            ->first();"),
]


def foreign_mutants():
    """Another sweep's marker in the shared tree: while one is there, the results of this sweep are contaminated and must not be trusted."""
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


def touch_lock():
    try:
        os.utime(LOCK, None)
    except OSError:
        pass


def run(stop_early):
    args = ["C:/xampp/php/php", "vendor/phpunit/phpunit/phpunit", "--colors=never", "--no-progress", "--filter", FILTER]
    if stop_early:
        args.append("--stop-on-defect")
    args.append("tests/Feature/ProcessBuilder")
    p = subprocess.run(args, cwd=ROOT, capture_output=True, text=True, timeout=1500)
    out = (p.stdout or "") + (p.stderr or "")
    ok = re.search(r"OK \((\d+) tests?, (\d+) assertions?\)", out)
    summary = re.search(r"Tests: (\d+), Assertions: (\d+)(?:, Errors: (\d+))?(?:, Failures: (\d+))?(?:, Incomplete: (\d+))?", out)
    failing = [m.group(1).strip() for m in re.finditer(r"^\d+\) (\S+)", out, re.M)][:4]
    return p.returncode, (ok.group(0) if ok else (summary.group(0) if summary else out.strip().splitlines()[-1][:160] if out.strip() else "")), failing


def main():
    files = sorted({m[1] for m in MUTANTS})
    results = []
    originals = {}
    acquire()
    try:
        for _ in range(40):                      # up to ~7 minutes for somebody else's mutants to be restored
            if not foreign_mutants():
                break
            touch_lock()
            time.sleep(10)
        else:
            raise SystemExit("another sweep's MUTANT markers are still in the tree: " + str(foreign_mutants()))
        originals = {f: open(f, "rb").read() for f in files}      # read only once the lock is ours
        started = time.time()
        rc, tail, failing = run(False)
        results.append({"mutant": "BASELINE (no mutation)", "rc": rc, "output": tail, "seconds": round(time.time() - started)})
        print("BASELINE", rc, tail, f"({results[-1]['seconds']} s)", flush=True)
        if rc != 0:
            raise SystemExit("baseline is not green: " + tail + " " + str(failing))
        only = {int(n) for n in os.environ.get("PB_ONLY", "").split(",") if n.strip()}   # e.g. PB_ONLY=2 to re-run just that one
        for number, (name, path, old, new) in enumerate(MUTANTS, start=1):
            if only and number not in only:
                continue
            touch_lock()
            raw = originals[path].decode("utf-8")
            crlf = "\r\n" in raw
            text = raw.replace("\r\n", "\n") if crlf else raw
            if text.count(old) != 1:
                results.append({"number": number, "mutant": name, "error": f"the snippet to break was found {text.count(old)} times, not once"})
                print("ERROR  - snippet not found exactly once:", name, flush=True)
                continue
            started = time.time()
            mutated = text.replace(old, new)
            try:
                open(path, "wb").write((mutated.replace("\n", "\r\n") if crlf else mutated).encode("utf-8"))
                rc, tail, failing = run(True)
                clean = not foreign_mutants()
                results.append({"number": number, "mutant": name, "file": os.path.basename(path), "caught": rc != 0, "tree_clean_of_other_mutants": clean, "output": tail,
                                "first_failing": failing, "seconds": round(time.time() - started)})
            finally:
                open(path, "wb").write(originals[path])
            print(("CAUGHT " if results[-1].get("caught") else "MISSED ") + ("" if results[-1].get("tree_clean_of_other_mutants", True) else "(CONTAMINATED by another sweep) ") + f"{number}/{len(MUTANTS)} -",
                  name[:90], results[-1].get("first_failing"), f"({results[-1]['seconds']} s)", flush=True)
    finally:
        for f, data in originals.items():
            open(f, "wb").write(data)
        try:
            os.rmdir(LOCK)
        except OSError:
            pass
    restored = bool(originals) and all(open(f, "rb").read() == data for f, data in originals.items())
    mutants = [r for r in results if "caught" in r]
    summary = {"mutants": len(mutants), "caught": sum(1 for r in mutants if r["caught"]), "errors": sum(1 for r in results if "error" in r), "files_restored_byte_for_byte": restored, "results": results}
    out = os.path.join(os.path.dirname(os.path.abspath(__file__)), "track-d-lead-mutation-result" + os.environ.get("PB_SUFFIX", "") + ".json")
    open(out, "w", encoding="utf-8").write(json.dumps(summary, indent=2))
    print(json.dumps({k: summary[k] for k in ("mutants", "caught", "errors", "files_restored_byte_for_byte")}))
    sys.exit(0 if summary["mutants"] == summary["caught"] and summary["errors"] == 0 and restored else 1)


main()
