# Live pilot: "Follow up when a development plan is overdue" in organisation 6 (Milan's own)

Written 30 December 2026 for Milan. **Status: prepared, NOT applied.** Nothing was written on live. It waits for Milan's "go" for the exact command below, and for the back end of this week's pull request to be merged and deployed (the trigger, the ready-made workflow and the command do not exist on live before that).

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

## Decisions for Milan before any "go"

1. **Who should hold the HR manager role in organisation 6?** Without one person, the workflow cannot do anything useful there. My recommendation: give it to yourself, then switch the workflow on.
2. **Which administrator owns it, 28 or 384?** My recommendation: the one who is you, so the pause and error notices reach you.
3. **"Go" for the `--apply` command above**, once the back end is deployed.

## Why it never pauses itself (so you are not surprised)

The engine pauses a workflow after five failed runs in a row, and a paused workflow hears nothing. Here a run fails only because a person has no manager recorded (HR was already asked), and most organisations have recorded no manager for anyone (live: 18 of 26 organisations), so five such people in a row would switch it off and lose the later plans. This workflow therefore never pauses itself; every failed run stays in the history in plain words, which is also how HR learns who has no manager (PROGRESS-S4 D14, E31, E32).
