"""Puts the sentinel organisations into the state the browser proof (24 Dec 2026) looks at, through the REAL routes (and the sentinel-only row helpers). NOTHING IS SENT.

    python ms_ui_prepare.py <admin of organisation C, e.g. c_admin> <admin of organisation D, e.g. d_admin>

Organisation C (the one the browser opens):
  - a list of grades G1, G2, G3 and the rule for grade G3 (4 months / 90 days) in force (so the drawer lists it, and G2 is still free for a new exception);
  - six documents in its library and a keeping time of 365 days (two of them are over);
  - support: priorities High (reply 8 h, finish 48 h), Normal (reply 24 h, no finish time) and Urgent (reply 4 h, no finish time), and four tickets:
    an open High ticket (on track to finish), a High ticket made 3 days ago (late to finish), a High ticket closed late and an open Urgent ticket (no finish time).
Organisation D (the control): a rule for everyone in Probation and notice, and NO list of grades (so the screen says where the list is written). Never prints a token."""
import json
import subprocess
import sys
from datetime import datetime, timedelta, timezone

from ms_api import call, ms, short

HERE = __file__.replace("ms_ui_prepare.py", "")
c, d = (sys.argv[1:3] + ["c_admin", "d_admin"][len(sys.argv[1:3]):])
SESSION = json.load(open("D:/dev/ms-sessions/session.json", encoding="utf-8"))
KEY = "people.probation_notice"
failures = []


def ok(name, cond, detail=""):
    print(("PASS " if cond else "FAIL ") + name + ("" if cond else "  " + short(detail, 200)))
    if not cond:
        failures.append(name)


def php(script, *args):
    out = subprocess.run(["php", HERE + script, *[str(a) for a in args]], capture_output=True, text=True, timeout=120)
    return out.returncode, (out.stdout or out.stderr).strip()


# ---- grades ----------------------------------------------------------------------------------------------------------------------------------
s, r = ms(c, "POST", "/areas/org.grades/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"grades": [{"grade": "G1", "designation": "Trainee"}, {"grade": "G2", "designation": "Executive"}, {"grade": "G3", "designation": "Manager"}]}})
ok("C: the list of grades G1, G2, G3 is saved", s in (200, 201), r)
s, r = ms(c, "POST", "/areas/%s/versions" % KEY, {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"probation_months": 6, "notice_days": 60}})
ok("C: everyone 6 months / 60 days", s in (200, 201), r)
s, r = ms(c, "POST", "/areas/%s/versions" % KEY, {"scope_type": "grade", "scope_id": "g3", "state": "set", "payload": {"probation_months": 4, "notice_days": 90}})
ok("C: the rule for grade G3 (4 months / 90 days)", s in (200, 201), r)
s, r = ms(d, "POST", "/areas/%s/versions" % KEY, {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"probation_months": 6, "notice_days": 60}})
ok("D: everyone 6 months / 60 days (no list of grades)", s in (200, 201), r)

# ---- documents ---------------------------------------------------------------------------------------------------------------------------------
KOLKATA = timezone(timedelta(hours=5, minutes=30))
today = datetime.now(KOLKATA).date()


def at(days_ago):
    day = today - timedelta(days=days_ago)
    return datetime(day.year, day.month, day.day, 12, 0, tzinfo=KOLKATA).astimezone(timezone.utc).strftime("%Y-%m-%d %H:%M:%S")


tenant, owner = SESSION[c]["tenant"], SESSION[c]["user_id"]
php("ms_document_rows.php", "clear", tenant)
made = 0
for title, days, src in (("Offer letter (old)", 400, ""), ("Policy acknowledgement (new)", 10, ""), ("Contract (due today)", 365, ""), ("Appraisal form (over yesterday)", 366, ""), ("Onboarding checklist (other feature)", 400, "onboarding"), ("Certificate (new)", 30, "")):
    rc, out = php("ms_document_rows.php", tenant, owner, title, at(days), *([src] if src else []))
    made += 1 if rc == 0 else 0
ok("C: six documents in the library", made == 6, made)
s, r = ms(c, "POST", "/areas/documents.retention/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"keep_days": 365}})
ok("C: a keeping time of 365 days", s in (200, 201), r)

# ---- support -----------------------------------------------------------------------------------------------------------------------------------
for p in (call(c, "GET", "/api/crm/sla-policies")[1].get("data") or {}).get("policies", []):
    call(c, "DELETE", "/api/crm/sla-policies/%s" % p["id"])
for body in ({"priority": "High", "responseHours": 8, "resolutionHours": 48}, {"priority": "Normal", "responseHours": 24, "resolutionHours": None}, {"priority": "Urgent", "responseHours": 4, "resolutionHours": None}):
    s, r = call(c, "POST", "/api/crm/sla-policies", body)
    ok("C: policy " + body["priority"], s in (200, 201), r)
now = datetime.now(timezone.utc).replace(microsecond=0)


def ticket(title, priority, ago_days=0, close=False):
    s, r = call(c, "POST", "/api/crm/tickets", {"title": title, "priority": priority, "assignedTo": owner})
    tid = int(((r.get("data") if isinstance(r, dict) else None) or {}).get("id", 0))
    if tid and ago_days:
        php("ms_ticket_set_created.php", tid, (now - timedelta(days=ago_days)).strftime("%Y-%m-%d %H:%M:%S"))
    if tid and close:
        call(c, "PUT", "/api/crm/tickets/%s/status" % tid, {"status": "Closed"})
    return tid


ids = {
    "open": ticket("Printer not working (on track)", "High"),
    "late": ticket("VPN keeps dropping (late)", "High", 3),
    "closed_late": ticket("Laptop replacement (closed late)", "High", 3, True),
    "none": ticket("Add me to the mailing list (no finish time)", "Urgent"),
}
ok("C: four tickets", all(ids.values()), ids)
json.dump({"tickets": ids, "organisation": tenant}, open(HERE + "ms_ui_prepare.json", "w"))
print("FAILED: " + ", ".join(failures) if failures else "READY")
sys.exit(1 if failures else 0)
