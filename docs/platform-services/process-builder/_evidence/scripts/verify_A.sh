#!/bin/bash
# The lead's own re-run of Track A's tests plus the G0 regression files, under ONE hold of the shared PHPUnit lock (never TaskStop a process that holds it).
LOCK=/d/g2g-wpa1-work/phpunit.lock
for i in $(seq 1 720); do
  if mkdir "$LOCK" 2>/dev/null; then break; fi
  if [ -n "$(find "$LOCK" -maxdepth 0 -mmin +20 2>/dev/null)" ]; then rmdir "$LOCK" 2>/dev/null; fi
  sleep 5
done
trap 'rmdir "$LOCK" 2>/dev/null' EXIT
cd /c/Users/MILAN/Downloads/hp_erp || exit 2
echo "lead verification of Track A, lock acquired $(date +%H:%M:%S), HEAD $(git rev-parse --short HEAD)"
FILES="tests/Feature/ProcessBuilder/CharacterizationTest.php tests/Feature/ProcessBuilder/CharacterizationFixedOnPurposeTest.php tests/Feature/ProcessBuilder/EngineTest.php tests/Feature/ProcessBuilder/EngineParallelTest.php tests/Feature/ProcessBuilder/EngineReconcileTest.php tests/Feature/ProcessBuilder/EngineEventsTest.php tests/Feature/ProcessBuilder/TaskSyncTest.php tests/Feature/ProcessBuilder/GraphJoinTest.php tests/Feature/ProcessBuilder/GraphOracleTest.php tests/Unit/Process/GraphValidatorTest.php tests/Feature/ProcessBuilder/ProcessBuilderMigrationsTest.php tests/Feature/ProcessBuilder/LinkedTaskProcessStepTest.php tests/Feature/LinkedTaskServiceTest.php tests/Feature/MyTasksOngoingTest.php tests/Feature/TaskEvidenceHooksTest.php tests/Feature/CrmAssignmentMirrorRegistryTest.php tests/Feature/SupportQueueAndProjectLinkTest.php tests/Feature/Automation"
for f in $FILES; do
  echo "=== $f ==="
  /c/xampp/php/php vendor/phpunit/phpunit/phpunit --colors=never --no-progress "$f" 2>&1 | tail -6
done
echo "=== oracle on the FULL 5,200-graph file ==="
PROCESS_GRAPHS_FULL="C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/7dc3d503-9087-4296-a357-0570d9c09f52/scratchpad/process-graphs-full-5200.json" /c/xampp/php/php vendor/phpunit/phpunit/phpunit --colors=never --no-progress tests/Feature/ProcessBuilder/GraphOracleTest.php 2>&1 | tail -6
echo "done $(date +%H:%M:%S)"
