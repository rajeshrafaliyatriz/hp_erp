"""Talent lifecycle through the API, on the LOCAL clone only (backend started with e2e_env.sh). Synthetic data: .invalid e-mail, a 1-page fake PDF.
Run: python lifecycle_api.py <posting_id> <label>
Steps: application (HR form route, multipart) -> shortlist -> offer (NO manager named) -> HR accept -> print what the new employee received.
Never prints a token. Prints ids and column values of the synthetic person only."""
import json, sys, uuid, urllib.request, urllib.error, urllib.parse, subprocess

SCRATCH = "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad"
sys.path.insert(0, SCRATCH)
import api  # noqa: E402

MYSQL = ["C:/xampp/mysql/bin/mysql.exe", "-h", "127.0.0.1", "-P", "3307", "-u", "root", "hp_erp_e2e", "--batch"]


def sql(q):
    out = subprocess.run(MYSQL + ["-e", q], capture_output=True, text=True).stdout.strip()
    return out


def multipart(path, fields, file_field, file_name, file_bytes, who="admin"):
    s = json.load(open(f"{SCRATCH}/session_{who}.json", encoding="utf-8"))["userData"]
    b = "----e2e" + uuid.uuid4().hex
    parts = []
    base = {"token": s["token"], "sub_institute_id": s["sub_institute_id"], "syear": s["syear"], "user_id": s["user_id"], "user_profile_id": s["user_profile_id"], "type": "API"}
    for k, v in {**base, **fields}.items():
        parts.append(f'--{b}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode())
    parts.append(f'--{b}\r\nContent-Disposition: form-data; name="{file_field}"; filename="{file_name}"\r\nContent-Type: application/pdf\r\n\r\n'.encode() + file_bytes + b"\r\n")
    parts.append(f"--{b}--\r\n".encode())
    req = urllib.request.Request(api.BASE + path, data=b"".join(parts), method="POST",
                                 headers={"Content-Type": f"multipart/form-data; boundary={b}", "Accept": "application/json", "Authorization": "Bearer " + s["token"]})
    try:
        with urllib.request.urlopen(req, timeout=180) as r:
            return r.status, r.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace")


def main():
    posting = int(sys.argv[1])
    label = sys.argv[2] if len(sys.argv) > 2 else "run"
    email = f"e2e.{label}.{uuid.uuid4().hex[:6]}@example.invalid"
    pdf = b"%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"

    c, t = multipart("/api/job-applications", {"job_id": posting, "first_name": "E2E", "last_name": f"Candidate{label}", "email": email, "mobile": "9000000000",
                     "current_location": "Ahmedabad", "status": "Shortlisted", "expected_salary": "50000"}, "resume_path", "cv.pdf", pdf)
    print("1 application  ->", c, t[:120].replace("\n", " "))
    app_id = sql(f"select id from talent_job_applications where email='{email}' order by id desc limit 1")
    app_id = int(app_id.split("\n")[-1]) if app_id else None
    print("  application id:", app_id)
    if not app_id:
        return

    c, t = api.call("admin", "POST", "api/talent-offers", {"application_id": app_id, "job_id": posting, "position": "E2E Position", "salary": "50000",
                    "start_date": "2027-01-15", "sub_institute_id": 6, "user_id": 28, "type": "API"}, {"type": "API"})
    print("2 offer        ->", c, t[:160].replace("\n", " "))
    offer_id = sql(f"select id from talent_offers where application_id={app_id} order by id desc limit 1").split("\n")[-1]
    offer_id = int(offer_id) if offer_id.isdigit() else None
    print("  offer id:", offer_id, "status:", sql(f"select status from talent_offers where id={offer_id}").split('\n')[-1] if offer_id else None)
    if not offer_id:
        return

    c, t = api.call("admin", "POST", f"api/talent-offers/{offer_id}/accept", {}, {"type": "API"})
    print("3 HR accepts   ->", c, t[:300].replace("\n", " "))

    print("4 what the new employee received (tbluser) vs the requisition:")
    print(sql(f"select u.id, u.department_id, u.allocated_standards as jobrole, u.jobtitle_id, u.reporting_manager_id as manager, u.location_id, u.joined_date, u.user_profile_id, u.status "
              f"from tbluser u where u.email='{email}'"))
    print("  requisition chose:")
    print(sql(f"select id, department_id, jobrole_id, hiring_manager_id, location from talent_job_postings where id={posting}"))
    print("  acceptance row:", sql(f"select decision, accepted_employee_id from talent_offer_acceptances where offer_id={offer_id}").replace("\n", " | "))
    print("  application status now:", sql(f"select status from talent_job_applications where id={app_id}").split("\n")[-1])
    print("  events:", sql(f"select type, count(*) from g2g_event where entity_type='employee' and entity_id in (select id from tbluser where email='{email}') group by type").replace("\n", " | "))
    print(f"RESULT label={label} email={email} application={app_id} offer={offer_id}")


if __name__ == "__main__":
    main()
