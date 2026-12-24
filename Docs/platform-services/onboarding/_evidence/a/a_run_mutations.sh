#!/bin/bash
# TRACK A: plant each defect, run the adapter tests, record the result, restore and verify the hash. One PHPUnit at a time through the shared lock.
cd /c/Users/MILAN/Downloads/hp_erp || exit 2
A=Docs/platform-services/onboarding/_evidence/a
OUT=$A/mutation-run.txt
: > $OUT
for id in $(/c/xampp/php/php $A/a_mutate.php list | cut -d: -f1); do
  echo "=== $id" >> $OUT
  /c/xampp/php/php $A/a_mutate.php apply $id >> $OUT 2>&1
  bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Feature/Onboarding/NextStepsAdapterTest.php tests/Feature/GroupDelegateNextStepsTest.php > $A/mutation-tmp.txt 2>&1
  grep -E "^(OK|FAILURES|Tests:|ERRORS)|^[0-9]+\) " $A/mutation-tmp.txt >> $OUT
  /c/xampp/php/php $A/a_mutate.php restore >> $OUT 2>&1
done
echo "=== final check" >> $OUT
sha256sum app/Services/Onboarding/NextStepsService.php >> $OUT
rm -f $A/mutation-tmp.txt
