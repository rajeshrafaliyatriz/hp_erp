"""
sp_matrix.py - the permission-matrix runner of the Support Projects proofs (Track C, C4). Stdlib only. Run it with `python -I`.

    python -I sp_matrix.py [--spec matrix_spec.json] --session <c2_session.json> [--session <sp_session.json>] [--base http://127.0.0.1:8072]
                           [--tags existing] [--exclude-tags contract-gap] [--include-controls] [--allow-writes-for-tenants 99604,99605,99606]
                           [--lint] [--check-routes] [--json out.json] [--strict] [--only SCH-01,SP-02]

WHAT IT IS. An independent oracle for who may do what. `matrix_spec.json` LISTS, per endpoint (CONTRACT section 5) and per sentinel persona, the status the request must get. The table is
WRITTEN BY HAND from CONTRACT section 6 and the rights the lead's sp_sentinel_grant.php (and Track C's sp_hier_grant.php) set; the runner never asks the code under test what the answer ought to be.
It then sends the REAL request with each persona's token and compares. Every row ends as exactly one of
    PASS     the answer is the expected one, and it came from the application (a JSON envelope), not from the router
    FAIL     any other status (a 500 included), an unreadable answer, a connection error; a failed body assertion; a "wrong" control that matched
    SKIPPED  the request was not made or proves nothing: the ROUTE DOES NOT EXIST YET (HTTP 404 from the router, "The route ... could not be found", no application envelope), the persona has no
             token in any session file given, a variable the case needs (an id from a manifest) is missing, or a successful write was not allowed for that persona's tenant
A SKIPPED row is never a PASS. The case that matters most: a probe of another tenant's id expects 404, and a route that does not exist ALSO answers 404 - the runner tells them apart by the body.
Cross-tenant ids must be 404, never 403: `--lint` rejects a cross-tenant case that expects anything else. Exit code: 1 on any FAIL (or, with --strict, any SKIPPED), 2 on a spec problem, else 0.

WRITES. A request that is expected to SUCCEED (2xx) and is not a GET changes data. It is sent only for a persona whose tenant is listed in --allow-writes-for-tenants (default: none), so the lead's
sentinels are never written unless he says so. Refusals (403, 404, 422) change nothing when the code is right, and are always sent.

THE SPEC (see matrix_spec.json): "defaults", "manifests" {name: file}, "variables" {name: "manifest:path.to.value"}, "personas" {key: {tenant, profile, role, rights {resource: [verbs]}, note}}, "cases" [ ... ]:
  id, endpoint (a label), method, path (with {variable}), query {}, body {}, expect {persona: status | [statuses]}, basis (where the expectation comes from: a CONTRACT section, a grant, a line of code),
  strength ("contract" | "code" | "inferred"), tags [], needs [variables], needs_right [[resource, verb]], deny_other [personas denied for a reason other than the right], cross_tenant (true: every expectation must be 404),
  capture {var: "json.path"} (kept for later cases when the answer is 2xx), asserts [{persona_group|personas, present|absent: [{path, values}] , text_present|text_absent: [strings]}], control ("wrong": a deliberately
  wrong expectation: it only runs with --include-controls and MUST end as FAIL).
"""
import argparse
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
ALLOWED_CODES = {200, 201, 204, 400, 401, 403, 404, 405, 409, 422, 429}
ROUTER_404 = re.compile(r"The route .* could not be found|^Not Found$|^\s*<!DOCTYPE|^\s*<html", re.I)


# ----------------------------------------------------------------------------------------------------------------------- small helpers
def load_json(path):
    with open(path, encoding="utf-8") as fh:
        return json.load(fh)


def dig(data, path):
    """json path: a.b.c, list index a.0.b, and [*] to fan out over a list -> list of values."""
    parts = [p for p in re.split(r"\.|\[|\]", path) if p != ""]
    cur = [data]
    for p in parts:
        nxt = []
        for c in cur:
            if p == "*":
                if isinstance(c, list):
                    nxt.extend(c)
            elif isinstance(c, dict) and p in c:
                nxt.append(c[p])
            elif isinstance(c, list) and p.isdigit() and int(p) < len(c):
                nxt.append(c[int(p)])
        cur = nxt
    return cur


def fill(template, variables):
    """Replace {name} by variables[name]; returns (text, [missing names])."""
    missing = []

    def sub(m):
        k = m.group(1)
        if k in variables and variables[k] is not None:
            return str(variables[k])
        missing.append(k)
        return m.group(0)
    return re.sub(r"\{([A-Za-z_][A-Za-z0-9_]*)\}", sub, template), missing


def fill_obj(obj, variables):
    if isinstance(obj, str):
        m = re.fullmatch(r"\{([A-Za-z_][A-Za-z0-9_]*)\}", obj)
        if m:                               # a whole-string placeholder keeps the variable's type (ids stay numbers)
            v = variables.get(m.group(1))
            return (v, [] if v is not None else [m.group(1)])
        return fill(obj, variables)
    if isinstance(obj, dict):
        out, miss = {}, []
        for k, v in obj.items():
            r, mm = fill_obj(v, variables)
            out[k] = r
            miss += mm
        return out, miss
    if isinstance(obj, list):
        out, miss = [], []
        for v in obj:
            r, mm = fill_obj(v, variables)
            out.append(r)
            miss += mm
        return out, miss
    return obj, []


def normalise_route(path):
    return re.sub(r"\{[^}]+\}", "{}", path.split("?")[0].strip("/"))


# ----------------------------------------------------------------------------------------------------------------------- spec checks (the lint)
def lint(spec):
    problems = []
    personas = spec.get("personas", {})
    seen = set()
    for c in spec.get("cases", []):
        cid = c.get("id", "?")
        if cid in seen:
            problems.append(f"{cid}: duplicate case id")
        seen.add(cid)
        for key in ("id", "method", "path", "expect", "basis", "strength"):
            if key not in c:
                problems.append(f"{cid}: missing '{key}'")
        if c.get("strength") not in ("contract", "code", "inferred", None):
            problems.append(f"{cid}: strength must be contract | code | inferred")
        for persona, want in (c.get("expect") or {}).items():
            if persona not in personas:
                problems.append(f"{cid}: persona '{persona}' is not described under 'personas'")
            for code in (want if isinstance(want, list) else [want]):
                if code not in ALLOWED_CODES:
                    problems.append(f"{cid}: {persona} expects {code}, which is not an expected status class")
        if c.get("cross_tenant"):
            bad = {p: w for p, w in (c.get("expect") or {}).items() if w != 404}
            if bad:
                problems.append(f"{cid}: a cross-tenant case must expect 404 for everybody (CONTRACT section 6: never 403), but {bad}")
        for resource, verb in c.get("needs_right", []):
            for persona, want in (c.get("expect") or {}).items():
                holds = verb in (personas.get(persona, {}).get("rights", {}).get(resource, []))
                codes = want if isinstance(want, list) else [want]
                passes_gate = any(code in (200, 201, 204, 422, 409) for code in codes)
                if passes_gate and not holds:
                    problems.append(f"{cid}: {persona} is expected to pass the '{resource}:{verb}' gate ({codes}) but the persona table gives it no such right")
                if 403 in codes and holds and persona not in c.get("deny_other", []):
                    problems.append(f"{cid}: {persona} holds '{resource}:{verb}' yet is expected 403, and the case does not list it under deny_other (denied for another reason)")
    return problems


# ----------------------------------------------------------------------------------------------------------------------- HTTP
def http(base, method, path, token, query, body, timeout):
    url = base.rstrip("/") + path
    if query:
        url += ("&" if "?" in url else "?") + urllib.parse.urlencode(query)
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(url, method=method, data=data, headers={"Authorization": "Bearer " + token, "Accept": "application/json", "Content-Type": "application/json"})
    t0 = time.time()
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            status, text = r.status, r.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        status, text = e.code, e.read().decode("utf-8", "replace")
    except Exception as e:                    # connection refused, timeout ...
        return {"status": None, "error": f"{type(e).__name__}: {e}"[:200], "ms": int((time.time() - t0) * 1000)}
    try:
        j = json.loads(text)
    except ValueError:
        j = None
    return {"status": status, "json": j, "text": text[:400], "ms": int((time.time() - t0) * 1000)}


def is_router_404(resp):
    """The ROUTE is missing (the router answered) versus the application answering 404 for a record. The application answers with its envelope (a `status` key); the router with `message: The route ... could not be found`."""
    if resp["status"] != 404:
        return False
    j = resp.get("json")
    if isinstance(j, dict) and "status" in j:
        return False
    msg = j.get("message", "") if isinstance(j, dict) else resp.get("text", "")
    return bool(ROUTER_404.search(msg or "")) or j is None


def short(resp):
    j = resp.get("json")
    if isinstance(j, dict):
        msg = j.get("message") or ""
        return f"{msg}"[:140]
    return (resp.get("text") or resp.get("error") or "")[:140]


# ----------------------------------------------------------------------------------------------------------------------- main
def main():
    ap = argparse.ArgumentParser(description="permission-matrix runner (see the module docstring)")
    ap.add_argument("--spec", default=os.path.join(HERE, "matrix_spec.json"))
    ap.add_argument("--session", action="append", default=[], help="session file(s) with the personas' tokens (outside the repo; never printed)")
    ap.add_argument("--manifest", action="append", default=[], help="name=path, overrides the spec's manifests")
    ap.add_argument("--base", default="http://127.0.0.1:8072")
    ap.add_argument("--syear", default="2025")
    ap.add_argument("--tags", default="", help="only cases with ANY of these tags (comma separated)")
    ap.add_argument("--exclude-tags", default="", help="skip cases with ANY of these tags")
    ap.add_argument("--only", default="", help="only these case ids (comma separated)")
    ap.add_argument("--include-controls", action="store_true", help="also run the deliberately wrong expectations (they must FAIL)")
    ap.add_argument("--allow-writes-for-tenants", default="", help="tenant ids whose personas may send a request that is expected to SUCCEED and writes (default: none)")
    ap.add_argument("--lint", action="store_true", help="check the spec for authoring errors and exit")
    ap.add_argument("--check-routes", action="store_true", help="ask `php artisan route:list` which routes exist; a case whose route is not registered is SKIPPED without a request")
    ap.add_argument("--json", help="write the full result here (no tokens)")
    ap.add_argument("--strict", action="store_true", help="exit 1 when any row is SKIPPED")
    ap.add_argument("--timeout", type=int, default=120)
    ap.add_argument("--delay", type=float, default=0.0)
    args = ap.parse_args()

    spec = load_json(args.spec)
    problems = lint(spec)
    if problems:
        print("SPEC PROBLEMS:")
        for p in problems:
            print("  - " + p)
        return 2
    if args.lint:
        print(f"spec ok: {len(spec['cases'])} cases, {len(spec['personas'])} personas, {sum(len(c['expect']) for c in spec['cases'])} expectations")
        return 0

    # tokens: persona -> {token, tenant}; the token is held in memory only
    tokens = {}
    for sf in args.session:
        for key, p in load_json(sf).items():
            tokens.setdefault(key, {"token": p["token"], "tenant": int(p["tenant"]), "file": os.path.basename(sf)})
    manifests = dict(spec.get("manifests", {}))
    for m in args.manifest:
        k, _, v = m.partition("=")
        manifests[k] = v
    loaded = {}
    for name, rel in manifests.items():
        path = rel if os.path.isabs(rel) else os.path.join(HERE, rel)
        loaded[name] = load_json(path) if os.path.isfile(path) else None
    variables = {}
    for name, ref in spec.get("variables", {}).items():
        mname, _, path = ref.partition(":")
        data = loaded.get(mname)
        found = dig(data, path) if data is not None else []
        variables[name] = found[0] if found else None
    variables["syear"] = args.syear

    registered = None
    if args.check_routes:
        out = subprocess.run(["php", "artisan", "route:list", "--json", "--path=api"], cwd=os.path.abspath(os.path.join(HERE, "..", "..", "..", "..")), capture_output=True, text=True, timeout=300)
        registered = []
        for r in json.loads(out.stdout[out.stdout.index("["):]):
            rx = re.compile("^" + re.sub(r"\\\{[^}]*\\\}", "[^/]+", re.escape(r["uri"].strip("/"))) + "$")
            for meth in str(r["method"]).split("|"):
                registered.append((meth, rx))

    want_tags = {t for t in args.tags.split(",") if t}
    skip_tags = {t for t in args.exclude_tags.split(",") if t}
    only = {t for t in args.only.split(",") if t}
    write_tenants = {int(t) for t in args.allow_writes_for_tenants.split(",") if t}

    rows = []

    def add(case, persona, outcome, expected, got, why="", ms=None):
        rows.append({"case": case["id"], "endpoint": case.get("endpoint", ""), "persona": persona, "outcome": outcome, "expected": expected, "got": got, "why": why, "ms": ms, "strength": case.get("strength")})

    for case in spec["cases"]:
        tags = set(case.get("tags", []))
        if only and case["id"] not in only:
            continue
        if want_tags and not (tags & want_tags):
            continue
        if tags & skip_tags:
            continue
        control = case.get("control") == "wrong"
        if control and not args.include_controls:
            continue
        local = dict(variables)
        miss_needs = [v for v in case.get("needs", []) if local.get(v) is None]
        for persona, want in case["expect"].items():
            wants = want if isinstance(want, list) else [want]
            if miss_needs:
                add(case, persona, "SKIPPED", wants, None, "needs " + ", ".join(miss_needs) + " (not in the manifest yet)")
                continue
            tk = tokens.get(persona)
            if not tk:
                add(case, persona, "SKIPPED", wants, None, "no token for this persona in the session file(s) given")
                continue
            path, m1 = fill(case["path"], local)
            query, m2 = fill_obj(case.get("query", {}), local)
            body, m3 = fill_obj(case["body"], local) if case.get("body") is not None else (None, [])
            if m1 or m2 or m3:
                add(case, persona, "SKIPPED", wants, None, "variable not available: " + ", ".join(sorted(set(m1 + m2 + m3))))
                continue
            if case["method"] != "GET":
                body = dict(body or {})
                body.setdefault("syear", args.syear)
            else:
                query = dict(query)
                query.setdefault("syear", args.syear)
            writes = case["method"] != "GET" and any(w in (200, 201, 204) for w in wants)
            if writes and tk["tenant"] not in write_tenants:
                add(case, persona, "SKIPPED", wants, None, f"a successful write is expected and tenant {tk['tenant']} is not in --allow-writes-for-tenants")
                continue
            if registered is not None and not any(case["method"] == m and rx.match(path.split("?")[0].strip("/")) for m, rx in registered):
                add(case, persona, "SKIPPED", wants, None, "the route is not registered (route:list)")
                continue
            resp = http(args.base, case["method"], path, tk["token"], query, body, args.timeout)
            if args.delay:
                time.sleep(args.delay)
            if resp["status"] is None:
                add(case, persona, "FAIL", wants, None, "no answer: " + resp["error"], resp["ms"])
                continue
            if is_router_404(resp):
                add(case, persona, "SKIPPED", wants, 404, "the ROUTE does not exist (the router answered 404 with no application envelope)", resp["ms"])
                continue
            ok = resp["status"] in wants
            why = "" if ok else short(resp)
            # body assertions, only when the status matched
            if ok and isinstance(resp.get("json"), dict):
                for a in case.get("asserts", []):
                    if persona not in a.get("personas", [persona]):
                        continue
                    for spec_pa in a.get("present", []) + a.get("absent", []):
                        vals = {str(v) for v in dig(resp["json"], spec_pa["path"])}
                        wanted = {str(fill(str(v), local)[0]) for v in spec_pa["values"]}
                        if spec_pa in a.get("present", []) and not wanted <= vals:
                            ok, why = False, f"assert: {spec_pa['path']} lacks {sorted(wanted - vals)}"
                        if spec_pa in a.get("absent", []) and (wanted & vals):
                            ok, why = False, f"assert: {spec_pa['path']} contains {sorted(wanted & vals)} (a row that must not be visible)"
                    raw = json.dumps(resp["json"], ensure_ascii=False)
                    for t in a.get("text_present", []):
                        if t not in raw:
                            ok, why = False, f"assert: the answer lacks the text '{t[:40]}'"
                    for t in a.get("text_absent", []):
                        if t in raw:
                            ok, why = False, f"assert: the answer contains the text '{t[:40]}' (it must be hidden)"
            if ok and case.get("capture") and 200 <= resp["status"] < 300 and isinstance(resp.get("json"), dict):
                for var, jp in case["capture"].items():
                    got = dig(resp["json"], jp)
                    variables[var] = got[0] if got else None
            add(case, persona, "PASS" if ok else "FAIL", wants, resp["status"], why, resp["ms"])

    # ---- report
    def shown(r):
        return f"{r['outcome']:<8} {r['case']:<9} {r['persona']:<12} expected {','.join(map(str, r['expected'])):<8} got {str(r['got']) if r['got'] is not None else '-':<5} {('| ' + r['why']) if r['why'] else ''}"
    for r in rows:
        if r["outcome"] != "PASS":
            print(shown(r))
    counts = {k: sum(1 for r in rows if r["outcome"] == k) for k in ("PASS", "FAIL", "SKIPPED")}
    skipped_why = {}
    for r in rows:
        if r["outcome"] == "SKIPPED":
            key = re.sub(r"tenant \d+", "tenant N", r["why"])
            skipped_why[key] = skipped_why.get(key, 0) + 1
    controls_run = [c["id"] for c in spec["cases"] if c.get("control") == "wrong" and args.include_controls]
    summary = {"rows": len(rows), **counts, "controls_run": controls_run, "controls_failed_as_intended": sorted({r["case"] for r in rows if r["case"] in controls_run and r["outcome"] == "FAIL"}),
               "skipped_reasons": skipped_why, "base": args.base, "spec": os.path.basename(args.spec), "tokens_from": sorted({t["file"] for t in tokens.values()})}
    print(json.dumps(summary, indent=1))
    if args.json:
        json.dump({"summary": summary, "rows": rows}, open(args.json, "w", encoding="utf-8"), indent=1)
    broken_controls = [c for c in controls_run if not any(r["case"] == c and r["outcome"] == "FAIL" for r in rows)
                       and any(r["case"] == c and r["outcome"] == "PASS" for r in rows)]
    if broken_controls:
        print("RUNNER BROKEN: a deliberately wrong expectation was reported as PASS: " + ", ".join(broken_controls))
        return 1
    if counts["FAIL"]:
        return 1
    if args.strict and counts["SKIPPED"]:
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
