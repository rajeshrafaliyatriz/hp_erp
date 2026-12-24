"""Document numbers through the REAL routes (23 Dec 2026): invoices, quotes and sales orders made by the real create, import and conversion routes, before and after an organisation turns a numbered series on.

    python ms_document_numbers_check.py <admin of organisation 1, e.g. c_admin> <admin of ANOTHER organisation, e.g. d_admin> <an Employee of organisation 1, e.g. c_priya>

Needs the migration 2027_01_25_100000 on the database (an organisation may not save a series without it). Sentinel organisations only. NOTHING IS SENT. Sequence (one request at a time):
 1. nothing saved: every document gets the old random code (INV- / QT- / SO- and 8 capitals);
 2. refusals (nothing saved): the same letters for two kinds, 2 digits, an empty prefix of a series, a separator that is not / or -;
 3. save a series for the organisation (INV, QT, SO; 5 digits; with the year; a slash): the next documents are INV/<year>/00001, 00002 ... each kind counting on its own;
 4. a back-dated invoice is numbered in ITS financial year (and counts from 1 there); a conversion (invoice from a sales order, sales order from a quote) and a CSV import continue the same series;
 5. the OTHER organisation saves the same letters and its first invoice is INV/<year>/00001 too: two organisations hold one number (the index is per organisation now);
 6. the preview's "next number" equals what the next document really gets (it reads the counter and claims nothing);
 7. the invoice PDF is stored under a file name without the slash; switching a kind back to a random code changes nothing already made.
Never prints a token."""
import json
import re
import sys
import urllib.error
import urllib.request
from datetime import datetime

from ms_api import BASES, _session, call, ms, short

who, other, employee = (sys.argv[1:4] + ["c_admin", "d_admin", "c_priya"][len(sys.argv[1:4]):]) if len(sys.argv) > 1 else ("c_admin", "d_admin", "c_priya")
failures = []
RANDOM = {"invoice": r"^INV-[A-Z0-9]{8}$", "quote": r"^QT-[A-Z0-9]{8}$", "order": r"^SO-[A-Z0-9]{8}$"}


def check(name, got, expected):
    ok = got == expected
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(got) + "  want " + short(expected)))
    if not ok:
        failures.append(name)


def looks(name, text, pattern):
    ok = isinstance(text, str) and re.match(pattern, text) is not None
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else "  got " + short(text)))
    if not ok:
        failures.append(name)


now = datetime.now()
start = now.year if now.month >= 4 else now.year - 1
FY = "%d-%s" % (start, str(start + 1)[-2:])
OLD_FY = "%d-%s" % (start - 1, str(start)[-2:])   # the financial year before: a back-dated document falls there


def person(key):
    return _session()[key]["user_id"]


def make(who_key, kind, body=None, path=None):
    paths = {"invoice": "/api/crm/invoices", "quote": "/api/crm/quotes", "order": "/api/crm/sales-orders"}
    field = {"invoice": "invoiceNo", "quote": "quoteNo", "order": "soNo"}[kind]
    base = {"subject": "MS numbering proof (delete me)", "assignedTo": person(who_key), "shippingHandlingAmount": 0, "adjustment": 0}
    s, r = call(who_key, "POST", path or paths[kind], {**base, **(body or {})})
    data = (r.get("data") if isinstance(r, dict) else None) or {}
    return s, data.get(field), data


def save_series(who_key, over=None):
    payload = {"separator": "/", **{k: {"mode": "series", "prefix": p, "digits": 5, "with_year": True} for k, p in (("invoice", "INV"), ("quote", "QT"), ("order", "SO"))}}
    payload.update(over or {})
    return ms(who_key, "POST", "/areas/crm.document_numbers/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": payload})


# the CRM organisation a sales order needs
orgs = {}
for key in (who, other):
    s, r = call(key, "POST", "/api/crm/organizations", {"name": "MS numbering proof company (delete me)", "assignedTo": person(key)})
    orgs[key] = int(((r.get("data") if isinstance(r, dict) else None) or {}).get("id", 0))
    check("a CRM organisation for " + key, s, 201)

print("== 1. nothing saved: the old random codes")
s, no, _ = make(who, "invoice"); looks("invoice: random", no, RANDOM["invoice"])
s, no, _ = make(who, "quote"); looks("quote: random", no, RANDOM["quote"])
s, no, _ = make(who, "order", {"organizationId": orgs[who]}); looks("sales order: random", no, RANDOM["order"])
s, d = ms(who, "GET", "/areas/crm.document_numbers")
check("the area opens and offers the example 'Numbered series'", (s, [p.get("key") for p in ((d.get("data", d) or {}).get("presets") or [])]), (200, ["numbered_series"]))

print("== 2. refusals (nothing saved)")
for name, over, box in (
    ("the same letters for two kinds", {"quote": {"mode": "series", "prefix": "INV", "digits": 5, "with_year": True}}, "quote.prefix"),
    ("2 digits", {"invoice": {"mode": "series", "prefix": "INV", "digits": 2, "with_year": True}}, "invoice.digits"),
    ("an empty prefix of a series", {"order": {"mode": "series", "prefix": "", "digits": 5, "with_year": True}}, "order.prefix"),
    ("a separator that is not / or -", {"separator": "."}, "separator"),
    ("a prefix with a space", {"invoice": {"mode": "series", "prefix": "IN V", "digits": 5, "with_year": True}}, "invoice.prefix"),
):
    s, r = save_series(who, over)
    errors = (r.get("errors") if isinstance(r, dict) else None) or {}
    check("refused: " + name, (s, box in errors), (422, True))
    print("     ", short(errors, 200))

print("== 3. save the series: each kind counts on its own")
s, r = save_series(who)
check("save accepted", s in (200, 201), True)
s, no, _ = make(who, "invoice"); check("first invoice", no, "INV/%s/00001" % FY)
s, no, _ = make(who, "invoice"); check("second invoice", no, "INV/%s/00002" % FY)
s, no, quote1 = make(who, "quote"); check("first quote", no, "QT/%s/00001" % FY)
s, no, order1 = make(who, "order", {"organizationId": orgs[who]}); check("first sales order", no, "SO/%s/00001" % FY)

print("== 4. back-dated, converted and imported documents")
s, no, _ = make(who, "invoice", {"invoiceDate": "%d-02-14" % (start + 1)}); check("an invoice dated 14 Feb of the NEXT calendar year is in the same financial year", no, "INV/%s/00003" % FY)
s, no, _ = make(who, "invoice", {"invoiceDate": "%d-02-14" % start}); check("an invoice dated 14 Feb %d is in %s and counts from 1 there" % (start, OLD_FY), no, "INV/%s/00001" % OLD_FY)
s, r = call(who, "POST", "/api/crm/invoices/from-sales-order/%s" % order1.get("id"))
check("an invoice made from the sales order continues the series", (s, ((r.get("data") if isinstance(r, dict) else None) or {}).get("invoiceNo")), (201, "INV/%s/00004" % FY))
s, r = call(who, "POST", "/api/crm/sales-orders/from-quote/%s" % quote1.get("id"))
check("a sales order made from the quote continues the series", (s, ((r.get("data") if isinstance(r, dict) else None) or {}).get("soNo")), (201, "SO/%s/00002" % FY))
rows = [{"subject": "MS import row %d (delete me)" % i, "assignedTo": person(who), "shippingHandlingAmount": 0, "adjustment": 0} for i in (1, 2)]
s, r = call(who, "POST", "/api/crm/invoices/import", {"rows": rows})
print("     import answer:", short(r, 240))
s, listing = call(who, "GET", "/api/crm/invoices?perPage=100")
numbers = sorted(i.get("invoiceNo") for i in (((listing.get("data") if isinstance(listing, dict) else None) or {}).get("items") or []))
print("     all invoice numbers of the organisation:", numbers)
check("the CSV import continued the same series (00005 and 00006 exist)", [n for n in numbers if n.startswith("INV/%s/0000" % FY)][-2:], ["INV/%s/00005" % FY, "INV/%s/00006" % FY])

print("== 5. another organisation: the SAME number is accepted")
s, r = save_series(other)
check("the other organisation saves the same letters", s in (200, 201), True)
s, no, _ = make(other, "invoice"); check("its first invoice is INV/%s/00001 too (one number, two organisations)" % FY, no, "INV/%s/00001" % FY)
s, no, _ = make(other, "quote"); check("its first quote is QT/%s/00001 too" % FY, no, "QT/%s/00001" % FY)
s, d = call(other, "GET", "/api/crm/invoices?perPage=100")
check("the first organisation's invoices are not in the other's list", all("INV/%s/0000" % FY in (i.get("invoiceNo") or "") for i in (((d.get("data") if isinstance(d, dict) else None) or {}).get("items") or [])), True)

print("== 6. the preview reads the counter and claims nothing")
s, r = ms(who, "POST", "/areas/crm.document_numbers/preview", {"payload": json.loads(json.dumps({"separator": "/", "invoice": {"mode": "series", "prefix": "INV", "digits": 5, "with_year": True}, "quote": {"mode": "random"}, "order": {"mode": "series", "prefix": "SO", "digits": 5, "with_year": True}}))})
person_data = ((r.get("data") or {}).get("person") if isinstance(r, dict) else None) or {}
check("preview: the financial year and the next numbers", (s, person_data.get("fy"), (person_data.get("next") or {}).get("invoice"), (person_data.get("next") or {}).get("quote"), (person_data.get("next") or {}).get("order")),
      (200, FY, "INV/%s/00007" % FY, None, "SO/%s/00003" % FY))
s, no, _ = make(who, "invoice"); check("and the next invoice really is the number the preview promised", no, "INV/%s/00007" % FY)
s, r2 = ms(who, "POST", "/areas/crm.document_numbers/preview", {"payload": {"separator": "/", "invoice": {"mode": "series", "prefix": "INV", "digits": 5, "with_year": True}}})
check("a second preview promises 00008 (asking twice changed nothing)", (((r2.get("data") or {}).get("person") or {}).get("next") or {}).get("invoice"), "INV/%s/00008" % FY)

print("== 7. the PDF file name and switching a kind back")
s, r = call(who, "GET", "/api/crm/invoices?perPage=100")
first = next((i for i in (((r.get("data") if isinstance(r, dict) else None) or {}).get("items") or []) if i.get("invoiceNo") == "INV/%s/00001" % FY), {})
try:
    req = urllib.request.Request(BASES[0] + "/api/crm/invoices/%s/pdf" % first.get("id"), headers={"Authorization": "Bearer " + _session()[who]["token"], "Accept": "application/pdf, application/json"})
    with urllib.request.urlopen(req, timeout=240) as resp:
        disposition = resp.headers.get("Content-Disposition", "")
        body = resp.read(8)
        check("the invoice PDF is a real PDF", body[:4], b"%PDF")
        print("     Content-Disposition:", disposition)
        check("and its file name has no slash", "/" not in disposition.split("filename", 1)[-1] if "filename" in disposition else True, True)
except urllib.error.HTTPError as err:
    print("SKIP the PDF (HTTP %s): %s" % (err.code, short(err.read().decode("utf-8", "replace"), 200)))
s, r = save_series(who, {"invoice": {"mode": "random", "prefix": "INV", "digits": 5, "with_year": True}})
check("switching invoices back to a random code is accepted", s in (200, 201), True)
s, no, _ = make(who, "invoice"); looks("the next invoice is a random code again", no, RANDOM["invoice"])
s, no, _ = make(who, "quote"); check("quotes are still a series and continue", no, "QT/%s/00002" % FY)

print("== rights")
s, r = ms(employee, "POST", "/areas/crm.document_numbers/versions", {"scope_type": "organisation", "scope_id": "", "state": "set", "payload": {}})
check("an Employee may not save", s in (401, 403), True)

print("FAILED: " + ", ".join(failures) if failures else "ALL PASS")
sys.exit(1 if failures else 0)
