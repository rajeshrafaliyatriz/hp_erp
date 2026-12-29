"""Smoke seed, part 7 (local clone only): the employee rates and submits; HR reads the guest's access details; the guest opens the public door and submits; HR reads the debrief.
Keys and shapes are printed, values of secrets (Interview ID, passcode, session) are kept in smoke_state.json and never printed."""
import json
import sys

sys.path.insert(0, "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke")
import sapi  # noqa: E402

STATE_FILE = sapi.SMOKE + "/smoke_state.json"
state = json.load(open(STATE_FILE))
past = state["interviews"]["past"]
pid = state["guest_pid"]


def save():
    json.dump(state, open(STATE_FILE, "w"), indent=1)


def shape(x, depth=0):
    if isinstance(x, dict):
        return {k: (shape(v, depth + 1) if depth < 1 else type(v).__name__) for k, v in x.items()}
    if isinstance(x, list):
        return [shape(x[0], depth + 1)] if x else []
    return type(x).__name__


def main():
    print("1) the employee's scorecard: the criteria of the brief")
    code, res = sapi.call("employee", "GET", f"api/me/talent/interviews/{past}")
    data = res.get("data") or {}
    mine = data.get("my_scorecard") or {}
    print("  my_scorecard keys:", sorted(mine.keys()))
    crit = mine.get("criteria") or []
    print(f"  criteria ({len(crit)}):", [(c.get("key"), c.get("name")) for c in crit][:6])
    print("  scale:", [(s.get("level"), s.get("word")) for s in (mine.get("scale") or [])][:6])
    print("  recommendations:", mine.get("recommendations"))
    keys = [c.get("key") for c in crit]
    state["criteria_keys"] = keys
    save()
    ratings = [{"key": k, "level": (4 if i % 2 == 0 else 3), "note": ""} for i, k in enumerate(keys)]

    print("2) the employee submits a full scorecard")
    code, res = sapi.call("employee", "POST", f"api/me/talent/interviews/{past}/scorecard/submit", {
        "ratings": ratings, "recommendation": "yes", "comments": "Strong on problem solving, calm under questions; would work well with the team.",
        "strengths": "Structured thinking", "concerns": "Needs more depth on estimation"})
    print(f"  submit: HTTP {code} {sapi.short(res, 260)}")

    print("3) HR reads the guest's access details (admin)")
    code, res = sapi.call("admin", "POST", f"api/interview-schedules/{past}/participants/{pid}/access", {})
    access = (res.get("data") or {}).get("access") or {}
    print(f"  HTTP {code}; access keys: {sorted(access.keys())}")
    for k in access:
        if k in ("passcode", "link", "url", "access_id", "interview_id", "id", "text", "copy_text"):
            print(f"    {k}: <{type(access[k]).__name__}, {len(str(access[k]))} chars>")
    state["guest_id"] = access.get("access_id") or access.get("interview_id") or access.get("id")
    state["guest_pass"] = access.get("passcode")
    save()
    print("  Interview ID present:", bool(state["guest_id"]), "; passcode present:", bool(state["guest_pass"]))

    print("4) a recruiter-level read of the passcode is refused? (the only logins here are admin and employee: the EMPLOYEE must be refused)")
    code, res = sapi.call("employee", "POST", f"api/interview-schedules/{past}/participants/{pid}/access", {})
    print(f"  employee asks for the passcode: HTTP {code} (403 expected)")

    print("5) the guest at the public door")
    code, res = sapi.pub("POST", "api/interview-guest/open", {"access_id": state["guest_id"], "passcode": "AAAA-BBBB"})
    print(f"  wrong passcode: HTTP {code} {sapi.short(res, 140)}")
    code, res = sapi.pub("POST", "api/interview-guest/open", {"access_id": state["guest_id"], "passcode": state["guest_pass"]})
    print(f"  right passcode: HTTP {code}; keys: {sorted((res.get('data') or res).keys()) if isinstance(res, dict) else '-'}")
    d = (res.get("data") or res) if isinstance(res, dict) else {}
    session = d.get("session")
    state["guest_session"] = session
    save()
    print("  got a session:", bool(session))
    code, res = sapi.pub("POST", "api/interview-guest/brief", {"session": session})
    b = (res.get("data") or {}) if isinstance(res, dict) else {}
    print(f"  guest brief: HTTP {code}; keys: {sorted(b.keys())}")
    text = json.dumps(res)
    row = sapi.sql(f"select email, mobile, expected_salary from talent_job_applications where id={state['apps']['alpha']}").split("\n")[-1].split("\t")
    for label, needle in zip(["candidate e-mail", "candidate mobile", "expected salary"], row):
        print(f"    leak check: the guest brief contains the {label}: {bool(needle) and needle in text}")
    gb = b.get("brief") or {}
    others = gb.get("others")
    print("  others' scorecards visible to the guest BEFORE their own is in:", others)
    gcrit = ((gb.get("my_scorecard") or {}).get("criteria")) or []
    gkeys = [c.get("key") for c in gcrit]
    print("  guest criteria:", gkeys)

    print("6) the guest submits a scorecard")
    gr = [{"key": k, "level": 3, "note": ""} for k in gkeys]
    code, res = sapi.pub("POST", "api/interview-guest/scorecard/submit", {"session": session, "ratings": gr, "recommendation": "yes",
                         "comments": "Good conversation; clear answers about past work and how they learn new things.", "strengths": "Communication", "concerns": "None"})
    print(f"  submit: HTTP {code} {sapi.short(res, 220)}")
    code, res = sapi.pub("POST", "api/interview-guest/brief", {"session": session})
    b2 = (res.get("data") or {}) if isinstance(res, dict) else {}
    print(f"  after submitting, the guest sees the others: {sapi.short(((b2.get('brief') or {}).get('others')), 420)}")

    print("7) HR debrief of the interview")
    code, res = sapi.call("admin", "GET", f"api/interview-schedules/{past}/brief")
    print(f"  HTTP {code}; keys: {sorted((res.get('data') or {}).keys()) if isinstance(res, dict) else '-'}")


main()
