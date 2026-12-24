"""Tiny API client for the Talent E2E. Usage: python api.py <admin|employee> <METHOD> <path> [json-body] [key=value ...]
Reads the token from the session file; NEVER prints the token or a token-bearing URL. Prints: status, then body (truncated)."""
import json, sys, urllib.request, urllib.error, urllib.parse

SCRATCH = r"C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad"
BASE = "http://127.0.0.1:8000"


def call(who, method, path, body=None, params=None, timeout=120):
    if not path.startswith("/"):
        path = "/" + path
    s = json.load(open(f"{SCRATCH}/session_{who}.json", encoding="utf-8"))["userData"]
    q = {"token": s["token"], "sub_institute_id": s["sub_institute_id"], "syear": s["syear"], "user_id": s["user_id"], "user_profile_id": s["user_profile_id"]}
    if params:
        q.update(params)
    url = BASE + path + ("&" if "?" in path else "?") + urllib.parse.urlencode(q)
    data = None
    headers = {"Authorization": "Bearer " + s["token"], "Accept": "application/json"}
    if body is not None:
        data = json.dumps(body).encode()
        headers["Content-Type"] = "application/json"
    req = urllib.request.Request(url, data=data, headers=headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            return r.status, r.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace")


if __name__ == "__main__":
    who, method, path = sys.argv[1], sys.argv[2].upper(), sys.argv[3]
    body = None
    params = {}
    for a in sys.argv[4:]:
        if a.startswith("{") or a.startswith("["):
            body = json.loads(a)
        elif "=" in a:
            k, v = a.split("=", 1)
            params[k] = v
    try:
        code, text = call(who, method, path, body, params)
        print(code, text[:1500])
    except Exception as e:
        # an exception message can carry the address, and the address carries the token: print it with every token= value masked
        import re
        print("CLIENT-ERROR", type(e).__name__, re.sub(r"token=[^&\s']+", "token=***", str(e))[:200])
