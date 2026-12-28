"""Smoke seed, part 3 (local clone only): put the cards in Assessment the way HR does on the board, give Alpha a retake of test 1 (all right),
watch the rule send test 2 by itself, sit test 2, and see the application move to Interview Scheduled. Bravo stays failed (needs a decision)."""
import json
import sys

sys.path.insert(0, "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke")
import sapi  # noqa: E402
import seed2_lib as lib  # noqa: E402

state = json.load(open(sapi.SMOKE + "/smoke_state.json"))
apps, bps = state["apps"], state["blueprints"]


def rows(label):
    print(label)
    print(sapi.sql("select id, application_id app, round_no rn, attempt_no att, status, score, max_score mx, percent pct, pass_percent bar, qualified q, (superseded_at is not null) sup from talent_candidate_assessments where sub_institute_id=6 and application_id in (%s) order by application_id, round_no, attempt_no" % ",".join(str(v) for v in apps.values())))
    print(sapi.sql("select id, status, shortlist_verdict v, shortlist_source src, left(shortlist_reason,40) why from talent_job_applications where id in (%s)" % ",".join(str(v) for v in apps.values())))


def main():
    print("1) HR drags the cards to Assessment (the board route)")
    for name in ("alpha", "bravo", "charlie"):
        code, body = sapi.call("admin", "POST", f"api/job-applications/{apps[name]}/status", {"status": "Assessment"})
        print(f"  {name}: HTTP {code} {sapi.short(body, 140)}")

    print("2) Alpha: retake of test 1, all right")
    t = lib.link_for(apps["alpha"], bps["1"], retake=True)
    lib.sit(t, 1, 5)
    rows("   after Alpha's retake:")

    print("3) the rule should have sent test 2 to Alpha by itself; HR copies the link and Alpha sits it")
    t2 = lib.link_for(apps["alpha"], bps["2"])
    lib.sit(t2, 2, 5)
    rows("   after Alpha's test 2:")


main()
