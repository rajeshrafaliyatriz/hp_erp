# Card 5 — Impeccable audit evidence

Date: 2026-12-18

⚠️ DEGRADED: single-context (no sub-agent tool exposed; local Impeccable launcher unavailable)

## Scope and source review

- Read the complete local Impeccable skill and its `critique`, `critique-rubric`, `audit`, `polish`, and `craft-floor` references.
- Attempted `C:\Users\MILAN\.claude\skills\impeccable\scripts\impeccable.cmd context`; real result: the path does not exist.
- Read current My approvals, approvals contract, screen test, and the builder approval/Talent source files. Grepped the My approvals callers; `ApprovalsInbox` is rendered by `app/platform-services/my-approvals/page.tsx` and the count is local to that component.
- The complete manual audit table and critique score are `_evidence/design/impeccable-card5-audit.md`.

## Red-first loop for WS-085

The strict assertion was present before the fix:

```text
assert.ok(!m.text().includes('0 requests are waiting for you'), 'the empty state should not repeat its count')
```

Targeted command after the intended source was restored:

```text
node --import tsx --test lib/platform/my-approvals-screen.test.tsx
```

Real green result:

```text
# tests 19
# pass 19
# fail 0
```

The old condition was deliberately restored for the red proof. The real red result was:

```text
not ok 3 - says plainly that nothing is waiting, and does not offer buttons that have nothing to act on
error: the empty state should not repeat its count
# tests 19
# pass 18
# fail 1
```

The smallest fix is the existing local guard `state === 'ready' && items.length > 0`; it only suppresses the redundant count when the list is empty. The exact raw summaries are `card5-empty-count-red.txt`, `card5-empty-count-green.txt`, and `card5-empty-count-break.txt`.

## Neighbour and static checks

- Relevant frontend Node suites:

```text
node --import tsx --test "lib/automation/**/*.test.ts" "lib/automation/**/*.test.tsx" "lib/platform/**/*.test.ts" "lib/platform/**/*.test.tsx"
# tests 1175
# pass 1175
# fail 0
```

- Scoped TypeScript:

```text
node node_modules/typescript/bin/tsc --noEmit -p C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\workflows-schedules\_evidence\resume-2026-12-15\tsconfig.mine.json
exit 0
```

- Scoped ESLint: exit `0`, no output, on `page.tsx`, `ApprovalsInbox.tsx`, `approvals.ts`, and the screen test.
- Dead controls: `No dead controls. 2 files scanned.`
- Browser harness syntax: all four `node --check` commands exited `0` with no output.
- Full repository TypeScript remains red in unrelated existing LeaveTypes, Intelligence Center and Signals files; this is not claimed as a green full-repository result.

## Real Chromium

DEV-only sentinels 99201/99202 and the documented older-items fixture were seeded. Laravel ran on 8010 and Next on 3050; both were started and stopped by this session.

The setup harness reported `RESULTS 14 pass, 0 fail`. Its real output included the workflow question, two older items, the approval decision, the clock-completed run, the Leave Requests link, and the role/tenant negative cases. Expected employee 403 requests were asserted; other browser problem arrays were empty.

The strict My approvals harness reported:

```text
RESULTS 5 pass, 0 fail
390 px: controls 6, small [], overflow false
section axe []
whole-page shell findings: landmark-banner-is-top-level, landmark-main-is-top-level
```

The dedicated desktop/mobile capture reported `RESULTS 2 pass, 0 fail`, section axe `[]`, mobile `small=[]`, and `overflow=false`.

The strict builder harness reported `RESULTS 4 pass, 0 fail` for approval and Talent at 1440 and 390 px. Drawer axe violations were `0`; drawer/page overflow was `false`; browser console/page/request problems were empty.

## Cleanup and safety

- `DB-RULES.md` confirms `202.47.117.220` is the strict dev `mysql` connection; db3/live is `128.199.17.97`. No db3/live connection, write, migration, or deployment was used.
- Cleanup order was followed: `older_items_fixture.php clean`, `sentinel_cleanup.php`, `sentinel_cleanup_graph_outbox.php`, `sentinel_remaining_check.php`.
- Real cleanup output: older fixture ids left `0`; `left_behind: []`; graph outbox sentinel rows `49 -> 0`; other organisations `2877 -> 2877`; final sentinel rows `[]`; tokens `0`; automations `0`; runs `0`; heartbeat rows `0`.
- Ports `8010` and `3050` were checked after stopping the two session-owned servers and had no listeners.

## Not changed / not verified

- The Impeccable executable/detector and critique-storage snapshot were not available, so no saved Impeccable snapshot or deterministic detector result is claimed.
- Shared shell axe findings and WS-081 shared drawer close control were recorded and left for their owning scope.
- No deployment, push, PR, db3 write, migration, email, SMS, or external message was performed.
