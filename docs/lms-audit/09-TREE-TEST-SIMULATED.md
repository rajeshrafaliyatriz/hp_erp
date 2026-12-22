# Sidebar tree test: SIMULATED run (owner asked me to run it myself, 9 Dec 2026)

**What this is, and is not.** Ten small independent AI agents (model: Haiku) each played one persona (employee, manager, trainer, L&D administrator) and saw ONLY the sidebar labels of one tree, old or new, with no tools and no files. Each answered a few tasks from `03-TREE-TEST-SCRIPT.md` with a first click, a menu path and a confidence. It checks whether the labels and grouping are understandable to someone who has never seen the product. **It is not a test with real staff.** One run per persona and tree; the sample is tiny; an AI reader takes labels more literally than a hurried person. The real-staff version in `03-TREE-TEST-SCRIPT.md` remains the stronger check if the owner can arrange it.

The first click is always "LMS" in every answer (every persona knew it was the LMS menu), so the first-click rate carries no information; the score below is the **final destination**.

## Result (correct final destination)

| Task | Persona | Old tree | New tree |
|---|---|---|---|
| 1 Open an assigned course | employee, manager, trainer | correct (3 of 3) | correct (3 of 3) |
| 2 Find and join a course | employee, manager | correct (2 of 2) | correct (2 of 2) |
| 3 Download a certificate | employee | correct (Training & Records > Certifications & Records) | correct (Learn > Certificates & Records) |
| 4 Join next week's session | employee, trainer | correct (2 of 2) | correct (2 of 2) |
| 5 See which team members have not started | manager | **wrong**: Reports > LMS Report > Employee Analysis Report (confidence 3) | **correct**: LMS > Team Learning > Team Progress (4) |
| 6 Give a course to a department | administrator | correct | correct |
| 7 Add a lesson to a course | administrator | correct | correct |
| 8 Where skill-gap course requests wait | administrator | correct | correct |
| 9 Report of who passed the quiz | administrator | correct (Reports > LMS Report > Quiz Progress Report) | correct |
| 10 Add a trainer, set who can use the LMS | administrator | correct (confidence 3) | correct (3) |
| 11 Mark who attended my session | trainer | correct (3) | correct (**2**: "no label says attendance") |
| 12 Run a competency review cycle | administrator | **wrong**: Talent Management / NONE (confidence 2) | **correct**: Competency Assessments (3) |
| 13 Rate my own skills (self-assessment) | employee | **wrong**: Capability Intelligence (2) | **correct**: Learn > My Competency Assessment (4) |
| 14 Practise with a simulation | employee | correct | correct |

**Old tree: 15 of 18 answers correct (83%). New tree: 18 of 18 (100%).** The three the old tree lost are exactly what the renames and the new group were built for: the manager's team question (no entry existed), the competency review cycle ("Assessments" read as tests) and the self-assessment ("My Assessment" read as a test).

## What it also showed
- Task 11 (trainer marks attendance) was found in both trees but with low confidence in the new one, because "Sessions & Calendar" does not say attendance. The "I'm teaching" tab inside the screen carries the word; if real staff hesitate, rename the leaf "Sessions & Attendance" (one label in `tblmenumaster_g2g`, no code).
- Task 10 (add a trainer) is a guess in both trees (confidence 3): "Administration & Governance" is understood as the place for people and rights, but nobody read "trainer" in it. Not changed.
- Nobody was confused by Learn vs Training Operations: the employees never looked in Training Operations, the administrators went straight to it.

## What would change my mind
Real staff failing any of tasks 5, 12, 13 on the new tree, or two staff reading "Competency Assessments" as quizzes.
