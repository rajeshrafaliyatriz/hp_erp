# Unslop audit: My approvals

Date: 18 December 2026

## Direction

- Product: My approvals shows one person's pending workflow questions and older requests that need attention
- Character: calm, exact, operational
- World: a quiet work queue, with the question card carrying the attention
- Moments: the workflow question with its reason field, and the caution banner when older rows are unavailable
- Signature: older requests are visibly read-only and use `Open to decide`, while workflow questions use `Approve` and `Reject`

## Evidence

The baseline and after states were rendered in real Chromium at 1440 px and 390 px by `wf_card3_unslop_before.cjs`. Every state assertion threw on mismatch. The eight baseline screenshots are:

- `_evidence/design/unslop-my-approvals-before-list-1440.png`
- `_evidence/design/unslop-my-approvals-before-list-390.png`
- `_evidence/design/unslop-my-approvals-before-empty-1440.png`
- `_evidence/design/unslop-my-approvals-before-empty-390.png`
- `_evidence/design/unslop-my-approvals-before-older-unavailable-1440.png`
- `_evidence/design/unslop-my-approvals-before-older-unavailable-390.png`
- `_evidence/design/unslop-my-approvals-before-decision-reason-1440.png`
- `_evidence/design/unslop-my-approvals-before-decision-reason-390.png`

The matching after screenshots use the same names with `after` in place of `before`.

## Audit table

| Area | Severity | Evidence | Finding / decision | Status |
|---|---|---|---|---|
| Surfaces and color | None | Baseline list and caution screenshots | No gradient, glow, colored shadow, blob, neon border, or competing accent was found in this screen. Existing neutral surfaces and the semantic caution border are deliberate. | Declined: no change |
| Icons | None | Baseline list screenshots | The screen uses the existing Lucide refresh icon; no emoji or decorative icon label is present. | Declined: no change |
| Spacing | None | Baseline 390 screenshots; strict mobile result `small=[]`, `overflow=false` | Cards share one padding and gap rhythm. No arbitrary spacing sign was evidenced by the screen. | Declined: no change |
| Copy | Medium | `unslop-my-approvals-before-list-1440.png`, `unslop-my-approvals-before-list-390.png`; `app/platform-services/my-approvals/page.tsx:19` before the change | The intro was an explanatory paragraph: three lines on desktop and five on mobile. It delayed the actual queue and repeated the older-screen distinction. | Fixed: one concise sentence at `page.tsx:19` |
| Type | None | All baseline screenshots | The existing scale uses primary heading, secondary body, and muted metadata without heavy or tracked display type. | Declined: no change |
| Layout | None | Baseline list, empty, and unavailable screenshots | The app shell and content remain fluid; the question and older-item cards read in one vertical queue on mobile. | Declined: no change |
| Details | None | Baseline decision and unavailable screenshots | Nested card/control radii, the reason field, the caution banner, and the `Open to decide` link are purposeful product states, not generic decoration. | Declined: no change |
| Visuals | None | All baseline screenshots | This is an application queue, not a landing page; no generated visual or decorative filler is appropriate. | Declined: no change |
| Motion | None | Strict Chromium pass with no console or request errors | No looping, bouncy, or decorative motion was found in the tested screen states. | Declined: no change |
| Template check | None | Before/after list comparison | The workflow-versus-older-item distinction and the `Open to decide` signature make the screen specific to this product. | Declined: no change |

## Fix proof

1. A strict DOM test was added first in `lib/platform/my-approvals-screen.test.tsx:72-76`. Against the old paragraph it failed with `18 pass, 1 fail` and showed the old text as the actual value.
2. The smallest change replaced only the intro copy in `app/platform-services/my-approvals/page.tsx:19`; behavior, rights, API calls, and ordering were unchanged.
3. The targeted suite then passed: `19 tests, 19 pass, 0 fail`.
4. The copy was deliberately broken after the green run (`Workflow questions are answered here`), and the same strict suite went red: `19 tests, 18 pass, 1 fail`. The exact sentence was the failed assertion. The intended copy was restored and the suite returned to `19 tests, 19 pass, 0 fail`.

## Gate results

- Relevant frontend Node suites: `996 tests, 996 pass, 0 fail`.
- ESLint on the three screen/library files and screen test: exit 0, no output.
- `node scripts/dead-controls.mjs app/platform-services/my-approvals/page.tsx components/domain/automation/approvals/ApprovalsInbox.tsx`: `No dead controls. 2 files scanned.`
- Full `tsc --noEmit -p .` still reports unrelated existing errors in LeaveTypes, Intelligence Center, and Signals; it reports no error in the four changed files.
- Real Chromium after pass: `RESULTS 8 pass, 0 fail`; all eight contexts had empty `console`, `page`, and `requests` problem arrays. Scoped axe returned zero violations in each page section. At 390 px every checked control was at least 40 px and `overflow=false`.
- No frontend mutation ID was added: the only application change is user-facing copy; no logic, rights, API, or state transition changed.
- DEV sentinel cleanup completed in the required order. The final scan checked 490 tables and found `rows still belonging to 99201/99202: []`, `tokens ...: 0`, `automations ...: 0`, and `runs: 0`.
