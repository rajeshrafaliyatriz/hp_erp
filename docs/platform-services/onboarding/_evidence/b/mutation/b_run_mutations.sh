#!/bin/bash
# Runs every mutation in specs.php one at a time: backup + sha256, mutate in place, run only the relevant tests, RESTORE from the backup and verify the sha256.
# usage: bash b_run_mutations.sh M01 M02 ...      (no argument = all)
# Log: mutation/RESULTS.log (one line per step; a line "IN PROGRESS" without a later "RESTORED" means: restore from backup/ first).
cd /c/Users/MILAN/Downloads/hp_erp || exit 2
PHP=/c/xampp/php/php
DIR=Docs/platform-services/onboarding/_evidence/b/mutation
LOG=$DIR/RESULTS.log
IDS="$@"
mkdir -p $DIR/out $DIR/backup
if [ -z "$IDS" ]; then IDS=$($PHP -r '$s=require "'$DIR'/specs.php"; echo implode(" ", array_keys($s));'); fi

CURRENT=""
restore_current() {
  if [ -n "$CURRENT" ]; then
    $PHP $DIR/b_mutate.php restore "$CURRENT" >> $LOG 2>&1
    echo "$CURRENT RESTORED (by trap)" >> $LOG
  fi
}
trap restore_current EXIT INT TERM

for id in $IDS; do
  tests=$($PHP $DIR/b_mutate.php tests $id)
  echo "== $id $(date +%H:%M:%S) IN PROGRESS" >> $LOG
  CURRENT=$id
  $PHP $DIR/b_mutate.php apply $id >> $LOG 2>&1 || { echo "$id COULD NOT APPLY" >> $LOG; CURRENT=""; continue; }
  bash D:/g2g-wpa1-work/phpunit-lock.sh $tests > $DIR/out/$id.txt 2>&1
  code=$?
  $PHP $DIR/b_mutate.php restore $id >> $LOG 2>&1
  rc=$?
  CURRENT=""
  summary=$(grep -E "^(OK \(|Tests: )" $DIR/out/$id.txt 2>/dev/null | tail -1)
  [ -z "$summary" ] && summary="NO TEST COUNT: INVALID RUN"
  failed=$(grep -E "^[0-9]+\) " $DIR/out/$id.txt | sed 's/^[0-9]*) //' | head -8 | tr '\n' ';')
  echo "$id RESTORED rc=$rc phpunit_exit=$code summary=[$summary] first_failures=[$failed]" >> $LOG
done
echo "ALL DONE $(date +%H:%M:%S)" >> $LOG
