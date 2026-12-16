# Request to the Workflows and Schedules session (from the Process builder work, 15 Dec 2026)

**Status: ready to hand over. Nothing here has been sent to anybody.** Every statement about code below was re-checked against the code on 15 Dec 2026.

Nothing in this file was done in your files. It says what the Process builder offers at the border between your two systems, and asks for two small things on your side.

## The border, as the Process builder keeps it

- **Workflows and Schedules** = automation: something happens (an event, a time) and the system does something (notify, create a task, wait, enrol, ask for an approval). No person has to take a turn in a list.
- **Process builder** = people-work over days: a list of steps, each one a task for a named person, one after the other, with a run that shows what is done, what is waiting and what is next. Your decision D1 left Department Process on its own engine until the owner approves it; the owner's Process builder task (15 Dec) is that approval for processes. The old department engine and the old Platform "Add process" are now one engine (`App\Domain\Process`); none of your files was touched.
- **Approvals.** Your Stage B S1 (commit `c9eafc4a`) adds an approval step inside a workflow: one question, answered in the My approvals inbox, the run sleeps until it is answered. A Process builder approval step is a different thing: one step of a run of people-work, a task in Task Management with an outcome (a named way out such as Yes / No), shown in the run's rail. The two share no code and no table. To avoid two places to approve one piece of work, a workflow that needs a SEQUENCE of people (approve, then verify, then file) should start a process (request 1 below) instead of chaining approvals.
- Nothing in the Process builder sends an e-mail, an SMS or any message. A step's person gets the normal in-app "New task" notice and nothing else.

## What exists that you can call (`app/Domain/Process/Engine/ProcessRunEngine.php`)

- `start(object $process, ProcessCaller $by, array $input, ?string $syearHint = null): int` starts a run of a published process and returns its id. `$input` = `subject_type`, `subject_id`, `subject_label`, `name`, `context`, `start_key`. The key is unique per organisation (`department_process_runs.start_key`): a retry with the same key returns the run the first call started, so a workflow that retries cannot start two; the same key for a different process is refused (`sameProcessOrRefuse`).
- The starter becomes the giver of every step's task, so an automation has to name a person. Proposal: the workflow's owner. A process whose `start_policy` is `builders` (the default for new processes) accepts only an administrator, the head of the department it belongs to, or a holder of the Add or Edit right of its place as the starter (`ProcessScopeAuthority::startRefusal`); `everyone` accepts any member of the organisation. If you want a plain wrapper that takes `(tenantId, processId, starterUserId, input)` and does that authority check itself, say so and I will add `startFromAutomation()` in my files; I did not add it unasked.

## What I ask of you (your files)

1. **A "Start a process" action** in your action registry, if the owner wants workflows to start processes (for example "a new employee is added -> start the onboarding process"). I have not built it into your engine.
2. **Trigger events:** the Process builder writes sixteen `process.*` events through `EventRecorder::record()` (listed in `REQUEST-TO-AUDIT-LOG-SESSION.md`), and none of them is in `EventCatalogue::SHIPPED` (which is yours: `app/Services/Events/EventCatalogue.php`). The two a workflow is most likely to react to are `process.run.completed` (a process finished) and `process.step.attention` (a step nobody can do). Add them if the owner wants that.

## Two things you should know about shared code

- `TaskPublisher::publish()` keeps every parameter name and position (your `CoreProvider` calls it by name), but `$syear` is now `int|string|null` (a school year such as "2025" is a string) and a title is cut at **191** characters, not 255 (`task.task_title` is `varchar(191)`: a longer title raised an error on dev and was silently cut on live). Your `create_task` action gets the same cut. A `$syear` left out still falls back to the calendar year, which is wrong for an organisation whose school year differs; your action already passes `LeadActivity::currentSyear()`, which is the right thing, so nothing is needed from you.
- `LinkedTaskService` now knows a link type `process_step`: the engine is told when a step's task changes status (also while `TASK_LINKS_ENABLED` is off), and it refuses to let somebody else change who does a step from Task Management. Nothing of yours reads that type.

## ગુજરાતીમાં (સરળ)

Workflows = સ્વયંસંચાલિત કામ (કંઈ થાય તો સિસ્ટમ પોતે કામ કરે). Process builder = માણસોનાં કામના step, એક પછી એક, દરેક step Task Management માં task. મેં તમારી કોઈ ફાઇલ બદલી નથી. તમારે બે વસ્તુ કરવાની વિનંતી છે: (૧) "Process શરૂ કરો" નામની ક્રિયા ઉમેરવી, (૨) `process.run.completed` અને `process.step.attention` ને trigger ની યાદીમાં ઉમેરવા.
