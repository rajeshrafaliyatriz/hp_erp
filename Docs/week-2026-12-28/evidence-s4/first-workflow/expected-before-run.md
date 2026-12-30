# Expected result of the first-workflow run, written BEFORE the run

Helper H2, 30 Dec 2026. Written from the rules only, before a single plan row was inserted, before the switch-on, the sweep or the clock was run. The machine-readable twin is
`expected-before-run.json` (the comparison script reads that one). A difference found afterwards is a finding to investigate; this file is never edited to match.

Target: the DEV database, sentinel organisation 99201 (and 99202 for the isolation row). Today is **30 Dec 2026 (UTC)**; the sweep takes "today" from the server's PHP clock, which is UTC.
The run is only valid if it happens on that date: the comparison script refuses to run on another day.

## The rules this is written from

1. **What is overdue** (`app/Support/Competency/PlanOverdue.php`, docblock): a plan is *open* when its status is `active` or `overdue` and `completed_at` is empty; it is *not rejected* when
   `approval_status` is not `rejected`; it is overdue when it has a due date and that date is **strictly before today**. A plan with no due date is never overdue. `on_hold`, `completed`
   and any unknown status are never nagged.
2. **Who the sweep looks at** (`app/Console/Commands/ScanOverduePlans.php`, docblock): the plan's person must be an active member of the plan's own organisation (status 1, not deleted);
   a deleted plan is skipped; `--within-days=30` (the value `routes/console.php` passes) means only plans that fell due in the **last 30 days**, so a plan due exactly 30 days ago is in
   and one due 31 days ago is out. One event per plan **per due date** (idempotency key `development_plan.overdue:<organisation>:<plan id>:<due date>`); a second run records nothing.
3. **What the workflow does** (the template `competency.plan_overdue_follow_up`, engine contract `CONTRACT.md` sections 6 to 8): when it hears the event, step 1 gives a task to everybody
   who holds the HR manager role of that organisation (due in 3 days, priority Medium), step 2 tells the plan person's reporting manager with an in-app notice. A step that cannot find
   its people fails the run in one plain sentence and the steps after it never start. A run happens once per event; a notice and a task are made once per run and step.
4. **No back-fill**: the workflow only hears events recorded after it was switched on, so the order is: plans, switch on, sweep, clock.
5. **Nothing is sent**: the clock writes in-app notices and task rows only. The morning sweep's own inbox notice to the person is the dispatcher's (`events:react`), which this run never starts.

## The people (read from the sentinel seed, not from the database)

| key | user id | what they are |
|---|---|---|
| a_head | 1780 | head of department A1, the reporting manager of a_emp1 and a_emp2 |
| a_admin | 1781 | administrator; the owner of the workflow |
| a_hr | 1782 | holds the HR manager role: the only person who should get tasks |
| a_emp1 | 1783 | "Emp1A WFTest", reports to a_head |
| a_emp2 | 1784 | "Emp2A WFTest", reports to a_head |
| a_emp3 | 1785 | "Emp3A WFTest", **no manager recorded** |
| a_off | 1786 | switched off (status 0) |
| b_emp | 1789 | in organisation 99202 |

## The plans I will insert, and what each one must do

Every row carries `sub_institute_id` 99201 (99202 for plan 09) and a title that starts `S4-SENTINEL `. Dates are relative to today, 30 Dec 2026.

| # | title after `S4-SENTINEL ` | person | due | what is special | event? | told | task |
|---|---|---|---|---|---|---|---|
| 01 | one day late | a_emp1 | 29 Dec 2026 | open, status active | **yes** | a_head | a_hr |
| 02 | ten days late (status overdue) | a_emp2 | 20 Dec 2026 | open, status `overdue` | **yes** | a_head | a_hr |
| 03 | due today | a_emp1 | 30 Dec 2026 | due today is not before today | no | nobody | none |
| 04 | finished late (completed) | a_emp2 | 25 Dec 2026 | status `completed`, `completed_at` 29 Dec | no | nobody | none |
| 05 | finished late (still marked active) | a_emp1 | 25 Dec 2026 | status `active` but `completed_at` set: the finished-date clause alone | no | nobody | none |
| 06 | forty-five days late | a_emp1 | 15 Nov 2026 | outside the 30-day window | no | nobody | none |
| 07 | late and rejected | a_emp2 | 27 Dec 2026 | `approval_status` rejected | no | nobody | none |
| 08 | late, person has no manager | a_emp3 | 28 Dec 2026 | open; nobody to tell | **yes** | **nobody** (the run fails at step 2 with a sentence) | a_hr (step 1 comes first, so it is made) |
| 09 | other organisation | b_emp (99202) | 26 Dec 2026 | the 99201 sweep does not look at 99202 | no (not swept) | nobody | none |
| 10 | late but on hold | a_emp1 | 20 Dec 2026 | status `on_hold` | no | nobody | none |
| 11 | late, person switched off | a_off | 24 Dec 2026 | the person is not active | no | nobody | none |
| 12 | late but deleted | a_emp2 | 23 Dec 2026 | `deleted_at` set | no | nobody | none |
| 13 | exactly thirty days late | a_emp1 | 30 Nov 2026 | the window includes the 30th day | **yes** | a_head | a_hr |
| 14 | thirty-one days late | a_emp2 | 29 Nov 2026 | one day outside the window | no | nobody | none |
| 15 | late, waiting for approval | a_emp1 | 27 Dec 2026 | `approval_status` pending_approval (not rejected), approver a_admin | **yes** | a_head | a_hr |

So the sweep announces **5 plans: 01, 02, 08, 13, 15**, and the workflow makes **5 runs**.

## What the workflow must make

For each announced plan the engine fills the template's words from the event; the expected texts, written by hand:

* Notice to a_head (user 1780), channel in-app, reason "workflow", subject `<Name>: "<title>" is overdue`, body `This development plan was due on <D Mon YYYY> and is not finished. Please check in with them.`
  * 01: `Emp1A WFTest: "S4-SENTINEL 01 one day late" is overdue`, due 29 Dec 2026
  * 02: `Emp2A WFTest: "S4-SENTINEL 02 ten days late (status overdue)" is overdue`, due 20 Dec 2026
  * 13: `Emp1A WFTest: "S4-SENTINEL 13 exactly thirty days late" is overdue`, due 30 Nov 2026
  * 15: `Emp1A WFTest: "S4-SENTINEL 15 late, waiting for approval" is overdue`, due 27 Dec 2026
  * 08: **no notice** (no manager recorded).
* Task to a_hr (user 1782), allocated by a_admin (1781), due 2 Jan 2027 (today + 3), priority `Medium`, status `PENDING`, title `Follow up: <Name>'s development plan`, description
  `The development plan "<title>" for <Name> was due on <D Mon YYYY> and is still not finished. Find out what is holding it up and agree a new date with them and their manager.`
  One task for each of 01, 02, 08, 13, 15.
* Runs: 01, 02, 13, 15 **succeeded** (summary `Created 1 task, due 2 Jan 2027. Told 1 person: "<subject>".`, 2 records); 08 **failed** with the reason
  `That person has no reporting manager recorded, so there is no one to reach.`, its step `follow_up` succeeded and its step `tell_manager` failed.

## Totals

* Events of type `development_plan.overdue` in 99201: **5** (none in 99202). Delivery rows for the clock's own consumer on those five events: 5, all `done`.
* Runs of the new workflow: **5** (4 succeeded, 1 failed). Run steps: 10.
* In-app notices of type `automation.notice` in 99201: **4**, all to user 1780. Inbox rows of type `development_plan.overdue` (the dispatcher's): **0** (`events:react` is never run here).
* Tasks in 99201: **5**, all to user 1782; idempotency keys for them: 5.
* The switch-on command's dry run, with the 15 plans in place and nothing announced yet: plans that fit the rule today **5**, told about before **0**, plans the next sweep would announce **5**,
  with a manager to tell **4**, no manager recorded **1**, follow-up tasks **5** (5 plans x 1 HR manager), 5 of 7 active people have no reporting manager recorded.
* The sweep, dry run and real: `Scanned: 5 plan(s) examined, 5 event(s) emitted, 0 already known, 2 left out as due more than 30 day(s) ago.` (the two left out are 06 and 14). Run a second time: 5 examined, 0 emitted, **5 already known**.
* A second clock beat adds nothing: runs, notices, tasks and events are the same as after the first.

## What this run cannot show

* That the live clock runs (it is the owner's laptop here), or that anything runs on the live database.
* That a person sees the notice or the task in the screens (back end only; no browser).
* The dispatcher's own inbox row to the person (`events:react`) is not exercised.
