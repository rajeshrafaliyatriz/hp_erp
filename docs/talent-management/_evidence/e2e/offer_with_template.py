"""Make a real offer through the API on the LOCAL clone, with and without an offer-letter template, and read the PDF that was produced.
usage: python offer_with_template.py <posting_id> <template_id|none> [label]
Needs the minted sessions (mint_session.php) and the clone servers. The e-mail gate is the clone's (MAIL_MAILER=log): nothing is sent. The PDF lands in the
clone's local 'spaces' folder (DO_SPACES_DRIVER=local), never in the company bucket. Prints what the offer row says and the text of the PDF (first 900 chars)."""
import glob, json, os, re, subprocess, sys, uuid, urllib.request, urllib.error

sys.path.insert(0, os.path.dirname(__file__))
import api
from lifecycle_api import multipart, sql  # same helpers as the lifecycle script

posting = int(sys.argv[1])
template = sys.argv[2]
label = sys.argv[3] if len(sys.argv) > 3 else 'tpl'
email = f"e2e.{label}.{uuid.uuid4().hex[:6]}@example.invalid"
pdf = b"%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"

c, t = multipart("/api/job-applications", {"job_id": posting, "first_name": "Priya", "last_name": "Sharma & O'Neil", "email": email, "mobile": "9000000000",
                 "current_location": "Ahmedabad", "status": "Shortlisted", "expected_salary": "50000"}, "resume_path", "cv.pdf", pdf)
print("application ->", c, t[:100].replace("\n", " "))
app_id = int(sql(f"select id from talent_job_applications where email='{email}' order by id desc limit 1").split("\n")[-1])

body = {"application_id": app_id, "job_id": posting, "position": "Senior Developer", "salary": "INR 18,00,000 per year", "start_date": "2027-01-15",
        "sub_institute_id": 6, "user_id": 28, "type": "API"}
if template != 'none':
    body["template_id"] = template
c, t = api.call("admin", "POST", "api/talent-offers", body, {"type": "API"})
print("offer       ->", c, t[:220].replace("\n", " "))
row = sql(f"select id, template_id, status, offer_letter_url from talent_offers where application_id={app_id} order by id desc limit 1").split("\n")[-1]
print("offer row   ->", row)
offer_id = row.split("\t")[0]
files = sorted(glob.glob(r"D:/dev/talent-e2e-db/spaces/**/offer_letter_%s_*.pdf" % offer_id, recursive=True))
print("pdf file    ->", files[-1] if files else None)
if files:
    try:
        from pypdf import PdfReader
        text = "\n".join(p.extract_text() for p in PdfReader(files[-1]).pages)
        print("pdf text    ->", re.sub(r"\s+", " ", text)[:900])
    except Exception as e:  # pypdf may not be installed
        print("pdf text    -> (could not read: %s) size=%d bytes" % (e, os.path.getsize(files[-1])))
