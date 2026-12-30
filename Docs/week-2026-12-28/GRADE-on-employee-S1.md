# Grade on Add / Edit Employee (S1, item D, 30 Dec 2026)

**For: Milan (owner) and one HR person who will check one example. Nothing here needs a database change: no migration, no new column.**

## The picture

HR can now give a person a **grade** (G1, G2, G3 ... the organisation's own list from Master Setup > Designations and grades) when they add the person and when they edit them. The grade is saved where the product already looks for it, so **Probation and notice** can already answer differently for that one person. Nobody else's answer moves.

## What HR sees

| Where | What |
|---|---|
| Add Employee, step "Employment" | A **Grade** box after "Level of Responsibility": "No grade", then G1 · Trainee, G2 · Executive, G3 · Manager. The review step says the grade. |
| Edit Employee drawer, part "Work" | The same box, after "User profile", showing the grade the person holds. "No grade" clears it. |
| A person whose record already holds words that are on no step (for example "Board of Director") | The box says "Not on your list: Board of Director" and "Choosing a grade replaces this text." Saving without touching the box changes nothing. |
| An organisation with no list yet | **No box at all.** (Dev organisations 2 and 6 have no list today, so the box appears only after HR saves one.) |
| Who | Administrators and HR only, as for the rest of the form. A plain employee cannot save a grade (403) and is not even sent the list. |

## What it writes

- The words of the step ("G2") into the `level` of the person's **first** `org_designation` row, the row `DbSubjectFacts` already reads for Probation and notice. If the person has no row, one is made the way an accepted offer makes it (`designation` empty, `branch` Main). Nothing else on the row, and no other person's row, is touched.
- One audit entry, **`employee.grade_changed`** (before and after in words; it shows in the Employee record's History under "Job"). Nothing is written when the grade does not change.
- The step must be on the organisation's list **today** (a code, never words); otherwise 422 "That grade is not on your list." An organisation with no list: 422 "Your organisation has no grade list yet. Ask HR to set it up in Master Setup > Designations and grades."
- Two clicks at once: the person's own row is locked first, so there is one grade row, never two.

## Proof (all of it re-runnable)

| What | Result |
|---|---|
| Before and after, **every person of an organisation**, the answer of the real Probation and notice engine, on dev data (a ladder and two rules set up inside a transaction that is rolled back; the real route; the real middleware) | Organisation 2 (44 people) and organisation 6 (21 people): **exactly one person's answer differs**, the one given the grade: 6 months and 30 days (organisation rule) becomes 3 months and 45 days (grade rule). `_evidence/S1/grade-dev-proof-org2.txt`, `...-org6.txt` |
| The other cases in the same run | the same grade twice: 1 row and 1 audit entry; a step not on the list: 422; a plain employee: 403; a person of another organisation: 404; clearing: back to the organisation's rule; a row that said "Board of Director" is updated in place (1 row); rolled back: row counts, policy versions, audit entries and tokens are as they were |
| The baseline | `_evidence/S1/grade-before-org2.csv`, `grade-before-org6.csv`: ids and numbers only. Nobody holds a grade the ladder knows today (no ladder exists on dev yet), so every answer is the default. |
| Tests | `tests/Feature/EmployeeGradeTest.php` (11): the same one-person proof, read-back, 422 / 403 / 404, no list, one row for two saves, the word NULL is no grade, a new person with a grade (and a bad grade creates nobody), what the readers see. The existing grade, onboarding, hire-terms and audit tests pass. Front end: `lib/organization/employee-grade.test.tsx` (13): no ladder no box, the code is sent, "No grade" clears, words on no step are kept until a grade is chosen, the server's refusal lands beside the box, the Add sheet. |

## One example for an HR person to check

With a list G1 Trainee, G2 Executive, G3 Manager, and in Probation and notice: **6 months and 30 days for everybody, 3 months and 45 days for a G2**. Give one employee G2 (Edit > Work > Grade). Their probation becomes 3 months and their notice 45 days; the person next to them keeps 6 months and 30 days. *Is that the answer your policy expects?*

## Things to know

- **The old text in `level`.** On dev organisation 2, 5 people hold words such as "Board of Director" or "Apex Authority" in `level`, not grades. Choosing a grade for them replaces the text; the audit entry keeps the old words, so nothing is lost. The box never replaces it by accident.
- **Words, not codes, are stored** (as an accepted offer and a promotion already do). If an organisation later rewords a step ("G2" to "Grade 2"), people given G2 before the rewording stop matching, exactly as every existing row already does.
- **A grade moves no money.** Probation and notice are the only things that read it today.
- The Employee record's own tabs do not show the grade yet; the History tab shows each change.
- **The live table** (one read-only look at its columns and indexes, no rows): `org_designation` on live has the same columns as dev (`branch`, `level`, `designation`, `user_id`, `sub_institute_id` NOT NULL, which is what the insert writes) and **no unique index on `user_id`**, which is why the save takes the row lock. 43 rows today, all of organisation 2.
