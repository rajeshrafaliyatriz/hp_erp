#!/bin/bash
# usage: a_run_suites.sh <outdir> <listfile>
OUT="$1"; LIST="$2"
mkdir -p "$OUT"
: > "$OUT/summary.txt"
cd /c/Users/MILAN/Downloads/hp_erp
while IFS= read -r f; do
  [ -z "$f" ] && continue
  name=$(echo "$f" | sed 's#/#__#g')
  php vendor/bin/phpunit "$f" --no-progress --colors=never < /dev/null > "$OUT/$name.log" 2>&1
  code=$?
  last=$(grep -E "^(OK|Tests:|FAILURES|ERRORS|No tests)" "$OUT/$name.log" | tail -2 | tr '\n' ' ')
  echo "$f | exit=$code | $last" >> "$OUT/summary.txt"
done < "$LIST"
echo DONE >> "$OUT/summary.txt"
