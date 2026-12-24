"""Task priorities and deadlines: what the REAL endpoint and the REAL create do, checked against an INDEPENDENT working-hours walk (22 Dec 2026).

    python -I ms_task_sla_check.py <who e.g. c_admin> <assignee key e.g. c_priya>

Needs: my back end on :8080, the sentinel session file, and the policy saved through the screen (working hours + hours per level). Reads the policy back from the API, reads the weekly-off
pattern and the holidays straight from the database (ms_calendar_dump.php), works every deadline out again in this file (written from the rule of the brief, not from TaskSla), and
compares. Then creates a task through the real Create Task route with no due date and reads the row. Never prints a token.
"""
import json
import subprocess
import sys
from datetime import datetime, timedelta

from ms_api import call, ms, short

HERE = __file__.replace("ms_task_sla_check.py", "")
who = sys.argv[1] if len(sys.argv) > 1 else "c_admin"
assignee_key = sys.argv[2] if len(sys.argv) > 2 else "c_priya"
SESSION = json.load(open("D:/dev/ms-sessions/session.json", encoding="utf-8"))
tenant = SESSION[who]["tenant"]
assignee = SESSION[assignee_key]["user_id"]
failures = []


def check(name, got, want):
    ok = got == want
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(want)))
    if not ok:
        failures.append(name)


# 1. the policy as the API says it is now
status, detail = ms(who, "GET", "/areas/task.priority_sla")
data = detail.get("data", detail) if isinstance(detail, dict) else {}
org = next((lv for lv in data.get("levels", []) if lv.get("scope_type") == "organisation"), None)
payload = ((org or {}).get("in_force") or {}).get("payload") or {}
print("policy:", short(payload, 400))
work_start, work_end = payload.get("work_start", "09:00"), payload.get("work_end", "18:00")
hours_of = {k: (v or {}).get("sla_hours") for k, v in (payload.get("levels") or {}).items()}

# 2. the calendar, read from the database (not through the engine)
cal = json.loads(subprocess.run(["php", HERE + "ms_calendar_dump.php", str(tenant)], capture_output=True, text=True, timeout=120).stdout)
weekday_weight = {"full": 1.0, "half": 0.5}
holiday_days = set()
for h in cal["holidays"]:
    if h["day_type"] == "full":
        d = datetime.strptime(h["from"], "%Y-%m-%d")
        end = datetime.strptime(h["to"] or h["from"], "%Y-%m-%d")
        while d <= end:
            holiday_days.add(d.strftime("%Y-%m-%d"))
            d += timedelta(days=1)


def weight(day):
    if day.strftime("%Y-%m-%d") in holiday_days:
        return 0.0
    return weekday_weight.get(cal["weekdays"].get(day.strftime("%A").lower(), "full"), 0.0)


def minutes(hhmm):
    h, m = hhmm.split(":")
    return int(h) * 60 + int(m)


def oracle(made, hours):
    """Working-hours walk written from the brief: a day's window is open .. open + floor(length x weight) minutes; made before opening counts from opening; after closing, from the next window."""
    left = hours * 60
    opens, length = minutes(work_start), minutes(work_end) - minutes(work_start)
    day = datetime(made.year, made.month, made.day)
    for i in range(2000):
        w = weight(day)
        if w > 0:
            close = opens + int(length * min(1.0, w))
            begin = max(opens, made.hour * 60 + made.minute) if i == 0 else opens
            if begin < close:
                room = close - begin
                if left <= room:
                    at = begin + left
                    return day.replace(hour=at // 60, minute=at % 60)
                left -= room
        day += timedelta(days=1)
    raise RuntimeError("no working time")


def ask(priority, made):
    s, r = call(who, "GET", "/api/task-management/sla-default?priority=%s&assignee_id=%s&from=%s" % (priority, assignee, made.strftime("%Y-%m-%d %H:%M").replace(" ", "%20")))
    return s, (r.get("data") if isinstance(r, dict) else None) or {}


cases = [
    ("Urgent", datetime(2027, 1, 4, 16, 0), "made Monday 4:00 PM, 4 working hours: spills into Tuesday morning"),
    ("Urgent", datetime(2027, 1, 4, 7, 30), "made before opening: counts from 9:00"),
    ("Urgent", datetime(2027, 1, 8, 19, 0), "made Friday after closing: counts from Saturday 9:00"),
    ("High", datetime(2027, 1, 9, 16, 0), "made Saturday 4:00 PM, 8 hours: Sunday is off and Monday 11 Jan is a holiday"),
    ("Medium", datetime(2027, 1, 4, 10, 0), "24 working hours over three days"),
]
for priority, made, why in cases:
    hours = hours_of.get(priority.lower())
    s, got = ask(priority, made)
    if hours is None:
        check("%s %s: no clock, nothing filled in (%s)" % (priority, made.date(), why), (s, got.get("hours"), got.get("due_date"), got.get("time_end")), (200, None, None, None))
        continue
    due = oracle(made, hours)
    check("%s %s: %s" % (priority, made.strftime("%a %d %b %H:%M"), why), (s, got.get("hours"), got.get("due_date"), got.get("time_end")), (200, hours, due.strftime("%Y-%m-%d"), due.strftime("%H:%M")))

s, _ = call(who, "GET", "/api/task-management/sla-default?priority=Nonsense&assignee_id=%s" % assignee)
check("an unknown priority is refused", s, 422)
other = SESSION["a_priya"]["user_id"]
s, _ = call(who, "GET", "/api/task-management/sla-default?priority=Urgent&assignee_id=%s" % other)
check("a person of another organisation is not found", s, 404)

# 3. the real create, with no due date typed, and with one typed
urgent_hours = hours_of.get("urgent")
if urgent_hours:
    before = ask("Urgent", datetime.now())[1]
    s, r = call(who, "POST", "/api/task-management/legacy-tasks", {"title": "Master Setup SLA proof (delete me)", "assignee_id": assignee, "priority": "Urgent", "syear": "2026"})
    task_id = ((r.get("data") or {}).get("id") if isinstance(r, dict) else None)
    after = ask("Urgent", datetime.now())[1]
    check("create with no due date: accepted", s in (200, 201), True)
    row = json.loads(subprocess.run(["php", HERE + "ms_task_row.php", str(task_id)], capture_output=True, text=True, timeout=120).stdout or "{}")
    print("task row:", short(row, 300))
    ok = (row.get("task_date"), (row.get("time_end") or "")[:5]) in {(before.get("due_date"), before.get("time_end")), (after.get("due_date"), after.get("time_end"))}
    check("the new task's due date and time are the ones the endpoint gives", ok, True)
    check("the priority is stored as the name", row.get("task_type"), "Urgent")
    s2, r2 = call(who, "POST", "/api/task-management/legacy-tasks", {"title": "Master Setup SLA proof typed (delete me)", "assignee_id": assignee, "priority": "Urgent", "due_date": "2027-03-01", "syear": "2026"})
    task2 = ((r2.get("data") or {}).get("id") if isinstance(r2, dict) else None)
    row2 = json.loads(subprocess.run(["php", HERE + "ms_task_row.php", str(task2)], capture_output=True, text=True, timeout=120).stdout or "{}")
    check("a typed due date is kept", (row2.get("task_date"), row2.get("time_end")), ("2027-03-01", None))
else:
    print("NOTE: no Urgent hours in the policy, the create checks were skipped")

print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
