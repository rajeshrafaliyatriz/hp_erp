#!/bin/bash
# The lead's own re-run of Track B (and the whole Process Builder test set) under ONE hold of the shared PHPUnit lock.
LOCK=/d/g2g-wpa1-work/phpunit.lock
for i in $(seq 1 20000); do
  if mkdir "$LOCK" 2>/dev/null; then break; fi
  if [ -n "$(find "$LOCK" -maxdepth 0 -mmin +20 2>/dev/null)" ]; then rmdir "$LOCK" 2>/dev/null; fi
  sleep 0.3
done
trap 'rmdir "$LOCK" 2>/dev/null' EXIT
cd /c/Users/MILAN/Downloads/hp_erp || exit 2
echo "lead verification of the whole Process Builder test set, lock acquired $(date +%H:%M:%S), HEAD $(git rev-parse --short HEAD)"
echo "MUTANT markers in the tree before the run: $(grep -rln MUTANT app routes config tests database 2>/dev/null | wc -l)"
run() { echo "=== $* ==="; /c/xampp/php/php vendor/phpunit/phpunit/phpunit --colors=never --no-progress "$@" 2>&1 | tail -7; }
run tests/Feature/ProcessBuilder
run tests/Unit/Process
for f in tests/Feature/LinkedTaskServiceTest.php tests/Feature/MyTasksOngoingTest.php tests/Feature/TaskEvidenceHooksTest.php tests/Feature/CrmAssignmentMirrorRegistryTest.php tests/Feature/SupportQueueAndProjectLinkTest.php tests/Feature/CalendarFeedLinkedEventsTest.php tests/Feature/CalendarFeedOngoingTest.php tests/Feature/ReconcileTaskLinksCommandTest.php tests/Feature/Automation; do run "$f"; done
echo "MUTANT markers in the tree after the run: $(grep -rln MUTANT app routes config tests database 2>/dev/null | wc -l)"
echo "done $(date +%H:%M:%S)"
