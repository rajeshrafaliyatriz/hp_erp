# Tasks linked to job-role duties (S1, item B, 30 Dec 2026)

**For: Milan (owner) and one manager who will check the proposals. Nothing here needs a database change: `task.jobrole_task_id` already exists. Nothing is ever linked without a person pressing a button.**

## The picture

A task can carry the **duty** of the person's job role it is an instance of (a row of the job-role task library). The duty brings its written procedure and skills into the task. Most tasks do not have one: on organisation 6 of dev, **645 of 1,643 tasks are linked** (the audit's "21" was wrong), **998 are not**, and almost every unlinked task belongs to a person whose role has duties.

Three things now exist, all of them proposals that a person decides:

| Where | What |
|---|---|
| **Assign Task**, "Custom task" (one person) | After a title of 8 or more characters, up to three duties of that person's role that look like it, each with **Attach** and **Ignore**. Attach makes the duty travel with the task (the server checks it belongs to the organisation). Change the title or the person and the attachment goes. Several people: no suggestion (a duty belongs to a role). |
| **Task Management dashboard > Duty links** (new tab) | The tasks with no duty, each with the duty it looks like and how alike they are. **Approve** or **Skip** one row, or tick several. A row stays in place and says "Linked" or "Skipped". Managers and HR only, for the people they reach (HR: everybody; a reporting manager or department head: their team). Everybody else is told in one sentence. |
| **Edit Task** (back end only) | `PUT legacy-tasks/{id}` now takes `jobrole_task_id`: a number links, `null` removes, absent leaves it as it is (the form never sends it, so saving the form changes nothing). The duty must be a duty of the organisation. The Edit Task screen has no box for it yet. |

Also closed: the old `PUT /task/{id}` wrote any posted `jobrole_task_id`, even another organisation's duty; it now keeps only a duty of the caller's own organisation.

## What a click writes

One approval = **+1 link on one task and +1 audit entry** (`task.duty_linked`, the duty's words in the entry, who did it from the token). A second approval of the same task changes nothing and writes nothing ("Already linked"). A skip writes only an audit entry (`task.duty_link_skipped`) and the task leaves the list. Removing a link from Edit Task writes `task.duty_unlinked`. Looking at the list or the suggestions writes nothing at all (proved by comparing every task before and after). Linking an old task does **not** copy the duty's skills into the task as creating one does (that would be a second write nobody approved).

## How good the matching is, said plainly (organisation 6, dev, 645 existing links used as the answer key)

`Docs/week-2026-12-28/_evidence/S1/duty-match-hitrate-org6.txt` has the full tables.

- **Wording finds few links.** Only **153 of the 645** linked tasks share even one word with the duty they are linked to, so no word-based helper can find the other four in five. The 645 links point to just 73 duties (the top 20 duties hold 83% of them): they look like loose "this work belongs under that part of the job" links, not title copies.
- **What it does find, it finds right.** At **0.50** (the cut-off for the manager's list) the first suggestion is the linked duty **18 times out of 20 (90%)**. At **0.40** (the cut-off for the hint under a typed title) it is right 21 times out of 27 (78%). Of the 17 titles that equal their duty text it finds 14, all right; the other 3 are linked to a duty of a role the person does not hold, which no matcher that looks at the person's own role can find.
- **So the list is short by design.** On the 998 old unlinked tasks the real service proposes **10** at 0.50 (for 4 people and 4 duties); `duty-proposals-org6.csv` has the ids and scores. Nothing is "wrong" about 10: it is what wording can say safely.
- **The candidate rule matters as much as the matcher.** A suggestion only comes from the duties of the roles the assignee holds (`jobtitle_id` and `allocated_standards`). On dev organisations 3 and 1 every existing link has a title equal to its duty text, but only 31% and 27% of those duties belong to a role the assignee holds, so a person-role rule would miss most of them. (A task created without a duty is still linked by exact title across the organisation, as before: this change does not touch that.)
- **A different signal is stronger, and not built.** The duty a person has been linked to most often is the right one for 54% of their tasks and is in their top three for 80% (measured by hiding each task's own link). It would turn the 998 into hundreds of proposals, but it repeats past links, which may themselves be wrong. That is your call (question 1).

## One check for a manager

Open Task Management > Duty links as a manager of organisation 6 (or as HR) and look at the 10 proposals: *is each duty the one that task belongs to?* Do not approve on dev unless you mean it: it writes. Expect roughly 9 of 10 to be right.

## Questions for Milan

1. **Should I add "the duty this person is usually linked to" as a second source?** Gain: proposals for most of the 998 old tasks. Cost: a right answer only about half of the time (54%), so the list would need a stricter way of working than "approve all". My recommendation: not yet; do the 10 first and see how the manager finds them.
2. **Linking an old task: should it also copy the duty's skills into the task** (as creating a task does)? Today it does not. My recommendation: not without a person asking for it.
3. **The Duty links tab is shown to everybody; non-managers see one sentence.** The alternative is to hide it by role, which needs the dashboard to know the role. My recommendation: leave it for now.

## Proof

| What | Result |
|---|---|
| `tests/Feature/DutyLinksTest.php` (12) | a suggestion comes from the assignee's own role and nothing is written; a login, a person of the organisation and a title are required; the list holds the unlinked tasks that look like a duty (not a linked, deleted, other-organisation or unlike task) and writes nothing; a line manager sees only their team; an employee gets 403; an approval is +1 link +1 entry, the second is +0 and the first yes is not overwritten; a duty of another organisation is 422, another organisation's task and a deleted task 404, a task of somebody else's team 403 (nothing written by any refusal); a batch answers for each task; a skip changes nothing but the log; Edit Task leaves the link alone unless it is sent, changes and removes it with an entry each, and refuses another organisation's duty without saving the form; the dry-run command only counts |
| `tests/Unit/DutyMatcherTest.php` (12) | the matcher's own rules: exact match, stemming, stop words, rarity, order, threshold and limit |
| `lib/task/duty-links.test.tsx` (14, front end) | nothing is asked for a title still being typed or for several people; Attach / Ignore / Remove link; a failed call draws nothing; the list links nothing by itself, Approve sends the task and the duty the row showed, Skip, tick and approve together, a refusal lands under its row, "for managers and HR", a failed load with Try again, "Show more", opening the task |
| The real service on dev data (read-only) | 998 unlinked tasks read, 10 proposed at 0.50: `_evidence/S1/duty-proposals-org6.csv` (ids and scores only) |
