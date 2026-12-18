# Card 4 — builder approval and Talent Unslop evidence

Date: 2026-12-18

## Scope and ownership

- Front end: `C:\Users\MILAN\Downloads\g2gv0`, branch `milan1`
- Back end evidence: `C:\Users\MILAN\Downloads\hp_erp`, branch `Milan-2`
- Application files changed: `components/domain/automation/builder/starting-choices.tsx`, `lib/automation/builder/builder-start.test.tsx`
- Evidence files changed: this card, the audit, the browser script, screenshots, progress, the Gujarati report and the Gujarati guide
- No backend application code, migration, live database, deploy or other-session file was changed

## Read/source evidence

Read completely before editing: the goal objective file, the Card 4 handover card, the command/trap instructions, the Unslop skill and `references/signs.md`. Read the builder starting-choice component, builder form, step card, target field, field primitives, `restrictWords` implementation and all builder-start/target tests. The approval target picker is wired at `target-field.tsx:92` through `restrictWords(scopeWords(...), def.options)`.

## Audit finding

WS-084 (Low, fixed): the ready-made workflow card metadata used `Suits: ... . Reaches: ... .`. It was changed to `For ... · Reaches ...`, preserving both server-provided values while removing the clipped label fragments and trailing period. The full signs table and direction are in `Docs/platform-services/workflows-schedules/_evidence/design/unslop-builder-audit.md`.

## Required red-first loop

1. The test assertion was changed first in `lib/automation/builder/builder-start.test.tsx` to require `For Department heads and HR · Reaches one department`.

   Command:

   ```text
   node --import tsx --test lib/automation/builder/builder-start.test.tsx
   ```

   Old UI output: `# tests 17`, `# pass 16`, `# fail 1`; the intended failure was `who it suits and whom it reaches` at `builder-start.test.tsx:39`.

2. The smallest application change was made in `starting-choices.tsx`, replacing only the metadata text. The targeted suite then reported:

   ```text
   # tests 17
   # pass 17
   # fail 0
   ```

3. Purposeful mutant: `Reaches` was changed to `Audience` in the component. The same command went red with:

   ```text
   # tests 17
   # pass 16
   # fail 1
   error: 'who it suits and whom it reaches'
   ```

   The intended `Reaches` text was restored and the targeted suite returned to `17 pass, 0 fail`.

## Real Chromium gate

The dedicated script is `Docs/platform-services/workflows-schedules/_evidence/browser/wf_card4_unslop_before.cjs`; its `WF_SHOT_PREFIX` makes the same strict pass produce before and after evidence. It throws on missing fields, wrong approval words, Talent parameter fields, axe violations, unexplained small controls or horizontal overflow, and any console/page/API request problem.

Command (before, with the old card copy temporarily restored only to capture the baseline):

```text
$env:WF_SESSION='D:\dev\wf-card4-codex-session-20261218.json'; $env:WF_WEB='http://localhost:3050'; $env:WF_SHOTS='C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\workflows-schedules\_evidence\design'; $env:WF_SHOT_PREFIX='before'; node Docs/platform-services/workflows-schedules/_evidence/browser/wf_card4_unslop_before.cjs
```

Real output:

```text
PASS 1440 approval drawer has accepted words and deliberate controls
PASS 390 approval drawer has accepted words and no small unexplained controls
PASS 1440 Talent drawer has a no-parameter onboarding step
PASS 390 Talent drawer has a no-parameter onboarding step without overflow
RESULTS 4 pass, 0 fail
PROBLEMS {"desktop":{"console":[],"page":[],"requests":[]},"phone":{"console":[],"page":[],"requests":[]},"talentDesktop":{"console":[],"page":[],"requests":[]},"talentPhone":{"console":[],"page":[],"requests":[]}}
```

The approval options were exactly `A specific person`, `Everyone with a role`; the Talent step had `fields: 0`. All four contexts reported `axe: {"violations":0}`, `drawerOverflow:false`, and `pageOverflow:false`. The 390 px pass counted the documented radio and switch/Close exceptions only.

Command (after):

```text
$env:WF_SHOT_PREFIX='after'; $env:WF_EXPECTED_CARD_META='For HR and recruiters · Reaches the whole organisation'; node Docs/platform-services/workflows-schedules/_evidence/browser/wf_card4_unslop_before.cjs
```

Real output:

```text
PASS 1440 approval drawer has accepted words and deliberate controls
PASS 390 approval drawer has accepted words and no small unexplained controls
PASS 1440 Talent drawer has a no-parameter onboarding step
PASS 390 Talent drawer has a no-parameter onboarding step without overflow
RESULTS 4 pass, 0 fail
PROBLEMS {"desktop":{"console":[],"page":[],"requests":[]},"phone":{"console":[],"page":[],"requests":[]},"talentDesktop":{"console":[],"page":[],"requests":[]},"talentPhone":{"console":[],"page":[],"requests":[]}}
```

The after Talent card text included `For HR and recruiters · Reaches the whole organisation`; the approval options and Talent zero-parameter assertions remained unchanged.

Screenshots are in `_evidence/design/` with `unslop-builder-before-*` and `unslop-builder-after-*` names for approval, Talent card and Talent drawer at 1440 and 390 px.

## Neighbouring/static checks

Builder neighbour command:

```text
node --import tsx --test "lib/automation/builder/**/*.test.ts" "lib/automation/builder/**/*.test.tsx"
```

Real output: `# tests 500`, `# pass 500`, `# fail 0`.

Scoped lint/dead-control command:

```text
node node_modules/eslint/bin/eslint.js components/domain/automation/builder/starting-choices.tsx lib/automation/builder/builder-start.test.tsx
node scripts/dead-controls.mjs components/domain/automation/builder/starting-choices.tsx
```

Real output: ESLint exit `0`; `No dead controls. 1 files scanned.`

Syntax/diff command:

```text
node --check Docs/platform-services/workflows-schedules/_evidence/browser/wf_card4_unslop_before.cjs
git diff --check -- components/domain/automation/builder/starting-choices.tsx lib/automation/builder/builder-start.test.tsx
```

Real output: exit `0`, no output.

Full TypeScript remains red only in unrelated existing shared work:

```text
node node_modules/typescript/bin/tsc --noEmit -p .
```

Real output: errors in `LeaveTypesTab.tsx`, `lib/intelligence-center/*`, and `lib/signals/*`; none names either changed application/test file. This is recorded as a known unrelated red, not claimed green.

No new `FM-` mutant was added: this is copy-only and changes no logic, rights, API, tenant filtering, or state transition. The purposeful component mutant above was caught by the strict test.

## Safety and cleanup

The browser used DEV-only sentinel organisations 99201/99202 and the documented seed/grant scripts. It created no saved workflow in this card; the drafts stayed inside the drawer. The sentinel cleanup and final zero-row scan must be recorded in the progress entry after cleanup. No push or PR was made because both branches are shared with other sessions and contain unowned commits.

## Private commits and integrity

- g2gv0 commit `f18ab765`: only `components/domain/automation/builder/starting-choices.tsx` and `lib/automation/builder/builder-start.test.tsx`
- hp_erp commit `8add4dac`: 18 explicitly named Card 4 evidence, screenshot, progress, report and guide paths
- Backend blob check: `BACKEND_BLOB_MISMATCHES=0`
- Frontend blob checks: both named paths `SAME=True`
- Post-fetch `leak_check.py`: 90 files identical to every reference; only the three known backend/source differences and the shared-branch frontend differences were listed; no Card 4 mutant or unowned file was committed
