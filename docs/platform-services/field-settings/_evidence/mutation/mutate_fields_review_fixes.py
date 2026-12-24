"""Mutation proof for the fixes that came out of the design review of 15 Dec 2026 (Field settings, 16 Dec 2026): the editor panel's refused Save, the safe CSV file, and the
others added below as they are made. Each safeguard is put back to how it would look if it were lost, one at a time; the tests must go red; every file is restored byte for
byte (checked by hash at the end).

    python -u Docs/platform-services/field-settings/_evidence/mutation/mutate_fields_review_fixes.py [P1 C4 ...]

DO NOT run it while anybody (a person, a review agent, a browser pass) is reading g2gv0: for a few seconds at a time the files are broken on purpose.
"""
import hashlib
import json
import os
import re
import subprocess
import sys
import time

G2G = r'C:\Users\MILAN\Downloads\g2gv0'
OUT = r'C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\mutation\mutate_fields_review_fixes-results.json'
TESTS = [
    'lib/fields/field-panel.test.tsx',
    'lib/export-csv.test.ts',
    'lib/fields/directory-csv.test.ts',
    'lib/fields/add-employee-sheet.test.tsx',
    'lib/fields/employee-directory.test.tsx',
    'lib/fields/dynamic-field.test.tsx',
    'lib/platform/custom-field-values.test.ts',
    'lib/fields/answers-notice.test.ts',
    'lib/crm/custom-fields-in-modals-1.test.tsx',
    'lib/fields/leave-apply-drawer.test.tsx',
    'lib/fields/leave-apply-request.test.tsx',
    'lib/fields/edit-employee-tab.test.tsx',
    'lib/fields/editor-model.test.ts',
]

# The test files that can catch each family of mutations (the baseline runs ALL of TESTS once; a mutation runs only its own, which is what makes this fast).
ONLY = {
    'P': ['lib/fields/field-panel.test.tsx'],
    'C': ['lib/export-csv.test.ts', 'lib/fields/directory-csv.test.ts', 'lib/fields/employee-directory.test.tsx'],
    'A': ['lib/fields/add-employee-sheet.test.tsx'],
    'D': ['lib/fields/employee-directory.test.tsx'],
    'F': ['lib/fields/dynamic-field.test.tsx'],
    'S': ['lib/platform/custom-field-values.test.ts'],
    'N': ['lib/fields/answers-notice.test.ts', 'lib/fields/add-employee-sheet.test.tsx', 'lib/crm/custom-fields-in-modals-1.test.tsx', 'lib/fields/leave-apply-request.test.tsx'],
    'L': ['lib/fields/leave-apply-drawer.test.tsx', 'lib/fields/leave-apply-request.test.tsx'],
    'E': ['lib/fields/edit-employee-tab.test.tsx'],
    'M': ['lib/fields/editor-model.test.ts', 'lib/fields/field-panel.test.tsx'],
}

PANEL = 'components/domain/fields/editor/field-panel.tsx'
CSV = 'lib/export-csv.ts'
DIRCSV = 'lib/fields/directory-csv.ts'
SHEET = 'components/domain/organization/employee-directory-parts/add-employee-sheet.tsx'
DIRECTORY = 'components/domain/organization/employee-directory.tsx'
DYNAMIC = 'components/domain/fields/dynamic-field.tsx'
SHIM = 'lib/platform/custom-field-values.ts'
NOTICE = 'lib/fields/answers-notice.ts'
LEADMODAL = 'components/domain/crm/create-lead-modal.tsx'
LEAVESERVICE = 'services/hrms/leave.ts'
LEAVEHOOK = 'hooks/use-leave.ts'
LEAVEDRAWER = 'components/domain/hrms/hrit/leave-management/leave-requests/components/LeaveApplyDrawer.tsx'
EDITTAB = 'components/domain/organization/edit-employee/personal-info-tab.tsx'
EDITORMODEL = 'components/domain/fields/editor/editor-model.ts'

FORMULA = "const FORMULA_START = /^[=+\\-@\\t\\r]/"

MUTATIONS = [
    # ── the editor panel: a refused Save must say so ──────────────────────────────────────────────────────────────────────────────────────
    ('P1 a refusal about Who gets it, Required, Type, the sensitive tick or the role lists has no place again', PANEL,
     "const BOXES = ['label', 'help_text', 'section', 'options', 'number_min', 'number_max', 'preset']",
     "const BOXES = ['label', 'type', 'required', 'help_text', 'section', 'scope', 'options', 'number_min', 'number_max', 'preset', 'sensitive', 'view_roles', 'edit_roles']"),
    ('P2 More stays closed when the refusal is about a box inside it', PANEL,
     "      if (BEHIND_MORE.some((name) => name in split.byField)) setMoreOpen(true)\n", ""),
    ('P3 focus does not go to the summary when it is the only place the sentence is', PANEL,
     ";(box ?? summaryRef.current)?.focus()", "box?.focus()"),
    ('P4 the Format box (inside More) is not among the boxes that open More', PANEL,
     "const BEHIND_MORE = ['help_text', 'section', 'options', 'number_min', 'number_max', 'preset']",
     "const BEHIND_MORE = ['help_text', 'section', 'options', 'number_min', 'number_max']"),
    ('P5 a refusal the server gives with a box AND one without shows only the one with a box', PANEL,
     "setProblems(split)\n      if (BEHIND_MORE", "setProblems({ byField: split.byField, unplaced: Object.keys(split.byField).length > 0 ? [] : split.unplaced })\n      if (BEHIND_MORE"),

    # ── the CSV file: nothing a spreadsheet can run ───────────────────────────────────────────────────────────────────────────────────────
    ('C1 nothing is neutralised', CSV, FORMULA, "const FORMULA_START = /^[^\\s\\S]/"),
    ('C2 a cell that starts with = is not neutralised', CSV, FORMULA, "const FORMULA_START = /^[+\\-@\\t\\r]/"),
    ('C3 a cell that starts with + is not neutralised', CSV, FORMULA, "const FORMULA_START = /^[=\\-@\\t\\r]/"),
    ('C4 a cell that starts with - is not neutralised', CSV, FORMULA, "const FORMULA_START = /^[=+@\\t\\r]/"),
    ('C5 a cell that starts with @ is not neutralised', CSV, FORMULA, "const FORMULA_START = /^[=+\\-\\t\\r]/"),
    ('C6 a cell that starts with a tab is not neutralised', CSV, FORMULA, "const FORMULA_START = /^[=+\\-@\\r]/"),
    ('C7 a cell that starts with a carriage return is not neutralised', CSV, FORMULA, "const FORMULA_START = /^[=+\\-@\\t]/"),
    ('C8 the always-quoted builder does not neutralise', CSV,
     "`\"${neutraliseFormula(value === null || value === undefined ? '' : String(value)).replace(/\"/g, '\"\"')}\"`",
     "`\"${(value === null || value === undefined ? '' : String(value)).replace(/\"/g, '\"\"')}\"`"),
    ('C9 the quote-when-needed builder does not neutralise', CSV,
     "const text = neutraliseFormula(value === null || value === undefined ? '' : String(value))",
     "const text = value === null || value === undefined ? '' : String(value)"),
    ('C10 the Directory builds its file without the safe builder (the way it did before)', DIRCSV,
     "  return toQuotedCsv(\n    headers,",
     "  return ((h: readonly string[], r: ReadonlyArray<ReadonlyArray<unknown>>) => [h, ...r].map((cells) => cells.map((v) => '\"' + String(v ?? '').replace(/\"/g, '\"\"') + '\"').join(',')).join('\\r\\n'))(\n    headers,"),
    ('C11 the Directory file drops the answers of the custom fields', DIRCSV,
     "...customColumns.map((field) => answerOf?.(e.id, field, 'file') ?? ''),", "...customColumns.map(() => ''),"),
    ('C12 the Directory builds the file from no answers at all', DIRECTORY,
     "employeeDirectoryCsv(rows, customFields.columns, answerOf)", "employeeDirectoryCsv(rows, customFields.columns, null)"),

    # ── Add Employee: wait for the organisation's own questions ───────────────────────────────────────────────────────────────────────────
    ('A1 Next is available while the questions are still being fetched', SHEET,
     "<Button type=\"button\" onClick={goNext} disabled={custom.loading}>", "<Button type=\"button\" onClick={goNext}>"),
    ('A2 Create Employee is available while the questions are still being fetched', SHEET,
     "disabled={isSaving || custom.loading}", "disabled={isSaving}"),
    ('A3 the form does not say it is busy while it waits', SHEET,
     "px-6 py-5\" aria-busy={custom.loading}>", "px-6 py-5\">"),
    ('A4 nothing is announced while the sheet waits', SHEET,
     "{custom.loading ? 'Loading this organisation’s own fields' : ''}", "{''}"),

    # ── the Directory: a person suspended from a searched list ────────────────────────────────────────────────────────────────────────────
    ('D1 Suspend reads the list again with the first render’s filters (the old behaviour)', DIRECTORY,
     "await loadRef.current({ clearNotice: false })", "await load({ clearNotice: false })"),

    # ── somebody else's number or address is not the operator's ───────────────────────────────────────────────────────────────────────────
    ('F1 a phone answer offers the browser’s own autofill again', DYNAMIC,
     "type=\"tel\" inputMode=\"tel\" disabled={disabled} autoComplete={autoComplete ?? 'off'}", "type=\"tel\" inputMode=\"tel\" disabled={disabled} autoComplete={autoComplete ?? 'tel'}"),
    ('F2 an e-mail answer offers the browser’s own autofill again', DYNAMIC,
     "spellCheck={false} disabled={disabled} autoComplete={autoComplete ?? 'off'}", "spellCheck={false} disabled={disabled} autoComplete={autoComplete ?? 'email'}"),

    # ── a screen must never say Saved. over a refused answer ──────────────────────────────────────────────────────────────────────────────
    ('S1 a save that kept some answers and refused one does not throw (the screens print Saved.)', SHIM,
     "if (Object.keys(invalid).length > 0) {", "if (false) {"),
    ('S2 the refused question is not named', SHIM,
     "names = Object.fromEntries((form.fields ?? []).map((field) => [field.id, field.label]))", "names = {}"),
    ('S3 it always says the other answers were saved, even when none was', SHIM,
     "return kept > 0 ?", "return true ?"),
    ('S4 a save where every answer was refused is handed on as the server gave it (no question named)', SHIM,
     "throw new PlatformApiError(await refusalSentence(recordTable, recordId, refused, 0), 422)", "throw cause"),
    ('S5 a failure that is not about an answer is turned into an answer refusal', SHIM,
     "if (!(cause instanceof PlatformApiError) || cause.status !== 422) return null", "if (!(cause instanceof PlatformApiError)) return null"),

    # ── the record was made but its answers were not stored: the person is told ───────────────────────────────────────────────────────────
    ('N1 the helper never says anything', NOTICE,
     "return error === '' ? '' : ` Its custom fields were NOT saved: ${error}`", "return ''"),
    ('N2 Add Employee does not add the notice to what it tells the person', SHEET,
     "const answers = answersNotice(response)", "const answers = ''"),
    ('N3 the lead dialog does not add the notice', LEADMODAL,
     "onSaved(response.message + answersNotice(response))", "onSaved(response.message)"),

    # ── Apply Leave: the question is asked, checked, sent and answered for ────────────────────────────────────────────────────────────────
    ('L1 the leave service drops the answers from the request', LEAVESERVICE,
     "      ...optionalParam('employee_id', payload.employeeId),\n      ...optionalParam('department_id', payload.departmentId),\n      ...(payload.customFields && Object.keys(payload.customFields).length > 0 ? { custom_fields: payload.customFields } : {}),", "      ...optionalParam('employee_id', payload.employeeId),\n      ...optionalParam('department_id', payload.departmentId),\n      ...{},"),
    ('L2 the hook does not hand the server\\u2019s per-field sentences back', LEAVEHOOK,
     "return { ok: false as const, message, errors: fieldErrorsOf(submitError) }", "return { ok: false as const, message }"),
    ('L3 the hook reports a request whose answers were not stored as a plain success', LEAVEHOOK,
     "        const response = await leaveService.applyLeave(resolveContext(), payload)\n        // When the request was made but its answers to the organisation's own questions could not be stored, the server says so in the reply.\n        const message = response.message + answersNotice(response)", "        const response = await leaveService.applyLeave(resolveContext(), payload)\n        // When the request was made but its answers to the organisation's own questions could not be stored, the server says so in the reply.\n        const message = response.message"),
    ('L4 the drawer does not send the answers', LEAVEDRAWER,
     "customFields: Object.keys(custom.payload).length > 0 ? custom.payload : undefined,", "customFields: undefined,"),
    ('L5 the drawer does not show the server\\u2019s sentence beside the question', LEAVEDRAWER,
     "custom.applyServerErrors(result.errors)", "void result.errors"),
    ('L6 the drawer lets a request go with a required question empty', LEAVEDRAWER,
     "return valid && customOk", "return valid"),
    ('L7 Submit is available while the questions are still being fetched', LEAVEDRAWER,
     "disabled={busy || optionsLoading || custom.loading}", "disabled={busy || optionsLoading}"),
    ('L8 the link to Field settings is offered to everybody', LEAVEDRAWER,
     "{custom.canManage ? <ManageFieldsLink", "{true ? <ManageFieldsLink"),

    # ── Edit employee: each question where it was placed ──────────────────────────────────────────────────────────────────────────────────
    ('E1 a question placed under Employment is not shown with Personal Details', EDITTAB,
     "  employment: 'personal',", "  employment: 'custom',"),
    ('E2 a question placed under Address is not shown on the Address part', EDITTAB,
     "  address: 'address',", "  address: 'custom',"),
    ('E3 a question placed under Reporting and bank is not shown on the Reporting part', EDITTAB,
     "  reporting_bank: 'reporting',", "  reporting_bank: 'custom',"),
    ('E4 the Additional Details part is in the list even when nothing is placed there', EDITTAB,
     "...(custom.fields.some((field) => partOf(field.section) === 'custom')", "...(true"),
    ('E5 a save sends every answer, not only the ones that changed', EDITTAB,
     "{ custom_fields: custom.payload } : {};", "{ custom_fields: custom.values } : {};"),
    ('E6 a required answer that was cleared is not stopped before the request', EDITTAB,
     "if (!custom.validate()) {", "if (false) {"),
    ('E7 the server\\u2019s sentence is not put beside the question', EDITTAB,
     "const applied = custom.applyServerErrors(cause instanceof Error ? cause : null);", "const applied = { first: null as number | null };"),
    ('E8 the link to Field settings is offered to everybody', EDITTAB,
     "{custom.canManage ? <ManageFieldsLink", "{true ? <ManageFieldsLink"),

    # ── the editor: a limit that limits ───────────────────────────────────────────────────────────────────────────────────────────────────
    ('M1 the editor accepts a limit written .5 or 5. or 1e2 again', EDITORMODEL,
     "const NUMBER = /^[+-]?\\d+(\\.\\d+)?$/", "const NUMBER = /^[+-]?(\\d+(\\.\\d*)?|\\.\\d+)$/"),
]

files = sorted({m[1] for m in MUTATIONS})
originals = {f: open(os.path.join(G2G, f), 'rb').read() for f in files}
digests = {f: hashlib.sha256(b).hexdigest() for f, b in originals.items()}


def run_tests(tests=None):
    # utf-8 on purpose: the test names hold curly quotes, which the Windows default codec cannot decode.
    result = subprocess.run(['node', '--max-old-space-size=4096', '--import', 'tsx', '--test', *(tests or TESTS)], cwd=G2G, capture_output=True, text=True, encoding='utf-8', errors='replace', timeout=900)
    out = re.sub(r'\x1b\[[0-9;]*m', '', result.stdout + result.stderr)
    failed = re.search(r'^# fail (\d+)', out, re.M)
    passed = re.search(r'^# pass (\d+)', out, re.M)
    names = re.findall(r'^\s*not ok \d+ - (.+)$', out, re.M)
    red = bool(failed and int(failed.group(1)) > 0) or not passed
    return red, [n for n in names if ':' not in n[:3]][:6], out


def restore():
    for f, b in originals.items():
        with open(os.path.join(G2G, f), 'wb') as handle:
            handle.write(b)


selected = [m for m in MUTATIONS if not sys.argv[1:] or m[0].split()[0] in sys.argv[1:]]
results = []

try:
    red, names, out = run_tests()
    if red:
        print('BASELINE IS RED, nothing mutated:\n' + out[-1500:])
        sys.exit(2)
    print('baseline green')

    for title, path, old, new in selected:
        text = originals[path].decode('utf-8')
        crlf = '\r\n' in text
        needle = old.replace('\n', '\r\n') if crlf else old
        if text.count(needle) != 1:
            results.append({'mutation': title, 'verdict': 'ANCHOR PROBLEM', 'found': text.count(needle)})
            print('ANCHOR PROBLEM:', title, 'found', text.count(needle))
            continue
        replacement = new.replace('\n', '\r\n') if crlf else new
        with open(os.path.join(G2G, path), 'wb') as handle:
            handle.write(text.replace(needle, replacement).encode('utf-8'))
        started = time.time()
        try:
            red, names, out = run_tests(ONLY.get(title[0]))
        finally:
            restore()
        verdict = 'KILLED' if red else 'SURVIVED'
        results.append({'mutation': title, 'verdict': verdict, 'failing': names, 'seconds': round(time.time() - started, 1)})
        print(verdict, '-', title, '-', '; '.join(names[:2]))
finally:
    restore()

intact = all(hashlib.sha256(open(os.path.join(G2G, f), 'rb').read()).hexdigest() == d for f, d in digests.items())
print('files restored byte for byte:', intact)
survived = [r for r in results if r['verdict'] != 'KILLED']
with open(OUT, 'w', encoding='utf-8') as handle:
    json.dump({'restored': intact, 'results': results}, handle, indent=2)
print(len(results) - len(survived), 'of', len(results), 'killed;', 'SURVIVORS:' if survived else 'no survivors', [r['mutation'] for r in survived])
sys.exit(0 if intact and not survived else 1)
