"""A short runtime check of the INTEGRATED back end (the remote tip of Milan-2 with my commits on it) against the local clone: the endpoints the real-browser run used, through the real routes and middleware.
Prints statuses and a few facts, never a token or a secret."""
import json
import sys

sys.path.insert(0, "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke")
import sapi  # noqa: E402

st = json.load(open(sapi.SMOKE + "/smoke_state.json"))
past = st["interviews"]["past"]
alpha = st["apps"]["alpha"]
ok = True


def check(label, cond, extra=""):
    global ok
    ok = ok and bool(cond)
    print(("PASS " if cond else "FAIL ") + label + (" | " + extra if extra else ""))


code, res = sapi.pub("POST", "api/interview-guest/open", {"access_id": "IV-NOSUCHID", "passcode": "AAAA-BBBB"})
check("guest door: made-up ID gets the one refusal (403)", code == 403 and "did not work" in json.dumps(res), f"HTTP {code}")

code, res = sapi.pub("GET", "api/me/talent/interviews")
check("my interviews without a token is 401", code == 401, f"HTTP {code}")

code, res = sapi.call("admin", "GET", "api/talent/assessment/blueprints")
rows = (res.get("data") or []) if isinstance(res, dict) else []
check("templates list answers 200 with the two tests (the sector fix)", code == 200 and len(rows) == 2, f"HTTP {code}, {len(rows)} tests, sectors {[r.get('sector') for r in rows]}")
check("'sittings' counts different candidates (test 1 = 4: Alpha, Bravo, Charlie, Delta)", rows and rows[0].get("sittings") == 4, f"test 1 sittings = {rows[0].get('sittings') if rows else None}")

code, res = sapi.call("admin", "GET", f"api/talent/applications/{alpha}/report")
data = (res.get("data") or {}) if isinstance(res, dict) else {}
rounds = ((data.get("assessment") or {}).get("rounds")) or []
check("HR report of Alpha: two rounds, verdict advance", code == 200 and len(rounds) == 2 and (data.get("verdict") or {}).get("value") == "advance", f"HTTP {code}, rounds {len(rounds)}, verdict {(data.get('verdict') or {}).get('value')}")

code, res = sapi.call("admin", "GET", "api/interview-details")
rows = (res.get("data") or []) if isinstance(res, dict) else []
names = {r.get("id"): r.get("candidate_name") for r in rows}
check("interview list names the candidates", code == 200 and names.get(past) == "Smoke Alpha", f"HTTP {code}, interview {past} -> {names.get(past)}")

code, res = sapi.call("employee", "GET", "api/me/talent/interviews")
check("employee's list answers 200", code == 200, f"HTTP {code}, total {(res.get('data') or {}).get('total') if isinstance(res, dict) else None}")

code, res = sapi.call("employee", "GET", f"api/me/talent/interviews/{past}")
panel = (((res.get("data") or {}).get("interview") or {}).get("panel")) if isinstance(res, dict) else None
check("employee's brief lists the guests on the panel", code == 200 and panel and any(p["name"].startswith("Guest") for p in panel), f"HTTP {code}, panel {[p['name'] for p in panel] if panel else None}")

code, res = sapi.call("employee", "POST", f"api/interview-schedules/{past}/participants/3/access", {})
check("an employee cannot read a passcode (403)", code == 403, f"HTTP {code}")

print("\nALL PASSED" if ok else "\nSOMETHING FAILED")
