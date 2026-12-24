"""Loss reasons through the REAL routes (23 Dec 2026). NOTHING IS SENT.

    python ms_loss_reasons_check.py <admin of the organisation, e.g. c_admin> <admin of ANOTHER organisation, e.g. d_admin> <an Employee of the first, e.g. c_priya>

 1. nothing saved: the pipeline answer lists the standard seven; a deal moved to Closed Lost needs a written reason or a code, and an invented code is refused;
 2. refusals next to their row (an empty words box, over 60 characters, a `<`, the same words twice, 21 reasons, an invented code), nothing saved;
 3. the preview gives each new reason the code the server would make (a Gujarati-only label gets `reason`, not a refusal);
 4. the organisation's own list and the switch "a reason is required" are saved through the real API: the pipeline lists them in the order chosen; a deal cannot be lost without a code; a code of the list is accepted and fills the written reason with its label; a standard code that is NOT in the list is refused;
 5. another organisation still has the standard seven; the switch turned off again accepts a written reason alone; an Employee may not save.
Sentinel organisations only. Never prints a token."""
import sys

from ms_api import _session, call, ms, short

who, other, employee = (sys.argv[1:4] + ["c_admin", "d_admin", "c_priya"][len(sys.argv[1:4]):]) if len(sys.argv) > 1 else ("c_admin", "d_admin", "c_priya")
SESSION = _session()
failures = []
STANDARD = ["price", "no_budget", "no_decision", "competitor", "timing", "no_response", "other"]


def check(name, got, want):
    ok = got == want
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(want)))
    if not ok:
        failures.append(name)


def data_of(r):
    return (r.get("data") if isinstance(r, dict) else None) or {}


def pipeline_reasons(key):
    s, r = call(key, "GET", "/api/crm/opportunities/pipeline")
    return s, [(x.get("code"), x.get("label")) for x in (data_of(r).get("lossReasons") or [])]


def opportunity(key, name="MS loss reason proof (delete me)"):
    s, r = call(key, "POST", "/api/crm/opportunities", {"name": name, "assignedTo": SESSION[key]["user_id"], "salesStage": "Prospecting", "amount": 1000})
    return s, data_of(r)


def lose(key, opp_id, **extra):
    return call(key, "PUT", "/api/crm/opportunities/%s/stage" % opp_id, {"salesStage": "Closed Lost", **extra})


def save(key, payload):
    return ms(key, "POST", "/areas/crm.loss_reasons/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": payload})


print("== 1. nothing saved: the standard seven and today's rules")
s, listed = pipeline_reasons(who)
check("the pipeline lists the standard seven in their order", (s, [c for c, _ in listed]), (200, STANDARD))
print("     labels:", [l for _, l in listed])
s, o1 = opportunity(who)
s2, r = lose(who, o1.get("id"))
check("lost with no reason at all is refused", s2, 422)
print("     ", short(r, 160))
s2, r = lose(who, o1.get("id"), closeReason="They found it too expensive")
check("a written reason alone is enough while the switch is off", s2, 200)
s, o2 = opportunity(who)
s2, r = lose(who, o2.get("id"), lossReasonCode="price")
d = data_of(r)
check("a code of the standard list is accepted and fills the written reason with its label", (s2, (d.get("loss_reason") or {}).get("code"), d.get("closeReason") or d.get("close_reason")), (200, "price", "Price too high"))
s, o3 = opportunity(who)
s2, r = lose(who, o3.get("id"), lossReasonCode="made_up")
check("an invented code is refused", s2, 422)

print("== 2. refusals (nothing saved)")
for name, payload, key in (
    ("an empty words box", {"reasons": [{"label": "Price too high"}, {"label": ""}], "required": False}, "reasons.1.label"),
    ("a label of 61 characters", {"reasons": [{"label": "x" * 61}], "required": False}, "reasons.0.label"),
    ("a label with <", {"reasons": [{"label": "<b>Price</b>"}], "required": False}, "reasons.0.label"),
    ("the same words twice (capitals do not count)", {"reasons": [{"label": "Price"}, {"label": "price"}], "required": False}, None),
    ("21 reasons", {"reasons": [{"label": "Reason %d" % n} for n in range(21)], "required": False}, None),
    ("an invented code", {"reasons": [{"code": "made_up", "label": "Price"}], "required": False}, None),
):
    s, r = save(who, payload)
    errors = (r.get("errors") if isinstance(r, dict) else None) or {}
    check("refused: " + name, (s, bool(errors) and (key is None or key in errors)), (422, True))
    print("     ", short(errors, 230))

print("== 3. the preview gives each new reason its code")
mine = {"reasons": [{"code": "price", "label": "Price too high"}, {"label": "Competitor won"}, {"label": "Budget frozen"}, {"label": "ભાવ વધારે"}], "required": True}
s, r = ms(who, "POST", "/areas/crm.loss_reasons/preview", {"payload": mine})
person = ((r.get("data") or {}).get("person") if isinstance(r, dict) else None) or {}
got = [(x.get("code"), x.get("label")) for x in (person.get("reasons") or [])]
check("preview: the standard code is kept, new words get a code, Gujarati-only words get `reason`", (s, got), (200, [("price", "Price too high"), ("competitor_won", "Competitor won"), ("budget_frozen", "Budget frozen"), ("reason", "ભાવ વધારે")]))
check("preview: the switch", person.get("required"), True)

print("== 4. save the organisation's own list and the switch through the real API")
s, r = save(who, mine)
check("save accepted", s in (200, 201), True)
s, listed = pipeline_reasons(who)
check("the pipeline now lists exactly the organisation's list, in its order", (s, [c for c, _ in listed]), (200, ["price", "competitor_won", "budget_frozen", "reason"]))
s, o4 = opportunity(who)
s2, r = lose(who, o4.get("id"))
check("with the switch on, a deal cannot be lost without a code", s2, 422)
print("     ", short(r, 200))
s2, r = lose(who, o4.get("id"), closeReason="They found it too expensive")
check("a written reason alone is no longer enough", s2, 422)
s2, r = lose(who, o4.get("id"), lossReasonCode="budget_frozen")
d = data_of(r)
check("a code of the organisation's list is accepted and fills the written reason", (s2, (d.get("loss_reason") or {}).get("label"), d.get("closeReason") or d.get("close_reason")), (200, "Budget frozen", "Budget frozen"))
s, o5 = opportunity(who)
s2, r = lose(who, o5.get("id"), lossReasonCode="no_budget")
check("a standard code that is NOT in the organisation's list is refused", s2, 422)
s2, r = lose(who, o5.get("id"), lossReasonCode="reason")
check("the Gujarati reason's code works", s2, 200)
s, lst = call(who, "GET", "/api/crm/opportunities?perPage=100")
items = data_of(lst).get("items") or []
labels = {x.get("id"): (x.get("loss_reason") or {}).get("label") for x in items}
check("the list shows each deal's reason by the organisation's words (old deal: price)", (labels.get(o2.get("id")), labels.get(o5.get("id"))), ("Price too high", "ભાવ વધારે"))

print("== 5. another organisation, the switch off again, rights")
s, listed = pipeline_reasons(other)
check("another organisation still has the standard seven", (s, [c for c, _ in listed]), (200, STANDARD))
s, r = save(who, {"reasons": mine["reasons"], "required": False})
check("the switch turned off again is accepted", s in (200, 201), True)
s, o6 = opportunity(who)
s2, r = lose(who, o6.get("id"), closeReason="Customer went quiet")
check("with the switch off a written reason alone is enough again", s2, 200)
s, r = ms(employee, "POST", "/areas/crm.loss_reasons/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"required": True}})
check("an Employee may not save", s in (401, 403), True)

print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
