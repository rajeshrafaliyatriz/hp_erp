# Unslop ledger: Releases and Version docs

Date: 23 Dec 2026. Scope: the new Platform Services > Releases screen (`/platform-services/releases`): version rail, current-version strip, Release notes and Version docs tabs, search dialog, and the platform owners' editor. Credit: Unslop by heydamir, CC BY 4.0 (upstream `skills/unslop/SKILL.md` pushed 18 Dec, read 23 Dec; the installed copy of 4 Dec differs in CJK reference, ask-before-paid-image-generation, never-invent-proof and story-video fixes only). Impeccable v4.13.1 playbooks read for this ledger: `mode-read.md` (the reader surface), `mode-operate.md` (the editor), `shape.md`. The Web Interface Guidelines review is recorded at the end.

Status: complete on 23 Dec 2026. The direction was written BEFORE any component; the audit, the passes and the checklist were filled in after the build, and the review fixes below are a second front end commit.

## Research behind the choices (web, 23 Dec 2026)

- Impeccable is the most recommended general frontend design skill for Claude Code and the official frontend-design skill was renamed into it; Unslop is the owner's approved skill and fixes the exact tells a changelog tends to collect (glow, pills, emoji, uppercase labels). Considered and not chosen: UI/UX Pro Max (assumes no existing design system), Taste Skill (experimental), motion-design (this screen needs no motion).
- Changelog structure that works (Linear, Vercel, Raycast, Notion, Keep a Changelog 1.1.0): a reverse-chronological dated feed; entries grouped by a small fixed set of types (Added, Changed, Fixed, Security, Deprecated, Removed); product-area labels beside each line; links to documentation. K12's own written release-notes requirement adds "anything that needs action from an administrator" and "the version currently running".
- Not taken: an in-app unread dot (needs a dot on the nine-grid tile, i.e. more edits in shared launcher files; deliberately left out).

## Direction (written before components)

- **Product**: the place inside G2G where anyone sees what changed in each version of the product and which of their modules it touches, and where platform owners write and publish those notes and the docs of each version.
- **Character**: dated, exact, calm. (Not clean, modern, premium.)
- **World**: the engineer's release log pinned beside the machine: ruled lines, the version number in the margin, one change per line.
- **Moments**: (1) the current-version strip: the version in tabular figures, its date, and one plain tally line ("6 new features, 9 improvements, 4 fixes"); (2) the margin of every entry: the module name in a left column, the change type as a plain word.
- **Signature**: the version number set quietly in the margin of every release block. Nothing else in the product looks like it. Status is always written as text ("Current", "Upcoming", "Draft", "Withdrawn"), never colour alone.
- **Tokens**: the repo's own (`app/globals.css`: Geist, `--primary hsl(221 83% 53%)` as the only accent, `--radius 0.5rem`, `surface` / `muted` / `border`). Use `ServiceShell` with `quietHeader`. Do not use `.g2g-premium`, gradients, glows, emoji, uppercase tracked labels, pulsing, `transition-all`, `hover:scale`, coloured category pills. Two weights (400, 500; 600 for the version number only). Figures in `tabular-nums`. Spacing on the 4 px grid.
- **Reader mode** (Impeccable Read): a changelog reads as a changelog. The first screen answers "what changed" and shows where the reader stands and the way forward. The docs column is 60 to 75 characters at about 16 px.
- **Editor mode** (Impeccable Operate): scanability and consistency over expression; one primary button; destructive actions are quiet text buttons behind a one-sentence confirmation.

## Layout and copy rules

- Desktop: rail 240 px plus content; the docs tab adds a 200 px "On this page" column from 1280 px. Below 1024 px the rail becomes a native select; below 640 px the docs list becomes a select too. Content capped near 1100 px; the page is as long as its content.
- One bright element only: the current-version strip. Everything else is quiet.
- Copy: "New release", "Release notes", "Version docs", "Action for administrators", "Updated 24 Dec", "No releases have been published yet", "Releases are not available right now". Kinds: New feature, Improvement, Fix, Security, Deprecated, Removed. No exclamation marks, no "New" badge, sentence case, no trailing period on short strings.

## Audit of the surfaces this screen sits on, and nearest patterns not to copy

- **K12's `/docs/releases` page and `DocSidebar` / `VersionSelector` (read in source, 23 Dec)**: a hero pill with a Sparkles icon, uppercase tracked labels ("DOCUMENTATION RELEASES", "Navigation"), indigo fills with indigo shadows, `font-extrabold`, a blurred glass header, three claim cards ("196+ Core Documents", "Current Stable (v1)", "Instant Full-Text Search") that are hardcoded text, an amber "Latest" chip, folder and file icons on every nav row. Every one of these is a sign in Unslop's list. None is copied: the rail is plain rows, "Current" is a word, there are no claim cards.
- **What it sits on**: `ServiceShell` with `quietHeader` (kept as is), `PageTabs` / `useUrlTab` (reused, not edited), the repo tokens. The product's `Input` and `NativeSelect` lift half a pixel and animate every property on focus: this screen turns that off for its own fields (`QUIET_FIELD`) instead of editing the shared component.
- **The Onboarding screen next door**: on 23 Dec the owner asked it to follow K12's violet look and later the same day asked for the g2g blue again ("Onboarding: the g2g project's own blue instead of the K12 violet", milan1 `50b9df71`). This screen therefore uses the repo's own `--primary` and nothing violet, and does not repeat the lifted bans (gradients, uppercase micro-labels, the 400/500 rule).

## Passes (spacing, color, icons, copy, type, layout, details, visuals, motion)

The track that built the screen wrote what each pass changed in `_evidence/f/passes.md` (kept in this folder); the short version:

1. **Spacing**: every gap, padding and height is a step of the 4 px grid; equal things equal (one height pair for every control: 40 px on a phone, 32 px from `sm`); a change in the editor is a ruled row, not a card.
2. **Colour**: one neutral ramp, three text roles, one accent used for the current version's number, the chosen row, links and the single primary button; status is always a word. Contrast was MEASURED from the tokens (`_evidence/f/f_contrast-output.txt`): muted text 5.14:1 light and 8.73:1 dark, primary button 5.20 and 4.65, links 4.96 and 6.21, and the version number in the dark theme was lifted from 4.13 to 6.2:1. After the Web Interface Guidelines review the editor's fields and buttons got a solid focus ring, 4.96:1 on the light page and 4.30:1 on the dark one (5.20:1 and 4.13:1 on a card); the product's own field focus was 2.11:1 and 1.87:1, fainter than the border a field rests with (2.42:1 and 2.95:1) (`_evidence/f/round2/f2_contrast-output.txt`).
3. **Icons**: lucide only, 16 px, stroke 1.5, hidden from a screen reader where a word is beside them; the row tools carry an `aria-label` and a tooltip.
4. **Copy**: plain words, sentence case, no exclamation mark, no "New" badge, no trailing period on short strings; a test fails on any banned word in any part of the screen.
5. **Type**: Geist, two weights (600 only on the version number), tabular figures for versions, dates and counts, no uppercase labels, a docs measure of 68 characters at 16 px.
6. **Layout**: rail 240 px + content up to 68 rem; a select instead of the rail below 1024 px; the docs panel chooses its columns from its own width (container queries) because the app sidebar and the rail both take room; the editor replaces the content full width. After the first pictures the owner-editor was too long (about 16,000 px for 30 changes): a change became one row with "Details" behind a disclosure and a doc one row with "Edit", **about 2,500 px for 30 changes and 3 docs at 1440 wide** (2,496 px in the first harness, 2,556 px in the second; the review fixes did not change it). After the review the rows of the editor follow the width of their own list (container queries), because the app's 260 px sidebar had left the title 26 px wide in a window 800 px wide: at 1024 px the same 30 changes and 3 docs measure 3,830 px (2,630 before) and at 800 px 5,302 px (2,966 before), since below 49 rem of list width a change takes two or three lines; a denser middle is a decision for the owner (`_evidence/f/round2/heights.txt`).
7. **Details**: nested radii, hairline borders, one 2 px focus ring on every control, `aria-current` on the chosen version and doc, `aria-live="polite"` on counts and search status, the search dialog traps and returns focus, the shortcut shown as a quiet keycap.
8. **Visuals**: none, on purpose (an app screen needs none); the current-version strip is the one bright element.
9. **Motion**: none beyond a colour change on hover; no `transition-all`, `animate-*` or `hover:scale`. This is true of the screen's own code only: the product's shared dialog and alert dialog (used here for the confirmations and the search box) fade, zoom and slide and do not honour reduced motion (`components/ui/dialog.tsx`, `components/ui/alert-dialog.tsx`); they are shared and were not changed.

Pictures: real headless Chrome rendering the real components with the product's compiled stylesheet at 1440, 1100, 768 and 390 px in both themes (17 images, kept outside the repository in `D:\dev\releases-evidence\shots\` because the live server's git mishandles committed images). They are NOT the running app (no JavaScript, no real sidebar or scroll container); nothing here claims the screen was seen running.

## Checklist and Web Interface Guidelines review

Tags: V = verified by running it, R = read in source, U = not verified.

**What was run, and what was not**

- Impeccable: the `shape`, `mode-read` (the reader surface) and `mode-operate` (the owners' editor) playbooks were read and applied [R]. Its `critique`, `audit` and `polish` commands were not run as such; the nine passes above and the review below took their place.
- Unslop: the direction was written before any component, the nine passes were applied, and the screen's tests fail on a banned word, a banned class (`transition-all`, `animate-*`, `hover:scale`, gradients, uppercase labels) or an exclamation mark [V, in the 251 screen tests].
- Contrast measured from the tokens in both themes, and again after the focus-ring change [V, `_evidence/f/f_contrast-output.txt`, `_evidence/f/round2/f2_contrast-output.txt`].
- Pictures at 1440, 1100, 768 and 390 px in both themes, and again at 800, 1024 and 1440 px after the review fixes: real headless Chrome rendering the real components with the product's compiled stylesheet, NOT the running app [V]. They are kept outside the repository in `D:\dev\releases-evidence\shots\`.
- The back end's real JSON through the front end's own normalisers: 174 checks, 0 failed [V, `_evidence/lead/seam-real-json-through-normalisers-2026-12-23.txt`].
- NOT run: the screen in the real app, axe-core, a keyboard-only walk in a real browser, a screen reader, the real `beforeunload` prompt, and the sticky Save bar against `scroll-mb-40` inside the real page shell [U]. The keyboard behaviour is tested against a fake DOM that is given a browser's focus rules (a disabled or removed button cannot keep the keyboard).

**Web Interface Guidelines review, 23 Dec 2026 (static)**

A fresh read-only agent applied the bundled guidelines (upstream commit 434b7f91) to the 15 files of the screen, without a browser: **1 high, 15 medium and 34 low** findings in the screen, and 1 high, 1 medium and 2 low in the shared shell files it inherits. The report is in `_evidence/lead/wig-review-2026-12-23.md`.

- **Fixed in the screen** (the high one and 13 of the 15 mediums; the front end commit `1f6c81d6`; each behaviour has a test that failed on the old code, and 13 of 13 mutations of the fixes are caught): the editor gives its unsaved text to the product's `useUnsavedGuard`, so a refresh or a closed tab asks first (high); search shows hits only for what is in the box, with a ring on the chosen hit and the arrow keys scrolling it into view; the Doc select can be stepped with the arrow keys; a failed list of versions says so on a phone too; the keyboard is never left on a button that has gone (Move, a status change, the editor opening and closing); plain answers are said in a live region that was on the page before; the editor's fields and buttons have a full-strength focus ring and keep room under the sticky Save bar; removing a doc that has text asks first; the rows follow the width of their own list; a doc's headings nest under its title.
- **Mediums not changed, because the file is shared**: the dialogs' reduced motion (`components/ui`), and a skip link (there is none anywhere in the app).
- **The 34 low findings are not changed.** The ones worth doing later: Ctrl+K and `/` read `event.key`, which fails on a non-Latin keyboard layout (add `event.code`); dates are formatted by hand instead of `Intl`; long titles lack `break-words`; versions and pull request numbers lack `translate="no"`; "Saving" and "Searching" use no ellipsis character; the editor's inputs lack `required`, `name` and `autoComplete="off"`; the version number's weight 600 counts as a third weight; lists lack `role="list"`; the chosen version in the rail is a faint tint (1.15:1) with a ring.
- **Seen in shared files, not changed, the owner's decision**: `role="application"` on the shell's root, which makes JAWS leave browse mode, and `h-screen` instead of `h-dvh`, so the iOS toolbar can cover the sticky bar (`components/shell/gtg-page-shell.tsx` lines 188 and 200, confirmed in source); the shared dialogs' missing `motion-reduce` (confirmed in `alert-dialog.tsx`); the tab panel of `page-tabs` is an invisible tab stop; no `theme-color` meta.
- **New deviations from the contract**: a doc's `#` to `####` are drawn as h4 to h6, not h2 to h5, because on the page the doc's title is an h3 (CONTRACT.md was updated); the renderer's default is unchanged. A change row is no longer one line below 49 rem of list width.
- **Known and unchanged**: the unsaved guard cannot see a click on a link inside the app (the hook's own limit), so Close asks and a sidebar link does not; on a phone the module select still clips a long name ("General, no modu").
