"""The leave year of the two attendance dashboards (B15a, the owner's answer of 24 Dec 2026: "Ha, darek organisation nu potanu year"), through the REAL routes of my back end against the dev database.
NOTHING IS SENT.

    python ms_leave_year_check.py <organisation that will start its leave year in January, e.g. b_admin> <control organisation, e.g. d_admin>

The two dashboards (GET /api/attendance/kpi and the older GET /api/KPI-HRITDashboard) report "leave utilization": the leave days taken in the leave year that CONTAINS TODAY, over 30 days a person.
Two approved leaves are put into each organisation by ms_leave_rows.php (a sentinel organisation only): 3 days on 2-4 Feb 2026 and 2 days on 10-11 Nov 2026. Today is read from the machine, so the
year each start month means is worked out here, apart from the server:

    April start (the default, also the control organisation): the year of today runs April to March -> from 1 Apr of this year when today is April or later, else of last year;
    so with today in December 2026 it is 1 Apr 2026 to 31 Mar 2027: the November leave counts, the February one does not.
    January start: 1 Jan 2026 to 31 Dec 2026: both count (5 days).  March start: 1 Mar 2026 to 28 Feb 2027: November counts, February does not (2 days).
    December start: 1 Dec 2026 to 30 Nov 2027: neither counts (0 days).

The number the dashboards print is round(days / (people * 30) * 100, 1) + '%', where `people` is the `active_employees` the same answer carries. Never prints a token."""
import json
import subprocess
import sys
from datetime import date, timedelta
from decimal import ROUND_HALF_UP, Decimal

from ms_api import call, ms, short

HERE = __file__.replace("ms_leave_year_check.py", "")
jan, control = (sys.argv[1:3] + ["b_admin", "d_admin"][len(sys.argv[1:3]):])
SESSION = json.load(open("D:/dev/ms-sessions/session.json", encoding="utf-8"))
failures = []
today = date.today()


def check(name, got, want):
    ok = got == want
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(want)))
    if not ok:
        failures.append(name)


def rules(**over):
    base = {"paid": True, "arrives": "yearly", "amount": 21, "joiner_proration": "none", "eligibility_after_months": 0, "unused": "expire", "carry_cap": 0, "max_balance": None,
            "carry_expiry_months": None, "runs_out": "block", "negative_limit": 0, "min_days": None, "max_days": None, "notice_days": 0, "half_day": True, "backdate_days": 0}
    base.update(over)
    return base


def pct(days, people):
    value = (Decimal(days) / Decimal(people * 30) * 100).quantize(Decimal("0.1"), rounding=ROUND_HALF_UP) if people else Decimal(0)
    text = format(value, "f")
    return (text[:-2] if text.endswith(".0") else text) + "%"


def year_start(start_month):
    """First day of the leave year that contains today, for a given start month (the year the answer should cover)."""
    y = today.year if today.month >= start_month else today.year - 1
    return date(y, start_month, 1)


def days_inside(start_month, leaves):
    """Leave days of `leaves` that fall wholly inside the twelve months that begin on the first of `start_month` and contain today."""
    first = year_start(start_month)
    end = date(first.year + 1, first.month, 1) - timedelta(days=1)
    total = 0
    for a, b in leaves:
        if a >= first and b <= end:
            total += (b - a).days + 1
    return total


LEAVES = [(date(2026, 2, 2), date(2026, 2, 4)), (date(2026, 11, 10), date(2026, 11, 11))]


def kpi(who):
    s, r = call(who, "GET", "/api/attendance/kpi")
    return s, r


def legacy_kpi(who):
    s, r = call(who, "GET", "/api/KPI-HRITDashboard")
    return s, r


def leave_types(who):
    s, r = ms(who, "GET", "/areas/leave.policy")
    return {t["name"]: t["id"] for t in r["data"]["pickers"]["leave_types"]}


def put_leaves(who):
    tenant, user = SESSION[who]["tenant"], SESSION[who]["user_id"]
    type_id = leave_types(who)["Casual Leave"]
    for a, b in LEAVES:
        out = subprocess.run(["php", HERE + "ms_leave_rows.php", str(tenant), str(user), str(type_id), a.isoformat(), b.isoformat()], capture_output=True, text=True, timeout=120)
        if out.returncode != 0:
            print("   helper refused:", (out.stderr or out.stdout).strip()[:200])
            failures.append("leave rows of " + who)
    return type_id


def save_policy(who, type_id, month):
    payload = {"cycle_start_month": month, "leave_types": {str(type_id): rules()}}
    return ms(who, "POST", "/areas/leave.policy/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": payload})


for who in (jan, control):   # a second run starts from the same two leaves
    subprocess.run(["php", HERE + "ms_leave_rows.php", "clear", str(SESSION[who]["tenant"])], capture_output=True, text=True, timeout=120)
print("today on this machine:", today.isoformat())
print("== 0. both organisations: the same two leaves, nobody has said anything about a leave year yet")
call(jan, "GET", "/api/leave/roles")
cas_jan = put_leaves(jan)
put_leaves(control)
for who in (jan, control):
    s, r = kpi(who)
    people = r.get("active_employees") if isinstance(r, dict) else None
    check(who + ": /api/attendance/kpi answers", (s, isinstance(people, int) and people > 0), (200, True))
    check(who + ": the default April year counts " + str(days_inside(4, LEAVES)) + " day(s) of the 5", r.get("leave_utilization"), pct(days_inside(4, LEAVES), people))
    s2, r2 = legacy_kpi(who)
    check(who + ": the older /api/KPI-HRITDashboard says the same", (s2, r2.get("leave_utilization") if isinstance(r2, dict) else r2), (200, pct(days_inside(4, LEAVES), people)))

print("== 1. the organisation saves a January leave year and turns its leave engine on (through the real Master Setup routes)")
s, r = save_policy(jan, cas_jan, 1)
check("a January policy is saved", s in (200, 201), True)
s, p = ms(jan, "GET", "/areas/leave.policy/live-preview")
check("the live preview is ready", (s, bool(p["data"]["ready"]) if s == 200 else p), (200, True))
s, r = ms(jan, "POST", "/areas/leave.policy/turn-on", {"opening": "legacy"})
check("the engine is turned on", (s, bool(r["data"]["live"]["live"]) if s == 200 else r), (200, True))
s, r = kpi(jan)
people = r["active_employees"]
check("January start: both leaves count (" + str(days_inside(1, LEAVES)) + " days)", r.get("leave_utilization"), pct(days_inside(1, LEAVES), people))
s2, r2 = legacy_kpi(jan)
check("the older dashboard agrees", r2.get("leave_utilization"), pct(days_inside(1, LEAVES), people))
s, rc = kpi(control)
check("the control organisation is unchanged (April year, " + str(days_inside(4, LEAVES)) + " days)", rc.get("leave_utilization"), pct(days_inside(4, LEAVES), rc["active_employees"]))

print("== 2. the same organisation says March, then December")
for month in (3, 12):
    s, r = save_policy(jan, cas_jan, month)
    if s not in (200, 201):
        print("   (the policy with start month", month, "was not accepted:", short(r, 250), ")")
        failures.append("save month %d" % month)
        continue
    s, r = kpi(jan)
    check("start month %d: %d day(s) count" % (month, days_inside(month, LEAVES)), r.get("leave_utilization"), pct(days_inside(month, LEAVES), r["active_employees"]))
    s2, r2 = legacy_kpi(jan)
    check("start month %d: the older dashboard agrees" % month, r2.get("leave_utilization"), pct(days_inside(month, LEAVES), r["active_employees"]))

print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
