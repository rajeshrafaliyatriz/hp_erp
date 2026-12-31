# Social agent: contract (29 Dec 2026)

One agent inside CRM > Marketing > Social Media Publishing. It writes a post for a product, makes the picture (free AI model, designed card when credit is finished), optionally a short video, and either leaves the post for a person or, only when allowed, schedules it. A daily agent does it every day.
Plan: `C:\Users\MILAN\.claude\plans\sunny-sparking-trinket.md`. Every track builds against THIS file; if something here is wrong, tell the lead, do not invent a second shape.

## Rules for every track
- ONE shared working tree per repo (hp_erp on `Milan-2`, g2gv0 on `milan1`), shared with other sessions. Edit only the files you own. NEVER run `git add`, `commit`, `stash`, `reset`, `checkout`, `clean`, `rebase`, `merge`, `pull`: the lead commits through a private index. No worktrees, no clones, no agents starting agents.
- Docs and evidence go under LOWERCASE `docs/agentic-crm/_evidence/social-agent-2026-12-29/<track>/` (never `Docs/`).
- Nothing is ever published to a real network. Tests use `Http::fake` / fakes. Never print, log, store or commit a key or token (HF, Cloudflare, Gemini, DeepSeek come from `.env`).
- Unique temp/scratch names start with your track prefix (`bec-`, `bem-`, `fep-`, `fed-`).
- Tag claims in your report: verified (you ran it), read in source, inferred, unverified.

## Database (applied on dev; db3 later by the lead). One migration `2027_02_08_090000_create_g2g_social_agent_tables`
- `g2g_social_agents`: id, sub_institute_id, name, status (`active`|`paused`), product_ids (csv of product keys, empty = agent picks), connector_ids (csv), run_time (`HH:MM` = the time the post goes out), timezone, weekdays (7 chars Mon..Sun, 1 = runs), approval (`review`|`auto`), picture_mode (`auto`|`photo`|`card`), video tinyint, brief text, last_run_on date, created_by, timestamps.
- `g2g_social_agent_runs`: id, sub_institute_id, agent_id NULL, user_id NULL, source (`manual`|`daily`), product_ref, brief, options LONGTEXT(JSON), status (`writing`|`picture`|`video`|`ready`|`done`|`failed`), steps LONGTEXT(JSON), draft LONGTEXT(JSON), post_id NULL, llm_provider, image_provider, image_note, error_code, error, run_date NULL, claim_token, started_at, finished_at, timestamps; UNIQUE (agent_id, run_date).
- `g2g_social_posts.agent_run_id` bigint unsigned NULL.
- Live is MariaDB 10.1: no JSON columns, no `Schema::hasTable` in new commands (use `SchedulerGuards::tableIsThere()`).

## PHP seams (already written; do not change signatures)
`App\Domain\Social\Agent\AgentDraft` (fields headline, caption, hashtags[], cta, imagePrompt, kicker, icon, motif, theme, product, scheduleWhen, publishWithoutReview; `message()`, `toArray()`, `fromArray()`), `Picture\PictureMaker::make(AgentDraft, string $mode, int $tenant): PictureResult` (modes `card`|`photo`|`auto`; `PictureFailed`), `Video\VideoMaker::status(): {available, reason}` and `make(PictureResult, AgentDraft, int $tenant): VideoResult` (`VideoFailed`). Implementations by BE-Media: `Picture\PictureChain`, `Video\FfmpegVideoMaker`, `Card\CardRenderer`. Config: `config/social_agent.php`.

## Run (the one JSON object both ends use)
```
Run {
  id, status: 'writing'|'picture'|'video'|'ready'|'done'|'failed',
  source: 'manual'|'daily', agent_id: number|null,
  product: { key, label } | null, brief: string,
  draft: Draft | null,                       // present from the end of phase A
  steps: [ { key: 'write'|'picture'|'video'|'ready', state: 'waiting'|'working'|'done'|'skipped'|'failed', note: string|null } ],   // always 4, fixed order
  picture: { url, provider: 'huggingface'|'cloudflare'|'pollinations'|'card', note: string|null } | null,
  video: { state: 'off'|'working'|'ready'|'failed'|'unavailable', url: string|null, duration_ms: number|null, note: string|null },
  schedule: { when: ISO|null, from: 'words'|'picker'|null },
  review: { asked: 'review'|'auto', effective: 'review'|'auto', note: string|null },   // effective may be downgraded: the note says why in one plain sentence
  llm: 'deepseek'|'gemini'|null,
  connector_ids: number[], picture_mode: 'auto'|'photo'|'card', want_video: boolean,
  post: { id, status } | null,
  error: { code, message } | null,           // message is one plain sentence
  created_at, finished_at
}
Draft { headline, caption, hashtags: string[], cta, image_prompt, kicker, icon, motif, theme, product, schedule_when: ISO|null, publish_without_review: boolean }
RunSummary { id, status, source, agent_id, product_label, headline, image_provider, post: {id,status}|null, error: {code,message}|null, created_at }
Agent { id, name, status: 'active'|'paused', product_keys: string[], connector_ids: number[], run_time: 'HH:MM', timezone, weekdays: '1111111', approval: 'review'|'auto', picture_mode, video: boolean, brief: string, last_run: RunSummary|null, next_run_at: ISO|null, created_by_name: string|null }
```
Times are ISO 8601 with an offset. Every answer is `{ status: 1, data: ... }`; a refusal is the existing social refusal JSON (HTTP 4xx, `message` is one plain sentence, `reason` a word), which `ApiError` already carries.

## API (inside `Route::prefix('social')`, same `api.token` + `platformright:/module/crm/marketing/social-posts,*` rights; tenant and user come from the token)
- `GET agent/options` (view) -> `{ enabled, products: [{key,label,summary,live}], video: {available, reason}, picture: { providers: [{key,label,configured}], card: true }, can_publish_without_review: boolean, timezone, runs_left_today: number, examples: string[] }`. `products` = the tenant's Product Portfolio; `summary` one plain line; `live` = readiness is "Live"; `examples` = 3 instructions built from the real product names.
- `POST agent/runs` (add; throttle 5/min) body `{ product_key: string|null, brief: string (<=1000), connector_ids: number[], picture_mode, video: boolean, when: ISO|null, review: 'review'|'auto' }` -> 201 `Run` AFTER phase A (draft written, status `picture`), or `Run` with status `failed` and `error`. `when` = a time chosen in the picker; null lets the user's WORDS decide ("post on 2 Jan at 10 am", "publish without review").
- `GET agent/runs/{id}` (view) -> `Run` (the screen polls every 3 s while status is `picture`/`video`).
- `POST agent/runs/{id}/picture` (add) `{ mode }` -> `Run` (back to `picture`: new picture, and the video again when wanted).
- `POST agent/runs/{id}/accept` (add) `{ action: 'draft'|'submit'|'release', when?: null|'now'|ISO, caption?, hashtags?: string[], headline?, connector_ids?: number[], attach?: 'picture'|'video' }` -> `{ post: SocialPost, downgraded: null | { to: 'submit'|'draft', reason: string } }` (`SocialPost` = the existing shape). `release` needs an administrator, ready accounts, a future time (or `now`), and `require_second_approver` false; otherwise the server downgrades to `submit` (waiting for approval, `planned_for` = the time) and says why. `submit` needs at least one account.
- `GET agent/runs?agent_id=&limit=20` (view) -> `{ runs: RunSummary[] }`.
- `GET agent/agents` (view) -> `{ agents: Agent[] }`; `POST agent/agents` (add) `{ name, product_keys, connector_ids, run_time, timezone?, weekdays?, approval, picture_mode, video, brief }` -> `Agent` (`approval: 'auto'` only for an administrator, else 422); `POST agent/agents/{id}/run-now` (edit) -> `Run`; `POST agent/agents/{id}/status` (edit) `{ status }` -> `Agent`; `DELETE agent/agents/{id}` (delete).

## How a run works
Phase A (inside the POST, 5-10 s): product context + brief -> LLM (DeepSeek, Gemini backup) -> strict-validated `Draft` -> status `picture`. Phase B (background, a detached `php artisan social:agent-work {run}` started right after phase A, and re-picked by `social:agent-tick` every minute if it stalls): picture, then the video when wanted -> `ready`. The picture/video are stored through `SocialMediaStore` as soon as they exist (so the preview URL is public) and their media fields are kept in `options.media_*`; accept builds the post from them. Daily agents: the tick starts a run `lead_minutes` before the agent's `run_time` (local time, weekday allowed, once per `run_date`, kill switches respected); result = `submit` (waiting for approval, `planned_for` = run_time) unless `approval = auto` and the creator is still an administrator, then `release` at run_time.

## Plain-words rules (all copy the user sees)
One short sentence, no jargon, no "AI-powered". Names of states: "Writing the post", "Making the picture", "Making the video", "Ready to check". The agent speaks as "The agent wrote this. Read it before it goes out."
