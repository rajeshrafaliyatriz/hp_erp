"""Transition rules through the real HTTP endpoints, on the LOCAL clone. Synthetic candidates only."""
import sys, uuid
sys.path.insert(0, ".")
import lifecycle_api as L
api = L.api

POSTING = int(sys.argv[1]) if len(sys.argv) > 1 else 372


def new_application(label, status="Shortlisted"):
    email = f"e2e.{label}.{uuid.uuid4().hex[:6]}@example.invalid"
    pdf = b"%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"
    L.multipart("/api/job-applications", {"job_id": POSTING, "first_name": "E2E", "last_name": "T" + label, "email": email, "mobile": "9000000000",
                "current_location": "Ahmedabad", "status": status}, "resume_path", "cv.pdf", pdf)
    return int(L.sql(f"select id from talent_job_applications where email='{email}' order by id desc limit 1").split("\n")[-1])


def status(app_id):
    return L.sql(f"select status from talent_job_applications where id={app_id}").split("\n")[-1]


def show(label, code, text):
    print(f"{label:62} -> {code}  {text[:110].replace(chr(10), ' ')}")


a = new_application("a")
print("application", a, "starts as", status(a))

c, t = api.call("admin", "PUT", f"api/job-applications/{a}", {"status": "Hired"}, {"type": "API"})
show("board drag to Hired, no offer, no acceptance (PUT)", c, t)
c, t = api.call("admin", "POST", f"api/job-applications/{a}/status", {"status": "Hired"}, {"type": "API"})
show("status endpoint to Hired (POST /status)", c, t)
c, t = api.call("admin", "POST", f"api/job-applications/{a}/status", {"status": "Offered"}, {"type": "API"})
show("drag to Offered when no offer exists", c, t)
print("   status still:", status(a))

c, t = api.call("admin", "POST", "api/talent-offers", {"application_id": a, "job_id": POSTING, "position": "P1", "salary": "40000", "start_date": "2027-02-01",
                "sub_institute_id": 6, "user_id": 28, "type": "API"}, {"type": "API"})
first = int(L.sql(f"select id from talent_offers where application_id={a} order by id desc limit 1").split("\n")[-1])
print("offer 1 created ->", c, "| application status now:", status(a), "(Offered by itself)")

c, t = api.call("admin", "POST", "api/talent-offers", {"application_id": a, "job_id": POSTING, "position": "P2", "salary": "45000", "start_date": "2027-02-01",
                "sub_institute_id": 6, "user_id": 28, "type": "API"}, {"type": "API"})
second = int(L.sql(f"select id from talent_offers where application_id={a} order by id desc limit 1").split("\n")[-1])
print("offer 2 created ->", c, "| offer 1 status:", L.sql(f"select status from talent_offers where id={first}").split("\n")[-1], "(superseded, row kept) | offer 2:", L.sql(f"select status from talent_offers where id={second}").split("\n")[-1])

c, t = api.call("admin", "POST", f"api/talent-offers/{first}/accept", {}, {"type": "API"})
show("accept the SUPERSEDED offer 1", c, t)
c, t = api.call("admin", "POST", f"api/talent-offers/{second}/accept", {}, {"type": "API"})
show("accept offer 2", c, t)
print("   application status:", status(a), "| employee:", L.sql(f"select accepted_employee_id from talent_offer_acceptances where offer_id={second}").split("\n")[-1])

c, t = api.call("admin", "POST", f"api/job-applications/{a}/status", {"status": "Rejected"}, {"type": "API"})
show("move the HIRED application to Rejected", c, t)
c, t = api.call("admin", "POST", f"api/talent-offers/{second}/reject", {"type": "API"}, {"type": "API"})
show("reject the ACCEPTED offer", c, t)
c, t = api.call("admin", "POST", "api/talent-offers", {"application_id": a, "job_id": POSTING, "position": "P3", "salary": "1", "start_date": "2027-02-01",
                "sub_institute_id": 6, "user_id": 28, "type": "API"}, {"type": "API"})
show("make a 3rd offer to the already-hired candidate", c, t)
print("   offers of that application kept:", L.sql(f"select count(*) from talent_offers where application_id={a}").split("\n")[-1], "| acceptance rows:", L.sql(f"select count(*) from talent_offer_acceptances where application_id={a}").split("\n")[-1])

b = new_application("b")
L.sql(f"update talent_job_applications set status='Rejected' where id={b}")
c, t = api.call("admin", "POST", "api/talent-offers", {"application_id": b, "job_id": POSTING, "position": "P", "salary": "1", "start_date": "2027-02-01",
                "sub_institute_id": 6, "user_id": 28, "type": "API"}, {"type": "API"})
show("offer to a REJECTED candidate", c, t)
