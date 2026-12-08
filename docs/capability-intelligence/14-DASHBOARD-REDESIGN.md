# Capability dashboard: full redesign (8 December 2026)

*Written for the owner, in plain words. Code lives in two repositories: back end `hp_erp` (branch `Milan-2`), front end `g2gv0` (branch `milan1`). Nothing in this work changes a database.*

## 1. What you asked for

The dashboard "looks hard to understand as a human". Remove the Business unit dropdown. The closed dropdown "Figures, work queues and recent activity / Summary tiles, progress, shortcuts and the assessment calendar" and the calendar "is not working". Redesign it completely, research the best public dashboard designs and design skills first, make the decisions myself, and build the new design so that every module's dashboard and the main dashboard can use it later.

## 2. What was really wrong (found in the code, not guessed)

| What you saw | The real cause |
|---|---|
| Hard to understand | 24 clickable things, six identical counters, four rings whose colours meant nothing, six filters, eleven links called "View all", and the useful part hidden behind a closed dropdown. |
| Business unit dropdown | It filtered by a free-text column on job roles (`s_user_jobrole.industries`), not by a real business unit. Role location and Job family were the same kind of filter. |
| The closed dropdown | A button that was closed by default; nearly everything on the page was inside it. |
| Calendar not working | **It was never a calendar**: one line of text (a cycle name and a count) and a "View Calendar" button that opened the Assessments page. The server sent no events at all, so no repair was possible; it had to be built. |

## 3. What the research found

Public galleries and ten well-known products (Linear, Stripe, Ramp, Gusto, Mercury, Culture Amp, Lattice, Leapsome, Visier, Infor), twelve component libraries and four sources on dashboard principles. The patterns that repeat in dashboards people find easy:

1. Actions before analytics: Gusto shows only the top three tasks, Ramp opens on a task feed.
2. One big number and one sentence (Visier writes a plain-language narrative beside its charts).
3. Four to six numbers at the top, detail one click down.
4. Colour only for status; calm neutral surfaces.
5. One screen per audience (admin, manager, employee).
6. A ranked gap list is the standard skills view (Infor Skill Overview, Leapsome).
7. A small calendar is a month grid with dots plus a list for the chosen day (Cal.com, ServiceNow); the list is the part people use.

Rejected: React Bits (marketing-style effects, hard-coded colours, Commons Clause licence), Aceternity (3D backgrounds, paid), Tremor (React 18 and Tailwind 3 only), Mantine (own styling system), Magic UI and Cult UI (animation toys). The app already has Recharts 3, `react-day-picker`, Geist and Tailwind 4, so **no new library was added**.

Sources (several are vendor or blog pages, so they are working conventions, not standards): [Dashboard Design Patterns, IEEE VIS 2023](https://dashboarddesignpatterns.github.io) · [SaaSFrame](https://www.saasframe.io) · [Mobbin](https://mobbin.com) · [Linear Insights](https://linear.app/docs/insights) · [Ramp homepage](https://support.ramp.com/introduction-to-homepage) · [Gusto notifications](https://support.gusto.com/article/178361225624246/notifications-center) · [Lattice HR dashboards](https://lattice.com/articles/hr-dashboards-examples-and-best-practices) · [Leapsome competency framework](https://www.leapsome.com/product/competency-framework) · [Visier Vee Boards](https://docs.visier.com/visier-people/Analytics/analyses/vee-boards/vee-boards.htm) · [Infor Skill Overview](https://docs.infor.com/ghrtm/2026.x/en-us/ghrtmanalyticslib/ghrtmanalyticsug/ddj1757131188678.html) · [shadcn blocks](https://ui.shadcn.com/blocks) · [shadcn charts](https://ui.shadcn.com/docs/components/chart) · [React Bits licence](https://raw.githubusercontent.com/DavidHDev/react-bits/main/LICENSE.md) · [react-day-picker accessibility](https://daypicker.dev/guides/accessibility) · [ServiceNow Now Calendar](https://horizon.servicenow.com/workspace/components/now-calendar) · [Impeccable](https://github.com/pbakaus/impeccable) · [skill comparison](https://claudeskills.info/blog/frontend-design-vs-impeccable-vs-ui-ux-pro-max/) · [Snyk review of design skills](https://snyk.io/articles/top-claude-skills-ui-ux-engineers/) · [Composio top design skills](https://composio.dev/blog/top-design-skills) · [FanRuan HR dashboard guide](https://fanruan.com/en/blog/human-resources-dashboard-design-best-practices).
Not verified: pictures on Dribbble and Behance (blocked), so those two were judged by description only.

## 4. The decisions I made

- **Design skill.** Impeccable (Apache-2.0, very active, strongest for a mature product dashboard per two of three comparison pages). Its installer adds hooks that run outside normal approval, downloads a program and turns on telemetry, so I read the repository first and installed **only the written instructions** (51 markdown files, licence and notice), with no scripts, no hooks, no helper agents and no `allowed-tools` line. Unslop and Vercel's web-design-guidelines stay (Unslop is your mandatory choice; Vercel is the rule checker). Skipped: Anthropic frontend-design (pushes "distinctive" looks, rejects card-based app UIs), UI/UX Pro Max (reported text-heavy and contradictory), Taste Skill (most opinionated, most expensive).
- **Page order.** One summary sentence; "Are we ready?" with one big figure and a trust bar; "Do these next" (first three numbered, the rest listed beneath, never hidden); then the gaps, the calendar, the centres, progress and recent activity; the six counters become one quiet line at the foot.
- **Removed.** Business unit, Role location and Job family filters (the back end still accepts them); the closed dropdown; the six identical counters; the four rings; the duplicate Quick Actions card (the one **Create** menu keeps the six shortcuts); the fake calendar bar.
- **Kept.** Center, Department and Job role filters; the Whole organisation / My direct reports switch for managers; every link, each still opening a screen that exists in the menu.
- **The summary sentence is built from the numbers by a tested function, not by AI**, so it is always true. Example from dev organisation 6: "25% of 12 role requirements are met. 46% of the ratings behind this were given by an assessor or a test. 4 things need you."

## 5. What was built

**Back end (`hp_erp`, no migration, one new read-only route):** `GET /api/competency/command-center/calendar?from=&to=` (same gate as the dashboard, same filters and team view; at most 120 days). Six kinds of dated thing: assessment due, credential expires, plan due, learning assignment due, assessment cycle starts, assessment cycle ends. Counts and institute-defined cycle names only: never a person's name, never the free-text title of an assessment or plan. Each source fails alone and works on MariaDB 10.1. Also `top_gaps_total` (how many gaps there are in all, behind the "5 biggest of 38"). Files: `app/Services/Competency/CommandCenterCalendar.php` (new), `CommandCenterService.php` (the scope step is now a method both the dashboard and the calendar call), `CommandCenterController.php`, `routes/api.php`, `tests/Feature/CommandCenterCalendarTest.php` (new), two existing tests updated, the frozen route list gained one line.

**Front end (`g2gv0`):** the kit `components/shared/dashboard/` (Panel, HeroMetric, TrustBar, ActionList, RankedBars, ProgressList, MiniCalendar, ActivityList, GlanceStrip, DashboardFilters, SegmentedControl, DashboardPage, the date rules); the rules in `lib/competency/dashboard-figures.ts`; the screen `cm-command-center-view.tsx` rewritten from the kit; `cm-dashboard-targets.ts` (what opens what); the calendar request and hook; three old card files deleted (`cm-capability-health.tsx`, `cm-dashboard-cards.tsx`, `cm-dashboard-gaps.tsx`). The guide for the other modules is `g2gv0/docs/frontend/dashboard-kit.md`, with the rollout order.

## 6. How it was checked (dev database, tenant 6, administrator user 28)

- Back end: the dashboard test set (65 tests, 875 checks) passes; every test that reads the route list or the dashboard code (44 files, 498 tests) was run: 492 pass and 6 fail, all six in other modules (CRM price book, GTM prospecting removal, accounts query count, Product Master sales-kit sweep, retired signal-review address) and not caused by this work (it touches none of those files; its only route change is the two calendar lines). The complete suite cannot run in one process: it stops at PHP's 300-second limit. The six new queries each parse on the live MariaDB 10.1 (read-only); the helper broke four filters one at a time and each broke 4 to 6 tests.
- Front end: 120 tests across the seven dashboard files pass; the type-check shows the same 13 old errors and nothing new; the linter is clean.
- Real browser at 1280, 768 and 390 wide: the page opens, one summary sentence, no Business unit, all seven cards at once, the calendar feed answers 200 and draws a 35-day month grid, paging months asks the server again, the Create menu lists six shortcuts, keyboard focus moves through real controls, no sideways scroll, no failed API call, no console error, and the accessibility scan finds nothing serious on the Dashboard's own content.
- **The real browser caught two bugs the tests could not see:** (1) the calendar's previous / next arrows jumped to the corners of the whole page, under the app header, because overriding the shared calendar's layout class dropped the one `relative` that anchors them (fixed, with a test proven to fail without the fix); (2) the shared calendar fades days outside the month to half strength, which failed the text contrast rule (fixed).
- A design review of the screenshots led to six improvements: cards sized to their content instead of stretched into empty boxes, the readiness facts as a short list, long activity messages clamped to two lines, the repeated "Capability Intelligence" label removed, long names wrapping instead of being cut off on a phone, and the calendar spanning two rows beside the gaps and centres.

## 7. Found on the way, not fixed (they belong to the app shell and appear on every screen)

- The mobile sidebar is hidden from screen readers but still holds focusable links (axe, serious).
- The header's user-menu button has no accessible name at phone width (axe, critical).
- `docs/frontend/design-system-strategy.md` recommends `hsl(var(--token))`, which is invalid because the tokens already hold full `hsl()` values.

## 8. Deploy, rollback and what is not done

- **Deploy order:** back end first (a new route; run `composer dump-autoload` only if your usual deploy does), then the front end. The new front end works against the old back end: with no calendar route the calendar card says "The calendar is not available on this server yet" and the rest of the page works. Employees are unchanged: they are still sent to My Capability and the server still refuses them.
- **Rollback:** revert the two pull requests; no data was changed.
- **Not done:** the other modules' dashboards and the Home dashboard (separate tasks; the kit and the rollout order are ready); a manager-profile browser check (covered by tests; the dev manager accounts hold the Employee profile, which the gate refuses); dark mode was not browser-checked; the live database was not asked for real calendar data beyond parsing (tenant 6 there has one plan due).
- **Test login:** one 3-hour test login for user 28 was created on the dev database for the browser pass and deleted afterwards (see the token ledger in `07-TEST-LOG.md`). Screenshots stayed in a scratch folder and were deleted; none were saved to the project or pushed.
