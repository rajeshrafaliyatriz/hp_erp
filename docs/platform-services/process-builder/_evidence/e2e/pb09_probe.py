"""
PB-09 probe (15 Dec 2026): are the tasks a process raises visible in My Tasks?

Runs against the DEV back end the lead started on 127.0.0.1:8050 and the two sentinel organisations (99401 / 99402), both on school year 2025 — the way tenant 6 runs.
It uses the OLD Add Process API exactly as the old screen did (create, then publish with a person for each task), then asks My Tasks as the assignee, once with the school
year the login hands the front end (2025) and once with the calendar year (2026).

    python -I pb09_probe.py <session-file.json outside the repo>

The session file holds Sanctum tokens: it is read, never printed, and never copied into the repository.
"""
import json
import sys
import urllib.error
import urllib.request

BASE = "http://127.0.0.1:8050"
sess = json.load(open(sys.argv[1], encoding="utf-8"))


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


out = {}
text = "Objective: PB-09 probe\n1. Raise the IT equipment request (IT)\n2. Confirm the signed contract is filed (HR)\n"
emp1, emp2 = sess["a_emp1"]["user_id"], sess["a_emp2"]["user_id"]

status, body = call("POST", "/api/platform/process", "a_admin", {"name": "PB-09 probe", "module": "hrms", "source_text": text})
out["create"] = {"http": status, "ok": body.get("success"), "message": body.get("message")}
process_id = (body.get("data") or {}).get("id")

status, body = call("POST", f"/api/platform/process/{process_id}/publish", "a_admin", {"assignments": {"step-1": emp1, "step-2": emp2}})
out["publish"] = {"http": status, "created": len((body.get("data") or {}).get("created", [])), "problems": (body.get("data") or {}).get("problems"), "message": body.get("message")}

for year in ("2025", "2026"):
    status, body = call("GET", f"/api/task-management/my-tasks?syear={year}", "a_emp1")
    rows = (body.get("data") or {}).get("tasks") if isinstance(body.get("data"), dict) else body.get("data")
    titles = [r.get("title") or r.get("task_title") for r in (rows or [])] if isinstance(rows, list) else rows
    out[f"my_tasks_as_emp1_syear_{year}"] = {"http": status, "count": len(titles) if isinstance(titles, list) else None, "titles": titles if isinstance(titles, list) else str(body)[:200]}

print(json.dumps(out, indent=2))
