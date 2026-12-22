# Request to the Audit Log session (from the Process builder work, 15 Dec 2026)

**Status: ready to hand over. Nothing here has been sent to anybody.** Every statement about the code below was re-checked against the final code on 15 Dec 2026; the check is named next to it.

Nothing in this file was done in your files. The Process builder only uses your public contract (`EventRecorder::record()`); this asks you for the catalogue entries that make its events read as sentences.

## What the Process builder writes

Through `EventRecorder::record($type, $tenant, $entityType, $entityId, $actorId, $payload)` (no `Audit::event()` call, so nothing of yours is imported). Sixteen types:

| Type | Entity (type, id) | When |
|---|---|---|
| `process.definition.created` / `.updated` / `.published` / `.archived` / `.deleted` | `process`, the process | a process (a reusable list of steps) is created (also by the legacy migration, by nobody, `from: legacy`), edited, published as a new version, archived (it has runs, so it is never really deleted) or deleted (also when that migration is rolled back) |
| `process.run.started` / `.completed` / `.cancelled` | `department_process_run`, the run | somebody starts a process for a person, a department or a record, it finishes, or it is stopped |
| `process.step.activated` / `.completed` / `.skipped` / `.claimed` / `.reassigned` / `.overridden` / `.attention` / `.due_soon` | `department_process_run`, the run | a step reaches its turn (its task is raised), is done, is skipped, is taken by a role member, is handed to somebody else, is done by somebody who is not its assignee (a reason is mandatory), needs a person (nobody can do it), or is within its last 24 hours (`.due_soon` is written by the scheduler command, so only where the clock runs) |

## The facts every payload carries (a rename later does not change history)

- every `process.definition.*` event: `process_id` and `process_name` (the name at that moment), plus what is specific to it (`version`, `steps`, `changed` = the names of the fields changed, `reason`, `from`). *Checked:* `ProcessStore::emit`, `LegacyMigrator::record`; tests `ApiDefinitionTest::test_every_change_leaves_an_event_about_the_process_by_the_person_who_made_it` and `LegacyMigrationTest::test_each_migrated_process_leaves_an_event_by_nobody_and_a_rollback_one_each_too`.
- every `process.run.*` and `process.step.*` event: `process_id`, `process_name`, `run_id`, `run_name`, and for a step `step_title` (cut at 120 characters), `step_node_key` and `assignee_id`. *Checked:* `ProcessRunEngine::withFacts`; `EngineEventsTest`.
- **a person is only ever an id** (`assignee_id`, and the actor of the event). No name or e-mail address is put in a payload: any word with an `@` is replaced by `[address removed]`, and in `reason` (the one text a person writes) a run of digits that looks like a phone number by `[number removed]` and the text is cut at 200 characters. *Checked:* `ProcessRunEngine::withoutAddresses`; `EngineEventsTest`.

## The floor

The routes under `/api/platform/process-builder` are real mutations. They rely on your coverage floor only for requests that write no event of their own (creating a group, for example). A request that writes the engine's own events leaves the floor silent: *checked on the real stack* (`_evidence/e2e/pb-e2e-api-linksOFF-run4-20261215.json`, job J7: after one completion the trail held `process.step.completed`, `process.step.overridden`, `process.step.activated` and the task's own `task.status_changed`, and no generic `http.change`).

## What I ask you to add (your files)

1. **Catalogue entries** in `app/Domain/Audit/Catalogue/*.php` for the 16 types above: module key `process-builder`, module name "Process builder", sub-module "Process" for `process.definition.*` and "Run" for `process.run.*` / `process.step.*`, tier `business` for all of them. Suggested sentences (payload keys as above; resolve the person from the id the way you already do):
   - `process.definition.published`: "{actor} published version {version} of the process {process_name}"
   - `process.run.started`: "{actor} started {process_name} for {run_name}"
   - `process.step.completed`: "{actor} completed the step {step_title} of {run_name}"
   - `process.step.overridden`: "{actor} completed the step {step_title} of {run_name} on behalf of {assignee}: {reason}" (worth `tier = security` if you think an override of somebody else's work belongs in the sharper view; I leave it to you)
   - `process.step.attention`: "The step {step_title} of {run_name} needs a person: {reason}"
2. Tell me if `entity_type = 'department_process_run'` should become `process_run` for your "history of one record" view. I keep the existing name only because the old Department engine already writes it; I will change it in one place if you prefer.

## ગુજરાતીમાં (સરળ)

Process builder માં process બનાવવો, publish કરવો, run શરૂ કરવો અને દરેક step નો ફેરફાર `EventRecorder::record` થી નોંધાય છે (૧૬ પ્રકાર, ઉપરનું કોષ્ટક). દરેક નોંધમાં process અને run નું નામ સાથે જ લખાય છે, અને માણસો ફક્ત id તરીકે (નામ કે email નહિ). Audit Log માં તે વાંચી શકાય એવા વાક્ય તરીકે દેખાય તે માટે તમારી catalogue માં ૧૬ entry ઉમેરવાની વિનંતી છે. મેં તમારી કોઈ ફાઇલ બદલી નથી.
