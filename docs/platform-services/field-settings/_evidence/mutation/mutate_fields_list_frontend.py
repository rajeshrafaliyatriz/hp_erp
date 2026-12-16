"""Mutation proof for the front half of the custom-field LIST integration (Field settings, 15 Dec 2026): the hook, the filter row and the query-string mapper. Each
safeguard is put back to how it would look if it were lost, one at a time; the tests must go red; every file is restored byte for byte (checked by hash at the end).

    python -u Docs/platform-services/field-settings/_evidence/mutation/mutate_fields_list_frontend.py [H1 H4 ...]
"""
import hashlib
import json
import os
import re
import subprocess
import sys
import time

G2G = r'C:\Users\MILAN\Downloads\g2gv0'
OUT = r'C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\mutation\mutate_fields_list_frontend-results.json'
TESTS = ['lib/fields/use-list-fields.test.tsx', 'lib/fields/list-params.test.ts', 'lib/fields/custom-field-filters.test.tsx', 'lib/fields/client.test.ts']

HOOK = 'lib/fields/use-list-fields.ts'
PARAMS = 'lib/fields/list-params.ts'
CLIENT = 'lib/fields/client.ts'
FILTERS = 'components/domain/fields/custom-field-filters.tsx'

MUTATIONS = [
    ('H1 the answers are not asked for again when the list is read again', HOOK,
     "  }, [wantsAnswers, kind, idsKey, fieldsKey, version])", "  }, [wantsAnswers, kind, idsKey, fieldsKey])"),
    ('H2 a list of more than 500 people is asked for in one call (the server answers for 500)', HOOK,
     "Promise.all(chunked(ids).map((part) => client.getValues(entity, part, fields)))", "Promise.all([client.getValues(entity, ids, fields)])"),
    ('H3 a person who may see only their own record is given columns and filters', HOOK,
     "const all = list.can_view_all === true", "const all = true"),
    ('H4 an answer hidden from the person is shown', HOOK,
     "    if (field.masked) return HIDDEN_WORD\n", ""),
    ('H5 a download writes a date the way the screen does', HOOK,
     "    if (form === 'file' && field.type === 'date') return stored\n", ""),
    ('H6 a failure to load the definitions is swallowed (no reason given)', HOOK,
     "error: describePlatformError(cause) })\n      })", "error: null })\n      })"),
    ('H7 a typed box asks for every letter (the pause is not honoured)', FILTERS,
     "    return () => clearTimeout(timer)\n  }, [trimmed, value, unusable])", "  }, [trimmed, value, unusable])"),
    ('H8 a number box sends what is not a number', FILTERS,
     "if (trimmed === value || unusable) return", "if (trimmed === value) return"),
    ('H9 a condition keyed by something that is not a field id is sent', PARAMS,
     "if (/^\\d+$/.test(id) && text !== '') out", "if (text !== '') out"),
    ('H10 what was typed is sent with its spaces', PARAMS,
     "const text = typeof raw === 'string' ? raw.trim() : ''", "const text = typeof raw === 'string' ? raw : ''"),
    ('H11 a page load asks for every field again, not only the ones the table shows', HOOK,
     "fetchAnswers(clientRef.current, kind, idsKey.split(',').map(Number), fieldsKey.split(',').map(Number))", "fetchAnswers(clientRef.current, kind, idsKey.split(',').map(Number), [])"),
    ('H12 a download reads only the fields the table shows', HOOK,
     "readerOf(await fetchAnswers(clientRef.current, kind, ids, columns.map((field) => field.id)))", "readerOf(await fetchAnswers(clientRef.current, kind, ids, shownColumns.map((field) => field.id)))"),
    ('H13 the named fields are not sent to the server', CLIENT,
     "...(fields && fields.length > 0 ? { fields: fields.join(',') } : {})", "...{}"),
]

files = sorted({m[1] for m in MUTATIONS})
originals = {f: open(os.path.join(G2G, f), 'rb').read() for f in files}
digests = {f: hashlib.sha256(b).hexdigest() for f, b in originals.items()}


def run_tests():
    result = subprocess.run(['node', '--import', 'tsx', '--test', *TESTS], cwd=G2G, capture_output=True, text=True, timeout=600)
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
            red, names, out = run_tests()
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
