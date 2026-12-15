# F2 report: Audit Log front end, round 2 (g2gv0, milan1). Nothing committed or staged.

**Files.** New in g2gv0: `components/domain/audit/role-history.tsx`, `README.md` (recipe + unslop credit). Rewritten: `use-audit-facets.ts` (react-query, shared). Edited (mine): `lib/audit/format.ts` + test, `services/audit/types.ts`, `audit-{list,detail,entries,filters,export-button,timeline}.tsx`, `use-audit-feed.ts`, `audit-panel.tsx`. Host files (git-clean first): `employee-directory-sheets.tsx` (History tab), `role-permissions-view.tsx` (History button). Evidence: `F2_*.cjs|php`, screens 10-25, 28.

**Ran (verified).** format tests 35/35. eslint on my files clean (the 6 errors in `employee-directory-sheets.tsx` are old code, lines 361-546). Scoped tsc 0. Browser (auditor, administrator, employee, role-less viewer; 1440 and 390 px): 0 console errors. Keyboard pass: Tab reaches a row (20 presses), Enter opens, focus inside, Tab stays inside, Escape closes, focus returns to the row. axe-core: 0 violations in my parts at both widths. Host only: 2 moderate (nested landmarks in the shell), 3 serious in the employee drawer (no dialog name, avatar contrast, close size). Export downloads a CSV; Technical details show for the administrator; search "Esha" gives 2 rows; Done by: Automatically 0, A person 7; Reset works. Old-log and "details not recorded" drawers were verified with 2 synthetic rows injected by the browser (no real ones exist on dev).

**Duplicate calls:** React StrictMode in dev (pairs start 5-27 ms apart at mount; the host's `/account/me` doubles the same way). Not an effect dependency; production runs once. Left alone.

**Done.** Empty state words; "(current name)" for actor and subject with the drawer line; partial rows say "Details of what changed were not recorded for this kind of event"; the coordinator's old-log items (marker, labelled `note`, no table, source rows).

**Timeline placed.** Employee drawer: History tab (it already has tabs). Roles: History button opening a drawer (one fixed card, unsaved matrix edits stay untouched); shown only with the Audit right and `can_export` true. Hidden-for-others proven at the API (`/facets`: HR 403, viewer false), not in the browser: those test roles are bounced to "no screens".

**Skills.** unslop: spacing stays on 4px; chips radius 8 not pills; row hover and focus read apart from day headings; sentence case, ellipsis loading text; no gradient/emoji in my files. web-design-guidelines (bundled): overscroll-contain, text-pretty, translate=no, 24px target (chip close, row button), motion-reduce on spinners, live count. impeccable audit: contrast, touch targets. Credit in the README.

**Decisions.** Sentence case over the Vercel Title Case rule. Added actor kind `anonymous`; `import` counts as manual, as the server does.

**Not done.** My own `next dev`: Next 16 allows one per folder and the owner's (3000) was running, so I loaded pages from it, sent its API calls to my 8020, stopped only 8020, left `next-env.d.ts` alone. Filters are not in the URL. impeccable's detector was not run. The shell header (gradient, uppercase label) is the host's. Pipeline tab not re-checked.
