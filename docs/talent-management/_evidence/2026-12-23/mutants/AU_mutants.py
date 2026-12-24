"""AU: the mutant campaign of the track, and the "revert everything" red run.

Usage (from anywhere):
    python AU_mutants.py campaign      # every mutant: apply, php -l, run the new test file, restore, verify the sha256
    python AU_mutants.py revert-all    # put the six ORIGINAL files back, run the new test file (red), put the finished files back, verify the sha256
    python AU_mutants.py restore       # emergency: put the finished files back from the scratch copies

Rules kept (docs/talent-management/SELF-REVIEW-AND-AUDIT-CONTRACT.md): a deletion mutant replaces the text with a comment, never with an empty string; the sha256 of every file is taken before and
compared after the restore; a file keeps its own line endings (the CRLF file is mutated byte-level with CRLF).
"""
import hashlib
import json
import os
import re
import subprocess
import sys
import time

REPO = r"C:\Users\MILAN\Downloads\hp_erp"
SCRATCH = r"C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\a7b0d76c-1334-4a45-9b3a-938e9587fe71\scratchpad\au"
TEST = "tests/Unit/Audit/AuditTalentNewRoutesTest.php"
SIX = [
    "app/Domain/Audit/Catalogue/Recruitment.php",
    "app/Domain/Audit/Catalogue/Offboarding.php",
    "app/Domain/Audit/Catalogue/Onboarding.php",
    "app/Domain/Audit/Routes/Recruitment.php",
    "app/Domain/Audit/Routes/Offboarding.php",
    "app/Domain/Audit/Routes/Onboarding.php",
]
FINISHED = json.load(open(os.path.join(SCRATCH, "AU_finished_shas.json"), encoding="utf-8"))
STATE_FILE = os.path.join(SCRATCH, "AU_current_mutation.json")


def full(rel):
    return os.path.join(REPO, rel.replace("/", os.sep))


def sha(data):
    return hashlib.sha256(data).hexdigest()


def finished_copy(rel):
    return os.path.join(SCRATCH, "AU_finished", "AU_new_" + rel.replace("/", "__"))


def original_copy(rel):
    return os.path.join(SCRATCH, "AU_originals", "AU_orig_" + rel.replace("/", "__"))


def write(path, data):
    with open(path, "wb") as handle:
        handle.write(data)


def phpunit():
    """Runs the new test file; returns (summary line, failing test names, first failure message, seconds)."""
    started = time.time()
    run = subprocess.run(
        ["php", "vendor/phpunit/phpunit/phpunit", "-c", "phpunit.xml", TEST, "--colors=never"],
        capture_output=True, text=True, cwd=REPO, timeout=900, encoding="utf-8", errors="replace",
    )
    out = run.stdout + run.stderr
    summary = "OK" if re.search(r"^OK \(", out, re.M) else ""
    match = re.search(r"^(Tests: .*)$", out, re.M)
    if match:
        summary = match.group(1).strip()
    okline = re.search(r"^(OK \(.*\))$", out, re.M)
    if okline:
        summary = okline.group(1)
    failing = re.findall(r"^\d+\) [\w\\]+::(test_\w+)", out, re.M)
    first = ""
    block = re.search(r"^1\) .*?\n(.*?)(?:\n\n|\Z)", out, re.M | re.S)
    if block:
        first = " ".join(block.group(1).split())[:200]
    return summary or out[-300:], failing, first, round(time.time() - started, 1)


def restore_finished():
    for rel in SIX:
        data = open(finished_copy(rel), "rb").read()
        assert sha(data) == FINISHED[rel]["sha256"], f"scratch copy of {rel} does not match the recorded sha"
        write(full(rel), data)
        assert sha(open(full(rel), "rb").read()) == FINISHED[rel]["sha256"]


# find / replace are written with \n; for a CRLF file both are converted to \r\n.
MUTANTS = [
    dict(id="M01", guard="a route declared with the WRONG type (resign declared as the withdraw type)", file="app/Domain/Audit/Routes/Offboarding.php",
         find="'type' => 'offboarding.resignation_submitted_by_employee', 'create' => true", repl="'type' => 'offboarding.resignation_withdrawn_by_employee', 'create' => true"),
    dict(id="M02", guard="a route declared with the WRONG type (the employee's task completion declared as HR's type)", file="app/Domain/Audit/Routes/Onboarding.php",
         find="['type' => 'onboarding.task_completed_by_employee']", repl="['type' => 'onboarding.task_status_changed']"),
    dict(id="M03", guard="a route declared with the WRONG type (archive declared as the restore type)", file="app/Domain/Audit/Routes/Recruitment.php",
         find="/{id}/archive' => $template + ['type' => 'recruitment.offer_template_archived']", repl="/{id}/archive' => $template + ['type' => 'recruitment.offer_template_restored']"),
    dict(id="M04", guard="the LETTER TEXT classified as stored (class removed)", file="app/Domain/Audit/Catalogue/Recruitment.php",
         find="$templateLetter = ['label' => 'Letter text', 'class' => 'changed_only'];", repl="$templateLetter = ['label' => 'Letter text'/* mutant: class removed */];"),
    dict(id="M05", guard="a MISSING catalogue entry (offer_template_restored deleted)", file="app/Domain/Audit/Catalogue/Recruitment.php",
         find="    'recruitment.offer_template_restored' => $template + ['label' => 'Offer letter template restored', 'summary' => '{actor} restored the offer letter template {subject}', 'fields' => ['status' => $templateStatus]],",
         repl="    /* mutant: entry deleted */"),
    dict(id="M06", guard="a MISSING catalogue entry in the CRLF file (task_completed_by_employee renamed away)", file="app/Domain/Audit/Catalogue/Onboarding.php",
         find="'onboarding.task_completed_by_employee' => $task + [", repl="'onboarding.task_completed_by_employee_MUTANT' => $task + ["),
    dict(id="M07", guard="the resignation's NOTES tracked (a `comments` field added)", file="app/Domain/Audit/Catalogue/Offboarding.php",
         find="        'exit_reason' => $caseFields['exit_reason'],\n    ]],", repl="        'exit_reason' => $caseFields['exit_reason'],\n        'comments' => ['label' => 'Notes'],\n    ]],"),
    dict(id="M08", guard="a route declaration DELETED (bulk e-mail)", file="app/Domain/Audit/Routes/Recruitment.php",
         find="    'POST api/talent/applications/bulk/email' => ['type' => 'recruitment.applications_bulk_emailed'],", repl="    // mutant: declaration deleted"),
    dict(id="M09", guard="a route declaration DELETED (withdraw)", file="app/Domain/Audit/Routes/Offboarding.php",
         find="    'POST api/me/talent/exit/withdraw' => ['type' => 'offboarding.resignation_withdrawn_by_employee'],", repl="    // mutant: declaration deleted"),
    dict(id="M10", guard="a tier the screen does not know (the prepared table's `people`)", file="app/Domain/Audit/Catalogue/Recruitment.php",
         find="'sub_module' => 'Offer templates', 'tier' => 'business'", repl="'sub_module' => 'Offer templates', 'tier' => 'people'"),
    dict(id="M11", guard="the PREVIEW route (writes nothing) declared", file="app/Domain/Audit/Routes/Recruitment.php",
         find="    'POST api/talent/admin/offer-templates' => $template + ['type' => 'recruitment.offer_template_created', 'create' => true],",
         repl="    'POST api/talent/admin/offer-templates' => $template + ['type' => 'recruitment.offer_template_created', 'create' => true],\n    'POST api/talent/admin/offer-templates/preview' => $template + ['type' => 'recruitment.offer_template_created', 'create' => true],"),
    dict(id="M12", guard="the ORDER of a template not tracked (a change of only the order would leave no line)", file="app/Domain/Audit/Catalogue/Recruitment.php",
         find="        'sort_order' => ['label' => 'Order in the list', 'type' => 'number'],", repl="        /* mutant: order not tracked */"),
    dict(id="M13", guard="archive records NO status before/after (changes => false)", file="app/Domain/Audit/Catalogue/Recruitment.php",
         find="'summary' => '{actor} archived the offer letter template {subject}', 'fields' => ['status' => $templateStatus]]", repl="'summary' => '{actor} archived the offer letter template {subject}', 'changes' => false]"),
    dict(id="M14", guard="the e-mail sentence does not read the handed `detail` (subject and counts)", file="app/Domain/Audit/Catalogue/Recruitment.php",
         find="'{actor} asked for an e-mail to be sent to several candidates at once {with:detail}'", repl="'{actor} asked for an e-mail to be sent to several candidates at once'"),
    dict(id="M15", guard="the template is not NAMED (label column removed from the declaration)", file="app/Domain/Audit/Routes/Recruitment.php",
         find="$template = ['table' => 'talent_offer_templates', 'tenant' => 'sub_institute_id', 'label' => ['title']];", repl="$template = ['table' => 'talent_offer_templates', 'tenant' => 'sub_institute_id', 'label' => []];"),
    dict(id="M16", guard="the ORGANISATION column removed from the template declaration", file="app/Domain/Audit/Routes/Recruitment.php",
         find="$template = ['table' => 'talent_offer_templates', 'tenant' => 'sub_institute_id', 'label' => ['title']];", repl="$template = ['table' => 'talent_offer_templates', /* mutant: tenant column removed */ 'label' => ['title']];"),
    dict(id="M17", guard="the status WORDS removed (1 and 0 would be shown as nothing)", file="app/Domain/Audit/Catalogue/Recruitment.php",
         find="'map' => [1 => 'Active', 0 => 'Archived']", repl="'map' => [1 => 'Active']"),
    dict(id="M18", guard="the completion TIME of the employee's task not recorded (CRLF file, multi-line)", file="app/Domain/Audit/Catalogue/Onboarding.php",
         find="completed their own onboarding task {subject}', 'fields' => [\n        'status' => $taskStatus,\n        'completed_at' => ['label' => 'Completed at', 'type' => 'datetime'],",
         repl="completed their own onboarding task {subject}', 'fields' => [\n        'status' => $taskStatus,\n        /* mutant: completion time not tracked */"),
    dict(id="M19", guard="the resignation REASON not recorded", file="app/Domain/Audit/Catalogue/Offboarding.php",
         find="        'exit_reason' => $caseFields['exit_reason'],\n    ]],\n    // A withdrawn", repl="        /* mutant: reason not tracked */\n    ]],\n    // A withdrawn"),
    dict(id="M20", guard="the e-mail sentence OVERCLAIMS delivery ('sent' instead of 'asked for ... to be sent')", file="app/Domain/Audit/Catalogue/Recruitment.php",
         find="'{actor} asked for an e-mail to be sent to several candidates at once {with:detail}'", repl="'{actor} sent an e-mail to several candidates at once {with:detail}'"),
    dict(id="M21", guard="a bulk action stated as 'partial' (changes => false removed from the recruiter type)", file="app/Domain/Audit/Catalogue/Recruitment.php",
         find="$application + ['label' => 'Recruiter changed in bulk', 'changes' => false,", repl="$application + ['label' => 'Recruiter changed in bulk',"),
    dict(id="M22", guard="the withdrawal given the prepared table's tier `people` (an HR manager would not see it)", file="app/Domain/Audit/Catalogue/Offboarding.php",
         find="$case + ['label' => 'Resignation withdrawn by the employee', 'changes' => false,", repl="array_replace($case, ['tier' => 'people']) + ['label' => 'Resignation withdrawn by the employee', 'changes' => false,"),
]


def campaign():
    if os.path.exists(STATE_FILE):
        sys.exit("a mutation was left active by an earlier run: run `python AU_mutants.py restore` first")

    for rel in SIX:
        if sha(open(full(rel), "rb").read()) != FINISHED[rel]["sha256"]:
            sys.exit(f"{rel} is not in its finished state (sha differs): refusing to start a campaign")

    results = []

    for mutant in MUTANTS:
        rel = mutant["file"]
        path = full(rel)
        original = open(path, "rb").read()
        before = sha(original)
        crlf = b"\r\n" in original
        find = mutant["find"].replace("\n", "\r\n") if crlf else mutant["find"]
        repl = mutant["repl"].replace("\n", "\r\n") if crlf else mutant["repl"]
        occurrences = original.count(find.encode("utf-8"))

        row = dict(id=mutant["id"], guard=mutant["guard"], file=rel, occurrences=occurrences)

        if occurrences != 1:
            row.update(verdict="NOT RUN (find text occurs %d times)" % occurrences)
            results.append(row)
            print(row, flush=True)
            continue

        mutated = original.replace(find.encode("utf-8"), repl.encode("utf-8"))
        write(STATE_FILE, json.dumps({"active": True, "file": rel, "good_copy": finished_copy(rel)}).encode("utf-8"))

        try:
            write(path, mutated)
            lint = subprocess.run(["php", "-l", path], capture_output=True, text=True, cwd=REPO)
            row["lint"] = "ok" if lint.returncode == 0 else "SYNTAX ERROR"

            if lint.returncode != 0:
                row["verdict"] = "INVALID MUTANT (does not compile)"
            else:
                summary, failing, first, seconds = phpunit()
                row.update(summary=summary, failing=failing, first=first, seconds=seconds)
                row["verdict"] = "KILLED" if failing else "SURVIVED"
        finally:
            write(path, original)
            after = sha(open(path, "rb").read())
            row["restored_byte_for_byte"] = after == before
            if os.path.exists(STATE_FILE) and after == before:
                os.remove(STATE_FILE)

        results.append(row)
        print(json.dumps(row), flush=True)

        if not row["restored_byte_for_byte"]:
            sys.exit("a file was NOT restored byte for byte: stopping (run `restore`)")

    with open(os.path.join(SCRATCH, "AU_mutant_results.json"), "w", encoding="utf-8") as handle:
        json.dump(results, handle, indent=2)

    for rel in SIX:
        assert sha(open(full(rel), "rb").read()) == FINISHED[rel]["sha256"], rel

    print("ALL SIX FILES ARE BYTE FOR BYTE AS BEFORE THE CAMPAIGN")


def revert_all():
    for rel in SIX:
        if sha(open(full(rel), "rb").read()) != FINISHED[rel]["sha256"]:
            sys.exit(f"{rel} is not in its finished state: refusing")

    write(STATE_FILE, json.dumps({"active": True, "file": "ALL SIX", "good_copy": "AU_finished/"}).encode("utf-8"))

    try:
        original_shas = json.load(open(os.path.join(SCRATCH, "AU_original_shas.json"), encoding="utf-8"))
        for rel in SIX:
            data = open(original_copy(rel), "rb").read()
            assert sha(data) == original_shas[rel]["sha256"]
            write(full(rel), data)
        summary, failing, first, seconds = phpunit()
        print(json.dumps(dict(run="ALL SIX FILES AS THEY WERE BEFORE THE TRACK", summary=summary, failing=failing, seconds=seconds)), flush=True)
    finally:
        restore_finished()
        os.remove(STATE_FILE)

    print("the six files are back in their finished state, byte for byte")


def one(mutant_id, test_filter):
    """Applies ONE mutant, runs only the tests matching the filter and prints PHPUnit's whole answer; restores and verifies the sha256."""
    mutant = [m for m in MUTANTS if m["id"] == mutant_id][0]
    rel = mutant["file"]
    path = full(rel)
    original = open(path, "rb").read()
    before = sha(original)
    assert before == FINISHED[rel]["sha256"], "the file is not in its finished state"
    crlf = b"\r\n" in original
    find = (mutant["find"].replace("\n", "\r\n") if crlf else mutant["find"]).encode("utf-8")
    repl = (mutant["repl"].replace("\n", "\r\n") if crlf else mutant["repl"]).encode("utf-8")
    assert original.count(find) == 1
    write(STATE_FILE, json.dumps({"active": True, "file": rel, "good_copy": finished_copy(rel)}).encode("utf-8"))

    try:
        write(path, original.replace(find, repl))
        run = subprocess.run(
            ["php", "vendor/phpunit/phpunit/phpunit", "-c", "phpunit.xml", TEST, "--colors=never", "--filter", test_filter],
            capture_output=True, text=True, cwd=REPO, timeout=600, encoding="utf-8", errors="replace",
        )
        print(run.stdout[-3500:])
    finally:
        write(path, original)
        assert sha(open(path, "rb").read()) == before
        os.remove(STATE_FILE)

    print("restored byte for byte")


if __name__ == "__main__":
    command = sys.argv[1] if len(sys.argv) > 1 else ""

    if command == "one":
        one(sys.argv[2], sys.argv[3])
    elif command == "campaign":
        campaign()
    elif command == "revert-all":
        revert_all()
    elif command == "restore":
        restore_finished()
        if os.path.exists(STATE_FILE):
            os.remove(STATE_FILE)
        print("restored")
    else:
        sys.exit(__doc__)
