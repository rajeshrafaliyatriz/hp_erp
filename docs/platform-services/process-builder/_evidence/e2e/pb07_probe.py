"""
PB-07 probe (15 Dec 2026): does a Department process run keep its tasks in step with Task Management?

Runs against the DEV back end on 127.0.0.1:8050 and the sentinel organisation 99401 (school year 2025), through the OLD Department routes exactly as the old screen used them
(create from the onboarding template, publish, start a run), BEFORE Track A changes the engine:

  A. complete the step in the run (as the department head): is the step's task completed too?
  B. complete the TASK in My Tasks (as the department head, with the task's own school year): does the run step move?

    python -I pb07_probe.py <session-file.json outside the repository>

The session file holds Sanctum tokens: read, never printed, never copied into the repository.
"""
import json
import sys
import urllib.error
import urllib.request

BASE = "http://127.0.0.1:8050"
sess = json.load(open(sys.argv[1], encoding="utf-8"))
DEPT_A1 = 2336          # PB Dept A1, headed by a_head (sentinel seed)


def call(method, path, user, body=None):
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(
        BASE + path, method=method, data=data,
        headers={"Authorization": "Bearer " + sess[user]["token"], "Content-Type": "application/json", "Accept": "application/json"},
    )
    try:
        with urllib.request.urlopen(req, timeout=120) as r:
            return r.status, json.loads(r.read() or b"{}")
    except urllib.error.HTTPError as e:
        raw = e.read() or b"{}"
        try:
            return e.code, json.loads(raw)
        except ValueError:
            return e.code, {"raw": raw[:200].decode("utf-8", "replace")}


def steps_of(run_id):
    status, body = call("GET", f"/api/department-process-runs/{run_id}", "a_admin")
    data = body.get("data") or {}
    return [{"node": s["step_node_key"], "title": s["step_title_snapshot"], "type": s["step_type_snapshot"], "status": s["status"], "task_id": s.get("task_id"),
             "assignee": s.get("assignee_user_id")} for s in data.get("steps", [])], data.get("status")


out = {}
status, body = call("POST", "/api/department-processes", "a_admin", {"department_id": DEPT_A1, "name": "PB-07 probe", "category": "onboarding", "template_key": "onboarding"})
process_id = (body.get("data") or {}).get("id")
out["create"] = {"http": status, "process_id": process_id}
status, body = call("POST", f"/api/department-processes/{process_id}/publish", "a_admin", {})
out["publish"] = {"http": status, "message": body.get("message")}

# A. complete the step IN THE RUN
status, body = call("POST", f"/api/department-processes/{process_id}/runs", "a_admin", {})
run_a = (body.get("data") or {}).get("id")
steps, run_status = steps_of(run_a)
current = [s for s in steps if s["status"] == "in_progress" and s["task_id"]]
out["A_start"] = {"http": status, "run_id": run_a, "run_status": run_status, "steps": steps}
if current:
    node = current[0]["node"]
    status, body = call("POST", f"/api/department-process-runs/{run_a}/steps/{node}/complete", "a_head", {})
    out["A_complete_in_run"] = {"http": status, "message": body.get("message"), "step_task_id": current[0]["task_id"], "assignee": current[0]["assignee"]}
    out["A_steps_after"] = steps_of(run_a)[0]

# B. complete the TASK in My Tasks (the task's own school year is 2026: it was written with the calendar year)
status, body = call("POST", f"/api/department-processes/{process_id}/runs", "a_admin", {})
run_b = (body.get("data") or {}).get("id")
steps, run_status = steps_of(run_b)
current = [s for s in steps if s["status"] == "in_progress" and s["task_id"]]
out["B_start"] = {"http": status, "run_id": run_b, "steps": steps}
if current:
    task_id = current[0]["task_id"]
    status, body = call("PATCH", f"/api/task-management/my-tasks/{task_id}/status?syear=2026", "a_head", {"status": "COMPLETED", "remarks": "Done in My Tasks (PB-07 probe)"})
    out["B_complete_task_in_my_tasks_syear_2026"] = {"http": status, "message": body.get("message"), "task_id": task_id}
    status2, body2 = call("PATCH", f"/api/task-management/my-tasks/{task_id}/status?syear=2025", "a_head", {"status": "COMPLETED", "remarks": "Done in My Tasks (PB-07 probe)"})
    out["B_complete_task_in_my_tasks_syear_2025_the_year_the_screen_sends"] = {"http": status2, "message": body2.get("message")}
    out["B_steps_after"] = steps_of(run_b)[0]

print(json.dumps(out, indent=2))
