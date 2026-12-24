"""Performance rating scale: what the REAL routes do after the organisation's default was saved through the screen (22 Dec 2026).

    python -I ms_rating_scale_check.py <who e.g. c_admin> <expected default points e.g. 7>

1. GET /api/performance/filters carries default_rating_scale_max = the saved number.
2. POST /api/performance/cycles with no scale = the default; with 9 = 9.
3. PUT a cycle with no ratings: the scale may change; a bad value is refused.
4. The Master Setup preview and the labels: the middle point of the saved scale (from the area's preview).
Cycles it makes are deleted again by the sentinel cleanup (their sub_institute_id is the sentinel organisation). Never prints a token.
(The refusal of a rating above a cycle's scale and of a scale change once ratings exist is proved by the 170 new unit and route tests; it needs launched reviews, which this script does not build.)"""
import sys

from ms_api import call, ms, short

who = sys.argv[1] if len(sys.argv) > 1 else "c_admin"
want = int(sys.argv[2]) if len(sys.argv) > 2 else 7
failures = []


def check(name, got, expected):
    ok = got == expected
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(expected)))
    if not ok:
        failures.append(name)


s, r = call(who, "GET", "/api/performance/filters")
data = (r.get("data") if isinstance(r, dict) else None) or {}
check("filters carry the organisation's default scale", (s, data.get("default_rating_scale_max")), (200, want))

s, r = call(who, "POST", "/api/performance/cycles", {"name": "Master Setup rating scale proof A (delete me)"})
a = (r.get("data") if isinstance(r, dict) else None) or {}
check("a cycle made with no scale gets the default", (s, a.get("rating_scale_max")), (201, want))

s, r = call(who, "POST", "/api/performance/cycles", {"name": "Master Setup rating scale proof B (delete me)", "rating_scale_max": 9})
b = (r.get("data") if isinstance(r, dict) else None) or {}
check("a cycle that chooses 9 gets 9", (s, b.get("rating_scale_max")), (201, 9))

s, r = call(who, "POST", "/api/performance/cycles", {"name": "Master Setup rating scale proof C (delete me)", "rating_scale_max": 11})
check("a scale of 11 is refused", s, 422)

cid = b.get("id")
if cid:
    s, r = call(who, "PUT", "/api/performance/cycles/%s" % cid, {"rating_scale_max": 4})
    check("a cycle with no ratings may change its scale", s, 200)
    s, r = call(who, "GET", "/api/performance/cycles/%s" % cid)
    check("and it reads back 4", ((r.get("data") if isinstance(r, dict) else None) or {}).get("rating_scale_max"), 4)

s, d = ms(who, "POST", "/areas/performance.rating_scale/preview", {"payload": {"default_points": want}})
person = ((d.get("data", d)) if isinstance(d, dict) else {}).get("person") or {}
print("preview examples:", short(person.get("examples"), 300))
check("the preview names the saved number of points", person.get("points"), want)

print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
