"""Won and lost stages through the REAL routes and the REAL database (23 Dec 2026). NOTHING IS SENT.

    python ms_deal_outcomes_check.py <admin of the organisation, e.g. c_admin> <admin of ANOTHER organisation, e.g. d_admin> <an Employee of the first, e.g. c_priya>

 1. nothing saved: the pipeline answer is what it always was (two keys); a deal moved into Closed Won makes the company a customer; Closed Lost needs a reason; the forecast, the task mirror's
    SQL (one organisation, and the pass over every organisation) all count the same open deals as plain SQL does (the oracle: the deals per stage);
 2. refusals next to their box (the same stage twice, a stage that is not in the shared list, an extra key, 101 characters), nothing saved;
 3. the preview counts the deals that would start to count as won, as lost and as open, equal to the plain count per stage;
 4. two ordinary stages are chosen as won and lost and saved through the real API: the pipeline answer says them (another organisation's answer does not); a deal moved into the chosen won stage
    makes the customer and one moved into Closed Won does not; the chosen lost stage needs a reason and Closed Lost does not; the forecast and the task mirror's SQL (one organisation and every
    organisation) follow; the GTM deal of the chosen won / lost stage is closed as won / lost and a deal in Closed Won / Closed Lost is not; another organisation is untouched;
 5. the way back (empty boxes), and an Employee may not save.
Sentinel organisations only. The SQL is asked of the real MariaDB by ms_deal_outcomes_run.php (read-only). Never prints a token."""
import json
import subprocess
import sys

from ms_api import _session, call, ms, short

sys.stdout.reconfigure(encoding="utf-8")

HERE = __file__.replace("ms_deal_outcomes_check.py", "")
who, other, employee = (sys.argv[1:4] + ["c_admin", "d_admin", "c_priya"][len(sys.argv[1:4]):]) if len(sys.argv) > 1 else ("c_admin", "d_admin", "c_priya")
SESSION = _session()
tenant = SESSION[who]["tenant"]
failures = []
WON, LOST = "Identify Decision Makers", "Perception Analysis"


def check(name, got, want):
    ok = got == want
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(want)))
    if not ok:
        failures.append(name)


def data_of(r):
    return (r.get("data") if isinstance(r, dict) else None) or {}


def pipeline_keys(key):
    s, r = call(key, "GET", "/api/crm/opportunities/pipeline")
    return s, list(data_of(r).keys()), data_of(r)


def deal(key, name="MS deal outcomes proof (delete me)", stage="Prospecting"):
    s, r = call(key, "POST", "/api/crm/opportunities", {"name": name, "assignedTo": SESSION[key]["user_id"], "salesStage": stage, "amount": 1000})
    return s, data_of(r)


def move(key, opp_id, stage, **extra):
    return call(key, "PUT", "/api/crm/opportunities/%s/stage" % opp_id, {"salesStage": stage, **extra})


def customer_of(key, opp_id):
    s, r = call(key, "GET", "/api/crm/opportunities/%s" % opp_id)
    return data_of(r).get("organizationId")


def save(key, payload):
    return ms(key, "POST", "/areas/crm.deal_outcomes/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": payload})


def sql_probe(tenant_id, ids=()):
    out = subprocess.run(["php", HERE + "ms_deal_outcomes_run.php", str(tenant_id), ",".join(str(i) for i in ids)], capture_output=True, text=True, timeout=300)
    try:
        return json.loads(out.stdout.strip().splitlines()[-1])
    except Exception:
        return {"error": (out.stdout + out.stderr)[-300:]}


def open_expected(by_stage, won, lost):
    closed = {won.strip().lower(), lost.strip().lower()}
    return sum(n for stage, n in by_stage.items() if stage.strip().lower() not in closed)


def sql_agrees(label, probe, won, lost):
    want = open_expected(probe.get("by_stage") or {}, won, lost)
    check(label + ": the forecast counts the open deals the plain SQL counts (%s)" % want, probe.get("forecast_open"), want)
    check(label + ": the task mirror's SQL for the organisation counts the same", probe.get("task_open_tenant"), want)
    check(label + ": and so does the SQL of a pass over EVERY organisation, for this organisation's rows", probe.get("task_open_all"), want)


print("== 1. nothing saved: today's words")
s, keys, _ = pipeline_keys(who)
check("the pipeline answer has its two keys only", (s, keys), (200, ["stages", "lossReasons"]))
s, o1 = deal(who)
check("a customer is not made before the win", customer_of(who, o1.get("id")), None)
s2, r = move(who, o1.get("id"), "Closed Won")
check("a deal moved into Closed Won makes the company a customer", (s2, customer_of(who, o1.get("id")) is not None), (200, True))
s, o2 = deal(who)
s2, r = move(who, o2.get("id"), "Closed Lost")
check("Closed Lost without a reason is refused", s2, 422)
s2, r = move(who, o2.get("id"), "Closed Lost", closeReason="They found it too expensive")
check("Closed Lost with a written reason is accepted", s2, 200)
probe = sql_probe(tenant)
check("the SQL probe ran", "error" in probe, False)
if "error" in probe:
    print("    ", short(probe, 300))
sql_agrees("nothing saved", probe, "Closed Won", "Closed Lost")

print("== 2. refusals (nothing saved)")
for name, payload, box in (
    ("the same stage twice", {"won_stage": "Qualification", "lost_stage": "qualification"}, "lost_stage"),
    ("a stage that is not in the shared list", {"won_stage": "Made Up Stage", "lost_stage": LOST}, "won_stage"),
    ("an extra key", {"won_stage": WON, "lost_stage": LOST, "x": 1}, "x"),
    ("a stage of 101 characters", {"won_stage": "S" * 101, "lost_stage": LOST}, "won_stage"),
):
    s, r = save(who, payload)
    errors = (r.get("errors") if isinstance(r, dict) else None) or {}
    check("refused: " + name, (s, box in errors), (422, True))
    print("     ", short(errors, 200))
s, keys, _ = pipeline_keys(who)
check("nothing was saved by the refusals", (s, keys), (200, ["stages", "lossReasons"]))

print("== 3. the preview counts what would change")
for stage in (WON, WON, LOST):
    deal(who, stage=stage)
probe = sql_probe(tenant)
by = probe.get("by_stage") or {}
want_changes = {"to_won": by.get(WON, 0), "to_lost": by.get(LOST, 0), "to_open": by.get("Closed Won", 0) + by.get("Closed Lost", 0)}
s, r = ms(who, "POST", "/areas/crm.deal_outcomes/preview", {"payload": {"won_stage": WON, "lost_stage": LOST}})
person = ((r.get("data") or {}).get("person") if isinstance(r, dict) else None) or {}
check("the preview counts equal the plain count per stage %s" % want_changes, (s, person.get("changes")), (200, want_changes))
check("and says it in %d plain sentences" % len([v for v in want_changes.values() if v > 0]), len(person.get("notes") or []), len([v for v in want_changes.values() if v > 0]))

print("== 4. the organisation's own won and lost stages")
s, r = save(who, {"won_stage": WON, "lost_stage": LOST})
check("save accepted", s in (200, 201), True)
s, keys, data = pipeline_keys(who)
check("the pipeline answer now says the two stages", (s, keys, data.get("won"), data.get("lost")), (200, ["stages", "lossReasons", "won", "lost"], WON, LOST))
s, keys_o, _ = pipeline_keys(other)
check("another organisation's answer is unchanged (two keys)", (s, keys_o), (200, ["stages", "lossReasons"]))
s, a = deal(who, name="MS deal outcomes own won (delete me)")
s2, r = move(who, a.get("id"), WON)
check("a deal moved into the CHOSEN won stage makes the company a customer", (s2, customer_of(who, a.get("id")) is not None), (200, True))
s, b = deal(who, name="MS deal outcomes old won (delete me)")
s2, r = move(who, b.get("id"), "Closed Won")
check("a deal moved into Closed Won no longer does", (s2, customer_of(who, b.get("id"))), (200, None))
s, c = deal(who, name="MS deal outcomes own lost (delete me)")
s2, r = move(who, c.get("id"), LOST)
check("the CHOSEN lost stage needs a reason", s2, 422)
s2, r = move(who, c.get("id"), LOST, closeReason="They went with someone else")
check("and takes a written one", s2, 200)
s, d = deal(who, name="MS deal outcomes old lost (delete me)")
s2, r = move(who, d.get("id"), "Closed Lost")
check("Closed Lost needs no reason any more", s2, 200)
probe = sql_probe(tenant, [a.get("id"), b.get("id"), c.get("id"), d.get("id")])
check("the SQL probe ran", "error" in probe, False)
if "error" in probe:
    print("    ", short(probe, 300))
sql_agrees("own stages", probe, WON, LOST)
g = probe.get("gtm") or {}
check("the GTM deal of the chosen won stage is won and closed", (g.get(str(a.get("id"))) or {}).get("gtm_stage"), "won")
check("the GTM deal of the chosen lost stage is lost and closed", ((g.get(str(c.get("id"))) or {}).get("gtm_stage"), (g.get(str(c.get("id"))) or {}).get("gtm_closed")), ("lost", True))
check("a deal in Closed Won is an ordinary open deal in the GTM deals too", ((g.get(str(b.get("id"))) or {}).get("gtm_stage"), (g.get(str(b.get("id"))) or {}).get("gtm_closed")), ("discovery", False))
check("so is one in Closed Lost", ((g.get(str(d.get("id"))) or {}).get("gtm_stage"), (g.get(str(d.get("id"))) or {}).get("gtm_closed")), ("discovery", False))
s, e = deal(other, name="MS deal outcomes other org (delete me)")
s2, r = move(other, e.get("id"), "Closed Lost")
check("another organisation with nothing saved still needs a reason for Closed Lost", s2, 422)
s2, r = move(other, e.get("id"), "Closed Won")
check("and Closed Won still makes the customer there", (s2, customer_of(other, e.get("id")) is not None), (200, True))

print("== 5. the way back, and rights")
s, r = save(who, {})
check("empty boxes are accepted: today's words again", s in (200, 201), True)
s, keys, _ = pipeline_keys(who)
check("the pipeline answer is back to two keys", (s, keys), (200, ["stages", "lossReasons"]))
s, f = deal(who, name="MS deal outcomes after the way back (delete me)")
s2, r = move(who, f.get("id"), "Closed Won")
check("Closed Won makes the customer again", (s2, customer_of(who, f.get("id")) is not None), (200, True))
probe = sql_probe(tenant)
sql_agrees("way back", probe, "Closed Won", "Closed Lost")
s, r = ms(employee, "POST", "/areas/crm.deal_outcomes/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"won_stage": WON, "lost_stage": LOST}})
check("an Employee may not save", s in (401, 403), True)

print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
