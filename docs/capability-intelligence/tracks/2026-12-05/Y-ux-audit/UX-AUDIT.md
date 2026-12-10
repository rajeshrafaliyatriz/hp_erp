# UX2 to UX6: a read-only design audit of five screens, for the owner to approve before anything is edited

Written Mon 7 Dec 2026 by Track Y. Nothing was edited, no screenshot was taken, no server was called. UX1 (the Dashboard) was audited on 4 Dec in `06-DESIGN-SKILLS.md` and is not repeated.
Method: the Unslop signs list (`signs.md`) and the Vercel rules (`command.md`) were applied to the code and to the existing screenshots under `_evidence`. Paths are in `g2gv0/components/domain/competency/` unless stated.
Every line says which KIND of check backed it: **[shot]** saw it in an existing screenshot, **[code]** read at that file and line, **[calc]** computed from the token values in `app/globals.css` and Tailwind 4.3.1 `theme.css` (WCAG formula; the helper reproduces the numbers `globals.css` already prints: white on success 2.30, on warning 2.14, dark 1.86 and 1.90), **[grep]** a grep over `_evidence` and `g2gv0/lib`. Parts with no screenshot say "code only".
The Vercel rule "Title Case for headings" is skipped on purpose (06-DESIGN-SKILLS section 4: sentence case wins). All five screens mostly use the product's tokens and lucide, with no emoji, no gradients, no glow and no looping motion; the hard-coded `emerald`, `amber`, `orange` and `indigo` classes are listed per screen.

## Shared findings (they appear on every screen below)

- **S1 The shared status badge fails contrast in the light theme.** `components/ui/status-badge.tsx:12-19` (read-only file, used by 133 files, 23 in the competency folder): success text on its tint 2.11:1, warning and pending 1.98:1, destructive 3.85:1, primary 4.52:1 [calc]; no `whitespace-nowrap`, so "Not submitted" breaks onto two lines in every list row [shot FO2-28-library.png]. The file may not be edited under the design-system rule, so the choice is the owner's (decision 1). `_evidence/2026-12-05/badge_color_check.cjs` pins `text-success` + `bg-success/10` on "Met" and `text-warning` + `bg-warning/10` on "Below target" [grep], so any colour change needs that script updated.
- **S2 Primary text in the dark theme is 4.13:1 on a card and 4.30:1 on the page** [calc] (light: 5.20 and 4.96). It is used for every link, active tab and name in blue.
- **S3 The cards' only edge is `border-primary/10`, which is 1.15:1 against white** [calc]; the product's own `--border` is 1.76:1 and was raised on purpose (see the long comment in `globals.css`). Recipe used below: `border-border`, not a tinted hairline.
- **S4 One recipe repeats on all five screens** [code]: `bg-card/90 backdrop-blur-2xl border-primary/10 rounded-2xl shadow-sm`, `uppercase tracking-wider` micro labels at 9 to 11 px, `font-bold` on h1, buttons and numbers, `rounded-xl h-10` buttons, icon-in-a-tinted-square on every stat card. Counts per file are in each section.
- **S5 `TableHead` is uppercase by default** (`components/ui/table.tsx:79`) but the text inside a sort `<button>` is not, so headers read "EMPLOYEE" next to "Certification Name" [shot PL4c-f2-register-detail.png]; the cause is inferred from `cm-competency-library.tsx:326`, which adds `uppercase` to the button itself.
- **S6 Spacing is the strongest pass.** Steps of 10 px or 14 px (`py-2.5`, `gap-3.5`) appear on only a handful of lines (library 5, taxonomy 1, framework studio 4, self-rating panel 1, development workspace 6; none in the profile, certification and plan-block files) [code]; the off-grid sizes that matter are `min-h-[90px]` (`competency-form.tsx:481`, `cm-framework-mapping.tsx:1369, 1472`, `cm-development-career.tsx:655`) and `h-[112px]` (`cm-development-career.tsx:1171`).
- **S7 Two screenshots are older than the code** and are not reported: "viewof" in QF9-63-own-card.png is fixed (`cm-self-rating-panel.tsx:242`), and the Actions menu in QF9-28 was removed by QF10 (`cm-employee-profiles.tsx:351`).

## UX2 Competency Library (list, drawer, form, level descriptions, taxonomy)

**1. What it is for.** HR and competency owners create, file, approve and archive the competencies that roles are measured against (who may open it follows the menu rights; not checked here).
**2. Audit** (files: L = `cm-competency-library.tsx`, F = `competency-form.tsx`, D = `competency-level-descriptions.tsx`, T = `competency-taxonomy-manager.tsx`)
- Glass cards on the filter bar and the table: `bg-card/50 backdrop-blur-xl border-primary/10 rounded-2xl` L:987 and `bg-card/90 backdrop-blur-2xl` L:1078; drawer `shadow-2xl border-primary/10` L:1213; tinted dividers `border-primary/5` L:1097, 1159, 1217, 1476 [code, shot FO2-28-library.png].
- Uppercase tracked headers L:326, L:1085 (seen as COMPETENCY, FRAMEWORK, LAST UPDATED) and drawer section headings L:1308, 1366, 1418, 1717, 1732, 1762, 1781; tile labels `text-[11px] uppercase tracking-wider` L:1354 [shot FO7-28-drawer, code].
- Weight 700 in 14 places (h1 L:882, buttons L:911, current page number L:1182) and `font-semibold` on every outline button (20 places) [code].
- Coloured shadow and heavy plus on the primary button: `shadow-md shadow-primary/20`, `stroke-[3]` L:911-912 [code].
- Accent on everything: all ten competency names are semibold blue links L:1124, "Needs a category (22)" is a solid blue button beside the solid blue "Create Competency", the active tab is a solid blue pill L:1292 [shot FO2-28-after-filing.png].
- "Needs a category" is `text-warning` at 12 px, 2.14:1, and breaks onto two lines in the Category cell L:1670 [calc, shot FO2-28-library.png].
- Hard-coded `emerald-500/600` on the success banner L:960 and D:229 while the next banner uses the `success` token L:978; both fail contrast (section 6) [code, calc].
- The drawer header holds the title, a status pill, five action buttons and a close button in one row; at 900 px the title wraps to three lines and the pill to two [shot FO7-28-drawer-typed.png, code L:1217-1279].
- "Archive" is offered twice, header L:1259-1275 and footer L:1477-1493, both opening the same dialog [shot FO7-28-drawer-saved.png].
- Six identical summary tiles with an uppercase label L:1316-1359; no `tabular-nums` on the counts [code].
- Tab bar: solid active pill, `transition-all duration-200 active:scale-95`, `capitalize`, no `role="tab"` or `aria-selected` L:1285-1298 [code].
- Table row is clickable but has no keyboard handler or link L:1121; a `<div onClick>` wraps the queue select L:1129 [code].
- Level rows: the organisation's wording appears twice (as the placeholder D:127 and again as "Organisation wording: ..." D:143) [shot FO7-28-drawer-typed.png, Level 1, 4, 5]; five lines at 11 px D:105, 133, 143, 149, 248 [code].
- Form: nine `<label>` elements without `htmlFor` F:374, 379, 399, 432, 445, 454, 477, 509; the description `<textarea>` has no accessible name and says "Enter description..." F:478-482 [code, shot FO2-28-create-form.png].
- Title Case on labels and buttons ("Create Competency", "Competency Name", "Save Changes", "Submit for Approval", "Saved Views", "Clear All") [shot, code F:359-374, 659].
- Taxonomy sheet (good): every icon button has an `aria-label` T:210-377. Signs: `p-1` icon buttons are 22 px wide T:362, 375 (under 24 px); the add-group row is tinted `border-primary/30 bg-primary/5` T:157; removing an empty group or category acts at once T:268, 368 [code, shot FO2-28-manager.png].
- Code only (no screenshot): drawer Overview, Associations, Attachments and History tabs; the Create dialog's "Evidence and resources" block (seen only collapsed and clipped at the bottom of the form).
**3. Verdict.** Light slop. Polish mode.
**4. Direction** (five lines)
- **Product:** a register where HR defines the competencies, each a named bundle of knowledge, ability, skill, behaviour and attitude items, that roles are measured against.
- **Character:** exact, ledger-like, plainspoken.
- **World:** a standards register, index cards in a drawer, numbered entries.
- **Moments:** (1) the drawer's "What each level looks like" drawn as one five-step ladder, described levels filled and organisation-worded levels outlined; (2) the "Needs a category" queue as one quiet count that leads into the filing action.
- **Signature:** the five-tick level scale from UX1, used wherever a level appears (the ladder, the "Level 3" chips under Associations).
**5. Changes, ranked** (no change needs a new state)
1. Status and category text: `StatusBadge className="whitespace-nowrap"` at L:1147, L:1220; replace `text-warning` L:1670 with `text-muted-foreground whitespace-nowrap` plus a `size-1.5 rounded-full bg-warning` dot (5.14:1).
2. Plain surfaces: `bg-card border border-border rounded-xl shadow-sm` at L:987, 1078; `border-border` / `divide-border` for L:1097, 1159, 1217, 1476; sheet `border-border shadow-lg`.
3. Headings: delete `uppercase tracking-wider` (L:326, 1085, 1308, 1354, 1366, 1418, 1717, 1732, 1762, 1781; the table header also needs `normal-case tracking-normal` because of S5); headings `text-sm font-medium text-foreground`, tile labels `text-xs text-muted-foreground`; `font-bold` to `font-medium` or `font-semibold`.
4. Colour use: name column `text-foreground font-medium group-hover:text-primary` (L:1124, the row already has `group`); Create button without `shadow-md shadow-primary/20` and `stroke-[3]` (L:911-912).
5. Drawer header: one `DropdownMenu` (already imported) for Clone, Export, Submit for approval, Archive; Edit and Close stay; delete the header Archive (the footer keeps it); title `text-xl font-semibold`.
6. Banners: replace `border-emerald-500/30 bg-emerald-500/5 text-emerald-600` (L:960, D:229) and the `text-success` banners (L:978, T:134) with `border-success/30 bg-success/10 text-foreground` and a `Check` icon in `text-success` (16.4:1).
7. Level rows: show the organisation wording once (drop D:143 and keep the placeholder, or the reverse); `text-[11px]` to `text-xs` (five places); labels get `htmlFor` (F, nine places).
8. Sentence case on labels and buttons (last: it touches pinned text, see 7).
**6. Contrast** [calc, light unless said]: `text-warning` on white 2.14 (fix: muted-foreground 5.14); `text-emerald-600` on its 5% tint 3.50 and on white 3.67; `text-success` on `bg-success/5` 2.20; `text-destructive` on `bg-destructive/5` 4.18; fix for all banners: foreground on `bg-success/10` 16.42. Dark theme: warning 10.1, success 9.7 and emerald 5.2 pass; `text-destructive` is 4.24 on the card and 4.16 on its tint, and `text-primary` 4.13 (S2).
**7. Risk.** Case-sensitive scripts pin the Title Case text [grep]: `/Create Competency/` (`fo2_browser2.cjs:71`, `fo3_check.cjs:110`, `qf4_check.cjs:31, 79`), exact `'Create Competency'` (`qf26_check.cjs:44, 71`), `/Save Changes/` (`fo3_check.cjs:194, 212`; `competency-form.test.tsx:149, 160, 176`; `competency-form-category.test.tsx:79`; `competency-level-descriptions.test.tsx:191, 206`), `/Archive competency/` (`qf1_check.cjs:51`, `qf2a_check.cjs:48`). Change 8 breaks these; changes 1 to 7 change classes only. Removing the header Archive must keep the footer one that `qf2a_check.cjs:48` clicks.

## UX3 Competency Framework (Studio: eight tabs, role requirements, adopt dialog, weights, engine switches, reconciliation)

**1. What it is for.** HR and administrators decide what each role requires, which written framework backs it, how competency groups weigh into role fit and how ratings are read.
**2. Audit** (files: S = `cm-framework-mapping.tsx`, R = `role-requirements-panel.tsx`, G = `group-weights-panel.tsx`, E = `engine-settings-panel.tsx`, C = `cm-reconciliation-view.tsx`, A = `framework-adopt-dialog.tsx`)
- The status toast is white on `bg-success` (2.30:1) or `bg-destructive`, fixed top right, gone after 4 s, no `role="status"` or `aria-live` S:596, 300-306 [code, calc].
- Proficiency scale tab: level circles use `levelColor` S:126-135 (levels 2 and 3 share amber, 5 and 6 share blue; red for level 1 reads as "bad") with white 20 px digits S:1185: 2.14:1 on amber, 2.30:1 on green [code, calc]. Code only (no screenshot of this tab).
- Five summary cards that repeat on all eight tabs S:668-744: uppercase tracked labels S:672, 722, 729, 738; an icon square in three of them S:675, 725, 741; a blue left stripe on the first S:671; `text-2xl font-bold` numbers without `tabular-nums`; first-card name cut off ("Pre-Sales Educati...") [shot FO8-28-panel.png, FO7-28-role-requirements.png].
- Header buttons are offered to every viewer: "Clone framework", "Export", "Create Framework" show for employee 63 [shot FO8-63-weighting-tab.png]; S:612-649 has no role guard, while the adopt button next to it does (`adoptionOffered`, S:902) [code]. Whether the server refuses is TE2's question, not tested here.
- Eight tabs overflow: the eighth is cut to "Wor" at 1400 px; `overflow-x-auto` shows no scroll cue S:747-761 [shot FO8-28-panel.png]. The active tab is read once from `?tab=` S:180-184 and never written back, so Back and refresh lose it; tabs have no `role="tab"` [code].
- 22 `rounded-2xl` containers (20 in S: 573-577, 670, 721, 728, 737, 766, 813, 923, 935, 1072, 1081, 1099, 1118, 1139, 1162, 1173, 1205, 1493; G:83; E:89), `backdrop-blur-xl` S:766, `border-primary/10` everywhere [code]. 39 `font-bold` in S, `shadow-md shadow-primary/20` on Create Framework S:647 [code].
- Clickable `<div onClick>` for tree and bundle rows S:780, 856 [code].
- Hard-coded `amber-500/600` banners S:818-819, 964-965 and text S:1360 [code]; `text-primary/70` at 12 px on a tint is 2.79:1 S:1170 [calc].
- Approve and Reject buttons on review cards are `text-success on bg-success/10` (2.11:1) and `text-destructive on bg-destructive/10` (3.85:1) S:1258, 1261 [calc].
- Weighting tab: the left column (Mapping Summary donut, Quick Actions) has nothing to do with weights, and the 9 px "TOTAL ROLES" touches the ring stroke S:1097-1131, 1531 [shot FO8-28-panel.png]. It is pinned by `qf17_check.cjs:34` [grep].
- G and E are the best-built parts (previews with counts, confirm dialogs, read-only notes, `aria-label`s). Signs: glass card G:83, E:89; `font-bold` G:87, E:91; hard-coded emerald message G:218, E:186; "Turning this on changes nothing today." repeated three times [shot FO1d-28-panel.png].
- Role requirements R: raw checkbox with no label R:367; `<label>` without `htmlFor` R:263, 278; the saved notice is plain green text, 3.67:1, no `role="status"` R:331; "requirement(s)" R:232; four red trash icons in four rows [code, shot FO7-28-role-requirements.png]. "What this role needs" below it repeats an identical blue "Level 3 · Applied Expertise" pill on all 12 rows [shot].
- Reconciliation C: 19 identical "Open role requirements" buttons in a list [shot FO9-28-from-reconciliation.png]; warning pills 1.98:1 C:173, 239, 272; long "To clear a row..." paragraphs C:159, 196, 224, 256; the four counter tiles are equal [code].
- Adopt dialog A is close to no slop: labelled, `role="alert"`, two-step confirm [shot FO9-28-confirm-step.png]. Signs only: "Adding..." A:236, tinted confirm `border-primary/30 bg-primary/5` A:217.
- Title Case in tabs, buttons and labels; 12 dialog `<label>` without `htmlFor` S:1302-1471; "Enter description..." S:1369 [code].
- Code only: Framework Structure, Matrix, Task Competencies, Proficiency and Workflow tabs.
**3. Verdict.** Light slop, the heaviest of the five. Polish mode, in stages.
**4. Direction** (five lines)
- **Product:** the place where HR sets what each role requires, which framework backs it and how ratings are read.
- **Character:** careful, explicit about consequences.
- **World:** a specification sheet with signed-off revisions.
- **Moments:** (1) the requirements and the matrix with the target level drawn on the five-tick scale, solid when set for the role and outlined when inherited (the matrix already does this with `L3` and a dashed border); (2) the weights panel as one stacked share bar, each group a neutral step and the group being edited the accent (the shares already exist, G:72).
- **Signature:** the five-tick scale with an outlined tick for an inherited level.
**5. Changes, ranked** (no change needs a new state)
1. Toast S:596: `border border-border bg-card text-foreground shadow-lg` with a `Check` icon in `text-success`; error keeps `bg-destructive text-destructive-foreground` (4.53:1); add `role="status"`.
2. Level circles S:126-135, 1185: `size-12 rounded-full border border-border bg-background text-foreground` with the level number; no hue per level; `font-semibold`.
3. Offer "Create Framework" and "Clone framework" only where `adoptionOffered` (S:902) is true; no new state.
4. Surfaces: `bg-card border border-border rounded-xl` for the 22 containers; delete `backdrop-blur-xl` S:766 and the stripe S:671.
5. Summary cards S:668-744: no icon squares, `text-xs text-muted-foreground` label in sentence case, `text-2xl font-semibold tabular-nums`; first card shows the framework name on two lines.
6. Status pills in C, A and S (C:173, 209-210, 239-240, 270-272; A:188; S:682): `variant="default"` with `icon={<span className="size-1.5 rounded-full bg-warning" />}` so the text is foreground (16.6:1) and no edit to `components/ui` is needed.
7. Tabs S:747-761: `role="tablist"` / `role="tab"` / `aria-selected`, write `?tab=` with `router.replace`, `gap-6`, sentence case; make room for eight (wrap to a second row under 1400 px).
8. Type pass: `font-bold` to `font-semibold` (39), the four uppercase labels, `text-[9px]` to `text-[11px]` to `text-xs` (S:882, 995, 1006, 1031, 1531), `htmlFor` on 12 labels. Sentence-case strings last.
**6. Contrast** [calc]: toast white on success 2.30 (dark 1.86); level circles white on amber 2.14 and on green 2.30 (20 px bold needs 3.0); Approve 2.11, Reject 3.85; amber-600 text 3.19; `text-primary/70` 2.79; emerald notice 3.67; the amber icons are 3.19 and pass the 3.0 graphics rule.
**7. Risk.** Tab names are pinned: `fo7_browser.cjs:128` uses `/^Role Requirements/` and `qf19_check.cjs:58` uses `/^Framework Structure/` (case-sensitive); `fo8_browser.cjs:31` uses `getByText('Weighting & Configuration')` (case-insensitive in Playwright, safe) [grep]. `qf17_check.cjs:34` expects Mapping Summary and Quick Actions on the Weighting tab. "Open role requirements" and "Use for a role" are pressed by `reconciliation-view.test.tsx`, `reconciliation-fix-button.test.tsx`, `fo9_browser_check.cjs`, `qf16_check.cjs`. Change 3 hides buttons for non-HR viewers; the 4 Dec baseline (`browser_baseline2.cjs:236`) only prints whether an employee sees "Create Framework" and "Clone Framework" as a note, not a check.

## UX4 Employee Profiles and the employee card

**1. What it is for.** HR and managers (and a person on their own record) read what a role requires, how far the person is and who rated what; HR rates, the person self-rates.
**2. Audit** (files: P = `cm-employee-profiles.tsx`, SR = `cm-self-rating-panel.tsx`, K = `kasba-rating-panel.tsx`)
- The header card is glass: `bg-card/90 backdrop-blur-2xl border-primary/10 rounded-2xl` P:356; the same recipe on 11 more containers P:471, 543, 621, 642, 659, 691, 720, 754, 786, 810, 846 (12 `backdrop-blur` in all) [code, shot QF9-63-own-card.png].
- One fact is said four times: the card ("2 of 3 required competencies met"), the "Required competencies" table, the "Requirements" side card, and "12 of 12 rated" in the rating panel; inside the card the words "Required competencies" appear twice P:385, 387 [shot QF9-63-own-card.png, code].
- At 0 the ring is an empty grey circle with nothing in it P:390-392 [shot QF10-28-quick-actions.png].
- `font-black` on the headline figure P:386; `font-bold` in 60 places [code].
- Uppercase 10 px tracked labels: REPORTS TO, EXPERIENCE, LATEST ASSESSMENT P:376-379, profile fields P:800, evidence type P:826, career labels P:854, 862; MANDATORY SR:268; table header K:136 [code, shot].
- Italic for "Not recorded" P:296, 682, 801 [code, shot]; the words are right (owner point 21), the italic is the sign.
- "Met" and "Below target" are the shared pills at 2.11 and 1.98:1 P:500 [shot QF9-63-own-card.png, calc]; "rated by an assessor" is `text-warning` 12 px SR:83 [calc].
- Seven tabs with an icon each wrap their labels onto two lines at 1280 px (`Competency / Ratings`) P:407-425 [shot QF10-42-ratings-tab.png]; no `role="tab"`.
- "Not rated yet 3 (100%)" wraps because the count column is `w-12` P:632 [shot QF10-28-quick-actions.png]. The bars: "Not rated yet" fill is 1.58:1 against its track, success 2.10, warning 1.95; the numbers beside them carry the meaning, so this is a weak graphic, not a failure [calc].
- Native `alert()` for failures P:203, 209, 216, 221 and `window.confirm` P:219; the evidence remove button is `opacity-0 group-hover:opacity-100` with no focus style P:835 [code].
- Hard-coded `bg-indigo-500` for level 5 P:231, 245, 549 and a red-to-indigo legend for levels 1 to 5 in the old matrix (collapsed, read only) [code].
- Plain "Loading employee profile..." and "Error: ..." instead of a skeleton and an `ErrorState` P:290-291 [code].
- Rating buttons: `size-8` in SR:98, `h-7 w-7` in K:161, "Clear" is a ghost button in one and an underlined link in the other [code]. Both have `aria-label` with the level word and `aria-pressed` (good).
- `<label>` "Viewing" has no `htmlFor` P:429; the notes `<textarea>` has no label P:666; "..." in placeholders P:670, 682 [code].
- Credential dialog and empty states are well built [shot QF10-28-credential-dialog.png, QF10-42-ratings-tab.png]. Code only: History, Certifications, Evidence, Plans, Career and Profile Info tabs.
**3. Verdict.** Light slop. Polish mode. The words were already corrected by QF8, QF9 and QF10; the chrome was not.
**4. Direction** (five lines)
- **Product:** one competency record per person: what the role requires, how far they are, who rated them.
- **Character:** calm, candid about gaps, exact.
- **World:** a personnel file, a ledger page with ruler ticks.
- **Moments:** (1) one readiness figure with a three-step bar (met, below target, not rated yet) in place of the ring and the repeated sentences; (2) each rating row as the 1 to 5 strip with a tick above the target.
- **Signature:** the five-tick scale, target tick on every rating row.
**5. Changes, ranked** (new state needed only for change 7)
1. Status colours: "Met" / "Below target" as foreground text with a `bg-success` / `bg-warning` dot (P:500); `text-warning` SR:83 to `text-muted-foreground` + dot.
2. Header card P:356-395: one sentence "2 of 3 required competencies met", a three-step bar from `capability.met / below / notRated` (state exists), delete the ring and the repeated label.
3. Surfaces: `bg-card border border-border rounded-xl shadow-sm` for the 12 containers; remove `backdrop-blur-2xl`.
4. Type: `font-black` P:386 to `font-semibold`; the ten uppercase labels in P (and SR:268, K:136) to `text-xs text-muted-foreground` sentence case; `font-bold` to `font-medium` / `font-semibold`; table headers `font-medium`.
5. Tabs P:407-425: `whitespace-nowrap`, `gap-6`, drop the seven icons or keep them at `size-4 text-muted-foreground`, add `role="tab"`.
6. "Not recorded": remove `italic`, keep `text-muted-foreground` and the words (P:296, 682, 801).
7. Replace `alert()` P:203, 209, 216, 221 with an inline `role="alert"` line (needs one new error state) and `window.confirm` P:219 with the `ConfirmDialog` used in `my-certifications.tsx:501`; `focus-visible:opacity-100` on P:835.
8. Side card P:629-633: count column `w-16 whitespace-nowrap tabular-nums`; "Not rated yet" fill `bg-muted-foreground` (5.14:1 on white); one rating-button size for SR and K (`size-8`).
**6. Contrast** [calc]: Met 2.11, Below target 1.98, `text-warning` 2.14; bar fills 1.58 / 2.10 / 1.95 against `bg-muted`; ring track 1.09 (decorative); `text-primary` on `bg-primary/10` initials 4.52; selected rating button white on primary 5.20; dark `text-primary` 4.13 (S2); the amber-warning panel text is foreground on `bg-warning/10`, 16.6 (good).
**7. Risk.** `qf9_check.cjs:21, 53` cuts the page text at the case-sensitive string "Competency Ratings" and `qf8_check.cjs` reads the same tab, so the first tab keeps its name. `qf10_check.cjs:78` expects exactly "Assign Development Plan" and "Add professional credential". `badge_color_check.cjs` pins the Met / Below target classes (S1). "Not recorded" is pinned by `employee-card.test.ts`, `qf9_check.cjs`, `qf10_check.cjs`. "Rate my own capability" by `da3_check.cjs:132`. Removing the ring needs `data-testid="capability-headline"` kept.

## UX5 Certifications and My Certifications (HR register, the person's own page, Learning course certificates, the PDF)

**1. What it is for.** People record professional credentials, HR verifies them and tracks expiry; Learning's course certificates are listed beside them; a verified credential can be issued as a PDF.
**2. Audit** (files: M = `my-certifications.tsx`, CC = `cm-certifications.tsx`, MP = `my-credential-parts.tsx`, CR = `course-certificate-register-view.tsx`)
- Stat tiles with an icon square, a label, a number and a hint: three on M:383-414 (tone map M:65-87), five on CC:1054-1126; the first and last register tiles use the same blue tone for different things CC:1057, 1111 [shot PL4c-f1, PL4c-f2].
- "Compliant" is blue in the tile and green in the pill beside it M:71-73 [shot PL4c-f1-my-certifications.png].
- Three status pills on one card: Compliant, Active, Verified [shot PL4c-f1]; two come from M:245-248.
- Hard-coded `amber-500/600` M:77, 163, 396 and `orange-500` CC:1085; the expiry line is `text-amber-600` 3.19:1 M:163 [code, calc]; the row label "submitted by the employee" is `text-warning` at 11 px, 2.14:1 CC:1444 [calc].
- Tiles are `<Card onClick>` M:113 and the register rows are `<TableRow onClick>` CC:1422, with no keyboard handler [code].
- Header casing is mixed: `TableHead` is uppercase, sort buttons are not (S5) CC:1390-1416 [shot PL4c-f2-register-detail.png]. "Valid From" wraps; the "COMP..." column is cut by the detail panel [shot].
- Split view is `min-w-[1000px] h-[600px]` CC:1339, with `transition-all duration-300` on the width CC:1341; one row leaves a tall empty list [shot PL4c-f2]. The same layout is in UX6.
- Three ways to filter one list: five dropdowns plus "More Filters" CC:1130-1260, six tab pills CC:1263-1279 and four clickable stat tiles CC:1063-1125 [code, shot PL4c-f2].
- Destructive actions run at once: bulk Delete CC:1306 / 915, row Delete CC:1520-1525, Revoke CC:1517; no confirm in `runBulk` or in `hooks/use-certifications.ts` [code, grep]. Withdraw on M is guarded by `ConfirmDialog` M:501 (good).
- Raw `<input type="checkbox">` CC:1382, 1431 (the adopt dialog uses the shadcn `Checkbox`); `<label>` without `htmlFor` in the filter popover CC:1196, 1208, 1221, 1233 [code].
- Empty values are `--` (M:223-229, CC:1455-1470) while the Library uses an em dash; "Preparing certificate..." MP:132 [code].
- `font-bold` 27 in CC, 2 in M; nine `text-[11px]` lines CC:631, 1444, 1724, 1861, 1911, 1964, 1982, 2020, 2071 [code].
- Five small outline buttons over two rows on one card (Download, Registry entry, Edit, Attach a file, Withdraw), Withdraw not set apart [shot PL4-f1-add-dialog.png behind the dialog].
- Add credential dialog and the Learning tab (CR) are well built: `tabular-nums` CR:115, 123, `aria-label`s CR:65, 138, 141 [code, shot PL4-f2-course-tab.png].
- The PDF is the Learning certificate look on purpose (P-pl4c): serif, gold double frame, tracked caps; a document, not a screen. Footer labels are `#94a3b8` at 6.5 pt, 2.56:1 (`resources/views/competency/credential_certificate.blade.php:69, 199`) and the seal text is 4.6 pt [calc, shot credential-certificate-sample-normal.png].
- Code only: the register detail's Compliance, Requirements, Documents and History tabs; dark theme.
**3. Verdict.** Light slop on the two screens; no slop on the PDF except the footer labels. Polish mode.
**4. Direction** (five lines)
- **Product:** a register where people record credentials, HR verifies them and expiry is watched.
- **Character:** formal, dated, trustworthy, plainspoken.
- **World:** a filing cabinet of dated papers with one stamp.
- **Moments:** (1) a validity line per credential, issued to valid-until with a "today" mark, replacing "1135 days left" prose (the dates exist, M:139-166); (2) the HR "Verified" mark as the only coloured thing on a verified card.
- **Signature:** one stamp, the verification mark, on the card and, as already built, the seal on the PDF.
**5. Changes, ranked** (new state needed only for change 2)
1. Colour meaning: icon squares to `bg-muted text-muted-foreground`; state shown by a `size-1.5 rounded-full` dot (`bg-success`, `bg-warning`, `bg-destructive`); expiry line `text-foreground font-medium` plus a dot; remove `amber-*` and `orange-*` (M:77, 163, 396; CC:1085, 1444).
2. Safety: confirm before Delete, bulk Delete and Revoke with the existing `ConfirmDialog` (CC:1306, 1517, 1520); needs one new state (`confirm: {ids, action}`).
3. One header style: `TableHead className="text-xs font-medium normal-case tracking-normal"` (CC:1381-1417); table area `min-h-[480px]` instead of `h-[600px]`; `min-w-[1000px]` to `min-w-0`; remove `transition-all duration-300` (CC:1339-1341).
4. One pill: show the record status only when it is not "Active" (M:245-248).
5. Keyboard: make the tile a `<button>` (M:113) and the row's name a button or give the row `tabIndex={0}` and Enter (CC:1422); shadcn `Checkbox` (CC:1382, 1431); `htmlFor` on four labels.
6. Stat tiles: no icon square, `text-xs text-muted-foreground` label, `text-2xl font-semibold tabular-nums` (M:116-127; CC KpiCard).
7. Em dash for empty values and `...` to the single ellipsis character; `text-[11px]` to `text-xs`; `font-bold` to `font-semibold`.
8. PDF: footer label colour `#94a3b8` to `#64748b` (4.76:1) at `blade.php:69, 199`; this is in `hp_erp`, not `g2gv0`.
**6. Contrast** [calc]: success notice and "Compliant" pill 2.11; `text-warning` 2.14; amber-600 text 3.19; amber icon on its tint 2.95; orange-500 icon on its tint 2.60; PDF footer 2.56, gold line `#b8860b` 3.25 at 10.5 pt tracked caps, subtitle `#64748b` 4.76, seal text `#854d0e` on `#fefce8` 6.62, body greys 7.58, blue 10.36.
**7. Risk.** `pl4_check.cjs:184` presses `/^Add a credential$/` (exact); `pl4c_check.cjs`, `credential-certificate-action.test.tsx` and `credential-certificate.test.ts` use "Download certificate"; `qf14_check.cjs:45, 49` read "Expiring Soon" (case-insensitive) and "Within the next 90 days"; `badge_color_check.cjs` also reads the "Valid" course-certificate badge for `text-success` + `bg-success/10` (S1). No script was found that deletes a certification through the register's menu (the only exact "Delete" button press, `qf27_check.cjs:69`, belongs to the Knowledge library), so the confirm in change 2 should not break a check; the other `qf2x` scripts were grepped, not read line by line.

## UX6 Plans and Paths (workspace, plan detail, approval and closing blocks, career explorer, next step)

**1. What it is for.** HR and managers plan each person's development, define career paths and read readiness for the next role; the person ticks their own actions.
**2. Audit** (files: W = `cm-development-career.tsx`, PA = `plan-approval-block.tsx`, PC = `plan-closing-block.tsx`, NR = `career-next-role.tsx`)
- A green up-arrow icon shows on four of the five stat cards even when the number did not change and the text beside it says "no change vs last month": `delta >= 0` picks `TrendingUp` in `text-success` W:293, 254-257 [shot PL3-28-tab.png, code].
- The "Plans In Progress" ring is drawn with `strokeDasharray="289"` on a circle of radius 46% of 56 px, circumference 161.9 px: at 50% it draws 89% of the ring and from 56% it shows a full ring W:2630-2639 [code, calc; the screenshots show 0% so this was not seen]. `cm-employee-profiles.tsx:391` uses `pathLength={100}` correctly.
- That card's number and its ring say the same thing; the label does not say what it counts, and it reads 0 while the first row says "In Progress" [shot PL2a-63-waiting.png, unverified what the metric counts].
- Five equal stat cards with a tinted icon square `bg-success/10 text-success`, `bg-warning/10 text-warning` W:281-286; `font-bold` numbers, no `tabular-nums` [code, shot PL3-28-tab.png].
- Raw `active` status in lowercase in the career path table; "Waiting for Scholar Clone" is an amber pill, 1.98:1 [shot PL3-28-tab.png, PL2a-63-waiting.png, calc].
- Past step on the path is dimmed with `opacity-70`, so its muted text falls to 2.78:1 W:1177 [calc, shot PL3-28-tab.png]; node card text sizes are 9, 10 and 11 px W:1185, 1201, 1206, 1218, 1223 [code].
- Gap pills use `amber-500/10 text-amber-600` at 10 px W:1395, 1517 (2.95:1) and `text-amber-600` at 9 px W:1223 (3.19:1) [code, calc]; "not assessed" is italic W:1514 [code].
- Split view `min-w-[1000px] h-[600px]` W:2696 with `transition-all duration-300` W:2698. At a 1000 px window the title wraps to three lines and the plan panel is cut ("Notes & Histo...", "Plan period") [shot PL2a-63-waiting.png].
- Header: three `rounded-xl h-10` buttons, two outlined and one primary, `font-semibold` and `font-bold`, Title Case W:2579-2598 [code, shot].
- Uppercase micro labels: Required, Current, Lateral Opportunities W:1339, 1450-1462, 1700-1721, 1779-1791; "Approval" and "Closing" PA:82, PC:90 (`text-[10px] font-bold uppercase`); filter labels `text-xs font-bold uppercase` W:2756, 2768 [code].
- Six dialogs are `rounded-2xl` W:2041, 2205, 2223, 2433, 2990, 3013; PA:106, PC:119 [code].
- `Info` icons beside h1 and card titles with no tooltip text visible W:2572, 1271 [code, shot].
- The explorer path is one repeated sentence three times: "3 of 4 steps have no requirements, so readiness cannot be measured for them." in the path row, the explorer header and the dialog [shot PL3-28-tab.png, PL3-28-editor.png].
- PA, PC and NR are the best-built parts: `htmlFor`, `role="alert"`, `aria-invalid`, a character counter, verb buttons ("Reject plan", "Close plan with this reason") [code]. Signs: `font-bold`, the uppercase labels above, straight apostrophes PC:113, 123.
- Code only: Learning Assignments tab, all dialogs except Edit Career Path, the plan detail tabs.
**3. Verdict.** Light slop. Polish mode. The two real defects (arrow, ring) are errors, not taste.
**4. Direction** (five lines)
- **Product:** HR and managers plan each person's development and read readiness for the next role; people tick their own actions.
- **Character:** forward-looking, careful, plainspoken.
- **World:** a route map, stops on a line, a trail board.
- **Moments:** (1) the Career Path Explorer drawn as one route: the current stop filled, the next stop outlined with its reading, the others quiet ticks; (2) the Approval and Closing blocks as one status line with the verdict word.
- **Signature:** the five-tick level scale in the Required and Current cells and as the stop marker.
**5. Changes, ranked** (no change needs a new state)
1. Delta: show an arrow only when `delta !== 0` (`text-success` / `text-destructive` icon, text `text-foreground`); for 0 show a dash in `text-muted-foreground` (W:254-264, 293).
2. Ring W:2630-2639: `pathLength={100}` and `strokeDasharray={`${percent} 100`}` as in `cm-employee-profiles.tsx:391`, or drop the ring and keep the number.
3. Stat cards: icon squares `bg-muted text-muted-foreground`; label `text-sm text-muted-foreground`; `text-2xl font-semibold tabular-nums` (W:281-300).
4. Status pills: foreground text plus dot for "Waiting for ...", "No target" and the career path status; sentence case, no raw `active` (PA:85; W:1395, 1517; path table).
5. Path nodes W:1171-1230: remove `opacity-70` (use `bg-muted/30 text-muted-foreground`), `text-xs` floor, node `min-h-[120px]`, `text-amber-600` to `text-foreground` plus dot.
6. Split view W:2696-2698: `min-w-0`, `min-h-[480px]`, two columns from `lg`, no `transition-all`; h1 `text-2xl font-semibold`, buttons `font-medium` (W:2571, 2579-2598).
7. Labels: PA:82, PC:90, W:1339, 1450-1462, 1700-1721, 1779-1791, 2756, 2768 to `text-xs font-medium text-muted-foreground`.
8. Dialogs `rounded-xl` (six in W, PA:106, PC:119); curly apostrophes PC:113, 123; say the "readiness cannot be measured" sentence once per view.
**6. Contrast** [calc]: delta text-success on white 2.30; icon squares 2.11 and 1.98; approval chip 1.98; "No target" 2.95; 9 px amber 3.19; past node text 2.78; the white check on the green disc W:1196 is 2.30 (a graphic needs 3.0); approve button 5.20 (good); delta text-destructive 4.53.
**7. Risk.** `pl2a_check.cjs:94, 122-124`, `pl2b_check.cjs:129, 177-184` find the blocks by `data-testid="plan-approval"` / `plan-closing` and press `/^Approve|Reject$/` and `/^Close plan$/` (keep both); they lower-case the block text, so a CSS-only case change is safe. `pl1_check.cjs:216` and `pl3_check.cjs:72` press `/Create Development Plan/` (case-sensitive), `pl3_check.cjs` and `career-next-role.test.tsx` use "Plan this move". Changes to the ring or delta touch no pinned string.

## Decision table for the owner

| Screen | Verdict | The change that matters most | Effort | Recommended order |
|---|---|---|---|---|
| Shared: the status badge (decision 1) | fails contrast in light (1.98 to 2.11:1) | owner says whether `components/ui/status-badge.tsx` may change (133 files) or each call site is overridden | S | decide first |
| UX6 Plans and Paths | light slop | fix the green arrow on a flat number and the progress ring that over-draws | M | 1 |
| UX5 Certifications | light slop | confirm before Delete and Revoke; one status colour meaning; PDF footer label | M | 2 |
| UX4 Employee Profiles | light slop | one readiness figure instead of four repeats; status pills with readable text | M | 3 |
| UX2 Competency Library | light slop | plain surfaces, one Archive, "Needs a category" readable and on one line | M | 4 |
| UX3 Competency Framework | light slop (heaviest) | readable toast and level circles; stop showing write buttons to roles that cannot use them | L | 5 |

Why this order: UX6 and UX5 hold real defects and are small; UX4 and UX2 share the same recipe so the second goes faster; UX3 is the largest file, has eight tabs and the most pinned scripts.
Questions that are the owner's: (1) the status badge, above; (2) sentence case on all button and tab text, which breaks the case-sensitive scripts and tests listed under each "Risk" (the lead updates them one at a time); (3) UX3 change 3, because it hides buttons the server may already refuse (TE2 will say).
