# What `unslop` and `impeccable` changed in Track B's design, 21 Dec 2026

Both skills were invoked before any design was written, and read again as a checklist against the finished source. Nothing below was seen in a browser: it is what the skills changed in what was BUILT, from source. The product's own design system wins over both (rule given to Track B), so wherever they disagreed with the tokens, the sidebar's tree rows or the Document Library's own look, the product won and the line below says so.

## What did not run

- `impeccable`'s launcher (`scripts/impeccable context`) is not installed on this machine: the skill folder has `SKILL.md`, `reference/`, `LICENSE`, `NOTICE.md` and no `scripts/`. Its own fallback was followed: say so, skip the context step, read `reference/craft-floor.md` before any UI edit and `reference/operate.md` for the surface. There is no `PRODUCT.md` or `DESIGN.md` in g2gv0, so the incumbent design is `app/globals.css` and `docs/frontend/design-tokens.md`.
- `unslop` asks the designer to stop after the audit and direction and wait for the user. A subagent has no user to wait for, so the direction below was written and used straight away.
- `unslop`'s image-generation and story-video steps were not used: it says app screens "almost never need generated images", and a help screen's one rich thing is the guide itself.

## The direction (unslop's five lines)

- **Product.** Short, one-journey guides for every screen of the platform, found by module or by search and read without leaving the page.
- **Character.** Plain, calm, exact.
- **World.** A handbook with index tabs: modules are the tabs, a guide is a page. So the surfaces stay neutral (the product's own tokens), and the one thing with colour in it is the page being read, a real PDF with real screenshots and flow diagrams written by Track C.
- **Moment.** The open guide: the only raised surface on the screen. Rail and list sit on the page background.
- **Signature.** Every guide says where it lives and where it leads: `Task management › My Tasks` on the row and in the reader's header, and one button on the reader, "Open this screen". Used on rows, header and sheet; nowhere else.

## What changed because of the skills

| Skill rule | What I did | Where |
|---|---|---|
| unslop: one bright element, quiet chrome; impeccable: cards are the lazy container, nested cards always wrong | Three panes, one raised: the reader. The module rail and the guide list have no box, no border and no shadow; the list is separated from the reader by space (and one hairline between list and reader below `xl`). The Document Library puts its panes in bordered `Surface` cards; that was considered and rejected before any of this was written | `help-guide-screen.tsx:178-230`, `guide-list.tsx` |
| unslop: active state is a small surface step with a hairline highlight; impeccable: no bar down one side of a rounded box | Selected row and selected module: `bg-primary/10` plus a full inset ring (`ring-1 ring-inset`) | `guide-list.tsx:68-69`, `module-nav.tsx:61-62` |
| impeccable: no kicker or eyebrow | None in anything Track B wrote. The one "Platform service" label above the title belongs to `ServiceShell`/`PlatformShell`, which every console shares; left alone | `app/platform-services/_components/ServiceShell.tsx` (not mine) |
| unslop: sentence case, no uppercase tracked labels; two weights, 600 at most | Group headings ("Start here", "How to"), field labels and the section titles are plain sentence case at 12-14 px, weights 400/500/600. The detail dialog's own `text-[11px] uppercase tracking-wide` labels were not copied into the Help guide tab | `guide-list.tsx:35`, `help-placement-fields.tsx` |
| unslop: counts and meta become quiet text, not pills | Module counts and "n/140" are `text-xs tabular-nums text-muted-foreground`. The only badge is "Draft", muted, shown to editors only | `module-nav.tsx:66`, `guide-list.tsx:74-79` |
| unslop: one accent, used rarely | `primary` is used for the selected row and module, links, and the single primary button. Yes/No, Add a guide, Edit are outline buttons | whole folder |
| unslop: copy says what it does, no greeting, no hype, no exclamation, short labels, no trailing period on short strings | "Open this screen", "Was this useful?", "Thanks, noted.", "No guide matches “x”". Empty states say the next step ("Try fewer words, or the name of a screen"). Placeholder keeps an example because the audience is a first-time reader (conflict with "Search, not Search anything…": audience wins) | `help-guide-screen.tsx:161`, `guide-reader.tsx` |
| impeccable (Operate): empty states that teach the interface | Four empty states, each with the next move: search with no hit (fewer words, nearest modules, "Search every module"), a module with no guide, an organisation with no guide (differently for a reader and for an author), and a guide in the address that nobody may read | `help-guide-screen.tsx:285-395` |
| impeccable (Operate): skeletons, not spinners in the middle of content; no decorative motion; 150-250 ms | Skeleton rows for the list and rail, a static reader placeholder, `transition-colors` only. The one spinner is inside the reader's own "Opening the guide…" line. No entrance animation. `transition-all` is nowhere | `help-guide-screen.tsx:247-295` |
| impeccable (Operate): modal as first thought is laziness | Editing a placement, adding one and confirming removal are inline in the tab, not stacked dialogs. The Sheet itself is the contract's | `help-guide-document-panel.tsx` |
| impeccable: tokens, restrained colour, state-rich | Every colour is a token; hover, focus-visible, disabled, loading, error, empty exist for every control; `touch-manipulation`, reduced-motion honoured | whole folder, audit file |
| unslop: Template check, "would the screen still fit another product?" | Swapping the name for a leave-management tool's would break it: the place line, "Open this screen", and the author's "Add a guide" into the Document Library are specific to this one | n/a |

## Where the skills lost to the product

- unslop's 4 px grid: the library rail entry is `h-8` (32 px) and the detail dialog's tabs are the existing ones, because the Library's own rail and dialog are built that way. Track B's own controls are 40 px (`h-10`) and rows 56 px, as the contract asks.
- unslop prefers a bare "Search" placeholder; web-design-guidelines prefers an example ending in "…". The example is kept.
- The product's `Input`, `Badge` and `Sheet` carry `transition-all`, a hover lift on focus, and a `bg-black/80` overlay. They are shared primitives; Track B does not edit them.
