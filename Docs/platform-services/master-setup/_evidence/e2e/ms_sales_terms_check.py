"""Quote and invoice terms through the REAL routes and the REAL expiry pass (23 Dec 2026). NOTHING IS SENT.

    python ms_sales_terms_check.py <admin of the organisation, e.g. c_admin> <admin of ANOTHER organisation, e.g. d_admin> <an Employee of the first, e.g. c_priya>

 1. nothing saved: a quote made with no valid-till date and an invoice with no dates have none, and the expiry pass does nothing even to quotes long past their date;
 2. refusals next to their box (0 or 3651 quote days, -1 or 366 payment days, text);
 3. the preview works the two example dates out on the organisation's clock and counts the open quotes the next pass would move (not an Accepted one, not one that already led to a sales order);
 4. the numbers (15 days, 45 days) are saved through the real Master Setup API: a quote with no date gets today + 15, an invoice with no dates today + 45, an invoice dated 14 Feb 2027 is due 31 Mar 2027, a TYPED date always wins; the conversion (invoice from a sales order) and both CSV imports fill the same way;
 5. the real pass (QuoteSweep::run for this organisation only): the open quotes past their date become Expired and leave the stage-history row; an Accepted one and one that has a sales order stay; the count equals the preview's; a second pass changes nothing;
 6. another organisation with nothing saved is untouched by its own pass; turned off again, a new quote gets no date and a pass moves nothing.
The organisation's day is Asia/Kolkata (its default zone). Sentinel organisations only. Never prints a token."""
import json
import subprocess
import sys
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

from ms_api import _session, call, ms, short

HERE = __file__.replace("ms_sales_terms_check.py", "")
who, other, employee = (sys.argv[1:4] + ["c_admin", "d_admin", "c_priya"][len(sys.argv[1:4]):]) if len(sys.argv) > 1 else ("c_admin", "d_admin", "c_priya")
SESSION = _session()
tenant, other_tenant = SESSION[who]["tenant"], SESSION[other]["tenant"]
TODAY = datetime.now(ZoneInfo("Asia/Kolkata")).date()
failures = []


def check(name, got, want):
    ok = got == want
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(want)))
    if not ok:
        failures.append(name)


def plus(days, start=None):
    return ((start or TODAY) + timedelta(days=days)).isoformat()


def data_of(r):
    return (r.get("data") if isinstance(r, dict) else None) or {}


def quote(key, stage="Draft", valid_till=None, extra=None):
    body = {"subject": "MS sales terms proof (delete me)", "assignedTo": SESSION[key]["user_id"], "shippingHandlingAmount": 0, "adjustment": 0, "quoteStage": stage}
    if valid_till is not None:
        body["validTill"] = valid_till
    s, r = call(key, "POST", "/api/crm/quotes", {**body, **(extra or {})})
    return s, data_of(r)


def invoice(key, invoice_date=None, due_date=None):
    body = {"subject": "MS sales terms proof (delete me)", "assignedTo": SESSION[key]["user_id"], "shippingHandlingAmount": 0, "adjustment": 0}
    if invoice_date is not None:
        body["invoiceDate"] = invoice_date
    if due_date is not None:
        body["dueDate"] = due_date
    s, r = call(key, "POST", "/api/crm/invoices", body)
    return s, data_of(r)


def find(key, kind, subject):
    """Rows of a list found by their words: the lists are paged at 20 and a proof organisation holds many rows."""
    s, r = call(key, "GET", "/api/crm/%s?search=%s&perPage=100" % (kind, subject.replace(" ", "%20")))
    return [x for x in (data_of(r).get("items") or []) if x.get("subject") == subject]


def stage_of(key, quote_id):
    s, r = call(key, "GET", "/api/crm/quotes/%s" % quote_id)
    return data_of(r).get("quoteStage")


def sweep(tenant_id):
    out = subprocess.run(["php", HERE + "ms_quote_sweep_run.php", str(tenant_id)], capture_output=True, text=True, timeout=300)
    try:
        return json.loads(out.stdout.strip().splitlines()[-1])
    except Exception:
        return {"error": (out.stdout + out.stderr)[-300:]}


def preview(key, payload):
    s, r = ms(key, "POST", "/areas/crm.sales_terms/preview", {"payload": payload})
    return s, ((r.get("data") or {}).get("person") if isinstance(r, dict) else None) or {}


def save(key, payload):
    return ms(key, "POST", "/areas/crm.sales_terms/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": payload})


s, base = preview(who, {"quote_valid_days": 15})
baseline = base.get("quotes_to_expire") or 0
print("== 1. nothing saved (open quotes already past their date before this run: %s)" % baseline)
s, q = quote(who)
check("a quote with no date keeps none", (s, q.get("validTill")), (201, None))
s, i = invoice(who)
check("an invoice with no dates keeps none", (s, i.get("dueDate")), (201, None))
s, org = call(who, "POST", "/api/crm/organizations", {"name": "MS sales terms proof company %s (delete me)" % datetime.now().strftime("%H%M%S"), "assignedTo": SESSION[who]["user_id"]})
org_id = int(data_of(org).get("id", 0))
check("a CRM organisation for the sales order", (s, org_id > 0), (201, True))
s, old_draft = quote(who, "Draft", "2026-12-01")
s, old_sent = quote(who, "Sent", "2026-12-02")
s, old_accepted = quote(who, "Accepted", "2026-12-03")
s, old_converted = quote(who, "Sent", "2026-12-04")
s, so = call(who, "POST", "/api/crm/sales-orders/from-quote/%s" % old_converted.get("id"))
check("a sales order is made from the fourth old quote", s, 201)
res = sweep(tenant)
check("the expiry pass does nothing for an organisation with nothing saved, whatever dates its quotes carry", (res.get("checked"), res.get("expired")), (0, 0))
check("the old Draft is still Draft", stage_of(who, old_draft.get("id")), "Draft")

print("== 2. refusals (nothing saved)")
for name, payload, box in (("0 quote days", {"quote_valid_days": 0}, "quote_valid_days"), ("3651 quote days", {"quote_valid_days": 3651}, "quote_valid_days"), ("text", {"quote_valid_days": "many"}, "quote_valid_days"),
                           ("-1 payment days", {"payment_days": -1}, "payment_days"), ("366 payment days", {"payment_days": 366}, "payment_days")):
    s, r = save(who, payload)
    errors = (r.get("errors") if isinstance(r, dict) else None) or {}
    check("refused: " + name, (s, box in errors), (422, True))
    print("     ", short(errors, 200))

print("== 3. the preview, on the organisation's clock")
s, p = preview(who, {"quote_valid_days": 15, "payment_days": 45})
check("the two example dates", (s, p.get("quote_valid_till"), p.get("invoice_due")), (200, plus(15), plus(45)))
check("open quotes the next pass would move: this run's old Draft and old Sent (not the Accepted one, not the one with a sales order) on top of the %s already there" % baseline, p.get("quotes_to_expire"), baseline + 2)
s, p0 = preview(who, {"payment_days": 45})
check("with no quote days there is nothing to count", (s, p0.get("quote_valid_till"), p0.get("quotes_to_expire")), (200, None, None))
expected_expire = p.get("quotes_to_expire")

print("== 4. save 15 and 45 through the real API, then make documents")
s, r = save(who, {"quote_valid_days": 15, "payment_days": 45})
check("save accepted", s in (200, 201), True)
s, q = quote(who)
check("a quote with no date gets today + 15 (%s)" % plus(15), (s, q.get("validTill")), (201, plus(15)))
s, q = quote(who, valid_till="2027-06-30")
check("a typed valid-till date wins", (s, q.get("validTill")), (201, "2027-06-30"))
s, i = invoice(who)
check("an invoice with no dates is due today + 45 (%s)" % plus(45), (s, i.get("dueDate")), (201, plus(45)))
s, i = invoice(who, invoice_date="2027-02-14")
check("an invoice dated 14 Feb 2027 is due 31 Mar 2027", (s, i.get("dueDate")), (201, "2027-03-31"))
s, i = invoice(who, due_date="2027-01-01")
check("a typed due date wins", (s, i.get("dueDate")), (201, "2027-01-01"))
s, so2 = call(who, "POST", "/api/crm/sales-orders", {"subject": "MS sales terms order (delete me)", "assignedTo": SESSION[who]["user_id"], "organizationId": org_id, "shippingHandlingAmount": 0, "adjustment": 0})
so_id = data_of(so2).get("id")
s, r = call(who, "POST", "/api/crm/invoices/from-sales-order/%s" % so_id)
check("an invoice made from a sales order is due today + 45", (s, data_of(r).get("dueDate")), (201, plus(45)))
rows = [{"subject": "MS import row (delete me)", "assignedTo": SESSION[who]["user_id"], "shippingHandlingAmount": 0, "adjustment": 0},
        {"subject": "MS import row typed (delete me)", "assignedTo": SESSION[who]["user_id"], "shippingHandlingAmount": 0, "adjustment": 0, "dueDate": "2027-01-15"}]
s, r = call(who, "POST", "/api/crm/invoices/import", {"rows": rows})
due_by_subject = {x.get("subject"): x.get("dueDate") for subject in ("MS import row (delete me)", "MS import row typed (delete me)") for x in find(who, "invoices", subject)}
check("the invoice CSV import fills the empty row and keeps the typed one", (due_by_subject.get("MS import row (delete me)"), due_by_subject.get("MS import row typed (delete me)")), (plus(45), "2027-01-15"))
qrows = [{"subject": "MS quote import row (delete me)", "assignedTo": SESSION[who]["user_id"], "shippingHandlingAmount": 0, "adjustment": 0}]
s, r = call(who, "POST", "/api/crm/quotes/import", {"rows": qrows})
check("the quote CSV import fills the empty row", [x.get("validTill") for x in find(who, "quotes", "MS quote import row (delete me)")][-1:], [plus(15)])

print("== 5. the real expiry pass")
res = sweep(tenant)
check("it moved exactly the number the preview promised (%s)" % expected_expire, res.get("expired"), expected_expire)
check("the old Draft and the old Sent are Expired", (stage_of(who, old_draft.get("id")), stage_of(who, old_sent.get("id"))), ("Expired", "Expired"))
check("the Accepted one stays Accepted", stage_of(who, old_accepted.get("id")), "Accepted")
check("the one that already has a sales order stays Sent", stage_of(who, old_converted.get("id")), "Sent")
s, h = call(who, "GET", "/api/crm/quotes/%s/stage-history" % old_draft.get("id"))
rows_h = data_of(h) if isinstance(data_of(h), list) else (h.get("data") if isinstance(h, dict) else None)
print("     stage history of the old Draft:", short(h, 300))
res2 = sweep(tenant)
check("a second pass changes nothing", (res2.get("checked"), res2.get("expired")), (0, 0))

print("== 6. another organisation untouched; turned off again")
s, d_old = quote(other, "Draft", "2026-12-01")
res_d = sweep(other_tenant)
check("the other organisation (nothing saved) is untouched by its own pass", (res_d.get("expired"), stage_of(other, d_old.get("id"))), (0, "Draft"))
s, r = save(who, {"quote_valid_days": None, "payment_days": None})
check("turning both off is accepted", s in (200, 201), True)
s, q = quote(who)
check("a new quote gets no date again", (s, q.get("validTill")), (201, None))
s, c_old = quote(who, "Draft", "2026-11-01")
res3 = sweep(tenant)
check("and the pass moves nothing for an organisation that has no saved number", (res3.get("expired"), stage_of(who, c_old.get("id"))), (0, "Draft"))
s, r = ms(employee, "POST", "/areas/crm.sales_terms/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {"payment_days": 1}})
check("an Employee may not save", s in (401, 403), True)

print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
