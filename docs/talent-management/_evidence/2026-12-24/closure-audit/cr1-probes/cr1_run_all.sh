#!/bin/sh
# CR1: run every proof, one PHPUnit process at a time, from the review worktree. Read-only: nothing is written into the worktree.
# A proof that FAILS here is a defect that exists (the assertion states what should be true); CR1-1's first test and the control tests PASS on purpose.
SP="/c/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/cr1"
cd /d/dev/push-review-be || exit 1
for f in Cr1JobroleTokenTest Cr1PostingDeleteTest Cr1PanelCrossOrgTest; do
  echo "=================== $f"
  php vendor/phpunit/phpunit/phpunit -c phpunit.xml "$SP/$f.php" --no-coverage 2>&1 | grep -v "^$" | head -60
done
for f in Cr1OfferAnswerAuditTest Cr1CandidateLinkTest Cr1SelfReviewBulkTest; do
  echo "=================== $f"
  php vendor/phpunit/phpunit/phpunit -c phpunit.xml "$SP/$f.php" --no-coverage --filter test_cr1 2>&1 | grep -v "^$" | head -60
done
