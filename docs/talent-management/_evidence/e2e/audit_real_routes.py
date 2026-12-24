"""The ten Talent routes with typed Audit events, called for real against the LOCAL clone (127.0.0.1:8000, database on 127.0.0.1:3307), 23 Dec 2026.

    python audit_real_routes.py            runs every step in order and prints one line per step (status, the app's own message); never a token, never a body
    python audit_real_routes.py --ids      prints the ids the run created (template id, the new exit case) so the clone can be put back

Safety: the e-mail gate of the clone is CLOSED (school_setup.outbound_email_enabled = 0), so the one bulk e-mail step sends nothing, whatever the mail profile says; the step asserts nothing
about delivery. Candidates are the clone's synthetic `.invalid` ones. Sessions come from mint_session.php (deleted afterwards). Texts that must never reach the log carry a SENTINEL word so
that audit_events_since.php can search for them.
"""
import json
import sys
import uuid
from datetime import date, timedelta

sys.path.insert(0, 'C:/Users/MILAN/Downloads/hp_erp/Docs/talent-management/_evidence/e2e')
from api import call  # noqa: E402

CANDIDATES = [1012, 1013]
RECRUITER = 29
TASK = 1181
LAST_DAY = (date.today() + timedelta(days=40)).isoformat()


def step(label, who, method, path, body=None):
    code, text = call(who, method, path if path.startswith('api/') else 'api/' + path, body)
    try:
        answer = json.loads(text)
    except ValueError:
        answer = {}
    message = str(answer.get('message', ''))[:110] if isinstance(answer, dict) else ''
    print(f'{label:<64} {code} {message}', flush=True)
    return code, answer


def data_of(answer):
    return answer.get('data') if isinstance(answer, dict) else None


if '--ids' in sys.argv:
    print('nothing to print: read them from the database (talent_offer_templates title like "E2E audit check%")')
    sys.exit(0)

print('== offer letter templates (Administration > Templates), as the Admin')
_, made = step('create a template (title + letter text with a sentinel)', 'admin', 'POST', 'talent/admin/offer-templates',
               {'title': 'E2E audit check', 'body': 'Dear {candidate_name},\n\nSECRET-LETTER-TEXT-AUDIT-1. Welcome to {company_name}.'})
template = (data_of(made) or {}).get('id')
print('   template id', template)
if template:
    step('rename it and change the letter text', 'admin', 'PUT', f'talent/admin/offer-templates/{template}',
         {'title': 'E2E audit check (renamed)', 'body': 'Dear {candidate_name},\n\nSECRET-LETTER-TEXT-AUDIT-1 CHANGED.'})
    step('change ONLY the order in the list', 'admin', 'PUT', f'talent/admin/offer-templates/{template}', {'sort_order': 7})
    step('save the same title again (nothing changes: no event)', 'admin', 'PUT', f'talent/admin/offer-templates/{template}', {'title': 'E2E audit check (renamed)'})
    step('archive it', 'admin', 'POST', f'talent/admin/offer-templates/{template}/archive')
    step('archive it again (already archived: no event)', 'admin', 'POST', f'talent/admin/offer-templates/{template}/archive')
    step('restore it', 'admin', 'POST', f'talent/admin/offer-templates/{template}/restore')
step('preview a letter (saves nothing: no event)', 'admin', 'POST', 'talent/admin/offer-templates/preview', {'body': 'SECRET-LETTER-TEXT-AUDIT-PREVIEW for {candidate_name}'})

print('== bulk actions on candidates (the selection bar), as the Admin')
step('assign a recruiter to 2 candidates', 'admin', 'POST', 'talent/applications/bulk/recruiter', {'application_ids': CANDIDATES, 'recruiter_id': RECRUITER})
step('remove the recruiter again (puts it back)', 'admin', 'POST', 'talent/applications/bulk/recruiter', {'application_ids': CANDIDATES, 'recruiter_id': None})
step('add a tag (sentinel name) to 2 candidates', 'admin', 'POST', 'talent/applications/bulk/tags', {'application_ids': CANDIDATES, 'add': ['Sentinel-Audit-Tag']})
step('remove that tag again (puts it back)', 'admin', 'POST', 'talent/applications/bulk/tags', {'application_ids': CANDIDATES, 'remove': ['Sentinel-Audit-Tag']})
batch = str(uuid.uuid4())
email = {'application_ids': CANDIDATES[:1], 'subject': 'E2E audit check, write to hr@company.invalid', 'body': 'SECRET-MESSAGE-BODY-AUDIT-2 for {candidate_name}', 'batch_id': batch}
step('e-mail 1 candidate (gate CLOSED: nothing is sent)', 'admin', 'POST', 'talent/applications/bulk/email', email)
step('the same batch again (answered from its record: no event)', 'admin', 'POST', 'talent/applications/bulk/email', email)

print('== the Employee\'s own routes (My Talent), as the Employee')
step('complete my own onboarding task', 'employee', 'POST', f'me/talent/onboarding/tasks/{TASK}/complete')
step('press it again (nothing changes: no event)', 'employee', 'POST', f'me/talent/onboarding/tasks/{TASK}/complete')
step('submit my resignation (notes carry a sentinel)', 'employee', 'POST', 'me/talent/exit/resign',
     {'last_working_day': LAST_DAY, 'exit_reason': 'A better opportunity', 'notes': 'SECRET-RESIGN-NOTES-AUDIT-3'})
step('withdraw my resignation', 'employee', 'POST', 'me/talent/exit/withdraw')
