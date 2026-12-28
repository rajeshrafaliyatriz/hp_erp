#!/bin/bash
# Lead's back-end gate for wave 1 (one PHPUnit process at a time, in-memory sqlite). Writes a summary line per target.
cd /c/Users/MILAN/Downloads/hp_erp
OUT="$1"
: > "$OUT"
run() {
  local target="$1"
  local started=$(date +%H:%M:%S)
  local res
  res=$(php vendor/phpunit/phpunit/phpunit "$target" --no-coverage --colors=never 2>&1 | tail -n 12)
  local line
  line=$(echo "$res" | grep -E "^(OK|FAILURES|ERRORS|Tests:|No tests executed)" | head -3 | tr '\n' ' ')
  echo "[$started] $target => $line" >> "$OUT"
  if echo "$res" | grep -qE "FAILURES|ERRORS"; then echo "$res" >> "$OUT"; fi
}
for t in \
  tests/Feature/Talent \
  tests/Feature/TalentAdministrationRouteSecurityTest.php \
  tests/Feature/TalentAdminWorkflowRoutesGoneTest.php \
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
echo "[$(date +%H:%M:%S)] GATE FINISHED" >> "$OUT"
