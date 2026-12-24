#!/usr/bin/env bash
# Walk, replay, promote and build a list of guides one after another (one browser at a time).
#   bash hg_chain.sh <log-dir> <slug> [<slug> ...]
# Waits for the dev server (/login = 200) before each walk; a walk that failed only because the server did not answer exits 3 and is reported, not counted as a guide failure.
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")"
LOG="$1"; shift
ROOT="$(cd ../.. && pwd)"
for s in "$@"; do
  python hg_sidebar_sentence.py "$s" >> "$LOG/chain.log" 2>&1
  for t in 1 2 3 4 5 6 7 8; do [ "$(curl -s -o /dev/null -w '%{http_code}' --max-time 90 http://localhost:3000/login)" = "200" ] && break; sleep 30; done
  node hg_run.cjs "$s" > "$LOG/run-$s.log" 2>&1
  code=$?
  echo "== $s walk exit=$code at $(date +%H:%M:%S)" >> "$LOG/chain.log"
  if [ $code -eq 0 ]; then
    node hg_promote.cjs "$s" >> "$LOG/chain.log" 2>&1
    (cd "$ROOT" && node build/build.cjs --only "$s" --png >> "$LOG/chain.log" 2>&1)
  fi
done
echo "== chain done at $(date +%H:%M:%S)" >> "$LOG/chain.log"
