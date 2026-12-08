# Track Y - UX2-UX6 read-only design audit - HANDOFF

STATUS: done (7 Dec 2026). `UX-AUDIT.md` in this folder holds one section per screen (35 to 40 lines each, limit 60), a "shared findings" block and the decision table at the end. Nothing was edited, no screenshot taken, no server or browser used, no test suite run, no agent started, no git write.

FILES: created `Y-ux-audit/UX-AUDIT.md` and this file. Nothing else in either repo. Scratch helpers (a signs scanner and a contrast calculator) live in the session scratchpad outside the repo.

HOW EACH CLAIM IS BACKED (tags in the document)
- [shot] saw it in an existing screenshot (Read tool); [code] read in the source at the file and line given; [calc] computed from the token values in `g2gv0/app/globals.css` (hsl) and Tailwind 4.3.1 `theme.css` (oklch) with the WCAG formula; [grep] a grep over `_evidence` and `g2gv0/lib`.
- The calculator reproduces the numbers `globals.css` already prints (white on success 2.30, on warning 2.14; dark 1.86 and 1.90). One printed number is stale: "white on destructive 3.78" now measures 4.53.
- NOT seen in any screenshot, so "code only" in the document: the library drawer's Overview / Associations / Attachments / History tabs; the Framework Structure, Matrix, Task Competencies, Proficiency and Workflow tabs; the profile's History / Evidence / Plans / Career / Profile Info tabs; the register detail's other tabs; the Learning Assignments tab and plan dialogs; any dark theme; any width under 1000 px.
- Two screenshots are older than the code and are not reported as findings (`QF9-63-own-card.png` "viewof", fixed at `cm-self-rating-panel.tsx:242`; `QF9-28` Actions menu, removed by QF10).

THE FINDINGS THAT ARE ERRORS, NOT TASTE (all in UX-AUDIT.md)
1. UX6: a green up-arrow shows on four stat cards beside "no change vs last month" (`cm-development-career.tsx:293`); the "Plans In Progress" ring uses `strokeDasharray="289"` on a circle of circumference 161.9 px, so 50% draws 89% and 56% and above draw a full ring (`:2630-2639`, computed, not seen because the screenshots show 0%).
2. UX5: Delete, bulk Delete and Revoke in the register act at once (`cm-certifications.tsx:915, 1306, 1517, 1520`).
3. UX3: the status toast is white on `bg-success`, 2.30:1 (`cm-framework-mapping.tsx:596`); proficiency level circles with white digits are 2.14:1 and 2.30:1.
4. Shared: `components/ui/status-badge.tsx` success / warning / pending badges are 2.11 / 1.98 / 1.98 : 1 in the light theme (133 files use it); read-only file, so the owner decides.
5. UX3: header buttons (Create Framework, Clone framework) show for employee 63 (`FO8-63-weighting-tab.png`); whether the server refuses is TE2's question.

REQUESTS (changes needed in files I do not own): none for the audit. For the later edit slice, the lead will need to update these pinned strings one at a time: `qf9_check.cjs` / `qf8_check.cjs` ("Competency Ratings"), `fo7_browser.cjs:128`, `qf19_check.cjs:58` (tab regexes), `fo3_check.cjs`, `qf4_check.cjs`, `qf26_check.cjs`, `competency-form*.test.tsx` ("Create Competency", "Save Changes"), `badge_color_check.cjs` (Met, Below target, Valid classes). Full lists are under "Risk" in each section.

OPEN QUESTIONS (the owner's): (1) may `status-badge.tsx` change, or is each call site overridden; (2) go ahead with sentence case on button and tab text, which breaks the case-sensitive scripts and tests listed; (3) hide write buttons from roles that cannot use them (UX3 change 3).
