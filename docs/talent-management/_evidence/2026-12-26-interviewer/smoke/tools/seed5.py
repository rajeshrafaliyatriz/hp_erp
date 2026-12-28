"""Smoke seed, part 5 (local clone only): the AUTOMATIC chain through the REAL send path, with the organisation's profile moved to the loopback sink (nothing leaves this computer).
Delta: HR invites test 1 (a mail), Delta sits it with 4 of 5 right, the rule must send test 2 by mail by itself, Delta sits that, and the verdict must become advance."""
import email
import json
import os
import re
import sys
import time

sys.path.insert(0, "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke")
import sapi  # noqa: E402
import seed2_lib as lib  # noqa: E402
import seed1  # noqa: E402,F401  (only for its candidate() helper; its main() is guarded below)

SINK = sapi.SMOKE + "/sink_out.jsonl"
state = json.load(open(sapi.SMOKE + "/smoke_state.json"))
bps = state["blueprints"]


def sink_messages():
    if not os.path.exists(SINK):
        return []
    return [json.loads(line) for line in open(SINK, encoding="utf-8") if line.strip()]


def text_of(raw):
    msg = email.message_from_string(raw)
    parts = []
    for part in msg.walk():
        if part.get_content_maintype() == "text":
            payload = part.get_payload(decode=True)
            if payload:
                parts.append(payload.decode(part.get_content_charset() or "utf-8", "replace"))
    return "\n".join(parts)


def wait_for_mail(count_before, seconds=40):
    for _ in range(seconds):
        msgs = sink_messages()
        if len(msgs) > count_before:
            return msgs[count_before:]
        time.sleep(1)
    return []


def link_in(mails):
    for m in reversed(mails):
        found = re.findall(r"/assessment/([A-Za-z0-9]{64})", text_of(m["raw"]))
        if found:
            return found[-1]
    return None


def rows(app):
    print(sapi.sql(f"select id, round_no rn, attempt_no att, status, percent pct, pass_percent bar, qualified q from talent_candidate_assessments where application_id={app} order by round_no, attempt_no"))
    print(sapi.sql(f"select id, status, shortlist_verdict v, shortlist_source src, left(shortlist_reason,40) why from talent_job_applications where id={app}"))


def main():
    print("1) a new synthetic candidate, Delta, dragged to Assessment")
    app = state["apps"].get("delta")
    if app:
        print("  (Delta already exists: application", app, ")")
    else:
        app = seed1.candidate("Smoke", "Delta")
        state["apps"]["delta"] = app
        json.dump(state, open(sapi.SMOKE + "/smoke_state.json", "w"), indent=1)
        code, body = sapi.call("admin", "POST", f"api/job-applications/{app}/status", {"status": "Assessment"})
        print(f"  status: HTTP {code}")

    print("2) HR invites Delta to test 1: a real mail now (to the sink)")
    before = len(sink_messages())
    code, res = sapi.call("admin", "POST", f"api/talent/applications/{app}/assessment/invite", {"blueprint_id": bps["1"]})
    print(f"  HTTP {code}: \"{sapi.short((res or {}).get('message') if isinstance(res, dict) else res, 200)}\"")
    mails = wait_for_mail(before)
    print(f"  mails the sink kept: {len(mails)}")
    for m in mails:
        body = text_of(m["raw"])
        print(f"   subject: {m['subject']!r}; to: {m['to']}")
        print("   body (link and token removed):")
        for line in re.sub(r"/assessment/[A-Za-z0-9]{64}", "/assessment/<token>", body).strip().splitlines()[:14]:
            print("     |", line[:150])
    t1 = link_in(mails)
    print("  link found in the mail:", bool(t1))
    if not t1:
        return

    print("3) Delta sits test 1: 4 of 5 right (80 percent, 20 points over the 60 percent bar)")
    before = len(sink_messages())
    lib.sit(t1, 1, 4)
    print("4) the rule should now have sent test 2 by mail, by itself")
    mails = wait_for_mail(before)
    print(f"  mails the sink kept: {len(mails)}")
    for m in mails:
        print(f"   subject: {m['subject']!r}; to: {m['to']}")
    rows(app)
    t2 = link_in(mails)
    print("  test-2 link in the mail:", bool(t2))
    if not t2:
        return

    print("5) Delta sits test 2: 5 of 5")
    lib.sit(t2, 2, 5)
    rows(app)


if __name__ == "__main__":
    main()
