"""Keeping time of documents (B10, the owner's answer of 24 Dec 2026: only a note on the screen, nothing deleted, nobody told), through the REAL routes of my back end against the dev database.
NOTHING IS SENT, NOTHING IS DELETED.

    python ms_document_retention_check.py <admin of a sentinel organisation, e.g. c_admin> <admin of ANOTHER one, e.g. d_admin> <an Employee of the first, e.g. c_priya>

Document rows are put into the library by ms_document_rows.php (a sentinel organisation only; no file is stored, the lists read the row). The moment each was "added" is chosen so the keeping time of
365 days falls exactly where the story needs it; the organisation's calendar is Asia/Kolkata (UTC+05:30, no daylight saving). Expected marks are worked out HERE, apart from the server:
   due day = the day added (on the organisation's calendar) + 365 days; over = today (on the organisation's calendar) is AFTER the due day; a document another feature indexed is never marked.

   old              added 400 days ago                        -> over
   new              added 10 days ago                         -> not over, due in 355 days
   due_today        added 365 days ago (noon)                 -> due TODAY: not over (the due day itself is not over)
   over_yesterday   added 366 days ago (noon)                 -> due yesterday: over
   late_night_utc   added 20:30 UTC on the day before that of due_today: 02:00 NEXT DAY in Kolkata -> due today: NOT over (counting UTC days would wrongly say over)
   other_feature    added 400 days ago, source_system 'onboarding' -> never marked (due null, over false)
Never prints a token."""
import json
import subprocess
import sys
from datetime import date, datetime, timedelta, timezone

from ms_api import call, ms, short

HERE = __file__.replace("ms_document_retention_check.py", "")
KEY = "documents.retention"
who, other, employee = (sys.argv[1:4] + ["c_admin", "d_admin", "c_priya"][len(sys.argv[1:4]):])
SESSION = json.load(open("D:/dev/ms-sessions/session.json", encoding="utf-8"))
TENANT, OWNER = SESSION[who]["tenant"], SESSION[who]["user_id"]
failures = []
KOLKATA = timezone(timedelta(hours=5, minutes=30))
today = datetime.now(KOLKATA).date()
KEEP = 365


def check(name, got, want):
    ok = got == want
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(want)))
    if not ok:
        failures.append(name)


def php(*args):
    out = subprocess.run(["php", HERE + "ms_document_rows.php", *[str(a) for a in args]], capture_output=True, text=True, timeout=120)
    return out.returncode, (out.stdout or out.stderr).strip()


def utc_of_local(day, hour=12, minute=0):
    """The stored (UTC) moment of a local Kolkata time on `day`."""
    return datetime(day.year, day.month, day.day, hour, minute, tzinfo=KOLKATA).astimezone(timezone.utc).strftime("%Y-%m-%d %H:%M:%S")


def local_day_of(utc_text):
    return datetime.strptime(utc_text, "%Y-%m-%d %H:%M:%S").replace(tzinfo=timezone.utc).astimezone(KOLKATA).date()


ROWS = {
    "old": (utc_of_local(today - timedelta(days=400)), ""),
    "new": (utc_of_local(today - timedelta(days=10)), ""),
    "due_today": (utc_of_local(today - timedelta(days=KEEP)), ""),
    "over_yesterday": (utc_of_local(today - timedelta(days=KEEP + 1)), ""),
    "late_night_utc": ((datetime(today.year, today.month, today.day, 20, 30) - timedelta(days=KEEP + 1)).strftime("%Y-%m-%d %H:%M:%S"), ""),
    "other_feature": (utc_of_local(today - timedelta(days=400)), "onboarding"),
}


def expected(title):
    at, src = ROWS[title]
    if src:
        return None, False
    due = local_day_of(at) + timedelta(days=KEEP)
    return due.isoformat(), today > due


def mine(key_who=None):
    s, r = call(key_who or who, "GET", "/api/account/documents")
    rows = (r.get("data") if isinstance(r, dict) else None) or []
    return s, {x["title"]: x for x in rows}


def keys_of(row):
    return (row.get("retention_due_on", "ABSENT"), row.get("retention_over", "ABSENT"))


def save(days, key_who=None):
    return ms(key_who or who, "POST", "/areas/" + KEY + "/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"keep_days": days}})


print("today on this organisation's calendar:", today.isoformat())
for t in (TENANT, SESSION[other]["tenant"]):
    php("clear", t)
ids = {}
for title, (at, src) in ROWS.items():
    rc, out = php(TENANT, OWNER, "ms " + title, at, *([src] if src else []))
    if rc != 0:
        print("   helper refused:", out[:200])
        failures.append("row " + title)
    else:
        ids[title] = json.loads(out)["id"]
rc, out = php(SESSION[other]["tenant"], SESSION[other]["user_id"], "ms other organisation old", utc_of_local(today - timedelta(days=400)))
other_id = json.loads(out)["id"] if rc == 0 else None

print("== 0. nothing saved: the library answers exactly as before (no key on any row), and the filter finds nothing")
s, got = mine()
check("my documents: the six rows", (s, sorted(got)), (200, sorted("ms " + t for t in ROWS)))
check("no row carries retention_due_on or retention_over", {t: keys_of(r) for t, r in got.items() if keys_of(r) != ("ABSENT", "ABSENT")}, {})
s, r = call(who, "GET", "/api/documents?retention=over&per_page=100")
check("search with retention=over finds nothing while no keeping time is saved", (s, r.get("data"), (r.get("meta") or {}).get("total")), (200, [], 0))
s, r = call(who, "GET", "/api/documents?per_page=100")
check("search without the filter finds the six and no row carries the keys", (s, len(r.get("data", [])), [x for x in r.get("data", []) if "retention_over" in x or "retention_due_on" in x]), (200, 6, []))

print("== 1. what is refused (a number from 30 to 36500, or an empty box)")
for label, value in (("10 (under 30)", 10), ("36501 (over 36500)", 36501), ("a word", "abc"), ("365.5 (a fraction)", 365.5)):
    s, r = save(value)
    check("keep_days %s is refused (422) in words next to the box" % label, (s, "keep_days" in json.dumps((r.get("errors") or r) if isinstance(r, dict) else r)), (422, True))
s, r = save(365, key_who=employee)
check("an ordinary employee may not save it (403)", s, 403)
s, r = ms(who, "POST", "/areas/" + KEY + "/versions", {"scope_type": "department", "scope_id": "1", "state": "set", "payload": {"keep_days": 365}})
check("a department level is refused: one number for the whole organisation", s in (404, 422), True)
s, r = ms(who, "POST", "/areas/" + KEY + "/versions", {"scope_type": "grade", "scope_id": "g3", "state": "set", "payload": {"keep_days": 365}})
check("a grade level is refused too", s in (404, 422), True)

print("== 2. 365 days saved through the real route; the screen's example is the server's")
s, r = save(KEEP)
check("365 days saved", s in (200, 201), True)
s, r = ms(who, "POST", "/areas/" + KEY + "/preview", {"payload": {"keep_days": KEEP}})
ex = ((((r.get("data") or {}).get("person") or {}).get("examples")) or [{}])[0] if isinstance(r, dict) else {}
check("the server's worked example, worked here too: added today, kept until +365 days, marked from the day after", (s, ex.get("added"), ex.get("keep_until"), ex.get("marked_from")),
      (200, today.isoformat(), (today + timedelta(days=KEEP)).isoformat(), (today + timedelta(days=KEEP + 1)).isoformat()))

print("== 3. every row of my documents now says whether its keeping time is over")
s, got = mine()
for title in ROWS:
    due, over = expected(title)
    check("%s: due %s, over %s" % (title, due, over), keys_of(got["ms " + title]), (due, over))
s, r = call(who, "GET", "/api/documents/%s" % ids["old"])
d = (r.get("data") if isinstance(r, dict) else None) or {}
check("one document (the detail) carries the same two words: old is over", (s, keys_of(d)), (200, expected("old")))
s, r = call(who, "GET", "/api/documents/%s" % ids["other_feature"])
d = (r.get("data") if isinstance(r, dict) else None) or {}
check("one document another feature indexed: no mark (due null, over false)", (s, keys_of(d)), (200, (None, False)))

print("== 4. the search filter 'Keeping time over' returns exactly the documents whose rows say over")
s, r = call(who, "GET", "/api/documents?retention=over&per_page=100")
titles = sorted(x["title"] for x in r.get("data", []))
want = sorted("ms " + t for t in ROWS if expected(t)[1])
check("retention=over: %s" % want, (s, titles, (r.get("meta") or {}).get("total")), (200, want, len(want)))
check("each returned row says over", [x.get("retention_over") for x in r.get("data", [])], [True] * len(want))
s, r = call(who, "GET", "/api/documents?per_page=100")
check("without the filter every row of the search carries the keys", sorted((x["title"], keys_of(x)) for x in r.get("data", [])), sorted(("ms " + t, expected(t)) for t in ROWS))
s, r = call(who, "GET", "/api/documents?retention=whatever&per_page=100")
check("any other value of the filter is ignored (all six come back)", (s, len(r.get("data", []))), (200, 6))

print("== 5. a starred document carries the words too")
s, r = call(who, "POST", "/api/documents/%s/star" % ids["old"])
check("old is starred", s in (200, 201), True)
s, r = call(who, "GET", "/api/documents/starred")
rows = (r.get("data") if isinstance(r, dict) else None) or []
check("the starred list: old, over", [(x["title"], keys_of(x)) for x in rows], [("ms old", expected("old"))])

print("== 6. another organisation is untouched while this one has a keeping time")
s, got_other = mine(other)
check("the other organisation's old document carries no mark at all", (s, {t: keys_of(r) for t, r in got_other.items()}), (200, {"ms other organisation old": ("ABSENT", "ABSENT")}))

print("== 7. the way back: an empty box, and every answer is today's again")
s, r = save(None)
check("an empty box is saved (no keeping time)", s in (200, 201), True)
s, got = mine()
check("no row carries the keys again", {t: keys_of(r) for t, r in got.items() if keys_of(r) != ("ABSENT", "ABSENT")}, {})
s, r = call(who, "GET", "/api/documents?retention=over&per_page=100")
check("the filter finds nothing again", (s, r.get("data")), (200, []))
s, r = ms(who, "GET", "/areas/" + KEY)
level = (((r.get("data") or {}).get("levels") or [{}])[0].get("in_force") or {}) if isinstance(r, dict) else {}
check("a 'no' is stored as no number at all (payload empty)", level.get("payload") in ([], {}), True)
s, got_after = mine()
check("nothing was deleted: all six documents are still there", len(got_after), 6)

for t in (TENANT, SESSION[other]["tenant"]):
    php("clear", t)
print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
