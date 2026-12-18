# Card 5 — Impeccable audit of My approvals and workflow builder

Date: 2026-12-18

## Method and scope

The local Impeccable `SKILL.md`, `critique.md`, `critique-rubric.md`, `audit.md`, `polish.md`, and `craft-floor.md` were read completely. The bundled launcher and detector were attempted but are absent from `C:\Users\MILAN\.claude\skills\impeccable\scripts\`; therefore this is a degraded single-context audit. No sub-agent tool was exposed. The source review and real Chromium evidence remain usable; no Impeccable snapshot was written.

The audited surfaces are:

- My approvals: `app/platform-services/my-approvals/page.tsx` and `components/domain/automation/approvals/ApprovalsInbox.tsx`.
- Workflow builder: approval step and Talent onboarding step under `components/domain/automation/builder/`.
- Supporting contract/test: `lib/platform/approvals.ts` and `lib/platform/my-approvals-screen.test.tsx`.

Direction: a calm, exact, operational work queue; the active workflow question carries attention, while older requests remain visibly read-only and point to their own screen. The builder should explain the decision and onboarding action in the product's own words without decorative filler.

## Audit table

| Area | Severity | Evidence | Finding / decision | Status |
|---|---|---|---|---|
| My approvals empty state | Low | Card 5 before/after 390 px screenshots; strict DOM assertion | `0 requests are waiting for you` repeated the empty-state message and added no information. The count is now omitted when `items.length === 0`. | Fixed as WS-085 |
| My approvals workflow question | None | Real Chromium desktop/mobile; source and screen tests | The question has a clear title, reason label, server-supplied context, and `Approve`/`Reject`; required rejection reason is explained before submission. | Declined: no change |
| Older approval items | None | Real Chromium list and link assertions | Older items have no answer buttons, say where the decision belongs, and use a real `Open to decide` link. | Declined: no change |
| Loading, refusal and partial-list states | None | Source, Node tests, and strict Chromium role/tenant checks | Loading, connection failure, 403, older-list-unavailable and empty states use plain sentences and preserve the known part of the list. | Declined: no change |
| Approval builder | None | 1440/390 screenshots, strict browser assertions, scoped axe | The five fields are labelled, accepted `Who decides` choices are limited to server words, and controls remain usable at mobile width. | Declined: no change |
| Talent onboarding step | None | 1440/390 screenshots and strict browser assertions | The step has no unnecessary parameter form and explains when onboarding starts in one plain sentence. | Declined: no change |
| Shared shell landmarks | Moderate | Whole-page axe output; section-scoped axe is empty | `landmark-banner-is-top-level` and `landmark-main-is-top-level` are outside the owned page section and belong to shared shell code. | Recorded: not changed |
| Shared drawer close control | Low | Existing WS-081 register item; 390 px builder screenshots | The shared drawer close target is 16 px. Cancel and Escape remain available; changing `components/ui/sheet.tsx` is outside Card 5. | Recorded: not changed; Card 9c |

## Manual critique assessment

The implementation feels product-specific rather than category-interchangeable: the distinction between workflow questions and older engine requests, the `Open to decide` hand-off, and the server-owned approval vocabulary make the screens recognizable as G2G ERP operations tooling.

| # | Nielsen heuristic | Score | Key issue / next point |
|---|---|---:|---|
| 1 | Visibility of System Status | 3 | Loading, refusal and decision feedback are visible; a future success-state review could make timing more explicit. |
| 2 | Match System / Real World | 4 | Approval, reason, older request and onboarding language is plain and task-shaped. |
| 3 | User Control and Freedom | 3 | Refresh, Cancel and Escape are available; answered approvals intentionally have no undo in this surface. |
| 4 | Consistency and Standards | 4 | Shared buttons, labels, drawers and link patterns are used consistently. |
| 5 | Error Prevention | 4 | Required rejection reasons are blocked before the request is sent. |
| 6 | Recognition Rather Than Recall | 4 | Context, destination links and field explanations remain visible at the decision point. |
| 7 | Flexibility and Efficiency | 3 | Keyboard flow and direct links work; no power-user shortcuts or bulk decision path were found. |
| 8 | Aesthetic and Minimalist Design | 3 | The owned content is quiet and focused; shared shell landmarks and the 16 px drawer close remain exceptions. |
| 9 | Error Recovery | 4 | Errors preserve the question and use server sentences with a retry path where appropriate. |
| 10 | Help and Documentation | 2 | Inline explanations exist, but there is no contextual help system on these screens. |
| **Total** |  | **34/40** | **Good; one low finding fixed, shared-shell exceptions recorded.** |

Cognitive-load review found one initial failure in the empty state: the duplicate zero-count line competed with the actual empty-state sentence. After WS-085, the primary queue has one clear empty-state message, grouped cards, progressive disclosure in the builder, and no decision point with more than four visible primary choices.

Personas checked manually:

- Alex, the power user: can refresh, tab through the reason and decision controls, and follow older-item links without opening a second decision modal. No bulk approval shortcut was found.
- Sam, the keyboard and screen-reader user: headings, labels, live messages, named buttons, and section-scoped axe checks are present. The shared drawer close target remains the documented WS-081 exception.
- Casey, the mobile user: 390 px section controls are at least 40 px, no section overflow was found, and the decision controls remain reachable in the drawer footer.

## Detector and browser assessment

The deterministic Impeccable detector was unavailable because its launcher directory does not exist. Real Chromium was available and supplied the rendered evidence:

- My approvals strict scoped pass: `RESULTS 5 pass, 0 fail`; section axe `[]`; 390 px controls `6`, `small=[]`, `overflow=false`; browser problems empty except the expected employee 403 asserted by the harness.
- My approvals full desktop/mobile capture: `RESULTS 2 pass, 0 fail`; section axe `[]`; desktop and mobile screenshots saved.
- Builder strict pass: `RESULTS 4 pass, 0 fail`; approval and Talent at 1440 and 390 px; drawer axe `0`; drawer/page overflow `false`; console/page/request problems empty.
- Whole-page axe recorded the two shell findings above; both were outside `section[aria-label="My approvals"]`.

## Before and after visual evidence

The Card 5 empty-state before image visibly shows `0 requests are waiting for you` above `Nothing is waiting for you.` The matching after image removes only the redundant count. The builder and My approvals after captures are under `impeccable-card5-builder/` and `impeccable-card5-my-approvals/`. Existing Card 5 baseline and after captures are under `unslop-my-approvals-card5-before-*`, `unslop-my-approvals-card5-after-*`, and `unslop-builder-card5-after-*`.

## Polish decision

The narrow fix was kept. No redesign, new copy claims, shell edit, shared primitive edit, animation, decorative asset, or speculative spacing change was justified by the rendered evidence. The current source diff contains only the empty-state condition and its strict assertion.
