"""Smoke seed, part 1 (local clone only): three synthetic candidates, a two-test plan with hand-written papers, the invitations.
Synthetic people: .invalid e-mail addresses and a one-page fake PDF. Nothing here sends a real message (the clone's mailer is the log).
Prints ids and statuses only, never a token."""
import json
import sys
import uuid
import urllib.error
import urllib.request

sys.path.insert(0, "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke")
import sapi  # noqa: E402

JOBROLE = 4342
POSTING = 383
STATE_FILE = sapi.SMOKE + "/smoke_state.json"
state = json.load(open(STATE_FILE)) if __import__("os").path.exists(STATE_FILE) else {}


def save():
    json.dump(state, open(STATE_FILE, "w"), indent=1)


def multipart(path, fields, file_field, file_name, file_bytes, who="admin"):
    s = sapi.session(who)
    b = "----smoke" + uuid.uuid4().hex
    base = {"token": s["token"], "sub_institute_id": s["sub_institute_id"], "syear": s["syear"], "user_id": s["user_id"], "user_profile_id": s["user_profile_id"], "type": "API"}
    parts = []
    for k, v in {**base, **fields}.items():
        parts.append(f'--{b}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode())
    parts.append(f'--{b}\r\nContent-Disposition: form-data; name="{file_field}"; filename="{file_name}"\r\nContent-Type: application/pdf\r\n\r\n'.encode() + file_bytes + b"\r\n")
    parts.append(f"--{b}--\r\n".encode())
    req = urllib.request.Request(sapi.BASE + path, data=b"".join(parts), method="POST",
                                 headers={"Content-Type": f"multipart/form-data; boundary={b}", "Accept": "application/json", "Authorization": "Bearer " + s["token"]})
    try:
        with urllib.request.urlopen(req, timeout=180) as r:
            return r.status, r.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace")


def candidate(first, last):
    email = f"smoke.{first.lower()}.{uuid.uuid4().hex[:5]}@example.invalid"
    pdf = b"%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"
    code, text = multipart("/api/job-applications", {"job_id": POSTING, "first_name": first, "last_name": last, "email": email, "mobile": "9000000001",
                           "current_location": "Ahmedabad", "status": "Shortlisted", "expected_salary": "50000", "experience": "3", "education": "B.Tech"}, "resume_path", "cv.pdf", pdf)
    row = sapi.sql(f"select id from talent_job_applications where email='{email}' order by id desc limit 1").split("\n")[-1]
    print(f"  application {first} {last}: HTTP {code}, id {row}")
    return int(row) if row.isdigit() else None


PAPERS = {
    1: [
        ("What is 15% of 240?", ["24", "30", "36", "40"], "36"),
        ("A train covers 60 km in 1.5 hours. What is its speed?", ["30 km/h", "40 km/h", "45 km/h", "90 km/h"], "40 km/h"),
        ("Find the next number: 2, 6, 12, 20, ?", ["28", "30", "32", "36"], "30"),
        ("Asha is taller than Bela and Bela is taller than Chitra. Who is the shortest?", ["Asha", "Bela", "Chitra", "Cannot say"], "Chitra"),
        ("Simplify 3/4 + 1/8.", ["7/8", "4/12", "1/2", "5/8"], "7/8"),
    ],
    2: [
        ("A shop gives 20% off a Rs 500 item. What is the price now?", ["Rs 380", "Rs 400", "Rs 420", "Rs 450"], "Rs 400"),
        ("If 3 pens cost Rs 36, what do 7 pens cost?", ["Rs 72", "Rs 80", "Rs 84", "Rs 96"], "Rs 84"),
        ("Which word does not belong: Mango, Apple, Carrot, Banana?", ["Mango", "Apple", "Carrot", "Banana"], "Carrot"),
        ("Complete the series: A, C, F, J, ?", ["M", "N", "O", "P"], "O"),
        ("A work takes 6 people 8 days. How many days will 12 people need?", ["2", "4", "6", "16"], "4"),
    ],
}


def main():
    print("1) three synthetic candidates for posting", POSTING)
    state["apps"] = {"alpha": candidate("Smoke", "Alpha"), "bravo": candidate("Smoke", "Bravo"), "charlie": candidate("Smoke", "Charlie")}
    save()

    print("2) the plan of two tests for role", JOBROLE)
    state["blueprints"] = {}
    for n, (title, pct) in enumerate([("Aptitude test", 60), ("Reasoning test", 70)], start=1):
        code, body = sapi.call("admin", "POST", "api/talent/assessment/blueprints", {
            "jobrole_id": JOBROLE, "title": title, "kind": "simple", "round_no": n, "pass_percent": pct, "weight": 1, "auto_advance": True,
            "valid_days": 7, "time_limit_minutes": 20, "total_marks": 5, "question_count": 5, "test_types": ["aptitude"]})
        print(f"  blueprint round {n}: HTTP {code} {sapi.short(body, 230)}")
        bid = (body.get("data") or {}).get("id") if isinstance(body, dict) else None
        if not bid:
            row = sapi.sql(f"select id from talent_assessment_blueprints where sub_institute_id=6 and jobrole_id={JOBROLE} and round_no={n} and deleted_at is null order by id desc limit 1").split("\n")[-1]
            bid = int(row) if row.isdigit() else None
        state["blueprints"][str(n)] = bid
        save()
        if not bid:
            print("  STOP: no blueprint id"); return
        questions = [{"question_text": q, "format": "mcq", "options": o, "correct_option": c, "max_score": 1} for (q, o, c) in PAPERS[n]]
        code, body = sapi.call("admin", "POST", f"api/talent/assessment/blueprints/{bid}/paper", {"title": title + " paper", "instructions": "Read each question and pick one answer.", "questions": questions})
        print(f"  paper saved: HTTP {code} {sapi.short(body, 200)}")
        code, body = sapi.call("admin", "POST", f"api/talent/assessment/blueprints/{bid}/paper/publish", {})
        print(f"  paper published: HTTP {code} {sapi.short(body, 200)}")

    print("3) invite Alpha and Bravo to test 1")
    for who in ("alpha", "bravo"):
        code, body = sapi.call("admin", "POST", f"api/talent/applications/{state['apps'][who]}/assessment/invite", {"blueprint_id": state["blueprints"]["1"]})
        print(f"  invite {who}: HTTP {code} {sapi.short(body, 260)}")
    save()
    print("done; state in smoke_state.json")


if __name__ == "__main__":
    main()
