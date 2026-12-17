# S11 accessibility evidence — blocked after two attempts

Date: 17 December 2026. Claims below are tagged as `verified`, `read`, or `unverified`.

## Dead-control scan — verified

Command:

```text
node scripts/dead-controls.mjs --self-test
```

Raw output:

```text
  caught  unwired-input        2 hit(s)
  caught  inert-handler        2 hit(s)
  caught  derived-tab-id       1 hit(s)
  caught  literal-in-map       2 hit(s)
  caught  coming-soon          2 hit(s)
  caught  silent-status-check  1 hit(s)
  clean   known-negatives      0 false positive(s)

Self-test passed: all 6 rules still catch a known positive, and none flags the known negatives.
```

Command (19 explicit screen files):

```text
node scripts/dead-controls.mjs --json <19 explicit screen files>
```

Raw output:

```text
scan_files=19
{
  "total": 0,
  "findings": []
}
```

## Browser matrix — verified, failed twice

Runner: `docs/platform-services/field-settings/_evidence/browser/fs_s11_a11y.cjs`

The runner used real Chromium, the external sentinel session, and `fs_browser_lib.axe` with axe-core. The separate `lib/agent/a11y.ts` helper is a jsdom-side helper and was not attached to a live Chromium page; that distinction is `unverified` for this step.

### Attempt 1 raw output

```text
  ok  editor 1440px axe serious/critical=0 all=2
  FAIL add-employee 1440px -> Error: add-employee 1440px has 1 serious/critical axe violation(s)
  FAIL edit-employee 1440px -> Error: edit-employee 1440px has 3 serious/critical axe violation(s)
  FAIL apply-leave 1440px -> Error: apply-leave 1440px has 2 serious/critical axe violation(s)
  ok  editor 1024px axe serious/critical=0 all=2
  FAIL add-employee 1024px -> Error: add-employee 1024px has 1 serious/critical axe violation(s)
  FAIL edit-employee 1024px -> Error: edit-employee 1024px has 3 serious/critical axe violation(s)
  FAIL apply-leave 1024px -> Error: apply-leave 1024px has 2 serious/critical axe violation(s)
  ok  editor 390px axe serious/critical=0 all=2
  ok  add-employee 390px axe serious/critical=0 all=0
  FAIL edit-employee 390px -> Error: edit-employee 390px has 3 serious/critical axe violation(s)
  FAIL apply-leave 390px -> Error: apply-leave 390px has 2 serious/critical axe violation(s)

12 cases; 8 failed; raw results: D:/dev/fs-browser-2026-12-17/s11-a11y-results.json
```

Attempt 1 findings were: `color-contrast` on the shared initials avatar; missing `aria-dialog-name` and `button-name` in Edit employee; `button-name` and `color-contrast` in Apply Leave.

### Changes between attempts — verified by scoped TypeScript

- `EmployeeAvatar` initials changed from `text-primary` to `text-foreground`.
- Edit employee received a visually-hidden `SheetTitle`.
- The seven Edit employee custom-select triggers received explicit accessible names.
- Apply Leave’s three custom-select triggers received explicit accessible names.

Command:

```text
node node_modules/typescript/bin/tsc -p C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\field-settings\_evidence\tools\tsconfig.fs-scoped.json
```

Raw output: no output; exit code `0`.

### Attempt 2 raw output

```text
  ok  editor 1440px axe serious/critical=0 all=2
  ok  add-employee 1440px axe serious/critical=0 all=0
  FAIL edit-employee 1440px -> Error: edit-employee 1440px has 1 serious/critical axe violation(s)
  FAIL apply-leave 1440px -> Error: apply-leave 1440px has 1 serious/critical axe violation(s)
  ok  editor 1024px axe serious/critical=0 all=2
  ok  add-employee 1024px axe serious/critical=0 all=0
  FAIL edit-employee 1024px -> Error: edit-employee 1024px has 1 serious/critical axe violation(s)
  FAIL apply-leave 1024px -> Error: apply-leave 1024px has 1 serious/critical axe violation(s)
  ok  editor 390px axe serious/critical=0 all=2
  ok  add-employee 390px axe serious/critical=0 all=0
  ok  edit-employee 390px axe serious/critical=0 all=0
  FAIL apply-leave 390px -> Error: apply-leave 390px has 1 serious/critical axe violation(s)

12 cases; 5 failed; raw results: D:/dev/fs-browser-2026-12-17/s11-a11y-results.json
```

Remaining findings from the raw JSON are `verified`:

- Edit employee, 1440 and 1024: serious `color-contrast`, first target `.space-x-1 > .hover\\:bg-primary\\/90.bg-primary.shadow-sm` (the active employee-sheet tab).
- Apply Leave, 1440, 1024, and 390: serious `color-contrast`, first target `tr:nth-child(1) > td:nth-child(2) > .gap-3.items-center > .group\\/avatar.after\\:absolute.after\\:inset-0 > .size-full.group-data-\\[size\\=sm\\]\\/avatar\\:text-xs[data-slot="avatar-fallback"]` (the leave-list initials avatar, still using `AvatarFallback.bg-primary/10.text-primary`).
- Editor’s two moderate landmark findings are outside the S11 serious/critical threshold: `landmark-banner-is-top-level` and `landmark-main-is-top-level`.

## Stop condition

S11 is `BLOCKED after two failed attempts` and is not marked `DONE`. The next action requires Milan’s direction on the active-tab and Leave-list avatar color tokens. No third implementation or browser attempt was made. The full machine-readable browser result remains outside the repository at `D:/dev/fs-browser-2026-12-17/s11-a11y-results.json`.
