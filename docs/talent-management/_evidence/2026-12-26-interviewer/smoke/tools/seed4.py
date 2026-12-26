"""Smoke seed, part 4 (local clone only): the AUTOMATIC chain. The server now has a candidate-reachable site address and the log mailer, so a clear pass must send test 2 by itself.
Charlie sits test 1 with 4 of 5 right (80 percent, 20 points over the bar). The link of test 2 is read from the mail the log mailer wrote (never printed)."""
import json
import re
import subprocess
import sys

sys.path.insert(0, "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke")
import sapi  # noqa: E402
import seed2_lib as lib  # noqa: E402

state = json.load(open(sapi.SMOKE + "/smoke_state.json"))
apps, bps = state["apps"], state["blueprints"]
LOG = "D:/dev/w1-scratch/hp_erp/storage/logs/laravel.log"


def rows(label):
    print(label)
    print(sapi.sql("select id, application_id app, round_no rn, attempt_no att, status, score, max_score mx, percent pct, pass_percent bar, qualified q, (superseded_at is not null) sup, invited_at from talent_candidate_assessments where sub_institute_id=6 and application_id in (%s) order by application_id, round_no, attempt_no" % ",".join(str(v) for v in apps.values())))
    print(sapi.sql("select id, status, shortlist_verdict v, shortlist_source src, left(shortlist_reason,40) why from talent_job_applications where id in (%s)" % ",".join(str(v) for v in apps.values())))


def newest_link_in_log(min_offset):
    with open(LOG, "rb") as f:
        f.seek(min_offset)
        tail = f.read().decode("utf-8", "replace")
    found = re.findall(r"https://smoke\.example\.test/assessment/([A-Za-z0-9]{64})", tail)
    return found[-1] if found else None


def main():
    import os
    offset = os.path.getsize(LOG)
    print("1) HR invites Charlie to test 1 (mail goes to the log; the site address now looks reachable)")
    code, res = sapi.call("admin", "POST", f"api/talent/applications/{apps['charlie']}/assessment/invite", {"blueprint_id": bps["1"]})
    print(f"  HTTP {code}: \"{sapi.short((res or {}).get('message') if isinstance(res, dict) else res, 200)}\"")
    url = ((res.get("data") or {}).get("url")) if isinstance(res, dict) else None
    t1 = lib.token_of(url) or newest_link_in_log(offset)
    print("  has link:", bool(t1))
    print("2) Charlie sits test 1: 4 of 5 right")
    offset = os.path.getsize(LOG)
    lib.sit(t1, 1, 4)
    rows("3) after test 1 (the rule should have sent test 2 to Charlie by itself):")
    t2 = newest_link_in_log(offset)
    print("  a test-2 link was written to the mail log:", bool(t2))
    if not t2:
        print(subprocess.run(["bash", "-c", f"tail -c 4000 {LOG} | grep -a 'next test' | tail -n 3 | cut -c1-400"], capture_output=True, text=True).stdout)
        return
    print("4) Charlie opens the link from the mail and sits test 2: 5 of 5")
    lib.sit(t2, 2, 5)
    rows("5) after test 2 (all tests passed: the verdict should be advance and the card at Interview Scheduled):")


main()
