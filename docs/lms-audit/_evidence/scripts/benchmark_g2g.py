"""Joins the R3 score matrix with the G2G LMS column (scored here from this audit's evidence) and lists the gaps.
Rule from the prompt: a gap counts as 'missing' only if 2+ platforms score 2 (or our own data shows the need).
Run: python -I Docs/lms-audit/_evidence/scripts/benchmark_g2g.py   (writes Docs/lms-audit/05-BENCHMARK-G2G.md)
"""
import re
import pathlib

ROOT = pathlib.Path(__file__).resolve().parents[2]
txt = (ROOT / "phase2" / "R3-benchmark-rubric.md").read_text(encoding="utf-8")

caps = {}
area = ""
for m in re.finditer(r"^\| (\d+) \| ([^|]*)\| ([^|]+) \|$", txt, re.M):
    n = int(m.group(1))
    a = m.group(2).strip() or area
    area = a
    caps[n] = (a, m.group(3).strip())

mat = {}
for line in txt.splitlines():
    if re.match(r"^\| \d+ \|", line):
        parts = [x.strip() for x in line.strip().strip("|").split("|")]
        if len(parts) == 11:  # number + 9 platforms + empty G2G column
            mat[int(parts[0])] = [c.split()[0] if c else "?" for c in parts[1:10]]

# G2G score and one-line evidence (ids refer to 01-FINDINGS-REGISTER.md)
G = {
    1: ("1", "role rights decide entries, but learner and admin entries are mixed and Employees see admin menus (LMS-006, 008)"),
    2: ("2", "My Learning and Learning Catalog are separate screens"),
    3: ("0", "no manager or team-learning screen; manager roles have no LMS menu rights (LMS-007)"),
    4: ("2", "Course Builder: chapters and lessons, 5-step wizard"),
    5: ("1", "video, PDF, link, iframe decks; SCORM deliberately removed; no xAPI or LTI"),
    6: ("1", "subject_category and tags; reuse across courses not confirmed"),
    7: ("2", "Assignments with due date; audience by department, job role, competency"),
    8: ("1", "due-date sweep exists but the scheduler is stalled and 40 of 60 past-due assignments are not marked overdue (LMS-031, 036)"),
    9: ("1", "auto-assign by job role or competency events exists (LearningAssigner); reactors stalled (LMS-031)"),
    10: ("2", "self-enrol in the Catalog; request-approval path exists"),
    11: ("1", "CSV import and bulk actions exist but import writes no enrolment (LMS-023)"),
    12: ("2", "per-course progress, heartbeat, resume"),
    13: ("1", "Dashboard has a Deadlines widget; not observed in a browser"),
    14: ("?", "legacy mobile APIs exist in the school stack; no LMS app confirmed"),
    15: ("1", "prerequisites table and eligibility check exist; 0 rows; no ordered path object"),
    16: ("2", "Sessions & Calendar with registration and attendance"),
    17: ("2", "quiz with attempt limit and pass mark; only 4 of 55 courses have a valid one (LMS-040)"),
    18: ("0", "no learner submission and instructor grading in the corporate LMS (legacy scaffold is empty)"),
    19: ("1", "question bank exists; picker has no UI (LMS-022); random draw not confirmed"),
    20: ("1", "pass mark and sequential unlock configurable; completion rule itself fixed (lessons + registered sessions + quiz)"),
    21: ("1", "certificate on quiz pass or claim; blocked for 51 of 55 courses (LMS-040)"),
    22: ("1", "validity months and expiry fields exist; expiry sweep targets another table (LMS-030)"),
    23: ("1", "4 achievements defined, 0 awarded (LMS-004)"),
    24: ("2", "multi-tenant by sub_institute_id and multi-institute hierarchy"),
    25: ("1", "CSV user import and an SSO status record; provisioning API not confirmed"),
    26: ("1", "approval_status on requests; development_plan_id on assignments; the plan itself lives in Competency"),
    27: ("1", "Mandatory / Optional / Recommended with due date; overdue not computed (LMS-036)"),
    28: ("?", "recurring re-issue not looked for"),
    29: ("1", "certificate register and CSV exports built in the browser"),
    30: ("1", "KPI endpoints and employee-analysis report; group-level view not confirmed"),
    31: ("?", "not looked for in the LMS reports"),
    32: ("?", "not looked for"),
    33: ("1", "Learning Transcript and Completion History tabs, derived in the browser from enrolments"),
    34: ("1", "suggested_course (12 rows, write-only) and RemediationRecommender; weak"),
    35: ("1", "Gap Inbox and suggested audience let an admin curate"),
    36: ("2", "Competency module (KASBA, proficiency levels), outside the LMS menu"),
    37: ("1", "course_competency_map 61-77 rows; evidence path stalled (LMS-031)"),
    38: ("2", "capability gap per user and the gap inbox"),
    39: ("2", "course_jobrole_map and audience by job role"),
    40: ("1", "profiles and rights are configurable, but no instructor, group-admin or manager role for the LMS"),
}

rows = []
for n in range(1, 41):
    others = mat.get(n, [])
    twos = sum(1 for c in others if c == "2")
    rows.append((n, caps[n][0], caps[n][1], others, twos, G[n][0], G[n][1]))

gaps = [r for r in rows if (r[4] >= 2 or r[0] == 3) and r[5] in ("0", "1")]  # row 3 added by the 'own data' clause
counts = {s: sum(1 for r in rows if r[5] == s) for s in ("0", "1", "2", "?")}
reg = {3: "LMS-007", 8: "LMS-031, 036", 9: "LMS-031", 11: "LMS-023", 13: "browser check pending", 18: "-",
       19: "LMS-022", 21: "LMS-040", 22: "LMS-030", 27: "LMS-036", 33: "-", 34: "-", 35: "-", 40: "LMS-007"}

out = [
    "# Benchmark: G2G LMS against 9 platforms (requirement 2.1.5)", "",
    "Inputs: `phase2/R3-benchmark-rubric.md` (40 capabilities, 9 platforms; every cell has a ledger row with URL, quote and date; 121 of 360 cells are `?` because several vendors block automated reading) and this audit's own evidence for the G2G column. Rule: a gap counts as **missing** only when 2 or more platforms score 2, or our own data shows the need.", "",
    f"G2G LMS scores: 2 = {counts['2']}, 1 = {counts['1']}, 0 = {counts['0']}, ? = {counts['?']}.", "",
    "## Gaps: 2 or more platforms offer it as standard, G2G scores 0 or 1", "",
    "| # | Area | Capability | Platforms at 2 | G2G | Why G2G scores this | Register |",
    "|---|---|---|---|---|---|---|",
]
for r in gaps:
    out.append(f"| {r[0]} | {r[1]} | {r[2]} | {r[4]} | {r[5]} | {r[6]} | {reg.get(r[0], '')} |")
out += [
    "",
    f"{len(gaps) - 1} gaps by the 2-platform rule, plus **row 3 (manager team view)** by the 'own data' clause: no platform scores a full 2 on it, but 4 of 9 have a scoped manager-like role (navigation pattern 5) and your requirement names managers. Reading them:",
    "",
    "- **Exist but do not finish the job** (rows 8, 9, 11, 13, 21, 23, 27, 29, 30): explained by the audit's findings on completion, the stalled event pipeline, the assessment backlog and client-side exports (LMS-004, 023, 031, 035, 036, 040).",
    "- **Navigation and roles** (rows 1, 3, 40): the sidebar mixes learner and admin entries and has no manager or trainer audience (LMS-006, 007, 008).",
    "- **True feature gaps by the rule** (rows 5, 6, 15, 18, 19, 20, 25, 35): content types beyond video, PDF and link (SCORM was removed on purpose; xAPI and LTI are not built, and external platforms are research only), reuse and categories, ordered learning paths, instructor-graded assignments, a question-bank picker, configurable completion rules, SSO / HRIS provisioning, and admin-pushed recommendations. None of these blocks the core learning lifecycle; rows 15 and 18 are the ones to weigh first.",
    "",
    "## Where G2G is at the benchmark", "",
    "| # | Capability | G2G |", "|---|---|---|",
]
for r in rows:
    if r[5] == "2":
        out.append(f"| {r[0]} | {r[2]} | 2 |")
out += [
    "",
    "G2G is strongest where learning joins competency: job-role and competency assignment, the gap inbox and the skills gap per user (rows 36-39). Only Moodle scores comparably on skills mapping; Coursera and Udemy are `1` or `?` on the pages that could be read.",
    "",
    "## Navigation study (R3 Part B): patterns that repeat in 3 or more platforms", "",
    "1. Admin space behind its own door, separate from the learner space (LinkedIn, Udemy, Coursera, TalentLMS, Moodle, Google Classroom). G2G mixes them.",
    "2. 'My learning' separate from the catalogue (LinkedIn, Moodle, Frappe, TalentLMS, Unacademy). G2G has this.",
    "3. Assigned items with due dates as a learner to-do (LinkedIn 'Assigned by company', Moodle Timeline, Classroom To-do). G2G's Deadlines widget is unverified in a browser.",
    "4. A group, cohort or batch as the unit of allocation (Moodle, Frappe, Open edX, LinkedIn, Udemy, TalentLMS). G2G allocates by user, department, job role.",
    "5. A manager-like role scoped to a slice (LinkedIn sub-admin, Udemy group admin, TalentLMS branch admin, Moodle category manager). G2G has none (LMS-007).",
    "6. The admin landing page is an analytics overview (LinkedIn, Udemy, Coursera, Frappe). G2G's Learning Dashboard is learner-oriented.",
    "",
    "These six drive the proposed tree in `02-OWNER-GATE.md` section C (Learn / Team Learning / Training Operations / Course Management / Reports / Administration).",
    "",
]
(ROOT / "05-BENCHMARK-G2G.md").write_text("\n".join(out), encoding="utf-8")
print(counts, "gaps:", [r[0] for r in gaps])
