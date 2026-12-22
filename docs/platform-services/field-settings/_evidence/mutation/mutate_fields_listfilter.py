"""Mutation proof for the custom-field LIST FILTER (Field settings, 15 Dec 2026): put each safeguard back to how it would look if it were lost, one at a time, expect the tests to go red,
and always restore every file byte for byte (checked by hash at the end).

    python -u Docs/platform-services/field-settings/_evidence/mutation/mutate_fields_listfilter.py [L1 L5 ...]

PHPUnit follows the shared lock protocol (one phpunit at a time in the hp_erp tree, shared by every session: `D:/g2g-wpa1-work/phpunit-lock.sh`): this script takes the SAME lock directory
ONCE for the whole series (the lock script queues again for every run, and with other sessions queueing too that took longer than the runs), runs PHPUnit while it holds it, and always
releases it.
"""
import hashlib
import json
import os
import re
import subprocess
import sys
import time

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
PHP = r'C:\xampp\php\php.exe'
LOCKDIR = r'D:\g2g-wpa1-work\phpunit.lock'
TESTS = ['tests/Feature/Fields/ListFilterTest.php']

FILTER = 'app/Services/Fields/ListFilter.php'
STORE = 'app/Services/Fields/ValueStore.php'
RESOLVER = 'app/Domain/Fields/FieldResolver.php'

MUTATIONS = [
    ('L1 an answer of another organisation matches again (the organisation predicate is dropped)', FILTER,
     "                    ->where('cfv.sub_institute_id', $orgId)\n", ""),
    ('L2 an answer of another kind of record matches again (the record-kind predicate is dropped)', FILTER,
     "                    ->where('cfv.record_table', $entity->table)\n", ""),
    ('L3 a percent sign or an underscore typed into the box is a wildcard again', FILTER,
     "return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);", "return $text;"),
    ('L4 a pick-several filter finds a part of a longer choice again (no pipes around the value)', FILTER,
     "'%|' . self::like($answer) . '|%'", "'%' . self::like($answer) . '%'"),
    ('L5 a number is compared as text again', FILTER,
     "'CAST(cfv.value AS DECIMAL(30, 10)) = CAST(? AS DECIMAL(30, 10))'", "'cfv.value = ?'"),
    ('L6 a field the person may not filter by is ignored instead of refused', FILTER,
     "                throw FieldRefusal::field(self::PARAM . '.' . $fieldId, 'That custom field cannot be used to filter this list. Reload the page and try again.');",
     "                continue;"),
    ('L7 a person who may see only their own record is given the filter again', STORE,
     "if ($surface === Surface::FILTER && ! $this->policies->for($entity)->canView($actor, $actor->orgId, 0)) {", "if (false) {"),
    ('L8 a sensitive answer shown as hidden can be read out by filtering again', RESOLVER,
     "if ($surface === Surface::FILTER && $masked) {", "if (false) {"),
    ('L9 a request may carry any number of conditions again', FILTER,
     "if (count($conditions) > self::MAX_CONDITIONS) {", "if (false) {"),
    ('L10 a `cf` that is not a list is read as one again', FILTER,
     "if (! is_array($asked)) {", "if (false) {"),
    ('L11 a value of any length is accepted again', FILTER,
     "if (mb_strlen($text) > self::MAX_TEXT) {", "if (false) {"),
    ('L12 a list is told that anybody may see everybody (so it offers columns that are empty for them)', STORE,
     "'can_view_all' => $this->policies->for($entity)->canView($actor, (int) $actor->orgId, 0),", "'can_view_all' => true,"),
]

files = sorted({m[1] for m in MUTATIONS})
originals = {f: open(os.path.join(ROOT, f), 'rb').read() for f in files}
digests = {f: hashlib.sha256(b).hexdigest() for f, b in originals.items()}


def acquire_lock():
    # Same protocol as the lock script: `mkdir` is the lock; a lock older than 20 minutes is stale. Polls every second (the script polls every five, and loses to a faster poller).
    for _ in range(3600):
        try:
            os.mkdir(LOCKDIR)
            return
        except FileExistsError:
            try:
                if time.time() - os.path.getmtime(LOCKDIR) > 20 * 60:
                    os.rmdir(LOCKDIR)
            except OSError:
                pass
            time.sleep(1)
    raise SystemExit('could not take the phpunit lock in an hour')


def release_lock():
    try:
        os.rmdir(LOCKDIR)
    except OSError:
        pass


def run_tests():
    result = subprocess.run([PHP, 'vendor/phpunit/phpunit/phpunit', '--colors=never', '--no-progress', *TESTS], cwd=ROOT, capture_output=True, text=True, timeout=900)
    out = re.sub(r'\x1b\[[0-9;]*m', '', result.stdout + result.stderr)
    ok = re.search(r'OK \((\d+) tests, (\d+) assertions\)', out)
    names = re.findall(r'^\d+\) Tests\\Feature\\Fields\\ListFilterTest::(\w+)', out, re.M)
    return (not ok), names, out


def restore():
    for f, b in originals.items():
        with open(os.path.join(ROOT, f), 'wb') as handle:
            handle.write(b)


selected = [m for m in MUTATIONS if not sys.argv[1:] or m[0].split()[0] in sys.argv[1:]]
results = []

acquire_lock()
print('lock held', flush=True)
try:
    # A baseline first: the suite must be green before a red means anything.
    red, names, out = run_tests()
    if red:
        print('BASELINE IS RED, nothing mutated:\n' + out[-1500:])
        sys.exit(2)
    print('baseline green', flush=True)

    for title, path, old, new in selected:
        full = os.path.join(ROOT, path)
        text = originals[path].decode('utf-8')
        crlf = '\r\n' in text
        needle = old.replace('\n', '\r\n') if crlf else old
        if text.count(needle) != 1:
            results.append({'mutation': title, 'verdict': 'ANCHOR PROBLEM', 'found': text.count(needle)})
            print('ANCHOR PROBLEM:', title, 'found', text.count(needle), flush=True)
            continue
        replacement = new.replace('\n', '\r\n') if crlf else new
        with open(full, 'wb') as handle:
            handle.write(text.replace(needle, replacement).encode('utf-8'))
        started = time.time()
        try:
            red, names, out = run_tests()
        finally:
            restore()
        verdict = 'KILLED' if red else 'SURVIVED'
        results.append({'mutation': title, 'verdict': verdict, 'failing': names[:6], 'seconds': round(time.time() - started, 1)})
        print(verdict, '-', title, '-', ', '.join(names[:3]), flush=True)
finally:
    restore()
    release_lock()

intact = all(hashlib.sha256(open(os.path.join(ROOT, f), 'rb').read()).hexdigest() == d for f, d in digests.items())
print('files restored byte for byte:', intact)
survived = [r for r in results if r['verdict'] != 'KILLED']
out_path = os.path.join(ROOT, 'Docs', 'platform-services', 'field-settings', '_evidence', 'mutation', 'mutate_fields_listfilter-results.json')
with open(out_path, 'w', encoding='utf-8') as handle:
    json.dump({'restored': intact, 'results': results}, handle, indent=2)
print(len(results) - len(survived), 'of', len(results), 'killed;', 'SURVIVORS:' if survived else 'no survivors', [r['mutation'] for r in survived])
sys.exit(0 if intact and not survived else 1)
