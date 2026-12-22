#!/usr/bin/env bash
# Preserves everything this session wrote, OUTSIDE both repositories, with a manifest (sha256). Read-only on the repos: it copies and diffs, it never stages, commits, stashes or resets.
# Only EXPLICIT paths of this effort are copied; other sessions' files are never listed here. Usage:  bash Docs/support-projects/_evidence/e2e/sp_backup.sh [target-dir]
set -u
HP=/c/Users/MILAN/Downloads/hp_erp
FE=/c/Users/MILAN/Downloads/g2gv0
OUT=${1:-/d/dev/sp-backup-2026-12-15}
mkdir -p "$OUT/hp_erp" "$OUT/g2gv0" "$OUT/patches" "$OUT/memory"

copy_list () { # repo root, dest, paths...
  local root=$1 dest=$2; shift 2
  for p in "$@"; do
    # expand globs relative to the repo root
    for f in $(cd "$root" && ls -d $p 2>/dev/null); do
      mkdir -p "$dest/$(dirname "$f")"
      # A directory is copied "contents into target" so a second run refreshes the copy instead of nesting a second one inside it (found 15 Dec 2026: `cp -r dir existing-dir` nests).
      if [ -d "$root/$f" ]; then mkdir -p "$dest/$f"; cp -r "$root/$f/." "$dest/$f/"; else cp "$root/$f" "$dest/$f"; fi
    done
  done
}

# ---- hp_erp: new files of this effort (untracked) -------------------------------------------------------------------------------------------------------------
copy_list "$HP" "$OUT/hp_erp" \
  "Docs/support-projects" \
  "app/Console/Commands/SupportProjectsIntegrity.php" \
  "app/Http/Controllers/Api/TaskManagement/GanttController.php" \
  "app/Http/Controllers/Api/TaskManagement/ScheduleBatchController.php" \
  "app/Http/Controllers/Api/TaskManagement/SupportProjectTicketController.php" \
  "app/Services/TaskManagement/DependencyScheduleRules.php" \
  "app/Services/TaskManagement/GanttFeedService.php" \
  "app/Services/TaskManagement/ProjectVisibility.php" \
  "app/Services/TaskManagement/SupportProjectPresenter.php" \
  "app/Services/TaskManagement/SupportProjectTickets.php" \
  "app/Services/TaskManagement/SupportProjects.php" \
  "app/Services/TaskManagement/TaskScheduleService.php" \
  "database/migrations/2027_01_20_09*.php" \
  "routes/support_projects.php" \
  "tests/Feature/SupportProjects" "tests/Unit/SupportProjects"

# ---- hp_erp: EXISTING files the backend track edited: full current copy + the patch (own hunks; these files were clean before this session) -------------------
HP_MOD="app/Http/Controllers/Api/TaskManagement/WorkspaceController.php app/Http/Controllers/Api/TaskManagement/GlobalSearchController.php app/Http/Controllers/Api/Crm/CrmOrganizationController.php app/Http/Controllers/Api/Crm/CrmOpportunityController.php app/Services/TaskManagement/CalendarFeedService.php app/Http/Controllers/Api/TaskManagement/CalendarController.php app/Http/Controllers/front_desk/BulkTaskController.php routes/api.php docs/agentic-crm/DB-CHANGELOG.md app/Http/Controllers/Api/TaskManagement/Concerns/BuildsProjectOptions.php app/Http/Controllers/Api/TaskManagement/DependencyController.php app/Http/Controllers/Api/TaskManagement/ProjectController.php app/Http/Controllers/Api/TaskManagement/TaskScheduleController.php app/Http/Controllers/Api/TaskManagement/WorkstreamController.php app/Services/TaskManagement/ProjectTaskLinker.php app/Services/TaskManagement/TaskAuditService.php app/Services/TaskManagement/TaskEditAccess.php"
for f in $HP_MOD; do
  mkdir -p "$OUT/hp_erp/$(dirname "$f")"; cp "$HP/$f" "$OUT/hp_erp/$f"
  (cd "$HP" && git diff -- "$f") > "$OUT/patches/hp_erp__$(echo "$f" | tr '/' '_').patch" 2>/dev/null
done

# ---- g2gv0: new files and the one edited file ------------------------------------------------------------------------------------------------------------------
copy_list "$FE" "$OUT/g2gv0" \
  "lib/gantt" "lib/gantt-ui" "lib/support-projects-ui" "services/support-projects" "types/support-projects.ts" \
  "components/domain/gantt" "components/domain/support-projects" \
  "app/module/crm/support/projects"
for f in services/task/index.ts hooks/content-map-crm.ts components/domain/task/project-detail-view.tsx components/domain/task/dependencies-view.tsx; do
  mkdir -p "$OUT/g2gv0/$(dirname "$f")"; cp "$FE/$f" "$OUT/g2gv0/$f"
  (cd "$FE" && git diff -- "$f") > "$OUT/patches/g2gv0__$(echo "$f" | tr '/' '_').patch" 2>/dev/null
done

# ---- memory files of this effort (outside both repos) ----------------------------------------------------------------------------------------------------------
M=/c/Users/MILAN/.claude/projects/c--Users-MILAN-Downloads-hp-erp/memory
cp "$M/g2g-support-projects-effort.md" "$OUT/memory/" 2>/dev/null; cp "$M/MEMORY.md" "$OUT/memory/MEMORY.md.snapshot" 2>/dev/null

# ---- manifest ----------------------------------------------------------------------------------------------------------------------------------------------------
( cd "$OUT" && find . -type f ! -name MANIFEST.sha256 -print0 | sort -z | xargs -0 sha256sum ) > "$OUT/MANIFEST.sha256"
echo "backup written to $OUT: $(find "$OUT" -type f ! -name MANIFEST.sha256 | wc -l) files, manifest $OUT/MANIFEST.sha256"
