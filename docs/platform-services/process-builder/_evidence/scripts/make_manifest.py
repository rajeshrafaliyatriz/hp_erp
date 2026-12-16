"""Writes the end-of-day manifest of THIS session's files (both repositories) and a backup copy outside both repositories.
Only paths that match the session's own areas are listed as mine; everything else git shows is listed apart as NOT mine (and never copied)."""
import datetime
import os
import shutil
import subprocess
import sys

BACKUP = "D:/dev/pb-backup-2026-12-15"
OUT = "C:/Users/MILAN/Downloads/hp_erp/docs/platform-services/process-builder/_evidence/MANIFEST-2026-12-15-end-of-day.txt"

REPOS = {
    "hp_erp": {
        "dir": "C:/Users/MILAN/Downloads/hp_erp",
        "branch": "Milan-2",
        "new_whole": [  # untracked paths that are entirely this session's
            "app/Console/Commands/ProcessMigrateLegacy.php",
            "app/Domain/Process",
            "app/Http/Controllers/Platform/ProcessBuilder",
            "config/process_builder_templates.php",
            "database/migrations/2027_01_16_100000_add_scope_columns_to_department_processes.php",
            "database/migrations/2027_01_16_100100_add_scope_columns_to_department_process_runs.php",
            "database/migrations/2027_01_16_100200_create_process_groups_table.php",
            "database/migrations/2027_01_16_100300_add_process_builder_menu_row.php",
            "routes/process.php",
            "tests/Feature/ProcessBuilder",
            "tests/Fixtures/process_graphs",
            "tests/Support/BuildsProcessApiWorld.php",
            "tests/Support/BuildsProcessWorld.php",
            "tests/Unit/Process",
            "docs/platform-services/process-builder",
            "Docs/platform-services/process-builder",
        ],
        "modified_shared": {  # tracked files with this session's hunks (note = how to stage)
            "app/Console/Commands/ScanDepartmentProcessDueSteps.php": "whole file is this session's (Track A)",
            "app/Domain/Reports/TaskManagement/TaskManagementReportModules.php": "one label hunk (process_step)",
            "app/Http/Controllers/HRMS/DepartmentProcessController.php": "whole file (Tracks A, D)",
            "app/Http/Controllers/HRMS/DepartmentProcessRunController.php": "whole file (Tracks A, D)",
            "app/Http/Controllers/Platform/ProcessController.php": "whole file (old Add process frozen read-only)",
            "app/Http/Controllers/user/tblmenumasterG2gController.php": "one hunk (process_builder access flag)",
            "app/Services/TaskManagement/LinkedTaskService.php": "this session's hunks only (process_step); checked: no other session's hunk",
            "app/Services/Tasks/TaskPublisher.php": "hunk: title cut at 191",
            "docs/agentic-crm/DB-CHANGELOG.md": "COMMIT AS A BLOB = HEAD's file + only row 124 (the working copy also holds another session's rows 111 and 111b); re-check the row number",
            "routes/api.php": "two blocks of OldDoors gates (CRLF file)",
            "routes/platform.php": "4 lines: the require of routes/process.php",
        },
    },
    "g2gv0": {
        "dir": "C:/Users/MILAN/Downloads/g2gv0",
        "branch": "milan1",
        "new_whole": [
            "app/platform-services/add-process/[id]",
            "app/platform-services/add-process/runs",
            "components/domain/organization/department-management/department-processes.tsx",
            "components/domain/process",
            "lib/process",
        ],
        "modified_shared": {
            "app/platform-services/add-process/page.tsx": "whole file (the hub page)",
            "components/domain/organization/department-management/process-tab.tsx": "whole file (embeds the hub)",
            "components/shell/gtg-platform-services-launcher.tsx": "access flag + tile (CRLF kept)",
            "hooks/use-platform-services-access.ts": "process_builder flag",
            "lib/intelligence-center/coverage-registry.ts": "one label hunk",
            "lib/ui-regression/platform-launcher-panel.test.tsx": "launcher test",
            "packages/platform-services-core/src/registry.ts": "ONLY the Process builder hunk (other sessions edit this file); status 'in-progress' must flip to 'live' last",
            "services/platform/access.ts": "process_builder flag",
        },
    },
}


def git(repo, *args):
    r = subprocess.run(["git", "-C", repo, *args], capture_output=True)
    return r.stdout.decode("utf-8", "replace")


def main():
    lines = ["MANIFEST of the Process builder session, end of day 15 Dec 2026 (generated " + datetime.datetime.now().strftime("%Y-%m-%d %H:%M") + " by make_manifest.py)",
             "Nothing in this list is committed or pushed. Paths are repository-relative; in hp_erp the docs folder is `docs/` in git (the working tree shows `Docs/`).", ""]
    os.makedirs(BACKUP, exist_ok=True)
    total = 0
    for name, cfg in REPOS.items():
        repo = cfg["dir"]
        head = git(repo, "rev-parse", "--short", "HEAD").strip()
        branch = git(repo, "rev-parse", "--abbrev-ref", "HEAD").strip()
        lines += [f"=== {name}  branch {branch} (expected {cfg['branch']})  HEAD {head}", ""]
        mine_new = []
        for path in cfg["new_whole"]:
            out = git(repo, "ls-files", "--others", "--exclude-standard", "--", path)
            for f in out.splitlines():
                f = f.strip()
                if f.startswith("Docs/"):
                    f = "docs/" + f[len("Docs/"):]
                if f and f not in mine_new:
                    mine_new.append(f)
        mine_new.sort()
        lines.append(f"-- A. new files, all of them this session's ({len(mine_new)}):")
        lines += ["   " + f for f in mine_new]
        lines.append("")
        lines.append(f"-- B. tracked files with this session's hunks ({len(cfg['modified_shared'])}):")
        for f, note in cfg["modified_shared"].items():
            changed = git(repo, "diff", "--stat", "--", f).strip().splitlines()
            tail = changed[-1].strip() if changed else "UNCHANGED (check)"
            lines.append(f"   {f}   [{note}]   {tail}")
        lines.append("")
        known = set(cfg["modified_shared"])
        others = []
        for row in git(repo, "status", "--short").splitlines():
            path = row[3:].strip()
            norm = path[len("Docs/"):] if path.startswith("Docs/") else path
            if path in known:
                continue
            if any(path.rstrip("/") == p or path.startswith(p.rstrip("/") + "/") or norm.startswith("platform-services/process-builder") for p in cfg["new_whole"]):
                continue
            others.append(row)
        lines.append(f"-- C. NOT this session's (other sessions; never stage, never copy) ({len(others)} entries):")
        lines += ["   " + r for r in others]
        lines.append("")

        # backup copy of A and B (outside both repositories), and the hunks of B as a patch
        dest = os.path.join(BACKUP, name)
        for f in mine_new + list(cfg["modified_shared"]):
            src = os.path.join(repo, f if not f.startswith("docs/") else f)
            if not os.path.exists(src) and f.startswith("docs/"):
                src = os.path.join(repo, "Docs" + f[4:])
            if os.path.isfile(src):
                target = os.path.join(dest, "files", f)
                os.makedirs(os.path.dirname(target), exist_ok=True)
                shutil.copy2(src, target)
                total += 1
        patch = git(repo, "diff", "--", *cfg["modified_shared"].keys())
        os.makedirs(dest, exist_ok=True)
        open(os.path.join(dest, "shared-files-hunks.patch"), "w", encoding="utf-8", newline="\n").write(patch)
    lines.append(f"Backup copy (outside both repositories): {BACKUP}  ({total} files + shared-files-hunks.patch per repository).")
    open(OUT, "w", encoding="utf-8", newline="\n").write("\n".join(lines) + "\n")
    print("manifest written; backed up", total, "files")


main()
