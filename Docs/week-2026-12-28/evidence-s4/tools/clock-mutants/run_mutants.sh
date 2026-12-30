#!/bin/bash
# usage: h1clock-run-mutants.sh "<space separated mutant ids, or ALL>" <test paths...>
# Runs each mutant through D:/g2g-wpa1-work/phpunit-lock.sh with the in-memory mutation bootstrap and prints one result line per mutant.
S="C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/e65b842f-457c-46c2-9109-b4697f71d604/scratchpad"
ids="$1"; shift
if [ "$ids" = "ALL" ]; then
  ids=$(php -r '$l = json_decode(file_get_contents($argv[1]), true); echo implode(" ", array_column($l, "id"));' "$S/h1clock-mutants.json")
fi
for id in $ids; do
  label=$(php -r '$l = json_decode(file_get_contents($argv[1]), true); foreach ($l as $m) if ($m["id"] === $argv[2]) echo $m["group"], " | ", $m["label"];' "$S/h1clock-mutants.json" "$id")
  out=$(H1_ID="$id" bash D:/g2g-wpa1-work/phpunit-lock.sh --bootstrap "$S/h1clock-mutant-bootstrap.php" "$@" 2>&1)
  summary=$(echo "$out" | grep -E "^(OK \(|Tests: |FAILURES|ERRORS|mutant )" | tr '\n' ' ')
  if echo "$out" | grep -q "^OK ("; then verdict="SURVIVED"; elif echo "$out" | grep -qE "^(FAILURES|ERRORS)|^Tests: "; then verdict="CAUGHT"; else verdict="UNKNOWN"; fi
  fails=$(echo "$out" | grep -E "^[0-9]+\) " | sed -E 's/^[0-9]+\) //' | sed -E 's/^Tests\\(Unit|Feature)\\Automation\\//' | cut -c1-100 | head -2 | tr '\n' ';')
  echo "$verdict | $id | $label | $summary"
  [ -n "$fails" ] && echo "        e.g. $fails"
done
