"""Designations and grades (part A) through the REAL routes (23 Dec 2026). NOTHING IS SENT.

    python ms_grades_check.py <admin of the organisation, e.g. c_admin> <admin of ANOTHER organisation, e.g. d_admin> <an Employee of the first, e.g. c_priya>

 1. nothing saved: Mobility's filters answer is what it always was (six keys, the grades typed on jobs, NO grade_ladder);
 2. refusals next to their row, nothing saved (an empty grade, 21 characters, a `<`, the same grade twice, 31 steps, an invented code);
 3. the preview gives each new grade its code (a Gujarati-only grade gets `grade`, not a refusal);
 4. the ladder is saved through the real API: filters now lists the saved grades IN ORDER and carries each grade's designation (`grade_ladder`); NOTHING is refused: a job with a typed grade that is not on the ladder still saves;
 5. a new order is read at once (codes stay); another organisation is unaffected; an empty list is the way back (typed grades again, no ladder); an Employee may not save.
Sentinel organisations only. Never prints a token."""
import sys

from ms_api import _session, call, ms, short

sys.stdout.reconfigure(encoding="utf-8")   # the console of this machine cannot print Gujarati otherwise

who, other, employee = (sys.argv[1:4] + ["c_admin", "d_admin", "c_priya"][len(sys.argv[1:4]):]) if len(sys.argv) > 1 else ("c_admin", "d_admin", "c_priya")
SESSION = _session()
failures = []
SIX = ["departments", "employees", "jobroles", "locations", "grades", "job_types"]


def check(name, got, want):
    ok = got == want
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(want)))
    if not ok:
        failures.append(name)


def data_of(r):
    return (r.get("data") if isinstance(r, dict) else None) or {}


def filters(key):
    s, r = call(key, "GET", "/api/mobility/filters")
    return s, data_of(r)


def grades_of(f):
    return [(g.get("value"), g.get("label")) for g in (f.get("grades") or [])]


def save(key, grades):
    return ms(key, "POST", "/areas/org.grades/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"grades": grades}})


def job(key, grade, title="MS grade proof job (delete me)"):
    return call(key, "POST", "/api/mobility/jobs", {"title": title, "grade": grade})


LADDER = [{"grade": "G1", "designation": "Trainee"}, {"grade": "G2", "designation": "Executive"}, {"grade": "G3", "designation": "Manager"}, {"grade": "ગ્રેડ 4", "designation": "Senior Manager"}, {"grade": "વરિષ્ઠ", "designation": None}]

print("== 1. nothing saved: Mobility as it always was")
s, f = filters(who)
check("filters: 200 and the six keys, no ladder key", (s, [k for k in f.keys() if k in SIX or k == "grade_ladder"]), (200, SIX))
s, j = job(who, "G9")
check("a job with a typed grade is accepted", s in (200, 201), True)
s, f = filters(who)
check("the typed grade is what the drop-down offers (no list)", ("G9", "G9") in grades_of(f) and "grade_ladder" not in f, True)

print("== 2. refusals (nothing saved)")
for name, grades, box in (
    ("an empty grade box", [{"grade": "G1", "designation": "Trainee"}, {"grade": "", "designation": "x"}], "grades.1.grade"),
    ("a grade of 21 characters", [{"grade": "G" * 21, "designation": None}], "grades.0.grade"),
    ("a grade with <", [{"grade": "<b>G1</b>", "designation": None}], "grades.0.grade"),
    ("the same grade twice (capitals do not count)", [{"grade": "G1", "designation": None}, {"grade": "g1", "designation": None}], None),
    ("31 steps", [{"grade": "G%d" % n, "designation": None} for n in range(31)], None),
    ("an invented code", [{"code": "made_up", "grade": "G1", "designation": None}], None),
):
    s, r = save(who, grades)
    errors = (r.get("errors") if isinstance(r, dict) else None) or {}
    check("refused: " + name, (s, bool(errors) and (box is None or box in errors)), (422, True))
    print("     ", short(errors, 220))

print("== 3. the preview gives each new grade its code")
s, r = ms(who, "POST", "/areas/org.grades/preview", {"payload": {"grades": LADDER}})
steps = (((r.get("data") or {}).get("person") or {}).get("steps") if isinstance(r, dict) else None) or []
check("preview: codes made by the server (the digit 4 of a Gujarati grade gives `grade_4`; a Gujarati grade with no letter or digit of ours gives `grade`)", (s, [(x.get("code"), x.get("grade"), x.get("designation")) for x in steps]),
      (200, [("g1", "G1", "Trainee"), ("g2", "G2", "Executive"), ("g3", "G3", "Manager"), ("grade_4", "ગ્રેડ 4", "Senior Manager"), ("grade", "વરિષ્ઠ", None)]))

print("== 4. save the ladder through the real API")
s, r = save(who, LADDER)
check("save accepted", s in (200, 201), True)
s, f = filters(who)
check("filters: the saved grades in the saved order", (s, [v for v, _ in grades_of(f)]), (200, ["G1", "G2", "G3", "ગ્રેડ 4", "વરિષ્ઠ"]))
check("filters: the designation of each grade", [(x.get("grade"), x.get("designation")) for x in (f.get("grade_ladder") or [])], [("G1", "Trainee"), ("G2", "Executive"), ("G3", "Manager"), ("ગ્રેડ 4", "Senior Manager"), ("વરિષ્ઠ", None)])
check("filters: the other five keys are still there", [k for k in SIX if k in f], SIX)
s, j = job(who, "G9")
check("NOTHING is refused: a job with a grade that is not on the ladder still saves", s in (200, 201), True)
s, j = job(who, "G2")
check("and one with a grade of the ladder", s in (200, 201), True)

print("== 5. a new order, another organisation, the way back, rights")
s, r = ms(who, "GET", "/areas/org.grades")
levels = (data_of(r).get("levels") or [])
org = next((lv for lv in levels if lv.get("scope_type") == "organisation"), None)
saved = (((org or {}).get("in_force") or {}).get("payload") or {}).get("grades") or []
codes = {x.get("grade"): x.get("code") for x in saved}
check("the server kept a code for every step", all(codes.values()) and len(codes) == 5, True)
reordered = [{"code": codes["G3"], "grade": "G3", "designation": "Manager"}, {"code": codes["G1"], "grade": "G1", "designation": "Trainee"}, {"code": codes["G2"], "grade": "G2", "designation": "Executive"}]
s, r = save(who, reordered)
check("a new order is accepted (codes sent back)", s in (200, 201), True)
s, f = filters(who)
check("filters follow the new order at once", [v for v, _ in grades_of(f)], ["G3", "G1", "G2"])
s, fo = filters(other)
check("another organisation is untouched (no ladder key)", (s, "grade_ladder" in fo), (200, False))
s, r = save(who, [])
check("an empty list is accepted: the way back", s in (200, 201), True)
s, f = filters(who)
check("typed grades again, no ladder", ("G9", "G9") in grades_of(f) and "grade_ladder" not in f, True)
s, r = ms(employee, "POST", "/areas/org.grades/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"grades": LADDER}})
check("an Employee may not save", s in (401, 403), True)

print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
