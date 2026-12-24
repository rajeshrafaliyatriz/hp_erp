# PR: g2gv0 `milan1` into `main`: Organisation Management, front end

Compare: https://github.com/zeeltank/g2gv0/compare/main...milan1

Pairs with the hp_erp PR (`PR-hp_erp.md`). Either can be merged first; a screen shows "This part is not available yet on this server" for a route the server does not have.

## What changes

- **Employee Details drawer**: full size, seven tabs (Profile, Attendance, Documents, Job role, Skills and competencies, Certificates, History), each tab scrolls by itself, one line of purpose under each title. Built on `RecordDrawer` and `PageTabs`.
- **Profile**: personal, work, address, reporting and more sections. Address uses the Sales geography (Country, State, City pickers) and a typed PIN with a check; Reporting method is a list; Reporting manager lists active people only; Emergency contacts (name, relationship, country code and number; add, edit, remove).
- **Attendance**: the sub-tab and the tab are one section (HRIT data). **Documents**: the Document Library. **Certificates**: one list; download goes through a bearer header, never a token in the address. **History**: one list with previous and new values.
- **Job role** (inner tabs Role and tasks; Level of responsibility with responsibilities add, edit, remove) and **Skills and competencies** (Competencies merged with Capability Progress; Skills renamed from "Job Role Skill", 1 to 5 level, no K/A/B/A cards, KASBA kept).
- **Organisation profile**: Structure Preview removed (the Structure tab stays); six-part registered address; phone with country code; sister companies as cards with edit and delete; one Save and Cancel.
- **Sidebar**: `hooks/use-sidebar-navigation.ts` hides a menu row that has no children when other rows sit under its link, so the three emptied Organisation folders do not show as dead entries after the sidebar migration.
- Removed (nothing imports them): `personal-info-tab`, `upload-doc-tab`, `jobrole-tasks-tab`, `lor-tab`, `jobrole-skill-tab`, `competency-assessment-tab`, `competency-rating-tab`, `expected-competency-tab`, `employee-transfer-history`. Pinned tests were updated on purpose.

## Checks run (24 Dec 2026)

`tsc`: the same 14 errors as before (none new); ESLint on all 79 changed files: 0 findings; node tests: 445 pass (31 files), after the merge with `origin/milan1` and `origin/main` 327 organisation and scaffold tests pass again; a check of every `apiClient` call against the server route list (`docs/organization-management/_evidence/check_om_contract.mjs`): 83 matched, 0 missing, 2 dynamic checked by hand; dead-controls: the same 2 findings as before, in files this work does not touch. Mutation checks: Track C 19 of 19 on the front end; Track D one assertion (the skill save body).

## Not verified (please test on the live front end)

- **No screen was rendered in a browser by the build**: layout at 1280 px and 390 px, scrolling, focus and colour contrast are checked by class scan and tests only. Please look at every tab, and the Organisation profile.
- No request was made to a real server; every test uses a fake. The new routes need the hp_erp PR.
- The competency definition dialog is replaced by a link to the Competency Library (only when the person's menu has that page); the "weight x rating" line is gone.
- A skill level cannot be cleared (the server ignores empty).
- `custom-fields-section.tsx` is left in place unused.

🤖 Generated with [Claude Code](https://claude.com/claude-code)
