# Capability Intelligence — design skills: what was chosen, why, and where it was applied

**Written:** 2026-12-04 · **Status:** evaluation done, **not yet installed** (step SU3). This file is updated at SU3 (install + audit-only run) and at every UX step.

## 1. Evaluation (files read before any install)

| Skill | Source / licence | What I read | Verdict |
|---|---|---|---|
| **Unslop** (owner's mandatory choice) | https://github.com/heydamir/unslop · CC BY 4.0 (credit Damir Sokolovsky, link the repo) · Claude Code plugin; also Codex/Antigravity | README, `plugin.json`, `marketplace.json`, the full `SKILL.md` (32 KB), `references/tokens.md`, and both optional scripts `snapshot.mjs`, `story.mjs` | **Install.** `SKILL.md` has **no shell-injection directives** (the skills.sh warning is a false positive on the literal text `!!` in a copy rule). The scripts only fetch one page into an HTML file / render a video with Playwright + ffmpeg and delete only their own temp frames — we will not run them. The skill **audits, proposes a direction and waits for the user's answer before editing**, says to **keep a project's own tokens when they are good**, uses a 4px grid and nine ordered passes (spacing → colour → icons → copy → type → layout → details → visuals → motion), and has a "polish mode" for already-designed screens. Its direction lines ban words like clean/modern/sleek. |
| **Vercel web-design-guidelines** | https://github.com/vercel-labs/agent-skills `skills/web-design-guidelines` | `SKILL.md` (rules are bundled in `references/command.md`, pinned to an upstream commit with a SHA-256; "do not fetch rules from the network") | **Install.** Terse `file:line` review against 100+ accessibility/UX rules; complements Unslop (visual) with a rule checker; no network at run time. |
| Anthropic **frontend-design** | https://github.com/anthropics/claude-plugins-official `plugins/frontend-design` | first 1,800 characters of `SKILL.md` | **Skip.** It instructs "take aesthetic risk … distinctive point of view" — the opposite of the owner's rule "consistent with our existing product design system"; overlaps Unslop. |
| AccessLint, Bencium UX, UX-heuristics, ui-ux-pro-max (from listicles) | third-party | not read | **Not installed.** Accessibility is covered by Vercel's rules + an automated axe scan (a tool, not a skill). |
| axe-core + Playwright | `axe-core` already in `g2gv0/node_modules`; Playwright + Chromium under `D:/dev/.cache` | `D:\dev\agentic-crm-research\scripts\browser\s15-axe390.cjs` (axe at 390px as a session user) | **Use, nothing to install.** Copy `s15-axe390.cjs`, `s15-widths.cjs`, `s15-shot.cjs`; change base URL to `localhost:3001`. |

`deep-research` (account skill, synced to `~/.claude/skills/synced/…/deep-research`): coordinator + researcher + report-writer sub-agents; writes `research_notes/` and `reports/`; used in SU4.

## 2. The product's own design rules that every pass must respect
From `g2gv0/docs/frontend/design-system-strategy.md`: shadcn/ui first; **never edit `components/ui/*.tsx`**; colours only through `hsl(var(--token))`; variants through CVA; named exports; no hard-coded colours or inline styles for static values; domain components in their own layer. Unslop "keeps a project's own tokens when they are good", so each Unslop run is told these rules first and runs in **polish mode** unless the audit says "heavy slop".
Known design debt to look at first: `cm-capability-health.tsx` and `cm-command-center-view.tsx` use hard-coded `text-orange-500`/`text-emerald-500`, 10px upper-case tracked labels, `rounded-[24px]`, `backdrop-blur`, tinted header bars (Unslop slop signs); white text on `--success`/`--warning` is only 2.3:1 / 2.1:1 (`globals.css`) — measure with the repo's contrast script, never assume a token swap passes.

## 3. How each UX step runs
1. Extract a props-only view + a small rendered test (most target files have no tests: `cm-development-career.tsx` 2,885 lines, `cm-certifications.tsx` 2,022, `cm-competency-library.tsx` 1,734, `cm-framework-mapping.tsx` 1,578). 2. Screenshot "before" at 390 / 768 / 1280 px. 3. `/unslop <screen>` — audit + direction, **stop and show the owner**. 4. After the owner's OK: the nine passes. 5. Vercel guidelines review (`file:line`). 6. axe at 3 widths + keyboard-only pass. 7. "After" screenshots; record in this file.

## 4. Install record (SU3, 2026-12-04)
| Item | Result |
|---|---|
| Method | the `claude` CLI is not on this PC's PATH → `git clone --depth 1` of each repo into a fresh empty scratch folder (`…\scratchpad\unslop-clone`, `…\agent-skills-clone` sparse), review, then copy into `C:\Users\MILAN\.claude\skills\` |
| Unslop | commit `620163eedb3529d9cd23a3994ed8d287d06f760d`; installed at `~\.claude\skills\unslop\` (SKILL.md, references/*, scripts/*; the Codex-only `agents/openai.yaml` was left out). Text files byte-identical to the ones reviewed before install (32,059 / 8,271 / 25,484 / 1,170 bytes) |
| Vercel web-design-guidelines | commit `5a37a6329fbad3666c3207392a6a7c0110e92efb` (sparse, `skills/web-design-guidelines` only); installed at `~\.claude\skills\web-design-guidelines\`. `references/command.md` SHA-256 = `d246b026f4f29b5823a9cc857f9edf3d2507002e055e32040cadeaf3b38e0234` = the pinned value |
| Line endings | the clones had CRLF because this PC's git has `core.autocrlf=true` (236 CR in a 236-line SKILL.md; the hash only matched after removing CRs). Text files were copied with CRs removed so the installed files are the upstream LF bytes |
| Loaded in this session | yes — both skills answered `/unslop` and `/web-design-guidelines` without a restart |
| Security notes | no shell-injection directives in any Markdown (re-scanned in the clone); scripts only fetch one page / render a video and remove their own temp frames; we do not run them |
| Uninstall | delete the two folders; nothing else was changed |
| Licence | Unslop is CC BY 4.0 — keep the credit "unslop by Damir Sokolovsky (@heydamir)" and the repo link in any copy |

**Rule conflict to remember.** Vercel's guidelines say "Title Case for headings/buttons"; Unslop says **sentence case everywhere**. The owner made Unslop mandatory, and the product already mixes both, so sentence case wins; the Vercel casing rule is recorded here as a deliberate deviation and is skipped in every review.

## 5. SU3 smoke test: `/unslop` audit-only on the Dashboard (source audit, **no screenshot yet** — re-checked against the real screen at SU7)

Files: `cm-command-center-view.tsx` (V), `cm-capability-health.tsx` (H), `cm-command-center.tsx` (C). **No file was edited.**

**Verdict: light slop → polish mode.** The screen already uses the product's own tokens, one icon set (lucide), no emoji, no gradients, no glows, no AI copy. Keep: palette (background `hsl(210 40% 98%)`, primary `hsl(221 83% 53%)`, dark theme), Geist Sans/Mono, the order of sections (filters → capability health → counters → rings → queues/activity/actions → calendar). The signs below are the redline list. The Capability Health block is being **redesigned** (DA2), so its polish waits for that.

| # | Sign (Unslop group) | Where | Fix when approved |
|---|---|---|---|
| 1 | Glass cards: `bg-card/90 backdrop-blur-2xl border-primary/10 rounded-2xl / rounded-[24px] shadow-sm` on every card (blur with nothing behind it) — *Surfaces* | V:286, 311, 349, 382, 414, 435 · H:37 | plain raised surface + hairline |
| 2 | Blue-tinted header bars `bg-primary/5` + `border-primary/5` | V:350, 383, 415 · H:39, 247 | neutral header, hairline only |
| 3 | Coloured shadow on the primary button `shadow-md shadow-primary/20` | V:190 | no shadow |
| 4 | Hard-coded palette instead of tokens (design-system rule 2): `text-orange-500`, `text-emerald-500`, `text-emerald-600`, `border-orange-500/30 bg-orange-500/5` | V:44, 46, 211 · H:110, 163, 175-178, 218, 263, 272 | `--warning` / `--success` / `--destructive` through `hsl(var(--token))`, toned to sit in the ramp. **Contrast (computed by hand, to be confirmed by axe): orange-500 on white ≈ 2.8:1, emerald-500 ≈ 2.5:1, emerald-600 ≈ 3.8:1** — all below 4.5:1 for small text |
| 5 | Accent used everywhere, so nothing stands out: tinted icon circles on 6 tiles, avatars, calendar icon, 12 blue links, hover tints | V:287, 394, 437, 294, 334, 409, 424-426 | accent only on the primary action, the selection and the one number that matters |
| 6 | Ring colours carry no meaning (primary / emerald / primary / orange) | V:42-47 | one accent for the lead ring or neutral steps |
| 7 | Uppercase, tracked, bold 10px labels — *Type* | V:291 · H:106, 202 | sentence case, normal tracking, ≥ 12px |
| 8 | Weight 700 almost everywhere (`font-bold` on h1, buttons, numbers, links, titles) | V:187, 190, 252, 290, 319, 324, 327, 351, 372, 384, 399, 409, 416, 427, 441, 463 · H:41, 114, 181, 262, 278 | 400/500 (600 at most), hierarchy by size and colour |
| 9 | Off-scale sizes below 12px: `text-[10px]`, `text-[11px]` | V:136, 201, 291, 296, 336, 400 · H:106, 116, 202, 249, 265 | the type scale; ≥ 12px |
| 10 | No tabular figures on any number (0 uses in all three files) | V:290, 327, 372, 444 · H:113, 214-218, 263 | `tabular-nums` |
| 11 | Title Case labels ("Work Queues", "Recent Activity", "Quick Actions", "View Calendar", "Create New") | V:191, 351, 384, 416, 441, 465 | sentence case |
| 12 | Same decorative icon-in-a-circle on every counter and queue row; Plus with `stroke-[3]`; icon sizes 14/16/20/24 — *Icons* | V:287-289, 363-365, 191 | drop the circles, one size and stroke |
| 13 | Equal-weight card grids = template look: 6 identical counters, 4 identical rings, 3 equal cards — *Details/Layout* | V:282, 306, 347 | vary sizes; one main element (DA2) |
| 14 | Sibling cards with different padding (tiles `p-4`, rings `p-5`, lower cards `p-2`/`p-5`) and an extra `mt-2` before the calendar bar; off-grid `py-2.5` — *Spacing* | V:286, 311, 353, 391, 418, 435, 211 | one padding per row, 4px scale |
| 15 | Radius off the token (`--radius: 0.5rem`): `rounded-[24px]` ×6 plus 2xl/xl/lg/full, no nested maths — *Details* | V:349, 382, 414, 479, 487 and the cards above | radius by size, nested radius |
| 16 | Pill tag "Whole institute" `rounded-full bg-muted/60 text-[10px]` | V:136 | quiet text |
| 17 | `transition-all` and a hover shadow lift on counters and action buttons — *Motion* | V:286, 424 | `transition-colors`, no lift |
| 18 | "View all" ×6, "View details" ×4, "View all activity": same words, 11 links; "Opens the screen that does it" — *Copy* | V:294, 334, 409, 195 | one specific label each ("Open competencies") |
| 19 | The six actions appear twice (the "Create New" menu and the Quick Actions card) | V:196, 419 | keep one |
| 20 | Straight quotes/apostrophes in interface text | V:123, 262 · H:70 | curly |

**Direction (five lines — derived from the product, shown for the owner's OK at UX1):**
- **Product.** A capability dashboard for HR admins and managers: for each role and Center it shows who meets the skills the job needs, how much of that is verified, and what to do next.
- **Character.** Calm, exact, plainspoken.
- **World.** A skills register: ledger lines, a ruler's tick marks, a workshop wall chart. Surfaces stay the product's own cool-neutral ramp and Geist; the accent stays the product blue.
- **Moments.** (1) The readiness figure with its trust bar — verified · self-rated · not rated — as the one drawn element; (2) the by-Center / by-role strip where each shade means exactly one state. Everything else is quiet text and hairlines.
- **Signature.** A five-tick level scale (the 1–5 scale of DEC4) showing target against current wherever a level appears, starting with "where the gaps are".
**Template check.** Swap the product name and the six counters would fit any HR tool; the readiness + trust + next-action block (DA2) and the level ticks are what make it this product's.
**Questions for the owner (asked at DA1, with mock-ups):** keep all six definition counters above the fold or fold them into one "definitions" strip? Keep the "Create New" menu or the Quick Actions card (they duplicate each other)?

## 5b. SU3 smoke test: `/web-design-guidelines` on the same three files (terse `file:line`, baseline for UX1)

**cm-command-center-view.tsx**
- 294, 334, 357, 409, 420, 460 — navigation done with `<button>`+`router.push` → should be `<a>`/`<Link>` (Cmd/Ctrl-click, middle-click); same pattern in H:181, 225, 276
- 294, 334 (and H:181, 276) — 10–12px text buttons with no padding: hit area < 24×24 (WCAG 2.5.8)
- 294 (×6), 334 (×4) — repeated accessible names "View all"/"View details" → unique `aria-label` ("View all competencies")
- 213, 294, 334, 357, 409, 420 — raw `<button>` without `focus-visible:ring-*` (only the global `outline-ring/50`); verify in the browser
- 313 — hand-drawn ring `<svg>` not `aria-hidden` (the % text carries the meaning); lucide icons are fine (`aria-hidden` is added by default, `lucide-react/dist/esm/Icon.mjs:36`)
- 351, 384, 416 — `<h3>` straight under the `<h1>`/after an `<h2>` → heading level skip, use `<h2>`
- 286, 424 — `transition-all` (anti-pattern) → list properties
- 290, 327, 372, 444 — numbers without `tabular-nums`
- 262, 123 — straight `'` → `’`
- 366-369, 397-403 — flex children without `min-w-0`/`truncate`/`break-words` (long queue labels, user names)
- 191, 294, 334 — vague labels ("Create New", "View all", "View details") → specific
- skipped by decision: "Title Case for headings/buttons" (conflicts with Unslop's sentence case)
**cm-capability-health.tsx**
- 198-237 — tabular comparison built from a `<div>` grid → semantic `<table>` with `<th scope>`
- 113, 214-218 — number columns without `tabular-nums`
- 162 — date hand-formatted with `.slice(0, 10)` → `Intl.DateTimeFormat`
- 262 — gap names without `min-w-0`/`break-words`
- 70 — straight `"` around All
- 272 — `text-emerald-600` at 11px ≈ 3.8:1
**cm-command-center.tsx**
- 19 — filter state in `useState`, not in the URL: filters are not shareable or back-button safe (Navigation & State)
**Pass:** no `outline-none`, no zoom lock, no `onPaste`, no `autoFocus`; `role="status"` on the notice; `aria-label` on every Select; `aria-pressed` on the Center rows; `<ul>/<li>` for notices and gaps; loading, empty and error states exist; no images.

## 6. Applied where (filled per UX step)
| Step | Screen | Audit | Direction (5 lines) | Owner OK | Passes | Before/after | axe |
|---|---|---|---|---|---|---|---|
| UX1 | Dashboard (admin + employee) | — | — | — | — | — | — |
| UX2 | Competency Library, drawer, Taxonomy | — | — | — | — | — | — |
| UX3 | Competency Framework | — | — | — | — | — | — |
| UX4 | Employee Profiles + card | — | — | — | — | — | — |
| UX5 | Certifications + My Certifications | — | — | — | — | — | — |
| UX6 | Plans & Paths | — | — | — | — | — | — |
