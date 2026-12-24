# Card 6 — Web Interface Guidelines evidence

Date: 2026-12-18

## Scope and ownership

- Frontend branch: `milan1`
- Backend/docs branch: `Milan-2`
- Application files owned by this card: `components/domain/automation/builder/conditions-section.tsx`, `components/domain/automation/builder/step-card.tsx`, `lib/automation/builder/builder-parts.test.tsx`
- Existing uncommitted Card 5 files were preserved: `components/domain/automation/approvals/ApprovalsInbox.tsx`, `lib/platform/my-approvals-screen.test.tsx`
- Evidence and progress files are in `hp_erp`.

## Read/source audit

The complete local Web Interface Guidelines skill and command reference were read. All callers of `ids.conditions`, `ids.stepWhen`, and the error-focus route in `AutomationBuilder.tsx`/`errors.ts` were grepped and read. The file-by-file audit is `_evidence/design/web-guidelines-card6-audit.md`.

## Red-first loop for WS-086

Test assertions were added first to `lib/automation/builder/builder-parts.test.tsx` for `wfb-conditions` and `wfb-step-0-when`.

Command:

```text
node --import tsx --test lib/automation/builder/builder-parts.test.tsx
```

Real red result:

```text
the workflow conditions focus target needs a visible focus ring
the step condition focus target needs a visible focus ring
# tests 39
# pass 37
# fail 2
```

The smallest fix added `focus-visible:ring-2 focus-visible:ring-ring` to both targets. The same command then reported:

```text
# tests 39
# pass 39
# fail 0
```

The fix was deliberately broken by removing `focus-visible:ring-2` from `conditions-section.tsx`. The same command went red:

```text
the workflow conditions focus target needs a visible focus ring
# tests 39
# pass 38
# fail 1
```

The class was restored and the focused suite returned to `# tests 39`, `# pass 39`, `# fail 0`. Raw summaries: `card6-ws086-red.txt`, `card6-ws086-green.txt`, `card6-ws086-break.txt`.

## Neighbours and static checks

Builder neighbour:

```text
node --import tsx --test "lib/automation/builder/**/*.test.ts" "lib/automation/builder/**/*.test.tsx"
```

Real result: `# tests 500`, `# pass 500`, `# fail 0`.

Scoped lint/dead-controls:

```text
node node_modules/eslint/bin/eslint.js components/domain/automation/builder/conditions-section.tsx components/domain/automation/builder/step-card.tsx lib/automation/builder/builder-parts.test.tsx
node scripts/dead-controls.mjs components/domain/automation/builder/conditions-section.tsx components/domain/automation/builder/step-card.tsx
```

Real result: ESLint exit `0`; `No dead controls. 2 files scanned.`

Browser harness syntax:

```text
node --check .../wf_browser_lib.cjs
node --check .../wf_pass_11b_my_approvals_scoped.cjs
node --check .../wf_pass_12b_builder_approval.cjs
node --check .../wf_card6_web_guidelines_my_approvals.cjs
```

Real result: all four commands exit `0` with no output.

Full TypeScript was also run. It remains red only in unrelated existing files: `LeaveTypesTab.tsx`, `lib/intelligence-center/*`, and `lib/signals/*`. No changed Card 6 file is named in the real output. This is not claimed as a green full-repository TypeScript result.

## Real Chromium

Servers started only after ports were checked free: Laravel `8010`, Next `3050`. DEV-only sentinels 99201/99202 and the documented older-items fixture were used.

My approvals strict pass:

```text
node .../wf_pass_11b_my_approvals_scoped.cjs
```

Real result: `RESULTS 5 pass, 0 fail`; 390 px `controls: 6`, `small: []`, `overflow: false`; scoped axe `[]`; console/page/request problems were empty for the authenticated contexts (the expected no-door employee request was the only 403, as asserted by the script).

The added desktop/mobile capture harness:

```text
node .../wf_card6_web_guidelines_my_approvals.cjs
```

Real result: `RESULTS 2 pass, 0 fail`; 1440 and 390 screenshots written; both section axe arrays `[]`; 390 px `small: []`, `overflow: false`; browser problems `{ console: [], page: [], requests: [] }`.

Builder strict pass:

```text
node .../wf_card4_unslop_before.cjs
```

Real result: `RESULTS 4 pass, 0 fail`; approval and Talent drawers both passed at 1440 and 390 px; drawer axe `0`; drawer/page overflow `false`; console/page/request problems were empty. Screenshots are in `web-guidelines-card6-builder-strict/`.

The two whole-page moderate axe findings were recorded exactly as:

```text
landmark-banner-is-top-level
landmark-main-is-top-level
```

Both were outside the My approvals section and were not changed because they belong to the shell.

## Cleanup

The required order was run: `older_items_fixture.php clean`, `sentinel_cleanup.php`, `sentinel_cleanup_graph_outbox.php`, then `sentinel_remaining_check.php`.

Real final output included:

```text
left_behind: []
sentinel_rows_after: 0
other_organisations_rows_before: 2877
other_organisations_rows_after: 2877
rows still belonging to 99201/99202: []
tokens of users 777..786: 0
automations (all orgs) now: 0, runs: 0, heartbeat rows: 0
```

Both servers were verified as the PIDs started by this session and stopped. Ports `8010` and `3050` had no listeners afterwards.

## Not verified / not changed

- No deployment, push, PR, db3 write, migration, or shell fix was performed.
- Full repository TypeScript is not green because of the unrelated errors listed above.
- Card 5 remains owner-skipped; its earlier socket-permission cleanup block is not relabelled as Card 6 work.
