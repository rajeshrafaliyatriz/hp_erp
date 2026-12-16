"""
Follow-up mutants (16 Dec 2026, lead): the survivors of the first backend run that were NOT expected (TE1, TE5, TS5), re-run against the right and the extended tests, plus the mutant of the
fix made the same day (DependencyController::taskOptions). Same scratch copy, same runner. Writes support_projects_followup_mutants.json.
"""
import json
import os

ROOT = "D:/dev/spm/hp_erp"
M = []


def add(mid, desc, file, find, replace, test_path, tests_filter="", expect="killed", note=None):
    d = {"id": mid, "description": desc, "file": file, "find": find, "replace": replace, "path": test_path,
         "tests": tests_filter or os.path.splitext(os.path.basename(test_path))[0]}
    if expect != "killed":
        d["expect"] = expect
    if note:
        d["note"] = note
    M.append(d)


TE = "app/Services/TaskManagement/TaskEditAccess.php"
TET = "tests/Feature/SupportProjects/ScheduleVersionedRouteTest.php"
add("TE1b-archived-by-date-plans", "an project archived by its DATE only still grants authority (now tested separately from the status)", TE, "            ->whereNull('p.archived_at')\n", "", TET, "dt09")
add("TE5b-archived-by-status-plans", "a project archived by its STATUS only still grants authority", TE, "            ->whereRaw(\"UPPER(COALESCE(p.status, '')) <> 'ARCHIVED'\")\n", "", TET, "dt09")
add("TS5b-tenant-scope-dropped", "a task of another organisation can be re-dated (the characterisation test has the cross-organisation case)", "app/Services/TaskManagement/TaskScheduleService.php",
    "$task = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $context['sub_institute_id'])->whereNull('deleted_at')->first();",
    "$task = DB::table('task')->where('id', $taskId)->whereNull('deleted_at')->first();", "tests/Feature/SupportProjects/ScheduleRouteCharacterisationTest.php")
add("DP1-task-picker-names-hidden-tasks", "the dependencies screen's task picker offers the tasks of a hidden Support Project again (fixed 16 Dec 2026 after matrix case VIS-03)", "app/Http/Controllers/Api/TaskManagement/DependencyController.php",
    "->whereNoneHidden($query, ['pt.project_id']);", "->whereNoneHidden($query, []);", "tests/Feature/SupportProjects/ProjectVisibilityReadersTest.php")

out = {
    "_about": "Follow-up mutants of the Support Projects back end, 16 Dec 2026 (see make_support_projects_followup_mutants.py).",
    "root": ROOT, "runner": "phpunit", "php": "php", "phpunit": "vendor/phpunit/phpunit/phpunit", "phpunit_args": [],
    "scan_dirs": ["app"], "lock": "D:/g2g-wpa1-work/phpunit.lock", "state_dir": "D:/dev/sp-scratch/lead/mutate-state-followup", "timeout_s": 600,
    "mutants": M,
}
here = os.path.dirname(os.path.abspath(__file__))
with open(os.path.join(here, "support_projects_followup_mutants.json"), "w", encoding="utf-8") as fh:
    json.dump(out, fh, indent=1)
print(len(M), "follow-up mutants written")
