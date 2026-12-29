#!/bin/bash
# Lead's back-end gate of the interviewer programme (26 Dec 2026): ONE PHPUnit process at a time, in-memory sqlite, in the CLEAN scratch tree.
# usage: bash run_be_gate_w1.sh <repo-root> <out-file> [extra test targets ...]
#   <repo-root>  D:/dev/w1-scratch/hp_erp  (a detached worktree with a REAL copy of vendor, never a junction)
# The scratch tree has no .env, so a throwaway APP_KEY is passed as an environment variable (tests that encrypt need one). No mail, no network, no real database.
ROOT="$1"
OUT="$2"
shift 2
cd "$ROOT" || exit 1
export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
: > "$OUT"
echo "root: $(pwd)   head: $(git rev-parse --short HEAD)   started $(date +%H:%M:%S)" >> "$OUT"
php -r 'require "vendor/autoload.php"; echo "autoloader resolves App to: ", (new ReflectionClass("App\\Services\\Talent\\CandidateAssessmentService"))->getFileName(), PHP_EOL;' >> "$OUT" 2>&1

run() {
  local target="$1"
  local started
  started=$(date +%H:%M:%S)
  local res
  res=$(php -d memory_limit=1G vendor/phpunit/phpunit/phpunit "$target" --no-coverage --colors=never 2>&1 | tail -n 15)
  local line
  line=$(echo "$res" | grep -E "^(OK|FAILURES|ERRORS|Tests:|No tests executed)" | head -3 | tr '\n' ' ')
  [ -z "$line" ] && line="NO SUMMARY LINE: $(echo "$res" | tail -3 | tr '\n' ' ' | cut -c1-300)"
  echo "[$started] $target => $line" >> "$OUT"
  if echo "$res" | grep -qE "FAILURES|ERRORS"; then echo "$res" | head -30 >> "$OUT"; fi
}

# the extra targets named by the caller first (the new tests of the wave)
for t in "$@"; do run "$t"; done

# the whole Talent folder, ONE FILE AT A TIME (a folder run once produced no summary line)
for f in tests/Feature/Talent/*Test.php; do run "$f"; done

for t in \
  tests/Feature/InterviewFeedbackRouteSecurityTest.php \
  tests/Feature/TalentAcquisitionRouteSecurityTest.php \
  tests/Feature/TalentAdministrationRouteSecurityTest.php \
  tests/Feature/TalentAdminWorkflowRoutesGoneTest.php \
  tests/Unit/Events/Finish9RecruitmentCatalogueTest.php \
  tests/Feature/Fields/FieldTalentTeamMemberTest.php \
  tests/Feature/Fields/FieldRegistryTest.php \
  tests/Unit/Audit \
  tests/Feature/MenuRightsEnforcementRulesTest.php \
  tests/Unit/Onboarding/CatalogueIntegrityTest.php \
  tests/Feature/UsableCompetenciesScreensTest.php \
  tests/Feature/CompetencyRouteGateInventoryTest.php \
  tests/Feature/EmployeeRecord \
  tests/Feature/EmployeeDirectoryExperienceTest.php ; do
  run "$t"
done
echo "[$(date +%H:%M:%S)] BACK-END GATE FINISHED" >> "$OUT"
