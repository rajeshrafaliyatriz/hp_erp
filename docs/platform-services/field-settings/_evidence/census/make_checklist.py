"""The module-by-module checklist of Field settings (16 Dec 2026): one row for EVERY entity of the generated census (`entities.csv`, 212 rows), each closed as DONE, NOT APPLICABLE or
NOT REACHED, and for the records that are DONE, which surface is proven and which is not.

    python -I Docs/platform-services/field-settings/_evidence/census/make_checklist.py

Writes `Docs/platform-services/field-settings/CHECKLIST.md` (for people) and `Docs/platform-services/field-settings/_evidence/checklist.csv` (for the test that fails when an entity has no row,
`tests/Feature/Fields/FieldChecklistTest.php`). Re-run it whenever the census or the registry changes; the test will say if it was not.

THE RULES (each row says which one closed it, so nothing is "skipped silently"):
  DONE            the record is in the registry (`config/fields.php`) AND its screens are adopted. The matrix beside it says, per surface, what is proven and how, and what is NOT built.
  NOT APPLICABLE  A1 legacy Blade screen (not the g2gv0 front end)          A2 a setting or catalogue of the platform, not a record
                  A3 no tenant-owned record table could be resolved          A4 an administration form (inputs only): its values are settings
  NOT REACHED     B  a business record on the new front end with a tenant-owned table, whose form has not been adopted yet. The row says exactly what adopting it needs.
"""
import csv
import os
import re
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, '..', '..', '..', '..', '..'))
CENSUS = os.path.join(HERE, 'entities.csv')
OUT_MD = os.path.join(ROOT, 'Docs', 'platform-services', 'field-settings', 'CHECKLIST.md')
OUT_CSV = os.path.join(ROOT, 'Docs', 'platform-services', 'field-settings', '_evidence', 'checklist.csv')
CONFIG = os.path.join(ROOT, 'config', 'fields.php')

# The surfaces a record can have, in the order the matrix shows them.
SURFACES = ['Add', 'Edit', 'Page', 'List column', 'Filter', 'Download', 'Import', 'Report']

OK = 'proven'
NO = 'NOT BUILT'

# What is proven for each registered record, per surface. A value starting with "proven" says how; "NOT BUILT" says why not. Nothing here is a hope: every "proven" names its evidence.
EMPLOYEE = {
    'Add': OK + ': the Add wizard puts each question on its step, waits for them, refuses a wrong or missing answer beside the question, sends the answers in the same request (8 unit tests; real browser A / B / C on 15 Dec)',
    'Edit': OK + ': each question on the part its place maps to, changed answers only, in the same request (6 unit tests; browser pass of the Edit save on 15 Dec, before the by-part placement)',
    'Page': NO + ': Employee Profile / My Profile show no custom fields (the read-only `detail` surface has no screen yet)',
    'List column': OK + ': up to 3 columns by window width (3 / 2 / 1 / 0), all in the download (browser 58 of 58 on 15 Dec; Directory unit tests)',
    'Filter': OK + ': `cf[<field id>]` filters on the server, only for a person who may see every record (browser 58 of 58; `ListFilterTest`)',
    'Download': OK + ': the CSV has every custom field, neutralised against formulas (Directory unit test on the real screen)',
    'Import': NO + ': the employee import maps no custom-field columns (owner decision pending; recommended: later, with a per-row result)',
    'Report': OK + ' at the engine: a report module on this table lists the organisation\'s custom fields by the same rules as screens (`ReportFields`); no HR report module on this table was exercised',
}
LEAVE = {
    'Add': OK + ': Apply Leave asks the questions (6 unit tests) and sends them with the request (4 unit tests); the guard entry and the create-time save are proven in PHP (`LeaveFieldsTest`); NOT yet proven through the REAL leave controller with a sentinel employee',
    'Edit': OK + ': the details drawer saves answers through the generic route and now reports a refused answer instead of "Saved."',
    'Page': OK + ': the same details drawer',
    'List column': NO + ': the leave request list shows no custom column',
    'Filter': NO,
    'Download': NO,
    'Import': 'not applicable: leave requests are made one at a time',
    'Report': NO + ': no leave report module reads the custom fields',
}
LEAVE_TYPE = {
    'Add': OK + ': the existing LeaveTypesTab asks the custom questions in its create dialog and sends them with the leave-type request (`FieldLeaveTypeTest`; g2gv0 jsdom form test)',
    'Edit': OK + ': the existing LeaveTypesTab asks the custom questions in its edit dialog and sends them with the leave-type update request (`FieldLeaveTypeTest`; registry and guard coverage)',
    'Page': NO + ': the leave-type manager has no read-only custom-field detail surface',
    'List column': NO + ': the leave-type manager shows no custom columns',
    'Filter': NO + ': the leave-type manager has no custom-field filter',
    'Download': NO + ': the leave-type manager has no custom-field download',
    'Import': NO + ': leave types have no custom-field import flow',
    'Report': NO + ': no leave-type report module reads custom fields',
}

INTEGRATION = {
    'Add': OK + ': the existing SMS and WhatsApp settings modals and the central integration credential form render the custom section and send answers with the vault save (FieldIntegrationCredentialTest; g2gv0 jsdom form test)',
    'Edit': OK + ': the existing SMS and WhatsApp settings modals and the central integration credential form reuse the same vault save for edits; sender profiles are excluded because their host record is smtp_details, not this table (registry and guard coverage)',
    'Page': NO + ': delivery and integration settings have no read-only custom-field detail surface',
    'List column': NO + ': delivery and integration settings have no custom columns',
    'Filter': NO + ': delivery and integration settings have no custom-field filter',
    'Download': NO + ': delivery and integration settings have no custom-field download',
    'Import': NO + ': delivery and integration settings have no custom-field import flow',
    'Report': NO + ': no integration-credential report module reads custom fields',
}
CENTER = {
    'Add': OK + ': the existing Center Master dialog asks the custom questions and sends them with the center request (`FieldOrgLocationTest`; g2gv0 `center-custom-fields.test.tsx`)',
    'Edit': OK + ': the existing Center Master dialog uses the edit surface and sends changed answers with the update route (`FieldOrgLocationTest`; shared custom-field hook)',
    'Page': NO + ': the Centers screen has no read-only custom-field detail surface',
    'List column': NO + ': the Centers list shows no custom columns',
    'Filter': NO + ': the Centers list has no custom-field filter',
    'Download': NO + ': the Centers screen has no custom-field download',
    'Import': NO + ': centers have no custom-field import flow',
    'Report': NO + ': no Centers report module reads custom fields',
}
SHIFT = {
    'Add': OK + ': the existing ShiftMaster dialog asks the custom questions and sends them with the shift request (PHP guard test; g2gv0 jsdom form test)',
    'Edit': OK + ': the existing ShiftMaster dialog uses the edit surface and sends changed answers with the update route (registry and form coverage)',
    'Page': NO + ': the Shift Master screen has no read-only custom-field detail surface',
    'List column': NO + ': the Shift Master list shows no custom columns',
    'Filter': NO + ': the Shift Master list has no custom-field filter',
    'Download': NO + ': the Shift Master screen has no custom-field download',
    'Import': NO + ': shifts have no custom-field import flow',
    'Report': NO + ': no Shift Master report module reads custom fields',
}
DEPARTMENT = {
    'Add': OK + ': the existing DepartmentCreateWizard asks the custom questions and sends them with the department request (PHP guard test; g2gv0 jsdom form test)',
    'Edit': OK + ': the existing EditDepartmentDialog asks the custom questions and sends them with the department update request (registry and form coverage)',
    'Page': NO + ': the Department Management screen has no read-only custom-field detail surface',
    'List column': NO + ': the Department list shows no custom columns',
    'Filter': NO + ': the Department list has no custom-field filter',
    'Download': NO + ': the Department screen has no custom-field download',
    'Import': NO + ': the Department screen has no custom-field import flow',
    'Report': NO + ': no Department report module reads custom fields',
}
POLICY = {
    'Add': OK + ': the existing PoliciesTab form asks the custom questions and sends them with the policy request (PHP guard test; g2gv0 jsdom form test)',
    'Edit': OK + ': the existing PoliciesTab form asks the custom questions and sends them with the policy update request (registry and form coverage)',
    'Page': NO + ': the Policy detail view has no read-only custom-field section',
    'List column': NO + ': the Policies tab shows no custom columns',
    'Filter': NO + ': the Policies tab has no custom-field filter',
    'Download': NO + ': the Policies tab has no custom-field download',
    'Import': NO + ': the Policies tab has no custom-field import flow',
    'Report': NO + ': no Department Policy report module reads custom fields',
}
RULE = {
    'Add': OK + ': the existing RulesTab form asks the custom questions and sends them with the rule request (PHP guard test; g2gv0 jsdom form test)',
    'Edit': OK + ': the existing RulesTab form asks the custom questions and sends them with the rule update request (registry and form coverage)',
    'Page': NO + ': the Rule detail view has no read-only custom-field section',
    'List column': NO + ': the Rules tab shows no custom columns',
    'Filter': NO + ': the Rules tab has no custom-field filter',
    'Download': NO + ': the Rules tab has no custom-field download',
    'Import': NO + ': the Rules tab has no custom-field import flow',
    'Report': NO + ': no Department Rule report module reads custom fields',
}
SOP = {
    'Add': OK + ': the existing SopsTab upload form asks the custom questions and sends them with the SOP request (PHP guard test; g2gv0 jsdom form test)',
    'Edit': OK + ': the existing SopsTab edit form asks the custom questions and sends them with the SOP update request (registry and form coverage)',
    'Page': NO + ': the SOP detail view has no read-only custom-field section',
    'List column': NO + ': the SOP tab shows no custom columns',
    'Filter': NO + ': the SOP tab has no custom-field filter',
    'Download': NO + ': the SOP download has no custom-field data',
    'Import': NO + ': the SOP tab has no custom-field import flow',
    'Report': NO + ': no Department SOP report module reads custom fields',
}
FOLDER = {
    'Add': OK + ': the existing MyDepartmentDocuments and DepartmentDocumentsTab New folder dialogs render the shared custom-field section and send answers with the folder request (`document-folder-custom-fields.test.tsx`; PHP guard test)',
    'Edit': NO + ': the current folder screens expose rename/move actions but have no custom-field edit form; the PATCH/move guards are present for a future edit surface',
    'Page': NO + ': the folder browser has no read-only custom-field detail surface',
    'List column': NO + ': the folder browser shows no custom columns',
    'Filter': NO + ': the folder browser has no custom-field filter',
    'Download': NO + ': folders have no custom-field download',
    'Import': NO + ': folders have no custom-field import flow',
    'Report': NO + ': no folder report module reads custom fields',
}
CRM = {
    'Add': OK + ': the create dialog asks the questions and sends them in the same request (77 unit tests across the 12 dialogs on 15 Dec; Lead covered in full, the others by one whole create flow each)',
    'Edit': OK + ': the edit dialog (same hook) and the record page\'s Custom Fields tab; a partly refused save is no longer reported as "Saved."',
    'Page': OK + ': the record page\'s Custom Fields tab',
    'List column': NO + ': the CRM lists show no custom columns',
    'Filter': NO,
    'Download': NO,
    'Import': NO + ': the shared CRM import maps no custom-field columns',
    'Report': OK + ' at the engine (`ReportFieldsTest` through `crm.leads`; `CrmContactReportModuleTest` for contacts); the other CRM report modules are not exercised one by one',
}
PRODUCT = dict(CRM)
PRODUCT['Add'] = NO + ': products are made by the Product Portfolio flows, which have no guard entry (reason written in `FieldCrmGuardTest::NOT_ADOPTED`); the product page saves answers to an existing product through the generic route'
ORDER = dict(CRM)
ORDER['Add'] = OK + ': the Add dialog (as for the other records); NOT BUILT: "Create from Quote" copies a quote server-side and asks no custom question (owner decision pending)'
INVOICE = dict(CRM)
INVOICE['Add'] = OK + ': the Add dialog (as for the other records); NOT BUILT: "Create from Sales Order" copies server-side and asks no custom question (owner decision pending)'

CAREER = {
    'Add': OK + ': the existing CareerPathForm asks the custom questions in its create dialog and sends them with the career-path request (PHP guard test; g2gv0 jsdom form test)',
    'Edit': OK + ': the same existing CareerPathForm asks the custom questions in its edit dialog and sends them with the career-path update request (registry and form coverage)',
    'Page': NO + ': the career-path screen has no read-only custom-field detail surface',
    'List column': NO + ': the career-path list shows no custom columns',
    'Filter': NO + ': the career-path list has no custom-field filter',
    'Download': NO + ': the career-path list has no custom-field download',
    'Import': NO + ': career paths have no custom-field import flow',
    'Report': NO + ': no career-path report module reads custom fields',
}

CERTIFICATION_REQUIREMENT = {
    'Add': OK + ': the existing RequirementDialog asks the custom questions in its create dialog and sends them with the certification-requirement request (PHP guard test; g2gv0 jsdom form test)',
    'Edit': NO + ': the existing certification-requirement manager has no edit form; its PUT route is guarded for a future edit surface',
    'Page': NO + ': certification requirements have no read-only custom-field detail surface',
    'List column': NO + ': the certification-requirement manager shows no custom columns',
    'Filter': NO + ': the certification-requirement manager has no custom-field filter',
    'Download': NO + ': the certification-requirement manager has no custom-field download',
    'Import': NO + ': certification requirements have no custom-field import flow',
    'Report': NO + ': no certification-requirement report module reads custom fields',
}

# A census candidate can be closed without a field-settings adoption only when the source census proves there is no current g2gv0 form or frontend writer for any of its write routes.
# Keep this list explicit and one-row-at-a-time: it is evidence-backed closure, not a blanket rule that hides future business records.
NO_FRONTEND_FORM = {
    'group_delegates': 'This table is a technical pointer created and maintained by `GroupDelegates` when a group administrator enters a branch; the Employee Directory routes and form write `tbluser`, never this table, and no current g2gv0 form authors a group-delegate record. There is therefore no user-facing tenant-owned record to resolve for Field settings.',
    's_user_jobrole_task': 'No current g2gv0 form or frontend caller exists for this record or any of its write routes; the only historical Next route was removed and had zero callers, so no tenant-owned user-facing record can be resolved for Field settings.',
    's_user_jobrole': 'No current g2gv0 form or frontend caller exists for this record or any of its write routes; current callers use it only as a read-only lookup, so no tenant-owned user-facing record can be resolved for Field settings.',
    'g2g_product_claims': 'No current g2gv0 form or frontend caller exists for this record or any of its write routes; the only current caller reads approved claims for the outreach gate, so no tenant-owned user-facing record can be resolved for Field settings.',
    'g2g_product_master': 'No current g2gv0 form or frontend caller exists for this record or any of its write routes; the Product Portfolio reads master records and writes only sub-product offer records, so no tenant-owned user-facing master-record form can be resolved for Field settings.',
}

# Some census rows point at a tenant table but their current g2gv0 screen is an
# administration surface whose inputs configure the platform rather than author
# business records. Keep each closure explicit so a future real record form is
# not hidden by a blanket category rule.
ADMINISTRATION_ONLY = {
    'tbluserprofilemaster': 'The current g2gv0 Role & Access screen provisions standard platform roles and edits only role administration settings (data scope, landing page and notification); it is not a user-authored business-record form.',
}

WORKFLOW = {
    'Add': OK + ': the existing BuilderDrawer asks the custom questions in its create drawer and sends them with the workflow request (PHP guard test; g2gv0 jsdom form test)',
    'Edit': OK + ': the existing BuilderDrawer asks the custom questions in its edit drawer and sends them with the workflow update request (registry and form coverage)',
    'Page': NO + ': the workflow screen has no read-only custom-field detail surface',
    'List column': NO + ': the workflow list shows no custom columns',
    'Filter': NO + ': the workflow list has no custom-field filter',
    'Download': NO + ': the workflow list has no custom-field download',
    'Import': NO + ': workflows have no custom-field import flow',
    'Report': NO + ': no workflow report module reads custom fields',
}
OUTREACH = {
    'Add': OK + ': the existing New message dialog asks the custom questions and sends answers with the draft request (PHP guard test; g2gv0 jsdom form test)',
    'Edit': OK + ': the existing message dialog uses the edit surface and sends changed answers with the message update route (registry and form coverage)',
    'Page': NO + ': the message queue has no separate read-only custom-field detail surface',
    'List column': NO + ': the message queue shows no custom columns',
    'Filter': NO + ': the message queue has no custom-field filter',
    'Download': NO + ': outreach messages have no custom-field download',
    'Import': NO + ': outreach messages have no custom-field import flow',
    'Report': NO + ': no outreach report module reads custom fields',
}
CAMPAIGN = {
    'Add': OK + ': the existing New campaign dialog asks the custom questions and sends answers with the campaign request (PHP guard test; g2gv0 jsdom form test)',
    'Edit': OK + ': the existing campaign dialog uses the edit surface and sends changed answers with the campaign update route (registry and form coverage)',
    'Page': NO + ': the campaign detail page has no separate custom-field detail surface',
    'List column': NO + ': the campaign list shows no custom columns',
    'Filter': NO + ': the campaign list has no custom-field filter',
    'Download': NO + ': campaigns have no custom-field download',
    'Import': NO + ': campaigns have no custom-field import flow',
    'Report': NO + ': no campaign report module reads custom fields',
}
SEGMENT = {
    'Add': OK + ': the existing New segment dialog asks the custom questions and sends answers with the segment request (PHP guard test; g2gv0 jsdom form test)',
    'Edit': OK + ': the existing segment dialog uses the edit surface and sends changed answers with the segment update route (registry and form coverage)',
    'Page': NO + ': the segment preview has no separate custom-field detail surface',
    'List column': NO + ': the segment list shows no custom columns',
    'Filter': NO + ': the segment list has no custom-field filter',
    'Download': NO + ': segments have no custom-field download',
    'Import': NO + ': segments have no custom-field import flow',
    'Report': NO + ': no segment report module reads custom fields',
}

MATRIX = {
    'tbluser': EMPLOYEE,
    'hrms_emp_leaves': LEAVE,
    'hrms_leave_types': LEAVE_TYPE,
    'g2g_integration_credentials': INTEGRATION,
    'org_locations': CENTER,
    'org_details': {
        'Add': OK + ': the existing Organization Information edit panel asks the custom questions and sends them with the organization profile upsert (PHP guard test; g2gv0 jsdom form test)',
        'Edit': OK + ': the same existing Organization Information edit panel loads and sends changed custom answers for the profile row (registry and form coverage)',
        'Page': NO + ': the organization profile page has no separate read-only custom-field detail surface',
        'List column': NO + ': organization profiles have no custom-field list',
        'Filter': NO + ': organization profiles have no custom-field filter',
        'Download': NO + ': organization profiles have no custom-field download',
        'Import': NO + ': organization profiles have no custom-field import flow',
        'Report': NO + ': no organization-profile report module reads custom fields',
    },
    'hrms_shifts': SHIFT,
    'hrms_departments': DEPARTMENT,
    'department_policies': POLICY,
    'department_rules': RULE,
    'department_sops': SOP,
    'document_folders': FOLDER,
    'crm_products': PRODUCT,
    'crm_sales_orders': ORDER,
    'crm_invoices': INVOICE,
    's_competency_career_paths': CAREER,
    's_competency_certification_requirements': CERTIFICATION_REQUIREMENT,
    'gtm_workflows': WORKFLOW,
    'gtm_outreach_messages': OUTREACH,
    'gtm_campaigns': CAMPAIGN,
    'gtm_segments': SEGMENT,
}
for table in ['crm_leads', 'crm_contacts', 'crm_organizations', 'crm_campaigns', 'crm_opportunities', 'crm_quotes', 'crm_tickets', 'crm_faqs', 'crm_service_contracts', 'crm_assets']:
    MATRIX[table] = CRM


def registered_tables():
    """The record tables of `config/fields.php` (the keys of 'entities'), read from the file so this script and the registry cannot disagree."""
    text = open(CONFIG, encoding='utf-8').read()
    tables = re.findall(r"^\s{8}'([a-z0-9_]+)' => \[\s*$", text, re.M)
    return [t for t in tables if t in MATRIX or t.startswith(('crm_', 'tbl', 'hrms_', 's_'))]


def classify(row, registered):
    """(verdict, rule, reason, needs) for one census row."""
    table = row['record_table']
    key = row['entity_key']

    if table in registered and not key.startswith('legacy:'):
        return 'DONE', 'registry', 'In the registry (`config/fields.php`): its forms are adopted; see the surface matrix below.', ''
    if row['surface'].startswith('legacy'):
        return 'NOT APPLICABLE', 'A1', 'A legacy web (Blade) screen of the K-12 product, not the g2gv0 front end. It is reached through its own routes; out of scope until its screen moves to the new front end.', ''
    if row['category'] != 'business record':
        return 'NOT APPLICABLE', 'A2', 'A setting or catalogue of the platform, not a record of a person or a company: there is nothing an organisation\'s own question could sensibly be asked about.', ''
    if table in NO_FRONTEND_FORM:
        return 'NOT APPLICABLE', 'A3', NO_FRONTEND_FORM[table], ''
    if table in ADMINISTRATION_ONLY:
        return 'NOT APPLICABLE', 'A4', ADMINISTRATION_ONLY[table], ''
    if row['table_exists_on_dev'] != 'yes':
        return 'NOT APPLICABLE', 'A3', 'No tenant-owned record table could be resolved for this screen (it reads other records, or its table is not in this database): the engine has no row to attach an answer to.', ''
    if '(inputs only)' in (row['create_screen'] + row['edit_screen']):
        return 'NOT APPLICABLE', 'A4', 'An administration form (inputs only), not a record with its own page: its values are settings.', ''

    routes = '; '.join(part for part in (row['write_routes_create'], row['write_routes_update']) if part) or 'none found by the census'
    screens = row['create_screen'] or row['edit_screen']
    where = 'the hook and the section in %s' % screens[:140] if screens else 'a form (the census found no form file for it)'
    needs = 'a registry entry (table `%s`, organisation column `%s`, a record rule); a guard entry per write route (%s); %s' % (
        table, row['organisation_column'] or '?', routes[:200], where)
    return 'NOT REACHED', 'B', 'Stage B (census order): nothing in the engine stops this record from carrying custom fields, but its form has not been adopted. Not reached on 16 Dec 2026; nothing about it is claimed.', needs


def main():
    rows = list(csv.DictReader(open(CENSUS, encoding='utf-8')))
    registered = set(registered_tables())

    missing = sorted(registered - {r['record_table'] for r in rows})
    if missing:
        print('The registry names tables the census does not know: %s' % missing)
        return 1
    unknown = sorted(registered - set(MATRIX))
    if unknown:
        print('A registered table has no surface matrix in this script: %s' % unknown)
        return 1

    out = []
    for row in rows:
        verdict, rule, reason, needs = classify(row, registered)
        out.append({
            'entity_key': row['entity_key'], 'record_table': row['record_table'], 'module': row['module'], 'sub_module': row['sub_module'], 'label': row['label'],
            'verdict': verdict, 'rule': rule, 'reason': reason, 'needs': needs,
        })

    with open(OUT_CSV, 'w', encoding='utf-8', newline='') as handle:
        writer = csv.DictWriter(handle, fieldnames=list(out[0].keys()))
        writer.writeheader()
        writer.writerows(out)

    counts = {}
    for r in out:
        counts[r['verdict']] = counts.get(r['verdict'], 0) + 1
    by_rule = {}
    for r in out:
        by_rule[r['rule']] = by_rule.get(r['rule'], 0) + 1

    lines = []
    w = lines.append
    w('# Field settings: the module-by-module checklist')
    w('')
    w('> Generated on 16 Dec 2026 by `_evidence/census/make_checklist.py` from the generated census (`_evidence/census/entities.csv`, **%d entities**) and the registry (`config/fields.php`). Every entity of the census has exactly one row, in `_evidence/checklist.csv`; `tests/Feature/Fields/FieldChecklistTest.php` fails when one has none, when a registered record is not DONE, or when a row has no reason. Written for: the owner and the next session.' % len(rows))
    w('')
    w('| Verdict | Rows | What it means |')
    w('|---|---|---|')
    w('| **DONE** | %d | In the registry, forms adopted. The surface matrix below says what is proven (and how) and what is NOT built. |' % counts.get('DONE', 0))
    w('| **NOT APPLICABLE** | %d | A reason is written on every row: legacy Blade screen (A1: %d), a setting or catalogue (A2: %d), no tenant-owned record table (A3: %d), an administration form (A4: %d). |' % (counts.get('NOT APPLICABLE', 0), by_rule.get('A1', 0), by_rule.get('A2', 0), by_rule.get('A3', 0), by_rule.get('A4', 0)))
    w('| **NOT REACHED** | %d | Stage B: business records on the new front end whose forms have not been adopted. **Not reached, said plainly**; each row lists what adopting it needs. |' % counts.get('NOT REACHED', 0))
    w('')
    w('The prompt asked for every module and sub-module. This run closed Stage A (the employee to near full depth, Leave, and the 13 Sales and Marketing records) and left Stage B open; the engine is built so that adopting a record is one registry entry, one guard entry per write route and one hook call in its form.')
    w('')
    w('## 1. The records that are DONE: what is proven, per surface')
    w('')
    w('"proven" always names how. "NOT BUILT" is not hidden.')
    w('')
    w('| Record | ' + ' | '.join(SURFACES) + ' |')
    w('|---|' + '---|' * len(SURFACES))
    for r in out:
        if r['verdict'] != 'DONE':
            continue
        cells = MATRIX[r['record_table']]
        w('| **%s** (`%s`, %s) | ' % (r['label'], r['record_table'], r['sub_module'].replace('|', '/')) + ' | '.join(cells[s].replace('|', '/') for s in SURFACES) + ' |')
    w('')
    w('## 2. Every row, by module (DONE, then NOT APPLICABLE, then NOT REACHED within each)')
    w('')
    order = {'DONE': 0, 'NOT APPLICABLE': 1, 'NOT REACHED': 2}
    modules = sorted({r['module'] for r in out})
    for module in modules:
        rows_m = sorted([r for r in out if r['module'] == module], key=lambda r: (order[r['verdict']], r['sub_module'], r['entity_key']))
        tally = {}
        for r in rows_m:
            tally[r['verdict']] = tally.get(r['verdict'], 0) + 1
        w('### %s (%s)' % (module, ', '.join('%d %s' % (n, v.lower()) for v, n in sorted(tally.items(), key=lambda kv: order[kv[0]]))))
        w('')
        w('| Verdict | Sub-module | Record | Table | Why / what it needs |')
        w('|---|---|---|---|---|')
        for r in rows_m:
            why = r['reason'] if not r['needs'] else r['reason'] + ' **Needs:** ' + r['needs']
            w('| %s (%s) | %s | %s (`%s`) | `%s` | %s |' % (r['verdict'], r['rule'], r['sub_module'].replace('|', '/'), r['label'].replace('|', '/'), r['entity_key'], r['record_table'], why.replace('|', '/')))
        w('')

    open(OUT_MD, 'w', encoding='utf-8', newline='\n').write('\n'.join(lines) + '\n')
    print('rows: %d | %s | by rule: %s' % (len(out), counts, by_rule))
    print('wrote', OUT_MD)
    print('wrote', OUT_CSV)
    return 0


if __name__ == '__main__':
    sys.exit(main())
