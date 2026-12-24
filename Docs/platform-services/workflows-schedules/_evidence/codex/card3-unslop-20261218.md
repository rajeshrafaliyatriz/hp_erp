# Card 3 — Unslop pass on My approvals

Date: 18 December 2026

## Scope

Read completely before the pass:

- `C:\Users\MILAN\.claude\skills\unslop\SKILL.md` (236 lines)
- its `references/signs.md`
- `app/platform-services/my-approvals/page.tsx`
- `components/domain/automation/approvals/ApprovalsInbox.tsx`
- `lib/platform/approvals.ts`
- `lib/platform/my-approvals-screen.test.tsx`
- handover Card 3 and progress sections 14.12 and 14.13

The frontend change is intentionally limited to the page intro copy. No behavior, rights, API, ordering, answer controls, or older-item read-only rule changed.

## Baseline reality

DEV-only sentinel organisations 99201 and 99202 were seeded with `sentinel_seed.php`; `older_items_fixture.php seed` wrote 2 leave types, 2 leave requests, 2 leave steps, 1 old platform approval step, and 4 leave permission rows. The browser used real Chromium, the real Laravel server on port 8010, the real Next server on port 3050, the real API, and the seeded MariaDB data.

Command:

```text
WF_WEB=http://localhost:3050 WF_SESSION=D:\dev\wf-card3-codex-session-20261218.json WF_SHOTS=...\_evidence\design node wf_card3_unslop_before.cjs
```

Result:

```text
RESULTS 8 pass, 0 fail
PROBLEMS {"hr1440":{"console":[],"page":[],"requests":[]},"hr390":{"console":[],"page":[],"requests":[]},"empty1440":{"console":[],"page":[],"requests":[]},"empty390":{"console":[],"page":[],"requests":[]},"unavailable1440":{"console":[],"page":[],"requests":[]},"unavailable390":{"console":[],"page":[],"requests":[]},"decision1440":{"console":[],"page":[],"requests":[]},"decision390":{"console":[],"page":[],"requests":[]}}
```

The controlled `older_unavailable` screenshot changed only the response flag in a browser route handler; the response was fetched from the real API first. The workflow question and seeded older rows remained real.

## Audit and direction

The five-line product direction and the full audit table are in `_evidence/design/unslop-my-approvals-audit.md`. One finding was evidenced and fixed: the old intro was a long explanatory paragraph (three lines at 1440 px and five at 390 px) at `page.tsx:19`. No other Unslop sign had screenshot evidence, so the other areas were explicitly declined with reasons rather than changed speculatively.

## Red, fix, green, break, restore

The new strict DOM test in `lib/platform/my-approvals-screen.test.tsx` first failed against the old copy:

```text
Expected ... Workflow questions are answered here; older requests open in their own screens
actual ... Everything that is waiting for your decision. A request from a workflow ...
Tests: 19, Pass: 18, Fail: 1
```

The smallest fix changed the one paragraph to:

```text
Workflow questions are answered here; older requests open in their own screens
```

Targeted green:

```text
1..19
# tests 19
# pass 19
# fail 0
```

After green, the copy was deliberately reduced to `Workflow questions are answered here`. The strict test went red with `# tests 19`, `# pass 18`, `# fail 1`; it showed the exact shortened value as the actual text. The intended copy was restored and the same targeted suite returned to `# tests 19`, `# pass 19`, `# fail 0`.

## Gate

- Before screenshots: 8 files under `_evidence/design/unslop-my-approvals-before-*.png`.
- After screenshots: 8 matching files under `_evidence/design/unslop-my-approvals-after-*.png`.
- Relevant Node suites: `# tests 996`, `# pass 996`, `# fail 0`.
- ESLint: exit 0, no output, on `page.tsx`, `ApprovalsInbox.tsx`, `approvals.ts`, and `my-approvals-screen.test.tsx`.
- Dead controls: `No dead controls. 2 files scanned.`
- TypeScript: full repo command reported only existing unrelated errors in LeaveTypes, Intelligence Center, and Signals; none named the four changed files.
- Browser: 1440 and 390 checks both passed for list, empty, older-unavailable, and reason states; section axe had zero violations; no console/page/request errors.
- Mutation: no new `FM-` id because the only app change is copy, not logic.
- Cleanup: `older_items_fixture.php clean` removed all 2+2+2+1+4 fixture rows; `sentinel_cleanup.php` reported no left-behind rows; graph cleanup deleted 49 sentinel outbox rows while other organisations stayed at 2877; final scan checked 490 tables and reported no sentinel rows, zero tokens, zero automations, and zero runs.

## Files

Frontend application/test files:

- `app/platform-services/my-approvals/page.tsx`
- `lib/platform/my-approvals-screen.test.tsx`

Evidence files:

- `_evidence/browser/wf_card3_unslop_before.cjs`
- `_evidence/design/unslop-my-approvals-audit.md`
- `_evidence/design/unslop-my-approvals-before-*.png`
- `_evidence/design/unslop-my-approvals-after-*.png`
