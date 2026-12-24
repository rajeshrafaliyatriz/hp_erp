"""A tiny client for the BE-T real-route check (the LOCAL clone's backend only). A caller is a user id; its token comes from session_bet_<id>.json (3-hour, minted by bet_real_world.php tokens).
NEVER prints a token or a token-bearing URL."""
import json
import re
import urllib.error
import urllib.parse
import urllib.request

SCRATCH = "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad"
BASE = "http://127.0.0.1:8000"
_sessions = {}


def session(caller):
    if caller not in _sessions:
        _sessions[caller] = json.load(open(f"{SCRATCH}/session_bet_{caller}.json", encoding="utf-8"))["userData"]
    return _sessions[caller]


def mask(text):
    return re.sub(r'(token=)[^&"\s]+', r"\1***", re.sub(r'("token"\s*:\s*")[^"]+', r"\1***", text))


def call(caller, method, path, body=None, params=None, timeout=180):
    """-> (http status, parsed json or None, raw text masked)"""
    s = session(caller)
    if not path.startswith("/"):
        path = "/" + path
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
            status, text = r.status, r.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        status, text = e.code, e.read().decode("utf-8", "replace")
    try:
        parsed = json.loads(text)
    except ValueError:
        parsed = None
    return status, parsed, mask(text)
