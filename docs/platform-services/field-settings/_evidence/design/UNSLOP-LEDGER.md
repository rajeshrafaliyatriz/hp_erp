# Unslop ledger: Field settings

Date: 17 December 2026

Scope: the Field settings editor, its Add field panel, the Offered by the platform section, and the Add Employee Employment step that renders the organisation's custom question. The browser harness used the token-owned dev organisation; no organisation id was added to the UI or request by this step.

Credit: Unslop by heydamir, CC BY 4.0.

## Signs found

Each line below is a sign from `C:\Users\MILAN\.claude\skills\unslop\references\signs.md`, its location, and the bounded response.

1. Hue gradient on the Platform Services banner: `g2gv0/components/shell/platform-shell.tsx:104`, visible behind Field settings before. The Field settings route now opts into a neutral `bg-background` header through `quietHeader`; the default banner for other Platform Services remains untouched.
2. Uppercase, widely tracked eyebrow and an arbitrary 11px size: `platform-shell.tsx:117`, visible as `SETUP AND CONFIGURATION`. The Field settings header now uses sentence case, `text-sm`, and `text-muted-foreground`.
3. A raw indigo accent in the service icon: `app/platform-services/_components/ServiceShell.tsx`, visible beside Field settings. The quiet Field settings mode uses the semantic `text-primary` token.
4. A raw coloured action: `components/domain/organization/employee-directory-parts/add-employee-sheet.tsx:594` used emerald classes for the final Add Employee action. It now uses the semantic primary token.
5. Motion without a reduced-motion opt-out: the same Add Employee file's create spinner at line 597. It now includes `motion-reduce:animate-none`.
6. A 16x16 close target: the before measurement recorded `16x16 button "Close"` in the field panel at all three widths. This belongs to the shared Sheet primitive and is deferred to S11's accessibility/dead-control pass; no shared primitive was changed here.
7. Uppercase tracked table headers in the dimmed Employee Directory behind the Add Employee sheet: `components/domain/organization/employee-directory.tsx:760`. This is an existing background screen outside the three Field settings surfaces, so it is recorded and not changed in S10.

Not found on the named surfaces: emoji icons, gradient text, glow or coloured shadows, blurred blobs, hype claims, greeting headlines, exclamation marks, fake placeholders, looping decorative motion, or a generated-image slot. The visible FS TEST sentinel names and emails are dev evidence data, not product mock data.

## Direction

Product: Field settings helps organisation administrators add questions to the forms their teams already use and decide who gets them.

Character: calm, exact, practical.

World: paper forms and office records.

Moments: the live question row and the field-type preview that shows what an answer will look like.

Signature: a small type icon beside each question, making the answer shape clear at a glance.

## Nine passes

1. Spacing: read the existing field components and kept their 4px Tailwind rhythm (`gap-2` through `gap-6`, `p-3`/`p-4`, and consistent row heights). No cosmetic spacing change was justified.
2. Colour: replaced the Field settings banner gradient with a neutral token surface and kept the existing blue only as the semantic primary action/accent.
3. Icons: kept the existing Lucide/type-icon set at the existing size and text-role colours; no emoji or second icon set was introduced.
4. Copy: kept the concrete editor and offered-field sentences; they already explain what the person can do without hype or maker vocabulary.
5. Type: changed the Field settings eyebrow from tracked uppercase microcopy to readable sentence case; existing field labels and the Add Employee custom question keep the house Inter scale.
6. Layout: kept the full-width editor, the two-column Add field tile grid, and the responsive Add Employee sheet. The harness now captures the actual custom step instead of only the directory behind it.
7. Details: kept nested `rounded-lg` rows, quiet hairline borders, and dashed add slots; no new pills, shadows, or decorative badges were added.
8. Visuals: this is an app/settings surface, so the product's own rows, type icons, and live preview are the visual moments. No generated image or filler decoration is appropriate.
9. Motion: retained named colour/transform transitions and added the missing reduced-motion opt-out to the Add Employee create spinner.

## 19-item checklist

| # | Checklist item | Result | Evidence / note |
|---:|---|---|---|
| 1 | Direction is written and the passes follow it | PASS | Direction and nine passes above |
| 2 | Spacing uses the 4px scale and equal things match | PASS (read) | Existing field rows and panel use house Tailwind steps |
| 3 | Icons, labels, and numbers align | PASS (rendered) | Before/after screenshots; no horizontal scroll |
| 4 | One tinted neutral ramp and three text roles | PASS (rendered) | Field route header is now `bg-background`; body uses semantic roles |
| 5 | One accent with sufficient contrast | INFERRED | Semantic primary token retained; no independent contrast-ratio command was run |
| 6 | No hue gradients, gradient text, glows, or blobs on the field route | PASS (rendered) | Neutral after editor screenshots; default shared banner is outside this route |
| 7 | No emoji left in the interface | PASS (verified) | Field test quality checks |
| 8 | One icon set at one size and stroke | PASS (read) | Lucide/type icons only on the named surfaces |
| 9 | Type uses a small scale, sentence-case eyebrow, and restrained weights | PASS (rendered/read) | After editor screenshot and source audit |
| 10 | RTL rules | NOT APPLICABLE | Named screens are English in this run |
| 11 | No hype, greetings, exclamation marks, or unverified claims | PASS (verified) | Field copy tests; Add Employee copy is concrete |
| 12 | Numbers use one format with tabular figures | NOT APPLICABLE | No dashboard figure treatment is in the named surfaces |
| 13 | Nested radii add up | PASS (read) | Existing house `rounded-lg` rows and panel controls |
| 14 | Table row states are distinguishable | NOT APPLICABLE | The named editor/strip are lists, not a data table |
| 15 | Buttons share the control radius and targets are usable | PARTIAL | Named buttons are consistent; panel Close measured 16x16 and is deferred to S11 |
| 16 | A hero has a real visual or product preview | NOT APPLICABLE | App settings; live field rows are the product moment |
| 17 | First screen has no dead empty band | PASS (rendered) | After editor screenshots at 1440/1024/390 |
| 18 | No looping/bouncy motion and reduced motion is respected | PASS (read) | Spinner now opts out; existing named transitions remain |
| 19 | The screen is product-specific, not a generic template | PASS (inferred) | Field rows, type icons, offered choices, and form placement are the product's nouns |

## Before and after screenshots

Screenshots are intentionally outside the repositories at `D:/dev/fs-browser-2026-12-15/`.

| Surface | 1440 | 1024 | 390 |
|---|---|---|---|
| Editor before | `design-before/editor-1440.png` | `design-before/editor-1024.png` | `design-before/editor-390.png` |
| Offered strip before | `design-before/offered-strip-1440.png` | `design-before/offered-strip-1024.png` | `design-before/offered-strip-390.png` |
| Add Employee custom step before | `design-before/add-employee-custom-step-1440.png` | `design-before/add-employee-custom-step-1024.png` | `design-before/add-employee-custom-step-390.png` |
| Editor after | `design-after/editor-1440.png` | `design-after/editor-1024.png` | `design-after/editor-390.png` |
| Offered strip after | `design-after/offered-strip-1440.png` | `design-after/offered-strip-1024.png` | `design-after/offered-strip-390.png` |
| Add Employee custom step after | `design-after/add-employee-custom-step-1440.png` | `design-after/add-employee-custom-step-1024.png` | `design-after/add-employee-custom-step-390.png` |

## Raw checks

`node --check docs/platform-services/field-settings/_evidence/browser/fs_design_shots.cjs`

```text
Process exited with code 0.
```

`$env:FS_SESSION='C:\Users\MILAN\AppData\Local\Temp\codex-field-settings-session-20261217.json'; node docs/platform-services/field-settings/_evidence/browser/fs_design_shots.cjs before`

```text
15 screenshots in D:/dev/fs-browser-2026-12-15/design-before
  editor-1440 small targets: 2 | sideways scroll: false
  offered-1440 small targets: 2 | sideways scroll: false
  panel-1440 small targets: 12 | sideways scroll: false
  editor-1024 small targets: 2 | sideways scroll: false
  offered-1024 small targets: 2 | sideways scroll: false
  panel-1024 small targets: 12 | sideways scroll: false
  editor-390 small targets: 2 | sideways scroll: false
  offered-390 small targets: 2 | sideways scroll: false
  panel-390 small targets: 12 | sideways scroll: false
  directory-1440 small targets: 10 | sideways scroll: false
  add-employee-custom-1440 small targets: 11 | sideways scroll: false
  directory-1024 small targets: 10 | sideways scroll: false
  add-employee-custom-1024 small targets: 11 | sideways scroll: false
  directory-390 small targets: 10 | sideways scroll: false
  add-employee-custom-390 small targets: 11 | sideways scroll: false
  axe editor []
  axe panel []
```

`$env:FS_SESSION='C:\Users\MILAN\AppData\Local\Temp\codex-field-settings-session-20261217.json'; node docs/platform-services/field-settings/_evidence/browser/fs_design_shots.cjs after`

```text
15 screenshots in D:/dev/fs-browser-2026-12-15/design-after
  editor-1440 small targets: 2 | sideways scroll: false
  offered-1440 small targets: 2 | sideways scroll: false
  panel-1440 small targets: 12 | sideways scroll: false
  editor-1024 small targets: 2 | sideways scroll: false
  offered-1024 small targets: 2 | sideways scroll: false
  panel-1024 small targets: 12 | sideways scroll: false
  editor-390 small targets: 2 | sideways scroll: false
  offered-390 small targets: 2 | sideways scroll: false
  panel-390 small targets: 12 | sideways scroll: false
  directory-1440 small targets: 10 | sideways scroll: false
  add-employee-custom-1440 small targets: 11 | sideways scroll: false
  directory-1024 small targets: 10 | sideways scroll: false
  add-employee-custom-1024 small targets: 11 | sideways scroll: false
  directory-390 small targets: 10 | sideways scroll: false
  add-employee-custom-390 small targets: 11 | sideways scroll: false
  axe editor []
  axe panel []
```

`node --import tsx --test lib/fields/unslop-design.test.ts`

```text
TAP version 13
# tests 1
# pass 1
# fail 0
1..1
```

`node --import tsx --test "lib/fields/*.test.ts" "lib/fields/*.test.tsx"`

```text
1..64
# tests 742
# pass 742
# fail 0
# cancelled 0
# skipped 0
```

`node node_modules/typescript/bin/tsc -p C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\field-settings\_evidence\tools\tsconfig.fs-scoped.json`

```text
Process exited with code 0.
```

ESLint on all changed product/test files returned one existing error at `add-employee-sheet.tsx:150`, and the exact same error was reproduced from `git show HEAD:`. ESLint on the other changed files returned no output and exit 0. The known baseline is not claimed as fixed in S10.

## Not verified / deferred

S11's dead-control scan and full axe matrix, including the 16x16 shared Close control, are not run. Full regression, mutation proof, MariaDB 10.1/db3 checks, S9 owner decisions, and S11 onward remain unverified.
