# The screens as they were BEFORE the Process Builder: what a first-time author meets (15 Dec 2026)

Real Chromium, real front end (g2gv0 `milan1`, port 3050), real back end (port 8050, dev database), sentinel organisation 99401 (school year 2025). Screenshots are outside the repository in `D:/dev/pb-browser-2026-12-15/before-*.png`; the numbers are in `results-pass0-before.json`, `results-pass0b-before.json`, `results-pass0c-before.json` here; the scripts are `pb_pass_0*_before.cjs`. **Observed** = I saw it in the browser; **source** = read in the code.

## Platform Services → "Add process" (administrator, 1440 and 390 px)
1. **The name on the door is not the owner's word.** The page is titled "Add process", eyebrow "SETUP AND CONFIGURATION" (all capitals, wide tracking — a slop tell), a chip "In progress", sub-line "Turn a written procedure into a process, its workflow and its tasks." The owner calls it Process Builder. *Observed.*
2. **The form and its own text disagree.** With Module = "Organisation" the Procedure dropdown shows "Closing a department", but the big text box already holds an *HR onboarding* example. The text changes only when a person picks a *different* procedure (the select has only a change handler), so the shown option can never be loaded. *Observed + source.*
3. **Module dropdown = 8 names** (Organisation, HRMS, Talent, Learning, Capability, Task management, Sales & Marketing, **Platform**); no sub-modules; "Platform" is not a module a user works in. *Observed.*
4. **Process group** shows one entry for Organisation ("Department Lifecycle"); **Procedure** shows two ("Closing a department", "Standing up a new department"). There is no way to add a group or a procedure. *Observed.*
5. **Choose Sales & Marketing and the two extra dropdowns vanish** — the list of fields silently changes shape (the CRM module has no group and no procedure). *Observed* (`crmDropdownsAfterChoosingCrm: ["Module"]`).
6. **The procedure is a mini-language taught by small grey text:** "Number the steps, or start them with a dash. Put who does it in brackets at the end — (HR). Mark a sign-off with [approval]." The interface relies on instruction text to make up for the interface. *Observed.*
7. **A full stop silently removes a task.** A step ending `(IT).` makes the reader say "Steps (2) — **1** become tasks" with no warning on the line. *Observed* (reader output: `Steps (2) — 1 become tasks`).
8. **"Read it" is jargon, and it gates the Save buttons** (both disabled until pressed; the reason is a tooltip). *Observed.*
9. **Stage names do not match anything else on the platform:** "2. Process", "3. Workflow" (a tag that governs nothing: "This is a reference only"), "4. Tasks". "Workflow" means something else on the Workflows screen. *Observed.*
10. **After publishing:** the list shows "0 of 2 tasks done" and a "History" button. There is no Edit, no "waiting on", no next step, no link to the tasks. *Observed.*
11. **Automated checks (axe-core):** `color-contrast` (serious, 2 elements at 1440, 1 at 390), `landmark-banner-is-top-level` and `landmark-main-is-top-level` (moderate); **25 controls smaller than 40 px**; no horizontal scroll at 390 px; no console errors and no failed requests. *Observed.*
12. **First load 17-45 s** in dev (compile + the single-threaded back end); not a product finding by itself.

## My Tasks as the person the old process assigned a task to (Emp1, school year 2025)
13. **The task the process raised is not there.** The database holds task 4870 "Raise the IT equipment request" (PENDING, assigned to this person, SYEAR 2026). The fully rendered My Tasks screen shows 0 / 0 / 0 / 0 and "No tasks match the selected filters". With `syear=2025` (what the login gives the front end) the API returns 0 tasks; with 2026 it returns 1 (`../e2e/pb09-probe-result-20261215.json`). *Observed* — this is PB-09, verified through the real screen and the real API.

## Department Management → Process tab
14. The department list loads (100 s wait on the dev server) and shows the sentinel department with its head and 3 people. Opening a department is by the *eye* icon in the row, not by clicking the row. *Observed.*
15. **The Process tab (captured 15 Dec 14:09 after the tab finished loading):** four sub-tabs (Processes, SOPs, Policies, Rules); each process is a card with a small **cropped thumbnail of its graph** (node text about 6 px, only the middle of the graph visible, unreadable at 1440 px) and one link, "Runs". Nothing on the card says who a run is waiting on or what comes next; the only progress word is "Active · V1". *Observed* (`before-department-process-tab-1440.png`).
16. **"New Process" promises something it does not show:** the dialog's sub-line says "Start from a template, or build a blank process from scratch", but the dialog holds only Name, Category ("No category") and Description; there is no template choice in it. *Observed* (`before-department-new-process-1440.png`).
17. **No console errors and no failed requests** on this tab. *Observed.*

## What this changes
These observations are the "before" of the design work: the new screens must (a) say what the screen is for in its title and layout, not in grey hint text, (b) never show an option that disagrees with the content, (c) never lose a step silently, (d) show what is waiting and what is next, (e) pass axe and have 40 px targets, and (f) put the task in front of the person it is for.
