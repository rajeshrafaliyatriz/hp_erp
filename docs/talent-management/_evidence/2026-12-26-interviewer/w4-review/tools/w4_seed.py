"""Lead's seed for the wave 4 browser run (28 Dec 2026), LOCAL CLONE ONLY (back end on :8000 started with smoke_env.sh).
Makes: a new synthetic candidate "Smoke Foxtrot" with a ONE-MINUTE timed Test 1 (so the countdown and the automatic hand-in can be watched), and a fresh link for Charlie's Test 2 (20 minutes; HR gives him more time).
Writes ids and tokens to w4_state.json (a file in the scratchpad); NEVER prints a token."""
import json
import sys

SMOKE = "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke"
STATE = "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/w4/lead/w4_state.json"
sys.path.insert(0, SMOKE)
import sapi  # noqa: E402
import seed1  # noqa: E402
import seed2_lib  # noqa: E402

CHARLIE = 1040


def main():
    state = {}
    app = seed1.candidate("Smoke", "Foxtrot")
    state["foxtrot"] = app
    token = seed2_lib.link_for(app, 1)
    state["foxtrot_token"] = token
    print("foxtrot application", app, "; have link:", bool(token))

    # the frozen limit of THIS sitting only: one minute (the plan's own limit is 20 and is not touched)
    print(sapi.sql(f"update talent_candidate_assessments set time_limit_minutes=1 where application_id={app} and round_no=1"))
    print(sapi.sql(f"select id, application_id, round_no, status, time_limit_minutes, deadline_at from talent_candidate_assessments where application_id={app}"))
    state["foxtrot_sitting"] = int(sapi.sql(f"select id from talent_candidate_assessments where application_id={app} and round_no=1 order by id desc limit 1").split("\n")[-1])

    token2 = seed2_lib.link_for(CHARLIE, 2)
    state["charlie_token"] = token2
    state["charlie"] = CHARLIE
    state["charlie_sitting"] = int(sapi.sql(f"select id from talent_candidate_assessments where application_id={CHARLIE} and round_no=2 order by id desc limit 1").split("\n")[-1])
    print("charlie test 2 sitting", state["charlie_sitting"], "; have link:", bool(token2))

    json.dump(state, open(STATE, "w"), indent=1)
    print("state written (ids and tokens stay in the file)")


main()
