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

## 9. Second pass, the same day: six key figures across the top, and charts

*Owner, a few hours after the first redesign: "still I do not like this dashboard. Put the KPI cards at the top and add the graphs, the analytics and so on." Decided and built on my own, as before. Both repositories, same branches (`Milan-2`, `milan1`), no database change, no new library.*

### What I decided
- **The first pass was too quiet.** It had no chart at all (my own rule 8 in the kit guide said "no chart library unless the data needs one"). The data does need one: a trend over time cannot be shown with bars made of text. Recharts was already installed and is already used by the Home and Leave dashboards, so it is the only drawing tool used.
- **Order, top to bottom:** one summary sentence, the three filters, **six key figures**, then the charts (role requirements as a ring beside ratings over time; each Center beside the biggest gaps), then what to do and what is due (the numbered list and progress on the left, the calendar and what is coming due on the right), then rating levels beside recent activity, then the quiet counts line.
- **The six key figures:** Requirements met · People fully ready · Checked by someone else (with a slim bar: solid is checked, striped is self-rated) · Open gaps · Needs attention · Ratings this month. Each is one number with what it counts beside it ("3 of 12 role requirements"). Only the last has a change in words ("3 more than last month") because it is the only one the server can compare with a past month honestly. Two are buttons: Open gaps opens the gap inbox, Needs attention scrolls to the to-do list.
- **No decoration:** colour carries meaning only; the same kind of thing has the same colour on every chart (assessment evidence is blue, credentials orange, plans teal, learning indigo); a second shade of one thing is striped, never just another colour.

### The charts (each one fails on its own)
| Card | Chart | Data |
|---|---|---|
| Role requirements | Ring: met / below the level needed / not rated yet (and "no level set" only if there is one), the figure in its hole, count and share for every part | the dashboard payload |
| Ratings over time | Stacked columns, six months: checked by someone else, self-rated | new analytics feed |
| By center | Horizontal bars with grid lines and a 0-50-100% scale; a bar is a button that filters the page | the dashboard payload |
| Where the gaps are | Horizontal bars (people below the level); a bar opens the gap inbox or the course | the dashboard payload |
| How people are rated | Columns, levels 1 to 5, always all five | new analytics feed |
| Coming due | Stacked columns, next six months: assessments, credentials, development plans, learning | new analytics feed (the calendar's own counts, summed) |

Every chart is hidden from assistive technology as a drawing and is repeated as a real table (screen readers) and as a legend with the numbers in it (everyone), so no figure is ever carried by colour or shape alone. When a chart has nothing to draw it says so in a sentence ("Nothing falls due in the next six months.") instead of drawing an empty frame.

### Back end: one new read-only route
`GET /api/competency/command-center/analytics` (same gate `subject:record_readers`, same filters, same "my direct reports" view). It answers `months_back`, `months_ahead` and four sections: `ratings_by_month` (checked / self), `assessments_by_month` (completed; built, not drawn yet), `levels` (1 to 5) and `due_by_month`. A section whose own source fails is `null` and the others still answer (HTTP 200). Months and counts only: never a person, never a title (a test pins the exact key set). MariaDB 10.1 safe (no CTE, window or JSON function; each query was run once, read-only, on the live database and parses).
- The "self-rated" rule is **one rule in one place** now (`CommandCenterService::selfRatingRule`): the dashboard's evidence split and the chart's self-rated bars both call it. With every engine switch off it is byte for byte the SQL that was there (a test compares it).
- The people the ratings are about are the **active** employees in the chosen Center / team / role (`scopedPeople`), so a leaver's old rating is not counted, exactly as the dashboard's own evidence figure.
- The role-through-the-person clause that the calendar's learning source had inline moved into one helper (`narrowToRoleHolders`) that both use; the calendar's 13 tests pass untouched.
- Files: `app/Services/Competency/CommandCenterAnalytics.php` (new), `CommandCenterService.php`, `CommandCenterCalendar.php` (one call), `CommandCenterController.php`, `routes/api.php` (one line), `tests/Feature/CommandCenterAnalyticsTest.php` (new, 18 tests), `tests/Fixtures/competency-route-gates.json` (one line).

### Colours: validated, and one real problem fixed
The four chart hues were run through the colour-blindness / contrast validator in both themes. **Light: all checks pass.** Orange and teal are below 3:1 against a light card, which is why every chart also has a legend with numbers and a table. **Dark: the shared orange and teal tokens were too light for the validator's band** (a fail). I did not touch the shared tokens other dashboards use: two new tokens `--dash-orange` and `--dash-teal` equal the shared ones on a light page and are darker on a dark page (`app/globals.css`); all four checks pass in dark with them. Tritan separation in dark is in the 6-8 "floor" band, which is legal only with a second encoding, and every chart has one (legend numbers and table).

### How it was checked
- Back end: all 47 `CommandCenter*` tests pass (1657 assertions); the 11 files that read the route list, the evidence rule or the one-path scans pass (87 tests, 2226 assertions). Mutations (each made, seen to fail, restored): dropping the test-data exclusion fails 8 tests, dropping the active-employee narrowing fails 6, dropping the role narrowing fails 1, making the shared role helper a no-op fails the analytics role test **and** the calendar's role test (so the calendar really goes through it), breaking the self rule fails 7 analytics tests and 3 evidence tests. Run read-only on the live database for five filter cases (none, department, a role matching nobody, my direct reports, a Center): all four sections answered each time.
- Front end: 121 tests across the four dashboard files pass (kit and figures together 66, including the new cards, charts and key-figure rules; the screen 43; team scope 12); the type-check shows the same 13 old errors in the same files; the linter is clean.
- **Real browser (dev, tenant 6, administrator), light at 1280, 768 and 390 wide: 107 of 107 checks.** Six key figures across (six, three, two), no figure clipped, figures aligned across a row, key figures above charts above the to-do list, the analytics feed answered 200 with all four sections and holds no id, name or title, the ring and columns are drawn at real size inside their cards, hovering a month shows the month and the exact numbers, "Needs attention" scrolls to the list, the calendar still pages, the Create menu still lists six, no sideways scroll, no failed call, no console error, no serious accessibility problem on the page itself. **Dark at 1280 and 390: 75 of 75**, after proving the page really is dark (card colour measured).
- **The real browser found five things the tests could not, all fixed:** (1) the hidden screen-reader table made the whole page 67px wider than the screen (a table ignores a 1px width; the hidden class now sits on a wrapping box); (2) the ring had one tab-focusable layer inside a hidden wrapper (axe: serious); (3) a label that wrapped ("Checked by someone else") pushed its figure lower than the figures beside it; (4) on a phone the gap bars were stubs 70px long: the name now sits above a full-width bar; (5) my first "dark" run did not switch the app to dark at all (the screenshot was light): it was redone with the app's own switch and a check that proves it.

### Honest limits
- On the dev organisation the By center card shows "no Centers are set up" (there are none) and Coming due shows "Nothing falls due" (nothing is). Both are the real answer, and both states were seen in the browser; the drawn versions of those two charts were tested with fixtures only, not on live data.
- `assessments_by_month` is sent and tested but no chart draws it yet.
- The "levels" chart counts **every** rating on record, not each person's current level; the card says so.
- The manager's "my direct reports" view is covered by tests only (the dev manager accounts hold the Employee profile, which the gate refuses). The wider failing tests in other modules (Signals, price book and so on) are unchanged and not touched by this work.
- The role filter on the rating charts reads the role the person holds by `jobtitle_id`, else the first number in `allocated_standards`. The dashboard's own people list takes the first candidate that is an undeleted role. They differ only for someone whose `jobtitle_id` points at a deleted role. Not measured on live.

### Deploy and rollback
Back end first (a new route; `composer dump-autoload` only if your usual deploy does), then the front end. The new front end works on the old back end: with no analytics route the six cards show "Not available on this server yet" on the last card only and each chart says "The charts are not available on this server yet"; everything else works. Rollback: revert the two pull requests; no data was changed. Test login 6474 (user 28, dev) was deleted (0 left, SELECT), both servers stopped, screenshots and the session file deleted.
