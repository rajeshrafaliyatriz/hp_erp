# 20 · Owner decision of 11 Dec 2026: make the capability loop automatic; Claude decides R1 to R5

> Written by Claude Code on the owner's instruction: "most of the work should be automatic, no human approval, decide by yourself". This **replaces the "discuss with the owner" instruction** of `18-CODEX-HANDOVER.md` section 9 and `19-CODEX-RESUME-PROMPT.md`: do **not** ask the owner about R1 to R5 again. Record this decision in `17-CAPABILITY-LOOP-TEST-2026-12-10.md` section 8b and in `18-CODEX-HANDOVER.md` section 9 (Codex owns those files; this file is new so it cannot clash with your edits).

## Principle

Automatic by default. People only handle **exceptions**. A level may change automatically only on **valid verified evidence**; the earlier rule stays: **completing a course, getting a certificate, ticking a plan action or rating yourself never raises a level by itself.**

Evidence that may move a level automatically:
- **System-verified:** an auto-scored quiz or assessment (multiple choice; written answers only after their marking is complete), at or above the pass mark.
- **Second-person verified:** a task approved by someone other than the person who did it.

Evidence that never moves a level: bare course completion, certificate, plan ticks, a self-rating (stays "unverified").

Every automatic change must be recorded: a `competency_rating_history` row with source and reason, and the proposal/evidence row kept for audit (status `auto_applied`). It stays reversible: HR can correct it with a normal manual rating. No message of any kind is sent.

Controls: one tenant setting "Automatic capability updates" (default **ON**, on a visible settings screen, P9). Never override a tenant that already has explicit evidence or approval settings; for such tenants keep their setting. Tenant isolation and role permissions are unchanged.

## What goes to a person (exceptions only)

1. A result that would **lower** an existing assessor, assessment or manual (non-self) rating. (Verified evidence may lower a *self* rating automatically.)
2. Written answers still awaiting marking: apply when marking completes.
3. A competency that is still a gap **after** the mapped course was completed and the quiz passed (so the loop does not enrol the same course again): list it for HR, do not re-assign automatically.
These appear in the existing review queues (Rating proposals, Gap Inbox); nothing else needs a click.

## R1 · Course quiz to level (decided)

- A quiz question may be tied to a capability item (the column `lms_question_master.kasba_item_id` exists). The Course Builder lets the author choose the item per question (and "Write with AI" ties them).
- **Item-tied questions:** per item, at least 2 scored questions; item % -> level with the same bands as assessments (>=90 -> 5, >=75 -> 4, >=60 -> 3, >=40 -> 2), **capped at the level the course is mapped to and at 4**; applied **automatically**, only upward.
- **Untied questions (all existing courses, incl. 204 and 211):** on a pass, apply to **all items of the mapped competency** at min(band level, mapped level, 4), only upward, never over a higher verified rating. This is what the product's own "Update capability records when a learner passes" text already promises.
- If the course mapping has **no level**: use the competency's required level as the cap and record the reason (no more `assessment_no_course_level` dead end).
- Switch: the existing per-course "Update capability records when a learner passes" (default **ON** for newly built courses that have a level), plus the tenant setting above.
- Remove the dead competency-level proposal path: no more rows with `kasba_item_id` NULL that the engine ignores; an approval message may never claim a change that did not happen. Level 5 only via an assessment (>=90%) or a human.

## R2 · Practical tasks (decided)

Turn `task_moves_level` **ON** (tenant 6 now; other tenants follow the tenant setting default above). A verified task counts when it is linked to the competency, was approved by a different person, and is within 180 days. When **3** such tasks exist for the competency, raise the competency's items that are below the evidenced level to the **highest level stated on the task links** (if none is stated: to the role's required level), never above 4, only upward. Show the evidence on Employee Profiles > Evidence repository and on Capability Progress ("n verified tasks"). Settings screen for the threshold (default 3 tasks / 180 days).

## R3 · Overall capability score (decided)

Per person: score = 100 x sum(weight x attainment) / sum(weight) over the **required** competencies of the job role. attainment = min(verified measured level / required level, 1); a self-rated-only (unverified) or stale competency counts **0.5 x** attainment; unmeasured = 0. weight = the competency weight from `s_competency_framework_weights` if present, else 2 for mandatory and 1 for optional. Store a **monthly snapshot** per person (score plus one row per competency in a child table; MariaDB 10.1: no JSON) that is updated on every rating change and rolled up by the scheduler. One history source feeds Capability Progress, Employee Profiles > Competency history and the dashboard trend (dated by the change, never by the current row date). Show the score on My Capability, Employee Profiles, Capability Dashboard and Capability Progress with before/after.

## R4 · Career readiness (decided)

Readiness for a next role = weighted share of that role's required competencies that the person meets at the required level (same weights as R3). **Ready** >= 80% with no mandatory competency more than 1 level short; **Almost ready** 60-79%; otherwise **Not ready**. When a next role has no requirements, compute against **derived requirements** (the current role's requirements +1 level, capped at 5), clearly labelled "Derived, not defined by HR"; **do not write** derived rows to `jobrole_competency_map`. When HR defines real requirements they replace the derived ones.

## R5 · Development plans (decided)

- **Auto-create:** when a gap leads to a course enrolment, create (or reuse) **one open plan per person and competency** ("Close the <competency> gap", starting level and target level = required level), approved by the system, with actions auto-linked: one Training action per assigned course and one Milestone "Reach level N (verified)". No duplicate plans; no message is sent.
- **Progress is computed:** linked course complete (and quiz passed where the course has one), linked task approved, milestone = target level reached. Manual actions stay possible.
- **Completion:** a plan with a competency target completes **only when the target level is reached** by verified evidence; if all actions are done but the level is not reached, status = "Awaiting evidence" (set automatically, re-evaluated on every rating change). A plan without a target completes when all actions are done.
- Emit `development_plan.created`, `.progressed`, `.completed` events.

## Other automations that follow from this decision

- **Assessments (changes P7 scope):** results are applied automatically per item on submit under the evidence rules above (>=2 scored questions per item; bands 90/75/60/40 -> 5/4/3/2). The Rating proposals queue then shows only exceptions.
- **Enrolment (P8):** no server cron is needed for it to work: after a gap-causing rating is saved, run the gap responder for that single event right away (after the database commit, wrapped so a failure never breaks the save). Keep the scheduler entry as catch-up. Duplicate check covers every real status and completed courses within 180 days. HR "Assign Learning" also creates the enrolment. The 12 old undelivered events are marked skipped with a reason (tenant 7 untouched).
- **Assessment clock (P4):** unchanged, explicit Start.
- **Verification run (P15):** after the build, repeat the whole loop on the live front end with a **new** gap (for example competency 441, or 444 re-rated), and show that enrolment, plan, evidence, level change, score and history all happen without any manual approval click.

## Order of work

P7 (R1 + assessments auto-apply) -> P8 (automatic enrolment) -> P9 (R2 tasks + settings screen) -> P10 (R5 plans) -> P11 (R3 score and history) -> P12 (R4 readiness) -> P13 (tiles) -> P15 (full automatic re-test) -> P16 (Gujarati guide) -> P17. Keep updating `17` section 12 after each verified step.
