# Track T2b: the workflow builder (the drawer where a person makes or changes a workflow)

Repository: `C:\Users\MILAN\Downloads\g2gv0`, branch `milan1`. Back end: `C:\Users\MILAN\Downloads\hp_erp` (read only for you). **Read `AGENT-RULES.md` in this folder first**; it binds you.

## Read, in this order

1. `Docs/platform-services/workflows-schedules/CONTRACT.md` sections 3 to 5 and 8 to 11 (hp_erp): the definition document, schedule rule semantics, authority, the API, the builder's screen.
2. **`lib/platform/automations.ts` (g2gv0): THE INTERFACE.** Types of the definition document, the registry, the preview and every call, with the traps written next to them. Do not edit it; report gaps.
3. `components/domain/automation/builder/AutomationBuilder.tsx`: the placeholder **you replace**. Keep the exported name and every prop exactly; you may add optional props.
4. The existing builder for the Sales engine, read only: `app/platform-services/workflow/automations/builder-drawer.tsx` (333 lines: sentence summary; When / And / Then / Settings / Try it sections; dirty guard; server-error mapping), `param-field.tsx`, `lib/workflows/{draft,sentence,catalog}.ts`. It is typed for a different engine; copy the structure and the care, never import it.
5. Back end, read only, for exact behaviour: `app/Domain/Automation/Definition/DefinitionValidator.php` (every sentence a person can be shown and the field it is filed under), `app/Domain/Automation/Time/ScheduleRule.php` (rule validation: which fields belong to which frequency), `app/Domain/Automation/Support/TargetResolver.php` (what each "who" word means and which scope may use it), `app/Domain/Automation/Registry/Providers/CoreProvider.php` (the real steps and their fields).
6. The design skills named in `AGENT-RULES.md` section 3.

## What the person is doing

She is making a rule for the computer in her own words: *"every Monday at 10 give everyone in my department a task."* She is not a programmer. The page must let her say it, show her it back as a sentence, show her when it will really happen and who it will reach, and refuse to let her save something that cannot work, in words she understands, next to the field.

## What you build (you own these paths)

```
components/domain/automation/builder/**   AutomationBuilder (replaces the placeholder) and everything under it
lib/automation/builder/**                 pure logic and its tests (draft model, validation mirroring, formatting)
```

You read the people, departments and roles the pickers need from **existing** services (search `services/` and `hooks/`: HRMS departments in `services/hrms`, the GTM builder's `user` picker, role keys come from the registry's `roles`). If a lookup does not exist, do not invent an endpoint: hide that choice, say so under "Needs from the lead", and make sure nothing else breaks.

## The behaviour (every item is a requirement)

**Opening.** `automationId === null` and no `template`: first show the **starting choices**: the registry's `templates` as cards (title, who it suits, what it does, scope) and "Start from scratch". Picking one pre-fills the form (a template is a complete valid draft; nothing is saved until she saves). `automationId` set: load with `getAutomation` (skeleton, error with retry; a 404 says "This workflow is not available to you").

**The form is written as a sentence in four parts**, each a section she can read down: **Who is it for** (scope, department / team / role when needed; only `allowedScopes` and only scopes the registry offers; one sentence under the choice saying what it can reach) → **When does it start** (*I press Run* / *Something happens* / *On a schedule*) → **Only if** (conditions; collapsed behind "Add a condition" until used) → **What should happen** (steps). **More options** (collapsed): what to do if the last run is still going, what to do about a run the clock missed (with the grace minutes in words), how many times to try again, pause after how many failures in a row. Defaults are the server's; each option has a one-line explanation in plain words.

**Schedules.** Frequency *Once / Every hour / Every day / Every week / Every month / Every year* with the fields that frequency needs and **only** those (the server refuses the others): every N, time (24-hour `HH:MM` with a time picker), weekdays as seven toggle buttons, monthly *on day(s) 1, 15, last* or *on the first / second / third / fourth / last Monday*…, yearly month and day, start date, optional end (date or after N times), **time zone** from `registry.zones` (default `registry.timezone`, shown with its name). Directly under it, always: **"This will run at:"** the next five times from the server preview, in her zone, as `label` strings. Never compute them in the browser.

**Events.** *Something happens*: a picker of `registry.triggers` grouped by module, each with its description; a trigger without `has_subject` is offered only for role and organisation scopes (mirror the server's rule: the server decides, you prevent the dead end). Conditions test the trigger's `fields` (labels, not keys; operators in words: "is", "is not", "is more than", "contains", "is empty"; a value input matching the field type, a select for `enum` fields).

**Steps.** Add from a picker of `registry.actions` (group by module; hide `records` actions unless the scope is role or organisation; a personal workflow offers only the core steps, which the registry marks `module: 'platform'`); plus **Wait** ("wait 2 days, then carry on", max 30 days). Reorder (keyboard-reachable buttons; no drag-only), remove, at most `registry.limits.max_steps`. Each step renders its `params` by type: `string` and `text` inputs with a **fact helper** ("Insert: the person's name, today's date…": chips that insert `{{subject_name}}`, `{{owner_name}}`, `{{today}}`, `{{scheduled_for}}` and the trigger's own fields; the placeholder syntax is shown to her only as chips and a short hint), `number` with min and max, `bool` as a switch, `enum` as a select, `id` as a picker of the right thing, `path` (an address inside the product, e.g. `/module/lms`; say so in the help) and **`target` as "Who"**: a friendly picker over the scope's allowed words (`registry.scopes[].targets`): *Me*, *The person it is about*, *Their manager*, *Their department head*, *My team*, *Everyone in the department*, *A specific person* (people picker) and *Everyone with a role* (role picker from `registry.roles`). The **live count** ("Reaches 12 people") comes from the preview's `steps[].reaches`; when it is null show the server's `note`.

**Try it.** After every change (debounced 500 ms, cancel the older request) call `previewAutomation` and show: the whole workflow as the server's `sentence`, `problems` placed under their fields (the key tells you where: `steps.0.params.to` is step 1's "Who"), the next five times, per-step reach. While a preview is in flight keep the last good one on screen (dimmed), never flash empty. A preview error shows once, plainly, and does not block editing.

**Saving.** Two buttons at the bottom of a **new** workflow: *Save as draft* (create, or update the draft) and *Save and switch on* (create or update, then `activateAutomation`). Editing a workflow that is **on**: one button *Save changes* ("A new version starts with the next run; runs already going finish the old way."), which is `updateAutomation` and publishes. A 422 carries `errors` keyed like the preview's `problems`: put each sentence under its field with `fieldErrorsOf`, show a short summary at the top ("3 things to fix"), scroll to and focus the first. A draft with `problems` is still saved; say what is left. A 403 or 409 shows the server's sentence. Closing with unsaved changes asks "Leave without saving?" (use the dirty-guard pattern of the GTM builder). After a successful save call `onSaved({ id, activated })`.

**Plain words, everywhere.** Section titles are questions she would ask. Buttons are verbs ("Add a step", "Switch on", "Run now"). Errors come from the server and are already sentences: show them as written, and never wrap them in a generic "Error:". No jargon (list in `AGENT-RULES.md`).

**Phone.** At 390 px the drawer is full-screen, sections stack, the weekday toggles wrap, the primary buttons sit in a sticky footer, nothing needs horizontal scrolling, every target is at least 40 px tall.

## Logic you extract and test (`lib/automation/builder/`)

`draft.ts` (the draft model: blank, from a template, from `AutomationDetail.definition`, to the `DefinitionInput` the API takes; step keys never collide; removing a step never leaves a condition pointing at it), `facts.ts` (the helper chips for a trigger), `targets.ts` (the friendly "who" choices for a scope, and their API words), `schedule.ts` (which fields belong to which frequency; blank rule for a frequency; weekday and month-day helpers), `dirty.ts`, `errors.ts` (map a server key such as `steps.2.params.title` or `trigger.rule.time` to a section and a field id, and back). Every one has a node:test file with hand-written expectations.

## Component tests (jsdom, under `lib/automation/builder/`)

At least: starting choices show the templates and "Start from scratch"; picking *a weekly schedule* shows weekday toggles and not a month-day field, and switching to monthly swaps them; the preview call's `problems` appear under the right field and its next five times appear; a 422 on save puts sentences under fields and focuses the first; *Save and switch on* calls create then activate in that order; editing a live workflow offers only *Save changes*; closing a dirty form asks first; a step's "Who" offers only the words the scope allows (a personal workflow never offers "My team"). Fake only `lib/platform/automations`, never the builder.

## Done means

`tsc` shows no error in your files; `eslint` clean; `dead-controls` clean on your components; all your tests pass; the placeholder's `return null` is gone; the Unslop audit of your files is written in your report. The lead renders it in a real browser afterwards and will send you back what looks wrong.
