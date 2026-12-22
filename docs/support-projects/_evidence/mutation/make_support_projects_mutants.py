"""
Writes support_projects_mutants.json: the mutation spec of the Support Projects BACK END (16 Dec 2026, lead). Each mutant breaks ONE decision of the code; its named tests must go red.
Run the proof in a SCRATCH COPY of hp_erp (root D:/dev/spm/hp_erp) so that no agent or session running tests in the shared tree ever sees a mutant:

    python -I make_support_projects_mutants.py
    python -I sp_mutate.py support_projects_mutants.json --check
    python -I sp_mutate.py support_projects_mutants.json --out support_projects_mutants_result.json

Two mutants are declared survivors (TS8, TS9) with the reason: they are unobservable on SQLite with one connection; the MariaDB two-writers run (e2e/sp_concurrency_run.sh) is their proof.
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


# ---- ProjectVisibility (D12): who sees a Support Project -----------------------------------------------------------------------------------------------------------------
PV = "app/Services/TaskManagement/ProjectVisibility.php"
PVT = "tests/Feature/SupportProjects/ProjectVisibilityReadersTest.php"
RIGHTS = "((int) ($project->created_by ?? 0) === $user || (int) ($project->manager_id ?? 0) === $user || (int) ($project->sponsor_id ?? 0) === $user)"
ROW_TAIL = "        return $this->seesAll();\n    }\n\n    /**\n     * The same rule for a project id"
add("PV1-no-creator", "a project's creator no longer sees its Support Project", PV, RIGHTS, "((int) ($project->manager_id ?? 0) === $user || (int) ($project->sponsor_id ?? 0) === $user)", PVT)
add("PV2-no-manager", "the manager no longer sees it", PV, RIGHTS, "((int) ($project->created_by ?? 0) === $user || (int) ($project->sponsor_id ?? 0) === $user)", PVT)
add("PV3-no-sponsor", "the sponsor no longer sees it", PV, RIGHTS, "((int) ($project->created_by ?? 0) === $user || (int) ($project->manager_id ?? 0) === $user)", PVT)
add("PV4-no-member", "a member no longer sees it", PV, "DB::table('task_management_project_members')->where('project_id', $project->id)->where('user_id', $user)->exists()", "false", PVT)
add("PV5-view-right-ignored", "a holder of the Support Projects VIEW right no longer sees it (row rule)", PV, ROW_TAIL, ROW_TAIL.replace("$this->seesAll()", "false"), PVT)
add("PV6-everybody-sees", "everybody sees every Support Project (row rule)", PV, ROW_TAIL, ROW_TAIL.replace("$this->seesAll()", "true"), PVT)
add("PV7-sql-kind-inverted", "the SQL condition keeps SUPPORT rows and hides STANDARD ones", PV, "COALESCE({$alias}.project_kind, 'STANDARD') <> 'SUPPORT'", "COALESCE({$alias}.project_kind, 'STANDARD') = 'SUPPORT'", PVT)
add("PV8-whereVisible-noop", "whereVisible adds no condition (every list reader leaks)", PV, "            $query->whereRaw($sql[0], $sql[1]);\n        }\n    }\n\n    /**\n     * The condition as SQL",
    "            $unused = $sql;\n        }\n    }\n\n    /**\n     * The condition as SQL", PVT)
add("PV9-sql-view-right-ignored", "the SQL condition ignores the VIEW right (holders are filtered like strangers)", PV, "if (! SupportProjects::ready() || $this->seesAll()) {", "if (! SupportProjects::ready()) {", PVT)
add("PV10-sql-no-member", "the SQL condition drops the member branch", PV, "OR EXISTS (SELECT 1 FROM task_management_project_members pvm WHERE pvm.project_id = {$alias}.id AND pvm.user_id = ?))", "OR ({$alias}.id < 0 AND ? > 0))", PVT)

# ---- TaskEditAccess (D5): the project manager's authority -------------------------------------------------------------------------------------------------------------------
TE = "app/Services/TaskManagement/TaskEditAccess.php"
TET = "tests/Feature/SupportProjects/ScheduleVersionedRouteTest.php"
add("TE1-archived-project-plans", "an ARCHIVED project's manager may still re-date its tasks", TE, "            ->whereNull('p.archived_at')\n", "", TET, "dt09")
add("TE2-year-scope-dropped", "a project of another school year grants authority", TE, "            ->where('p.syear', $year)\n", "", TET, "dt09")
add("TE3-tenant-scope-dropped", "a project of another organisation grants authority", TE, "            ->where('p.sub_institute_id', $tenant)\n", "", TET, "dt09")
add("TE4-sponsor-dropped", "the sponsor of a project loses the authority", TE, "->orWhere('p.sponsor_id', $userId)", "", TET, "dt09")
add("TE5-status-archived-allowed", "a project whose status says ARCHIVED still grants authority", TE, "            ->whereRaw(\"UPPER(COALESCE(p.status, '')) <> 'ARCHIVED'\")\n", "", TET, "dt09")
add("TE6-no-project-authority", "project authority removed altogether", TE, "return self::runsAProjectHolding($userId, $task);", "return false;", TET, "dt09")

# ---- TaskScheduleService (D5): the one date-write path -------------------------------------------------------------------------------------------------------------------------
TS = "app/Services/TaskManagement/TaskScheduleService.php"
add("TS1-completed-allowed", "a COMPLETED task may be re-planned from the Gantt", TS, "strtoupper(trim((string) $task->status)) === 'COMPLETED'", "false", TET)
add("TS2-one-day-span-refused", "start = due (a one-day span) is refused", TS, "substr((string) $start, 0, 10) > substr((string) $due, 0, 10)", "substr((string) $start, 0, 10) >= substr((string) $due, 0, 10)", TET)
add("TS3-pair-check-inverted", "the stored-pair check refuses the valid order instead of the invalid one", TS, "substr((string) $start, 0, 10) > substr((string) $due, 0, 10)", "substr((string) $start, 0, 10) < substr((string) $due, 0, 10)", TET)
add("TS4-authority-skipped", "any signed-in person may re-date any task", TS, "if (! TaskEditAccess::can((int) $context['user_id'], $task)) {", "if (false) {", TET)
add("TS5-tenant-scope-dropped", "a task of another organisation can be re-dated", TS,
    "$task = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $context['sub_institute_id'])->whereNull('deleted_at')->first();",
    "$task = DB::table('task')->where('id', $taskId)->whereNull('deleted_at')->first();", TET)
add("TS6-ongoing-allowed", "an ongoing responsibility may be given a date", TS, "$dateRefusal = $linked->ongoingRefusal($context['sub_institute_id'], $taskId, 'date');", "$dateRefusal = null;", TET)
add("TS7-source-owned-allowed", "a date owned by its source (a ticket, a CRM record) may be changed here", TS, "$ownedRefusal = $linked->sourceOwnedRefusal($context['sub_institute_id'], $taskId, $owned);", "$ownedRefusal = null;", TET)
add("TS8-early-409-dropped", "the early stale-version check is removed (commit()'s locked compare still catches it)", TS,
    "if (is_array($input['expected'] ?? null) && ! $this->matches($task, $input['expected'])) {\n            return $this->conflict($task);",
    "if (false) {\n            return $this->conflict($task);", TET, expect="survived",
    note="the same check runs again under the row lock in commit(); only the ORDER of refusals differs")
add("TS9-locked-compare-dropped", "the compare under the row lock is removed", TS,
    "                if (! $this->matches($row, $plan['expected'])) {\n                    return ['conflict' => $row];",
    "                if (false) {\n                    return ['conflict' => $row];", TET, expect="survived",
    note="unobservable with one connection (the early check still catches a sequential stale write); proved on MariaDB by _evidence/e2e/sp_concurrency_run.sh")

# ---- DependencyScheduleRules (D6): ok / violated / incomplete -----------------------------------------------------------------------------------------------------------------
DR = "app/Services/TaskManagement/DependencyScheduleRules.php"
DRT = "tests/Unit/SupportProjects/DependencyScheduleRulesTest.php"
add("DR1-same-day-violated", "a due-only successor due on the SAME day as the required date reads violated", DR, "return substr($successorDue, 0, 10) < $required ? self::VIOLATED : self::INCOMPLETE;", "return substr($successorDue, 0, 10) <= $required ? self::VIOLATED : self::INCOMPLETE;", DRT)
add("DR2-ss-anchor-lost", "the start-to-start exception uses the predecessor's due date", DR, "$anchor = $schedule['type'] === 'SS' ? $predecessorStart : $predecessorDue;", "$anchor = $predecessorDue;", DRT)
add("DR3-lag-ignored", "the due-only exception ignores the lag", DR, "$required = Carbon::parse((string) $anchor)->addDays($lag)->toDateString();", "$required = Carbon::parse((string) $anchor)->toDateString();", DRT)
add("DR4-ok-violated-swapped", "ok and violated are swapped when both dates exist", DR, "return $schedule['violates'] ? self::VIOLATED : self::OK;", "return $schedule['violates'] ? self::OK : self::VIOLATED;", DRT)

# ---- GanttFeedService (D7): what the feed may show -------------------------------------------------------------------------------------------------------------------------------
GF = "app/Services/TaskManagement/GanttFeedService.php"
GFT = "tests/Feature/SupportProjects/GanttFeedTest.php"
add("GF1-deleted-task-drawn", "a deleted task is drawn", GF, "            ->whereNull('t.deleted_at')\n", "", GFT)
add("GF2-private-task-leaks", "a PRIVATE task is shown to everybody who can see the project", GF,
    "->where(fn ($q) => $q->whereNull('t.visibility')->orWhere('t.visibility', '<>', 'PRIVATE')->orWhere('t.task_allocated_to', $viewer));",
    "->where(fn ($q) => $q->whereNull('t.visibility')->orWhere('t.visibility', '<>', 'PRIVATE')->orWhereNotNull('t.task_allocated_to'));", GFT)

out = {
    "_about": "Mutation proof of the Support Projects back end (16 Dec 2026, lead), run in a SCRATCH COPY (D:/dev/spm/hp_erp). Each mutant breaks ONE decision; its named tests must go red. TS8 and TS9 are declared survivors with their reason.",
    "root": ROOT, "runner": "phpunit", "php": "php", "phpunit": "vendor/phpunit/phpunit/phpunit", "phpunit_args": [],
    "scan_dirs": ["app"], "lock": "D:/g2g-wpa1-work/phpunit.lock", "state_dir": "D:/dev/sp-scratch/lead/mutate-state", "timeout_s": 600,
    "mutants": M,
}
here = os.path.dirname(os.path.abspath(__file__))
with open(os.path.join(here, "support_projects_mutants.json"), "w", encoding="utf-8") as fh:
    json.dump(out, fh, indent=1)
print(len(M), "mutants written to support_projects_mutants.json")
