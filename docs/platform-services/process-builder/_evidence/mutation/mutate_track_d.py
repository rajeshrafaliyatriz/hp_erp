"""
Track D (close the old doors, finding PB-35): the mutation proof of the rights the old Department process routes now answer to. 15 Dec 2026.

For each mutant: break ONE thing (a gate, a check, a rule), run the tests of the old doors, require that the test written for that behaviour FAILS (and record every test that did),
restore the file. The model is `mutate_track_a.py`, and it keeps that file's rules:

  * the shared PHPUnit lock (D:/g2g-wpa1-work/phpunit.lock) is taken ONCE for the whole sweep and released at the end, and its modification time is renewed between runs so that
    another session's lock script (which clears a lock older than 20 minutes) never takes it from under a mutant that is in the tree;
  * the originals are copied to a folder outside the repository before the first change, written back in a `finally`, and compared byte for byte at the end (CRLF in
    routes/api.php included: every snippet below is inside one line);
  * the sweep refuses to start while ANOTHER sweep's marker is in app/, routes/ or config/ (two sweeps in one working tree contaminate each other), and flags a result if one
    appears while a mutant is in the tree. Nothing here writes that marker into the repository: the mutated text lives in memory and in the file for the length of one run;
  * nothing is ever stopped from outside: a run this script started ends by itself (a mutant that makes a run hang is cut by the timeout of the run the script itself started).

    python -I mutate_track_d.py        (about 8 minutes for 15 mutants)

The one mutant marked `equivalent` is expected to SURVIVE and is in the table on purpose: the engine asks the same question as `claimRefusal`, so asking it first changes no
answer. It documents that the check is a second lock on the same door, not a different one.
"""
import json
import os
import re
import shutil
import subprocess
import sys
import time

ROOT = "C:/Users/MILAN/Downloads/hp_erp"
LOCK = "D:/g2g-wpa1-work/phpunit.lock"
HERE = os.path.dirname(os.path.abspath(__file__))
BACKUP = os.environ.get("PB_BACKUP", "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/7dc3d503-9087-4296-a357-0570d9c09f52/scratchpad/d-originals")
FILTER = "/(OldDoorsTest|CharacterizationFixedOnPurposeTest)/"

ROUTES = f"{ROOT}/routes/api.php"
RUNS = f"{ROOT}/app/Http/Controllers/HRMS/DepartmentProcessRunController.php"
DOORS = f"{ROOT}/app/Domain/Process/Authority/OldDoors.php"

# (what is broken, file, the text to break (found exactly once), what it becomes, the test written for it, equivalent?)
MUTANTS = [
    ("a gate is dropped: DELETE of a process asks for no right", ROUTES,
     "Route::delete('/{id}', [DepartmentProcessController::class, 'destroy'])->middleware($gate('delete'));",
     "Route::delete('/{id}', [DepartmentProcessController::class, 'destroy']);",
     "test_every_definition_route_asks_for_the_right_of_its_own_verb_and_a_run_route_asks_for_none", False),
    ("the wrong verb on a route: the canvas save asks only for View", ROUTES,
     "Route::put('/{id}/canvas', [DepartmentProcessController::class, 'updateCanvas'])->middleware($gate('edit'));",
     "Route::put('/{id}/canvas', [DepartmentProcessController::class, 'updateCanvas'])->middleware($gate('view'));",
     "test_a_view_only_holder_reads_and_never_writes_on_either_row", False),
    ("the wrong verb on a route: making a process asks only for View", ROUTES,
     "Route::post('/', [DepartmentProcessController::class, 'store'])->middleware($gate('add'));",
     "Route::post('/', [DepartmentProcessController::class, 'store'])->middleware($gate('view'));",
     "test_a_view_only_holder_reads_and_never_writes_on_either_row", False),
    ("the gate also lets a module's Platform Services row through", DOORS,
     "'|' . ProcessScopeAuthority::DEPARTMENT_LINK . ',' . $verb;",
     "'|' . ProcessScopeAuthority::DEPARTMENT_LINK . '|/platform-services/workflow?module={module},' . $verb;",
     "test_the_gate_is_the_one_the_brief_gives_two_rows_and_never_a_module_row", False),
    ("the start policy is not asked: a process only builders may start is started by anybody", RUNS,
     "if (($refusal = $this->authority->startRefusal(OldDoors::actor($identity), $process)) !== null) {",
     "if (false && ($refusal = $this->authority->startRefusal(OldDoors::actor($identity), $process)) !== null) {",
     "test_a_process_only_builders_may_start_is_refused_to_everybody_else_and_starts_nothing", False),
    ("cancel is open to everybody who can see the run", RUNS,
     "if (!$this->authority->managesRun($actor, $run)) {",
     "if (false) {",
     "test_a_run_is_cancelled_by_those_who_manage_it_and_refused_to_those_who_only_see_it", False),
    ("skip is open to everybody who can see the run", RUNS,
     "if ($step !== null && $this->authority->completion($actor, $run, $step) === null) {",
     "if (false) {",
     "test_a_step_is_skipped_by_the_person_it_is_for_or_somebody_who_may_act_in_their_place", False),
    ("run visibility is not applied: every run of the organisation can be opened", DOORS,
     "return $this->authority->canViewRun($actor, $run) || $this->waitsForTheRoleOf($actor, $run);",
     "return true;",
     "test_a_person_opens_a_run_only_when_they_have_a_part_in_it_and_otherwise_it_is_not_found", False),
    ("the run list is not narrowed to what the person may see", RUNS,
     "$this->doors->visibleRuns($query, OldDoors::actor($identity));",
     "$identity;",
     "test_the_run_list_shows_the_runs_a_person_may_open_and_no_others", False),
    ("the run list forgets the departments a person heads", DOORS,
     "$w->orWhereIn(\"$alias.department_id\", $headed);",
     "",
     "test_the_run_list_shows_the_runs_a_person_may_open_and_no_others", False),
    ("the run list treats a holder of View on department processes like anybody else", DOORS,
     "if ($this->authority->can($actor, 'view', 'department')) {",
     "if (false) {",
     "test_the_run_list_shows_the_runs_a_person_may_open_and_no_others", False),
    ("a holder of a role cannot open the run that waits for their role (so cannot take the step)", DOORS,
     "return $this->authority->canViewRun($actor, $run) || $this->waitsForTheRoleOf($actor, $run);",
     "return $this->authority->canViewRun($actor, $run);",
     "test_the_holder_of_a_role_opens_a_run_that_waits_for_it_and_only_while_it_does", False),
    ("a step is completed in somebody else's place with no reason asked (a reason is made up)", RUNS,
     "$reason === '' ? null : $reason",
     "$reason === '' ? 'no reason given' : $reason",
     "test_those_who_may_act_in_somebodys_place_complete_their_step_only_with_a_reason_and_it_is_kept", False),
    ("the head of a department is not told to the engine as somebody who may act in a step's place", DOORS,
     "$scope === 'department' && $this->authority->isDepartmentHead($actor, (int) $place->department_id),",
     "false,",
     "test_the_caller_says_who_may_act_in_somebodys_place", False),
    ("a holder of Edit is not told to the engine as somebody who may act in a step's place", DOORS,
     "$this->authority->can($actor, 'edit', $scope, $place->module_key ?? null),",
     "false,",
     "test_the_caller_says_who_may_act_in_somebodys_place", False),
    ("the authority's claim check is not asked first (the engine asks the same question)", RUNS,
     "&& ($refusal = $this->authority->claimRefusal($actor, $step, $this->doors->definitionOf($run, (string) $nodeKey))) !== null) {",
     "&& false) {",
     "(none: equivalent, the engine refuses the same person in the same words)", True),
]


def foreign_markers():
    """Another sweep's marker in the shared tree (the word every sweep marks its mutants with): while one is there, the results of this sweep cannot be trusted."""
    word = "MUT" + "ANT"
    hits = []
    for base in ("app", "routes", "config"):
        for root, _dirs, files in os.walk(f"{ROOT}/{base}"):
            for name in files:
                if name.endswith(".php"):
                    try:
                        if word in open(os.path.join(root, name), encoding="utf-8", errors="replace").read():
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


def keep_lock_fresh():
    try:
        os.utime(LOCK, None)
    except OSError:
        pass


def run():
    try:
        p = subprocess.run(["C:/xampp/php/php", "vendor/phpunit/phpunit/phpunit", "--colors=never", "--no-progress", "--filter", FILTER, "tests/Feature/ProcessBuilder"],
                           cwd=ROOT, capture_output=True, text=True, timeout=420)
    except subprocess.TimeoutExpired:
        return 124, "timed out (the mutant made a run hang)", []
    out = (p.stdout or "") + (p.stderr or "")
    ok = re.search(r"OK \((\d+) tests?, (\d+) assertions?\)", out)
    summary = re.search(r"Tests: (\d+), Assertions: (\d+)(?:, Errors: (\d+))?(?:, Failures: (\d+))?", out)
    failing = [m.group(1).strip() for m in re.finditer(r"^\d+\) \S+::(\S+)", out, re.M)]
    return p.returncode, (ok.group(0) if ok else (summary.group(0) if summary else out.strip().splitlines()[-1][:160] if out.strip() else "")), failing


def main():
    files = sorted({m[1] for m in MUTANTS})
    originals = {f: open(f, "rb").read() for f in files}
    results = []

    os.makedirs(BACKUP, exist_ok=True)
    for f, data in originals.items():
        open(os.path.join(BACKUP, os.path.basename(f)), "wb").write(data)      # a copy outside the repository, in case this process is ever killed from outside

    acquire()
    try:
        for _ in range(40):                      # up to ~7 minutes for somebody else's mutants to be restored
            if not foreign_markers():
                break
            time.sleep(10)
        else:
            raise SystemExit("another sweep's markers are still in the tree: " + str(foreign_markers()))

        rc, tail, failing = run()
        results.append({"mutant": "BASELINE (no mutation)", "rc": rc, "output": tail})
        if rc != 0:
            raise SystemExit("baseline is not green: " + tail + " " + str(failing))

        for number, (name, path, old, new, expected, equivalent) in enumerate(MUTANTS, start=1):
            keep_lock_fresh()
            text = originals[path].decode("utf-8")
            if text.count(old) != 1:
                results.append({"number": number, "mutant": name, "error": f"the snippet to break was found {text.count(old)} times, not once"})
                continue
            try:
                open(path, "wb").write(text.replace(old, new).encode("utf-8"))
                rc, tail, failing = run()
                clean = not foreign_markers()
                results.append({
                    "number": number, "mutant": name, "file": os.path.basename(path), "caught": rc != 0, "equivalent_expected": equivalent,
                    "its_own_test": expected, "its_own_test_failed": any(expected == f for f in failing), "tree_clean_of_other_sweeps": clean,
                    "output": tail, "failing_tests": failing,
                })
            finally:
                open(path, "wb").write(originals[path])
            r = results[-1]
            verdict = "CAUGHT " if r.get("caught") else ("SURVIVED (expected: equivalent) " if equivalent else "MISSED ")
            print(verdict + ("" if r.get("tree_clean_of_other_sweeps", True) else "(CONTAMINATED by another sweep) ") + "-", name, "| own test red:", r.get("its_own_test_failed"), flush=True)
    finally:
        for f, data in originals.items():
            open(f, "wb").write(data)
        try:
            os.rmdir(LOCK)
        except OSError:
            pass

    restored = all(open(f, "rb").read() == data for f, data in originals.items())
    mutants = [r for r in results if "caught" in r]
    real = [r for r in mutants if not r["equivalent_expected"]]
    summary = {
        "mutants": len(mutants), "to_be_caught": len(real), "caught": sum(1 for r in real if r["caught"]), "own_test_red": sum(1 for r in real if r["its_own_test_failed"]),
        "equivalent_expected_to_survive": sum(1 for r in mutants if r["equivalent_expected"]), "equivalent_survived": sum(1 for r in mutants if r["equivalent_expected"] and not r["caught"]),
        "files_restored_byte_for_byte": restored, "results": results,
    }
    out = os.path.join(HERE, "track-d-mutation-result" + os.environ.get("PB_SUFFIX", "") + ".json")
    open(out, "w", encoding="utf-8").write(json.dumps(summary, indent=2))
    print(json.dumps({k: summary[k] for k in ("mutants", "to_be_caught", "caught", "own_test_red", "equivalent_expected_to_survive", "equivalent_survived", "files_restored_byte_for_byte")}))
    sys.exit(0 if summary["to_be_caught"] == summary["caught"] == summary["own_test_red"] and restored else 1)


main()
