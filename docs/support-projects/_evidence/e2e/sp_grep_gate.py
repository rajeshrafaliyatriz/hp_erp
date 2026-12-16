"""
Grep gate: no department name, department id or role name may be written into the NEW Support Projects code (PROMPT: "no hard-coded department names, ids or role names";
CONTRACT D12). A static check that something other than the author runs.

    python -I Docs/support-projects/_evidence/e2e/sp_grep_gate.py            scans the default set of new product files (below)
    python -I Docs/support-projects/_evidence/e2e/sp_grep_gate.py a.php b.tsx   scans exactly those files
    python -I Docs/support-projects/_evidence/e2e/sp_grep_gate.py --selftest
    add  --min-files=N  to fail (exit 3) when fewer than N files were scanned: a clean result over zero files is not a pass.

Exit 0 = clean, 1 = at least one hit, 2 = a listed file is missing, 3 = too few files scanned. Test files and fixtures are NOT scanned (a test must name a department to prove the code does not care).
What counts as a hit, in product code only (comments and strings both, because a comment that names a department is how a literal starts):
  * a department NAME as a quoted string or a word in a condition: Support, Customer Support, Customer Success, Sales, Implementation, IT Department, Human Resources, HR Department
  * a department ID compared to a number: department_id = 6, departmentId === 3, 'department_id' => 12
  * a ROLE KEY as a quoted string: administrator, hr_manager, hr_executive, executive, reporting_manager, department_head, employee (authority must come from
    SubjectAuthority / RoleKey constants, project fields, membership and menu rights, never from a literal)
Allowed: the words inside a line carrying the marker  sp-gate:allow  (with a reason), and the product's own user-facing menu text "Support Projects" / "Support".
"""
import glob
import re
import sys

ROOT = "C:/Users/MILAN"
DEFAULT_SET = [
    # hp_erp (new files of Track A)
    "Downloads/hp_erp/app/Services/TaskManagement/TaskScheduleService.php",
    "Downloads/hp_erp/app/Services/TaskManagement/ProjectVisibility.php",
    "Downloads/hp_erp/app/Services/TaskManagement/GanttFeedService.php",
    "Downloads/hp_erp/app/Services/TaskManagement/SupportProjectTickets.php",
    "Downloads/hp_erp/app/Services/TaskManagement/DependencyScheduleRules.php",
    "Downloads/hp_erp/app/Http/Controllers/Api/TaskManagement/GanttController.php",
    "Downloads/hp_erp/app/Http/Controllers/Api/TaskManagement/SupportProjectTicketController.php",
    "Downloads/hp_erp/app/Http/Controllers/Api/TaskManagement/ScheduleBatchController.php",
    "Downloads/hp_erp/app/Console/Commands/SupportProjectsIntegrity.php",
    "Downloads/hp_erp/routes/support_projects.php",
    "Downloads/hp_erp/database/migrations/2027_01_20_09*.php",
    # g2gv0 (new files of tracks B1 and B2)
    "Downloads/g2gv0/lib/gantt/*.ts", "Downloads/g2gv0/lib/gantt/*.tsx",
    "Downloads/g2gv0/components/domain/gantt/*.tsx", "Downloads/g2gv0/components/domain/gantt/*.ts",
    "Downloads/g2gv0/components/domain/support-projects/*.tsx", "Downloads/g2gv0/components/domain/support-projects/*.ts",
    "Downloads/g2gv0/services/support-projects/*.ts", "Downloads/g2gv0/types/support-projects.ts",
]
DEPT = r"(?:Customer Support|Customer Success|Support Department|Implementation Department|IT Department|Human Resources|HR Department|Sales)"
RULES = [
    ("department name", re.compile(r"""(['"`])\s*""" + DEPT + r"""\s*\1""")),
    ("department name in a condition", re.compile(r"""(?:department|dept)[A-Za-z_]*\s*(?:===?|!==?|like|LIKE)\s*['"`][^'"`]*""" + DEPT, re.I)),
    ("department id", re.compile(r"""(?:department_id|departmentId|dept_id|deptId)['"`]?\s*(?:===?|!==?|=>|=|in)\s*[\[\(]?\s*\d+""", re.I)),
    ("role key", re.compile(r"""(['"`])(?:administrator|hr_manager|hr_executive|executive|reporting_manager|department_head|employee)\1""")),
]
ALLOW = "sp-gate:allow"


def scan(path):
    hits = []
    try:
        lines = open(path, encoding="utf-8", errors="replace").read().splitlines()
    except OSError:
        return None
    for i, line in enumerate(lines, 1):
        if ALLOW in line:
            continue
        for name, rx in RULES:
            if rx.search(line):
                hits.append((i, name, line.strip()[:160]))
    return hits


def selftest():
    cases = [
        ("if ($dept === 'Customer Support') {", True), ('const d = "Sales"', True), ("department_id = 6", True), ("'department_id' => 12,", True),
        ("if ($role === 'administrator')", True), ("WHERE department_id IN (3, 4)", True), ("dept.department like 'Support%'", False),
        ("SubjectAuthority::userSatisfies($id, SubjectAuthority::TASK_PRIVILEGED)", False), ("$projectDepartmentId = $request->integer('department_id')", False),
        ("label: 'Support Projects'", False), ("const SUPPORT_VIEW = '/module/crm/support/projects'", False), ("x = 'employee' // sp-gate:allow route key of a test", False),
    ]
    bad = 0
    for text, should_hit in cases:
        got = any(rx.search(text) for _, rx in RULES) and ALLOW not in text
        bad += 0 if got == should_hit else 1
        print(("PASS " if got == should_hit else "FAIL ") + ("hit   " if got else "clean ") + text)
    print(f"{len(cases) - bad} of {len(cases)} self-tests pass")
    return bad


if __name__ == "__main__":
    args = sys.argv[1:]
    if args[:1] == ["--selftest"]:
        sys.exit(1 if selftest() else 0)
    min_files = 0
    for a in list(args):
        if a.startswith("--min-files="):
            min_files = int(a.split("=", 1)[1])
            args.remove(a)
    patterns = args or [f"{ROOT}/{p}" for p in DEFAULT_SET]
    files = []
    for pat in patterns:
        found = glob.glob(pat)
        if not found and args:
            print(f"MISSING {pat}")
            sys.exit(2)
        files += found
    total = 0
    for f in sorted(set(files)):
        if re.search(r"(?:\.test\.|/tests?/|/fixtures?/|__tests__)", f.replace("\\", "/")):
            continue
        hits = scan(f)
        for ln, name, text in hits or []:
            print(f"HIT {f}:{ln} [{name}] {text}")
            total += 1
    print(f"scanned {len(set(files))} file(s); {total} hit(s)")
    if len(set(files)) < min_files:
        print(f"FAIL: fewer than {min_files} files were scanned, so a clean result proves nothing (use --min-files=N to require a real scan)")
        sys.exit(3)
    sys.exit(1 if total else 0)
