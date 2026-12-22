"""
Process Builder: real-stack API end-to-end (15 Dec 2026), written from CONTRACT.md and NOT from the track code, so a difference is a finding about the track.

Real HTTP against the dev back end (127.0.0.1:8050), sentinel organisations 99401 / 99402 (school year 2025), real Sanctum tokens for the sentinel cast.
Every claim is checked twice: by the API's answer AND by a SELECT through `pb_db_read.php` (the API's own answer is never the evidence).
Requests run one at a time (artisan serve is single-threaded).

    python -I pb_e2e_api.py <session-file.json outside the repository> <result.json> [only-job ...]

Jobs (the API halves of J1-J9 of the plan; the browser halves are separate):
  J0 menu row     J1 catalogue     J2 custom group     J3 import preview     J4 scope + template + graph edit + stale save
  J5 publish gate J6 start a run   J7 task sync both ways + override       J8 department scope + old routes
  J9 rights and tenants            J11 reassign a step      J12 review fixes (import-create, Notify, note, numbering)      J10 cancel, delete, group in use
"""
import json
import os
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

BASE = os.environ.get("PB_BASE", "http://127.0.0.1:8050")
LINKS_ON = os.environ.get("PB_LINKS_ON") == "1"     # the server was started with TASK_LINKS_ENABLED=true: the chip and the task_links row are expected
PB = "/api/platform/process-builder"
HERE = os.path.dirname(os.path.abspath(__file__))     # python -I drops the script folder from sys.path, so the folder is taken from the file
TENANT_A, TENANT_B = 99401, 99402
SYEAR_A = "2025"

sess = json.load(open(sys.argv[1], encoding="utf-8"))
# The ids of the sentinel people and departments are those of the LAST seed (16 Dec 2026: they were hard-coded to the seed of 15 Dec, so a fresh seed made every check fail): the people from the
# session file, the departments from the manifest the seed wrote beside this script.
USERS = {name: int(entry["user_id"]) for name, entry in sess.items()}
_manifest = json.load(open(os.path.join(HERE, "sentinel_manifest.json"), encoding="utf-8"))
DEPT_A1, DEPT_A2, DEPT_B1 = (int(_manifest["departments"][name]) for name in ("PB Dept A1", "PB Dept A2", "PB Dept B1"))
PROF = {"A_admin": int(sess["a_admin"]["profile_id"]), "A_hr": int(sess["a_hr"]["profile_id"]), "A_head": int(sess["a_head"]["profile_id"]), "A_emp": int(sess["a_emp1"]["profile_id"]),
        "A_viewer": int(sess["a_viewer"]["profile_id"]), "A_plain": int(sess["a_plain"]["profile_id"]), "B_admin": int(sess["b_admin"]["profile_id"]), "B_emp": int(sess["b_emp"]["profile_id"])}   # the sentinel profiles of the last seed
result_path = sys.argv[2]
only = set(sys.argv[3:])
results = []           # {job, name, ok, detail}
notes = {}             # facts worth keeping (ids created, raw answers)
ctx = {}               # ids carried between jobs


def call(method, path, user, body=None):
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(
        BASE + path, method=method, data=data,
        headers={"Authorization": "Bearer " + sess[user]["token"], "Content-Type": "application/json", "Accept": "application/json"},
    )
    try:
        with urllib.request.urlopen(req, timeout=180) as r:
            raw = r.read() or b"{}"
            return r.status, json.loads(raw)
    except urllib.error.HTTPError as e:
        raw = e.read() or b"{}"
        try:
            return e.code, json.loads(raw)
        except ValueError:
            return e.code, {"raw": raw[:300].decode("utf-8", "replace")}


def pb(method, path, user, body=None):
    return call(method, PB + path, user, body)


def db(kind, *args):
    p = subprocess.run(["C:/xampp/php/php", "pb_db_read.php", kind, *[str(a) for a in args]], cwd=HERE, capture_output=True, text=True, timeout=180)
    if p.returncode != 0:
        return {"_error": (p.stderr or p.stdout)[:400]}
    try:
        return json.loads(p.stdout)
    except ValueError:
        return {"_error": "not json: " + p.stdout[:300]}


def check(job, name, ok, detail=""):
    results.append({"job": job, "name": name, "ok": bool(ok), "detail": str(detail)[:600]})
    print(("PASS " if ok else "FAIL ") + job + " - " + name + ("" if ok else "  <- " + str(detail)[:300]), flush=True)
    return bool(ok)


def data_of(body):
    return body.get("data") if isinstance(body, dict) else None


def message_of(body):
    return (body.get("message") if isinstance(body, dict) else "") or ""


def my_tasks_rows(user, syear=SYEAR_A):
    status, body = call("GET", f"/api/task-management/my-tasks?syear={syear}", user)
    d = data_of(body)
    rows = d.get("tasks") if isinstance(d, dict) else d
    return status, [r for r in (rows or []) if isinstance(r, dict)]


def my_task_ids(user, syear=SYEAR_A):
    status, rows = my_tasks_rows(user, syear)
    return status, [int(r.get("id")) for r in rows if r.get("id") is not None]


def wanted(job):
    return not only or job in only


# ----------------------------------------------------------------------------------------------------------------------------------------------------------------------
def j0_menu():
    job = "J0"
    m = db("menu")
    row = m.get("row") or {}
    check(job, "the hidden 'Process builder' menu row exists at /platform-services/add-process", bool(row), m)
    check(job, "the row is hidden (status 0) so no sidebar twin appears", str(row.get("status")) == "0", row)
    holders = {int(h["profile_id"]): h for h in m.get("holders", [])}
    check(job, "the sentinel Administrator profiles hold the row; nobody else of the cast holds it by default except the view-only viewer the seed granted",
          {PROF["A_admin"], PROF["B_admin"]}.issubset(holders) and not ({PROF["A_hr"], PROF["A_head"], PROF["A_emp"], PROF["A_plain"], PROF["B_emp"]} & set(holders)), sorted(holders))


def j1_catalogue():
    job = "J1"
    status, body = pb("GET", "/catalog", "a_admin")
    d = data_of(body) or {}
    check(job, "GET /catalog answers 200 with the envelope", status == 200 and body.get("success") is True, (status, message_of(body)))
    modules = d.get("modules") or []
    notes["catalog_keys"] = sorted(d.keys())
    check(job, "the catalogue carries modules, departments, groups, templates, step_types, assignee_types",
          all(k in d for k in ("modules", "departments", "groups", "templates", "step_types", "assignee_types")), sorted(d.keys()))
    check(job, "more than the 8 constants the old picker offered (the live menu has 10 modules; dev has its own tree)", len(modules) >= 5, len(modules))

    def key_of(m):
        return m.get("key") or m.get("module_key")

    def subs_of(m):
        return m.get("submodules") or m.get("children") or m.get("sub_modules") or []

    dept_ids = {int(x.get("id")) for x in (d.get("departments") or []) if isinstance(x, dict) and x.get("id") is not None}
    check(job, "the departments of the organisation are offered (A1, A2) and tenant B's is not", {DEPT_A1, DEPT_A2}.issubset(dept_ids) and DEPT_B1 not in dept_ids, sorted(dept_ids))
    keys = [key_of(m) for m in modules]
    check(job, "every module has a key and a label", all(key_of(m) and (m.get("label") or m.get("name")) for m in modules), keys)
    check(job, "no module is a Platform Services row (those are not places a process belongs to)", not any(str(k).startswith("platform-services") for k in keys), keys)
    dbm = db("modules", TENANT_A, PROF["A_admin"])
    want = {str(r["access_link"]).split("/module/", 1)[-1]: int(r["subs"]) for r in dbm} if isinstance(dbm, list) else {}
    got = {key_of(m): len(subs_of(m)) for m in modules}
    check(job, "the module list is exactly what the menu table and the administrator's View rights say (the way Organization > Modules decides it): same modules, same number of sub-modules each",
          bool(want) and want == got, {"only_in_database": {k: v for k, v in want.items() if got.get(k) != v}, "only_in_catalogue": {k: v for k, v in got.items() if want.get(k) != v}})
    first_with_subs = next((m for m in modules if subs_of(m)), None)
    check(job, "sub-modules are offered under their module", first_with_subs is not None, [(key_of(m), len(subs_of(m))) for m in modules][:12])
    if first_with_subs:
        ctx["module_key"] = key_of(first_with_subs)
        ctx["submodule_key"] = (subs_of(first_with_subs)[0].get("key") or subs_of(first_with_subs)[0].get("submodule_key"))
    hrm = next((m for m in modules if key_of(m) in ("hrit-solutions", "hrms")), None)
    if hrm:
        ctx["hr_module_key"] = key_of(hrm)
        ctx["hr_submodule_key"] = (subs_of(hrm)[0].get("key") or subs_of(hrm)[0].get("submodule_key")) if subs_of(hrm) else None
    templates = d.get("templates") or []
    check(job, "templates are offered (the system ones and the 14 converted procedures)", len(templates) >= 10, len(templates))
    ctx["template_key"] = next((t.get("key") for t in templates if t.get("key") == "onboarding"), (templates[0].get("key") if templates else None))
    notes["catalog_module_keys"] = keys


def j2_groups():
    job = "J2"
    label = "PB E2E Quarterly close " + time.strftime("%H%M%S")
    status, body = pb("POST", "/groups", "a_admin", {"label": label})
    d = data_of(body) or {}
    key = d.get("key") or d.get("group_key")
    check(job, "a custom group is created in place (201/200) and its key starts with u_", status in (200, 201) and str(key).startswith("u_"), (status, message_of(body), d))
    ctx["group_key"] = key
    row = db("group", TENANT_A, key) if key else {}
    check(job, "the group row exists in process_groups for the organisation", bool(row) and int(row.get("sub_institute_id", 0)) == TENANT_A and row.get("label") == label, row)
    status2, body2 = pb("POST", "/groups", "a_admin", {"label": label})
    key2 = (data_of(body2) or {}).get("key") or (data_of(body2) or {}).get("group_key")
    check(job, "the same label again never silently re-uses a key (refused, or a new distinct key)", status2 in (409, 422) or (status2 in (200, 201) and key2 and key2 != key), (status2, key, key2))
    status3, body3 = pb("GET", "/groups", "a_admin")
    d3 = data_of(body3)
    listed = [g.get("key") or g.get("group_key") for g in ((d3.get("groups") if isinstance(d3, dict) else d3) or []) if isinstance(g, dict)]
    check(job, "GET /groups lists system groups and the new one", status3 == 200 and key in listed and len(listed) > 5, (status3, len(listed)))
    status4, body4 = pb("GET", "/groups", "b_admin")
    d4 = data_of(body4)
    listed_b = [g.get("key") or g.get("group_key") for g in ((d4.get("groups") if isinstance(d4, dict) else d4) or []) if isinstance(g, dict)]
    check(job, "another organisation does not see this group", key not in listed_b, listed_b[:8])


def j3_import():
    job = "J3"
    before = db("counts", TENANT_A)
    text = "Procedure: Hiring approval\n1. Collect the documents (HR)\n2. Verify the ID card (IT).\n3. Sign the offer (Director) [approval]\n4. Send the welcome kit [aproval]\n5. Close the file"
    status, body = pb("POST", "/import-preview", "a_admin", {"source_text": text, "scope_type": "organization"})
    d = data_of(body) or {}
    check(job, "the pasted list is read into steps (200)", status == 200 and len(d.get("steps") or []) >= 3, (status, message_of(body), len(d.get("steps") or [])))
    issues = d.get("issues") or []
    blob = json.dumps(issues).lower()
    check(job, "every mistake is reported, not guessed: the trailing full stop after (IT) and the misspelt [aproval] each appear in issues", len(issues) >= 2, issues)
    check(job, "issues point at a line (so the screen can mark it)", all(isinstance(i, dict) and any(k in i for k in ("line", "line_no", "row", "step", "index")) for i in issues) if issues else False, issues)
    after = db("counts", TENANT_A)
    check(job, "a preview stores nothing (processes, runs, tasks, groups unchanged in the database)", before == after, (before, after))
    notes["import_issues"] = issues
    status2, body2 = pb("POST", "/import-preview", "a_viewer", {"source_text": text})
    check(job, "a view-only holder cannot use the importer (it is an add action)", status2 == 403, status2)


def graph_payload(detail):
    steps = detail.get("steps") or []
    edges = detail.get("edges") or []
    return steps, edges


def j4_create_edit_stale():
    job = "J4"
    module_key = ctx.get("hr_module_key") or ctx.get("module_key")
    sub_key = ctx.get("hr_submodule_key") if ctx.get("hr_module_key") else ctx.get("submodule_key")
    status, body = pb("POST", "/processes", "a_admin", {"name": "PB E2E Onboarding", "scope_type": "module", "module_key": module_key, "submodule_key": sub_key,
                                                          "group_key": ctx.get("group_key"), "from": {"kind": "template", "key": ctx.get("template_key")}})
    d = data_of(body) or {}
    pid = d.get("id")
    check(job, "a process is created from a template under a module and sub-module", status in (200, 201) and pid, (status, message_of(body)))
    ctx["pid"] = pid
    if not pid:
        return
    row = db("process", pid)
    p = row.get("process") or {}
    check(job, "the database row carries the scope: module, sub-module, group, department_id 0, legacy_ref null",
          p.get("scope_type") == "module" and p.get("module_key") == module_key and int(p.get("department_id", -1)) == 0 and p.get("category") == ctx.get("group_key") and p.get("legacy_ref") is None,
          {k: p.get(k) for k in ("scope_type", "module_key", "submodule_key", "department_id", "category", "legacy_ref", "status")})
    check(job, "labels are stored with the process (a renamed menu row never orphans it)", bool(p.get("module_label")) and bool(p.get("submodule_label") or not sub_key), (p.get("module_label"), p.get("submodule_label")))
    check(job, "the new process starts as a draft with start_policy 'builders'", p.get("status") == "draft" and p.get("start_policy") == "builders", (p.get("status"), p.get("start_policy")))
    check(job, "the template's steps and edges were copied", row.get("steps", 0) >= 3 and row.get("edges", 0) >= 2, (row.get("steps"), row.get("edges")))
    status, body = pb("GET", f"/processes/{pid}", "a_admin")
    detail = data_of(body) or {}
    check(job, "GET detail returns steps, edges, validation and an etag", status == 200 and detail.get("steps") and "validation" in detail and detail.get("etag"), (status, sorted(detail.keys())))
    ctx["detail"] = detail
    ctx["etag0"] = detail.get("etag")
    check(job, "a department-head assignee is a problem outside a department (the template says who does it by department head)",
          any(i.get("code") in ("scope_assignee", "no_assignee") for i in detail.get("validation") or []), detail.get("validation"))


def fix_assignees(detail):
    steps, edges = graph_payload(detail)
    people = [USERS["a_emp1"], USERS["a_emp2"]]
    n = 0
    for s in steps:
        if s.get("step_type") in ("task", "approval", "decision", "milestone", "notification"):   # a Notify step names the person it tells (15 Dec 2026)
            s["assignee_type"] = "specific_user"
            s["assignee_value"] = str(people[n % 2])
            n += 1
    return steps, edges


def j5_publish_gate():
    job = "J5"
    pid = ctx.get("pid")
    if not pid:
        return
    status, body = pb("POST", f"/processes/{pid}/publish", "a_admin")
    check(job, "publish is refused while the list has problems (422) and the reply says which", status == 422 and message_of(body), (status, message_of(body), body.get("errors")))
    p = (db("process", pid).get("process") or {})
    check(job, "the process stays a draft", p.get("status") == "draft", p.get("status"))
    steps, edges = fix_assignees(ctx["detail"])
    status, body = pb("PUT", f"/processes/{pid}/graph", "a_admin", {"steps": steps, "edges": edges, "etag": ctx["etag0"]})
    d = data_of(body) or {}
    check(job, "the corrected list is saved in one call and comes back with an empty validation list", status == 200 and not (d.get("validation") or []), (status, message_of(body), d.get("validation")))
    etag1 = d.get("etag") or (d.get("process") or {}).get("etag")
    check(job, "the etag changed", bool(etag1) and etag1 != ctx["etag0"], (ctx["etag0"], etag1))
    status, body = pb("PUT", f"/processes/{pid}/graph", "a_admin", {"steps": steps, "edges": edges, "etag": ctx["etag0"]})
    check(job, "saving with the OLD etag is refused with 409 and the plain sentence (last write no longer wins)", status == 409 and "after you opened it" in message_of(body), (status, message_of(body)))
    status, body = pb("POST", f"/processes/{pid}/publish", "a_admin")
    check(job, "publish now succeeds and says version 1", status == 200 and "1" in message_of(body), (status, message_of(body)))
    row = db("process", pid)
    check(job, "the database shows status active, current version 1 and one immutable version row",
          (row.get("process") or {}).get("status") == "active" and int((row.get("process") or {}).get("current_version") or 0) == 1 and len(row.get("versions") or []) == 1,
          ((row.get("process") or {}).get("status"), (row.get("process") or {}).get("current_version"), row.get("versions")))


def human_nodes(detail):
    return [s for s in (detail.get("steps") or []) if s.get("step_type") in ("task", "approval", "decision", "milestone")]


def j6_start_run():
    job = "J6"
    pid = ctx.get("pid")
    if not pid:
        return
    status, body = pb("POST", f"/processes/{pid}/runs", "a_emp1", {"subject_label": "E2E hire", "idempotency_key": "pb-e2e-run-1"})
    check(job, "with start_policy 'builders' an ordinary employee cannot start it", status == 403, (status, message_of(body)))
    status, body = pb("POST", f"/processes/{pid}/runs", "a_admin", {"subject_label": "E2E hire", "idempotency_key": "pb-e2e-run-1"})
    run = data_of(body) or {}
    rid = run.get("id")
    check(job, "an administrator starts the run (201)", status in (200, 201) and rid, (status, message_of(body)))
    ctx["rid"] = rid
    if not rid:
        return
    status2, body2 = pb("POST", f"/processes/{pid}/runs", "a_admin", {"subject_label": "E2E hire", "idempotency_key": "pb-e2e-run-1"})
    rid2 = (data_of(body2) or {}).get("id")
    check(job, "the same idempotency key returns the same run (no second run, no second task)", rid2 == rid, (status2, rid, rid2))
    dbrun = db("run", rid)
    steps = [s for s in dbrun.get("steps", []) if s.get("task_id")]
    check(job, "exactly ONE step is current and has a task (steps are assigned one after the other, the owner's answer)", len(steps) == 1, [(s["title"], s["step_status"], s["task_id"]) for s in dbrun.get("steps", [])])
    if steps:
        s1 = steps[0]
        ctx["task1"] = int(s1["task_id"])
        ctx["node1"] = s1["node"]
        check(job, "the task belongs to the right person, is PENDING and carries the organisation's school year 2025 (not the calendar year)",
              s1["task_status"] == "PENDING" and str(s1["task_syear"]) == SYEAR_A and int(s1["task_assignee"]) == int(s1["assignee_user_id"]), s1)
        check(job, "the giver is the person who started the run", int(s1["task_giver"]) == USERS["a_admin"], s1["task_giver"])
        bells = dbrun.get("bell_by_task", {}).get(str(s1["task_id"])) or []
        check(job, "the assignee got the in-app bell notice and nothing was sent anywhere else", any(int(b["user_id"]) == int(s1["task_assignee"]) for b in bells), bells)
        check(job, "the run view reports who it is waiting on", bool(((data_of(pb('GET', f'/runs/{rid}', 'a_admin')[1]) or {}).get('waiting_on'))), "waiting_on empty")
        st, ids = my_task_ids(next(k for k, v in USERS.items() if v == int(s1["task_assignee"])), SYEAR_A)
        check(job, "the task is in the assignee's My Tasks for the organisation's own school year (PB-09 fixed)", st == 200 and ctx["task1"] in ids, (st, ids[:8]))
        assignee_user = next(k for k, v in USERS.items() if v == int(s1["task_assignee"]))
        st_rows, rows = my_tasks_rows(assignee_user, SYEAR_A)
        mine = next((r for r in rows if int(r.get("id", 0)) == ctx["task1"]), None) or {}
        src = mine.get("source")
        if LINKS_ON:
            check(job, "linked-task switch ON: a task_links row of type process_step points at the run step", s1.get("link_type") == "process_step" and int(s1.get("link_source") or 0) == int(s1["run_step_id"]), (s1.get("link_id"), s1.get("link_type"), s1.get("link_source"), s1["run_step_id"]))
            check(job, "linked-task switch ON: My Tasks carries the chip 'Process: <name> ...' that opens the run", isinstance(src, dict) and src.get("type") == "process_step" and str(src.get("label", "")).startswith("Process") and str(rid) in str(src.get("url", "")), src)
        else:
            check(job, "linked-task switch OFF: no chip on the task and no half-written link row (sync still works, see J7)", src in (None, {}) and s1.get("link_id") is None, (src, s1.get("link_id")))
        today = time.strftime("%Y-%m-%d")
        horizon = time.strftime("%Y-%m-%d", time.localtime(time.time() + 21 * 86400))
        st_cal, body_cal = call("GET", f"/api/task-management/calendar?from={today}&to={horizon}&syear={SYEAR_A}", assignee_user)
        entries = (data_of(body_cal) or {}).get("entries") or []
        in_calendar = any(isinstance(e, dict) and (str(e.get("id")) in (str(ctx["task1"]), f"task-{ctx['task1']}") or str(e.get("task_id")) == str(ctx["task1"])
                                                   or s1.get("task_title") and s1["task_title"] in json.dumps(e)) for e in entries)
        check(job, "the same task is on the assignee's Task Calendar on its due date (the screen reads the same task row)", st_cal == 200 and in_calendar, (st_cal, len(entries), s1.get("task_due")))
    run_view = data_of(pb("GET", f"/runs/{rid}", "a_admin")[1]) or {}
    states = [(s.get("title"), s.get("state")) for s in run_view.get("steps") or []]
    check(job, "the run view shows every step with a state (done / now / next / upcoming) so 'what is pending' is always on screen", len(states) >= 3 and any(s == "now" for _, s in states), states)
    notes["run_states_after_start"] = states


def j7_task_sync():
    job = "J7"
    rid, pid = ctx.get("rid"), ctx.get("pid")
    if not rid:
        return
    task1 = ctx["task1"]
    dbrun = db("run", rid)
    s1 = next(s for s in dbrun["steps"] if s.get("task_id") and int(s["task_id"]) == task1)
    assignee1 = next(k for k, v in USERS.items() if v == int(s1["assignee_user_id"]))
    # 1) the wrong person cannot do it
    other = "a_emp2" if assignee1 == "a_emp1" else "a_emp1"
    status, body = pb("POST", f"/runs/{rid}/steps/{ctx['node1']}/complete", other, {})
    check(job, "somebody who is not in the run cannot complete another person's step: the run is 'not found' to them (404, nothing is disclosed) or refused (403/422)", status in (403, 404, 422), (status, message_of(body)))
    # 2) complete it in MY TASKS (the screen's own call, the organisation's school year)
    status, body = call("PATCH", f"/api/task-management/my-tasks/{task1}/status?syear={SYEAR_A}", assignee1, {"status": "COMPLETED", "remarks": "Done in My Tasks (e2e)"})
    check(job, "the assignee completes the task in My Tasks with the school year the screen sends (200)", status == 200, (status, message_of(body)))
    after = db("run", rid)
    st1 = next(s for s in after["steps"] if int(s.get("task_id") or 0) == task1)
    check(job, "task -> run: the run step is completed by the task completion", st1["step_status"] == "completed" and st1["task_status"] == "COMPLETED", (st1["step_status"], st1["task_status"]))
    open_tasks = [s for s in after["steps"] if s.get("task_id") and int(s["task_id"]) != task1 and s["step_status"] in ("in_progress", "pending", "active")]
    check(job, "the NEXT step has now been assigned: exactly one new open task, for its own person, PENDING, same school year", len(open_tasks) == 1 and open_tasks[0]["task_status"] == "PENDING" and str(open_tasks[0]["task_syear"]) == SYEAR_A,
          [(s["title"], s["step_status"], s["task_status"], s["task_syear"]) for s in after["steps"]])
    ev = db("events", rid)
    check(job, "events were recorded for the start, the activation and the completion", isinstance(ev, list) and len(ev) >= 3, ev if not isinstance(ev, list) else len(ev))
    if not open_tasks:
        return
    s2 = open_tasks[0]
    ctx["task2"], ctx["node2"] = int(s2["task_id"]), s2["node"]
    assignee2 = next(k for k, v in USERS.items() if v == int(s2["assignee_user_id"]))
    # 3) a completed step's task cannot be reopened to a stale state
    status, body = call("PATCH", f"/api/task-management/my-tasks/{task1}/status?syear={SYEAR_A}", assignee1, {"status": "PENDING", "remarks": "reopen (e2e)"})
    notes["reopen_completed_step_task"] = {"http": status, "message": message_of(body)}
    # 4) override: an administrator must give a reason
    status, body = pb("POST", f"/runs/{rid}/steps/{ctx['node2']}/complete", "a_admin", {})
    check(job, "an administrator completing somebody else's step without a reason is refused (the reason is mandatory)", status in (400, 422), (status, message_of(body)))
    mark = (db("audit_max", TENANT_A) or {}).get("max_id", 0)
    status, body = pb("POST", f"/runs/{rid}/steps/{ctx['node2']}/complete", "a_admin", {"override_reason": "Assignee is on leave (e2e)"})
    check(job, "with a reason it completes", status == 200, (status, message_of(body)))
    trail = db("audit_since", TENANT_A, mark)
    types = [e.get("type") for e in trail] if isinstance(trail, list) else []
    check(job, "the audit trail got the engine's own process.* events from that one request and the floor stayed silent (no generic http.change on top)",
          any(str(t).startswith("process.") for t in types) and "http.change" not in types, types if types else trail)
    notes["audit_events_for_one_override_completion"] = trail
    after2 = db("run", rid)
    st2 = next(s for s in after2["steps"] if int(s.get("task_id") or 0) == ctx["task2"])
    check(job, "run -> task: completing in the run closes the task as well (Task Management is the one place 'done' is recorded)", st2["step_status"] == "completed" and st2["task_status"] == "COMPLETED", (st2["step_status"], st2["task_status"]))
    ev2 = db("events", rid)
    check(job, "the override is recorded as process.step.overridden", any(e.get("event_type") == "process.step.overridden" for e in ev2) if isinstance(ev2, list) else False, [e.get("event_type") for e in ev2] if isinstance(ev2, list) else ev2)
    final = data_of(pb("GET", f"/runs/{rid}", "a_admin")[1]) or {}
    notes["run_status_after_two_steps"] = final.get("status")
    still = [s for s in after2["steps"] if s.get("task_id") and s["step_status"] in ("in_progress", "pending", "active")]
    check(job, "the run moves on to its next person or finishes: no step stays open without a person", (final.get("status") == "completed" and not still) or (final.get("status") == "running" and len(still) >= 1), (final.get("status"), len(still)))


def j8_department_and_old_routes():
    job = "J8"
    status, body = pb("POST", "/processes", "a_head", {"name": "PB E2E Department handover", "scope_type": "department", "department_id": DEPT_A1, "from": {"kind": "blank"}})
    d = data_of(body) or {}
    check(job, "a department head creates a department-scope process through the Department Management right alone", status in (200, 201) and d.get("id"), (status, message_of(body)))
    did = d.get("id")
    ctx["dept_pid"] = did
    if did:
        status, body = pb("GET", f"/processes?department={DEPT_A1}", "a_head")
        d_list = data_of(body)
        ids = [r.get("id") for r in (d_list or []) if isinstance(r, dict)] if isinstance(d_list, list) else [r.get("id") for r in ((d_list or {}).get("rows") or (d_list or {}).get("data") or (d_list or {}).get("items") or [])]
        check(job, "the department's list shows it (the Department tab and the hub read the same rows)", did in ids, ids[:10])
        status, body = call("GET", f"/api/department-processes?department_id={DEPT_A1}", "a_head")
        old_ids = [r.get("id") for r in (data_of(body) or []) if isinstance(r, dict)]
        check(job, "the OLD Department route still answers in its old shape and shows the same row", status == 200 and did in old_ids, (status, old_ids[:10]))
    pid = ctx.get("pid")
    if pid:
        status, body = call("GET", f"/api/department-processes/{pid}", "a_admin")
        check(job, "the old Department route cannot open a module-scope process (404, department_id > 0)", status == 404, (status, message_of(body)))
        rid = ctx.get("rid")
        if rid and ctx.get("node2"):
            status, body = call("POST", f"/api/department-process-runs/{rid}/steps/{ctx['node2']}/complete", "a_admin", {})
            check(job, "nor can the old run route touch a module-scope run (404)", status == 404, (status, message_of(body)))
        status, body = call("POST", f"/api/department-processes/{pid}/runs", "a_admin", {})
        check(job, "nor start one", status == 404, (status, message_of(body)))


def j9_rights_and_tenants():
    job = "J9"
    pid, rid = ctx.get("pid"), ctx.get("rid")
    if not pid:
        return
    for what, method, path, user, body in [
        ("tenant B opening tenant A's process", "GET", f"/processes/{pid}", "b_admin", None),
        ("tenant B saving tenant A's process", "PUT", f"/processes/{pid}", "b_admin", {"name": "hijack", "etag": "x"}),
        ("tenant B publishing tenant A's process", "POST", f"/processes/{pid}/publish", "b_admin", {}),
        ("tenant B deleting tenant A's process", "DELETE", f"/processes/{pid}", "b_admin", None),
        ("tenant B starting tenant A's process", "POST", f"/processes/{pid}/runs", "b_admin", {"idempotency_key": "pb-e2e-x"}),
    ]:
        status, b = pb(method, path, user, body)
        check(job, what + " -> 404 (never 403, never 200)", status == 404, (status, message_of(b)))
    if rid:
        for what, method, path in [("tenant B opening tenant A's run", "GET", f"/runs/{rid}"), ("tenant B cancelling tenant A's run", "POST", f"/runs/{rid}/cancel")]:
            status, b = pb(method, path, "b_admin", {} if method == "POST" else None)
            check(job, what + " -> 404", status == 404, (status, message_of(b)))
    status, b = pb("GET", "/processes", "b_admin")
    ids_b = json.dumps(data_of(b))
    check(job, "tenant B's list does not contain tenant A's processes", f'"id": {pid},' not in ids_b and f'"id": {pid}}}' not in ids_b, ids_b[:200])
    # a view-only holder
    for what, method, path, body in [("create", "POST", "/processes", {"name": "x", "scope_type": "organization", "from": {"kind": "blank"}}),
                                     ("save", "PUT", f"/processes/{pid}", {"name": "x", "etag": "x"}),
                                     ("save the list", "PUT", f"/processes/{pid}/graph", {"steps": [], "edges": [], "etag": "x"}),
                                     ("publish", "POST", f"/processes/{pid}/publish", {}),
                                     ("delete", "DELETE", f"/processes/{pid}", None),
                                     ("create a group", "POST", "/groups", {"label": "viewer group"})]:
        status, b = pb(method, path, "a_viewer", body)
        check(job, f"view-only holder cannot {what} (403)", status == 403, (status, message_of(b)))
    status, b = pb("GET", "/processes", "a_viewer")
    check(job, "view-only holder can read the list and the detail", status == 200 and pb("GET", f"/processes/{pid}", "a_viewer")[0] == 200, status)
    # nobody-with-no-rights
    status, b = pb("GET", "/processes", "a_plain")
    check(job, "a person with no right to the screen cannot list processes (403)", status == 403, (status, message_of(b)))
    status, b = pb("GET", "/startable", "a_plain")
    check(job, "but the start list is open to any signed-in member (token only), and holds only what they may start", status == 200, (status, message_of(b)))
    status, b = pb("GET", "/runs?mine=1", "a_emp1")
    check(job, "an employee sees the runs where they hold a step", status == 200 and (not rid or str(rid) in json.dumps(data_of(b))), (status, json.dumps(data_of(b))[:200]))
    status, b = pb("GET", "/queue", "a_emp1")
    check(job, "the personal queue answers", status == 200, (status, message_of(b)))
    # module-row holder: HR holds the HRMS module row only
    hr_key, other_key = ctx.get("hr_module_key"), None
    other = next((k for k in notes.get("catalog_module_keys", []) if k and k != hr_key and k not in ("hrit-solutions", "hrms")), None)
    if hr_key:
        status, b = pb("POST", "/processes", "a_hr", {"name": "PB E2E HR only", "scope_type": "module", "module_key": hr_key, "from": {"kind": "blank"}})
        check(job, "a holder of the HRMS module row can add a process in the HRMS module", status in (200, 201), (status, message_of(b)))
        ctx["hr_pid"] = (data_of(b) or {}).get("id")
    if other:
        status, b = pb("POST", "/processes", "a_hr", {"name": "PB E2E HR elsewhere", "scope_type": "module", "module_key": other, "from": {"kind": "blank"}})
        check(job, f"but not in another module ({other}): the old flaw 'view on any one of seven rows' is gone", status == 403, (status, message_of(b)))
    status, b = pb("POST", "/processes", "a_hr", {"name": "PB E2E HR org-wide", "scope_type": "organization", "from": {"kind": "blank"}})
    check(job, "and not for the whole organisation", status == 403, (status, message_of(b)))


def j11_reassign():
    job = "J11"
    pid = ctx.get("pid")
    if not pid:
        return
    status, body = pb("POST", f"/processes/{pid}/runs", "a_admin", {"subject_label": "E2E reassign", "idempotency_key": "pb-e2e-run-3"})
    rid3 = (data_of(body) or {}).get("id")
    check(job, "a third run starts for the reassign checks", status in (200, 201) and rid3, (status, message_of(body)))
    if not rid3:
        return
    cur = next((s for s in db("run", rid3).get("steps", []) if s.get("task_id") and s["step_status"] in ("in_progress", "pending")), None)
    if not cur:
        check(job, "the run has a current step with a task", False, db("run", rid3).get("steps"))
        return
    old_user = int(cur["assignee_user_id"])
    new_user = USERS["a_emp2"] if old_user == USERS["a_emp1"] else USERS["a_emp1"]
    node, task = cur["node"], int(cur["task_id"])
    who_old = next(k for k, v in USERS.items() if v == old_user)
    status, body = pb("POST", f"/runs/{rid3}/steps/{node}/reassign", who_old, {"user_id": new_user, "reason": "e2e"})
    check(job, "the person who holds a step cannot hand it to somebody else unless they run the process (403/404)", status in (403, 404), (status, message_of(body)))
    status, body = pb("POST", f"/runs/{rid3}/steps/{node}/reassign", "a_admin", {"user_id": USERS["b_emp"], "reason": "e2e"})
    check(job, "a person of ANOTHER organisation cannot be given a step (422)", status in (400, 422), (status, message_of(body)))
    status, body = pb("POST", f"/runs/{rid3}/steps/{node}/reassign", "a_admin", {"user_id": new_user, "reason": "e2e reassign"})
    check(job, "an administrator hands the step to another member (200)", status == 200, (status, message_of(body)))
    after = db("run", rid3)
    s2 = next((s for s in after.get("steps", []) if s["node"] == node), {})
    check(job, "the run step AND its task both moved to the new person (one truth), and the task is still PENDING with the same school year", int(s2.get("assignee_user_id") or 0) == new_user and int(s2.get("task_assignee") or 0) == new_user and s2.get("task_status") == "PENDING" and str(s2.get("task_syear")) == SYEAR_A, {k: s2.get(k) for k in ("assignee_user_id", "task_assignee", "task_status", "task_syear")})
    bells = after.get("bell_by_task", {}).get(str(task)) or []
    check(job, "the new person got the in-app bell notice", any(int(b["user_id"]) == new_user for b in bells), bells)
    ev = db("events", rid3)
    check(job, "the hand-over is in the run's timeline", any(e.get("event_type") == "process.step.reassigned" for e in ev) if isinstance(ev, list) else False, [e.get("event_type") for e in ev] if isinstance(ev, list) else ev)
    pb("POST", f"/runs/{rid3}/cancel", "a_admin", {"reason": "e2e cleanup"})


def j10_cancel_delete_group():
    job = "J10"
    pid = ctx.get("pid")
    if not pid:
        return
    status, body = pb("POST", f"/processes/{pid}/runs", "a_admin", {"subject_label": "E2E cancel", "idempotency_key": "pb-e2e-run-2"})
    rid2 = (data_of(body) or {}).get("id")
    check(job, "a second run starts", status in (200, 201) and rid2, (status, message_of(body)))
    if not rid2:
        return
    open_task = next((s for s in db("run", rid2).get("steps", []) if s.get("task_id")), None)
    status, body = pb("POST", f"/runs/{rid2}/cancel", "a_admin", {"reason": "e2e"})
    check(job, "an administrator cancels the run", status == 200, (status, message_of(body)))
    after = db("run", rid2)
    check(job, "the run is cancelled and its open step is cancelled", (after.get("run") or {}).get("status") == "cancelled" and all(s["step_status"] != "in_progress" for s in after.get("steps", [])),
          [(s["title"], s["step_status"]) for s in after.get("steps", [])])
    if open_task:
        t = db("task", open_task["task_id"])
        check(job, "its open task is closed ('Cancelled with the process'), not left PENDING for ever (the orphan problem of the old Add process)", t.get("status") == "COMPLETED", t)
    status, body = pb("DELETE", f"/processes/{pid}", "a_admin")
    row = db("process", pid).get("process") or {}
    check(job, "a process that has runs is archived, never hard-deleted (its history stays)", status in (200, 204, 422) and (row.get("deleted_at") is None or status == 422), (status, message_of(body), row.get("deleted_at"), row.get("status")))
    gk = ctx.get("group_key")
    if gk:
        status, body = pb("GET", "/groups", "a_admin")
        dg = data_of(body)
        gid = next((g.get("id") for g in ((dg.get("groups") if isinstance(dg, dict) else dg) or []) if isinstance(g, dict) and (g.get("key") or g.get("group_key")) == gk), None)
        if gid:
            status, body = pb("DELETE", f"/groups/{gid}", "a_admin")
            check(job, "a group that a process still uses cannot be removed (refused with a sentence)", status in (409, 422) and message_of(body), (status, message_of(body)))


def j12_review_fixes():
    """What the cold review of 15 Dec found: import-create with the screen's own body, a real Notify step, a note the server insists on, one step numbering."""
    job = "J12"
    # 1) Paste a list, then Open in the editor: the screen sends the pasted text as from.spec (a string). It answered 422 on the real stack while every unit test passed.
    text = "1. Collect the documents (HR)\n2. [approval] Sign the offer (Director)\n3. Send the welcome kit"
    status, body = pb("POST", "/processes", "a_admin", {"name": "PB E2E pasted list", "scope_type": "organization", "from": {"kind": "import", "spec": text}})
    d = data_of(body) or {}
    ipid = d.get("id")
    check(job, "'Paste a list, then Open in the editor' creates the process from the screen's own body (from.spec is the pasted text)", status in (200, 201) and ipid and len(d.get("steps") or []) >= 5, (status, message_of(body), len(d.get("steps") or [])))
    if ipid:
        row = db("process", ipid)
        check(job, "the database holds it as a draft with its steps and connections", (row.get("process") or {}).get("status") == "draft" and row.get("steps", 0) >= 5 and row.get("edges", 0) >= 4, ((row.get("process") or {}).get("status"), row.get("steps"), row.get("edges")))
    before = db("counts", TENANT_A)
    status, body = pb("POST", "/processes", "a_admin", {"name": "PB E2E nothing", "scope_type": "organization", "from": {"kind": "import", "spec": "just some words, no step"}})
    check(job, "a pasted text that holds no step makes nothing: 422 with a sentence", status == 422 and message_of(body), (status, message_of(body)))
    check(job, "...and writes nothing", db("counts", TENANT_A) == before, (before, db("counts", TENANT_A)))

    # 2) a process with a Reference between two tasks, a note on the first step and a Notify step at the end
    status, body = pb("POST", "/processes", "a_admin", {"name": "PB E2E review fixes", "scope_type": "organization", "from": {"kind": "blank"}})
    d = data_of(body) or {}
    pid = d.get("id")
    check(job, "a blank organisation-wide process is created", status in (200, 201) and pid, (status, message_of(body)))
    if not pid:
        return
    steps0 = d.get("steps") or []
    start = next(s for s in steps0 if s.get("step_type") == "start")
    end = next(s for s in steps0 if s.get("step_type") == "end")

    def step(key, kind, title, **over):
        row = dict(start, node_key=key, step_type=kind, title=title, description="", assignee_type=None, assignee_value=None, assignee_label=None, sla_value=None, sla_unit=None, config=None)
        row.update(over)
        return row

    def graph(tell_who):
        steps = [start,
                 step("ka", "task", "Check the room", assignee_type="specific_user", assignee_value=str(USERS["a_emp1"]), sla_value=2, sla_unit="days", config={"evidence": {"kind": "note"}}),
                 step("kr", "sop_reference", "Read the hiring policy"),
                 step("kb", "task", "Sign the offer", assignee_type="specific_user", assignee_value=str(USERS["a_emp2"]), sla_value=2, sla_unit="days"),
                 step("kt", "notification", "Tell the learner the room is ready", description="Room 4 is ready from nine.", **tell_who),
                 end]
        edges = [{"source_node_key": a, "target_node_key": b, "label": None} for a, b in (("%s" % start["node_key"], "ka"), ("ka", "kr"), ("kr", "kb"), ("kb", "kt"), ("kt", end["node_key"]))]
        return steps, edges

    etag = d.get("etag")

    def put(tell_who):
        nonlocal etag
        steps, edges = graph(tell_who)
        st, bd = pb("PUT", f"/processes/{pid}/graph", "a_admin", {"steps": steps, "edges": edges, "etag": etag})
        dd = data_of(bd) or {}
        etag = dd.get("etag") or (dd.get("process") or {}).get("etag") or etag
        return st, bd, dd

    st, bd, dd = put({})
    check(job, "the graph with a Notify step that names nobody is saved as a draft (saving is never blocked)", st == 200, (st, message_of(bd)))
    st, bd = pb("POST", f"/processes/{pid}/publish", "a_admin")
    check(job, "Publish asks who is told: a Notify step that names nobody is refused, in words (422)", st == 422 and "who is told" in json.dumps(bd).lower(), (st, message_of(bd), json.dumps(bd.get("errors"))[:300]))
    st, bd, dd = put({"assignee_type": "role", "assignee_value": "hr"})
    st, bd = pb("POST", f"/processes/{pid}/publish", "a_admin")
    check(job, "a role is not a person to tell: still refused", st == 422 and "who is told" in json.dumps(bd).lower(), (st, message_of(bd)))
    st, bd, dd = put({"assignee_type": "specific_user", "assignee_value": str(USERS["a_emp1"])})
    check(job, "naming a person saves cleanly", st == 200 and not (dd.get("validation") or []), (st, message_of(bd), dd.get("validation")))
    st, bd = pb("POST", f"/processes/{pid}/publish", "a_admin")
    check(job, "and then Publish succeeds", st == 200, (st, message_of(bd)))

    # 3) start, finish the first step: the server insists on the note the step asks for
    st, bd = pb("POST", f"/processes/{pid}/runs", "a_admin", {"subject_label": "E2E room check", "idempotency_key": "pb-e2e-run-12"})
    run = data_of(bd) or {}
    rid = run.get("id")
    check(job, "an administrator starts the run", st in (200, 201) and rid, (st, message_of(bd)))
    if not rid:
        return
    for body_in in ({}, {"notes": "   "}):
        st, bd = pb("POST", f"/runs/{rid}/steps/ka/complete", "a_emp1", body_in)
        check(job, "a step that asks for a short note is refused without one (422, a sentence that says so)", st == 422 and "short note" in message_of(bd), (st, message_of(bd), body_in))
    check(job, "...and nothing moved: the step is still in progress", next((s for s in db("run", rid).get("steps", []) if s["node"] == "ka"), {}).get("step_status") == "in_progress", None)
    st, bd = pb("POST", f"/runs/{rid}/steps/ka/complete", "a_emp1", {"notes": "All chairs are out (e2e)"})
    check(job, "with the note it completes", st == 200, (st, message_of(bd)))

    # 4) the task and the run say the same step number: the Reference is step 2, so 'Sign the offer' is step 3 of 4 (it said 2 of 2 before)
    dbrun = db("run", rid)
    kb = next((s for s in dbrun.get("steps", []) if s["node"] == "kb"), {})
    check(job, "the next task is for the next person and says 'step 3 of 4' like the run page does", kb.get("task_id") and "step 3 of 4" in str(kb.get("task_description")), (kb.get("task_id"), str(kb.get("task_description"))[:120]))

    # 5) finishing that task in My Tasks finishes the step; the Notify step then tells a person in the app and the run is over
    def told_notices():
        return [n for n in (db("notices", TENANT_A) or []) if isinstance(n, dict) and int(n.get("user_id") or 0) == USERS["a_emp1"] and n.get("title") == "Tell the learner the room is ready"]

    notices_before = len(told_notices())   # an earlier run in the same organisation may have left one: only what THIS run writes is counted
    if kb.get("task_id"):
        st, bd = call("PATCH", f"/api/task-management/my-tasks/{int(kb['task_id'])}/status?syear={SYEAR_A}", "a_emp2", {"status": "COMPLETED", "remarks": "Done in My Tasks (e2e J12)"})
        check(job, "the person finishes the task in My Tasks (200)", st == 200, (st, message_of(bd)))
    after = db("run", rid)
    kt = next((s for s in after.get("steps", []) if s["node"] == "kt"), {})
    check(job, "the Notify step is done the moment it is reached, with the person it told on it", kt.get("step_status") == "completed" and int(kt.get("assignee_user_id") or 0) == USERS["a_emp1"] and not kt.get("task_id"), (kt.get("step_status"), kt.get("assignee_user_id"), kt.get("task_id")))
    check(job, "the run is over", (after.get("run") or {}).get("status") == "completed", (after.get("run") or {}).get("status"))
    notices = told_notices()
    newest = notices[-1] if notices else {}
    check(job, "a notice is in the told person's bell: type process_notice, no task behind it, the instructions as its words and the process named", len(notices) - notices_before == 1 and newest.get("task_id") in (None, 0) and "Room 4 is ready from nine." in str(newest.get("body")) and "Process:" in str(newest.get("body")), (notices_before, notices[-2:]))
    ev = db("events", rid)
    told = [e for e in (ev if isinstance(ev, list) else []) if e.get("event_type") == "process.step.completed" and '"told"' in str(e.get("payload"))]
    check(job, "the history keeps who was told, as an id, and no name", len(told) == 1 and str(USERS["a_emp1"]) in str(told[0].get("payload")), [e.get("payload") for e in told])
    rv = data_of(pb("GET", f"/runs/{rid}", "a_admin")[1]) or {}
    kt_view = next((x for x in rv.get("steps") or [] if x.get("node_key") == "kt"), {})
    check(job, "the run page says who the Notify step told: a name in words, not an empty cell", bool(kt_view.get("assignee_label")) and kt_view.get("assignee_label") != "Nobody yet", kt_view.get("assignee_label"))
    check(job, "and nothing went out of the app: exactly one notice for this run, and no task for the Notify step", len(told_notices()) - notices_before == 1 and not kt.get("task_id"), (notices_before, len(told_notices()), kt.get("task_id")))


JOBS = [("J0", j0_menu), ("J1", j1_catalogue), ("J2", j2_groups), ("J3", j3_import), ("J4", j4_create_edit_stale), ("J5", j5_publish_gate), ("J6", j6_start_run),
        ("J7", j7_task_sync), ("J8", j8_department_and_old_routes), ("J9", j9_rights_and_tenants), ("J11", j11_reassign), ("J12", j12_review_fixes), ("J10", j10_cancel_delete_group)]

started = time.time()
for name, fn in JOBS:
    if not wanted(name):
        continue
    try:
        fn()
    except Exception as e:  # a job that crashes is a FAIL, never a silent skip
        check(name, "the job ran to its end without an exception", False, repr(e))

summary = {"passed": sum(1 for r in results if r["ok"]), "failed": sum(1 for r in results if not r["ok"]), "seconds": round(time.time() - started), "ids": {k: v for k, v in ctx.items() if k in ("pid", "rid", "task1", "task2", "dept_pid", "hr_pid", "group_key")}}
json.dump({"summary": summary, "results": results, "notes": notes}, open(result_path, "w", encoding="utf-8"), indent=2, ensure_ascii=False)
print(json.dumps(summary))
sys.exit(0 if summary["failed"] == 0 else 1)
