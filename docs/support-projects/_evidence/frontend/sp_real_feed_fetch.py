"""
Fetches REAL answers of GET /api/task-management/gantt from a running back end (port 8070 by default) with a sentinel persona's token, and saves each answer as JSON for sp_real_feed_check.ts.
Stdlib only. Run it with `python -I`. Tokens are read from a session file outside the repository and never printed.

    python -I sp_real_feed_fetch.py --session <sp_session.json> --persona a_admin --out <dir> --name tenantA_project48 project_id=48 [include_children=1] [status[0]=PENDING] ...
    python -I sp_real_feed_fetch.py --session <c2_session.json> --persona d1_admin --out <dir> --name branch1_support project_id=52

Prints one line per request: HTTP status, seconds, the sizes of rows / dependencies / unscheduled. The back end handles one request at a time: never run two copies at once.
"""
import argparse
import json
import os
import sys
import time
import urllib.error
import urllib.parse
import urllib.request


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--session", required=True)
    ap.add_argument("--persona", required=True)
    ap.add_argument("--out", required=True)
    ap.add_argument("--name", required=True)
    ap.add_argument("--base", default="http://127.0.0.1:8070")
    ap.add_argument("params", nargs="*", help="key=value query parameters, e.g. project_id=48 include_children=1")
    args = ap.parse_args()

    session = json.load(open(args.session, encoding="utf-8"))
    who = session.get(args.persona)
    if not who or not who.get("token"):
        print(f"no token for persona {args.persona}")
        return 2
    query = {"token": who["token"], "sub_institute_id": str(who["tenant"]), "syear": str(who["syear"])}
    for item in args.params:
        key, _, value = item.partition("=")
        query[key] = value
    url = args.base + "/api/task-management/gantt?" + urllib.parse.urlencode(query)
    os.makedirs(args.out, exist_ok=True)
    started = time.time()
    try:
        with urllib.request.urlopen(urllib.request.Request(url, headers={"Accept": "application/json"}), timeout=120) as response:
            status, text = response.status, response.read().decode("utf-8")
    except urllib.error.HTTPError as error:
        status, text = error.code, error.read().decode("utf-8", errors="replace")
    seconds = time.time() - started
    path = os.path.join(args.out, args.name + ".json")
    open(path, "w", encoding="utf-8").write(text)
    try:
        data = json.loads(text).get("data") or {}
    except Exception:
        data = {}
    print(f"HTTP {status}  {seconds:.1f}s  {args.name}  rows={len(data.get('rows') or [])} dependencies={len(data.get('dependencies') or [])} unscheduled={len(data.get('unscheduled') or [])}  -> {path}")
    return 0 if status == 200 else 1


if __name__ == "__main__":
    sys.exit(main())
