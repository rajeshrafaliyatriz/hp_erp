# Social Media Publishing, round 2: the contract (29 Dec 2026)

**Owner ask (Gujarati, 29 Dec 2026), in short:** finish the Social Media Publishing module of Sales & Marketing > Marketing (`/module/crm/marketing/social-posts`, sidebar label "Social Media Publishing"): LinkedIn publishing, text / image / video, manual and automatic (scheduled) publishing, several accounts at once, platform-specific live previews, drafts, edit / reschedule / cancel, lists of draft / scheduled / published / failed posts, retry, a history per post, and an interactive content calendar (month + week, filters, create and reschedule from the calendar). **The design and ease of use come first**: premium, self-explanatory, consistent with the existing app. Facebook and Instagram publishing already work and must keep working. No mock data, no fake statuses, no real posts during testing.

Every track reads, in this order: `COMMON-RULES.md` (this folder), this file, its own brief, then the code it owns. **Where this file and COMMON-RULES disagree, this file wins for this effort** (the exceptions are listed in section 1).

## 0. What already exists (read it before you change anything)

| Layer | Where | What it does |
|---|---|---|
| Back end | `hp_erp/app/Domain/Social/` | `SocialPost`, `SocialPostTarget` (one row per account), `SocialPublisher` (the ONLY thing that sends: claims a target under a row lock, writes "publish started" BEFORE the call that makes a post visible, never repeats a call whose outcome is unknown), `MetaPublisher` (Graph calls for Facebook Page photo/feed and Instagram image containers), `PublishOutcome` (ok / refused / rate_limited / unknown), `SocialPublishAccess` (the separate "enable publishing" permission, Meta only), `SocialPlatforms` (NEW: what each platform accepts) |
| Back end | `app/Http/Controllers/Api/Social/SocialPostController.php`, `routes/api.php` (block "Social publishing"), `app/Console/Commands/PublishDueSocialPosts.php` (`social:publish-due`, every minute from `routes/console.php`) | the API and the scheduler |
| Back end | `app/Http/Controllers/Api/Signals/DataConnectorOAuthController.php` (`startPublishing`, publish branch of `callback`), `DataConnectorController::present` (the `publishing` block the Connectors screen reads) | enabling publishing per connector |
| Tests | `tests/Feature/SocialPublishingTest.php` (21 tests, 127 assertions, green on 29 Dec 2026) | MUST stay green |
| Front end | `g2gv0/services/social/index.ts` (rewritten for this effort), `components/domain/crm/social-posts-view.tsx` (the OLD single-file screen, replaced by track C1), `hooks/content-map-crm.ts` line 66 maps the screen | |
| Front end | `components/domain/crm/social/social-platform.tsx` (shared look: platform logos + colours, the eight status chips, time helpers) and `social-composer.tsx` (stub, replaced by C2) | |
| Design system | `g2gv0/docs/frontend/design-tokens.md` (read it fully), `components/ui/*` (never edit), `components/ui/status-badge.tsx`, `empty-state.tsx`, `error-state.tsx`, `sheet.tsx`, `toast.tsx` | |
| Calendar library | **FullCalendar is already in the app** (`@fullcalendar/react|core|daygrid|timegrid|interaction`, used by the Task Management calendar `components/domain/task/task-calendar-grid.tsx` + `.css`). Reuse the same library and the same pattern; do NOT add a dependency and do NOT import from `components/domain/task/` (a feature may not import another feature; copy the pattern) | |

**The workflow already enforced by the server (do not weaken it):** a post is `draft` -> `pending_approval` (submit) -> `approved` (an administrator, who read the content: `content_hash`) -> `scheduled` (a time) -> `publishing` -> `published` / `failed` / `needs_check`. Any edit of an approved or scheduled post sends it back to `draft`. A post that is publishing or already on an account is `locked` (no edit, no delete). An unknown outcome is NEVER repeated; a person resolves it (`needs_check`). One post reaches one account once (unique index). `social_publishing.require_second_approver` (default off) stops an author approving their own post.

## 1. Rules for this effort (exceptions to COMMON-RULES are marked)

1. **Nothing is ever posted to a real account.** No real call to Meta or LinkedIn from any test or script; PHPUnit uses `Http::fake()` with `Http::preventStrayRequests()`; the front end is looked at with Playwright fixtures. Never print or store a token.
2. **No servers except as stated.** *(Exception)* The Next.js dev server for the front end is ALREADY RUNNING on `http://localhost:3110` (started by the main session; do not start, stop or restart it). It serves a temporary harness page `app/social-harness/page.tsx` that renders the module without the app shell; the API is answered by Playwright route fixtures. Laravel is NOT run by tracks: PHPUnit only (sqlite in memory).
3. **Playwright** (Python, installed) drives the installed Edge: `from playwright.sync_api import sync_playwright; p.chromium.launch(channel="msedge", headless=True)`. Use `page.route("**/api/social/**", ...)` to fulfil API calls with fixtures; set the session in `localStorage` (`userData`, see `C:\Users\MILAN\.claude\projects\c--Users-MILAN-Downloads-hp-erp\memory\g2gv0-browser-test-auth.md`). Look at 1440, 1024, 768 and 390 px wide. Save screenshots under `hp_erp/Docs/agentic-crm/_evidence/social-2026-12-29/<track>/`.
4. **No git writes.** *(Exception: COMMON-RULES says the caller commits; same here.)* Never `git add`, `commit`, `stash`, `checkout`, `reset`, `clean`. Read-only git (`status`, `diff`, `log`) is fine. Another session shares this git identity.
5. **Only your own files.** Section 2 lists the files each track owns. A file you do not own is read-only for you: if it needs a change, write the request in your report, and work around it meanwhile.
6. **No sub-agents** of your own (Agent, Task, workflow tools): the usage limit was exhausted that way before.
7. **Database:** PHPUnit sqlite only. You never touch `mysql` or `live` connections. The two new migrations are already written; do not edit them (a change goes in a request).
8. Use Write / Edit for files, not shell heredocs. Run the PHP tests as `php vendor/bin/phpunit --colors=never <file>` from `C:\Users\MILAN\Downloads\hp_erp` and only your own files plus `tests/Feature/SocialPublishingTest.php`. Front end: `node --import tsx --test "<your test files>"`, types with `node node_modules/typescript/bin/tsc --noEmit -p .` from `C:\Users\MILAN\Downloads\g2gv0` (about 100 seconds; **the repository already has older errors in other files** such as `.next/*validator.ts`, `help-guides`, `outreach` and `LeaveTypesTab`: only errors in YOUR files count), eslint as `node node_modules/eslint/bin/eslint.js <your files>` (never `npx eslint`).
9. **Verify before you trust**, tag claims `verified` / `read in source` / `inferred` / `unverified`. A new safeguard gets a mutation proof (break it on purpose, watch a named test fail, restore the file byte for byte, `cmp` against the copy taken before).
10. Scratch files only inside your own folder: `C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\<track>\` (track = `a`, `c1`, `c2`). Make the folder first.
11. Words on screen are plain: no jargon ("webhook", "container", "idempotent", "token"). Say what the person can do next.

## 2. Who owns which file

| Track | Owns (create / edit) |
|---|---|
| **A** publishers (back end) | `app/Domain/Social/{LinkedInPublisher.php (new), MetaPublisher.php, SocialPublisher.php, SocialPublishAccess.php, PublishOutcome.php}`; `app/Http/Controllers/Api/Signals/DataConnectorOAuthController.php` (ONLY the publish branch of `callback` and `startPublishing`); `DataConnectorController::present` `publishing` block (only if needed); `config/signals_connectors.php` (LinkedIn publish scopes/version only); `tests/Feature/SocialLinkedInPublishingTest.php`, `tests/Feature/SocialVideoPublishingTest.php`, `tests/Unit/Social/*` (new files only) |
| **B** API + media (main session) | `SocialPostController.php`, the "Social publishing" block of `routes/api.php`, `app/Domain/Social/{SocialPlatforms.php, SocialPost.php, SocialPostTarget.php, SocialMediaStore.php (new), Mp4Probe.php (new), SocialPostRefused.php}`, `config/social_publishing.php`, the two new migrations, `tests/Feature/SocialPublishingTest.php`, `tests/Feature/SocialCalendarApiTest.php` and other new B tests |
| **C1** workspace + calendar (front end) | `components/domain/crm/social-posts-view.tsx` (becomes a thin wrapper that still exports `SocialPostsView`), `components/domain/crm/social/{social-workspace.tsx, social-calendar.tsx, social-calendar.css, social-filters.tsx, social-account-strip.tsx, social-post-list.tsx, social-post-drawer.tsx, use-social-data.ts}` and any other new file in that folder whose name starts `social-workspace`, `social-calendar`, `social-list`, `social-drawer`; `lib/social/{calendar-model.ts, workspace-*.ts}` + their tests (`lib/social/*.test.ts(x)`); `lib/social-posts.behavior.test.tsx` (rewrite for the new screen); `app/social-harness/page.tsx` (temporary, deleted at the end) |
| **C2** composer + previews (front end) | `components/domain/crm/social/{social-composer.tsx (replace the stub body), social-previews.tsx, social-media-uploader.tsx, social-schedule-picker.tsx, social-account-picker.tsx, social-checks.tsx}` and any other new file in that folder whose name starts `social-composer`, `social-preview`, `social-media`, `social-schedule`, `social-account-picker`, `social-checks`; `lib/social/{content-rules.ts, composer-*.ts}` + tests; `app/social-harness/composer/**` (temporary, deleted at the end) |
| **Shared, written by the main session, read-only for tracks** | `g2gv0/services/social/index.ts`, `components/domain/crm/social/social-platform.tsx`, `app/globals.css` (the `--social-*` tokens), `hooks/content-map-crm.ts` |

## 3. Data (migration `2027_02_07_090000_extend_social_publishing_for_video_and_calendar` is written and applies on the test database)

`g2g_social_posts` + `media_kind` ('image'|'video'|NULL; NULL with a `media_path` = an old image post, use `SocialPost::mediaKind()`), `media_size` (bytes), `media_width`, `media_height`, `media_duration_ms`, `planned_for` (timestamp: when the author WANTS it out; `scheduled_for` stays the approved, binding time). `g2g_social_post_targets` + `error_code`. `g2g_data_connectors` + `publish_expires_at`. The menu row moves under Marketing and is renamed "Social Media Publishing" by `2027_02_07_090100_move_social_posts_under_marketing` (same id, same access link, so rights carry over).

## 4. The API (the front end's copy of these shapes is `services/social/index.ts`; the server answers exactly them)

All under `/api/social`, token auth, tenant and user from the token, errors `{status:0, code, message}` with the HTTP status; a refusal that has several reasons also carries `violations: [{code, platform, message}]`.

| Call | Who | Answer / behaviour |
|---|---|---|
| `GET accounts` | view | `data`: one per connector of a publishable type (`facebook_page`, `instagram_business`, `linkedin`): `id` (connector id), `platform`, `name`, `account_name`, `ready`, `publish_status`, `publish_error`, `publish_expires_at`, `needs_reconnect`, `capabilities` (`SocialPlatforms::capabilities`). Also `user_id`, `can_decide`, `require_second_approver`, `limits {max_image_mb, max_video_mb, max_accounts, max_chars}`, `timezone` (organisation hint), `server_time` |
| `GET posts` | view | filters `status`, `platforms` (comma list), `connector_ids` (comma list), `q` (text search), `from`, `to` (ISO; applied to the time the post sits at), `sort` newest\|oldest\|schedule, `page`, `per_page` (max 100). `data`: `items`, `total`, `page`, `last_page`, `counts` (per status plus `all`, same filters but ignoring `status`). Items carry no events, `content_hash` null and `deletable` null |
| `GET calendar` | view | `from`, `to` (ISO, range at most 70 days), `platforms`, `connector_ids`, `statuses`. `data`: `items` (a post plus `at` and `at_kind`), `unplanned_count` (drafts / waiting / approved posts with no date), `from`, `to`, `truncated` (more than 500 posts in range) |
| `GET posts/{id}` | view | the full post with `events` (`action`, `detail`, `by`, `at`, `target_id`), `content_hash`, `deletable` |
| `POST posts`, `POST posts/{id}` | add / edit | multipart: `message` (required, max 3000), `link_url`, `connector_ids[]`, `image` (jpg, png, max `max_image_mb`) OR `video` (mp4, mov, max `max_video_mb`), `remove_media`, `planned_for` (ISO or empty). Editing an approved or scheduled post sends it back to `draft`, keeping its old time as `planned_for` |
| `POST posts/{id}/plan` `{planned_for}` | edit | moves the wanted date of a draft / waiting / approved post (null clears it). Does not touch approval. A scheduled post moves with `schedule` |
| `POST posts/{id}/submit` | add | draft -> waiting for approval; runs every platform rule (`violations`) |
| `POST posts/{id}/approve` `{content_hash}`, `reject` `{note}` | admin | as before |
| `POST posts/{id}/schedule` `{scheduled_for}`, `unschedule`, `publish` | admin | as before, plus: refused (422 `account_not_ready`) when a chosen account cannot publish |
| `POST posts/{id}/release` `{when: 'now' \| ISO}` | admin | ONE step: submit + approve + schedule (or publish now) for a draft / waiting / approved / scheduled post. Same checks and same events as the separate calls (`submitted`, `approved` with detail "Approved while scheduling", then `scheduled` or `publish_now`). 403 `second_approver_required` when required and the caller wrote it |
| `POST posts/{id}/duplicate` | add | a new draft with the same words, link, file and accounts (event `duplicated`, detail "Copied from post #n"), 201 |
| `POST posts/{id}/targets/{tid}/retry`, `resolve` | admin | as before; `resolve`'s link check accepts facebook.com / instagram.com / fb.watch / linkedin.com |
| `DELETE posts/{id}` | delete | as before |

**Event actions** (the history list): `created`, `edited`, `submitted`, `approved`, `rejected`, `planned`, `scheduled`, `unscheduled`, `publish_now`, `publish_started`, `published`, `failed`, `retry`, `retry_later`, `needs_check`, `approval_invalidated`, `confirmed_published`, `confirmed_not_published`, `duplicated`.

**Post JSON** is `SocialPost` in `services/social/index.ts` (`media` object, `planned_for`, `locked`, targets with `error_code`, `attempts`, `next_attempt_at`). `at_kind`: `scheduled` (scheduled / publishing / failed / needs_check: `at` = `scheduled_for`), `published` (`at` = the latest target `published_at`), `planned` (draft / waiting / approved: `at` = `planned_for`).

## 5. Platform rules (`SocialPlatforms.php` is the single source; the screens receive them as `capabilities`)

| | Facebook Page | Instagram Professional | LinkedIn (company page) |
|---|---|---|---|
| text only | yes | NO (needs an image or a video) | yes |
| image | JPEG, PNG | JPEG only | JPEG, PNG |
| video | MP4 / MOV | MP4 / MOV, 3 s to 15 min (a Reel) | MP4 / MOV, 3 s to 30 min |
| text limit | 3,000 (this module's cap) | 2,200 (the link counts: it is added to the caption) | 3,000 (the link counts when it travels in the text) |
| link | a link field (text posts) | none clickable | a link share (text posts) |

Track A verifies each number against the platform's current documentation and edits the table in `SocialPlatforms.php` ONLY if the documentation says otherwise (and lists the change in its report); the main session keeps the rest of that file.

## 6. Failure codes (`g2g_social_post_targets.error_code`, `SocialErrorCode` in the TS file)

`token_expired` (the publish permission ended or was revoked), `permission` (the app or person lacks a permission), `not_enabled` (publishing was never enabled for this account, or the connector changed), `media_rejected` (the platform refused the image or video), `content_rejected` (the platform refused the words: policy, duplicate), `rate_limited` (gave up after the attempts), `interrupted` (outcome unknown, `needs_check`), `other`. The first three are fixed by an administrator on the Connectors screen ("Renew publishing"); the screens say so and link to `/ingestion`.

## 7. Time

The server stores UTC and answers ISO 8601 with an offset. The screens send `new Date(local).toISOString()` and show times in the viewer's own zone with its short name (`social-platform.tsx`: `formatWhen`, `zoneLabel`). The organisation zone (`timezone` in the accounts answer) is only a hint. A post is never scheduled in the past (the server refuses, the screens warn first). Week starts on Monday (as the Task Management calendar does).

## 8. The look (tracks C1 and C2; the details are in each brief)

**Mode: Operate** (a person plans and checks work all day). Read `C:\Users\MILAN\.claude\skills\impeccable\reference\{mode-operate.md, operate.md, craft-floor.md, layout.md, animate.md, polish.md}` (the skill's launcher is not installed on this machine: read the reference files directly; do not invent a PRODUCT.md) and, if your tools offer the Skill tool, invoke `web-design-guidelines` and `motion-design`. The three web-searched candidates were Anthropic's own `frontend-design` skill, `impeccable` (installed here, the one used) and community "ui-ux" skills (not installed: unreviewed third-party instructions).

* The existing tokens only (`bg-card`, `text-muted-foreground`, `border-border`, `text-primary` ...; the three `text-social-*` / `bg-social-*/10` classes for a network's logo and tiny chips). No hex, no `rgb()`, no new fonts, nothing in `components/ui/*`, named exports, custom classes prefixed `g2g-`.
* **One signature move: the per-account delivery track.** Wherever a post's accounts are shown in detail, each account is a small horizontal track `Waiting > Publishing > Live` (or `Failed`) with its logo, the account name, the time, a "View post" link, and, when it failed, the reason in plain words plus the fix as a button right there (Retry / Renew publishing / Check the account). The calendar chip is the same story in one glance: the logos of the accounts, the time, the first words, a status icon.
* Refused by the craft floor (do not do): an eyebrow or kicker above headings, nested cards, a card grid as structure, hero-metric tiles, gradient text, one-sided border bars on rounded boxes, glass / blur decoration, emoji or Unicode symbols instead of icons, a modal for something that does not need to interrupt (the composer is a full inline view, not a dialog), pulsing animations, hard offset shadows. Colour is never the only signal (icon + word). Hover, focus-visible, disabled, loading, empty, error and success states for every control. `prefers-reduced-motion` respected. Motion: 150 to 240 ms, `cubic-bezier(0.22, 1, 0.36, 1)`, one authored moment (the drawer / composer entrance), nothing else loops.
* Responsive: works at 390 px (calendar becomes a compact month with dots and a day list under it; the composer stacks with the preview as a second step; the drawer is full width). Touch targets 44 px.

## 9. Known traps (from earlier sessions; read the named memory file when it applies; folder `C:\Users\MILAN\.claude\projects\c--Users-MILAN-Downloads-hp-erp\memory\`)

`fullcalendar-react-flushsync-crash.md` (call `changeView` / `gotoDate` inside `queueMicrotask`, never directly in an effect), `fullcalendar-timegrid-overflow-hidden-clips-events.md`, `dropdown-scroll-in-dialogs.md`, `g2gv0-radix-duplicate-focus-scope.md`, `g2gv0-select-in-radix-dialog-escape-closes-it.md`, `g2gv0-dialog-focus-return-needs-hook.md` (`hooks/use-return-focus.ts`), `g2gv0-react-compiler-memo-trap.md`, `g2g-context-memoization-gotcha.md` (memoise `getLaravelContext()`), `g2gv0-jsx-entity-drops-leading-space.md`, `g2gv0-assert-equal-on-dom-nodes-ooms.md` (use `assert.ok(a === b)`), `feedback-playwright-role-queries-skip-aria-hidden.md`, `g2gv0-turbopack-dev-404-on-existing-route.md`, `g2gv0-npx-eslint-runs-the-wrong-eslint.md`, `g2g-live-mariadb-too-old-for-json.md` (no `json()` columns, live is MariaDB 10.1), `g2g-dompdf-stream-bypasses-cors.md` (return responses through Laravel, not a raw stream), `g2g-event-idempotency-is-a-unique-index.md`.

## 10. Report back (this is all the main session sees)

1. Files added, changed, deleted (paths). 2. What you built and every deviation from your brief, with the reason. 3. Commands you ran with their counts, and every mutation with the test that caught it. 4. Evidence paths (screenshots, outputs) under `hp_erp/Docs/agentic-crm/_evidence/social-2026-12-29/<track>/`. 5. Defects still open (file:line). 6. Requests for files you do not own. 7. Claims tagged verified / read in source / inferred / unverified. The main session re-runs your tests and spot-checks two of your claims.

## 11. Changes made after the tracks started (29 Dec 2026, main session)

* **A video is sent by the server clock, not inside the request.** For a post whose file is a video, `release` with `when: 'now'`, `publish` and `retry` answer `status: 'scheduled'` (after a retry `publishing`); `social:publish-due` (every minute; verified ticking on the live server) sends it. Images and text still go out inside the request and answer `published`. The screens say "Queued: it goes out within a minute".
* **Per-platform video rules:** `SocialCapabilities.video_types` per platform (LinkedIn MP4 only), optional `max_video_mb` (Instagram 300, LinkedIn 500, Facebook none), Facebook `max_video_seconds` 2400. New violation codes `<platform>_video_type`, `<platform>_video_big`, `<platform>_video_long`, `<platform>_video_short`.
* **Every platform API URL comes from configuration** (`social_publishing.meta_graph_base`, `social_publishing.linkedin_api_base`) so a whole publish can be rehearsed against a stand-in server.
* **LinkedIn:** once publishing is enabled for a page, the READING sign-in also asks for the publishing permissions (LinkedIn ends the older token when a different set is granted). `error_code` and `publish_expires_at` are written only when the column exists (a host that has not run the round-2 migration still publishes).
* `social_publishing.stale_minutes` default 15 -> 30; new `video_polls` (2).

