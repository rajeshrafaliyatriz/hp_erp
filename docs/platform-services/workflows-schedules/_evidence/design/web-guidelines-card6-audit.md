# Card 6 — Web Interface Guidelines audit

Date: 2026-12-18

Rules source: local `C:\Users\MILAN\.claude\skills\web-design-guidelines\references\command.md`, read completely. No network copy was used.

## File-by-file review

| File | Review result | Evidence / status |
|---|---|---|
| `g2gv0/app/platform-services/my-approvals/page.tsx` | Pass | Hierarchical `h1`, concise active-voice copy, and the page delegates the actionable list to the labelled section. Verified in source. |
| `g2gv0/components/domain/automation/approvals/ApprovalsInbox.tsx` | Pass | Semantic section, `aria-busy`, `aria-live`, labelled action buttons, and real `Link` navigation for read-only older items. Verified in source and Chromium. |
| `g2gv0/lib/platform/approvals.ts` | Pass | Client data contract only; no rendered controls or navigation. Verified in source. |
| `g2gv0/components/domain/automation/builder/conditions-section.tsx` | Fixed WS-086 | The programmatic validation target `wfb-conditions` keeps `tabIndex={-1}` and now has `focus-visible:ring-2 focus-visible:ring-ring`. |
| `g2gv0/components/domain/automation/builder/step-card.tsx` | Fixed WS-086 | The programmatic step-condition target `wfb-step-0-when` keeps `tabIndex={-1}` and now has `focus-visible:ring-2 focus-visible:ring-ring`; step and kept-detail containers already had the replacement. |
| `g2gv0/components/domain/automation/builder/conditions-editor.tsx` | Pass | Real labels/fieldset groups, typed controls, paste is not blocked, and checkbox focus replacement. Verified in source. |
| `g2gv0/components/domain/automation/builder/fields.tsx` | Pass | Semantic labels, inline `role=alert` errors, and labelled field-group focus replacement. Verified in source. |
| `g2gv0/components/domain/automation/builder/choice-picker.tsx` | Pass | Keyboard combobox/listbox roles, search label, retry button, overscroll containment, and visible focus states. Verified in source. |
| `g2gv0/components/domain/automation/builder/param-field.tsx` | Pass | Correct input types, names, autocomplete, spellcheck handling for paths, clickable labels, and touch-sized insertion buttons. Verified in source. |
| `g2gv0/components/domain/automation/builder/builder-form.tsx` | Pass | Read-order sections use semantic fields and the existing labelled `Field` primitive. Verified in source and builder Chromium pass. |
| `g2gv0/components/domain/automation/builder/steps-section.tsx` | Pass | Ordered list, real buttons, keyboard return focus, and touch-sized add control. Verified in source and builder Chromium pass. |
| `g2gv0/components/domain/automation/builder/AutomationBuilder.tsx` and `lib/automation/builder/errors.ts` | Pass | Error routing resolves `ids.conditions` and `ids.stepWhen`, then focuses and scrolls the selected target. WS-086 supplies the missing visible replacement on those two targets. Verified in source. |

## Findings

### WS-086 — validation focus targets lacked a visible replacement — fixed

`conditions-section.tsx:27` and `step-card.tsx:119` used `tabIndex={-1}` with `outline-none`. The error-focus router can focus both targets. The smallest fix added `focus-visible:ring-2 focus-visible:ring-ring` to both elements. The strict test, purposeful break, restore, and browser evidence are recorded in `card6-web-design-guidelines-20261218.md`.

### Shell findings — recorded, not fixed in Card 6

Real Chromium whole-page axe output reported the two moderate shell findings below. Both were outside `section[aria-label="My approvals"]`, whose scoped axe result was empty:

- `landmark-banner-is-top-level`
- `landmark-main-is-top-level`

They belong to the application shell and are outside this card's owned files.

## Browser screenshots

Current Card 6 screenshots are under `_evidence/design/`:

- `web-guidelines-card6-my-approvals/` — strict list at 1440 and 390 px plus the strict empty/access-denied states.
- `web-guidelines-card6-builder-strict/` — approval drawer and Talent step at 1440 and 390 px.
