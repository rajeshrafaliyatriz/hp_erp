# Live pilot: "Follow up when a development plan is overdue" in organisation 6 (Milan's own)

Written 30 December 2026 for Milan. **Status: APPLIED on live on 30 Dec at 15:31 IST, after Milan's written yes ("haa ane live db3 per je changes karva pade kri de").** The workflow is **#1** (the first one on live: the table was empty), active, owner user 28, in organisation 6. It was made with the command below, from the S4 session's machine with `--database=live --apply` (the server person did not have to run it). It wrote one workflow, one version and the two events that say so, and nothing else: `evidence-s4/apply-pilot-org6-live-2026-12-30.txt` has the command's output and the before and after counts. A dry run afterwards says "a copy is already there (workflow #1)".

**One thing is still missing, and it is Milan's choice: nobody holds the HR manager role in organisation 6.** Until one person does, the first overdue plan stops at step 1 with a plain sentence in the run history and nobody is told. See "Decisions for Milan" below. Also: deploy the back end of hp_erp #733 (merged 15:04 IST) before a plan can fall overdue: until the server has that code it does not know the trigger and the engine skips such an event for good. No plan fell due in organisation 6 in the last 30 days, so nothing can be lost today.

## What it does, in one picture

When a development plan is past its due date and not finished, **every HR manager gets a follow-up task**, and then **the person's manager gets a notice**. Both are inside the app. **Nothing is sent by e-mail or SMS** (the notice step "never sends e-mail or SMS", and creating a task has no mail path; read in source). The morning sweep looks only at plans that fell due in the last 30 days and tells about each plan once.

## What the dry run says for organisation 6 on live (read-only, 30 Dec 12:55 IST)

The command's own dry run was run against live inside a READ ONLY database session (`evidence-s4/read-live-pilot-dry-run-org6-2026-12-30.txt`). It said:

| Question | Answer for organisation 6 | What it means |
|---|---|---|
| Who can own the workflow? | Two active administrators: user 28 and user 384 | It runs with the access of its owner, so choose one |
| Who gets the HR task? | **Nobody holds the HR manager role in organisation 6 today** | Every run would stop at its first step: no task, no notice. **Someone must be given the HR manager role first** |
| Who gets the manager notice? | 10 of 12 active people have a manager recorded; 2 do not | For those 2 the notice cannot be sent: the run shows "failed" with one plain sentence, and the HR task is still made |
| What will the first morning sweep announce? | **0 plans** (none fell due in the last 30 days) | Nothing happens until a plan becomes overdue |
| Is a copy already there? | No | One copy only: running it again changes nothing |

## The two commands (for the person who looks after the server; run from the app folder as the web user)

```
cd /var/www/html/hp_erp
/usr/bin/php artisan automations:switch-on-template competency.plan_overdue_follow_up --tenant=6 --owner=<28 or 384>
```
This is the **dry run**: it writes nothing and prints the table above. Read it first and compare with this page.
```
/usr/bin/php artisan automations:switch-on-template competency.plan_overdue_follow_up --tenant=6 --owner=<28 or 384> --apply
```
This switches it on. **Only after Milan's "go" for this exact command.** It makes the workflow from the template and switches it on in one transaction (nothing is left half done), through the same service the screen uses, and reads the row back. A dry run pointed at live from another machine is refused on purpose: the dry run for live is run on the live server.

The same result can be had from the screen: Platform Services > Workflows, an empty list shows "Start from a ready-made workflow", and "Switch on" does the same thing (this needs the front end of this week's pull request too). The command exists for the moments when nobody can click.

## How to undo it

Platform Services > Workflows > the workflow > **Pause** (one click), or **Archive**. Nothing else was changed. Tasks already made stay (they are ordinary tasks).

## Decisions for Milan (the first two were taken on 30 Dec; the third is open)

1. **Which administrator owns it, 28 or 384?** Decided: 28, the administrator who signs in every day (said to Milan beforehand; he said yes).
2. **"Go" for the `--apply` command: given and done** (15:31 IST, workflow #1).
3. **Who should hold the HR manager role in organisation 6? OPEN, Milan's choice.** A correction of my own earlier advice: this page used to say "give it to yourself", and that was wrong. In this system a person has ONE profile (Admin, Employee or HR), and the HR manager role is the HR profile (profile 18 "HR" of the organisation, which has nobody). Giving it to an administrator takes the administrator profile away. So it has to be a person who is not an administrator, today one of the ten employees, and that person then sees HR things for the whole organisation. I did not choose a person for Milan. The change itself is one line (the person's profile becomes 18) and can be undone with one line (back to Employee, profile 17).

## Why it never pauses itself (so you are not surprised)

The engine pauses a workflow after five failed runs in a row, and a paused workflow hears nothing. Here a run fails only because a person has no manager recorded (HR was already asked), and most organisations have recorded no manager for anyone (live: 18 of 26 organisations), so five such people in a row would switch it off and lose the later plans. This workflow therefore never pauses itself; every failed run stays in the history in plain words, which is also how HR learns who has no manager (PROGRESS-S4 D14, E31, E32).
