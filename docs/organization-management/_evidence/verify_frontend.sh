#!/usr/bin/env bash
# verify_frontend.sh: the integrator's own front-end checks.
# usage: bash verify_frontend.sh [path-to-g2gv0]      (default d:/Vivek Work/next/g2gv0)
# Output goes to docs/organization-management/_evidence/integrator/ (in hp_erp) and the summary lines are printed.
# Nothing here calls a server: tsc, ESLint, node tests and two source scans.
set -u
FE="${1:-d:/Vivek Work/next/g2gv0}"
HP="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
EV="$HP/docs/organization-management/_evidence"
OUT="$EV/integrator"
SP="${OM_SCRATCH:-C:/Users/vivek/AppData/Local/Temp/claude/s/874180747743/scratchpad}"
mkdir -p "$OUT"
cd "$FE" || exit 2

# the files this build changed or added in the front end (not deleted)
git status --porcelain -uall | grep -vE '^ ?D' | sed -E 's/^...//' | sed 's/^"//; s/"$//' | sort -u > "$OUT/fe-changed.txt"
grep -E '\.(ts|tsx|mjs)$' "$OUT/fe-changed.txt" > "$OUT/fe-code.txt"
echo "front end: $(wc -l < "$OUT/fe-changed.txt") changed path(s), $(wc -l < "$OUT/fe-code.txt") code file(s)"

# 1. tsc against the baseline (errors compared by file and code; line numbers move)
npx tsc --noEmit > "$OUT/tsc-after.txt" 2>&1
norm() { grep -E 'error TS' "$1" | sed -E 's/\([0-9]+,[0-9]+\)//; s/(error TS[0-9]+):.*/\1/' | sort | uniq -c; }
norm "$EV/baseline-tsc-2026-12-23.txt" > "$OUT/tsc-base-norm.txt"
norm "$OUT/tsc-after.txt" > "$OUT/tsc-after-norm.txt"
if diff -q "$OUT/tsc-base-norm.txt" "$OUT/tsc-after-norm.txt" > /dev/null; then
  echo "tsc: same $(grep -c 'error TS' "$OUT/tsc-after.txt") error(s) as the baseline (none added)"
else
  echo "tsc: DIFFERS from the baseline (see $OUT/tsc-after-norm.txt against tsc-base-norm.txt):"
  diff "$OUT/tsc-base-norm.txt" "$OUT/tsc-after-norm.txt" | head -20
fi

# 2. ESLint on the changed code files
if [ -s "$OUT/fe-code.txt" ]; then
  # shellcheck disable=SC2046
  npx eslint $(grep -E '\.(ts|tsx)$' "$OUT/fe-code.txt" | tr '\n' ' ') > "$OUT/eslint.txt" 2>&1
  echo "eslint: exit $?  -> $OUT/eslint.txt ($(grep -cE ' (error|warning) ' "$OUT/eslint.txt") finding line(s))"
fi

# 3. node tests: the changed test files plus the tests that pin the drawer, the scaffolds and the shell
pinned="lib/fields/edit-employee-tab.test.tsx lib/hrms/shift-schedule-screens.test.tsx lib/fields/unslop-design.test.ts
lib/competency/competency-level-descriptions.test.tsx lib/competency/engine-state.test.tsx components/domain/competency/cm-capability-progress.test.tsx
lib/organization/organization-information-custom-fields.test.tsx lib/scaffolds/record-drawer.test.ts lib/scaffolds/page-tabs.test.ts
lib/geo/geo-place-picker.test.tsx lib/fields/employee-directory.test.tsx lib/hrms/add-employee-schedule.test.tsx lib/fields/add-employee-sheet.test.tsx
lib/screen-access/content-gate.test.tsx lib/screen-access/shell.test.tsx lib/screen-access/sidebar-loaded.test.tsx"
{ echo "$pinned" | tr ' ' '\n'; grep -E '\.test\.(ts|tsx)$' "$OUT/fe-changed.txt"; } | grep -v '^$' | sort -u | while read -r t; do [ -f "$t" ] && echo "$t"; done > "$OUT/node-tests.txt"
node --import tsx --test $(tr '\n' ' ' < "$OUT/node-tests.txt") > "$OUT/node-tests-output.txt" 2>&1
echo "node tests: $(wc -l < "$OUT/node-tests.txt") file(s): $(grep -E '^(# |ℹ )(tests|pass|fail|cancelled|skipped) ' "$OUT/node-tests-output.txt" | tr '\n' ' ')"

# 4. dead controls (the baseline has 2 findings, both in unrelated Competency files)
node scripts/dead-controls.mjs > "$OUT/dead-controls.txt" 2>&1
echo "dead-controls: exit $?  -> $OUT/dead-controls.txt"; tail -4 "$OUT/dead-controls.txt"

# 5. every apiClient call in the changed files exists as a route (needs routes-after.json from verify_backend.sh)
if [ -f "$SP/routes-after.json" ]; then
  node "$EV/check_om_contract.mjs" "$SP/routes-after.json" "$FE" --changed services/organization/employee-record.ts > "$OUT/contract-check.txt" 2>&1
  echo "contract check: exit $?  -> $OUT/contract-check.txt"; tail -2 "$OUT/contract-check.txt"
else
  echo "contract check skipped: run verify_backend.sh first (it writes routes-after.json)"
fi

# 6. words that must not survive on a screen this build touched
grep -nE 'Jobrole|KASBA|KABA|Lvl |Loading live API|Direct Deposit|Upload Document' $(grep -E '\.tsx$' "$OUT/fe-code.txt" | grep -vE '\.test\.' | tr '\n' ' ') > "$OUT/banned-words.txt" 2>&1
echo "banned words: $(wc -l < "$OUT/banned-words.txt") hit(s)  -> $OUT/banned-words.txt"
