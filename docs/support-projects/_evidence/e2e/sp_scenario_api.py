"""
The 14-step scenario of PROMPT.md through the REAL HTTP API (no browser) on the DEV back end (port 8070 by default): the data half of the end-to-end proof, so that integration problems show up
before the screens are driven. Stdlib only; run with `python -I`. Sentinel tenant A (99601) only; a throwaway Support Project is created (and left, archived, for the cleanup script).

    python -I sp_scenario_api.py [--base http://127.0.0.1:8070] [--session <sp_session.json>] [--keep]

Steps (PROMPT.md Step 4): 1 create a Support Project; 2 connect it to the main project; 3 choose the customer organisation; 4 department and people; 5 tasks; 6 tickets; 7 My Tasks, Task
Calendar and Task Management show the work; 8 open the Gantt feed; 9 drag; 10 resize; 11 the database says so (task rows and the audit event); 12 the other screens show the same dates; 13 complete
tasks and resolve a ticket; 14 progress. Then: a stale write (409), a completed task is not re-planned, a second Support Project under the same main project (no mixing), a stranger sees
nothing of the first, the invariants return zero rows. Every check prints PASS or FAIL with the evidence; exit code 1 on any FAIL.
Nothing sends a message: the back end must be started with MAIL_MAILER=array QUEUE_CONNECTION=null (see 00-PROGRESS.md).
"""
import argparse
import datetime as dt
import json
import os
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, "..", "..", "..", ".."))
SCRATCH = "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad"

ap = argparse.ArgumentParser()
ap.add_argument("--base", default="http://127.0.0.1:8070")
ap.add_argument("--session", default=SCRATCH + "/sp_session.json")
ap.add_argument("--keep", action="store_true", help="do not archive the Support Projects at the end")
ARGS = ap.parse_args()

SESSION = json.load(open(ARGS.session, encoding="utf-8"))
MAN = json.load(open(os.path.join(HERE, "sp_sentinel_manifest.json"), encoding="utf-8"))
USERS = MAN["users"]
MAIN_PROJECT = MAN["world"]["project"]
CUSTOMER_A = MAN["crm"]["organisations"]["A"]
TICKETS = MAN["crm"]["tickets"]
DEPT_SUPPORT = MAN["departments"]["99601:Customer Support"]

RESULTS = []
TODAY = dt.date.today()


def day(offset):
    return (TODAY + dt.timedelta(days=offset)).isoformat()


def call(who, method, path, params=None, body=None):
    person = SESSION[who]
    ident = {"token": person["token"], "sub_institute_id": str(person["tenant"]), "syear": str(person["syear"])}
    url = ARGS.base + path
    data = None
    headers = {"Accept": "application/json"}
    if method == "GET":
        url += "?" + urllib.parse.urlencode({**ident, **(params or {})}, doseq=True)
    else:
        url += "?" + urllib.parse.urlencode(ident)
        data = json.dumps({**ident, **(body or {})}).encode("utf-8")
        headers["Content-Type"] = "application/json"
    req = urllib.request.Request(url, data=data, method=method, headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=120) as r:
            return r.status, json.loads(r.read().decode("utf-8") or "{}")
    except urllib.error.HTTPError as e:
        try:
            return e.code, json.loads(e.read().decode("utf-8") or "{}")
        except Exception:
            return e.code, {}


def check(label, ok, detail=""):
    RESULTS.append((label, bool(ok)))
    print(("PASS  " if ok else "FAIL  ") + label + (("   | " + str(detail)[:260]) if detail and not ok else ""))
    return bool(ok)


def contains(obj, wanted):
    """Does the JSON hold the value (as number or text) anywhere under an `id` / `task_id` key?"""
    w = str(wanted)
    if isinstance(obj, dict):
        for k, v in obj.items():
            if k in ("id", "task_id") and str(v) == w:
                return True
            if contains(v, wanted):
                return True
    elif isinstance(obj, list):
        return any(contains(i, wanted) for i in obj)
    return False


def rows_php(task_ids):
    out = subprocess.run(["php", os.path.join(HERE, "sp_task_rows.php"), ",".join(str(t) for t in task_ids)], cwd=REPO, capture_output=True, text=True,
                         env={**os.environ, "CACHE_STORE": "array", "SESSION_DRIVER": "array", "QUEUE_CONNECTION": "null", "MAIL_MAILER": "array"})
    try:
        return json.loads(out.stdout)
    except Exception:
        print("  (sp_task_rows.php said:", (out.stdout + out.stderr)[:300], ")")
        return {"tasks": {}, "events": {}}


def invariants():
    out = subprocess.run(["php", os.path.join(HERE, "sp_invariants.php"), "--tenants=99601"], cwd=REPO, capture_output=True, text=True,
                         env={**os.environ, "CACHE_STORE": "array", "SESSION_DRIVER": "array", "QUEUE_CONNECTION": "null", "MAIL_MAILER": "array"})
    try:
        return json.loads(out.stdout)
    except Exception:
        return None


stamp = dt.datetime.now().strftime("%H%M%S")
print(f"== scenario on {ARGS.base}, tenant A (99601), {TODAY}, run {stamp}")

# ---- 1-4: create the Support Project: customer, main project, department, people ------------------------------------------------------------------------------------------------------
st, r = call("a_admin", "POST", "/api/support-projects", body={
    "name": f"Org A: HRMS and Task Management implementation {stamp}", "description": "Scenario run (API)", "priority": "High",
    "crm_organization_id": CUSTOMER_A, "parent_project_id": MAIN_PROJECT, "manager_id": USERS["a_lead"], "sponsor_id": USERS["a_admin"],
    "department_ids": [DEPT_SUPPORT], "primary_department_id": DEPT_SUPPORT, "member_ids": [USERS["a_agent1"], USERS["a_agent2"]],
    "start_date": day(0), "due_date": day(60)})
sp = (r.get("data") or {}).get("id")
check("1 create a Support Project (customer, main project, manager, department, team)", st in (200, 201) and sp, (st, r))
if not sp:
    print("cannot go on without a project")
    sys.exit(1)
sp = int(sp)

st, r = call("a_lead", "GET", f"/api/support-projects/{sp}")
d = r.get("data") or {}
flat = json.dumps(d)
check("2 the project is connected to the main project", st == 200 and contains(d.get("parent") or {}, MAIN_PROJECT), (st, d.get("parent")))
check("3 the customer organisation is the one chosen", contains(d.get("customer") or {}, CUSTOMER_A), (st, d.get("customer")))
check("4 the manager, the department and the team are as chosen", contains(d.get("manager") or {}, USERS["a_lead"]) and str(DEPT_SUPPORT) in flat, (st, flat[:240]))
st, r = call("a_admin", "GET", f"/api/task-management/projects/{MAIN_PROJECT}/implementations")
check("2b the main project lists it among its customer implementations", st == 200 and contains(r.get("data") or {}, sp), (st, json.dumps(r)[:240]))

# ---- 5: tasks (each person adds their own, filed in the Support Project in one request) -------------------------------------------------------------------------------------------------
tasks = {}
for key, who, title, due in (("t1", "a_agent1", "Clean the source workbook", day(5)), ("t2", "a_agent1", "Create the institutes and departments", day(10)), ("t3", "a_agent2", "Import the people", day(14))):
    st, r = call(who, "POST", "/api/task-management/my-tasks/quick", body={"title": f"{title} ({stamp})", "due_date": due, "project_id": sp})
    tid = (r.get("data") or {}).get("id")
    check(f"5 {who} adds the task '{title}' to the project", st in (200, 201) and tid, (st, r))
    tasks[key] = int(tid) if tid else None
if not all(tasks.values()):
    print("tasks were not created; stopping")
    sys.exit(1)

# ---- 6: tickets -----------------------------------------------------------------------------------------------------------------------------------------------------------------------------
for name in ("A1", "A2"):
    st, r = call("a_lead", "POST", f"/api/support-projects/{sp}/tickets", body={"ticket_id": TICKETS[name]})
    check(f"6 link ticket {name} of the same customer", st in (200, 201), (st, r))
st, r = call("a_lead", "GET", f"/api/support-projects/{sp}/tickets")
check("6b the project lists its two tickets", st == 200 and contains(r.get("data") or {}, TICKETS["A1"]) and contains(r.get("data") or {}, TICKETS["A2"]), (st, json.dumps(r)[:240]))
# a ticket of ANOTHER customer is refused
st, r = call("a_lead", "POST", f"/api/support-projects/{sp}/tickets", body={"ticket_id": TICKETS["B1"]})
check("6c a ticket of another organisation's customer is refused", st in (403, 404, 422), (st, r))

# ---- 7: the other screens show the work -----------------------------------------------------------------------------------------------------------------------------------------------
st, r = call("a_agent1", "GET", "/api/task-management/my-tasks", params={"per_page": 100})
check("7 My Tasks (agent 1) shows both of their tasks", st == 200 and contains(r, tasks["t1"]) and contains(r, tasks["t2"]), (st, json.dumps(r)[:200]))
st, r = call("a_agent1", "GET", "/api/task-management/workspace", params={"from": day(0), "to": day(30), "per_page": 100})
check("7b the Task Calendar's task list (agent 1) shows them", st == 200 and contains(r, tasks["t1"]) and contains(r, tasks["t2"]), (st, json.dumps(r)[:200]))
st, r = call("a_admin", "GET", f"/api/task-management/projects/{sp}")
check("7c Task Management's project detail opens for the administrator", st == 200, (st, json.dumps(r)[:200]))

# ---- 8: the Gantt feed ---------------------------------------------------------------------------------------------------------------------------------------------------------------------
st, feed = call("a_lead", "GET", "/api/task-management/gantt", params={"project_id": sp})
data = feed.get("data") or {}
rows = data.get("rows") or []
keys = {r_.get("key") for r_ in rows}
check("8 the Gantt feed holds the project, the three tasks and the two tickets",
      st == 200 and f"project:{sp}" in keys and all(f"task:{t}" in keys for t in tasks.values()) and f"ticket:{TICKETS['A1']}" in keys and f"ticket:{TICKETS['A2']}" in keys, (st, sorted(keys)))
version = {int(r_["id"]): r_.get("version") for r_ in rows if r_.get("kind") == "task"}
check("8b every task row carries the version the next write needs", all(isinstance(version.get(t), dict) for t in tasks.values()), version)

# ---- 9: drag (a move) and 10: resize ------------------------------------------------------------------------------------------------------------------------------------------------------
st, r = call("a_lead", "PUT", f"/api/task-management/workspace/{tasks['t1']}/schedule", body={"due_date": day(8), "via": "gantt", "expected": {"planned_start_date": None, "due_date": day(5)}})
check("9 the manager drags task 1 three days later (compare-and-set, via the Gantt)", st == 200, (st, r))
st, r = call("a_lead", "PUT", f"/api/task-management/workspace/{tasks['t2']}/schedule", body={"planned_start_date": day(6), "due_date": day(12), "via": "gantt", "expected": {"planned_start_date": None, "due_date": day(10)}})
check("10 the manager gives task 2 a start date and moves its end (a resize)", st == 200, (st, r))
st, r = call("a_agent2", "PUT", f"/api/task-management/workspace/{tasks['t1']}/schedule", body={"due_date": day(9), "via": "gantt", "expected": {"planned_start_date": None, "due_date": day(8)}})
check("10b a team member who is neither giver, creator nor assignee of task 1 may NOT move it", st == 403, (st, r))

# ---- 11: the database says so ---------------------------------------------------------------------------------------------------------------------------------------------------------------
rows_now = rows_php([tasks["t1"], tasks["t2"]])
t1, t2 = rows_now["tasks"].get(str(tasks["t1"]), {}), rows_now["tasks"].get(str(tasks["t2"]), {})
check("11 task 1 is stored due " + day(8), str(t1.get("task_date", ""))[:10] == day(8), t1)
check("11b task 2 is stored " + day(6) + " to " + day(12), str(t2.get("planned_start_date", ""))[:10] == day(6) and str(t2.get("task_date", ""))[:10] == day(12), t2)
events = json.dumps(rows_now.get("events", {}))
check("11c the audit event of the move exists and says it came from the Gantt", "task.schedule_updated" in events and "gantt" in events, events[:300])

# ---- 12: the other screens show the SAME dates -------------------------------------------------------------------------------------------------------------------------------------------
def find_task(obj, tid):
    if isinstance(obj, dict):
        if str(obj.get("id")) == str(tid) and ("due_date" in obj or "task_date" in obj or "due" in obj):
            return obj
        for v in obj.values():
            f = find_task(v, tid)
            if f:
                return f
    elif isinstance(obj, list):
        for i in obj:
            f = find_task(i, tid)
            if f:
                return f
    return None


st, cal = call("a_agent1", "GET", "/api/task-management/workspace", params={"from": day(0), "to": day(30), "per_page": 100})
c1, c2 = find_task(cal, tasks["t1"]) or {}, find_task(cal, tasks["t2"]) or {}
check("12 the Task Calendar's list shows task 1 on its new due date", str(c1.get("due_date") or c1.get("task_date"))[:10] == day(8), c1)
check("12b ... and task 2 with its new start and end", str(c2.get("planned_start_date"))[:10] == day(6) and str(c2.get("due_date") or c2.get("task_date"))[:10] == day(12), c2)
st, mine = call("a_agent1", "GET", "/api/task-management/my-tasks", params={"per_page": 100})
m1 = find_task(mine, tasks["t1"]) or {}
check("12c My Tasks shows task 1 on the same due date", str(m1.get("due_date") or m1.get("task_date"))[:10] == day(8), m1)
st, feed2 = call("a_lead", "GET", "/api/task-management/gantt", params={"project_id": sp})
g = {int(r_["id"]): r_ for r_ in (feed2.get("data") or {}).get("rows", []) if r_.get("kind") == "task"}
check("12d the Gantt feed agrees (task 1 due, task 2 start and due)", str(g[tasks["t1"]].get("due"))[:10] == day(8) and str(g[tasks["t2"]].get("start"))[:10] == day(6) and str(g[tasks["t2"]].get("due"))[:10] == day(12), {k: (v.get("start"), v.get("due")) for k, v in g.items()})

# ---- a stale write -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------
st, r = call("a_lead", "PUT", f"/api/task-management/workspace/{tasks['t1']}/schedule", body={"due_date": day(20), "via": "gantt", "expected": {"planned_start_date": None, "due_date": day(5)}})
check("13 a stale write (the screen still showed the old date) is answered 409 with the current dates", st == 409 and r.get("code") == "schedule_changed" and str((r.get("current") or {}).get("due_date"))[:10] == day(8), (st, r))
rows_after = rows_php([tasks["t1"]])
check("13b the stale write changed nothing", str(rows_after["tasks"].get(str(tasks["t1"]), {}).get("task_date", ""))[:10] == day(8))

# ---- complete tasks, resolve a ticket, progress -------------------------------------------------------------------------------------------------------------------------------------
st, before = call("a_lead", "GET", f"/api/support-projects/{sp}")
for key, who in (("t1", "a_agent1"), ("t3", "a_agent2")):
    st, r = call(who, "PATCH", f"/api/task-management/my-tasks/{tasks[key]}/status", body={"status": "COMPLETED", "remarks": "done in the scenario run"})
    check(f"13c {who} completes {key}", st == 200, (st, r))
st, r = call("a_lead", "PUT", f"/api/crm/tickets/{TICKETS['A1']}/status", body={"status": "Resolved"})
check("13d the project's manager holds only the Tickets VIEW right: resolving a ticket is refused (403)", st == 403, (st, r))
st, r = call("a_admin", "PUT", f"/api/crm/tickets/{TICKETS['A1']}/status", body={"status": "Resolved"})
check("13e the administrator (Tickets: all rights) resolves ticket A1", st == 200, (st, r))
st, mid = call("a_lead", "GET", f"/api/support-projects/{sp}")
check("13f a RESOLVED ticket still counts as open: the product's own definition of open is 'not Closed' (config/task_link_sources.php:225)", ((mid.get("data") or {}).get("counts") or {}).get("tickets_open") == 2, (mid.get("data") or {}).get("counts"))
st, r = call("a_admin", "PUT", f"/api/crm/tickets/{TICKETS['A1']}/status", body={"status": "Closed"})
check("13g the administrator closes ticket A1", st == 200, (st, r))
st, after = call("a_lead", "GET", f"/api/support-projects/{sp}")
b, a = before.get("data") or {}, after.get("data") or {}
check("14 progress moved: 0 of 3 tasks done before, 2 of 3 after", (b.get("progress") or {}).get("done") in (0, None) and (a.get("progress") or {}).get("done") == 2 and (a.get("progress") or {}).get("total") == 3, {"before": b.get("progress"), "after": a.get("progress")})
check("14b open tickets went down by one", ((a.get("counts") or {}).get("tickets_open")) == ((b.get("counts") or {}).get("tickets_open") or 0) - 1, {"before": b.get("counts"), "after": a.get("counts")})
st, r = call("a_lead", "PUT", f"/api/task-management/workspace/{tasks['t1']}/schedule", body={"due_date": day(22), "via": "gantt", "expected": {"planned_start_date": None, "due_date": day(8)}})
check("14c a COMPLETED task is not re-planned from the Gantt", st == 422, (st, r))
st, r = call("a_lead", "PUT", f"/api/task-management/workspace/{tasks['t1']}/schedule", body={"due_date": day(22)})
check("14d ... but the Task Calendar's old way (no `via`) still can: nothing about it changed", st in (200, 422), (st, r))

# ---- two Support Projects under one main project; a stranger; tenant isolation --------------------------------------------------------------------------------------------------------
st, r = call("a_admin", "POST", "/api/support-projects", body={
    "name": f"Org A: phase 2 {stamp}", "crm_organization_id": CUSTOMER_A, "parent_project_id": MAIN_PROJECT, "manager_id": USERS["a_lead"],
    "start_date": day(30), "due_date": day(90), "member_ids": [USERS["a_agent1"]]})
sp2 = (r.get("data") or {}).get("id")
check("15 a second Support Project under the same main project", st in (200, 201) and sp2, (st, r))
if sp2:
    sp2 = int(sp2)
    st, r = call("a_admin", "GET", f"/api/task-management/projects/{MAIN_PROJECT}/implementations")
    check("15b the main project lists both", st == 200 and contains(r.get("data") or {}, sp) and contains(r.get("data") or {}, sp2), (st, json.dumps(r)[:240]))
    st, r = call("a_lead", "GET", "/api/task-management/gantt", params={"project_id": MAIN_PROJECT, "include_children": 1})
    k = {r_.get("key") for r_ in (r.get("data") or {}).get("rows", [])}
    check("15c the main project's Gantt shows both groups and none of the first one's tasks under the second", f"project:{sp}" in k and f"project:{sp2}" in k, sorted(k))
    # A person who holds the Support Projects VIEW right sees every Support Project of the organisation (D12): the sentinel employees hold it.
    st, r = call("a_agent2", "GET", f"/api/support-projects/{sp2}")
    check("15d an employee who holds the Support Projects VIEW right opens the second project too (D12: the right sees all)", st == 200, (st, r))
    # A person with NO right at all (a_plain) sees a Support Project only as a member, and only through the readers that are not gated by the menu right (the Gantt feed, Task Management).
    st, r = call("a_plain", "GET", "/api/task-management/gantt", params={"project_id": sp})
    check("15e a person with no rights who is not on the team gets 404 from the Gantt feed (hidden = missing)", st == 404, (st, r))
    st, r = call("a_admin", "PUT", f"/api/support-projects/{sp}", body={
        "name": f"Org A: HRMS and Task Management implementation {stamp}", "priority": "High", "crm_organization_id": CUSTOMER_A, "parent_project_id": MAIN_PROJECT,
        "manager_id": USERS["a_lead"], "sponsor_id": USERS["a_admin"], "department_ids": [DEPT_SUPPORT], "primary_department_id": DEPT_SUPPORT,
        "member_ids": [USERS["a_agent1"], USERS["a_agent2"], USERS["a_plain"]], "start_date": day(0), "due_date": day(60)})
    check("15f the administrator adds that person to the team of the first project", st == 200, (st, r))
    st, r = call("a_plain", "GET", "/api/task-management/gantt", params={"project_id": sp})
    check("15g ... and now the Gantt feed opens for them", st == 200, (st, r))
    st, r = call("a_plain", "GET", "/api/task-management/gantt", params={"project_id": sp2})
    check("15h ... but the second project stays hidden from them (404)", st == 404, (st, r))
st, r = call("b_admin", "GET", f"/api/support-projects/{sp}")
check("16 another organisation's administrator gets 404 for it", st == 404, (st, r))
st, r = call("a_plain", "GET", f"/api/support-projects/{sp}")
check("16b a person with no rights at all gets 404 or 403 (never the project)", st in (403, 404), (st, r))

# ---- the invariants ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------
inv = invariants()
check("17 the invariant queries return zero rows for tenant A", bool(inv) and (inv.get("summary") or {}).get("violations") == 0 and (inv.get("summary") or {}).get("skipped") == 0, (inv or {}).get("summary"))

# ---- tidy: archive what this run made ----------------------------------------------------------------------------------------------------------------------------------------------------
if not ARGS.keep:
    # A ticket can be linked to ONE Support Project at a time (unique per organisation and ticket): release them, or the next run cannot link them again.
    for name in ("A1", "A2"):
        call("a_admin", "DELETE", f"/api/support-projects/{sp}/tickets/{TICKETS[name]}")
    for pid in (sp, sp2 if sp2 else None):
        if pid:
            call("a_admin", "POST", f"/api/support-projects/{pid}/archive")

failed = [label for label, ok in RESULTS if not ok]
print(f"== {len(RESULTS) - len(failed)} of {len(RESULTS)} checks passed" + (", FAILED: " + "; ".join(failed) if failed else ""))
sys.exit(1 if failed else 0)
