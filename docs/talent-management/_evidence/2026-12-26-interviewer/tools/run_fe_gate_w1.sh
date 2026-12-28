#!/bin/bash
# Lead's front-end gate of the interviewer programme (26 Dec 2026): one node test process at a time, summary lines only, in the CLEAN scratch tree.
# usage: bash run_fe_gate_w1.sh <repo-root> <out-file> [extra test files ...]
#   <repo-root>  D:/dev/w1-scratch/g2gv0  (a detached worktree; node_modules is a JUNCTION to the main tree: remove it with `cmd /c rmdir` BEFORE `git worktree remove`)
ROOT="$1"
OUT="$2"
shift 2
cd "$ROOT" || exit 1
: > "$OUT"
echo "root: $(pwd)   head: $(git rev-parse --short HEAD)   started $(date +%H:%M:%S)" >> "$OUT"

run() {
  local label="$1"; shift
  local started; started=$(date +%H:%M:%S)
  local res
  res=$(node --import tsx --test --test-concurrency=2 "$@" 2>&1)
  local tests pass fail
  tests=$(echo "$res" | grep -E "^# tests " | tail -1 | awk '{print $3}')
  pass=$(echo "$res" | grep -E "^# pass " | tail -1 | awk '{print $3}')
  fail=$(echo "$res" | grep -E "^# fail " | tail -1 | awk '{print $3}')
  echo "[$started] $label => tests=$tests pass=$pass fail=$fail" >> "$OUT"
  if [ "${fail:-0}" != "0" ]; then echo "$res" | grep -E "^not ok|^# Subtest|failureType|error:" | head -40 >> "$OUT"; fi
}

if [ "$#" -gt 0 ]; then run "extra files named by the caller" "$@"; fi
run "lib/talent (whole folder)" lib/talent/*.test.ts lib/talent/*.test.tsx lib/talent-*.test.ts lib/talent-*.test.tsx
run "lib/hrms drawer + hire terms" lib/hrms/finish-r2-hiring-team-view.test.ts lib/hrms/finish-r2-hiring-team-panel.test.tsx lib/hrms/finish-r2-hiring-team-drawer.test.tsx lib/hrms/finish-fe3c-hire-terms-drawer.test.tsx lib/hrms/finish-fe3c-hire-terms-panel.test.tsx lib/hrms/finish-fe3c-hire-terms-page.test.tsx lib/hrms/finish-fe3c-hire-terms-view.test.ts
run "lib/organization + lib/fields drawer pins" lib/organization/employee-drawer-shell.test.ts lib/organization/employee-profile-model.test.ts lib/organization/employee-drawer-tabs.test.ts lib/fields/edit-employee-tab.test.tsx lib/fields/unslop-design.test.ts
run "lib/dashboard-kit + scaffolds" lib/dashboard-kit/dashboard-kit.test.tsx lib/dashboard-kit/filter-row.test.tsx lib/scaffolds/list-search.test.ts
run "lib/competency cmB + workspace" lib/competency/cmB-candidate-assessments-home.test.tsx lib/competency/cmB-assessment-workspace.test.tsx
run "lib/platform + automation pins" lib/platform/module-scope.test.ts lib/platform/registry-onboarding.test.tsx lib/automation/module-panels.test.tsx
echo "[$(date +%H:%M:%S)] FRONT-END TESTS FINISHED" >> "$OUT"
