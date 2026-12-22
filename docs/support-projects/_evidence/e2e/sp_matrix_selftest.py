"""
Self-test of sp_matrix.py (Track C, C4): does the runner DISCRIMINATE? It talks to a tiny fake application started here (no product code, no database, no tokens of anybody) that can answer every way a
real endpoint can, and the table below says what each row MUST end as. A runner that mistakes a missing route for a protected record, lets a 500 pass, or lets a leaking list pass fails here.

    python -I Docs/support-projects/_evidence/e2e/sp_matrix_selftest.py

Writes Docs/support-projects/_evidence/harness/c4_selftest_results.json. Exit 0 = every row ended as it must.
"""
import json
import os
import subprocess
import sys
import tempfile
import threading
from http.server import BaseHTTPRequestHandler, HTTPServer

HERE = os.path.dirname(os.path.abspath(__file__))
RUNNER = os.path.join(HERE, "sp_matrix.py")
OUT = os.path.join(HERE, "..", "harness", "c4_selftest_results.json")
TOKENS = {"p_admin": "tok_admin_1", "p_emp": "tok_emp_1", "p_other": "tok_other_1"}
WHO = {v: k for k, v in TOKENS.items()}


class App(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def send(self, code, body=None, raw=None, ctype="application/json"):
        data = raw if raw is not None else json.dumps(body).encode()
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def who(self):
        return WHO.get((self.headers.get("Authorization") or "").replace("Bearer ", ""))

    def handle_any(self, method):
        path = self.path.split("?")[0]
        who = self.who()
        if who is None:
            return self.send(401, {"status": 0, "message": "Unauthenticated."})
        length = int(self.headers.get("Content-Length") or 0)
        if length:
            self.rfile.read(length)
        if path == "/api/whoami":
            return self.send(200, {"status": 1, "data": {"who": who}})
        if path == "/api/ok":
            return self.send(200, {"status": 1, "message": "ok"})
        if path == "/api/forbidden":
            return self.send(403, {"status": False, "message": "Your role does not have access to this screen."})
        if path == "/api/record/5":
            return self.send(404, {"status": 0, "message": "Project not found."})                      # the APPLICATION says 404 (an envelope)
        if path == "/api/model-missing/5":
            return self.send(404, {"message": "No query results for model [App\\Models\\Project] 5"})   # findOrFail: an application 404 without an envelope
        if path == "/api/html-404":
            return self.send(404, raw=b"<!DOCTYPE html><html><body>Not Found</body></html>", ctype="text/html")
        if path == "/api/boom":
            return self.send(500, {"message": "Server Error"})
        if path == "/api/leaky-list":
            return self.send(200, {"status": 1, "data": {"projects": [{"id": "10"}, {"id": "99"}]}})
        if path == "/api/clean-list":
            return self.send(200, {"status": 1, "data": {"projects": [{"id": "10"}, {"id": "11"}]}})
        if path == "/api/tickets":
            return self.send(200, {"status": 1, "data": {"tickets": [{"title": "Branch switch says the record is inconsistent" if who == "p_admin" else None}]}})
        if path == "/api/make" and method == "POST":
            return self.send(201, {"status": 1, "data": {"id": 777}})
        if path == "/api/made/777":
            return self.send(200, {"status": 1, "data": {"id": 777}})
        if path == "/api/write-ok" and method == "PUT":
            return self.send(200, {"status": 1, "message": "Updated."})
        return self.send(404, {"message": "The route " + path.lstrip("/") + " could not be found.", "exception": "Symfony\\Component\\HttpKernel\\Exception\\NotFoundHttpException"})   # the ROUTER

    def do_GET(self):
        self.handle_any("GET")

    def do_POST(self):
        self.handle_any("POST")

    def do_PUT(self):
        self.handle_any("PUT")


def C(cid, method, path, expect, **kw):
    return {"id": cid, "endpoint": f"{method} {path}", "method": method, "path": path, "expect": expect, "basis": "selftest", "strength": "code", "tags": [], **kw}


# each case: what it exercises, and the OUTCOME the runner must report per persona
CASES = [
    (C("T01", "GET", "/api/ok", {"p_admin": 200, "p_emp": 200}), {"p_admin": "PASS", "p_emp": "PASS"}),
    (C("T02", "GET", "/api/ok", {"p_admin": 403}), {"p_admin": "FAIL"}),                                           # a mismatch is a FAIL
    (C("T03", "GET", "/api/forbidden", {"p_emp": 403}), {"p_emp": "PASS"}),
    (C("T04", "GET", "/api/forbidden", {"p_emp": 404}), {"p_emp": "FAIL"}),                                        # 403 where 404 is wanted: FAIL (never 403)
    (C("T05", "GET", "/api/record/5", {"p_other": 404}, cross_tenant=True), {"p_other": "PASS"}),                  # an APPLICATION 404 satisfies a 404 expectation
    (C("T06", "GET", "/api/no-such-route", {"p_other": 404}, cross_tenant=True), {"p_other": "SKIPPED"}),          # a ROUTER 404 does NOT: skipped, never PASS
    (C("T07", "GET", "/api/html-404", {"p_other": 404}), {"p_other": "SKIPPED"}),                                  # an HTML 404 page is the router's too
    (C("T08", "GET", "/api/model-missing/5", {"p_other": 404}), {"p_other": "PASS"}),                              # findOrFail: an application 404 without an envelope
    (C("T09", "GET", "/api/boom", {"p_admin": 200}), {"p_admin": "FAIL"}),                                         # a 500 never matches
    (C("T10", "GET", "/api/boom", {"p_admin": [200, 201, 403, 404, 422]}), {"p_admin": "FAIL"}),                   # not even when every allowed class is listed
    (C("T11", "GET", "/api/whoami", {"p_admin": 200, "p_emp": 200}, asserts=[{"personas": ["p_emp"], "present": [{"path": "data.who", "values": ["p_emp"]}]},
                                                                          {"personas": ["p_admin"], "present": [{"path": "data.who", "values": ["p_admin"]}]}]),
     {"p_admin": "PASS", "p_emp": "PASS"}),                                                                        # each persona's own token is the one sent
    (C("T12", "GET", "/api/leaky-list", {"p_admin": 200}, asserts=[{"absent": [{"path": "data.projects[*].id", "values": ["99"]}]}]), {"p_admin": "FAIL"}),   # a list that leaks a foreign id
    (C("T13", "GET", "/api/clean-list", {"p_admin": 200}, asserts=[{"absent": [{"path": "data.projects[*].id", "values": ["99"]}], "present": [{"path": "data.projects[*].id", "values": ["10"]}]}]), {"p_admin": "PASS"}),
    (C("T14", "GET", "/api/tickets", {"p_admin": 200, "p_emp": 200}, asserts=[{"personas": ["p_admin"], "text_present": ["Branch switch"]}, {"personas": ["p_emp"], "text_absent": ["Branch switch"]}]),
     {"p_admin": "PASS", "p_emp": "PASS"}),
    (C("T15", "GET", "/api/tickets", {"p_admin": 200, "p_emp": 200}, asserts=[{"text_absent": ["Branch switch"]}]), {"p_admin": "FAIL", "p_emp": "PASS"}),   # text that must be hidden, shown to the admin
    (C("T16", "PUT", "/api/write-ok", {"p_admin": 200, "p_emp": 200}), {"p_admin": "SKIPPED", "p_emp": "SKIPPED"}),                                         # a successful write is not sent unless the tenant is allowed
    (C("T17", "PUT", "/api/write-ok", {"p_admin": 403}), {"p_admin": "FAIL"}),                                                                              # a refusal IS sent (nothing to protect), and here the app writes: 200 is not 403
    (C("T18", "POST", "/api/make", {"p_other": 201}, capture={"new_id": "data.id"}), {"p_other": "SKIPPED"}),                                                # p_other's tenant is not allowed to write
    (C("T19", "GET", "/api/ok", {"p_ghost": 200}), {"p_ghost": "SKIPPED"}),                                                                                 # no token for the persona: skipped, not passed
    (C("T20", "GET", "/api/made/{new_id}", {"p_admin": 200}, needs=["new_id"]), {"p_admin": "SKIPPED"}),                                                    # a variable nobody captured yet
    (C("T21", "GET", "/api/ok", {"p_admin": 200}, control="wrong"), {}),                                                                                    # a control: not run without --include-controls
]
PERSONAS = {p: {"tenant": 1, "profile": "x", "role": "employee", "rights": {"projects": []}} for p in list(TOKENS) + ["p_ghost"]}
CONTROL_RIGHT = (C("T22", "GET", "/api/forbidden", {"p_emp": 403}, control="wrong"), "a control that is not actually wrong must be called out: RUNNER BROKEN")
CONTROL_WRONG = C("T23", "GET", "/api/record/5", {"p_emp": 200}, control="wrong")


def run(spec, sessions, *args, base):
    d = tempfile.mkdtemp(prefix="sp_matrix_selftest_")
    sp, ss, js = os.path.join(d, "spec.json"), os.path.join(d, "session.json"), os.path.join(d, "out.json")
    json.dump(spec, open(sp, "w"))
    json.dump(sessions, open(ss, "w"))
    p = subprocess.run([sys.executable, "-I", RUNNER, "--spec", sp, "--session", ss, "--base", base, "--json", js, "--timeout", "10", *args], capture_output=True, text=True, encoding="utf-8", errors="replace")
    rows = json.load(open(js))["rows"] if os.path.isfile(js) else []
    return p.returncode, p.stdout + p.stderr, rows


def main():
    srv = HTTPServer(("127.0.0.1", 0), App)
    threading.Thread(target=srv.serve_forever, daemon=True).start()
    base = f"http://127.0.0.1:{srv.server_address[1]}"
    sessions = {p: {"token": t, "tenant": 1 if p != "p_other" else 2} for p, t in TOKENS.items()}
    results = []
    failed = 0

    def check(name, ok, detail=""):
        nonlocal failed
        results.append({"check": name, "ok": bool(ok), "detail": detail})
        failed += 0 if ok else 1
        print(("PASS " if ok else "FAIL ") + name + (f"  -> {detail}" if detail else ""))

    spec = {"personas": PERSONAS, "cases": [c for c, _ in CASES]}
    rc, out, rows = run(spec, sessions, "--allow-writes-for-tenants", "", base=base)
    got = {(r["case"], r["persona"]): r["outcome"] for r in rows}
    for case, want in CASES:
        for persona, outcome in want.items():
            check(f"{case['id']} {persona}: {case['endpoint']} expects {case['expect'].get(persona)} -> {outcome}", got.get((case["id"], persona)) == outcome, f"got {got.get((case['id'], persona))}")
    check("T21 a control does not run without --include-controls", not any(r["case"] == "T21" for r in rows))
    check("the run exits 1 because some rows FAILed", rc == 1, f"exit {rc}")

    # writes: allowed for tenant 1 only -> the p_admin / p_emp writes are sent (T16 passes), p_other's (tenant 2) is still skipped
    rc, out, rows = run({"personas": PERSONAS, "cases": [CASES[15][0], CASES[17][0]]}, sessions, "--allow-writes-for-tenants", "1", base=base)
    got = {(r["case"], r["persona"]): r["outcome"] for r in rows}
    check("--allow-writes-for-tenants 1: T16 is sent for both tenant-1 personas and passes", got.get(("T16", "p_admin")) == "PASS" and got.get(("T16", "p_emp")) == "PASS", str(got))
    check("--allow-writes-for-tenants 1: T18 (p_other, tenant 2) stays SKIPPED", got.get(("T18", "p_other")) == "SKIPPED")

    # a capture feeds a later case
    chain = {"personas": PERSONAS, "cases": [C("K1", "POST", "/api/make", {"p_admin": 201}, capture={"new_id": "data.id"}), C("K2", "GET", "/api/made/{new_id}", {"p_admin": 200}, needs=["new_id"])]}
    rc, out, rows = run(chain, sessions, "--allow-writes-for-tenants", "1", base=base)
    got = {(r["case"], r["persona"]): r["outcome"] for r in rows}
    check("a captured id (K1 201 -> new_id 777) is used by the next case (K2 PASS)", got.get(("K1", "p_admin")) == "PASS" and got.get(("K2", "p_admin")) == "PASS", str(got))

    # controls
    rc, out, rows = run({"personas": PERSONAS, "cases": [CONTROL_WRONG]}, sessions, "--include-controls", base=base)
    got = {(r["case"], r["persona"]): r["outcome"] for r in rows}
    check("a deliberately WRONG expectation (T23: 404 is the truth, 200 is expected) is reported FAIL and the run exits 1", got.get(("T23", "p_emp")) == "FAIL" and rc == 1, f"{got} exit {rc}")
    rc, out, rows = run({"personas": PERSONAS, "cases": [CONTROL_RIGHT[0]]}, sessions, "--include-controls", base=base)
    check("a control that is not actually wrong is called out as RUNNER BROKEN (exit 1)", "RUNNER BROKEN" in out and rc == 1, out[-200:])

    # no server at all
    rc, out, rows = run({"personas": PERSONAS, "cases": [CASES[0][0]]}, sessions, base="http://127.0.0.1:1")
    check("a back end that is not there is FAIL (never SKIPPED, never PASS), exit 1", rows and all(r["outcome"] == "FAIL" for r in rows) and rc == 1, f"{[r['outcome'] for r in rows]} exit {rc}")

    # the spec lint
    bad_cross = {"personas": PERSONAS, "cases": [C("L1", "GET", "/api/ok", {"p_admin": 403}, cross_tenant=True)]}
    rc, out, _ = run(bad_cross, sessions, "--lint", base=base)
    check("--lint rejects a cross-tenant case that expects 403 (never 403)", rc == 2 and "never 403" in out, out[-160:])
    bad_persona = {"personas": PERSONAS, "cases": [C("L2", "GET", "/api/ok", {"nobody": 200})]}
    rc, out, _ = run(bad_persona, sessions, "--lint", base=base)
    check("--lint rejects a persona the spec does not describe", rc == 2 and "nobody" in out, out[-160:])
    rights = dict(PERSONAS, p_emp={"tenant": 1, "profile": "x", "role": "employee", "rights": {"projects": ["view"]}})
    bad_right = {"personas": rights, "cases": [C("L3", "POST", "/api/ok", {"p_emp": 201}, needs_right=[["projects", "add"]])]}
    rc, out, _ = run(bad_right, sessions, "--lint", base=base)
    check("--lint rejects an expectation that passes a gate the persona table gives it no right for", rc == 2 and "gives it no such right" in out, out[-200:])
    bad_403 = {"personas": rights, "cases": [C("L4", "POST", "/api/ok", {"p_emp": 403}, needs_right=[["projects", "view"]])]}
    rc, out, _ = run(bad_403, sessions, "--lint", base=base)
    check("--lint rejects a 403 for a persona who holds the right unless the case says why (deny_other)", rc == 2 and "deny_other" in out, out[-200:])
    good = {"personas": rights, "cases": [C("L5", "POST", "/api/ok", {"p_emp": 403}, needs_right=[["projects", "view"]], deny_other=["p_emp"])]}
    rc, out, _ = run(good, sessions, "--lint", base=base)
    check("--lint accepts the same row once deny_other names the persona", rc == 0, out[-120:])

    os.makedirs(os.path.dirname(os.path.abspath(OUT)), exist_ok=True)
    json.dump({"checks": len(results), "failed": failed, "results": results}, open(OUT, "w", encoding="utf-8"), indent=1)
    print(f"{len(results) - failed} of {len(results)} checks pass; written to {os.path.abspath(OUT)}")
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
