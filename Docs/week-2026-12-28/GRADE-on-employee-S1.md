# Grade on Add / Edit Employee (S1, item D, 30 Dec 2026)

> **REMOVED on 31 Dec 2026.** The grade system this file describes was taken out of the back end, the front end and the database at the owner's word ("grade ne kadhi nakh ... dead code ane dead table nai rakhvu"). Kept as history only. What went, why and the proof: `Docs/week-2026-12-28/GRADE-REMOVAL-PLAN-S1.md`.


> **30 Dec 2026, evening: the grade system is switched OFF at the owner's word** ("kadhi nakh, nai jotu, grade vali system ne remove kr: apdi pase job role j e rite na che"). The starter list was taken back on live (db3) and on dev for organisations 2 and 6, so no organisation has a grade list; with no list the Grade box on Add / Edit Employee, the Employee Directory Grade filter and column, and the grade pick in Recruitment are drawn nowhere. The code is still in `main`, inactive. Whether to delete the code, and the older parts (Master Setup > Designations and grades, "Applies to: grade" in Probation and notice), waits for one answer from Milan (`PROGRESS-S1.md`). What tenant 6's job roles look like: `_evidence/S1/jobrole-vs-grade-tenant6-2026-12-30.txt`.

**For: Milan (owner) and one HR person who will check one example. Nothing here needs a database change: no migration, no new column.**

## The picture

HR can now give a person a **grade** (G1, G2, G3 ... the organisation's own list from Master Setup > Designations and grades) when they add the person and when they edit them. The grade is saved where the product already looks for it, so **Probation and notice** can already answer differently for that one person. Nobody else's answer moves.

## What HR sees

| Where | What |
|---|---|
| Add Employee, step "Employment" | A **Grade** box after "Level of Responsibility": "No grade", then G1 · Trainee, G2 · Executive, G3 · Manager. The review step says the grade. |
| Edit Employee drawer, part "Work" | The same box, after "User profile", showing the grade the person holds. "No grade" clears it. |
| A person whose record already holds words that are on no step (for example "Board of Director") | The box says "Not on your list: Board of Director" and "Choosing a grade replaces this text." Saving without touching the box changes nothing. |
| An organisation with no list yet | **No box at all.** The box appears once HR saves a list. **Organisations 2 and 6 have the starter list (G1 to G5) since 30 Dec 2026, on dev and on live (db3)**: see the last section. |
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

With the starter list (G1 Trainee, G2 Executive, G3 Senior Executive, G4 Manager, G5 Senior Manager) and, in Probation and notice, **6 months and 30 days for everybody, 3 months and 45 days for a G2**. Give one employee G2 (Edit > Work > Grade). Their probation becomes 3 months and their notice 45 days; the person next to them keeps 6 months and 30 days. *Is that the answer your policy expects?*

The list now exists on live for organisations 2 and 6; **the Probation and notice rule does not** (no organisation has saved one on live), because those numbers are HR's to choose. To see the example, HR saves a rule first: Master Setup > Probation and notice > the organisation's rule (6 months, 30 days) and, "applies to" grade G2 (3 months, 45 days). Until then a grade is saved and shown but changes no answer.

## Things to know

- **The old text in `level`.** On dev organisation 2, 5 people hold words such as "Board of Director" or "Apex Authority" in `level`, not grades. Choosing a grade for them replaces the text; the audit entry keeps the old words, so nothing is lost. The box never replaces it by accident.
- **Words, not codes, are stored** (as an accepted offer and a promotion already do). If an organisation later rewords a step ("G2" to "Grade 2"), people given G2 before the rewording stop matching, exactly as every existing row already does.
- **A grade moves no money.** Probation and notice are the only things that read it today.
- The Employee record's own tabs do not show the grade yet; the History tab shows each change.
- **The live table** (one read-only look at its columns and indexes, no rows): `org_designation` on live has the same columns as dev (`branch`, `level`, `designation`, `user_id`, `sub_institute_id` NOT NULL, which is what the insert writes) and **no unique index on `user_id`**, which is why the save takes the row lock. 43 rows today, all of organisation 2.

## The starter list on live and dev (30 Dec 2026, at your order: "db3 live kr ane ... ladder add kri de")

- **What was saved:** the screen's own one-click example, G1 Trainee, G2 Executive, G3 Senior Executive, G4 Manager, G5 Senior Manager, as version 1 of Master Setup > Designations and grades, for **organisations 2 (Finance) and 6 (Scholar Clone)**, on **dev** and on **live (db3)**. No other organisation was touched; on live none had a list and none had a Probation and notice rule.
- **How:** `php artisan master-setup:seed-grade-ladder --org=2 --org=6 --connection=live --apply --confirm-live`. It goes through the same path as the Master Setup screen (the same cleaning, the same version store, the same audit entry, one transaction per organisation), so the history and the audit log show it exactly as if HR had pressed the example button; the writer is "the system" and the note on the version says why. It never replaces a list an organisation has saved (even an empty one), and a second run changes nothing.
- **What it changes, and what it does not:** HR now sees the Grade box on Add / Edit Employee, the Grade filter and column in the Employee Directory, and the Grade pick in Recruitment and Mobility for those two organisations. **It gives nobody a grade** (checked: nobody's record reads as G1 to G5; the five words in organisation 2's `level` are job-title words that are on no step) and **moves no probation or notice answer**.
- **Rehearsal first:** the same command with `--apply` ran on dev and on live inside one transaction that was rolled back; every count was back to what it was (`_evidence/S1/grade-ladder-before-and-rehearsal-2026-12-30.txt`). **Read back after:** `_evidence/S1/grade-ladder-seed-2026-12-30.txt` (plain SELECTs: 2 versions, 2 audit entries on each host, no other organisation has a list).
- **To take it back:** `php artisan master-setup:seed-grade-ladder --org=2 --org=6 --connection=live --undo --apply --confirm-live` (the store never deletes: this saves an empty list, which is "no list"), only while the newest version is still the starter. Or HR changes the list on the screen like any list.
- **To change the words** ("Trainee"...): Master Setup > Designations and grades > edit the list and save. A new version; the old one stays in the history. Do it **before people are given grades**: a person's record keeps the WORDS they were given ("G2"), so renaming a step after people hold it stops matching them (the rule under "Things to know"); they would have to be given the grade again. Changing only a designation ("Trainee") is safe.
- Where else the grade connects, and what was left alone: `GRADE-CONNECTIONS-S1.md`.
