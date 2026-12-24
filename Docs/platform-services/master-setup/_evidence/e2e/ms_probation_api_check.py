"""Probation and notice: what the two READERS do for real people of sentinel organisation C (22 Dec 2026). Run after the rules were saved through the screen:
   organisation: 6 months probation, 60 days notice; employee category Contract: 3 months, 15 days (Priya and Meera are Contract, Ravi is Permanent).

    python -I ms_probation_api_check.py

1. GET /api/offboarding/notice-default for Priya (category rule), Ravi (organisation rule), a notice date before the rules began, a person of ANOTHER organisation (404) and bad input.
2. POST /api/onboarding/journeys: a journey for Priya (3 months), for Ravi (6), for nobody (candidate only: the organisation's 6), and one with a typed end (the typed day wins).
Journeys it makes are deleted again through the same API. Never prints a token."""
import json
import sys

from ms_api import call, short

MANIFEST = json.load(open(__file__.replace("ms_probation_api_check.py", "ms_sentinel_manifest.json"), encoding="utf-8"))
C = MANIFEST["orgs"]["C"]["users"]
A_PRIYA = MANIFEST["orgs"]["A"]["users"]["priya"]
failures = []


def check(name, got, want):
    ok = got == want
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(want)))
    if not ok:
        failures.append(name)


def notice(who, user, day):
    status, body = call(who, "GET", "/api/offboarding/notice-default?user_id=%s&notice_date=%s" % (user, day))
    data = body.get("data") if isinstance(body, dict) else None
    return status, (data or {})


s, d = notice("c_admin", C["priya"], "2026-12-22")
check("Priya (Contract): 15 days, from the category", (s, d.get("notice_days"), d.get("source"), d.get("last_working_day")), (200, 15, "category", "2027-01-06"))
s, d = notice("c_admin", C["ravi"], "2026-12-22")
check("Ravi (Permanent): 60 days, from the organisation", (s, d.get("notice_days"), d.get("source"), d.get("last_working_day")), (200, 60, "organisation", "2027-02-20"))
s, d = notice("c_admin", C["ravi"], "2026-12-21")
check("a notice date before the rules began: the product's 30 days", (s, d.get("notice_days"), d.get("source"), d.get("last_working_day")), (200, 30, "default", "2027-01-20"))
s, _ = notice("c_admin", A_PRIYA, "2026-12-22")
check("a person of another organisation is not found", s, 404)
s, _ = call("c_admin", "GET", "/api/offboarding/notice-default?user_id=abc&notice_date=2026-12-22")
check("a bad person id is refused", s, 422)
s, _ = call("c_admin", "GET", "/api/offboarding/notice-default?user_id=%s&notice_date=2026-02-31" % C["ravi"])
check("a day that does not exist is refused", s, 422)
s, _ = call("c_priya", "GET", "/api/offboarding/notice-default?user_id=%s&notice_date=2026-12-22" % C["ravi"])
check("an ordinary employee may not ask", s, 403)

made = []


def journey(label, body, want_start, want_end):
    s, r = call("c_admin", "POST", "/api/onboarding/journeys", dict(body, seed_stages=False))
    data = (r.get("data") if isinstance(r, dict) else None) or {}
    if data.get("id"):
        made.append(data["id"])
    check(label, (s, str(data.get("probation_start") or "")[:10] or None, str(data.get("probation_end") or "")[:10] or None), (201, want_start, want_end))


journey("journey for Priya (Contract, 3 months): 15 Jan -> 14 Apr", {"employee_id": C["priya"], "joining_date": "2027-01-15"}, "2027-01-15", "2027-04-14")
journey("journey for Ravi (organisation, 6 months): 31 Jan -> 30 Jul", {"employee_id": C["ravi"], "joining_date": "2027-01-31"}, "2027-01-31", "2027-07-30")
journey("journey for a candidate only (organisation, 6 months): 31 Aug 2027 -> 29 Feb 2028", {"candidate_name": "Sentinel Candidate", "joining_date": "2027-08-31"}, "2027-08-31", "2028-02-29")
journey("a typed end wins over the rule", {"employee_id": C["priya"], "joining_date": "2027-01-15", "probation_start": "2027-01-15", "probation_end": "2027-12-31"}, "2027-01-15", "2027-12-31")
journey("no joining date: nothing is filled in", {"candidate_name": "Sentinel Candidate Two"}, None, None)

for jid in made:
    call("c_admin", "DELETE", "/api/onboarding/journeys/%s" % jid)
print("deleted %d journeys again" % len(made))
print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
