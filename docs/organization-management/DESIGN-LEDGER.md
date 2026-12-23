# Design ledger: Employee Details drawer, Job role screens, Organisation Profile

Written 23 Dec 2026, before any screen is touched. The owner approved the Unslop direction in advance ("polish mode, write the audit and the direction and carry on"). Skills used, all installed and checked on 23 Dec (`_evidence/design-skills-install.md`):

- **unslop** (Damir Sokolovsky, @heydamir, CC BY 4.0; pinned 620163ee). Polish mode: keep the palette, the type and the layout the product already has; fix only what the audit finds; bigger ideas go in the report.
- **web-design-guidelines** (Vercel, pinned 5a37a632). One rule is skipped on purpose: its "Title Case for headings and buttons" conflicts with Unslop and with the product's sentence-case labels. Sentence case wins.
- **impeccable** (pinned 4fcd5b77). Critique and audit only. Its setup step runs a script that is not installed and is not needed.

## Direction (the five lines)

- **Product.** HR teams in Indian organisations keep each person's record, schedule, documents, role, skills and history in one place.
- **Character.** Calm, exact, plainly spoken. A register, not a dashboard.
- **World.** The personnel file and the duty roster: ruled rows, dated entries, folder tabs. The surfaces stay the product's cool neutral slate; the world shows in how rows are ruled and dated, not in tinted backgrounds.
- **Moments.** (1) History as a dated register: a date gutter at the left, one line per change, old value then new value. (2) The Attendance month: the shift card and the day marks that the HR attendance desk already uses.
- **Signature.** A figure gutter: dates, levels, counts and times sit in one tabular-number column at the left of a row, in the muted text role. Used in History, Skills, Attendance and the responsibilities list, and nowhere else.

## Tokens and limits (from `g2gv0/docs/frontend/design-tokens.md`)

- Colours only through `hsl(var(--token))` or the Tailwind names that map to them. One accent: `--primary` (221 83% 53%). Status colours (`success`, `warning`, `destructive`) carry meaning only.
- Never edit `components/ui/*`. Use `components/shared/scaffolds` (`RecordDrawer`, `PageTabs`, `FormField`, `FormLayout`), `SearchableSelect`, `Select`, `DatePicker`, `StatusBadge`, `EmptyState`, `ErrorState`, `useConfirm`, `use-return-focus`.
- Spacing on the 4 px grid. Row height and gap are the same inside one list. Padding follows density: panels 16, cards 20 to 24, drawer edges 24.
- Type: the project's font; sizes from the scale; weights 400 and 500, 600 at most for a rare emphasis. No 700 headings. Numbers use `tabular-nums`.
- Sentence case everywhere ("First name", "Date of birth"). No uppercase tracked labels. No gradients, glows, icon tiles or `transition-all`. One easing and a few durations.
- Dates are written "23 Dec 2026" (day, month name, year), never "Dec 23, 2026". Times are 24-hour "09:00".
- No exclamation marks. Labels and buttons end without a period.
- One line of purpose under each tab title, twelve words at most. No paragraphs of explanation. If a screen needs a paragraph to be understood, the screen is wrong.
- No raw ids and no technical words on screen ("sub_institute", "KASBA atoms", "engine state", "payload"). A person sees names.
- Every control works or is removed. Every list has a real empty, loading and error state in one plain sentence.
- Spelling: the product's existing entity names stay as they are (the "Centers" page, "Organization" in the menu rows, which come from the database). Text I write for the drawer avoids the clash by using the word that exists elsewhere on the same screen. The choice between Organisation and Organization is an owner question (see `00-PROGRESS.md`).

## Audit of the drawer (from E1 and the 12 screenshots; nothing here is a browser measurement)

| # | Sign | Where | Pass | Fix |
|---|---|---|---|---|
| 1 | 11 tabs run off the right edge, no scroll bar, no tablist role | shell `TOP_TABS`, strip `:848-866` | Layout | At most seven tabs on `PageTabs` (ARIA tablist, arrow keys) |
| 2 | Two different "active" looks (strip `bg-primary/10`, left rail `bg-primary text-primary-foreground`) | shell and Personal Information | Details | One active state: a 2 px primary underline for tabs, a muted surface step for rail rows |
| 3 | Fixed 896 px drawer; `md:` and `xl:` breakpoints follow the screen, not the drawer | shell, Capability Progress, Skills, Tasks | Layout | Full-size drawer; container-based layouts |
| 4 | Body is `overflow-hidden`; three tabs have no scroll box and clip (Attendance, Capability Progress, Certificates) | shell `:882` | Layout | Each section scrolls itself inside one scroll region; header and tab bar stay |
| 5 | Nested scroll bars inside the Skills tab; a sticky "Save assessment" bar covers content | Jobrole Skill | Layout | One scroll region. Save sits at the end of the section, not over it |
| 6 | Gradient banner "Level 3: Apply" | Level of Responsibility | Colour | Plain row: level number, name, one-line essence |
| 7 | Uppercase tags "MANDATORY", ten-pixel capitals for the KASBA type | Competency | Type | "Mandatory" in sentence case, 12 px minimum |
| 8 | 700-weight name in the header (`font-bold text-xl`) | shell header | Type | 600 at most |
| 9 | Title Case labels ("First Name", "Street Address", "Email Address", "Select Job Role") | Personal Information | Copy | Sentence case |
| 10 | US date order "Dec 23, 2026" | Transfer History | Copy | "23 Dec 2026" |
| 11 | Paragraph under "Critical Work Functions"; "Summary for your manager" card; "Assign managers and reporting methods here." | Tasks, Competency, Reporting | Copy | Removed; one short line of purpose per tab |
| 12 | Icons chosen by keyword ("frontend", "api", "code" give software icons for every organisation) | Tasks | Icons | Neutral icon, or none |
| 13 | A Yes/No "Are you proficient in this skill?" that saves nothing; a green tick that reads that dead state | Skills | Details | Removed. A real 1 to 5 level is saved instead |
| 14 | Four empty boxes "No specific knowledge items listed" etc. | Skills | Layout | Removed (obsolete KABA) |
| 15 | "Direct Deposit" (US term); four of six fields dropped by the server | Personal Information | Copy and details | The sub-section is removed |
| 16 | "Loading live API data...", "Loading tab content..." | shell | Copy | "Loading" with a skeleton, no technical words |
| 17 | Native date input for the transfer date; birthdate picker can pick the future | Transfer dialog, Personal | Details | The product `DatePicker` with sensible limits |
| 18 | Colour chips (green, amber, red) with no legend | Competency | Details | A one-line legend that uses the chips themselves |
| 19 | Success notice far from the Save button, never cleared | shell | Details | The notice sits with the form and clears on the next edit |
| 20 | Header shows one shift, the schedule sub-section shows other hours | shell and Personal Information | Copy | One source for both: the server's schedule summary |
| 21 | Gender radio offers Male and Female only; a person with none recorded is shown as Male and saved as Male | Personal Information | Details | Male, Female, Other, and "Not set" kept as not set |
| 22 | The Level picker is never re-synced with the saved level | Level of Responsibility | Details | Initial value from the server's level number |

## Rules the three tracks follow

1. Read this file and `CONTRACT.md` before writing a screen.
2. Build with the scaffolds named above. A new component goes under `components/domain/organization/` or `components/domain/competency/` next to its neighbours.
3. Each screen: one purpose line, one primary action, no more than one secondary action, real states. Count the cards; remove a card that only repeats its neighbour.
4. Check your own work with the Unslop checklist at the end of its `SKILL.md` and the Vercel guidelines. List what you fixed and what you left, with the reason, in your report.
5. Do not take screenshots yourself. The integrator renders each rebuilt screen once in Chrome at 1280 and 390 px after the tracks report (the scratch scripts are in `00-PROGRESS.md`) and keeps the PNGs under `_evidence/screens/`.

## After the build (to be filled by the build)

| Screen | Audit rows fixed | Rows left, with reason | Screenshot |
|---|---|---|---|
| | | | |
