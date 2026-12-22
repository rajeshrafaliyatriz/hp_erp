"""Route vs client diff for the LMS (Phase 0 / Phase 1 mechanical gap finder).

Reads:
  - route-list-full.json   (php artisan route:list --json, pinned commit)
  - g2gv0/services/lms/*.ts (plus any other service file passed with --extra)
Writes (next to this script's parent folder):
  - fe-calls.json, diff-fe-only.json, diff-be-only.json, diff-both.json, diff-summary.txt

Method: find every `apiClient.<verb>(` call, skip the generic type argument by
bracket matching, read the first argument as a string or template literal,
substitute `${BASE}`-style constants declared in the same file, replace every other
`${...}` with `{p}`, and drop the query string. Route URIs have their `{param}`
placeholders collapsed to `{p}` and the `api/` prefix removed. Re-run any time.
"""
import json, re, sys, pathlib, collections

HERE = pathlib.Path(__file__).resolve().parent
EVID = HERE.parent
SERVICES = pathlib.Path(r"C:\Users\MILAN\Downloads\g2gv0\services")
FILES = sorted((SERVICES / "lms").glob("*.ts"))
for extra in sys.argv[1:]:
    FILES.append(pathlib.Path(extra))

VERBS = {"get": "GET", "post": "POST", "put": "PUT", "patch": "PATCH", "delete": "DELETE",
         "postForm": "POST", "putForm": "PUT"}


def skip_generic(s, i):
    """s[i] is just after the verb. Skip an optional <...> generic with nesting."""
    while s[i].isspace():
        i += 1
    if s[i] != "<":
        return i
    depth = 0
    while i < len(s):
        c = s[i]
        if c == "<":
            depth += 1
        elif c == ">" and s[i - 1] != "=":
            depth -= 1
            if depth == 0:
                return i + 1
        i += 1
    return i


def first_arg(s, i):
    while s[i].isspace():
        i += 1
    if s[i] != "(":
        return None, i
    i += 1
    while s[i].isspace():
        i += 1
    q = s[i]
    if q not in "'\"`":
        # identifier argument (a const URL variable); return the raw token for manual review
        m = re.match(r"[A-Za-z_][\w.]*", s[i:])
        return ("<expr:" + (m.group(0) if m else "?") + ">"), i
    j = i + 1
    out = []
    while j < len(s) and s[j] != q:
        if s[j] == "\\":
            j += 1
        out.append(s[j])
        j += 1
    return "".join(out), j


def norm_fe(url, consts):
    for k, v in consts.items():
        url = url.replace("${" + k + "}", v)
    url = re.sub(r"\$\{[^}]*\}", "{p}", url)
    url = url.split("?")[0]
    url = re.sub(r"\{[^}/]+\}", "{p}", url)
    return url.rstrip("/")


calls = []
for f in FILES:
    s = f.read_text(encoding="utf-8")
    consts = dict(re.findall(r"const\s+(\w+)\s*=\s*['\"`]((?:/|\$\{)[^'\"`]*)['\"`]", s))
    for _ in range(3):  # resolve constants defined from other constants (e.g. ALERTS = `${BASE}/x`)
        for k, v in list(consts.items()):
            for k2, v2 in consts.items():
                v = v.replace("${" + k2 + "}", v2)
            consts[k] = v
    for m in re.finditer(r"apiClient\.(get|post|put|patch|delete|postForm|putForm)\b", s):
        i = skip_generic(s, m.end())
        arg, _ = first_arg(s, i)
        line = s.count("\n", 0, m.start()) + 1
        if arg is None:
            continue
        calls.append({"file": f.name, "line": line, "verb": VERBS[m.group(1)],
                      "raw": arg, "path": norm_fe(consts[arg[6:-1]] if arg.startswith("<expr:") and arg[6:-1] in consts else arg, consts) if True else arg})

routes = json.load(open(EVID / "route-list-full.json", encoding="utf-8"))
api = []
for r in routes:
    u = r["uri"]
    if not u.startswith("api/"):
        continue
    path = "/" + re.sub(r"\{[^}/]+\??\}", "{p}", u[4:]).rstrip("/")
    for verb in r["method"].split("|"):
        if verb in ("HEAD", "OPTIONS"):
            continue
        api.append({"verb": verb, "path": path, "uri": u, "action": r["action"],
                    "middleware": r.get("middleware")})

route_keys = collections.defaultdict(list)
for r in api:
    route_keys[(r["verb"], r["path"])].append(r)
fe_keys = collections.defaultdict(list)
for c in calls:
    fe_keys[(c["verb"], c["path"])].append(c)

fe_only = [c for c in calls if (c["verb"], c["path"]) not in route_keys]
both = sorted({k for k in fe_keys if k in route_keys})
# BE-only restricted to the corporate-LMS stack: routes whose path starts with an area the FE LMS clients use
areas = sorted({"/" + c["path"].strip("/").split("/")[0] for c in calls if c["path"].startswith("/")})
lms_areas = {"/lms", "/lmsAssignment", "/enroll", "/enrolled_courses", "/available_courses", "/skill-development",
             "/competency/course-requests", "/competency/course-map", "/competency/learning-assignments"}
be_only = []
for k, rs in route_keys.items():
    p = k[1]
    inlms = p.startswith("/lms") or p.startswith("/lmsAssignment") or p.startswith("/enroll") or \
        p in ("/enrolled_courses", "/available_courses") or p.startswith("/skill-development") or \
        p.startswith("/competency/course-") or p.startswith("/competency/learning-assignments") or \
        p.startswith("/verify/certificate")
    if inlms and k not in fe_keys:
        be_only.append({"verb": k[0], "path": p, "action": rs[0]["action"], "middleware": rs[0]["middleware"]})

(EVID / "fe-calls.json").write_text(json.dumps(calls, indent=1), encoding="utf-8")
(EVID / "diff-fe-only.json").write_text(json.dumps(fe_only, indent=1), encoding="utf-8")
(EVID / "diff-be-only.json").write_text(json.dumps(sorted(be_only, key=lambda x: (x["path"], x["verb"])), indent=1), encoding="utf-8")
(EVID / "diff-both.json").write_text(json.dumps(both, indent=1), encoding="utf-8")
exprs = [c for c in calls if c["path"].startswith("<expr:")]
summary = [
    f"files scanned: {len(FILES)}",
    f"front-end apiClient calls found: {len(calls)} ({len({(c['verb'], c['path']) for c in calls})} distinct verb+path)",
    f"  of which first argument is a variable (needs manual read): {len(exprs)}",
    f"api routes in route list: {len(api)} verb+path pairs",
    f"BOTH (front-end call has a route): {len(both)}",
    f"FRONT-END ONLY (call with no route): {len(fe_only)}",
    f"BACK-END ONLY (LMS-area api route, no front-end caller): {len(be_only)}",
]
(EVID / "diff-summary.txt").write_text("\n".join(summary) + "\n", encoding="utf-8")
print("\n".join(summary))
