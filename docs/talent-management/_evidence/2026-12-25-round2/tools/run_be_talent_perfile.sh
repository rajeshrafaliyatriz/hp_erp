#!/bin/bash
# The Talent test folder, ONE FILE AT A TIME (the folder run produced no summary line: a crash or a memory limit), memory_limit 1G. usage: bash run_be_talent_perfile.sh <out-file>
cd /c/Users/MILAN/Downloads/hp_erp
OUT="$1"
: > "$OUT"
for f in tests/Feature/Talent/*Test.php; do
  started=$(date +%H:%M:%S)
  res=$(php -d memory_limit=1G vendor/phpunit/phpunit/phpunit "$f" --no-coverage --colors=never 2>&1 | tail -n 15)
  line=$(echo "$res" | grep -E "^(OK|FAILURES|ERRORS|Tests:|No tests executed)" | head -2 | tr '\n' ' ')
  [ -z "$line" ] && line="NO SUMMARY LINE: $(echo "$res" | tail -3 | tr '\n' ' ' | cut -c1-300)"
  echo "[$started] $f => $line" >> "$OUT"
  if echo "$res" | grep -qE "FAILURES|ERRORS"; then echo "$res" | head -25 >> "$OUT"; fi
done
echo "[$(date +%H:%M:%S)] PER-FILE TALENT RUN FINISHED" >> "$OUT"
