"""
Mutation proof for the lead's hunks in the shared task code (Process Builder, 15 Dec 2026).

For each mutant: break ONE thing in LinkedTaskService.php / TaskPublisher.php, run the one test that is supposed to notice, require that it FAILS, restore the file.
The shared PHPUnit lock (D:/g2g-wpa1-work/phpunit.lock) is held for the whole run, as the other sessions' mutation scripts do, so nobody else's test run sees a broken file;
the original text is written back in a `finally`, and a final byte-for-byte comparison with the starting copy is part of the result.

    python -I mutate_lead_hunks.py        (from the hp_erp root; takes about two minutes)
"""
import json
import os
import subprocess
import sys
import time

ROOT = "C:/Users/MILAN/Downloads/hp_erp"
LOCK = "D:/g2g-wpa1-work/phpunit.lock"
TEST = "tests/Feature/ProcessBuilder/LinkedTaskProcessStepTest.php"
LTS = f"{ROOT}/app/Services/TaskManagement/LinkedTaskService.php"
PUB = f"{ROOT}/app/Services/Tasks/TaskPublisher.php"

MUTANTS = [
    ("the engine's own refusal guard removed (it would be asked about its own move)", LTS,
     "        if (self::$applyingFromSource) {\n            return null;   // the engine itself is moving this task\n        }\n", "",
     "test_the_engine_is_not_told_about_a_change_the_engine_itself_is_making"),
    ("a person's completion written as 'from the source' (approval chain and evidence skipped)", LTS,
     "? ['remarks' => 'Completed in the process', 'from_source' => false]", "? ['remarks' => 'Completed in the process', 'from_source' => true]",
     "test_the_run_view_completes_the_task_as_the_persons_own_and_a_source_change_stays_a_source_change"),
    ("the engine told only when the linked-task switch is on", LTS,
     "        $this->notifyProcessEngine($tenantId, $taskId, $newStatus, $actorId);\n\n        if (! self::enabled()) {\n            return;\n        }",
     "        if (! self::enabled()) {\n            return;\n        }\n\n        $this->notifyProcessEngine($tenantId, $taskId, $newStatus, $actorId);",
     "test_the_engine_is_told_a_step_task_changed_status_even_while_the_linked_task_switch_is_off"),
    ("the echo guard removed from the status hook", LTS,
     "    public function onTaskStatusChanged(int $tenantId, int $taskId, string $newStatus, int $actorId): void\n    {\n        if (self::$applyingFromSource) {\n            return;\n        }\n",
     "    public function onTaskStatusChanged(int $tenantId, int $taskId, string $newStatus, int $actorId): void\n    {\n",
     "test_the_engine_is_not_told_about_a_change_the_engine_itself_is_making"),
    ("fail-open removed from the hook: an engine fault escapes it (the writer's own guard would hide this one, so the test calls the hook directly)", LTS,
     "        try {\n            app($engine)->onTaskStatusChanged($tenantId, $taskId, $newStatus, $actorId);\n        } catch (\\Throwable $e) {\n            report($e);\n        }\n",
     "        app($engine)->onTaskStatusChanged($tenantId, $taskId, $newStatus, $actorId);\n",
     "test_the_hook_itself_swallows_an_engine_fault_so_no_other_caller_can_be_broken_by_it"),
    ("fail-open removed from the refusal prelude: an engine fault blocks every completion", LTS,
     "        try {\n            return app($engine)->refusalFor($tenantId, $taskId, $what);\n        } catch (\\Throwable $e) {\n            report($e);\n\n            return null;\n        }\n",
     "        return app($engine)->refusalFor($tenantId, $taskId, $what);\n",
     "test_a_faulting_engine_never_turns_a_completed_task_into_an_error"),
    ("changing a step's assignee in Task Management no longer refused", LTS,
     "        if ((string) $link->source_type === self::PROCESS_STEP) {\n            return 'This task is a step of a process. Change who does it in the process, and the task follows.';\n        }\n", "",
     "test_changing_who_does_a_step_in_task_management_is_refused_with_a_pointer_to_the_process"),
    ("the page prefetch removed (one query per task again)", LTS,
     "self::$processLinks = $stepIds === [] ? null : $this->processStepRows($tenantId, $stepIds);", "self::$processLinks = null;",
     "test_a_page_of_step_tasks_is_described_without_one_query_per_row"),
    ("the chip label no longer names the process", LTS,
     "'label' => 'Process: ' . $row->run_name", "'label' => 'Process step'",
     "test_a_step_task_says_which_process_it_belongs_to_and_where_that_opens"),
    ("the engine's refusal ignored", LTS,
     "        $process = $this->processRefusal($tenantId, $taskId, $what);\n        if ($process !== null) {\n            return $process;\n        }\n", "",
     "test_the_engine_may_refuse_a_completion_somebody_else_makes_and_its_sentence_is_the_one_shown"),
    ("TaskPublisher title cut back to 255", PUB,
     "mb_substr($title, 0, 191)", "mb_substr($title, 0, 255)",
     "test_a_step_title_longer_than_the_column_is_cut_at_191_and_the_school_year_may_be_a_string"),
]


def acquire():
    for _ in range(720):
        try:
            os.mkdir(LOCK)
            return
        except FileExistsError:
            time.sleep(5)
    raise SystemExit("could not get the PHPUnit lock")


def run(test):
    p = subprocess.run(["C:/xampp/php/php", "vendor/phpunit/phpunit/phpunit", "--colors=never", "--no-progress", "--filter", test, TEST],
                       cwd=ROOT, capture_output=True, text=True, timeout=300)
    tail = (p.stdout or "").strip().splitlines()[-3:]
    return p.returncode, " | ".join(tail)[:200]


def main():
    originals = {f: open(f, "rb").read() for f in {LTS, PUB}}
    results = []
    acquire()
    try:
        rc, tail = run("test_")        # the whole file first: it must be green before any mutation counts
        results.append({"mutant": "BASELINE (no mutation)", "tests_failed": rc != 0, "output": tail})
        if rc != 0:
            raise SystemExit("baseline is not green: " + tail)
        for name, path, old, new, test in MUTANTS:
            text = originals[path].decode("utf-8")
            if text.count(old) != 1:
                results.append({"mutant": name, "error": f"the snippet to break was found {text.count(old)} times, not once"})
                continue
            try:
                open(path, "wb").write(text.replace(old, new).encode("utf-8"))
                rc, tail = run(test)
                results.append({"mutant": name, "caught_by": test, "caught": rc != 0, "output": tail})
            finally:
                open(path, "wb").write(originals[path])
    finally:
        for f, data in originals.items():
            open(f, "wb").write(data)
        try:
            os.rmdir(LOCK)
        except OSError:
            pass
    restored = all(open(f, "rb").read() == data for f, data in originals.items())
    summary = {"mutants": len([r for r in results if 'caught' in r]), "caught": len([r for r in results if r.get('caught')]), "files_restored_byte_for_byte": restored, "results": results}
    out = os.path.join(os.path.dirname(os.path.abspath(__file__)), "lead-hunks-mutation-result.json")
    open(out, "w", encoding="utf-8").write(json.dumps(summary, indent=2))
    print(json.dumps({k: summary[k] for k in ("mutants", "caught", "files_restored_byte_for_byte")}))
    for r in results:
        print(("CAUGHT " if r.get("caught") else ("BASELINE" if "BASELINE" in r["mutant"] else "MISSED ")), "-", r["mutant"])
    sys.exit(0 if summary["mutants"] == summary["caught"] and restored else 1)


main()
