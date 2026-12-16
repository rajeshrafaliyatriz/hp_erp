#!/usr/bin/env bash
# The two-writers test on the real MariaDB (CONTRACT D5; Track A question Q4: "lockForUpdate cannot be exercised on SQLite"). DEV, sentinel task only.
#   bash Docs/support-projects/_evidence/e2e/sp_concurrency_run.sh [rounds=3] [persona=a_admin] [task_id=<the lead's due-only sentinel task>]
# Each round: read the task's current dates, start TWO copies of sp_concurrency_probe.php at the same millisecond, each sending the SAME `expected` with a DIFFERENT new due date.
# PASS = exactly one 200 and one 409 `schedule_changed`, and the stored due date is the winner's. The dev database is remote (a schedule PUT takes 3-4 s), so the loser arrives while the
# winner's transaction is still open: the lock, not luck, decides. Exit 0 = every round passed; 1 = a round failed.
set -u
cd /c/Users/MILAN/Downloads/hp_erp || exit 2
ROUNDS=${1:-3}
PERSONA=${2:-a_admin}
E=Docs/support-projects/_evidence/e2e
SESSION="C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad/sp_session.json"
TASK=${3:-$(python -c "import json; print(json.load(open('$E/sp_sentinel_manifest.json'))['world']['tasks']['due_only'])")}
export MAIL_MAILER=array QUEUE_CONNECTION=null CACHE_STORE=file SESSION_DRIVER=array

read_task () { php -r '
require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$r = Illuminate\Support\Facades\DB::table("task")->where("id", (int) $argv[1])->first(["task_date", "planned_start_date", "sub_institute_id"]);
if (!$r || (int) $r->sub_institute_id < 99000) { fwrite(STDERR, "task is not a sentinel task\n"); exit(3); }
echo ($r->task_date ?? "null"), " ", ($r->planned_start_date ?? "null"), "\n";' "$TASK"; }

fail=0
for round in $(seq 1 "$ROUNDS"); do
  read -r DUE START < <(read_task) || { echo "cannot read the task"; exit 2; }
  START_ARG=$START; [ "$START" = "null" ] && START_ARG=null
  D1=$(python -c "import datetime as d; print((d.date.fromisoformat('$DUE') + d.timedelta(days=3)).isoformat())")
  D2=$(python -c "import datetime as d; print((d.date.fromisoformat('$DUE') + d.timedelta(days=5)).isoformat())")
  AT=$(python -c "import time; print(int(time.time()*1000) + 12000)")
  OUT1=$(mktemp); OUT2=$(mktemp)
  php $E/sp_concurrency_probe.php "$SESSION" "$PERSONA" "$TASK" "$D1" "$START_ARG" "$DUE" "$AT" "writer-1 (+3 days)" > "$OUT1" 2>&1 &
  P1=$!
  php $E/sp_concurrency_probe.php "$SESSION" "$PERSONA" "$TASK" "$D2" "$START_ARG" "$DUE" "$AT" "writer-2 (+5 days)" > "$OUT2" 2>&1 &
  P2=$!
  wait $P1 $P2
  read -r FINAL _ < <(read_task)
  python - "$OUT1" "$OUT2" "$FINAL" "$D1" "$D2" "$round" <<'EOF'
import json, sys
o1, o2, final, d1, d2, rnd = sys.argv[1:7]
rows = []
for f in (o1, o2):
    txt = open(f, encoding='utf-8', errors='replace').read().strip().splitlines()
    try:
        rows.append(json.loads(txt[-1]))
    except Exception:
        rows.append({'error': ' | '.join(txt)[:300]})
for r in rows:
    print('  round', rnd, json.dumps(r))
codes = sorted([r.get('http_status') for r in rows if 'http_status' in r])
winner = [r for r in rows if r.get('http_status') == 200]
loser = [r for r in rows if r.get('http_status') == 409 and r.get('code') == 'schedule_changed']
ok = codes == [200, 409] and len(winner) == 1 and len(loser) == 1 and final == winner[0]['new_due_date']
print('  round', rnd, 'RESULT:', 'PASS' if ok else 'FAIL', '| statuses', codes, '| stored due', final, '| winner wanted', winner[0]['new_due_date'] if winner else None)
sys.exit(0 if ok else 1)
EOF
  [ $? -eq 0 ] || fail=1
  rm -f "$OUT1" "$OUT2"
done
[ $fail -eq 0 ] && echo "ALL ROUNDS PASSED" || echo "A ROUND FAILED"
exit $fail
