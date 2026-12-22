# Brief B: how professional project and support tools behave

Agent B, 2026-12-15. Status: `agent-read` until the lead re-checks two claims. Suggested re-checks: (1) the MS Project line "drag a Gantt bar ... Finish No Later Than (FNLT) constraint" in [V:msp-sched]; (2) "Only working days are considered when calculating lag" in [V:op-rel].

**Tags.** `[TAG:ref]` follows a claim. V = verified: I read the page text myself on 2026-12-15 (plain HTTP fetch, text kept in `D:/dev/sp-scratch/B/pages/`). S = read in source (opf/openproject `dev` branch, 2026-12-15, commit not recorded). I = inferred (from what is stated). U = unverified: a search-tool or fetch-tool summary of a primary page, a forum opinion, or a page I could not read. `ref` resolves under Sources. A cell says `unknown` where I found nothing; it is not a claim that the feature is absent.

**Coverage.** Read: Jira Plans and space timeline, ClickUp, monday.com, Smartsheet, Linear, Microsoft Project desktop help, OpenProject (docs and repository). Asana: its help centre is JavaScript-rendered and came back as an empty shell from both curl and the fetch tool, so Asana rests on three public forum threads plus search summaries. Onboarding patterns: Freshservice (read); ServiceNow customer projects (fetch-tool summary only). Not attempted: Wrike, Zendesk, Freshdesk.

## 1. Matrix (rows = questions 1-7)

| Q | Jira Plans / timeline | Asana | ClickUp | monday.com | Smartsheet | Linear | MS Project | OpenProject | Onboarding patterns |
|---|---|---|---|---|---|---|---|---|---|
| **1 Undated work** | Auto-scheduler by default also schedules items with no dates, from sprint or release dates [V:jira-auto]; a child without a parent is not on the timeline [V:jira-tl]. No tray found. | "Unscheduled" bucket you drag onto dates [U:as-help]. | Gantt sidebar lists tasks with no dates; one click sets start and due, or drag the brackets [V:cu-gantt]. | Dependencies never create dates; the Duration column fills a range starting today [V:mon-dep]. | Start plus duration gives the end, skipping non-working days; rows with neither: unknown [V:ss-dep]. | Timeline lists projects only; issues never appear [V:lin-time]. Undated projects: unknown. | A new automatic task starts on the project start date [V:msp-sched]. Blank manual dates: unknown. | Dates set by drag or fields; manual by default [V:op-sched]. Undated rows: unknown. | n/a |
| **2 Drag with dependents; FS/SS/FF/SF; lag; weekends** | No shift on drag; the dependent turns red "off-track" [V:jira-deps]. Every link type is treated as Blocks (FS); no lag or SS/FF/SF documented [V:jira-cfg]. Weekends: unknown. | Post by Asana's community manager, 2019: dependents' dates auto-adjust [V:as-f1]. Moves only on overlap [U:as-f3]. Modes Maintain/Consume/None [U:as-help]. | Opt-in "Reschedule dependencies" (Gantt layout option): whole chain moves by the same days [V:cu-gantt] [V:cu-res]. Only "waiting on" and "blocking" [V:cu-rel]. "Skip Non-Working Days" app skips weekends and holidays [V:cu-res]. | Per-column mode: Flexible (fix overlaps only), Strict (same shift), No action (draw only) [V:mon-dep]. Lead/lag in Strict. Weekends skipped only if admin sets "Hide Weekends" [V:mon-dep]. | Dependents recalculate at once; FS/SS/FF/SF; lag in working days [V:ss-dep]. Typing over a driven date removes the predecessor [V:ss-dep]. | End-to-start only; dragging "bumps" backlog/planned dependents; Cmd/Ctrl keeps the chain, Shift moves all [V:lin-dep]. | Automatic tasks: engine moves dependents. Manual tasks follow a link only when it is created (option exists) [V:msp-sched]. Lag +, lead -, "14FS+3d" [V:msp-pred]. Lag unit working vs elapsed: unknown. | Per item: Manual (default; relations kept, nothing moves) or Automatic (successor starts next working day; pushed when the predecessor moves) [V:op-sched] [V:op-gantt]. FS only; lag = minimum working days, default 0, may be negative [V:op-rel]. Bars cannot land on non-working days unless the item opts out [V:op-gantt]. | n/a |
| **3 Conflicts and failures** | The plan is a draft sandbox; "Save changes" needs Plans-admin and space-edit rights [V:jira-save]. Concurrent edits: unknown. | unknown | unknown | unknown | unknown | unknown | unknown | An API write must carry `lockVersion` (optimistic lock) [V:op-api]. UI text "updated by at least one other user in the meantime" [S:op-yml]. Every Gantt action is saved at once and felt slow [V:op-faq]. | unknown |
| **4 Parent / child / programme; roll-up; double count** | Parent dates inferred from children only when empty; manual dates win [V:jira-roll]. Double count: unknown. | unknown | Gantt at Space or Folder level pulls tasks from child Lists; one task can sit in several Lists via an app [U:search]. | Portfolio board "connected and synced" to separate project boards; a project created from it is auto-connected [V:mon-port]. Roll-up maths: unknown. | Start, End, Duration, % Complete roll up to parent rows, read-only; a parent's predecessor binds all children [V:ss-dep]. | Initiatives group projects; sub-initiatives exist [U:search]. Progress maths: unknown. | Master project holds subprojects as summary tasks; "Link to project" is two-way, read-only option exists [V:msp-master]. Subprojects act as summary tasks in the overall critical path [V:msp-crit]. | Subprojects; Portfolio, Program, Project types with composition rules [V:op-port]. % complete total weighted by work or simple average; statuses can be excluded [V:op-prog]. | Freshservice: a ticket links to a project or task via the task's Associations tab [V:fresh]. ServiceNow: customer project has an Account field; cases attach to project and to task [U:snow]. |
| **5 Tickets next to tasks; SLA** | Timeline dependency lines join items of a single space only [V:jira-link]. Request or SLA on a plan: unknown. | unknown | unknown | unknown | unknown | Issues cannot be shown on the timeline, by design [V:lin-time]. | n/a | No ticket object read. | A link, not a bar: Freshservice association [V:fresh]; ServiceNow related lists on project and task, manager sees the case read-only [U:snow]. SLA on a project timeline: no source found. |
| **6 Bar anatomy; status cues** | Dependency lines or numbered badges, red when off-track [V:jira-deps]; a rolled-up bar fades where a date is missing [V:jira-roll]; zoom Weeks/Months/Quarters [V:jira-tl]. | unknown | Zoom with Cmd/Ctrl+scroll; reorderable sidebar tree; Done tasks shown unless filtered [V:cu-gantt]. | Colour-by and label-by, colour legend, grey baseline snapshot; milestones and critical path only on Pro/Enterprise [V:mon-gantt]. | Optional % complete overlay inside bars; critical path highlight [V:ss-cols] [V:ss-dep]. | Group by initiative; day to quarter scale; shows milestones, dependencies, health [V:lin-time]. | Critical tasks red in the Detail Gantt [V:msp-crit]. Zoom, density: unknown. | Milestone = diamond; black or red bracket under a parent (red = children outside its set dates); non-working days shaded; saved views (favourite, private) [V:op-gantt]. | n/a |
| **7 Keyboard and accessibility** | Plan keys T, W/M/Q/Y/X, R [V:jira-kbd]; due date by keyboard through the Cmd/Ctrl+K palette, on a work item [V:jira-due]. No bar-move claim. | unknown | No keyboard claim on the page; click-to-schedule from the sidebar [V:cu-gantt]. | Only Ctrl+G (collapse groups) [V:mon-gantt]. | A date typed in a cell is a non-drag route [V:ss-dep]; no keyboard claim read. | Command bar (Cmd/Ctrl+K) sets Blocked by / Blocking without dragging [V:lin-dep]. | Dependency type and constraint set in the Task Information dialog [V:msp-pred]; no keyboard-move claim read. | Stated target WCAG 2.1 [V:op-a11y]; the shortcuts page lists no Gantt-bar moves [V:op-kbd]; dates also editable in fields [V:op-dates]. | n/a |

**Notes (quotes, at most 25 words).**
- OpenProject lag: "Only working days are considered when calculating lag." [V:op-rel]
- OpenProject manual mode: "A successor can even be moved such that it begins and ends before a predecessor." [V:op-rel]
- OpenProject API: "it is mandatory to provide the value of lockVersion which was received by the GET request" [V:op-api]
- OpenProject portfolios: "Portfolios cannot have a parent and always exist at the top level." [V:op-port]
- MS Project: "If you drag a Gantt bar to change the finish date of a task, Project automatically assigns a Finish No Later Than (FNLT) constraint" [V:msp-sched]
- Smartsheet: "This overrides the association with the predecessor and removes the predecessor value from the row." [V:ss-dep]
- Jira: "manually adjusting the length of a schedule bar via drag and drop assigns a date to your work item." [V:jira-roll]
- Linear: "Individual issues cannot be viewed on the timeline" [V:lin-time]
- monday: "They will not automatically create timelines for your items." [V:mon-dep]
- ClickUp: "Tasks without start and due dates can be scheduled from the Gantt sidebar" [V:cu-gantt]
- ClickUp: dependents "will be moved earlier or later by the same number of days" and this reaches "throughout your Workspace" [V:cu-res]
- ServiceNow (summary only): "The customer project manager has read-only access to the Case form." [U:snow]
- Source reading ([S:op-src]): the rescheduling service orders predecessors before successors and children before parents, and filters manually scheduled work packages out of the set it reschedules.

## 2. Real complaints (question 8)

OpenProject items were read through the public tracker API of community.openproject.org on 2026-12-15: titles and statuses for all, descriptions only for 61807 and 84020. The Asana threads were read as JSON from the forum.

1. Asana forum, 2020: asks how to make dependents move even when their dates do not overlap; a reply says slack between the tasks is treated as available. [V:as-f2]
2. Asana forum, 2022: changing a due date in Timeline does not move the dependent task in another project, only in the same project. [V:as-f3]
3. OpenProject [work package 65130](https://community.openproject.org/wp/65130): unable to set an earlier finish date for an automatically scheduled successor (closed, June 2025). Title only. [V:op-wp]
4. OpenProject [64836](https://community.openproject.org/wp/64836): incorrect rescheduling after non-working days are changed (closed, June 2025). Title only. [V:op-wp]
5. OpenProject [62342](https://community.openproject.org/wp/62342): after the 15.4.0 update, work packages with no dates or fixed dates were put in automatic mode (closed). Title only. [V:op-wp]
6. OpenProject [62426](https://community.openproject.org/wp/62426): dates and scheduling mode lost when a project is created from a template (closed). Title only; relevant to template-per-customer. [V:op-wp]
7. OpenProject [61807](https://community.openproject.org/wp/61807): Gantt and relations tab not synchronised; a list edit of a child's subject or dates was not reflected in the relations tab (description cut off in my read; closed). [V:op-wp]
8. OpenProject [84020](https://community.openproject.org/wp/84020): Gantt "loading is very slow" with many items and baseline on (closed, Nov 2026); its FAQ also says every Gantt action is saved and feels slow. [V:op-wp] [V:op-faq]

Gap: I found no verifiable Jira, ClickUp, monday, Smartsheet or Linear complaint with a readable public link (see section 5).

## 3. What to borrow, what to avoid (each tied to a matrix row; all `I` unless tagged)

**Borrow**
- Row 1: an *Unscheduled* tray where one click gives both dates and says which default was applied (ClickUp). monday shows the converse: dependency logic never invents dates, so a task needs dates before dependency rules run. Supports hypothesis H1. (I)
- Row 2: make moving dependents a visible choice, never a side effect. Jira shows red off-track, monday has a "No action" mode, ClickUp makes rescheduling opt-in, Linear uses modifier keys. Our "show the violation, offer Move dependents" sits inside that range. (I)
- Row 2: say the lag unit on the link. Working days is the norm in the docs I read (OpenProject, Smartsheet). Elapsed is a separate explicit choice. (I)
- Row 3: keep a version token on every write and refuse stale ones with a plain sentence (OpenProject `lockVersion`). Our `expected_updated_at` returning 409 is the same idea. Jira's save-later sandbox is a different model and does not fit save-on-drag. (I)
- Row 4: compute parent values on read and show them read-only (Smartsheet). If a parent keeps its own dates, show the mismatch with its children (OpenProject bracket, Jira warning). Offer a status that is excluded from totals (OpenProject), e.g. cancelled. (I)
- Row 5: keep tickets as links with their own list on the project and the task (Freshservice, ServiceNow), not as extra bars; Linear keeps issues off its timeline altogether. No source shows an SLA deadline on a project timeline, so any ticket-deadline marker is our own design. (I)
- Row 6: pair every colour with a second cue: shape (diamond), shading (non-working days), line or badge form, a legend. (I)
- Row 7: no vendor claims moving a bar by keyboard. Jira's palette date edit and Linear's command bar are the closest. Our non-drag path (WCAG 2.2 SC 2.5.7, 2.1.1) is our own design, not something to borrow. (I)

**Avoid**
- Row 2: silent constraints. MS Project adds FNLT when a finish date is dragged. (V:msp-sched)
- Row 2: silent link deletion. Smartsheet drops the predecessor when a driven date is typed over. (V:ss-dep)
- Row 4: pinning by dragging. In Jira, resizing a rolled-up parent bar assigns it real dates. (V:jira-roll)
- Row 2: unbounded blast radius. ClickUp reschedules dependents "throughout your Workspace". With one task row in two projects, a drag in one could move the other; our scope must be visible. (V:cu-res, I)
- Rows 2 and 4: Asana users report dependents moving only on overlap and not across projects. If one task row sits in two Support Projects, behaviour must be identical in both and must explain itself. (V:as-f2, V:as-f3, I)
- Row 3: the OpenProject bug record shows views disagreeing (61807) and a slow save-per-action Gantt (84020, FAQ). One write path, one refresh rule. (V, I)

## 4. Implications for our data model (options and evidence; no decision)

Nothing here says one entity per level. The pattern in the sources is one project entity with either a parent pointer, a type, or a link to something else; the three options below are not mutually exclusive.

- **Child project** (parent pointer on the one project table). OpenProject: "Projects can have a portfolio, program, or another project as a parent" [V:op-port]. MS Project: a master with subprojects shown as summary tasks [V:msp-master]. Smartsheet: parent rows computed, read-only [V:ss-dep]. Fits "many Support Projects under one main project" as a tree. Evidence for a child with two parents: none found.
- **Linked project** (link table). monday connects project boards to a portfolio board [V:mon-port]. Freshservice and ServiceNow link tickets or cases to a project or a task [V:fresh] [U:snow]. Cost seen in the sources: links across containers are weaker for scheduling. Jira timeline dependencies span a single space only [V:jira-link], and an Asana forum thread reports no date shift across projects [V:as-f3].
- **Project type** (a flag on the same table plus composition rules). OpenProject: projects, programs and portfolios are all "workspaces" sharing members, permissions, status and description, with rules about what may sit under what [V:op-port]. ServiceNow's customer project carries an Account and customer contacts [U:snow]. A type mainly decides which fields and rules apply.

Reading across them (I): OpenProject is parent pointer plus type, ServiceNow is project plus a customer link, monday is project plus a connection. Every tool that documents a main-to-child structure (OpenProject, MS Project, monday, ServiceNow) shows one main with many children.

**How roll-up is usually decided** (I, from the sources above):
1. Dates and percent are computed from children and read-only (Smartsheet). Where a parent may hold its own dates, the mismatch is displayed (OpenProject red bracket) or the manual value wins and a drag pins it (Jira).
2. Percent is a configurable mode: weighted by work or simple average, with status exclusion (OpenProject [V:op-prog]). Smartsheet's weighting is only in a search summary [U:search].
3. Programme and portfolio levels show indicators next to their children and are "for visibility and coordination rather than execution" (OpenProject [V:op-port]); monday's portfolio board is a synced overview of separate project boards [V:mon-port]. I found no case where child tasks are merged into the parent's own list.
4. Double counting: tools that give a task one home avoid it by construction (inferred for Jira, Linear, OpenProject, MS Project from how their docs scope everything to one project or space; not stated). I found no statement on double counting for tools that allow a task in several containers (ClickUp, Asana: unknown). Our many-to-many link therefore sits with the minority. At every aggregation level we would need to count a task once by id and show "also in" instead of adding.

## 5. What I could not verify, and what would settle it

- **Asana (all rows):** the help centre is JavaScript-rendered. Settle by opening the "Auto-shift dates for dependent tasks" and Timeline articles in a browser, or the Asana API reference for the data model.
- **Wrike, Zendesk, Freshdesk:** not attempted.
- **MS Project lag unit (working vs elapsed days):** not stated in the pages I read. Settle with the duration and elapsed-units help article, or by testing in ProjectLibre or GanttProject as planned for Step 4.
- **ClickUp:** lag and dependency types beyond waiting/blocking; "Tasks in Multiple Lists" behaviour (page URL not found, only a search summary); Gantt progress and critical path.
- **monday:** the list of advanced dependency types, lag units, handling of undated items in Gantt, concurrent edits.
- **Jira:** whether Jira Service Management requests and SLA timers can appear on a plan; any undated-work tray (none found); public-tracker queries returned nothing relevant, so no Jira complaints. Settle with the JSM help on linking requests to work items and a trial plan.
- **Linear:** sub-initiative depth, progress and health roll-up, undated projects (search summary only).
- **Smartsheet:** percent-complete weighting, keyboard support, concurrent edits.
- **Question 3 for every tool except OpenProject and Jira:** conflict behaviour. Settle with each vendor's API reference (versioning or conflict codes) or a two-browser test.
- **ServiceNow:** read through a fetch-tool summary, not verbatim; open the page and check whether a case can link to more than one project task.
- **Default zoom, row density, saved views:** mostly not stated on the pages read.
- **Page dates:** none of the help pages show a reliable publication date; behaviour may have changed since. The OpenProject files are the `dev` branch of 2026-12-15.
- **Search and fetch tool output:** used only to find URLs; any fact that rests only on such a summary carries `U`.

## Sources (all accessed 2026-12-15)

[V:jira-auto]: https://support.atlassian.com/jira-software-cloud/docs/how-does-the-auto-scheduler-in-advanced-roadmaps-work/
[V:jira-tl]: https://support.atlassian.com/jira-software-cloud/docs/what-is-the-roadmap/
[V:jira-roll]: https://support.atlassian.com/jira-software-cloud/docs/roll-up-dates-on-your-timeline/
[V:jira-deps]: https://support.atlassian.com/jira-software-cloud/docs/what-are-dependencies-in-advanced-roadmaps/
[V:jira-link]: https://support.atlassian.com/jira-software-cloud/docs/create-or-remove-dependencies-on-your-timeline/
[V:jira-cfg]: https://support.atlassian.com/jira-software-cloud/docs/configure-dependencies-in-jira-for-advanced-roadmaps/
[V:jira-save]: https://support.atlassian.com/jira-software-cloud/docs/save-changes-made-in-advanced-roadmaps/
[V:jira-kbd]: https://support.atlassian.com/jira-software-cloud/docs/what-keyboard-shortcuts-are-available-in-advanced-roadmaps/
[V:jira-due]: https://support.atlassian.com/jira-software-cloud/docs/edit-the-due-date-of-an-issue-with-your-keyboard/
[V:cu-gantt]: https://help.clickup.com/hc/en-us/articles/6310249474967-Create-and-share-a-Gantt-view
[V:cu-res]: https://help.clickup.com/hc/en-us/articles/6304547785367-Rescheduling-dependencies
[V:cu-rel]: https://help.clickup.com/hc/en-us/articles/6309155073303-Intro-to-Dependency-Relationships
[V:mon-dep]: https://support.monday.com/hc/en-us/articles/360007402599-Dependencies-on-monday-com
[V:mon-gantt]: https://support.monday.com/hc/en-us/articles/360015643840-The-Gantt-Chart-View-and-Widget
[V:mon-port]: https://support.monday.com/hc/en-us/articles/13337066797202-The-portfolio-solution
[V:ss-dep]: https://help.smartsheet.com/articles/765727-enabling-dependencies-using-predecessors
[V:ss-cols]: https://help.smartsheet.com/articles/765737-project-sheet-columns-start-date-end-date-duration-complete-and-predecessors
[V:lin-dep]: https://linear.app/docs/project-dependencies
[V:lin-time]: https://linear.app/docs/timeline
[V:msp-sched]: https://support.microsoft.com/en-us/project/how-project-schedules-tasks-behind-the-scenes
[V:msp-pred]: https://support.microsoft.com/en-au/project/predecessors-task-field
[V:msp-master]: https://support.microsoft.com/en-us/office/link-projects-to-create-a-master-project-in-project-desktop-36bcd34d-db5c-403a-9eca-90e878920f2a
[V:msp-crit]: https://support.microsoft.com/en-us/project/manage-your-project-s-critical-path
[V:op-gantt]: https://www.openproject.org/docs/user-guide/gantt-chart/
[V:op-sched]: https://www.openproject.org/docs/user-guide/gantt-chart/scheduling/
[V:op-rel]: https://www.openproject.org/docs/user-guide/work-packages/work-package-relations-hierarchies/
[V:op-dates]: https://www.openproject.org/docs/user-guide/work-packages/set-change-dates/
[V:op-port]: https://www.openproject.org/docs/user-guide/portfolios/
[V:op-prog]: https://www.openproject.org/docs/user-guide/time-and-costs/progress-tracking/
[V:op-kbd]: https://www.openproject.org/docs/user-guide/keyboard-shortcuts-access-keys/
[V:op-a11y]: https://www.openproject.org/docs/development/accessibility-checklist/
[V:op-api]: https://www.openproject.org/docs/api/endpoints/work-packages/
[V:op-faq]: https://www.openproject.org/docs/user-guide/gantt-chart/gantt-chart-faq/
[V:op-wp]: https://community.openproject.org/api/v3/work_packages
[S:op-src]: https://github.com/opf/openproject/blob/dev/app/services/work_packages/set_schedule_service.rb
[S:op-yml]: https://github.com/opf/openproject/blob/dev/config/locales/en.yml
[V:as-f1]: https://forum.asana.com/t/auto-shifting-dependency-dates-is-now-available-on-all-projects/65503
[V:as-f2]: https://forum.asana.com/t/timeline-dependencies-without-overlap/77247
[V:as-f3]: https://forum.asana.com/t/dependencies-between-tasks-of-different-projects/172827
[U:as-f3]: https://forum.asana.com/t/dependencies-between-tasks-of-different-projects/172827
[U:as-help]: https://help.asana.com/s/article/auto-shifting-dates-for-dependent-tasks?language=en_US
[V:fresh]: https://support.freshservice.com/support/solutions/articles/50000003903-associate-tickets-problem-change-and-asset-with-the-project-and-project-tasks
[U:snow]: https://www.servicenow.com/docs/r/washingtondc/customer-service-management/customer-project-manager-tasks.html
[U:search]: #5-what-i-could-not-verify-and-what-would-settle-it
