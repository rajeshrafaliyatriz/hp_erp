"""The closure run of 24 Dec 2026 (BE-1, BE-2 and the lead's follow-ups) through the REAL HTTP stack, on the LOCAL clone only.

Backend: 127.0.0.1:8000 (php -S, started with e2e_env.sh), database: 127.0.0.1:3307 (hp_erp_e2e, a copy of dev). Synthetic data only: .invalid e-mail addresses, postings titled "E2E-CLOSURE ...".
Run it from a shell that has sourced e2e_env.sh (the artisan calls inherit it):   python closure_real_routes.py
Never prints a token (the candidate's link token goes through a file and a header). One line per check: PASS / FAIL, then a count."""
import json
import os
import subprocess
import sys
import urllib.error
import urllib.request
import uuid

E2E = 'C:/Users/MILAN/Downloads/hp_erp/Docs/talent-management/_evidence/e2e'
HERE = 'C:/Users/MILAN/Downloads/hp_erp/Docs/talent-management/_evidence/2026-12-24/closure-audit'
SCRATCH = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/lead'
REPO = 'C:/Users/MILAN/Downloads/hp_erp'
BASE = 'http://127.0.0.1:8000'
sys.path.insert(0, E2E)
import api  # noqa: E402
import lifecycle_api as L  # noqa: E402

results = []


def check(label, ok, detail=''):
    results.append(bool(ok))
    print(('PASS ' if ok else 'FAIL ') + label + (' | ' + str(detail) if detail != '' else ''), flush=True)


def sql(query):
    r = subprocess.run(L.MYSQL + ['-e', query], capture_output=True, text=True)
    if r.returncode != 0:
        print('SQL ERROR:', r.stderr.strip()[:300], flush=True)
    rows = r.stdout.strip().split('\n')
    return rows[1:] if len(rows) > 1 else []


def one(query):
    rows = sql(query)
    return rows[0] if rows else None


def artisan(*args):
    r = subprocess.run(['php', 'artisan', *args], cwd=REPO, capture_output=True, text=True)
    return r.returncode, (r.stdout + r.stderr)


PDF = b"%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"
mark = one('select utc_timestamp()')   # the app stores its times in UTC
print('clock of the clone (UTC):', mark, flush=True)

# ---- synthetic postings: copies of the e2e probe requisition 372 ---------------------------------------------------------------------------------------------------
columns = sql("select column_name from information_schema.columns where table_schema=database() and table_name='talent_job_postings' order by ordinal_position")
keep = [c for c in columns if c not in {'id', 'created_at', 'updated_at', 'deleted_at', 'deleted_by'}]


def new_posting(title):
    select = ','.join(("'" + title + "'") if c == 'title' else c for c in keep)
    sql(f"insert into talent_job_postings ({','.join(keep)}, created_at, updated_at) select {select}, now(), now() from talent_job_postings where id=372")
    return int(one(f"select max(id) from talent_job_postings where title='{title}'"))


def new_application(job, label, status='Shortlisted'):
    email = f'e2e.closure.{label}.{uuid.uuid4().hex[:6]}@example.invalid'
    code, text = L.multipart('/api/job-applications', {'job_id': job, 'first_name': 'E2E', 'last_name': 'Closure' + label, 'email': email, 'mobile': '9000000000',
                                                       'current_location': 'Ahmedabad', 'status': status, 'expected_salary': '50000'}, 'resume_path', 'cv.pdf', PDF)
    found = one(f"select id from talent_job_applications where email='{email}' order by id desc limit 1")
    return code, text, email, int(found) if found else None


def new_offer(app_id, job, manager=None):
    body = {'application_id': app_id, 'job_id': job, 'position': 'E2E Closure Position', 'salary': '50000', 'start_date': '2027-02-01', 'sub_institute_id': 6, 'user_id': 28, 'type': 'API'}
    if manager:
        body['reportmanager'] = manager
    code, text = api.call('admin', 'POST', 'api/talent-offers', body, {'type': 'API'})
    found = one(f'select id from talent_offers where application_id={app_id} order by id desc limit 1')
    return code, text, int(found) if found else None


A = new_posting('E2E-CLOSURE delete clean')
B = new_posting('E2E-CLOSURE delete hired')
print('postings', A, B, flush=True)

# ---- T-C4: a new application cannot start as Hired --------------------------------------------------------------------------------------------------------------
code, text, email, ghost = new_application(A, 'hired', status='Hired')
check('T-C4 an application cannot be created as Hired', code == 422 and ghost is None, f'HTTP {code}, saved={ghost is not None}')
code, text, email, early = new_application(A, 'early', status='Pending Review')
check('T-C4 an early stage is accepted', code in (200, 201) and early is not None, f'HTTP {code}')

# ---- T-C19: deleting a clean requisition -------------------------------------------------------------------------------------------------------------------------
_, _, _, a1 = new_application(A, 'a1')
_, _, _, a2 = new_application(A, 'a2')
code, text, offer_a = new_offer(a1, A)
check('an offer can be made for the first application', offer_a is not None, f'HTTP {code}, status={one(f"select status from talent_offers where id={offer_a}") if offer_a else None}')
code, text = api.call('admin', 'DELETE', f'api/job-postings/{A}', None, {'type': 'API'})
check('T-C19 DELETE of a requisition without hires answers 200 (it used to answer 500)', code == 200, f'HTTP {code} {text[:100]}')
check('  the posting is deleted', one(f'select deleted_at is not null from talent_job_postings where id={A}') == '1')
check('  its applications are deleted', one(f'select count(*) from talent_job_applications where job_id={A} and deleted_at is null') == '0')
check('  its offer keeps its row and is expired', one(f'select status from talent_offers where id={offer_a}') == 'expired', one(f'select status from talent_offers where id={offer_a}'))
code, text = api.call('admin', 'DELETE', f'api/job-postings/{A}', None, {'type': 'API'})
check('  a second delete answers 404', code == 404, f'HTTP {code}')

# ---- the candidate answers on the public link: a hire; the delete is then refused ------------------------------------------------------------------------------------
_, _, b_email, b1 = new_application(B, 'b1')
sql(f'update talent_job_applications set recruiter_id=28 where id={b1}')
code, text, offer_b = new_offer(b1, B, manager=63)
check('an offer with a reporting manager can be made for the hire', offer_b is not None, f'HTTP {code}')
token_file = f'{SCRATCH}/offer_token_{offer_b}.txt'
r = subprocess.run(['php', f'{HERE}/mint_offer_link.php', str(offer_b), token_file], cwd=REPO, capture_output=True, text=True)
check('the one-time link was issued (locally, no e-mail path)', r.returncode == 0 and os.path.exists(token_file), r.stdout.strip()[:80] + r.stderr.strip()[:80])
token = open(token_file).read().strip()
os.remove(token_file)
request = urllib.request.Request(f'{BASE}/api/offer-response/{token}', data=json.dumps({'decision': 'accepted', 'note': 'SECRET-NOTE-9917'}).encode(),
                                 headers={'Content-Type': 'application/json', 'Accept': 'application/json'}, method='POST')
try:
    with urllib.request.urlopen(request, timeout=120) as response:
        answer_code, answer = response.status, response.read().decode()
except urllib.error.HTTPError as e:
    answer_code, answer = e.code, e.read().decode()
check('the candidate accepts on the public link', answer_code == 200, f'HTTP {answer_code} {json.loads(answer).get("message", "")[:140] if answer.startswith("{") else answer[:100]}')
employee = one(f"select id from tbluser where email='{b_email}' and deleted_at is null")
check('  an employee was created', employee is not None, f'id {employee}')
hired_event = one(f"select id from g2g_event where type='employee.hired' and entity_id={employee} order by id desc limit 1") if employee else None
check('  the event employee.hired was recorded', hired_event is not None, f'event {hired_event}')
audit = sql(f"select type, summary from g2g_event where type like 'recruitment.offer_%' and recorded_at >= '{mark}' order by id")
audit_text = ' || '.join(audit)
check('  the candidate\'s answer is a typed Audit line', 'recruitment.offer_accepted_by_candidate' in audit_text, audit_text[:200])
check('  that line carries no e-mail address and no typed note', b_email not in audit_text and 'SECRET-NOTE-9917' not in audit_text and '@' not in audit_text)
payloads = ' '.join(sql(f"select concat(ifnull(payload,''), ifnull(metadata,'')) from g2g_event where type='recruitment.offer_accepted_by_candidate' and recorded_at >= '{mark}'"))
check('  nor does its stored payload', b_email not in payloads and 'SECRET-NOTE-9917' not in payloads)

code, text = api.call('admin', 'DELETE', f'api/job-postings/{B}', None, {'type': 'API'})
check('T-C19 DELETE of a requisition that hired somebody is refused with 422', code == 422 and 'hired people' in text, f'HTTP {code} {text[:120]}')
check('  nothing was deleted', one(f'select deleted_at is null from talent_job_postings where id={B}') == '1' and one(f'select deleted_at is null from talent_job_applications where id={b1}') == '1')

# ---- T-C16: the hire notice, delivered by the real dispatcher for THIS event only ------------------------------------------------------------------------------------
if hired_event:
    code, out = artisan('events:react', '--consumer=notification_dispatcher', '--tenant=6', f'--event-ids={hired_event}', '--email=off')
    check('events:react ran for the hire event only', code == 0, out.strip().splitlines()[-1][:120] if out.strip() else '')
    rows = sql(f'select user_id, channel, recipient_reason, body from g2g_notification where event_id={hired_event} order by user_id')
    who = sorted(row.split('\t')[0] for row in rows)
    check('  the reporting manager (63) and the recruiter (28) were told, in the app only', who == ['28', '63'] and all(row.split('\t')[1] == 'inapp' for row in rows), rows)
    check('  the words are "<name> accepted the offer and joins on <date>"', all('accepted the offer and joins on' in row for row in rows) and any('E2E Closureb1' in row for row in rows), rows[0][:140] if rows else '')
    check('  no e-mail address in any notice', all('@' not in row for row in rows))

# ---- T-C23 / T-B1: the generic journey route -----------------------------------------------------------------------------------------------------------------------
code, text = api.call('admin', 'POST', 'api/onboarding/journeys', {'candidate_name': 'E2E Closure Journey', 'employee_id': int(employee) if employee else 0}, {'type': 'API'})
first_ok = code in (200, 201)
check('a journey can be made for a person who has none', first_ok, f'HTTP {code} {text[:100]}')
code, text = api.call('admin', 'POST', 'api/onboarding/journeys', {'candidate_name': 'E2E Closure Journey again', 'employee_id': int(employee) if employee else 0}, {'type': 'API'})
check('  a second journey for the same person is refused and names the first', code == 422 and 'already has an onboarding journey' in text, f'HTTP {code} {text[:140]}')
code, text = api.call('admin', 'POST', 'api/onboarding/journeys', {'candidate_name': 'E2E Closure Elsewhere', 'employee_id': 999999999}, {'type': 'API'})
check('  a person who is not in the organisation is refused', code == 422 and 'not in your organisation' in text, f'HTTP {code} {text[:120]}')

# ---- BE-2 item 4: a self-review sent to the manager ---------------------------------------------------------------------------------------------------------------
subprocess.run(['php', f'{E2E}/seed_self_review.php'], cwd=REPO, capture_output=True, text=True)
review = one("select r.id from s_performance_reviews r join s_performance_cycles c on c.id=r.cycle_id where c.code='E2E-SELF-3' and r.stage='self_review' and r.deleted_at is null limit 1")
if review:
    code, text = api.call('employee', 'POST', f'api/performance/reviews/{review}/send-to-manager', {}, {})
    check('the Employee sends their self-review to the manager', code == 200, f'HTTP {code} {text[:100]}')
    ev = one(f"select id from g2g_event where type='performance.self_review_sent' and entity_id={review} order by id desc limit 1")
    check('  the event performance.self_review_sent was recorded (it is also the typed Audit line)', ev is not None, f'event {ev}')
    if ev:
        code, out = artisan('events:react', '--consumer=notification_dispatcher', '--tenant=6', f'--event-ids={ev}', '--email=off')
        rows = sql(f'select user_id, channel, body from g2g_notification where event_id={ev}')
        manager = one(f'select ifnull(manager_id, 0) from s_performance_reviews where id={review}')
        reporting = one('select ifnull(reporting_manager_id, 0) from tbluser where id=63')
        check('  the manager is told (the one named on the review, else the reporting manager)', len(rows) == 1 and rows[0].split('\t')[0] in (manager, reporting), f'recipients={[r.split(chr(9))[0] for r in rows]} review manager={manager} reporting manager={reporting}')
        check('  the words are "<name> sent their self-review to you", no rating, no e-mail address', len(rows) == 1 and 'sent their self-review to you' in rows[0] and '@' not in rows[0])
    code, text = api.call('employee', 'POST', f'api/performance/reviews/{review}/send-to-manager', {}, {})
    check('  a second press is harmless and records no second event', code == 200 and one(f"select count(*) from g2g_event where type='performance.self_review_sent' and entity_id={review}") == '1', f'HTTP {code}')
else:
    check('the seeded self-review exists', False, 'seed_self_review.php made no review')

# ---- T-A21: the job-role library with the token in the Authorization header only ---------------------------------------------------------------------------------------
session = json.load(open(f'{SCRATCH}/../session_admin.json', encoding='utf-8'))['userData']
url = f'{BASE}/jobrole_library/create?type=API&sub_institute_id=6&org_type=school&jobrole=Accountant&formType=skills'
for label, address, headers, served in (
    ('with the token in the address only (what the front end sends today)', url + '&token=' + session['token'], {'Accept': 'application/json'}, True),
    ('with the bearer header only (what the next release will send)', url, {'Authorization': 'Bearer ' + session['token'], 'Accept': 'application/json'}, True),
    ('without any token (negative control)', url, {'Accept': 'application/json'}, False),
):
    try:
        with urllib.request.urlopen(urllib.request.Request(address, headers=headers), timeout=120) as response:
            got, body = response.status, response.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        got, body = e.code, e.read().decode('utf-8', 'replace')
    if served:
        check('T-A21 the job-role skills call ' + label + ' is served', got == 200 and body.lstrip().startswith('{'), f'HTTP {got}, {len(body)} bytes')
    else:
        check('T-A21 the call ' + label + ' is refused', got == 401, f'HTTP {got}')
preflight = urllib.request.Request(url, method='OPTIONS', headers={'Origin': 'http://localhost:3000', 'Access-Control-Request-Method': 'GET', 'Access-Control-Request-Headers': 'authorization'})
try:
    with urllib.request.urlopen(preflight, timeout=60) as response:
        pcode, pheaders = response.status, {k.lower(): v for k, v in response.headers.items()}
except urllib.error.HTTPError as e:
    pcode, pheaders = e.code, {k.lower(): v for k, v in e.headers.items()}
check('T-A21 the browser preflight is answered and allows the Authorization header', pcode in (200, 204) and 'authorization' in (pheaders.get('access-control-allow-headers', '').lower() + '*'), f'HTTP {pcode}, allow-headers={pheaders.get("access-control-allow-headers")}')

# ---- the interview panel of another organisation ------------------------------------------------------------------------------------------------------------------
sql("insert into talent_interview_panel (sub_institute_id, panel_name, target_positions, description, available_interviewers, status, created_at, updated_at) values (7, 'E2E-CLOSURE other org panel', 'x', 'ORIGINAL', '[1]', 'available', now(), now())")
panel = one("select max(id) from talent_interview_panel where panel_name='E2E-CLOSURE other org panel'")
code, text = api.call('admin', 'PUT', f'api/interview-panel/update/{panel}', {'panel_name': 'TAKEN OVER', 'status': 'inactive'}, {'type': 'API'})
check('another organisation\'s interview panel cannot be changed (404)', code == 404 and one(f'select panel_name from talent_interview_panel where id={panel}') == 'E2E-CLOSURE other org panel', f'HTTP {code}')
code, text = api.call('admin', 'DELETE', f'api/interview-panel/delete/{panel}', None, {'type': 'API'})
check('  nor deleted (404)', code == 404 and one(f'select deleted_at is null from talent_interview_panel where id={panel}') == '1', f'HTTP {code}')

print()
print(f'{sum(results)} of {len(results)} checks passed')
sys.exit(0 if all(results) else 1)
