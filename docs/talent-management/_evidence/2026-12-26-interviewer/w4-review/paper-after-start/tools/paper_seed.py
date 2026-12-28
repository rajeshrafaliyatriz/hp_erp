"""Seed for the 'paper comes with Start' browser run (28 Dec 2026), LOCAL CLONE ONLY (back end on :8000 started with smoke_env.sh).
Makes two synthetic candidates, each invited to Test 1 through HR's real route: "Smoke Golf" (a timed test, the plan's own limit) and "Smoke Hotel" (the same test with NO limit: the limit frozen on THIS sitting is removed).
Writes ids and tokens to paper_state.json (a file in the scratchpad); NEVER prints a token."""
import json
import sys

SMOKE = "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke"
OUT = "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/w4/lead/paper/paper_state.json"
sys.path.insert(0, SMOKE)
import sapi  # noqa: E402
import seed1  # noqa: E402
import seed2_lib  # noqa: E402


def main():
    import os

    state = json.load(open(OUT)) if os.path.exists(OUT) else {}
    # python paper_seed.py india   -> only the labels named on the command line (timed unless it is "hotel")
    names = {"golf": "Golf", "hotel": "Hotel", "india": "India", "juliet": "Juliet"}
    wanted = [a for a in sys.argv[1:] if a in names] or ["golf", "hotel"]
    for label in wanted:
        app = seed1.candidate("Smoke", names[label])
        token = seed2_lib.link_for(app, 1)
        state[label] = {"application": app, "token": token}
        print(label, "application", app, "; have link:", bool(token))
        if label == "hotel":
            print(sapi.sql(f"update talent_candidate_assessments set time_limit_minutes=NULL where application_id={app} and round_no=1"))
    for label in wanted:
        app = state[label]["application"]
        print(label, sapi.sql(f"select id, application_id, round_no, status, time_limit_minutes, deadline_at, attempt_id from talent_candidate_assessments where application_id={app}"))
        state[label]["sitting"] = int(sapi.sql(f"select id from talent_candidate_assessments where application_id={app} and round_no=1 order by id desc limit 1").split("\n")[-1])

    json.dump(state, open(OUT, "w"), indent=1)
    print("state written (ids and tokens stay in the file)")


main()
