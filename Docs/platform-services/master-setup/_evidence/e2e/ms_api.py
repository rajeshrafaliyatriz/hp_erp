"""Tiny helper for driving the REAL Master Setup / leave API with the sentinel organisations' tokens (never prints a token or a URL query).

    python -I ms_api.py            # imports only; use `from ms_api import call`

Tokens come from the session file the seed wrote OUTSIDE the repository (D:/dev/ms-sessions/session.json). Calls are made one at a time: `artisan serve` is single-threaded.
"""
import json
import sys
import urllib.error
import urllib.request

SESSION = "D:/dev/ms-sessions/session.json"
BASES = ["http://127.0.0.1:8080", "http://127.0.0.1:8000"]


def _session():
    return json.load(open(SESSION, encoding="utf-8"))


def call(who, method, path, body=None, base=None, timeout=120):
    """Returns (status, parsed json or text). `path` starts with /api/..."""
    token = _session()[who]["token"]
    data = None if body is None else json.dumps(body).encode("utf-8")
    req = urllib.request.Request((base or BASES[0]) + path, data=data, method=method)
    req.add_header("Authorization", "Bearer " + token)
    req.add_header("Accept", "application/json")
    if data is not None:
        req.add_header("Content-Type", "application/json")
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            raw = resp.read().decode("utf-8", "replace")
            status = resp.status
    except urllib.error.HTTPError as err:
        raw = err.read().decode("utf-8", "replace")
        status = err.code
    try:
        return status, json.loads(raw)
    except ValueError:
        return status, raw[:400]


def ms(who, method, path, body=None, **kw):
    return call(who, method, "/api/platform/master-setup" + path, body, **kw)


def short(value, limit=300):
    text = json.dumps(value, ensure_ascii=False) if not isinstance(value, str) else value
    return text if len(text) <= limit else text[:limit] + "..."


if __name__ == "__main__":
    print(__doc__)
    sys.exit(0)
