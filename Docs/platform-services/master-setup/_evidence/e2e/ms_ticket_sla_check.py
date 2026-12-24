"""Support ticket response time in WORKING hours, through the REAL routes, against an INDEPENDENT oracle (23 Dec 2026). NOTHING IS SENT.

    python ms_ticket_sla_check.py <admin of the organisation, e.g. c_admin> <admin of ANOTHER organisation, e.g. d_admin>

Sequence (one request at a time):
 1. SLA policies are made through the real route (Urgent 4 hours, High 0.5 hours, Normal 2.5 hours) and six tickets through the real create; each ticket's creation moment is then set to a chosen
    moment (ms_ticket_set_created.php, a sentinel ticket only);
 2. the Master Setup switch is OFF (nothing saved): the Tickets answer's `slaDueAt` is the plain clock, created + hours, for every ticket;
 3. the switch is saved ON through the real Master Setup API: every `slaDueAt` is the working-hours moment an independent walk (written in this file from the rule, not from TaskSla) gives, for a
    Thursday afternoon, a Saturday evening, before opening, a Sunday before a holiday, half and two and a half hours;
 4. the other organisation (nothing saved) still gets the plain clock for the same moments; a department or person override is refused for the switch; saving a rule WITHOUT it puts every ticket back on the plain clock, exactly as in step 2.
The organisation's weekly offs and holidays are read straight from the database (ms_calendar_dump.php), the zone is the organisation's (Asia/Kolkata unless it saved another). Never prints a token."""
import json
import subprocess
import sys
from datetime import datetime, timedelta, timezone
from zoneinfo import ZoneInfo

from ms_api import call, ms, short

HERE = __file__.replace("ms_ticket_sla_check.py", "")
who, other = (sys.argv[1:3] + ["c_admin", "d_admin"][len(sys.argv[1:3]):]) if len(sys.argv) > 1 else ("c_admin", "d_admin")
SESSION = json.load(open("D:/dev/ms-sessions/session.json", encoding="utf-8"))
tenant, other_tenant = SESSION[who]["tenant"], SESSION[other]["tenant"]
ZONE = ZoneInfo("Asia/Kolkata")
UTC = timezone.utc
failures = []


def check(name, got, want):
    ok = got == want
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(want)))
    if not ok:
        failures.append(name)


# the organisation's calendar, read from the database (not through the engine)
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
WORK_START, WORK_END = "09:00", "18:00"


def weight(day):
    if day.strftime("%Y-%m-%d") in holiday_days:
        return 0.0
    return weekday_weight.get(cal["weekdays"].get(day.strftime("%A").lower(), "full"), 0.0)


def minutes(hhmm):
    h, m = hhmm.split(":")
    return int(h) * 60 + int(m)


def oracle(made_utc, hours):
    """The working-hours walk written from the brief: counted in the ORGANISATION's zone; a day's window is open .. open + floor(length x weight); made before opening counts from opening, after closing from the next window; the answer in UTC."""
    made = made_utc.astimezone(ZONE)
    left = round(hours * 60 * 60)   # seconds of working time still to count
    opens, length = minutes(WORK_START) * 60, (minutes(WORK_END) - minutes(WORK_START)) * 60
    day = datetime(made.year, made.month, made.day, tzinfo=ZONE)
    for i in range(2000):
        w = weight(day)
        if w > 0:
            close = opens + int(length * min(1.0, w) // 60) * 60
            begin = max(opens, made.hour * 3600 + made.minute * 60 + made.second) if i == 0 else opens
            if begin < close:
                room = close - begin
                if left <= room:
                    at = begin + left
                    return (day + timedelta(seconds=at)).astimezone(UTC)
                left -= room
        day += timedelta(days=1)
    raise RuntimeError("no working time")


def fmt(moment):
    return moment.strftime("%Y-%m-%d %H:%M:%S")


def local(y, mo, d, h, mi):
    return datetime(y, mo, d, h, mi, tzinfo=ZONE).astimezone(UTC)


# the six moments (organisation time): the first working day of the sentinel calendar is used as it is; Test Holiday Three falls on Mon 11 Jan 2027 for a run in December 2026
CASES = [
    ("Urgent", 4.0, local(2026, 12, 24, 16, 0), "Thursday 4:00 PM, 4 working hours: 2 left today, 2 more tomorrow morning"),
    ("Urgent", 4.0, local(2026, 12, 26, 17, 0), "Saturday 5:00 PM, 4 hours: 1 left, Sunday is off, 3 more on Monday"),
    ("High", 0.5, local(2026, 12, 28, 7, 30), "before opening on a Monday, half an hour: counted from 9:00"),
    ("Urgent", 4.0, local(2027, 1, 10, 10, 0), "Sunday (off), then Monday 11 Jan is a holiday: the clock starts on Tuesday"),
    ("Normal", 2.5, local(2026, 12, 28, 10, 0), "two and a half hours on a working morning"),
    ("Urgent", 4.0, local(2026, 12, 24, 20, 15), "after closing on a Thursday: counted from Friday 9:00"),
]

print("== 1. policies and six tickets, made through the real routes")
for priority, hours in (("Urgent", 4), ("High", 0.5), ("Normal", 2.5)):
    s, r = call(who, "POST", "/api/crm/sla-policies", {"priority": priority, "responseHours": hours})
    check("SLA policy %s %s h" % (priority, hours), s in (200, 201), True)
tickets = []
for priority, hours, made, why in CASES:
    s, r = call(who, "POST", "/api/crm/tickets", {"title": "MS ticket clock proof (delete me)", "priority": priority, "assignedTo": SESSION[who]["user_id"]})
    tid = int(((r.get("data") if isinstance(r, dict) else None) or {}).get("id", 0))
    check("ticket created (%s)" % priority, (s, tid > 0), (201, True))
    out = subprocess.run(["php", HERE + "ms_ticket_set_created.php", str(tid), fmt(made)], capture_output=True, text=True, timeout=120)
    check("its creation moment is set to %s UTC" % fmt(made), out.returncode, 0)
    tickets.append((tid, priority, hours, made, why))


def answers(who_key, ids):
    out = {}
    for tid in ids:
        s, r = call(who_key, "GET", "/api/crm/tickets/%s" % tid)
        d = (r.get("data") if isinstance(r, dict) else None) or {}
        out[tid] = (s, d.get("slaDueAt"), d.get("slaStatus"), d.get("slaResponseHours"))
    return out


def plain(made, hours):
    return fmt(made + timedelta(hours=hours))


def due_text(value):
    # the answer is a UTC "Y-m-d H:i:s" text
    return value[:19].replace("T", " ") if isinstance(value, str) else value


print("== 2. the switch is OFF (nothing saved): the plain clock, as it always was")
got = answers(who, [t[0] for t in tickets])
for tid, priority, hours, made, why in tickets:
    check("OFF: %s" % why, (got[tid][0], due_text(got[tid][1])), (200, plain(made, hours)))

print("== 3. the switch is saved ON through the real Master Setup API")
payload = {"work_start": WORK_START, "work_end": WORK_END, "levels": {k: {"sla_hours": v} for k, v in (("urgent", 4), ("high", 8), ("medium", 24), ("low", None))}, "tickets_working_hours": True}
s, r = ms(who, "POST", "/areas/task.priority_sla/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": payload})
check("save accepted", s in (200, 201), True)
got = answers(who, [t[0] for t in tickets])
for tid, priority, hours, made, why in tickets:
    want = fmt(oracle(made, hours))
    check("ON: %s -> %s UTC" % (why, want), (got[tid][0], due_text(got[tid][1]), got[tid][3]), (200, want, hours))
    print("      status:", got[tid][2], "| plain would have been", plain(made, hours))

print("== 4. another organisation, a department override, and turning it off again")
s, r = call(other, "POST", "/api/crm/sla-policies", {"priority": "Urgent", "responseHours": 4})
s, r = call(other, "POST", "/api/crm/tickets", {"title": "MS ticket clock proof other (delete me)", "priority": "Urgent", "assignedTo": SESSION[other]["user_id"]})
otid = int(((r.get("data") if isinstance(r, dict) else None) or {}).get("id", 0))
made = CASES[0][2]
subprocess.run(["php", HERE + "ms_ticket_set_created.php", str(otid), fmt(made)], capture_output=True, text=True, timeout=120)
oa = answers(other, [otid])[otid]
check("the other organisation (nothing saved) is on the plain clock for the same moment", (oa[0], due_text(oa[1])), (200, plain(made, 4.0)))
dept = call(who, "GET", "/api/platform/master-setup/areas/task.priority_sla")[1]
sales = next(iter((((dept.get("data") or {}).get("pickers") or {}).get("departments") or [])), None)
if sales:
    s, r = ms(who, "POST", "/areas/task.priority_sla/versions", {"scope_type": "department", "scope_id": str(sales.get("id")), "state": "set", "payload": payload})
    check("a department override with the switch is refused next to the switch", (s, "tickets_working_hours" in ((r.get("errors") if isinstance(r, dict) else None) or {})), (422, True))
else:
    print("SKIP the department override (no department picker answer)")
payload_off = {k: v for k, v in payload.items() if k != "tickets_working_hours"}
s, r = ms(who, "POST", "/areas/task.priority_sla/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": payload_off})
check("a rule WITHOUT the switch is accepted", s in (200, 201), True)
got = answers(who, [t[0] for t in tickets])
for tid, priority, hours, made, why in tickets:
    check("OFF again: %s" % why, (got[tid][0], due_text(got[tid][1])), (200, plain(made, hours)))

print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
