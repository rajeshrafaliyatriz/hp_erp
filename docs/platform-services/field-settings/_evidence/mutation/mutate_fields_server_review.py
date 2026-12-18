"""Mutation proof for the PHP fixes reviewed on 16 Dec 2026.

Each one-line mutation must make the named safeguard tests red. Only one
mutation runs at a time, the shared PHPUnit lock is held for that test run,
and every source file is restored byte for byte before the next mutation.

    python -u docs/platform-services/field-settings/_evidence/mutation/mutate_fields_server_review.py [M1 M2 ...]
"""

import hashlib
import json
import os
import re
import subprocess
import sys
import time

ROOT = r"C:\Users\MILAN\Downloads\hp_erp"
PHP = r"C:\xampp\php\php.exe"
LOCKDIR = r"D:\g2g-wpa1-work\phpunit.lock"
OUT = os.path.join(ROOT, "docs", "platform-services", "field-settings", "_evidence", "mutation", "mutate_fields_server_review-results.json")

DEFS = "tests/Feature/Fields/FieldDefinitionApiTest.php"
OLD = "tests/Feature/Fields/FieldOlderValueRoutesTest.php"
AUDIT = "tests/Feature/Fields/FieldAuditTest.php"
NUMBER = "tests/Unit/Fields/AnswerValidatorTest.php"

MUTATIONS = [
    (
        "M1 catalogue advertises detail and list as editor tabs",
        "app/Services/Fields/Catalogue.php",
        "private const SURFACE_ORDER = ['create', 'edit'];",
        "private const SURFACE_ORDER = ['create', 'edit', 'detail', 'list'];",
        [DEFS],
    ),
    (
        "M2 FieldService move ignores the field section",
        "app/Services/Fields/FieldService.php",
        "while (isset($ids[$to]) && (empty($active[$ids[$to]]) || $sectionOf($ids[$to]) !== $mine)) {",
        "while (isset($ids[$to]) && empty($active[$ids[$to]])) {",
        [DEFS],
    ),
    (
        "M3 AnswerValidator accepts a leading-dot decimal such as .5",
        "app/Domain/Fields/AnswerValidator.php",
        "private const DECIMAL = '/^[+-]?[0-9]+(\\.[0-9]+)?$/D';",
        "private const DECIMAL = '/^[+-]?[0-9]*(\\.[0-9]+)?$/D';",
        [DEFS, NUMBER],
    ),
    (
        "M4 older route drops the record organisation rule",
        "app/Services/Fields/ValueStore.php",
        "if ($this->records->orgOf($entity, $recordId) !== $org) {",
        "if (false) {",
        [OLD],
    ),
    (
        "M5 older route takes organisation from X-AI-Institute-Id",
        "app/Services/Fields/ActorFactory.php",
        "orgId: UserOrganization::idOf($user),",
        "orgId: (int) request()->header('X-AI-Institute-Id', UserOrganization::idOf($user)),",
        [OLD],
    ),
    (
        "M6 older route skips the required-answer rule",
        "app/Domain/Fields/GuardValidation.php",
        "if ($value === null && $field->required) {",
        "if ($value === null && false) {",
        [OLD],
    ),
    (
        "M7 older route skips the field role rule",
        "app/Domain/Fields/FieldResolver.php",
        "if (! $forEditor && ! $owner && $d->viewRoles !== [] && ! $actor->hasAnyRole($d->viewRoles)) {",
        "if (false) {",
        [OLD],
    ),
    (
        "M8 older route skips the sensitive-answer audit rule",
        "app/Services/Fields/FieldAudit.php",
        "Audit::event(in_array($fieldId, $sensitive, true) ? 'fields.sensitive_answer_changed' : 'fields.answer_changed')",
        "Audit::event('fields.answer_changed')",
        [OLD],
    ),
    (
        "M9 FieldAudit treats a sensitive answer as ordinary",
        "app/Services/Fields/FieldAudit.php",
        "$sensitive = array_map('intval', DB::table(FieldRepository::META)->whereIn('field_id', $ids)->where('sensitive', 1)->pluck('field_id')->all());",
        "$sensitive = [];",
        [AUDIT],
    ),
]


def acquire_lock():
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
    raise SystemExit("could not take the phpunit lock in an hour")


def release_lock():
    try:
        os.rmdir(LOCKDIR)
    except OSError:
        pass


def run_tests(tests):
    acquire_lock()
    try:
        result = subprocess.run(
            [PHP, "vendor/phpunit/phpunit/phpunit", "--colors=never", "--no-progress", *tests],
            cwd=ROOT,
            capture_output=True,
            text=True,
            encoding="utf-8",
            errors="replace",
            timeout=900,
        )
    finally:
        release_lock()
    out = re.sub(r"\x1b\[[0-9;]*m", "", result.stdout + result.stderr)
    ok = re.search(r"OK \((\d+) tests, (\d+) assertions\)", out)
    names = re.findall(r"^\d+\) (?:Tests\\(?:Feature|Unit)\\(?:Fields\\)?)?(\w+::\w+)", out, re.M)
    return (not ok), names, out, result.returncode


def restore(originals):
    for path, content in originals.items():
        with open(os.path.join(ROOT, path), "wb") as handle:
            handle.write(content)


selected = [m for m in MUTATIONS if not sys.argv[1:] or m[0].split()[0] in sys.argv[1:]]
files = sorted({mutation[1] for mutation in selected})
originals = {path: open(os.path.join(ROOT, path), "rb").read() for path in files}
digests = {path: hashlib.sha256(content).hexdigest() for path, content in originals.items()}
results = []

try:
    all_tests = sorted({test for mutation in selected for test in mutation[4]})
    red, names, output, returncode = run_tests(all_tests)
    if red:
        print("BASELINE IS RED, nothing mutated:\n" + output[-2400:])
        sys.exit(2)
    print("baseline green:", ", ".join(all_tests), flush=True)

    for title, path, old, new, tests in selected:
        source = originals[path].decode("utf-8")
        if source.count(old) != 1:
            results.append({"mutation": title, "verdict": "ANCHOR PROBLEM", "found": source.count(old)})
            print("ANCHOR PROBLEM:", title, "found", source.count(old), flush=True)
            continue

        with open(os.path.join(ROOT, path), "wb") as handle:
            handle.write(source.replace(old, new).encode("utf-8"))
        started = time.time()
        try:
            red, names, output, returncode = run_tests(tests)
        finally:
            restore(originals)

        verdict = "KILLED" if red else "SURVIVED"
        results.append({
            "mutation": title,
            "verdict": verdict,
            "tests_run": tests,
            "failing": names[:6],
            "exit": returncode,
            "seconds": round(time.time() - started, 1),
        })
        print(verdict, "-", title, "-", ", ".join(names[:2]), flush=True)
finally:
    restore(originals)

intact = all(hashlib.sha256(open(os.path.join(ROOT, path), "rb").read()).hexdigest() == digest for path, digest in digests.items())
survived = [result for result in results if result["verdict"] != "KILLED"]
with open(OUT, "w", encoding="utf-8") as handle:
    json.dump({"restored": intact, "results": results}, handle, indent=2)

print("files restored byte for byte:", intact)
print(len(results) - len(survived), "of", len(results), "killed;", "SURVIVORS:" if survived else "no survivors", [result["mutation"] for result in survived])
sys.exit(0 if intact and not survived else 1)
