# Design skills install on this PC: evidence

**Date:** 2026-12-23 · **Scope:** text files only; no product code; no script from any upstream repository was run.
**Why:** the owner's team approved `unslop`, `web-design-guidelines` and `impeccable` on 4 and 8 Dec 2026 and installed them on another PC. They were not installed on this PC. This file records the install here, what changed upstream since the approved versions, and how to remove it. The older record is `docs/capability-intelligence/06-DESIGN-SKILLS.md`. Its sections 1 and 4 cover `unslop` and `web-design-guidelines` only; `impeccable` has no install record there, so this file is its record.

## 1. Result at a glance

| Skill | Installed commit | Upstream HEAD on 23 Dec | Files / bytes | Recommendation |
|---|---|---|---|---|
| `unslop` | `620163eedb3529d9cd23a3994ed8d287d06f760d` (15 Nov) | `7b01aa91a3f0074dadc00d6d4b3d098ab12dcbfd` (18 Dec), 34 commits ahead | 7 files / 70,104 | **Stay on pinned** |
| `web-design-guidelines` | `5a37a6329fbad3666c3207392a6a7c0110e92efb` (20 Nov) | `18e8440f8e9eebe072fe1617bf19af957e942a97` (11 Dec), 1 commit ahead, this folder identical | 2 files / 10,132 | **Stay on pinned** (nothing to update) |
| `impeccable` | `4fcd5b77e4472d567fed2211931351b2d98354ae` (8 Dec, v4.13.1) | `0ae0abc79f53c182228eacf443b5bb262d797ff1` (23 Dec, v4.13.20), 293 main-line commits ahead | 53 files / 517,453 | **Stay on the 8 Dec commit** |

- Nothing unsafe was found in any installed file. Section 5 lists what to know before use (mostly: steps that call scripts which are deliberately not installed).
- The `command.md` SHA-256 equals the pinned value (`d246b026…e38e0234`).
- Claude Code listed all three as available skills in the same session right after the copy; no restart was needed.

## 2. Method and checks

- Each repo was cloned with `git -c core.autocrlf=false clone --filter=blob:none <url> <new empty folder>`, three new empty folders in the session scratch folder (temporary, can be deleted).
- Only read-only `git` commands (`log`, `diff`, `ls-tree`, `cat-file`, `grep`, `show`) and `grep`, `sed`, `awk`, `wc`, `sha256sum` on copies were used. No upstream script, `npm`, `npx`, installer, or hook was run. Nothing was checked out at the old commits; files came straight from the object store.
- Install source: `git cat-file blob <commit>:<path>` into a staging folder, scanned there, then copied. So the bytes are upstream's LF bytes: **0 CR characters in all 62 files**, nothing had to be removed.
- Check after the copy: for each installed file, `git hash-object --no-filters` equals the upstream blob id at the installed commit: **62 of 62 identical, 0 mismatches**.
- The three target folders did not exist (checked twice, the second time right before the copy). `synced` and `.trash` were not touched. Nothing else on this PC was changed: no `settings.json`, no hooks, no plugins, no agents.
- Nothing in either product repository was changed except this file.

## 3. `unslop`

| Field | Value |
|---|---|
| URL | https://github.com/heydamir/unslop |
| Licence and credit | CC BY 4.0. Keep the credit "unslop by Damir Sokolovsky (@heydamir)" and the repo link in any copy. |
| Commit installed | `620163eedb3529d9cd23a3994ed8d287d06f760d`, 2026-11-15 |
| Install path | `~\.claude\skills\unslop\` |
| Files and bytes | 7 files, 70,104 bytes: `SKILL.md` 32,059 · `references/effects.md` 4,864 · `references/refs.md` 2,458 · `references/rtl.md` 7,073 · `references/signs.md` 8,711 · `references/tokens.md` 6,633 · `references/visuals.md` 8,306 |
| SHA-256 of `SKILL.md` | `54e74d73afedb70dd556495f03a13ab7a5724b948cad20c3c7452684f3cb65e9` (32,059 bytes, the size the 4 Dec record gives) |
| Other SHA-256 | `effects.md` `ded4f679e22843a8f68860e6cda0396fa8b8fa27202400e08337143b485c86a4` · `refs.md` `12a70ce17d574914ea69eb0809e5a9605de044df1b66619159c6d0b38d6b8353` · `rtl.md` `d33ad69324e2b7c27107185f3fc99e50ba0f7f81b7c67c4e4f53e59cd5802be4` · `signs.md` `ed051b2ed17758145ff5563a3b20fbc9203380f882130b1f25bf6c2e22b69120` · `tokens.md` `b8beace96055e8097ff5a788b874e290393de56eff946bc1c650cc445e8965c2` · `visuals.md` `7247da579d2d95ace1e051b867c757bd1e05aa02f3ab8dea0ead4cd4bf14d7d7` |
| Set hash | `3c4984b2de777849f1d1fd396a6072e350799cf4a039ee4060d8da1a7e41c410` (see section 8) |
| Left out on purpose | `scripts/` (3 files, 34,925 bytes), `agents/openai.yaml` (196), `references/refs/*.webp` (5 images, 1,341,454 bytes, binary), `LICENSE`, `README.md`, `examples/`, `test/`, `.claude-plugin/` |
| Upstream HEAD | `7b01aa91a3f0074dadc00d6d4b3d098ab12dcbfd`, 2026-12-18. 34 commits after the pin; 12 files changed, +334/−44. |

**What changed upstream (pin to HEAD)**
1. `SKILL.md` grows from 32,059 to 33,522 bytes. Korean, Japanese and Chinese screens are routed to a new `references/cjk.md` (2,822 bytes); `tokens.md` gets a pointer line.
2. When a screen needs a generated image, the prompt, model and size must be shown together with the direction, and the user must agree first, even if they said "just do it" (it can cost money). New rule: never fill an empty proof slot on a marketing page with a made-up number, name or quote (dashboard mock data still looks real).
3. Story-video rules: step 0 must be the real original screen, not an exaggerated "before", unless the user asks.
4. `references/rtl.md` grows from 7,073 to 10,823 bytes with a Hebrew section; `effects.md` drops a stray space in the glyph ramp.
5. Not installed: `scripts/snapshot.mjs`, `story-path.mjs`, `story.mjs` were hardened (local stylesheet reads restricted, `file://` stylesheets inlined, Windows absolute paths, the story server rejects sub-folders and bad URLs) plus tests. The README adds a link to the author's site and a paid-review line.

**Safety checks**

| Check | Installed files (pinned) | Upstream HEAD |
|---|---|---|
| Shell-injection directive (`!` then a back-tick command, or a `!` code fence) | none | none |
| `!!` used as a command | none. `!!` appears only as a copy rule in inline code: `SKILL.md:105`, `signs.md:44-45` (the same false positive the 4 Dec record names) | same, plus a Hebrew example at `rtl.md:98` |
| Hooks / `allowed-tools` | none / none | none / none |
| Run-time network fetch | none in the text itself; the optional snapshot step fetches the one URL the user names | same; the HEAD `snapshot.mjs` also fetches that page's linked stylesheets (not installed) |
| Telemetry | none (only links to the author's X profile and site) | none |
| Tells the model to run scripts | yes, two steps: `SKILL.md:36` (`node <skill folder>/scripts/snapshot.mjs <url> …`, only when the user gives a live URL and no code) and `SKILL.md:206` (`node …/scripts/story.mjs …`, only for the optional story video). `scripts/` is not installed, so both cannot run here. | same two steps |
| Conflict with project rules | none. Sentence case everywhere (`SKILL.md:120`); keep a real brand and its tokens (`SKILL.md:66`, `tokens.md:59`); polish mode for mostly designed screens (`SKILL.md:42`). `components/ui/*` is not mentioned, so every run prompt must still say "never edit `components/ui/*`". | same. `cjk.md` says "Sentence case does not apply", for Korean, Japanese and Chinese screens only. |

**Recommendation: stay on pinned.** It is the approved version. The only HEAD change that matters for an English business app is the image-cost gate, and the owner's flow already stops for approval. The other changes (CJK, Hebrew, marketing proof slots, story video, script fixes) do not apply here. HEAD adds nothing unsafe, so moving later is low risk if wanted.

## 4. `web-design-guidelines`

| Field | Value |
|---|---|
| URL | https://github.com/vercel-labs/agent-skills (folder `skills/web-design-guidelines` only) |
| Licence | MIT, as stated in the repo README (`## License`). The repo has no licence file at its root, so GitHub shows none. The skill folder carries no licence file either. |
| Commit installed | `5a37a6329fbad3666c3207392a6a7c0110e92efb`, 2026-11-20 (merge of PR 358, "pin rules") |
| Install path | `~\.claude\skills\web-design-guidelines\` |
| Files and bytes | 2 files, 10,132 bytes: `SKILL.md` 2,077 · `references/command.md` 8,055 |
| SHA-256 of `SKILL.md` | `360b1240acfffa95e76373db9f837a1f28aba8f6d4c361e3d588be0eaefaa070` |
| SHA-256 of `references/command.md` | `d246b026f4f29b5823a9cc857f9edf3d2507002e055e32040cadeaf3b38e0234`. **Equals the required value.** |
| Set hash | `e815951ffe0abc67e54790862cba4bee9205728c337d9c4948323ad4aceba3af` |
| Upstream HEAD | `18e8440f8e9eebe072fe1617bf19af957e942a97`, 2026-12-11. 1 commit after the pin; 16 files changed, +20/−20 across the whole repo. |

**What changed upstream (pin to HEAD)**
1. `skills/web-design-guidelines/` is **unchanged**: `SKILL.md` (blob `6e67f6e0…`) and `references/command.md` (blob `3eb3a212…`) have the same blob ids at both commits.
2. The one new commit (11 Dec, PR 388, "use REFERENCE.md files instead of AGENTS.md to not leak tokens") renames `AGENTS.md` to `REFERENCE.md` in five other skills (composition-patterns, react-best-practices, react-native-skills, react-view-transitions, vercel-optimize) and edits their README and `SKILL.md`, two build files and one test.
3. `skills/web-design-guidelines.zip` (5,458 bytes) sits beside the folder at both commits, unchanged. It was not extracted or installed.

**Safety checks (pinned equals HEAD for this folder)**

| Check | Result |
|---|---|
| Shell-injection directive, `!!` | none |
| Hooks, `allowed-tools`, telemetry | none |
| Run-time network fetch | none in a review: `SKILL.md` says "Do not fetch rules from the network" and the rules are bundled. A maintainer-only "Updating the Guidelines" section holds a `gh api` and a `curl -fsSL` recipe; do not run it. |
| Tells the model to run scripts | no |
| Conflict with project rules | **one, already known:** `command.md:145` "Title Case for headings/buttons (Chicago style)" conflicts with sentence case. Skip that rule in every review (decision of 4 Dec). It also says curly quotes (`command.md:65`), which agrees with unslop. |

**Recommendation: stay on pinned.** HEAD has the same bytes for this folder; there is nothing to update.

## 5. `impeccable`

| Field | Value |
|---|---|
| URL | https://github.com/pbakaus/impeccable |
| Licence | Apache-2.0 (`LICENSE`, 10,766 bytes). `NOTICE.md` (1,966 bytes) credits third parties; the platform notes `ios.md` and `android.md` are distilled from an MIT-licensed project. The font and consent-rule notices there belong to the browser extension, which is not installed. |
| Commit installed | `4fcd5b77e4472d567fed2211931351b2d98354ae`, "Merge pull request #1946 from pbakaus/brand/cut-mark-ext", made 2026-12-08T10:20:17-08:00 = 2026-12-08T18:20:17Z = 23:50 India time on 8 Dec. Skill version in `SKILL.md`: 4.13.1. |
| How the commit was chosen | No commit was recorded. Rule used: newest commit on the main line (first-parent history) with a commit time up to 2026-12-08 23:59:59 in this PC's time zone (UTC+05:30), the owner's calendar day. The next main-line commit is 6 minutes after midnight India time. **The rule does not change the files:** the installed set is byte-identical at the end-of-day commit under a UTC rule (`860a7c226d3a5e4e18779a6565a2be24bba69bc0`), under a US Pacific rule (`0e75bc064dfb95799c5f21d96482c68d1f5fe0f2`) and at the newest commit anywhere in the history (`cc6ae318ea605513fbad039039f158c65d7954a1`, a side-branch commit made 3 minutes later). |
| Source folder in the repo | `plugin/skills/impeccable/` (the built Claude Code copy; it uses `${CLAUDE_SKILL_DIR}`, which fits a user-level skill). Other copies exist and were not used: `.claude/skills/impeccable/` (project-relative script paths) and `skill/` (source template). |
| Install path | `~\.claude\skills\impeccable\` |
| Files and bytes | 53 files, 517,453 bytes: `SKILL.md` 12,704 · `LICENSE` 10,766 · `NOTICE.md` 1,966 · 50 files in `reference/` (below) |
| SHA-256 of `SKILL.md` | `0642b66d4ccc2859436dbdcaab2debf60773f9e485431015acac9d961d3589a7` |
| Set hash | `596878960f02fb8ea68ed76c37f5bfe6dc92fe5b196e0ddfc871de507056bc27` |
| `allowed-tools` | **none in any installed file** (searched all 53), so nothing was stripped. Only the source template `skill/SKILL.src.md` declares one (`Bash(npx impeccable *)` and `Bash(<scripts>/impeccable *)`); the built copy we used does not. The `SKILL.md` frontmatter has only name, description, version, user-invocable, argument-hint and license. |
| Left out on purpose | `scripts/` (12 non-markdown files, 1,768,493 bytes: the launcher `impeccable` and `impeccable.cmd`, live-browser scripts, a 1.1 MB font index, checksums), `plugin/hooks/hooks.json` (SessionStart, PostToolUse on Edit and Write, and Stop hooks that call `scripts/impeccable hook`), `plugin/agents/*.md` (5 helper agents, 42,176 bytes), `plugin/.claude-plugin/plugin.json`, the other per-harness copies, the CLI, the browser extension, and the rest of the repo |
| Upstream HEAD | `0ae0abc79f53c182228eacf443b5bb262d797ff1`, 2026-12-23, "Merge pull request #2335 from pbakaus/journeys/out-of-credits-line". 293 main-line commits (1,297 in all) after the pin; 1,588 files changed repo-wide (+138,450/−69,162). Skill version 4.13.20. |

`reference/` files and bytes (50): adapt 11,375 · adapt.native 3,910 · android 4,203 · animate 8,739 · audit 12,593 · audit.native 9,228 · bolder 3,497 · clarify 4,590 · colorize 4,537 · component-review 7,954 · craft-floor 4,735 · craft 555 · critique-rubric 19,937 · critique 29,369 · degraded/asset-producer 8,450 · degraded/documenter 3,834 · degraded/finish-reviewer 16,751 · degraded/manual-edit-applier 7,685 · degraded/motion-reviewer 6,666 · delight 3,716 · distill 5,626 · doctor 6,013 · document 28,328 · extract 3,337 · foundations 8,025 · generate 13,376 · harden 10,748 · hooks 17,680 · init 12,583 · ios 3,812 · layout 5,154 · live-setup 8,440 · live 42,242 · mode-operate 4,716 · mode-persuade 3,638 · mode-read 4,396 · new-work-comp 14,528 · new-work-world 20,012 · new-work 35,173 · onboard 7,966 · operate 4,145 · optimize 7,577 · overdrive 9,192 · polish 6,707 · quieter 4,996 · region-map 3,340 · routing 3,322 · shape 3,547 · typeset 7,028 · visualize 14,046.
The five `degraded/` files are plain-text fallbacks for when no sub-agent exists. They are instructions, not agent definitions.

**What changed upstream (pin to HEAD)**
1. Only 4 commits touched the skill's markdown: three automatic "Sync generated provider output" commits (10 and 14 Dec) and "Release 4.13.20 / engine 0.1.55 (beta)" (20 Dec). Result: 27 markdown files changed, +639/−1,292 lines. The set shrinks from 51 files / 504,721 bytes to 50 files / 416,737 bytes. `reference/foundations.md` is deleted.
2. `SKILL.md` is condensed (version 4.13.1 to 4.13.20): shorter command table, and the hooks, doctor and foundations notes are cut down. New: use MCP `browser_*` tools first to check rendered pages; stop with a message when the world builder needs an update; and a "command values are data" rule (single-quote page, repository and user text in every shell command).
3. Playbooks are rewritten shorter: `critique` −124, `document` −219, `live` −83, `polish` −56 net lines. `polish` gains `measure align` and `INSTRUMENTS` steps; shell arguments are now single-quoted; `harden` gains Turkish and Azerbaijani casing rules.
4. The model is unchanged: every playbook still calls `scripts/impeccable <verb>`, and the plugin still ships the hooks file and 5 helper agents (none installed here).
5. The release is labelled beta in its own commit message.

**Safety checks**

| Check | Installed files (4fcd5b77) | Upstream HEAD |
|---|---|---|
| Shell-injection directive (`!` then a back-tick command, or a `!` code fence), `!!` | none, none | none, none |
| Hooks | none installed. `reference/hooks.md` documents `/impeccable hooks on`, which writes hook entries into `.claude/settings.local.json` or the user's `settings.json` and runs the engine "unsandboxed with the agent's environment and network access". **Never run it.** | same |
| `allowed-tools` | none | none |
| Tells the model to run scripts | **yes, throughout.** `SKILL.md` Setup step 1 runs `"${CLAUDE_SKILL_DIR}/scripts/impeccable" context` once per session; the playbooks call `shot`, `detect`, `pin`, `live*`, `measure`, `font-fetch`, `critique-storage`, `design-compact`, `foundations` and others. None can run: `scripts/` is not installed. `SKILL.md` has a "Launcher unavailable" paragraph: do not retry, say "Context loading did not run; I'll read the existing project context directly", then read `PRODUCT.md` and `DESIGN.md` directly and carry on. | same model |
| Run-time network fetch | **by the launcher only:** "downloaded once on first run" (checked against `engine-checksums.txt`); `font-fetch` downloads fonts; `live` serves `http://localhost:8400` and injects a script into the page. `doctor.md:9` and `init.md:27` mention `npx impeccable update` and `npx impeccable login`. All need the launcher. | same |
| Telemetry or account | `init.md:27` tells the model to open with "Run `npx impeccable login` to keep your critiques and audits in your Impeccable account" if the launcher printed `ACCOUNT: not signed in`. It cannot trigger without the launcher. Do not follow it. | same |
| Helper agents | playbooks tell the model to spawn `impeccable-finish-reviewer` and others. The agent files are not installed; the `degraded/` text is the inline fallback. | same |
| Conflict with project rules | **sentence case:** silent (only "keep capitalization consistent"). **Own design tokens:** `critique`, `audit` and `polish` read `DESIGN.md` and tokens and "refinement preserves" — fine. `bolder`, `overdrive`, `delight`, `colorize`, `shape`, new-work "replacement world", `init`, `document`, `extract`, `live` and `generate` can restyle the product or write `PRODUCT.md`, `DESIGN.md` and `.impeccable/` into the repo. **Polish mode:** `polish` fits. **`components/ui/*`:** not mentioned; `extract` and `polish` can "replace one-offs with shared components", so the run prompt must forbid it. | same |

**Recommendation: stay on the 8 Dec commit.** HEAD is a beta rewrite that cuts the playbooks by about 17% and leans harder on directives the launcher prints (`INSTRUMENTS`, `UPDATE_REQUIRED_FOR_WORLD_BUILDER`, `critique-storage`), which cannot exist in a text-only install. No safety fix in the text is missing. Re-run this review when the release leaves beta.

## 6. Search for a newer, clearly better design skill (one search, standard mode)

- Query (generic, no project details): "new Claude Code design skill SKILL.md for dense enterprise dashboard admin UI polish accessibility review GitHub released December 2026". It found nothing dated after 14 Dec 2026 that fits. I then read the three candidate repository pages, their latest commit dates (GitHub's public API, no sign-in) and one candidate's `SKILL.md`, to confirm licence and date. No candidate was installed.
- **Result: none is clearly better, so no move is recommended.**

| Candidate | Licence | Last change of the skill | One-line verdict |
|---|---|---|---|
| `plugins/design-review` in https://github.com/secondsky/claude-skills | MIT | 2026-12-18 (the only one newer than 14 Dec) | Generic 7-phase review checklist (WCAG 2.1 AA, responsive, polish). It declares `allowed-tools` (Read, Grep, Glob, Bash) and tells the model to run `npm install -g puppeteer`, so it fails our install rules. It overlaps the Vercel rules plus axe. No. |
| `design/skills/accessibility-review` in https://github.com/anthropics/knowledge-work-plugins | Apache-2.0 | 2026-03-13 (not newer) | WCAG 2.1 AA audit only; narrower than the Vercel rules plus axe. No. |
| `enterprise` in https://github.com/bergside/awesome-design-skills | MIT | 2026-06-28 (not newer) | Writes dark-theme B2B dashboard guidance for new UIs; it does not polish an existing screen or keep our tokens. No. |

Sources used: [claudeskills.info, enterprise](https://claudeskills.info/skills/bergside/awesome-design-skills/enterprise/) · [skillselion.com, design-review](https://skillselion.com/skills/secondsky/claude-skills/plugins/design-review) · [vibehackers.io, accessibility review](https://vibehackers.io/claude-code/skills/accessibility-review-anthropics) · repository pages and the raw `SKILL.md` on GitHub for the three repositories above.

## 7. Rules to repeat in every run prompt that uses these skills

1. Say the product rules first: sentence case everywhere, keep the product's own design tokens, polish mode for screens that are already designed, never edit `components/ui/*`.
2. `unslop`: audit and direction first, then wait for the owner's answer. The `scripts/` steps (snapshot of a live URL, story video) are not available here. Do not run them from any clone.
3. `web-design-guidelines`: skip the Title Case rule (`command.md:145`).
4. `impeccable`: name the command (`critique`, `audit` or `polish`). Do not run `init`, `document`, `extract`, `live`, `generate`, `bolder`, `overdrive`, `delight`, `colorize` or `shape`. Never run `/impeccable hooks on`, the launcher, `npx impeccable …` or any installer. If the launcher step fails, follow the skill's own "Launcher unavailable" text. The skill's description is broad ("design, redesign … animate"), so the harness may offer it for any UI request; the prompt must pick the command.

## 8. Uninstall and re-check

Uninstall (PowerShell). This removes only what was added; nothing else was changed:

```powershell
Remove-Item -LiteralPath "$env:USERPROFILE\.claude\skills\unslop" -Recurse
Remove-Item -LiteralPath "$env:USERPROFILE\.claude\skills\web-design-guidelines" -Recurse
Remove-Item -LiteralPath "$env:USERPROFILE\.claude\skills\impeccable" -Recurse
```

Do not touch `synced` or `.trash` in the same folder. The scratch clones are temporary and can be deleted at any time.

Re-check that an install is still the approved bytes (Git Bash). The output must equal the set hash in sections 3, 4 and 5:

```bash
cd ~/.claude/skills/<name> && find . -type f | sort | xargs sha256sum | sha256sum
```

## 9. Open points for the owner

- This PC differs from the other PC: there `unslop` was installed with `scripts/`; here it has none, by instruction. The record `06-DESIGN-SKILLS.md` was not edited (this evidence file is the only file created).
- `references/refs.md` in `unslop` points to five reference images that are not installed (binary files, left out).
- `impeccable` cannot run its launcher here. It still works as written guidance for `critique`, `audit` and `polish` when the prompt names the command and the run does not depend on launcher output.
