# Grade: where else it connects (S1, 30 Dec 2026)

> **REMOVED on 31 Dec 2026.** The grade system this file describes was taken out of the back end, the front end and the database at the owner's word ("grade ne kadhi nakh ... dead code ane dead table nai rakhvu"). Kept as history only. What went, why and the proof: `Docs/week-2026-12-28/GRADE-REMOVAL-PLAN-S1.md`.


> **30 Dec 2026, evening: the grade system is switched OFF at the owner's word** ("kadhi nakh, nai jotu, grade vali system ne remove kr: apdi pase job role j e rite na che"). The starter list was taken back on live (db3) and on dev for organisations 2 and 6, so no organisation has a grade list; with no list the Grade box on Add / Edit Employee, the Employee Directory Grade filter and column, and the grade pick in Recruitment are drawn nowhere. The code is still in `main`, inactive. Whether to delete the code, and the older parts (Master Setup > Designations and grades, "Applies to: grade" in Probation and notice), waits for one answer from Milan (`PROGRESS-S1.md`). What tenant 6's job roles look like: `_evidence/S1/jobrole-vs-grade-tenant6-2026-12-30.txt`.

**For: Milan (owner). You asked: "in the other modules, where grade filters or connections should be, check whether they are there, and fix it." This is the answer, with what was changed and what was left, and why.**

## The picture

A grade is one word on a person's record ("G2"). Until today only **Probation and notice** read it. I walked every module that lists, edits or decides something about a person (code, plus dev and live data, read only) and asked of each: should the grade be here, and is it? Six places were plainly disconnected and are fixed. A few are left on purpose, and two need your word.

## What reads or shows a grade now

| Where | Before | Now |
|---|---|---|
| **Employee list** (Organizational Management > User Management > Employee Directory) | no grade anywhere: no filter, no column | **Fixed.** A **Grade** filter ("All", "No grade", then each step: "G2 · Executive"), a **Grade** column (a dash for nobody), and the same column in the Export. For HR and administrators only, and only when the organisation has a ladder. Everybody else gets no filter, no column, and a plain refusal if they ask for one by hand (so no colleague can find out who holds a grade). |
| **"Hired on an offer" panel** (Edit Employee > Work, Payroll > Salary structure, Onboarding) | printed the raw text of the record (read in source: the panel shows what the server sends): for the **38 people of organisation 2** whose record says the word `NULL` it would have shown "Grade: NULL" next to a Grade box that said "No grade" | **Fixed.** It says what the Grade box says (the step's words, the text itself when it is on no step, nothing for `NULL`). Its caption now says which lines come from the offer (employment type, CTC) and which are what the person holds now (designation, grade). |
| **Completing a promotion** (Mobility) | wrote the new designation and grade on *any* row of the person (no order, deleted rows included): not the row every module reads, so when a person has two rows the promotion lands where nothing looks | **Fixed.** It writes the person's first live row, the one every reader reads, with the row locked so two writers leave one row. Nobody has two rows today (checked on live for every organisation), so nothing had gone wrong yet. |
| **Creating a promotion** (Mobility) and **an appraisal** (Performance) | "Current grade" (and "Current designation") started blank, so a record said where the person was going and nothing about where they were | **Fixed on the server.** A blank is filled from the person's record ("G2"); what HR types is never changed; a person with nothing recorded stays blank. The forms look the same (they show "Not set" until saved). |
| Probation and notice (Master Setup) | reads the grade | unchanged: the one policy that has a grade level |
| Onboarding (probation end of a joiner), Offboarding (notice default), the draft final dues | ask the person's own answer, grade included | unchanged: already connected |
| Recruitment job posting, Mobility job form, the offer that creates a person | a Grade picked from the ladder | unchanged: already connected |
| Add / Edit Employee | no Grade | the Grade box (item D, merged) |

The list filter and column use the **same reader as Probation and notice**, so the people a grade filter shows are exactly the people that grade's rules reach (a test compares the two for every row).

## Left alone on purpose

- **Leave policy and Task deadlines have no grade level.** The Master Setup notes of 24 Dec 2026 say leave days and task deadlines do not differ by grade. I did not change an owner's answer. (Question 1 below.)
- **Appraisal "Current / Proposed grade" boxes are free text**, not a pick from the ladder, and nothing reads them. Making them a pick is a front-end change; the server already fills the current one. (Question 2.)
- **Org chart, department panel, HR dashboard, reports** show a person's role and department only; the data they read carries no grade. A grade there needs new fields first.
- **A date already worked out does not move.** A joiner's probation end is worked out once, when the journey is made; giving them a grade later does not move it (it changes what a *new* journey or a notice would say). Changing a stored date because of a grade is a policy choice, not a plumbing fix.
- No bulk "Set grade" action; nothing compares a job's grade with a person's grade (who may apply); the Master Setup grade screen does not say how many people hold each step.

## Two questions for you (one recommendation each)

1. **Should leave days differ by grade?** Today no (your answer of 24 Dec). *My recommendation: not yet.* Let HR use grade for probation and notice for a few weeks, then decide; the Leave area would then get a grade level the way Probation and notice has one.
2. **Should the appraisal's grade boxes become a pick from the ladder?** *My recommendation: yes, next, it is a small screen change.*

## Proof

| What | Result |
|---|---|
| The list through the real `index()` on an in-memory table | `DirectoryGradeFilterTest` (9): a grade keeps exactly its holders (a deleted first row does not count, another organisation's "G2" never appears); `_none` keeps the people with no step (a blank, the word NULL, words on no step); HR only (a plain employee: 403 for any value and no grade on any row); a code not on the ladder: 422, not an empty list; the column equals the Master Setup reader for every person. 4 mutations caught. |
| The hire terms panel, the promotion row | `EmployeeGradeTest` (14, 3 new): "G1" for "g1 ", nothing for `NULL`, the text itself for "Board of Director", the new grade after a save; a promotion writes the live row of a person who also has a deleted one, makes a row for a person who had only a deleted one, never touches another organisation's row of the same number. 2 mutations caught. |
| Current grade on a promotion / an appraisal | `CurrentGradeFilledTest` (8). 3 mutations caught. |
| The real route on real data (dev, MariaDB, rolled back) | `_evidence/S1/grade-list-dev-proof-org2.txt` and `...-org6.txt` (tool `tools/grade-list-dev-proof.php`): two people are given a grade through the real `PUT`; then the real list answers for the administrator: **the list and the Master Setup reader agree for every row** (44 of 44 people in organisation 2, 21 of 21 in organisation 6), `?grade=g1` and `?grade=g2` each keep exactly the reader's people, `?grade=_none` keeps everybody else, a code not on the ladder is 422, a plain employee gets 403 for any grade filter and no grade on any row and `meta.grade_filter` false, and the hire-terms panel says "G1" like the Grade box. Rolled back: grade rows, audit entries and tokens are what they were. |
| The screen | `directory-grade-screen.test.tsx` (9, the real screen with a fake server): the filter, its options, what the list is asked for (`grade=g2`, `grade=_none`), Reset, no Grade anything without a ladder, for a person not handed it, or on a server that does not say it can do grades (`meta.grade_filter`: so a screen newer than the server never shows a filter that does nothing), the column right after Job Role, the download. `grade-filter.test.tsx` (8). |
| Around them | 143 back-end tests of the directory, hire terms and Mobility; 680 of Performance, Mobility and the ladder; 118 front-end tests (the directory, the grade box, hire terms, the design source scan); `tsc` still shows the same 19 old errors, none in these files; eslint is clean on every line I wrote (the one error in `employee-directory.tsx` is an old line, a `setState` in an effect). |

Not seen in a real browser (fake browser only).
