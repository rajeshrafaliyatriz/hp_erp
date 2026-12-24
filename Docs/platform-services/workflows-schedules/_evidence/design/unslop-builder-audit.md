# Card 4 Unslop audit — workflow builder approval and Talent steps

Date: 2026-12-18

## Direction

- Product: G2G ERP helps HR and department leaders define work that starts itself and keeps a human in the loop when a decision is needed
- Character: calm, exact, operational
- World: a quiet operations desk where a person sets rules and the system carries them out
- Moments: the approval question and the plain sentence that explains an onboarding run
- Signature: every important choice is read back in the product's own words

## Reality checked

The real Next screen was opened in Chromium as the seeded DEV administrator at 1440 px and 390 px. The approval drawer and the Talent onboarding drawer were inspected before and after the copy pass. The strict browser command and output are recorded in `card4-unslop-20261218.md`.

Screenshots:

- Approval before: `unslop-builder-before-approval-1440-1440.png`, `unslop-builder-before-approval-390-390.png`
- Talent card before: `unslop-builder-before-talent-card-1440-1440.png`, `unslop-builder-before-talent-card-390-390.png`
- Talent drawer before: `unslop-builder-before-talent-1440-1440.png`, `unslop-builder-before-talent-390-390.png`
- Approval after: `unslop-builder-after-approval-1440-1440.png`, `unslop-builder-after-approval-390-390.png`
- Talent card after: `unslop-builder-after-talent-card-1440-1440.png`, `unslop-builder-after-talent-card-390-390.png`
- Talent drawer after: `unslop-builder-after-talent-1440-1440.png`, `unslop-builder-after-talent-390-390.png`

## Signs review

| Pass | Finding in the checked screens | Decision |
| --- | --- | --- |
| Surfaces and color | Neutral drawer, card and border ramp; one blue primary action; no hue gradient, glow, colored shadow or blob | Kept |
| Type | Sentence case, readable weights, clear primary/secondary/muted hierarchy; no tracked uppercase labels or italic emphasis | Kept |
| Icons | Lucide line icons are consistent; the three small radio inputs sit inside 48 px cards and the shared 16 px drawer Close X is the documented WS-081 exception | Kept; no Card 9c change |
| Spacing | Sections and fields follow the existing 4 px rhythm; desktop and mobile have no horizontal overflow | Kept |
| Copy | Template metadata used two label fragments with two colons and a trailing period: `Suits: ... . Reaches: ... .` | Fixed as WS-084 |
| Components | Approval fields have visible labels and the Talent step has no unnecessary empty parameter panel | Kept |
| Layout | The right drawer keeps the product page visible behind it; mobile content stacks and the footer remains usable | Kept |
| Details | Approval exposes the correct five fields; `Who decides` offers only the server-accepted words through `restrictWords`; Talent has zero parameter fields | Kept |
| Visuals | No decorative AI imagery, glossy objects, gradients or filler visuals in these app drawers | Kept |
| Motion | Only ordinary color transitions and purposeful save/loading feedback were present; no looping or bouncy motion | Kept |
| Template look | The workflow cards use product-specific names, facts and scopes; no generic marketing claims or badges | Kept |

## Finding and smallest fix

WS-084 (Low, fixed): in `components/domain/automation/builder/starting-choices.tsx`, the small metadata line under every ready-made workflow card said `Suits: ... . Reaches: ... .`. On the Talent card this read as two clipped labels rather than one useful sentence and added a trailing period to short UI copy. It now reads `For HR and recruiters · Reaches the whole organisation` (the values remain server-provided).

No behavior, API payload, server rule, tenant boundary, approval target, Talent action, or state transition changed. The approval `Who decides` choices and the Talent step's zero-parameter shape were deliberately left intact.

## Unslop passes

- Spacing: inspected first; no change was justified by the rendered evidence
- Color: kept the existing neutral ramp and single accent
- Icons: kept the existing Lucide set and the documented shared-control exceptions
- Copy: shortened the template metadata to one compact, sentence-case line
- Type, layout, details, visuals and motion: inspected after the copy decision; no speculative changes

Part of Unslop by Damir Sokolovsky ([@heydamir.design](https://x.com/heydamir.design)), CC BY 4.0.
