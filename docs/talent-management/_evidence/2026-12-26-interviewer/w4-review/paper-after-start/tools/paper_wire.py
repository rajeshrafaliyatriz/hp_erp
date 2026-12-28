"""The real wire, on the LOCAL clone (back end on :8000): what GET candidate-assessment/{token} says before Start and after Start, for a timed and an untimed sitting. Never prints a token."""
import json
import sys

SMOKE = "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke"
STATE = "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/w4/lead/paper/paper_state.json"
sys.path.insert(0, SMOKE)
import sapi  # noqa: E402
import seed1  # noqa: E402

st = json.load(open(STATE))
texts = [t for (t, _options, _correct) in seed1.PAPERS[1]]


def show(label, who):
    code, body = sapi.pub("GET", f"api/candidate-assessment/{st[who]['token']}")
    data = body.get("data", {}) if isinstance(body, dict) else {}
    raw = json.dumps(body)
    leaked = [t for t in texts if t in raw]
    print(f"{label}: HTTP {code}; started={data.get('started')}; limit={data.get('time_limit_minutes')}; questions sent={len(data.get('questions') or [])}; question_count={data.get('question_count')}; "
          f"total_marks={data.get('total_marks')}; question texts found in the answer={len(leaked)}; has an 'options' key anywhere={'options' in raw}; 'correct_option' in the answer={'correct_option' in raw}; keys={sorted(data.keys())}")
    return data


print("--- a TIMED sitting (Smoke Golf, 20 minutes)")
show("GET before Start (1)", "golf")
show("GET before Start (2, again: opening the page starts nothing)", "golf")
print("  attempt after two opens:", sapi.sql(f"select attempt_id, status, deadline_at from talent_candidate_assessments where id={st['golf']['sitting']}").replace("\n", " | "))
code, body = sapi.pub("POST", f"api/candidate-assessment/{st['golf']['token']}/start")
print("POST start: HTTP", code, "; keys", sorted((body.get("data") or {}).keys()) if isinstance(body, dict) else body)
data = show("GET after Start", "golf")
print("  first question after Start:", (data.get("questions") or [{}])[0].get("question"), "| order of ids:", [q["id"] for q in data.get("questions") or []])
print("  attempt after Start:", sapi.sql(f"select attempt_id, status, deadline_at from talent_candidate_assessments where id={st['golf']['sitting']}").replace("\n", " | "))

print("--- an UNTIMED sitting (Smoke Hotel, no limit)")
data = show("GET before Start", "hotel")
