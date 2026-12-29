"""Shared helpers of the smoke seeds: HR copies a candidate's link, the candidate sits a hand-written paper through the PUBLIC routes."""
import re

import sapi
from seed1_papers import PAPERS


def token_of(url):
    m = re.search(r"/assessment/([A-Za-z0-9]{64})", url or "")
    return m.group(1) if m else None


def link_for(app_id, blueprint_id, retake=False):
    body = {"blueprint_id": blueprint_id}
    if retake:
        body["retake"] = 1
    code, res = sapi.call("admin", "POST", f"api/talent/applications/{app_id}/assessment/invite", body)
    url = ((res.get("data") or {}).get("url")) if isinstance(res, dict) else None
    print(f"  invite app {app_id} blueprint {blueprint_id}{' (retake)' if retake else ''}: HTTP {code}, \"{sapi.short((res or {}).get('message') if isinstance(res, dict) else res, 150)}\", has link: {bool(url)}")
    return token_of(url)


def sit(token, round_no, right_count):
    code, body = sapi.pub("GET", f"api/candidate-assessment/{token}")
    data = body.get("data", body) if isinstance(body, dict) else {}
    questions = data.get("questions") or []
    print(f"    open: HTTP {code}; round label: {data.get('round')}; title: {data.get('title')}; questions: {len(questions)}; total marks: {data.get('total_marks')}")
    paper = {t: (o, c) for (t, o, c) in PAPERS[round_no]}
    given = 0
    for q in questions:
        text = (q.get("question") or "").strip()
        opts, correct = paper.get(text, (None, None))
        if opts is None:
            print("    ! a question that is not in my paper:", text[:60])
            continue
        pick = correct if given < right_count else next(o for o in opts if o != correct)
        given += 1
        c, b = sapi.pub("POST", f"api/candidate-assessment/{token}/answer", {"question_id": q["id"], "selected_option": pick})
        if c != 200:
            print(f"    answer HTTP {c}: {sapi.short(b, 160)}")
    code, b = sapi.pub("POST", f"api/candidate-assessment/{token}/submit", {})
    print(f"    submit: HTTP {code} {sapi.short(b, 200)}")
