"""Smoke seed, part 6 (local clone only): interviews. HR schedules one interview that has ENDED (today 10:00) and one for tomorrow, with the employee (user 63) on the panel;
the employee reads the brief, saves a draft and submits; HR adds a guest and reads the access details; the guest opens the door and submits. Prints shapes and leak checks, no secrets."""
import datetime
import json
import re
import sys

sys.path.insert(0, "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke")
import sapi  # noqa: E402

STATE_FILE = sapi.SMOKE + "/smoke_state.json"
state = json.load(open(STATE_FILE))
apps = state["apps"]
JOB = 383


def save():
    json.dump(state, open(STATE_FILE, "w"), indent=1)


def keys(x, depth=0):
    if isinstance(x, dict):
        return {k: (keys(v, depth + 1) if depth < 1 else type(v).__name__) for k, v in x.items()}
    if isinstance(x, list):
        return [keys(x[0], depth + 1)] if x else []
    return type(x).__name__


def schedule(app, date, time_text, label):
    body = {
        "job_id": JOB, "applicant_id": str(app), "interview_date": date, "time": time_text, "duration": 45, "location": "Video",
        "mode": "video", "meeting_link": "https://meet.example.invalid/smoke-room", "instructions": "Please focus on problem solving; the candidate sat two aptitude tests.",
        "interviewer_id": [63], "status": "Scheduled", "sub_institute_id": 6, "user_id": 28,
    }
    code, res = sapi.call("admin", "POST", "api/interview-schedules", body)
    print(f"  {label}: HTTP {code} {sapi.short(res, 230)}")
    iid = ((res.get("data") or {}).get("id")) if isinstance(res, dict) else None
    return iid


def main():
    today = datetime.date.today().isoformat()
    tomorrow = (datetime.date.today() + datetime.timedelta(days=1)).isoformat()

    print("1) HR schedules two interviews with the employee (user 63) on the panel")
    state["interviews"] = {
        "past": schedule(apps["alpha"], today, "10:00", "Alpha, today 10:00 (already ended)"),
        "next": schedule(apps["delta"], tomorrow, "11:00", "Delta, tomorrow 11:00"),
    }
    save()
    past = state["interviews"]["past"]
    if not past:
        print("  STOP: no interview id"); return

    print("2) the employee: My interviews")
    code, res = sapi.call("employee", "GET", "api/me/talent/interviews")
    print(f"  list: HTTP {code}; shape: {json.dumps(keys(res.get('data') if isinstance(res, dict) else res))[:420]}")
    code, res = sapi.call("employee", "GET", f"api/me/talent/interviews/{past}")
    print(f"  brief of interview {past}: HTTP {code}")
    text = json.dumps(res)
    app = sapi.sql(f"select email, mobile, expected_salary from talent_job_applications where id={apps['alpha']}").split("\n")[-1].split("\t")
    for label, needle in zip(["candidate e-mail", "candidate mobile", "expected salary"], app):
        print(f"    leak check: the brief contains the {label}: {needle and needle in text}")
    data = res.get("data") if isinstance(res, dict) else {}
    print(f"    brief keys: {sorted(data.keys()) if isinstance(data, dict) else '-'}")
    sc = (data or {}).get("scorecard") or {}
    crit = sc.get("criteria") or []
    print(f"    scorecard criteria ({len(crit)}): {[c.get('key') for c in crit]}")
    state["criteria_keys"] = [c.get("key") for c in crit]
    save()
    ratings = {k: 4 for k in state["criteria_keys"][:3]}

    print("3) the employee saves a draft, then submits")
    code, res = sapi.call("employee", "PUT", f"api/me/talent/interviews/{past}/scorecard", {"ratings": ratings, "comments": "Draft: clear thinker, still checking depth."})
    print(f"  draft: HTTP {code} {sapi.short(res, 160)}")
    code, res = sapi.call("employee", "POST", f"api/me/talent/interviews/{past}/scorecard/submit", {
        "ratings": ratings, "recommendation": "yes", "comments": "Strong on problem solving, calm under questions; would work well with the team.",
        "strengths": "Structured thinking", "concerns": "Needs more depth on estimation"})
    print(f"  submit: HTTP {code} {sapi.short(res, 220)}")

    print("4) HR adds an outside guest to the same interview and reads the access details")
    code, res = sapi.call("admin", "POST", f"api/interview-schedules/{past}/guests", {"name": "Guest Interviewer", "email": "guest.interviewer@example.invalid"})
    print(f"  add guest: HTTP {code} {sapi.short(res, 300)}")
    pid = None
    if isinstance(res, dict):
        d = res.get("data") or {}
        pid = d.get("participant_id") or (d.get("participant") or {}).get("id") or d.get("id")
    if not pid:
        row = sapi.sql(f"select id from talent_interview_interviewers where interview_id={past} and user_id is null order by id desc limit 1").split("\n")[-1]
        pid = int(row) if row.isdigit() else None
    print("  guest participant id:", pid)
    state["guest_pid"] = pid
    save()
    code, res = sapi.call("admin", "POST", f"api/interview-schedules/{past}/participants/{pid}/access", {})
    print(f"  access details: HTTP {code}; keys: {sorted((res.get('data') or {}).keys()) if isinstance(res, dict) else '-'}")
    d = (res.get("data") or {}) if isinstance(res, dict) else {}
    state["guest_id"] = d.get("access_id") or d.get("interview_id") or d.get("id_code")
    state["guest_pass"] = d.get("passcode")
    save()
    print("  have an Interview ID:", bool(state.get("guest_id")), "; have a passcode:", bool(state.get("guest_pass")), "(values are kept in smoke_state.json, not printed)")


main()
