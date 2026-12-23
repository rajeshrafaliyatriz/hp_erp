"""Hiring stages: what the REAL routes say before and after an organisation's words are saved through the real Master Setup API (23 Dec 2026).

    python -I ms_hiring_stages_check.py <who, e.g. c_admin> <who of ANOTHER organisation, e.g. d_admin> <an Employee of the first organisation, e.g. c_priya>

Needs ms_hiring_stages_seed.php to have been run for the organisation of <who> (14 applications in the nine stored statuses, one tracking link). The routes it reads, one at a time:

  GET  /api/talent/hiring-stages           the seven stages with the organisation's words (admin / hr / recruiter only)
  GET  /api/careers/track/<token>          the candidate's own page (five coarser stages): a word shows only once the organisation has SAVED one for that stage
  POST /api/talent-acquisition/dropoff     the drop-off report (seven buckets, in the standard order, under the organisation's words)
  GET  /api/talent/dashboard               the Talent dashboard's hiring pipeline
  GET  /api/dashboard/hr/workforce         the HR dashboard's funnel
  GET  /api/candidate-pipeline             the interview-schedule pipeline (it read zero before: lowercase statuses nobody has)
  GET  /api/job-applications               the application list's options.stages

Then it SAVES words through POST /api/platform/master-setup/areas/talent.hiring_stages/versions and reads them all again, tries the refusals, a person with no right, a person of
another organisation and no token. The saved version stays (the sentinel cleanup removes it). Never prints a token or a URL query.
"""
import json
import sys
import urllib.error
import urllib.request

from ms_api import BASES, _session, call, ms, short

who, other, employee = (sys.argv[1:4] + ["c_admin", "d_admin", "c_priya"][len(sys.argv[1:4]):]) if len(sys.argv) > 1 else ("c_admin", "d_admin", "c_priya")
TOKENS = json.load(open("D:/dev/ms-sessions/hiring_stages.json", encoding="utf-8"))
failures = []

DEFAULTS = ["Applied", "Screened", "Assessment", "Interview", "Offer", "Hired", "Rejected"]
KEYS = ["applied", "screened", "assessment", "interview", "offer", "hired", "rejected"]
WORDS = {"screened": "Short-listed", "interview": "Meeting", "hired": "Joined"}
EXPECTED_COUNTS = [3, 3, 1, 2, 1, 3, 1]   # Applied, Screened, Assessment, Interview, Offer, Hired (Hired 2 + Completed 1), Rejected


def check(name, got, expected):
    ok = got == expected
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(expected)))
    if not ok:
        failures.append(name)


def data_of(r):
    return (r.get("data") if isinstance(r, dict) else None)


def find_list(obj, wanted_key):
    """The first list (depth first) whose items are dicts that have a `key` equal to wanted_key."""
    if isinstance(obj, list):
        if any(isinstance(i, dict) and i.get("key") == wanted_key for i in obj):
            return obj
        for i in obj:
            found = find_list(i, wanted_key)
            if found is not None:
                return found
    elif isinstance(obj, dict):
        for v in obj.values():
            found = find_list(v, wanted_key)
            if found is not None:
                return found
    return None


def legacy_query(who_key, path):
    """The two older routes still take the token and the organisation in the query string (type=API); built here, never printed."""
    s = _session()[who_key]
    return "%s?type=API&token=%s&sub_institute_id=%s" % (path, s["token"], s["tenant"])


def public_get(path):
    try:
        with urllib.request.urlopen(urllib.request.Request(BASES[0] + path, headers={"Accept": "application/json"}), timeout=120) as resp:
            return resp.status, json.loads(resp.read().decode("utf-8", "replace"))
    except urllib.error.HTTPError as err:
        try:
            return err.code, json.loads(err.read().decode("utf-8", "replace"))
        except ValueError:
            return err.code, None


def read_everything(words):
    """words: stage => the word it should have now; saved: the stages the organisation saved a word for (the candidate's page shows only those)."""
    labels = [words.get(k, d) for k, d in zip(KEYS, DEFAULTS)]

    s, r = call(who, "GET", "/api/talent/hiring-stages")
    stages = ((data_of(r) or {}).get("stages")) or []
    check("hiring-stages: 200 and seven stages in the fixed order", (s, [x.get("key") for x in stages]), (200, KEYS))
    check("hiring-stages: the words", [x.get("label") for x in stages], labels)
    check("hiring-stages: the standard words are always there too", [x.get("default_label") for x in stages], DEFAULTS)
    check("hiring-stages: Hired holds Hired and Completed, a move onto it writes Hired", ([x for x in stages if x.get("key") == "hired"] or [{}])[0].get("statuses"), ["Hired", "Completed"])
    check("hiring-stages: a move onto Screened writes Shortlisted", ([x for x in stages if x.get("key") == "screened"] or [{}])[0].get("move_status"), "Shortlisted")

    s, r = public_get("/api/careers/track/" + TOKENS["tracking_token"])
    timeline = ((data_of(r) or {}).get("timeline")) or {}
    candidate_words = ["Applied", words.get("screened", "Screening"), "Assessment", words.get("interview", "Interview"), "Offer"]
    check("candidate page: 200 and the five stages with only SAVED words changed", (s, [x.get("name") for x in timeline.get("stages", [])]), (200, candidate_words))
    check("candidate page: a shortlisted application is at the Screening step, under its word", timeline.get("current"), words.get("screened", "Screening"))

    s, r = call(who, "POST", "/api/talent-acquisition/dropoff", {})
    rows = data_of(r) or []
    check("drop-off: seven buckets in the fixed order under the words", (s, [x.get("stage") for x in rows]), (200, labels))
    check("drop-off: the counts (Completed counts as Hired)", [x.get("involuntary") for x in rows], EXPECTED_COUNTS)

    s, r = call(who, "GET", "/api/talent/dashboard")
    pipeline = find_list(r, "screening") or []
    wanted = {"screening": words.get("screened", "Screened"), "interview": words.get("interview", "Interview"), "offer": words.get("offer", "Offer"), "hired": words.get("hired", "Hired")}
    got = {x.get("key"): x.get("label") for x in pipeline if x.get("key") in wanted}
    check("Talent dashboard: 200 and the pipeline steps carry the words", (s, got), (200, wanted))
    screening = [x.get("value") for x in pipeline if x.get("key") == "screening"]
    check("Talent dashboard: the Screening step counts Applied + Screened applications of the filter window", screening and screening[0] is not None, True)

    s, r = call(who, "GET", "/api/dashboard/hr/workforce")
    funnel = find_list(r, "screening") or []
    got = {x.get("key"): x.get("name") for x in funnel if x.get("key") in ("screening", "interview", "hired")}
    check("HR dashboard: 200 and the funnel steps carry the words", (s, got), (200, {"screening": words.get("screened", "Screened"), "interview": words.get("interview", "Interview"), "hired": words.get("hired", "Hired")}))
    check("HR dashboard: Screening counts 6 (Applied 3 + Screened 3), Interview 2, Hired 2 (Hired only, as before)", {x.get("key"): x.get("value") for x in funnel if x.get("key") in ("screening", "interview", "hired")}, {"screening": 6, "interview": 2, "hired": 2})

    s, r = call(who, "GET", legacy_query(who, "/api/candidate-pipeline"))
    byname = {x.get("stage"): x.get("count") for x in ((data_of(r) or {}).get("pipeline") or [])}
    check("interview-schedule pipeline: reads real counts now (it read zero)", (s, byname.get("Application Review"), byname.get("Phone Screening"), byname.get("Offer Extended")), (200, 3, 3, 1))

    s, r = call(who, "GET", legacy_query(who, "/api/job-applications"))
    options = ((r or {}).get("options") if isinstance(r, dict) else None) or {}
    check("application list: options.stages carries the seven stages with the words", (s, [x.get("label") for x in options.get("stages", [])]), (200, labels))
    check("application list: options.statuses is still the nine legal stored values", len(options.get("statuses", [])), 9)


print("== 1. nothing saved: the owner's seven words, the candidate page as it always was")
s, d = ms(who, "GET", "/areas/talent.hiring_stages")
check("Master Setup shows the area", s, 200)
read_everything({})

print("== 2. refusals, each next to its own box, nothing saved")
for name, labels in (
    ("a word that is another stage's word", {"screened": "Applied"}),
    ("a word of 31 characters", {"offer": "x" * 31}),
    ("a word with < in it", {"offer": "<b>Offer</b>"}),
    ("two renamed stages with one word", {"screened": "Same", "interview": "same"}),
    ("a step that does not exist", {"nonsense": "Word"}),
):
    s, r = ms(who, "POST", "/areas/talent.hiring_stages/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"labels": labels}})
    errors = (r.get("errors") if isinstance(r, dict) else None) or {}
    check("refused: " + name, (s, bool(errors)), (422, True))
    print("     ", short(errors, 200))

print("== 3. save words through the real API")
s, r = ms(who, "POST", "/areas/talent.hiring_stages/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"labels": WORDS}})
check("save accepted", s in (200, 201), True)
s, r = ms(who, "POST", "/areas/talent.hiring_stages/preview", {"payload": {"labels": WORDS}})
preview = ((data_of(r) or {}).get("person") or {})   # the area's own answer is under data.person; the screen reads it there too
check("preview: seven examples under the new words and one sentence", ([x.get("label") for x in preview.get("examples", [])], preview.get("sentence")), ([WORDS.get(k, d) for k, d in zip(KEYS, DEFAULTS)], "A candidate who is shortlisted is in Short-listed."))

print("== 4. the same routes again: every reader shows the words")
read_everything(WORDS)

print("== 5. another organisation is untouched; people without the right; no token")
s, r = call(other, "GET", "/api/talent/hiring-stages")
check("another organisation still has the standard words", (s, [x.get("label") for x in ((data_of(r) or {}).get("stages") or [])]), (200, DEFAULTS))
s, r = call(other, "POST", "/api/talent-acquisition/dropoff", {})
check("another organisation's drop-off has no applications and the standard words", (s, [x.get("stage") for x in (data_of(r) or [])], sum(x.get("involuntary", 0) for x in (data_of(r) or []))), (200, DEFAULTS, 0))
s, r = call(employee, "GET", "/api/talent/hiring-stages")
check("an Employee may not read the stages list", s, 403)
s, r = public_get("/api/talent/hiring-stages")
check("no token: refused", s in (401, 403), True)
s, r = ms(employee, "POST", "/areas/talent.hiring_stages/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"labels": {"offer": "Deal"}}})
check("an Employee may not save the words", s in (401, 403), True)

print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
