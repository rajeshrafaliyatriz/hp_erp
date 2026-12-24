"""Task priority WORDS (the owner's D17 + D34), through the REAL routes of my back end against the dev database (24 Dec 2026). NOTHING IS SENT.

    python -I ms_task_words_check.py <organisation that renames, e.g. a_admin> <control organisation, e.g. d_admin> <an employee of the first, e.g. a_priya>

Sequence (one request at a time):
 1. nothing saved: the priorities list of both organisations answers the four standard words (label = name);
 2. the organisation saves "P1" for Urgent and "Whenever" for Low through the real Master Setup API: its list answers the labels beside the SAME keys, the control organisation is unchanged;
 3. the Create Task hours route takes the key, the word, and the word in other capitals, and answers the word; an unknown word is refused as before;
 4. a task is created through the real create with the WORD "P1" and with "whenever": the row on the database holds the KEY ("Urgent", "Low"), never the word;
 5. the workspace, My Tasks and the Backlog list answer `priority_options` with the labels beside the keys;
 6. the words are taken away again (a rule without them): everything answers the standard words once more.
Reads the stored row straight from the database (ms_task_row.php). Never prints a token."""
import json
import subprocess
import sys

from ms_api import call, ms, short

HERE = __file__.replace("ms_task_words_check.py", "")
who, other, assignee_key = (sys.argv[1:4] + ["a_admin", "d_admin", "a_priya"][len(sys.argv[1:4]):])
SESSION = json.load(open("D:/dev/ms-sessions/session.json", encoding="utf-8"))
assignee = SESSION[assignee_key]["user_id"]
failures = []


def check(name, got, want):
    ok = got == want
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(want)))
    if not ok:
        failures.append(name)


def ctx(who_key):
    """The context every list route asks for: the year and the organisation (the token says who, these say which year)."""
    return "syear=2026&sub_institute_id=%s" % SESSION[who_key]["tenant"]


def rows(who_key):
    s, r = call(who_key, "GET", "/api/task-management/priorities?" + ctx(who_key))
    data = (r.get("data") if isinstance(r, dict) else None) or {}
    items = data.get("priorities") if isinstance(data, dict) else data
    return s, {p["name"]: p for p in (items or []) if p.get("is_system")}


def pairs(table):
    return {k: v.get("label") for k, v in table.items()}


STANDARD = {"Urgent": "Urgent", "High": "High", "Medium": "Medium", "Low": "Low"}
PAYLOAD_WORDS = {"work_start": "09:00", "work_end": "18:00", "levels": {
    "urgent": {"sla_hours": 4, "label": "P1"}, "high": {"sla_hours": None}, "medium": {"sla_hours": None}, "low": {"sla_hours": None, "label": "Whenever"}}}
PAYLOAD_PLAIN = {"work_start": "09:00", "work_end": "18:00", "levels": {k: {"sla_hours": v} for k, v in (("urgent", 4), ("high", None), ("medium", None), ("low", None))}}


def save(payload):
    return ms(who, "POST", "/areas/task.priority_sla/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": payload})


def stored(task_id):
    out = subprocess.run(["php", HERE + "ms_task_row.php", str(task_id)], capture_output=True, text=True, timeout=120)
    return json.loads(out.stdout or "{}")


print("== 0. start from nothing saved (a rule with hours and no words)")
s, r = save(PAYLOAD_PLAIN)
check("a rule without words is accepted", s in (200, 201), True)

print("== 1. nothing renamed: the standard words")
s1, mine = rows(who)
s2, theirs = rows(other)
check("the list answers (200)", (s1, s2), (200, 200))
check("organisation: the four standard words, label = name", pairs(mine), STANDARD)
check("control organisation: the same", pairs(theirs), STANDARD)

print("== 2. P1 and Whenever are saved through the real Master Setup route")
s, r = save(PAYLOAD_WORDS)
check("save accepted", s in (200, 201), True)
if s not in (200, 201):
    print("      ", short(r, 500))
_, mine = rows(who)
_, theirs = rows(other)
check("organisation: Urgent reads P1 and Low reads Whenever, the keys are untouched", pairs(mine), {"Urgent": "P1", "High": "High", "Medium": "Medium", "Low": "Whenever"})
check("control organisation: still the standard words", pairs(theirs), STANDARD)
check("the stored KEY of the renamed level is still Urgent (name)", sorted(mine), ["High", "Low", "Medium", "Urgent"])

print("== 3. the hours route takes the key, the word, and the word in other capitals")
base = "/api/task-management/sla-default?assignee_id=%s&priority=" % assignee
for ask, want_label in (("Urgent", "P1"), ("P1", "P1"), ("p1", "P1"), ("urgent", "P1"), ("Whenever", "Whenever"), ("High", "High")):
    s, r = call(who, "GET", base + ask)
    d = (r.get("data") if isinstance(r, dict) else None) or {}
    check("sla-default?priority=%s -> 200, label %s" % (ask, want_label), (s, d.get("label")), (200, want_label))
s, r = call(who, "GET", base + "P1")
check("P1 gets the 4 hours the organisation gave Urgent", ((r.get("data") or {}).get("hours") if isinstance(r, dict) else None), 4)
s, _ = call(who, "GET", base + "Nonsense")
check("an unknown word is refused (422), as before", s, 422)

print("== 4. a task made with the WORD stores the KEY")
made = []
for word, key in (("P1", "Urgent"), ("whenever", "Low"), ("High", "High")):
    s, r = call(who, "POST", "/api/task-management/legacy-tasks", {"title": "MS task words proof %s (delete me)" % word, "assignee_id": assignee, "priority": word, "syear": "2026"})
    task_id = ((r.get("data") or {}).get("id") if isinstance(r, dict) else None)
    check("create with priority '%s' is accepted" % word, (s in (200, 201), bool(task_id)), (True, True))
    if task_id:
        made.append(task_id)
        row = stored(task_id)
        check("the stored priority of '%s' is the key '%s', never the word" % (word, key), row.get("task_type"), key)

print("== 5. the lists answer priority_options with the labels beside the keys")
for name, path in (("workspace", "/api/task-management/workspace"), ("my tasks", "/api/task-management/my-tasks"), ("backlog", "/api/task-management/backlog")):
    s, r = call(who, "GET", path + "?" + ctx(who))
    d = (r.get("data") if isinstance(r, dict) else None) or {}
    opts = (d.get("filters") or {}).get("priority_options") or (d.get("options") or {}).get("priority_options") or []
    got = {o.get("name"): o.get("label") for o in opts}
    check("%s: 200 and Urgent is labelled P1 (the key stays Urgent)" % name, (s, got.get("Urgent"), got.get("Low")), (200, "P1", "Whenever"))

print("== 6. the words are taken away again")
s, r = save(PAYLOAD_PLAIN)
check("a rule without words is accepted", s in (200, 201), True)
_, mine = rows(who)
check("organisation: the standard words again", pairs(mine), STANDARD)
s, r = call(who, "GET", base + "Urgent")
check("sla-default?priority=Urgent -> label Urgent again", ((r.get("data") or {}).get("label") if isinstance(r, dict) else None), "Urgent")
s, _ = call(who, "GET", base + "P1")
check("the word P1 is no longer a word (422)", s, 422)

print("created task ids:", made)
print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
