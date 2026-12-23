"""Outreach limits through the REAL Master Setup API (23 Dec 2026). NOTHING IS SENT: no mailer is called, only the area's own routes.

    python ms_outreach_api_check.py <who, e.g. c_admin> <ANOTHER organisation's admin, e.g. d_admin> <an Employee of the first, e.g. c_priya>

1. the area is listed and offers the server's example "Recommended" (2 a week, 21:00 to 08:00);
2. refusals, each next to its own box, nothing saved: 0 messages a day, 51 per contact, a start time without an end, the same time twice, text for a number;
3. the preview of the example: five worked times on the next weekday, asked of the SAME function the mailers use (07:30 and 21:00 and 23:30 held, 10:00 and 20:59 allowed);
4. save the example for the organisation of <who> and read it back; the other organisation has nothing saved; an Employee may neither read nor save.
Then run, for the reader on the real MariaDB:  php ms_outreach_check.php sentinel <the organisation id of <who>>
Never prints a token."""
import sys

from ms_api import ms, short

who, other, employee = (sys.argv[1:4] + ["c_admin", "d_admin", "c_priya"][len(sys.argv[1:4]):]) if len(sys.argv) > 1 else ("c_admin", "d_admin", "c_priya")
KEY = "/areas/crm.outreach_limits"
failures = []


def check(name, got, expected):
    ok = got == expected
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(expected)))
    if not ok:
        failures.append(name)


def detail(who_key):
    s, d = ms(who_key, "GET", KEY)
    data = d.get("data", d) if isinstance(d, dict) else {}
    return s, data


def in_force(data):
    org = next((lv for lv in data.get("levels", []) if lv.get("scope_type") == "organisation"), None)
    return ((org or {}).get("in_force") or {}).get("payload")


s, data = detail(who)
check("the area opens", s, 200)
presets = data.get("presets") or []
check("the server offers the example 'Recommended'", [(p.get("key"), p.get("label")) for p in presets], [("recommended", "Recommended")])
example = (presets[0].get("rules") if presets else None) or {}
print("     the example:", short(example, 200))
check("the example is 2 a week and 21:00 to 08:00", (example.get("weekly_per_contact"), example.get("quiet_from"), example.get("quiet_to")), (2, "21:00", "08:00"))
check("nothing is saved for the organisation before", in_force(data), None)

print("== refusals (nothing saved)")
for name, payload, box in (
    ("0 messages a day", {"daily_cap": 0}, "daily_cap"),
    ("51 messages per contact", {"weekly_per_contact": 51}, "weekly_per_contact"),
    ("a start time with no end", {"quiet_from": "21:00"}, None),
    ("the same time twice", {"quiet_from": "21:00", "quiet_to": "21:00"}, None),
    ("text for a number", {"daily_cap": "many"}, "daily_cap"),
):
    s, r = ms(who, "POST", "/areas/crm.outreach_limits/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": payload})
    errors = (r.get("errors") if isinstance(r, dict) else None) or {}
    check("refused: " + name, (s, bool(errors) and (box is None or box in errors)), (422, True))
    print("     ", short(errors, 220))

print("== the preview of the example")
s, r = ms(who, "POST", "/areas/crm.outreach_limits/preview", {"payload": example, "as_of": "2026-12-23"})
person = ((r.get("data") or {}).get("person") if isinstance(r, dict) else None) or {}
check("preview: the quiet window and the numbers", (s, person.get("quiet"), person.get("weekly_per_contact"), person.get("daily_cap") is not None), (200, {"from": "21:00", "to": "08:00"}, 2, True))
check("preview: five worked times, held at 07:30, 21:00 and 23:30", [(e.get("at", "")[-5:], e.get("allowed"), e.get("code")) for e in person.get("examples", [])],
      [("07:30", False, "quiet_hours"), ("10:00", True, None), ("20:59", True, None), ("21:00", False, "quiet_hours"), ("23:30", False, "quiet_hours")])
sentences = ((r.get("data") or {}).get("sentences") if isinstance(r, dict) else None) or []
print("     sentences:", short([x.get("sentence") for x in sentences], 400))

print("== save the example for the organisation")
s, r = ms(who, "POST", "/areas/crm.outreach_limits/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": example})
check("save accepted", s in (200, 201), True)
s, data = detail(who)
saved = in_force(data) or {}
check("read back: 2 a week, 21:00 to 08:00, daily number unchanged (empty)", (saved.get("weekly_per_contact"), saved.get("quiet_from"), saved.get("quiet_to"), saved.get("daily_cap")), (2, "21:00", "08:00", None))

print("== another organisation, and a person without the right")
s, data = detail(other)
check("another organisation has nothing saved", (s, in_force(data)), (200, None))
s, r = ms(employee, "GET", KEY)
check("an Employee may not open the area", s in (401, 403), True)
s, r = ms(employee, "POST", "/areas/crm.outreach_limits/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"weekly_per_contact": 1}})
check("an Employee may not save", s in (401, 403), True)

print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
