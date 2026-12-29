"""Tiny API client for the 26 Dec interviewer smoke, on the LOCAL clone only (back end started with smoke_env.sh).
Reads the token of a session file in this folder; NEVER prints a token or a token-bearing address.
  call(who, method, path, body=None, params=None)  -> (status, parsed-json-or-text)       signed-in call
  pub(method, path, body=None)                       -> (status, parsed-json-or-text)       public call, no token at all
  sql(query)                                         -> text of the local clone's answer (read or write; the clone only)
"""
import json
import re
import subprocess
import urllib.error
import urllib.parse
import urllib.request

SMOKE = "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke"
BASE = "http://127.0.0.1:8000"
MYSQL = ["C:/xampp/mysql/bin/mysql.exe", "-h", "127.0.0.1", "-P", "3307", "-u", "root", "hp_erp_e2e", "--batch"]


def _parse(text):
    try:
        return json.loads(text)
    except Exception:
        return text


def _mask(text):
    return re.sub(r"token=[^&\s'\"]+", "token=***", str(text))


def session(who):
    return json.load(open(f"{SMOKE}/session_{who}.json", encoding="utf-8"))["userData"]


def call(who, method, path, body=None, params=None, timeout=180):
    s = session(who)
    if not path.startswith("/"):
        path = "/" + path
    q = {"token": s["token"], "sub_institute_id": s["sub_institute_id"], "syear": s["syear"], "user_id": s["user_id"], "user_profile_id": s["user_profile_id"], "type": "API"}
    if params:
        q.update(params)
    url = BASE + path + ("&" if "?" in path else "?") + urllib.parse.urlencode(q)
    headers = {"Authorization": "Bearer " + s["token"], "Accept": "application/json"}
    data = None
    if body is not None:
        data = json.dumps(body).encode()
        headers["Content-Type"] = "application/json"
    req = urllib.request.Request(url, data=data, headers=headers, method=method.upper())
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            return r.status, _parse(r.read().decode("utf-8", "replace"))
    except urllib.error.HTTPError as e:
        return e.code, _parse(e.read().decode("utf-8", "replace"))
    except Exception as e:  # an exception message can carry the address, which carries the token
        return 0, "CLIENT-ERROR " + type(e).__name__ + " " + _mask(e)[:200]


def pub(method, path, body=None, timeout=180):
    if not path.startswith("/"):
        path = "/" + path
    headers = {"Accept": "application/json"}
    data = None
    if body is not None:
        data = json.dumps(body).encode()
        headers["Content-Type"] = "application/json"
    req = urllib.request.Request(BASE + path, data=data, headers=headers, method=method.upper())
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            return r.status, _parse(r.read().decode("utf-8", "replace"))
    except urllib.error.HTTPError as e:
        return e.code, _parse(e.read().decode("utf-8", "replace"))
    except Exception as e:
        return 0, "CLIENT-ERROR " + type(e).__name__ + " " + _mask(e)[:200]


def sql(q):
    return subprocess.run(MYSQL + ["-e", q], capture_output=True, text=True).stdout.strip()


def short(x, n=300):
    t = x if isinstance(x, str) else json.dumps(x, ensure_ascii=False)
    return _mask(t)[:n].replace("\n", " ")
