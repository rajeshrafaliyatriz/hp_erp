#!/bin/bash
# Runs every lib/process test file on its own (a red screen test can spin for minutes), 300 s cap per file, logs in scratchpad/fe/, one summary line per file.
SP="C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/7dc3d503-9087-4296-a357-0570d9c09f52/scratchpad"
mkdir -p "$SP/fe"
cd "C:/Users/MILAN/Downloads/g2gv0" || exit 2
echo "front-end per-file run started $(date +%H:%M:%S), g2gv0 HEAD $(git rev-parse --short HEAD)"
for f in lib/process/*.test.ts lib/process/*.test.tsx; do
  n=$(basename "$f")
  start=$(date +%s)
  timeout 300 node --import tsx --test "$f" > "$SP/fe/$n.log" 2>&1
  code=$?
  end=$(date +%s)
  printf "%-34s exit=%-3s %4ss  %s\n" "$n" "$code" "$((end-start))" "$(grep -E '^# (tests|pass|fail|cancelled)' "$SP/fe/$n.log" | tr '\n' ' ')"
done
echo "done $(date +%H:%M:%S)"
