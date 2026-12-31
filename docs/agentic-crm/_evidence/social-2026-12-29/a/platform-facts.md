# Platform facts for Social Media Publishing round 2, track A (publishers)

Read on **2026-12-29** by track A, with WebFetch / WebSearch, on the platforms' OWN documentation only (learn.microsoft.com/en-us/linkedin, developers.facebook.com).
Tags: **verified** = I read the sentence on the page named, on that date. **inferred** = reasoned from verified facts or from the shape of other docs. **unverified** = could not be read or no page says it.
Nothing here was tested against a real account (rule: nothing may reach Meta or LinkedIn). Every figure that the code uses is a named constant or a `SocialPlatforms` table value.

## 0. What changed against the contract's table (`SocialPlatforms.php`)

**No constant in `SocialPlatforms.php` was changed.** Number by number (the contract's section 5 table, then the `RULES` values):

| Value in the table | Official source | Result |
|---|---|---|
| Instagram: no text-only post; image JPEG only | M4 ("JPEG is the only image format supported"); M5 | agrees (verified) |
| Instagram video 3 s to 15 min (`min 3`, `max 900`) | M5 "Duration: 3 seconds minimum, 15 minutes maximum" | agrees (verified) |
| Instagram caption 2,200 characters | M5 "Maximum 2200 characters, 30 hashtags, and 20 @ tags" | agrees (verified) |
| LinkedIn video 3 s to 30 min (`min 3`, `max 1800`) | L4 "Length: Three seconds to 30 minutes" | agrees (verified) |
| LinkedIn image JPEG and PNG | L3 (JPG, GIF, PNG; this module offers JPEG and PNG) | agrees (verified) |
| LinkedIn text 3,000 | no number on the Posts API or schema page (FIELD_LENGTH_TOO_LONG exists) | kept: **unverified** |
| Facebook video `max_video_seconds` 14,400 (4 hours) | **no page I could read states it.** M3 (current Video API error codes) says "Video exceeds 40 minutes" / "File exceeds the 2 GB limit" for the Resumable Upload API; an old v2.7 search summary said 20 minutes by URL | **kept at 14,400, flagged**: the only current limit I could read belongs to a neighbouring API (not `/{page}/videos` + `file_url`), so the documentation does not clearly say otherwise for the call this module makes. If Facebook refuses a long video the target fails as `media_rejected` with Facebook's own words. The caller may lower it to 2,400 (40 min) on the strength of `1363026`. |

Two differences that are not numbers in the table:
- **LinkedIn's Videos API lists MP4 only** (L4); the table lets MOV through for every platform (`VIDEO_TYPES` is global). Not blocked in the publisher (the platform decides, and a processing failure is `media_rejected`); requested of the owner of `SocialPlatforms.php`: a per-platform video type list and a submit-time warning.
- **Instagram Reels are limited to 300 MB** (M5) while this module's own cap (`SOCIAL_MAX_VIDEO_KB`) defaults to 200 MB. Fine by default; a larger cap needs a per-platform size rule.

---

## A. LinkedIn (learn.microsoft.com)

### L1. Posts API: https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/posts-api (page updated 2026-05-13, covers versions 202601 to 202611)
- `POST https://api.linkedin.com/rest/posts`. Every call needs `Linkedin-Version: YYYYMM` and `X-Restli-Protocol-Version: 2.0.0`; header `Authorization: Bearer`. **verified**
- Success is **201** and the new post's id (`urn:li:share:...` or `urn:li:ugcPost:...`) is in the **response header `x-restli-id`** (the body is empty). **verified**
- Body (text, image, video alike): `author`, `commentary`, `visibility: "PUBLIC"`, `distribution: {feedDistribution: "MAIN_FEED", targetEntities: [], thirdPartyDistributionChannels: []}`, `lifecycleState: "PUBLISHED"`, `isReshareDisabledByAuthor: false`. Image or video: `content.media = {id: "urn:li:image:..." | "urn:li:video:...", title?, altText?}`. **verified**
- Link share: `content.article = {source, thumbnail?, title, description?}`. "The Posts API does not support URL scraping": the caller must supply the title. **verified** (page above and https://learn.microsoft.com/en-us/linkedin/marketing/integrations/ads/advertising-targeting/version/article-ads-integrations, schema: `source` required, **`title` required (under 400 characters)**, `description` optional (under 4,086), `thumbnail` optional)
- Scopes: `w_organization_social` ("restricted to organizations where the authenticated member has one of the company page roles ADMINISTRATOR, DIRECT_SPONSORED_CONTENT_POSTER, CONTENT_ADMIN") to post; `r_organization_social` (same roles) to read an organisation's posts. **verified**
- Read back: `GET /rest/posts?author={url-encoded urn}&q=author&count=10&sortBy=CREATED|LAST_MODIFIED` with header `X-RestLi-Method: FINDER` (count at most 100; default view is the published, reader view); `GET /rest/posts/{url-encoded urn}`. "URNs included in the URL params must be URL encoded." **verified**
- The returned `commentary` is in the same "little" text (a typed `#coding` comes back as `{hashtag|\#|coding}`). **verified**
- Link a member can open: `https://www.linkedin.com/feed/update/urn:li:ugcPost:<id>/`. **verified** for `ugcPost`; the same form for `urn:li:share:` is **inferred** (the existing read connector builds it the same way).
- Errors listed for create: 400 (INVALID_URN_TYPE, INVALID_URN_ID, MISSING_FIELD, INVALID_VALUE_FOR_FIELD, **FIELD_LENGTH_TOO_LONG**, INVALID_VALUE_BLANK_FIELD), 401 EMPTY_ACCESS_TOKEN, 403 ACCESS_DENIED, 404, **409 CONFLICT "A write conflict occurred. Retry the request."**, 422 UNPROCESSABLE_ENTITY, 429, 500, 503. **verified**
- Maximum length of `commentary`: **not stated** on the Posts API or the schema page (the 3,000 in the contract matches LinkedIn's own composer). **unverified**

### L2. little text format: https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/little-text-format (updated 2025-10-16)
- Reserved characters, each to be written with a backslash to be plain text: **`|` `{` `}` `@` `[` `]` `(` `)` `<` `>` `#` `\` `*` `_` `~`** (15). The page's grammar: `Text ::= ( NON_RESERVED_CHAR_SEQUENCES | "\\|" | "\\{" | "\\}" | "\\@" | "\\[" | "\\]" | "\\(" | "\\)" | "\\<" | "\\>" | "\\#" | "\\\\" | "\\*" | "\\_" | "\\~" )+`. "All reserved characters need to be escaped with a backslash, even if those characters are not used in one of the supported elements or templates." **verified**
- Elements that are NOT plain text: mention `@[Name](urn:li:organization:123)`, hashtag `#word`, template `{hashtag|\#|word}`. **verified**
- That an unescaped character "cuts a post short" is in our brief; the page only says the characters are read as elements, not as text. **inferred**

### L3. Images API: https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/images-api (updated 2026-06-24)
- `POST /rest/images?action=initializeUpload`, body `{"initializeUploadRequest": {"owner": "urn:li:organization:ID"}}` -> 200 `{"value": {"uploadUrlExpiresAt": ms, "uploadUrl": "https://www.linkedin.com/dms-uploads/...", "image": "urn:li:image:..."}}`. **verified**
- Formats JPG, GIF, PNG; fewer than 36,152,320 pixels. `GET /rest/images/{urn}` -> `status` `WAITING_UPLOAD | PROCESSING | PROCESSING_FAILED | AVAILABLE`. **verified**
- The upload itself ("Upload the Image"), https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/vector-asset-api (updated 2026-01-28): "**Use a PUT method** ... The upload call **requires a valid OAuth token** in the 'Authorization' header. This is different than the upload video call which doesn't accept an OAuth token." The sample answers 201. **verified**. The sample sends no `Content-Type`; the code sends the image's own type. **inferred**
- Permissions to initialise / read: `w_organization_social` (among others). **verified**

### L4. Videos API: https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/videos-api (updated 2026-03-02)
- Limits: "Length: Three seconds to 30 minutes. File size: Between 75kb and 500MB. **File format: MP4.**" (the field table also says "Maximum allowed Videos size is 5GB": the two statements disagree; the code uses the stricter 500 MB, and this module's own cap is 200 MB). **verified**
- `POST /rest/videos?action=initializeUpload`, body `{"initializeUploadRequest": {"owner", "fileSizeBytes", "uploadCaptions": false, "uploadThumbnail": false}}` -> 200 `value`: `video` (urn), `uploadInstructions[]` `{uploadUrl, firstByte, lastByte}`, `uploadToken` (shown as ""), `uploadUrlsExpireAt`. Parts are 4 MB: first 0-4194303, next 4194304-8388607 and so on, sorted by byte range. **verified**
- Each part: `PUT` to its `uploadUrl`, `Content-Type: application/octet-stream`, **no Authorization header**; the response header **`ETag`** is kept. **verified**
- `POST /rest/videos?action=finalizeUpload`, body `{"finalizeUploadRequest": {"video": urn, "uploadToken": "", "uploadedPartIds": [etag, ...]}}` (same order as the parts; the page's example turns `ETag: "e4383924..."` into `"e4383924..."` without the quotes) -> 200. **verified**
- Status: `GET /rest/videos/{url-encoded urn}` -> `status` `WAITING_UPLOAD | PROCESSING | PROCESSING_FAILED | AVAILABLE`, and `processingFailureReason` when failed. **verified**
- Upload URLs: "Typically URLs expire 30 days from the time an upload is initialized"; an expired URL gives 401 (field table) / 400 EXPIRED_UPLOAD_URL (error table). **verified**

### L5. Post schema: https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/post-api-schema (updated 2026-04-30)
`commentary` required; `visibility` PUBLIC | CONNECTIONS | LOGGED_IN | CONTAINER; `feedDistribution` NONE | MAIN_FEED; `lifecycleState` PUBLISHED is the only value accepted on create. **verified**

### L6. Versioning: https://learn.microsoft.com/en-us/linkedin/marketing/versioning (updated 2026-11-16) and error handling https://learn.microsoft.com/en-us/linkedin/shared/api-guide/concepts/error-handling (updated 2025-03-26)
- Latest version is 202611; each version is supported for at least one year; "the latest version is not applied by default" (a call without the header is refused); 202601 sunsets on 2027-01-15; a sunset version answers **426**. The configured `LINKEDIN_API_VERSION` default **202610 is a supported version** (until about October 2027), so it was not changed. **verified**
- 401 covers empty, invalid, expired and **revoked** tokens; 403 = no permission; 404; 405; 426; 429 ("Resource level throttle limit for calls to this resource is reached."); 500; 504. **verified**

### L7. Rate limits: https://learn.microsoft.com/en-us/linkedin/shared/api-guide/concepts/rate-limits (updated 2025-08-20) and https://learn.microsoft.com/en-us/linkedin/marketing/community-management/community-management-overview (updated 2026-05-15)
- Limits are per application and per member **per 24 hours, reset at midnight UTC**; over the limit = **429**. Standard limits are not published. Community Management API Development tier: **500 calls per app and 100 per member** (the FAQ states the new defaults). So a 429 can last until midnight UTC: the code backs off an hour at a time and keeps polling to a minimum. **verified**

### L8. OAuth: https://learn.microsoft.com/en-us/linkedin/shared/authentication/authorization-code-flow (updated 2026-05-15)
- Authorization: `GET https://www.linkedin.com/oauth/v2/authorization` with `response_type=code`, `client_id`, `redirect_uri` (must equal a registered one), `state`, `scope` ("URL-encoded, **space-delimited**", sample `%20`). The code lives 30 minutes. Cancel gives `error=user_cancelled_login | user_cancelled_authorize`. **verified**
- Token: `POST https://www.linkedin.com/oauth/v2/accessToken` (form): `grant_type=authorization_code`, `code`, `client_id`, `client_secret`, `redirect_uri` -> `access_token`, **`expires_in` (every token has a 60-day life, 5,184,000 s)**, `scope` (documented as space-delimited; real answers are often comma-separated: the code accepts both, **inferred**), `refresh_token` / `refresh_token_expires_in` only for partners that have it. **verified**
- **"If you request a different scope than the previously granted scope, all the previous access tokens are invalidated."** (same page, "Access Token Scopes and Lifetime"). **verified** as a sentence; the real behaviour is **unverified**. It matters here: the read connector asks for `r_organization_social` only, the publish step asks for `r_organization_social w_organization_social`. See "Open defects" in the report.
- Refresh: https://learn.microsoft.com/en-us/linkedin/shared/authentication/programmatic-refresh-tokens (updated 2025-10-08): only for approved Marketing Developer Platform partners; access token 60 days, refresh token fixed at 365 days; `POST /oauth/v2/accessToken` with `grant_type=refresh_token`, `refresh_token`, `client_id`, `client_secret`; an invalid, expired or revoked refresh token answers 400 `invalid_request`. **verified**

---

## B. Meta (developers.facebook.com)

### M1. Page videos: https://developers.facebook.com/docs/graph-api/reference/page/videos/ (reference shown for v26.0 / v27.0)
- `POST /{page_id}/videos`. `file_url`: "Accessible URL of a video file. Cannot be used with `upload_phase`." `description`; `title`; **`published`**: boolean, "Default `true`. Whether a post about this video is published. Non-published videos cannot be backdated."; `scheduled_publish_time` 10 minutes to 6 months. Returns `id` (numeric string) and `success`. **verified**
- Needs a Page token of a person with the `CREATE_CONTENT` task plus `pages_manage_posts`, `pages_read_engagement`, `pages_show_list` (the same publish permission the Facebook Page connector already asks for). **verified**
- Error codes listed for this edge: 100, 190, 200, 210, 368, **382** (file too small), **389** ("Unable to fetch video file from URL"), **6000**, **6001** (upload problems). **verified**
- No maximum file size or length is stated on this page. **verified** (absent)
- Whether a video created with `published=false` can later be published with a second call (`POST /{video-id}` `published=true`) is **not written on any page I could open**. The code therefore uses ONE call, the documented default (`published=true`), and treats that call as the "visible" one. **unverified** (the two-step idea)

### M2. Video status: https://developers.facebook.com/documentation/video-api/guides/reels-publishing (the `.md` form of the same address also opens)
- `GET /{video-id}?fields=status` -> `status.video_status` = `error | expired | processing | ready | uploading | upload_failed | upload_complete`; `uploading_phase`, `processing_phase`, `publishing_phase` each with `status` and, on failure, an `error` object with a `message` (example: "Resolution too low. Video must have a minimum resolution of 540p."). "`ready`: the video can be published"; "`error`: An error occurred during the processing or publishing phase"; "`expired`: The video is expired and must be uploaded again". **verified** (for the Reels flow); that a plain `/videos` upload exposes the same field is **inferred**.
- Hosted file (`file_url`) rules, same page: http and https only; "urls requiring authentication are not currently supported"; sites that restrict access with robots.txt are rejected, so **`facebookexternalhit/1.1` must be allowed**; Meta CDN (fbcdn) addresses are rejected. **verified**
- Reels API for Pages (`/video_reels`, which this module does NOT use): 30 API-published posts per 24 h. **verified**

### M3. Video limits: https://developers.facebook.com/documentation/video-api/reference/error-codes (and `.md`)
- 1363023 "File exceeds the 2 GB limit"; **1363026 "Video exceeds 40 minutes"**; 1363022 under 1 KB; 1363025 under 1 second; 1363024 unsupported format. These are the upload-session errors of the Resumable Upload API. **verified**
- An older search summary of the v2.7 "Group videos" reference said uploads by URL are capped at 1 GB / 20 minutes and resumable ones at 1.5 GB / 45 minutes; I could not open that page (the fetch returned an index). **unverified**
- The graph "Video upload limits" reference (https://developers.facebook.com/docs/graph-api/reference/video-upload-limits/) lists only the fields `length` and `size`, no numbers. **verified** (absent)
- The contract's 4 hours (14,400 s) for Facebook is written on **no page I could read**. **verified** (absent)

### M4. Instagram content publishing: https://developers.facebook.com/documentation/instagram-platform/content-publishing.md
- Two steps: `POST /<IG_ID>/media` (container) then `POST /<IG_ID>/media_publish` with `creation_id` -> `{"id": "<IG_MEDIA_ID>"}`. "We cURL media used in publishing attempts, so the media must be hosted on a publicly accessible server at the time of the attempt." **verified**
- Status: `GET /<IG_CONTAINER_ID>?fields=status_code` -> `EXPIRED` (not published within 24 hours), `ERROR`, `FINISHED`, `IN_PROGRESS`, `PUBLISHED`. "We recommend querying a container's status once per minute, **for no more than 5 minutes**." Video uploads are asynchronous: confirm `status_code` = `FINISHED`. If `media_publish` does not return an id, read `status_code`. **verified**
- "JPEG is the only image format supported." **verified**
- Rate limit: "Instagram accounts are limited to **100** API-published posts within a 24-hour moving period" (Requirements section) while the carousel section says 50 (the page contradicts itself); the 400-containers-per-24h limit is on the media reference. **verified** (both sentences)
- Needs `instagram_basic`, `instagram_content_publish`, `pages_read_engagement` (Facebook Login). **verified**

### M5. IG User media: https://developers.facebook.com/documentation/instagram-platform/instagram-graph-api/reference/ig-user/media.md
- Reel container: `media_type=REELS`, `video_url`, `caption`, `share_to_feed` ("reels only"; true = the reel can appear in Feed and Reels tabs), `cover_url`, `thumb_offset`. The listed `media_type` values for the call are `CAROUSEL`, `REELS`, `STORIES` (no plain `VIDEO`); a search summary of an older page said `VIDEO` stopped on 2023-11-09. **verified** (the list), **unverified** (the date)
- **Reel specs: container MOV or MP4; H.264 or HEVC; AAC; 23 to 60 fps; width up to 1920; aspect ratio 0.01:1 to 10:1 (9:16 recommended); duration 3 seconds minimum, 15 minutes maximum; file size 300 MB maximum.** **verified**
- Image: JPEG, 8 MB, aspect 4:5 to 1.91:1, width 320 to 1440. Caption: 2,200 characters, 30 hashtags, 20 @ tags. **verified**
- Containers expire after 24 hours. **verified**

### M6. IG container and error codes: https://developers.facebook.com/documentation/instagram-platform/instagram-graph-api/reference/ig-container.md and https://developers.facebook.com/documentation/instagram-platform/instagram-graph-api/reference/error-codes
- `status`: "Publishing status. If `status_code` is `ERROR`, this value will be an error subcode." **verified**
- Subcodes the code recognises: 2207026 (code 352) unsupported video format, use MOV or MP4; 2207052 (9004) media could not be fetched from the address; 2207004 (36000) image over 8 MiB; 2207005 (36001) image format; 2207009 (36003) image shape; 2207010 (36004) caption too long; 2207003 (-2) download timed out, retry; 2207020 (-2) media expired; 2207053 (-1) unknown upload error, mostly video, make a new container; 2207001 / 2207032 (-1) Instagram server error, retry; 2207008 (24) container missing or expired, retry 1-2 times after 30 s to 2 min; 2207027 (9007) media not ready, check the status; **2207042 (code 9) daily publishing limit reached, retry the next day**; 2207050 (25) account inactive or restricted; 2207051 (4) action flagged as spam. **verified**

### M7. Graph error handling: https://developers.facebook.com/docs/graph-api/guides/error-handling
Code 1 and 2 temporary (wait and retry); 4, 17, 341 throttling; 368 blocked for policy; 506 duplicate post; 10 and 200-299 permission; 102 and 190 expired or invalid token (subcodes 458, 459, 460, 463, 464, 467, 492); error object fields `message`, `code`, `error_subcode`, `error_user_msg`, `fbtrace_id`. `is_transient` is **not** documented there (the existing code already treats it as "do not repeat"). **verified**

### M8. Facebook video permalink
`permalink_url` on a **video** is not listed on the Video node page I could open (a search summary said it is a Post field). The code asks for it on the video and, if it comes back as a path, puts `https://www.facebook.com` in front; if nothing usable comes back the permalink stays empty (it never invents one). **unverified** / **inferred**

---

## C. How an answer is classified (definite refusal / wait / unclear) and the plain word it leaves

An answer to the call that makes a post visible is one of: **ok**, **refused** (certainly not posted), **rate limited** (certainly not posted, try later), **unclear** (may have been posted: NEVER repeated; the page is searched, and if the post is not found a person decides). Only the codes in the "refused" row count as "certainly not posted"; everything unfamiliar is "unclear".

### Meta (Facebook Page photo / text / video, Instagram container and publish)
| Answer | Class | Plain word |
|---|---|---|
| HTTP 429, or error code 4, 9, 17, 32, 341, 613 (M7); subcode 2207042 "daily publishing limit" (M6) | rate limited (30 min; 60 min for 2207042) | `rate_limited` once the attempts run out |
| HTTP 5xx, `is_transient: true`, a dropped connection, an answer without an id, codes 1, 2, negative codes (-1, -2: 2207001, 2207003, 2207032, 2207053), 24 | **unclear** | `interrupted` (needs a person) |
| 190 / 102 (any subcode 458-467) | refused, and the connector is marked **expired** | `token_expired` |
| 10, 200-299 | refused | `permission` |
| 368, 506 (duplicate), 36004 (caption too long), subcode 2207040 | refused | `content_rejected` |
| 324, 352 (unsupported video format, subcode 2207026), 382, 389 (cannot fetch the file), 6000, 6001, 9004 (2207052), 36000, 36001, 36003 | refused | `media_rejected` |
| 100 | refused | `media_rejected` when the post has a file, else `content_rejected` |
| any other definite code | refused | `other` |

Instagram container `status_code`: `FINISHED` publish; `IN_PROGRESS` wait; `ERROR` / `EXPIRED` failed `media_rejected` with the plain reason for the subcode in `status`; `PUBLISHED` look the post up. Facebook video `status.video_status`: `ready` live; `processing`, `uploading`, `upload_complete` or unreadable = wait (never failure); `error`, `upload_failed` failed `media_rejected` with Facebook's own message; `expired` failed `other`. Giving up while Facebook still says processing is `needs_check` (`interrupted`): Facebook accepted it and may still show it.

### LinkedIn (text, link card, picture, video)
| Answer | Class | Plain word |
|---|---|---|
| HTTP 429 (daily limit, resets 00:00 UTC) | rate limited (60 min) | `rate_limited` once the attempts run out |
| HTTP 5xx, 408, **409 ("A write conflict occurred. Retry the request.")**, a dropped connection, 201 without `x-restli-id` | **unclear** (the documented "retry" for 409 is deliberately NOT followed on the post call) | `interrupted` |
| 401 on a call that carries the token | refused, connector marked **expired** | `token_expired` |
| 401 / 403 / 404 on sending a video part (the upload address expired, L4) | not about the person: the upload starts again | none, until the attempts run out |
| 403 | refused | `permission` |
| 426 (version retired) | refused | `other` |
| 400 / 422 with "duplicate", "commentary", "too long" | refused | `content_rejected` |
| 400 / 413 / 415 / 422 while registering or sending a file, or a message that names image, video, media, asset, file | refused | `media_rejected` |
| asset status `PROCESSING_FAILED` | failed (with `processingFailureReason`) | `media_rejected` |
| asset status `PROCESSING`, `WAITING_UPLOAD`, unreadable | wait (two reads per run, then a back-off of 2 minutes) | none |
| asset status 404 | the upload is forgotten: send it again | none |
| 401 / 403 when reading an asset's status | refused | `token_expired` / `permission` |

## D. Decisions that follow from the facts (for the report)

1. **Facebook video = one visible call.** `POST /{page-id}/videos` with `file_url`, `description`, `published=true` is the call that can make the post appear; the video id it returns is kept in `container_id` and only polled (`status.video_status`) afterwards. A processing `error` is a certain "not posted" (`failed`, `media_rejected`). Giving up while it is still processing is `needs_check`, never `failed`, because Facebook accepted it and may still show it. (M1, M2)
2. **Instagram video = Reel**: container `media_type=REELS`, then the same publish call as an image. (M4, M5)
3. **LinkedIn token life is 60 days, no refresh for this app** (refresh only for approved partners): the date in `publish_expires_at` drives the warning; a refresh token, if one ever arrives, is used about two days before the end. (L8)
4. **LinkedIn rate limits are daily and small on the Development tier** (100 calls per member): at most two status reads per run, an hour of back-off after a 429. (L7)
5. **LinkedIn commentary is escaped completely** (15 characters, section L2); typed `#tags` therefore appear as plain text (not clickable). The hashtag template could be added later.
6. **Link share title**: the Posts API does not read the web address, so the card's required title is the address's host name. (L1)
7. **A post whose Facebook video is accepted but still processing stays "publishing"** (its target waits with "publish started" written). The screens already treat "publishing" as locked, so nobody can edit it (an edit replaces the targets and would upload the video a second time) or unschedule it while the first upload is on its way to the Page. (M1, M2)
8. **LinkedIn tokens and scope changes.** L8 says that asking for a different scope invalidates the earlier tokens. The read connection asks for `r_organization_social`, the publish sign-in asks for both scopes, so enabling publishing (or later reconnecting for reading) may end the other token. The code follows the brief (the publish sign-in writes only `publish_*`); the fix needs one change outside track A, see "Open defects" in the report. **unverified** in practice.
9. **A video part is sent WITHOUT the token, a picture WITH it** (L3, L4, vector-asset-api): each is a documented difference and each has a test and a mutation proof.
