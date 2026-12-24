"""The GRADE level of Probation and notice (the owner's answer of 24 Dec 2026: "Fakt probation ane notice", "Grade rule jite"), through the REAL routes of my back end against the dev database.
NOTHING IS SENT.

    python ms_grade_scope_check.py <admin of organisation C, e.g. c_admin> <admin of ANOTHER organisation, e.g. d_admin>

Needs organisation C to have the "Employee category" field (php ms_sentinel_seed_category.php: Priya and Meera are Contract, Ravi is Permanent). A grade is given to a person the way the system keeps it
today, as the `level` text of their `org_designation` row (ms_designation_row.php: Priya "G3", Meera "g1", Ravi " G3 ", the HR user "G9" which is on no step; Karan has no row).

The story, hand-worked (an organisation of a few people, so each answer is one of a handful of numbers):
   rules saved: everyone 6 months / 60 days; Contract 3 months / 45 days; then grade G3 4 months / 90 days; then one person (Ravi) 2 months / 15 days.
   Priya  (Contract, G3)  -> the grade beats the category : 4 months, 90 days, source "grade"
   Ravi   (Permanent, G3) -> the grade beats everyone     : 4 months, 90 days, source "grade"; then his own exception beats the grade: 2 months, 15 days, "employee"
   Meera  (Contract, g1)  -> no rule for G1, so the category : 3 months, 45 days, "category"
   Karan  (nothing)       -> everyone                        : 6 months, 60 days, "organisation"
   HR user (level G9, on no step of the list) -> no grade    : the organisation's, or the category's if they have one
The readers asked: GET /api/offboarding/notice-default, POST /api/onboarding/journeys (probation end), and the Master Setup resolve and impact routes. Never prints a token."""
import json
import subprocess
import sys
from datetime import date

from ms_api import call, ms, short

HERE = __file__.replace("ms_grade_scope_check.py", "")
KEY = "people.probation_notice"
who, other = (sys.argv[1:3] + ["c_admin", "d_admin"][len(sys.argv[1:3]):])
MANIFEST = json.load(open(HERE + "ms_sentinel_manifest.json", encoding="utf-8"))
USERS = MANIFEST["orgs"]["C"]["users"]
TENANT = MANIFEST["orgs"]["C"]["tenant"]
failures = []
today = date.today().isoformat()


def check(name, got, want):
    ok = got == want
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(want)))
    if not ok:
        failures.append(name)


def php(script, *args):
    out = subprocess.run(["php", HERE + script, *[str(a) for a in args]], capture_output=True, text=True, timeout=120)
    return out.returncode, (out.stdout or out.stderr).strip()


def area(key=KEY, key_who=None):
    s, r = ms(key_who or who, "GET", "/areas/" + key)
    return s, (r.get("data") if isinstance(r, dict) else None) or {}


def save(scope_type, scope_id, payload, key=KEY, state="set", key_who=None):
    return ms(key_who or who, "POST", "/areas/" + key + "/versions", {"scope_type": scope_type, "scope_id": scope_id, "state": state, "payload": payload})


def notice(user, day=today, key_who=None):
    s, r = call(key_who or who, "GET", "/api/offboarding/notice-default?user_id=%s&notice_date=%s" % (user, day))
    d = (r.get("data") if isinstance(r, dict) else None) or {}
    return s, d.get("notice_days"), d.get("source")


made = []


def probation_end(user, joining):
    s, r = call(who, "POST", "/api/onboarding/journeys", {"employee_id": user, "joining_date": joining, "seed_stages": False})
    d = (r.get("data") if isinstance(r, dict) else None) or {}
    if d.get("id"):
        made.append(d["id"])
    return s, str(d.get("probation_end") or "")[:10] or None


print("today on this machine:", today)
for t in (TENANT,):
    php("ms_designation_row.php", "clear", t)
for who_key, level in (("priya", "G3"), ("meera", "g1"), ("ravi", " G3 "), ("hr", "G9")):
    rc, out = php("ms_designation_row.php", TENANT, USERS[who_key], level)
    if rc != 0:
        print("   helper refused:", out[:200])
        failures.append("designation row of " + who_key)

print("== 0. no list of grades yet: the level is offered by this area and by no other, and there is nothing to pick")
s, d = area()
check("the area gives the levels organisation, department, grade, category, employee", (s, d.get("scopes")), (200, ["organisation", "department", "grade", "category", "employee"]))
check("no grade list: grade_list is false and no grade is offered", (d["pickers"].get("grade_list"), d["pickers"].get("grades")), (False, []))
for other_key in ("people.leave_policy", "leave.policy", "task.priority_sla", "org.grades"):
    s2, d2 = area(other_key)
    if s2 == 200:
        check(other_key + " does not give the grade level and sends no grade pickers", ("grade" in d2.get("scopes", []), "grades" in d2.get("pickers", {})), (False, False))
s, r = save("organisation", "", {"probation_months": 6, "notice_days": 60})
check("everyone: 6 months / 60 days saved", s in (200, 201), True)
s, r = save("grade", "g3", {"probation_months": 4, "notice_days": 90})
check("a rule for a grade is refused while there is no list (not found, nothing written)", s, 404)

print("== 1. the list of grades is saved through the real route; the screen's picker lists it in order")
s, r = ms(who, "POST", "/areas/org.grades/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"grades": [{"grade": "G1", "designation": "Trainee"}, {"grade": "G2", "designation": "Executive"}, {"grade": "G3", "designation": "Manager"}]}})
check("the list G1, G2, G3 is saved", s in (200, 201), True)
s, d = area()
grades = d["pickers"].get("grades") or []
check("the picker has the three grades in the list's order, each with a code and its words", ([g["label"] for g in grades], all(g["code"] for g in grades), d["pickers"].get("grade_list")), (["G1", "G2", "G3"], True, True))
code = {g["label"]: g["code"] for g in grades}
categories = {c["label"]: c["value"] for c in d["pickers"].get("categories") or []}
check("organisation C has its Contract category", "Contract" in categories, True)
s, r = save("category", categories["Contract"], {"probation_months": 3, "notice_days": 45})
check("Contract: 3 months / 45 days saved", s in (200, 201), True)

print("== 2. before any rule for a grade: the answers are what they were; the impact of a rule for G3 is already known")
check("Priya (Contract): 45 days, category", notice(USERS["priya"]), (200, 45, "category"))
check("Ravi (Permanent): 60 days, organisation", notice(USERS["ravi"]), (200, 60, "organisation"))
s, r = ms(who, "GET", "/areas/%s/impact?scope_type=grade&scope_id=%s" % (KEY, code["G3"]))
data = (r.get("data") if isinstance(r, dict) else None) or {}
check("a rule for G3 would reach 2 people (Priya and Ravi) even before it exists, in words 'grade G3'", (s, data.get("people"), data.get("applies_to")), (200, 2, "grade G3"))

print("== 3. a rule for grade G3: 4 months / 90 days")
s, r = save("grade", code["G3"], {"probation_months": 4, "notice_days": 90})
check("the rule for grade G3 is saved", s in (200, 201), True)
check("Priya (Contract AND G3): the grade beats the category: 90 days, grade", notice(USERS["priya"]), (200, 90, "grade"))
check("Ravi (Permanent, ' G3 ' typed with spaces): 90 days, grade", notice(USERS["ravi"]), (200, 90, "grade"))
check("Meera (Contract, 'g1' typed in small letters, no rule for G1): the category, 45 days", notice(USERS["meera"]), (200, 45, "category"))
check("Karan (no row at all): the organisation, 60 days", notice(USERS["karan"]), (200, 60, "organisation"))
check("the HR user (level G9, on no step of the list): no grade, the organisation, 60 days", notice(USERS["hr"]), (200, 60, "organisation"))
s, r = ms(who, "GET", "/areas/%s/resolve?user_id=%s" % (KEY, USERS["priya"]))
data = (r.get("data") if isinstance(r, dict) else None) or {}
order = ["employee", "department", "grade", "category", "organisation"]
types = [lv["scope_type"] for lv in data.get("considered", [])]
check("resolve says Priya follows the grade rule: source 'grade', in words 'grade G3'", (data.get("source"), data.get("applies_to")), ("grade", "grade G3"))
check("the levels it asked are in the order person, department, grade, category, everyone", types, [t for t in order if t in types])
check("the walk stopped at the grade, which supplied the rule, so nothing wider was asked", (types[-1] if types else None), "grade")

print("== 4. the second reader: the probation end of a new joiner (joining 15 Jan 2027)")
check("Priya: 4 months -> ends 14 May 2027", probation_end(USERS["priya"], "2027-01-15"), (201, "2027-05-14"))
check("Meera: 3 months (category) -> ends 14 Apr 2027", probation_end(USERS["meera"], "2027-01-15"), (201, "2027-04-14"))
check("Karan: 6 months (everyone) -> ends 14 Jul 2027", probation_end(USERS["karan"], "2027-01-15"), (201, "2027-07-14"))

print("== 5. a person's own exception beats the grade")
s, r = save("employee", str(USERS["ravi"]), {"probation_months": 2, "notice_days": 15})
check("Ravi's own rule: 2 months / 15 days saved", s in (200, 201), True)
check("Ravi: 15 days, employee", notice(USERS["ravi"]), (200, 15, "employee"))
check("Priya is still the grade's: 90 days", notice(USERS["priya"]), (200, 90, "grade"))

print("== 6. what is refused")
s, r = save("grade", "g7", {"probation_months": 1, "notice_days": 1})
check("a rule for a grade that is not on the list is not found", s, 404)
s, r = save("grade", "bad code!", {"probation_months": 1, "notice_days": 1})
check("a grade written in a way that cannot be a code is refused", s in (404, 422), True)
for other_key in ("leave.policy", "task.priority_sla"):
    s2, d2 = area(other_key)
    if s2 == 200:
        s3, r3 = save("grade", code["G3"], {}, key=other_key)
        check(other_key + " refuses a grade level", s3 in (404, 422), True)
s, r = save("grade", code["G3"], {"probation_months": 4, "notice_days": 90}, key_who=other)
check("another organisation (no list) cannot give a rule to this grade", s, 404)
check("the other organisation's own answers are untouched (30 days, the product's)", notice(MANIFEST["orgs"]["D"]["users"]["priya"], key_who=other), (200, 30, "default"))

print("== 7. the way back: the list of grades is emptied, a rule for a grade reaches nobody")
s, r = ms(who, "POST", "/areas/org.grades/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"grades": []}})
check("an empty list is saved (the way back)", s in (200, 201), True)
check("Priya is the category's again: 45 days", notice(USERS["priya"]), (200, 45, "category"))
check("Ravi keeps his own exception: 15 days", notice(USERS["ravi"]), (200, 15, "employee"))

for jid in made:
    call(who, "DELETE", "/api/onboarding/journeys/%s" % jid)
print("deleted %d journeys again" % len(made))
print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
