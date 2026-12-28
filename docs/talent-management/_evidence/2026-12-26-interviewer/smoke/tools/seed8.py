"""Smoke seed, part 8 (local clone only): a fresh case for the BROWSER run. Echo has no test at all and an interview that ended this morning: the employee still owes a scorecard and
a second guest has not opened the door yet. Keys and values of secrets stay in smoke_state.json."""
import datetime
import json
import sys

sys.path.insert(0, "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke")
import sapi  # noqa: E402
import seed1  # noqa: E402

state = json.load(open(sapi.SMOKE + "/smoke_state.json"))


def save():
    json.dump(state, open(sapi.SMOKE + "/smoke_state.json", "w"), indent=1)


def main():
    app = state["apps"].get("echo") or seed1.candidate("Smoke", "Echo")
    state["apps"]["echo"] = app
    save()
    today = datetime.date.today().isoformat()
    body = {"job_id": 383, "applicant_id": str(app), "interview_date": today, "time": "09:00", "duration": 30, "location": "Video", "mode": "video",
            "meeting_link": "https://meet.example.invalid/echo-room", "instructions": "A first conversation about background and motivation.",
            "interviewer_id": [63], "status": "Scheduled", "sub_institute_id": 6, "user_id": 28}
    code, res = sapi.call("admin", "POST", "api/interview-schedules", body)
    print(f"interview for Echo: HTTP {code} {sapi.short(res, 120)}")
    iid = ((res.get("data") or {}).get("id")) if isinstance(res, dict) else None
    state.setdefault("interviews", {})["echo"] = iid
    save()
    code, res = sapi.call("admin", "POST", f"api/interview-schedules/{iid}/guests", {"name": "Guest Browser", "email": "guest.browser@example.invalid"})
    print(f"guest: HTTP {code} {sapi.short((res or {}).get('message') if isinstance(res, dict) else res, 160)}")
    pid = (((res.get("data") or {}).get("participant")) or {}).get("id") if isinstance(res, dict) else None
    code, res = sapi.call("admin", "POST", f"api/interview-schedules/{iid}/participants/{pid}/access", {})
    access = (res.get("data") or {}).get("access") or {}
    state["guest2_pid"], state["guest2_id"], state["guest2_pass"] = pid, access.get("access_id"), access.get("passcode")
    save()
    print("guest 2 participant:", pid, "; have ID:", bool(state["guest2_id"]), "; have passcode:", bool(state["guest2_pass"]))
    print("interviews now:", state["interviews"])
    print(sapi.sql("select id, interview_id, user_id, left(guest_name,18) guest, state, (access_id is not null) has_access from talent_interview_interviewers order by id"))


main()
