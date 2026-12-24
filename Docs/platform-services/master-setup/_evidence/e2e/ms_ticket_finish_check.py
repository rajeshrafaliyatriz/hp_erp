"""Support ticket FINISH time per priority (B9, the owner's answer of 24 Dec 2026), through the REAL routes of my back end against the dev database. NOTHING IS SENT.

    python ms_ticket_finish_check.py <organisation, e.g. c_admin> <control organisation, e.g. d_admin>

Needs the column `crm_sla_policies.resolution_hours` on the database (migration 2027_01_28_100000). Sequence (one request at a time):
 1. policies are made and changed through the real route: a priority saved WITHOUT the finish key keeps the finish hours it had; one saved with null loses them; the number is checked (0.25 to 8760);
 2. tickets are made through the real create and moved in time (ms_ticket_set_created.php, sentinel tickets only): a priority with no finish hours answers `no_target` and no due moment; one with finish
    hours answers within / breached (open and late) and, once Closed through the real status route, met / breached by the moment of the close; the reply-time keys are still there and unchanged;
 3. the Master Setup working-hours switch is saved ON through the real API: the finish moment follows an INDEPENDENT working-hours walk written in this file (as ms_ticket_sla_check.py does), then OFF again;
 4. the other organisation is untouched. Never prints a token."""
import json
import subprocess
import sys
from datetime import datetime, timedelta, timezone

from ms_api import call, ms, short

HERE = __file__.replace("ms_ticket_finish_check.py", "")
who, other = (sys.argv[1:3] + ["c_admin", "d_admin"][len(sys.argv[1:3]):])
SESSION = json.load(open("D:/dev/ms-sessions/session.json", encoding="utf-8"))
tenant = SESSION[who]["tenant"]
ZONE = timezone(timedelta(hours=5, minutes=30))  # Asia/Kolkata has no daylight saving, so a fixed offset is the same and needs no tz database on this machine
UTC = timezone.utc
failures = []


def check(name, got, want):
    ok = got == want
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(want)))
    if not ok:
        failures.append(name)


def fmt(moment):
    return moment.strftime("%Y-%m-%d %H:%M:%S")


def text(value):
    return value[:19].replace("T", " ") if isinstance(value, str) else value


def parse(value):
    return datetime.strptime(text(value), "%Y-%m-%d %H:%M:%S").replace(tzinfo=UTC)


def policies(who_key):
    s, r = call(who_key, "GET", "/api/crm/sla-policies")
    items = (((r.get("data") if isinstance(r, dict) else None) or {}).get("policies")) or []
    return s, {p["priority"]: p for p in items}


def save_policy(who_key, body):
    return call(who_key, "POST", "/api/crm/sla-policies", body)


def make_ticket(priority, made_utc=None):
    s, r = call(who, "POST", "/api/crm/tickets", {"title": "MS finish time proof (delete me)", "priority": priority, "assignedTo": SESSION[who]["user_id"]})
    tid = int(((r.get("data") if isinstance(r, dict) else None) or {}).get("id", 0))
    if tid and made_utc is not None:
        subprocess.run(["php", HERE + "ms_ticket_set_created.php", str(tid), fmt(made_utc)], capture_output=True, text=True, timeout=120)
    return s, tid


def show(tid):
    s, r = call(who, "GET", "/api/crm/tickets/%s" % tid)
    return s, (r.get("data") if isinstance(r, dict) else None) or {}


def finish(d):
    return (d.get("slaResolutionStatus"), text(d.get("slaResolutionDueAt")), d.get("slaResolutionHours"))


print("== 0. a clean start: no policy in the organisation")
s, existing = policies(who)
for p in existing.values():
    call(who, "DELETE", "/api/crm/sla-policies/%s" % p["id"])
s, existing = policies(who)
check("no policy is left", (s, existing), (200, {}))

print("== 1. policies through the real route")
s, r = save_policy(who, {"priority": "Urgent", "responseHours": 4})
check("Urgent saved with the reply time only (the three-key request of a screen that knows no finish time)", s in (200, 201), True)
s, r = save_policy(who, {"priority": "High", "responseHours": 8, "resolutionHours": 48})
check("High saved with reply 8 and finish 48", s in (200, 201), True)
s, r = save_policy(who, {"priority": "Normal", "responseHours": 24, "resolutionHours": None})
check("Normal saved with an empty finish time", s in (200, 201), True)
s, got = policies(who)
check("the list answers resolutionHours: Urgent null, High 48, Normal null", (got["Urgent"].get("resolutionHours"), got["High"].get("resolutionHours"), got["Normal"].get("resolutionHours")), (None, 48.0, None))
s, r = save_policy(who, {"priority": "High", "responseHours": 6})
s, got = policies(who)
check("a request that does not name the finish hours leaves them alone (reply 6, finish still 48)", (got["High"]["responseHours"], got["High"].get("resolutionHours")), (6.0, 48.0))
s, r = save_policy(who, {"priority": "High", "responseHours": 8})
for label, value in (("0.1 (under 0.25)", 0.1), ("9000 (over 8760)", 9000), ("a word", "abc")):
    s, r = save_policy(who, {"priority": "High", "responseHours": 8, "resolutionHours": value})
    check("finish hours %s is refused (422) in words" % label, (s, "finish hours" in str((r.get("message") if isinstance(r, dict) else r)).lower()), (422, True))
s, got = policies(who)
check("a refused request changed nothing", got["High"].get("resolutionHours"), 48.0)

print("== 2. tickets through the real create and the real status route")
now = datetime.now(UTC).replace(microsecond=0)
three_days = now - timedelta(days=3)
cases = {}
for key, priority, made in (("open", "High", None), ("late", "High", three_days), ("none", "Urgent", None), ("closed_late", "High", three_days), ("closed_ok", "High", None)):
    s, tid = make_ticket(priority, made)
    check("ticket %s created" % key, (s in (200, 201), tid > 0), (True, True))
    cases[key] = tid
for key in ("open", "late", "none"):
    s, d = show(cases[key])
    created = parse(d["createdAt"])
    print("      %s: %s" % (key, short({k: d.get(k) for k in ("priority", "status", "createdAt", "slaStatus", "slaDueAt", "slaResolutionStatus", "slaResolutionDueAt", "slaResolutionHours")}, 400)))
    if key == "open":
        check("open High ticket: within, due = created + 48 h, hours 48", finish(d), ("within", fmt(created + timedelta(hours=48)), 48.0))
    elif key == "late":
        check("a High ticket made 3 days ago and still open: breached, due = created + 48 h", finish(d), ("breached", fmt(created + timedelta(hours=48)), 48.0))
    else:
        check("an Urgent ticket (no finish hours): no_target, no moment, no hours", finish(d), ("no_target", None, None))
    check("the reply-time keys are still there (%s)" % key, all(k in d for k in ("slaDueAt", "slaStatus", "slaResponseHours", "slaEscalatedAt")), True)

for key in ("closed_late", "closed_ok"):
    s, r = call(who, "PUT", "/api/crm/tickets/%s/status" % cases[key], {"status": "Closed"})
    check("%s: status changed to Closed through the real route" % key, s in (200, 201), True)
    if s not in (200, 201):
        print("      ", short(r, 300))
s, d = show(cases["closed_late"])
created = parse(d["createdAt"])
check("closed after its finish time: breached, same due moment", (d.get("status"), finish(d)), ("Closed", ("breached", fmt(created + timedelta(hours=48)), 48.0)))
s, d = show(cases["closed_ok"])
created = parse(d["createdAt"])
check("closed within its finish time: met", (d.get("status"), finish(d)), ("Closed", ("met", fmt(created + timedelta(hours=48)), 48.0)))

s, r = call(who, "GET", "/api/crm/tickets?per_page=100")
items = (((r.get("data") if isinstance(r, dict) else None) or {}).get("items")) or []
listed = {str(t["id"]): t for t in items}
want = {str(cases["open"]): "within", str(cases["late"]): "breached", str(cases["none"]): "no_target", str(cases["closed_late"]): "breached", str(cases["closed_ok"]): "met"}
check("the list answers the same finish status for each of the five tickets", {k: (listed.get(k) or {}).get("slaResolutionStatus") for k in want}, want)

print("== 3. the working-hours switch (Master Setup) moves the finish moment with an independent walk")
cal = json.loads(subprocess.run(["php", HERE + "ms_calendar_dump.php", str(tenant)], capture_output=True, text=True, timeout=120).stdout)
weekday_weight = {"full": 1.0, "half": 0.5}
holiday_days = set()
for h in cal["holidays"]:
    if h["day_type"] == "full":
        d0 = datetime.strptime(h["from"], "%Y-%m-%d")
        end = datetime.strptime(h["to"] or h["from"], "%Y-%m-%d")
        while d0 <= end:
            holiday_days.add(d0.strftime("%Y-%m-%d"))
            d0 += timedelta(days=1)


def weight(day):
    if day.strftime("%Y-%m-%d") in holiday_days:
        return 0.0
    return weekday_weight.get(cal["weekdays"].get(day.strftime("%A").lower(), "full"), 0.0)


def minutes(hhmm):
    h, m = hhmm.split(":")
    return int(h) * 60 + int(m)


def oracle(made_utc, hours, start="09:00", end="18:00"):
    made = made_utc.astimezone(ZONE)
    left = round(hours * 3600)
    opens, length = minutes(start) * 60, (minutes(end) - minutes(start)) * 60
    day = datetime(made.year, made.month, made.day, tzinfo=ZONE)
    for i in range(4000):
        w = weight(day)
        if w > 0:
            close = opens + int(length * min(1.0, w) // 60) * 60
            begin = max(opens, made.hour * 3600 + made.minute * 60 + made.second) if i == 0 else opens
            if begin < close:
                room = close - begin
                if left <= room:
                    return (day + timedelta(seconds=begin + left)).astimezone(UTC)
                left -= room
        day += timedelta(days=1)
    raise RuntimeError("no working time")


made_local = datetime(2026, 12, 24, 16, 0, tzinfo=ZONE).astimezone(UTC)
s, wh_ticket = make_ticket("High", made_local)
s, d = show(wh_ticket)
check("switch OFF: the finish moment is the plain clock (created + 48 h)", finish(d)[1], fmt(parse(d["createdAt"]) + timedelta(hours=48)))
payload = {"work_start": "09:00", "work_end": "18:00", "levels": {k: {"sla_hours": v} for k, v in (("urgent", 4), ("high", 8), ("medium", 24), ("low", None))}, "tickets_working_hours": True}
s, r = ms(who, "POST", "/areas/task.priority_sla/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": payload})
check("the switch is saved ON through the real Master Setup API", s in (200, 201), True)
s, d = show(wh_ticket)
check("switch ON: the finish moment is the working-hours walk (Thursday 4 PM + 48 working hours)", finish(d)[1], fmt(oracle(parse(d["createdAt"]), 48)))
s, got = policies(who)
reply_hours = float(got["High"]["responseHours"])
check("switch ON: the reply moment moved with it (the same clock, %s working hours, the High reply time of the policy)" % reply_hours, text(d.get("slaDueAt")), fmt(oracle(parse(d["createdAt"]), reply_hours)))
print("      plain clock would have said", fmt(parse(d["createdAt"]) + timedelta(hours=48)), "| working hours say", text(d.get("slaResolutionDueAt")))
payload_off = {k: v for k, v in payload.items() if k != "tickets_working_hours"}
s, r = ms(who, "POST", "/areas/task.priority_sla/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": payload_off})
s, d = show(wh_ticket)
check("switch OFF again: the plain clock again", finish(d)[1], fmt(parse(d["createdAt"]) + timedelta(hours=48)))

print("== 4. the finish hours are cleared, and another organisation is untouched")
s, r = save_policy(who, {"priority": "High", "responseHours": 6, "resolutionHours": None})
s, d = show(cases["open"])
check("cleared (null): the open High ticket answers no_target and no moment", finish(d), ("no_target", None, None))
s, got = policies(who)
check("the policy list says null again", got["High"].get("resolutionHours"), None)
s, theirs = policies(other)
check("the other organisation has no finish hours anywhere", (s, [p.get("resolutionHours") for p in theirs.values()]), (200, [None] * len(theirs)))

print("created ticket ids:", sorted(list(cases.values()) + [wh_ticket]))
print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
