"""
The lead's OWN mutation proof of the back-end fixes made on 15-16 Dec 2026 after the cold review and the design audit (import-create, a real Notify step, the required note,
one step numbering, the "done for somebody else" fact, the migrator's read-back, the server's words). The mutants were chosen by the lead after reading the final code.

For each: break ONE protecting thing, run the tests that guard it, require that at least one FAILS (and record which), restore the file. The shared PHPUnit lock
(D:/g2g-wpa1-work/phpunit.lock) is taken ONCE for the whole run and released at the end; the lock directory is touched before every mutant so the 20 minute stale-lock rule of
phpunit-lock.sh can never fire on a long sweep; the originals are written back in a `finally`, and a byte-for-byte comparison is part of the result. Nothing is ever stopped from
outside (a TaskStop on a process that holds the lock makes every session wait 20 minutes). Do not run the real-stack end-to-end while this runs: the servers read the files that are mutated.

    python -I mutate_review_fixes.py        (set RF_ONLY=3,5 to run only some; RF_SUFFIX to keep an earlier result file)

A mutant that no test catches is a finding about the tests: it is listed as MISSED with the snippet, and the summary says so.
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
TESTS = [
    "tests/Feature/ProcessBuilder/ReviewFixesTest.php",
    "tests/Feature/ProcessBuilder/ImportTest.php",
    "tests/Feature/ProcessBuilder/LegacyMigrationTest.php",
    "tests/Unit/Process/GraphValidatorTest.php",
    "tests/Unit/Process/WordingTest.php",
]

MUTANTS = [
    ("import-create: the pasted text sent as `spec` (a string, the screen's own body) is no longer read (only source_text is)",
     f"{DOM}/Library/ProcessStore.php",
     "$text = $from['source_text'] ?? (is_string($from['spec'] ?? null) ? $from['spec'] : null);", "$text = $from['source_text'] ?? null;"),
    ("a Notify step finds nobody to tell (the person is looked for only for the steps a person does)",
     f"{DOM}/Engine/ProcessRunEngine.php",
     "[$assignee, $refused, $refusedId] = ($auto && ! $notice) || $waiting ? [null, null, null] :", "[$assignee, $refused, $refusedId] = $auto || $waiting ? [null, null, null] :"),
    ("a Notify step never queues its notice (tell() does nothing for a person it found)",
     f"{DOM}/Engine/ProcessRunEngine.php",
     "        if ($person) {\n            $words = trim(strip_tags((string) ($step['description'] ?? '')));", "        if (false) {\n            $words = trim(strip_tags((string) ($step['description'] ?? '')));"),
    ("a person who has left is told nothing and the history stays silent about it",
     f"{DOM}/Engine/ProcessRunEngine.php",
     "            return;\n        }\n        if ($refused !== null) {\n            $this->emit($run, $runStepId, 'process.step.attention', null, ['step_node_key' => $key, 'reason' => $refused, 'assignee' => $refusedId], $work);   // the person who was refused, by id\n        }\n    }\n\n    /** Record where the run stands",
     "            return;\n        }\n        if (false) {\n            $this->emit($run, $runStepId, 'process.step.attention', null, ['step_node_key' => $key, 'reason' => $refused, 'assignee' => $refusedId], $work);   // the person who was refused, by id\n        }\n    }\n\n    /** Record where the run stands"),
    ("a step that asks for a short note is completed without one (the server guard dropped)",
     f"{DOM}/Engine/ProcessRunEngine.php",
     "if ($this->asksForNote($step) && trim((string) $notes) === '') {", "if (false) {"),
    ("the task counts only the steps a person does (humanSteps) and says 2 of 2 where the run page says 3 of 4",
     f"{DOM}/Engine/ProcessRunEngine.php",
     "$numbered = $graph->numberedSteps();", "$numbered = $graph->humanSteps();"),
    ("numberedSteps counts Start and End too",
     f"{DOM}/Graph/ProcessGraph.php",
     "fn (string $key) => ! in_array($this->type($key), ['start', 'end'], true)));\n    }\n\n    // ── ways forward", "fn (string $key) => true));\n    }\n\n    // ── ways forward"),
    ("finishing a step's task for somebody else leaves no trace of whom it was for",
     f"{DOM}/Engine/ProcessRunEngine.php",
     "if ($via === 'task' && $runStep->assignee_user_id && (int) $runStep->assignee_user_id !== (int) $actor) {", "if (false) {"),
    ("the notice is written as a task notice (type task_assigned) instead of a process notice",
     f"{DOM}/Engine/RunWork.php",
     "$bell['task'] === null ? 'process_notice' : 'task_assigned'", "'task_assigned'"),
    ("Publish accepts a Notify step with nobody to tell (the whole Notify rule dropped)",
     f"{DOM}/Graph/GraphValidator.php",
     "            if ($type === 'notification') {\n                // A Notify step tells ONE person", "            if (false) {\n                // A Notify step tells ONE person"),
    ("Publish accepts a role as the person a Notify step tells",
     f"{DOM}/Graph/GraphValidator.php",
     "if ($kind === '' || $kind === 'role' || ($value === '' && in_array($kind, self::NEEDS_VALUE, true))) {\n                    $problems[] = new Problem('no_one_told'",
     "if ($kind === '' || ($value === '' && in_array($kind, self::NEEDS_VALUE, true))) {\n                    $problems[] = new Problem('no_one_told'"),
    ("the migrator finds differences and says nothing (the read-back result is never acted on)",
     f"{DOM}/Legacy/LegacyMigrator.php",
     "            if ($differences !== []) {\n                throw new \\RuntimeException('Read-back found '", "            if (false) {\n                throw new \\RuntimeException('Read-back found '"),
    ("the read-back never compares a step's own fields (a value the server cut passes)",
     f"{DOM}/Legacy/LegacyMigrator.php",
     "                    if (! $same($got->{$column}, $step[$column])) {", "                    if (false) {"),
    ("an insert the server skipped passes for 'already there'",
     f"{DOM}/Legacy/LegacyMigrator.php",
     "if (! $p['exists'] && ! DB::table('department_processes')->where('sub_institute_id', $tenant)->where('legacy_ref', $p['legacy_ref'])->exists()) {", "if (false) {"),
    ("the server words the run starter in the past tense again (the catalogue label)",
     f"{DOM}/Library/Wording.php",
     "'run_starter' => ['label' => 'The person who starts the process',", "'run_starter' => ['label' => 'The person who started it',"),
    ("a Notify step no longer says who it tells in the server's words",
     f"{DOM}/Library/Wording.php",
     "if (! self::isHuman($stepType) && $stepType !== 'notification') {", "if (! self::isHuman($stepType)) {"),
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
    for _ in range(4000):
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
    args = ["C:/xampp/php/php", "vendor/phpunit/phpunit/phpunit", "--colors=never", "--no-progress"]
    if stop_early:
        args.append("--stop-on-defect")
    args += TESTS
    p = subprocess.run(args, cwd=ROOT, capture_output=True, text=True, timeout=1500)
    out = (p.stdout or "") + (p.stderr or "")
    ok = re.search(r"OK \((\d+) tests?, (\d+) assertions?\)", out)
    summary = re.search(r"Tests: (\d+), Assertions: (\d+)(?:, Errors: (\d+))?(?:, Failures: (\d+))?", out)
    failing = [m.group(1).strip() for m in re.finditer(r"^\d+\) (\S+)", out, re.M)][:4]
    return p.returncode, (ok.group(0) if ok else (summary.group(0) if summary else out.strip().splitlines()[-1][:160] if out.strip() else "")), failing


def main():
    files = sorted({m[1] for m in MUTANTS})
    results = []
    originals = {}
    acquire()
    try:
        for _ in range(40):
            if not foreign_mutants():
                break
            touch_lock()
            time.sleep(10)
        else:
            raise SystemExit("another sweep's MUTANT markers are still in the tree: " + str(foreign_mutants()))
        originals = {f: open(f, "rb").read() for f in files}
        started = time.time()
        rc, tail, failing = run(False)
        results.append({"mutant": "BASELINE (no mutation)", "rc": rc, "output": tail, "seconds": round(time.time() - started)})
        print("BASELINE", rc, tail, f"({results[-1]['seconds']} s)", flush=True)
        if rc != 0:
            raise SystemExit("baseline is not green: " + tail + " " + str(failing))
        only = {int(n) for n in os.environ.get("RF_ONLY", "").split(",") if n.strip()}
        for number, (name, path, old, new) in enumerate(MUTANTS, start=1):
            if only and number not in only:
                continue
            touch_lock()
            text = originals[path].decode("utf-8").replace("\r\n", "\n")
            was_crlf = b"\r\n" in originals[path]
            if text.count(old) != 1:
                results.append({"number": number, "mutant": name, "error": f"the snippet to break was found {text.count(old)} times, not once"})
                print("ERROR  - snippet not found exactly once:", name, flush=True)
                continue
            mutated = text.replace(old, new)
            if was_crlf:
                mutated = mutated.replace("\n", "\r\n")
            started = time.time()
            try:
                open(path, "wb").write(mutated.encode("utf-8"))
                rc, tail, failing = run(True)
                results.append({"number": number, "mutant": name, "file": os.path.basename(path), "caught": rc != 0, "output": tail, "first_failing": failing, "seconds": round(time.time() - started)})
            finally:
                open(path, "wb").write(originals[path])
            print(("CAUGHT " if results[-1].get("caught") else "MISSED ") + f"{number}/{len(MUTANTS)} -", name[:90], results[-1].get("first_failing"), f"({results[-1]['seconds']} s)", flush=True)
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
    out = os.path.join(os.path.dirname(os.path.abspath(__file__)), "review-fixes-lead-mutation-result" + os.environ.get("RF_SUFFIX", "") + ".json")
    open(out, "w", encoding="utf-8").write(json.dumps(summary, indent=2))
    print(json.dumps({k: summary[k] for k in ("mutants", "caught", "errors", "files_restored_byte_for_byte")}))
    sys.exit(0 if summary["mutants"] == summary["caught"] and summary["errors"] == 0 and restored else 1)


main()
