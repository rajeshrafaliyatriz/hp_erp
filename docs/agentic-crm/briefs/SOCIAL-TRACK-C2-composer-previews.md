# Track C2: composer, platform previews, media upload, scheduling (front end)

Read `COMMON-RULES.md` (front-end parts), `SOCIAL-CONTRACT.md` (especially sections 0, 1, 4, 5, 7, 8, 9), `g2gv0/docs/frontend/design-tokens.md`, then the code: `services/social/index.ts` (types and every call you make), `components/domain/crm/social/social-platform.tsx` (platform and status look, time helpers: use them, do not duplicate), `components/domain/crm/social/social-composer.tsx` (the STUB whose exported name and props you keep exactly), the OLD `components/domain/crm/social-posts-view.tsx` (its `PostDialog` is what works today: keep every capability).

## What you build

`SocialComposer` (props in the stub file) is **the whole screen for writing a post**: an inline, full-width editor with a live preview, not a dialog. Track C1's workspace shows it in the main area with a back link; you render the composer's own header.

```
Header   <- Back   New post | Edit post  [status chip]            [ Save draft ]  [ primary action(s) by role ]
Left     1 Post to        account picker (cards/chips): logo, name, state; unavailable accounts disabled WITH the reason
         2 Write          text area + per-platform character counter, link field, hashtags/emoji are just text
         3 Add media      one image OR one video: drop zone, picker, thumbnail/video preview, upload progress, remove
         4 When           Publish now | Schedule for [date] [time] (viewer's zone shown) | (writers) "Preferred date, an administrator confirms"
         5 Checks         "Ready to send" list: each platform's rule as a line with a tick or a plain warning (see below)
Right    Live preview     tabs for the SELECTED platforms only; the preview of the post exactly as that network shows it
```
On a narrow screen the preview becomes a second step (a "Preview" toggle) and the primary action bar sticks to the bottom.

### Account picker
All accounts from `accounts` (`platform`, `account_name || name`). A ready account is selectable. A not-ready one is shown but disabled with ONE plain sentence: `publish_status` null -> "Publishing is not switched on. An administrator does this on the Connectors screen."; `expired` / `refused` / `needs_reconnect` -> "Publishing needs renewing on the Connectors screen." (link `/ingestion`). Warn (still selectable) when `publish_expires_at` is within a week. If the post being edited has an account that no longer exists, say so (the old screen did). Max accounts = `limits.max_accounts`. Remember the previous choice for new posts (localStorage, wrapped in try/catch) but never when editing.

### Text, link and counters
`maxLength` is not enforced by the textarea (people paste); show a counter per SELECTED platform (`capabilities.max_chars`), the most restrictive one highlighted, turning amber at 90 % and red over the limit, and an exact sentence ("Instagram allows 2,200 characters; this is 2,317"). Count the way the server does (`lib/social/content-rules.ts`: the link is added to the text for Instagram always and for the others when a file is attached; this is `SocialPlatforms::text` in PHP: mirror it exactly and test it). Link field is optional, must be a valid https/http URL.

### Media (image or video, one per post)
Pick or drop. Image: JPEG/PNG up to `limits.max_image_mb` (Instagram needs JPEG: say so only when Instagram is selected). Video: MP4 or MOV up to `limits.max_video_mb`; read the duration, width and height in the browser (`<video preload="metadata">`) and check them against the selected platforms' `min/max_video_seconds` before sending; show a thumbnail frame or the video itself with controls. Upload progress through the `onProgress` argument of `socialService.create/update` (a real progress bar with percent and a Cancel, which aborts the request). A server refusal (including HTTP 413) is shown in the server's sentence. Removing a file that is already on the post sets `removeMedia`. Choosing a new file replaces the old. Show `mediaSummary`.

### When (manual and automatic publishing)
* Administrator (`viewer.canDecide`): **Publish now** (with a confirm that names the accounts) or **Schedule** (date + time, in the viewer's own zone with the zone name printed beside it, "Tue 12 Jan 2027, 10:30 am IST"; must be in the future; step 5 minutes; quick choices "Tomorrow 9:00", "Next Monday 9:00" as plain buttons). The primary action for a draft is `socialService.release` (one step: submit, approve, schedule/publish) after saving, so an administrator is never made to click four times. When `requireSecondApprover` is on and this administrator wrote the post, say "Another administrator must approve this" and offer **Submit for approval** only.
* Writer (not `canDecide`): **Submit for approval** (after saving), with an optional **Preferred date** (saved as `plannedFor`, shown to the administrator, who still decides).
* Editing a scheduled post: Save returns it to a draft on the server (that is the rule). For an administrator the primary button is **Update schedule** = save, then `release` with the same time; for a writer **Save and resubmit**. Say plainly beforehand: "Changing a scheduled post needs approval again."
* A locked post (`post.locked`) is never opened here; if it is, show it read-only with the reason.
* After every successful call call `onSaved(post)`; after a delete `onSaved(null)`; `onClose` leaves. Unsaved changes: ask before leaving (a small confirm), and guard the browser's own unload. Save draft keeps the person in the composer ("Saved" with a time); it does not close it.

### Checks panel (platform rules, plain words, live)
One line per rule that applies to the SELECTED platforms, mirrored from the server's `SocialPlatforms::violations` (put the same rules in `lib/social/content-rules.ts` with a test table that matches the PHP cases listed in the contract section 5): Instagram needs an image or a video; Instagram image must be JPEG; text length per platform; video length per platform; no account chosen; an account that cannot publish; a past time. Blocking problems stop the primary button and say which line to fix (and scroll to it); advisories do not. Everything ticked reads "Ready to send".

### Platform previews (`social-previews.tsx`; make them convincing, they are the delight of this screen)
One component per network, drawn with the app's tokens (not copies of the networks' own colours except the logo): **Facebook** (page avatar from the first letter of the account name, name, "Just now" or the scheduled time, the text with "See more" after 5 lines, a link card for a link post, the image full width or the video with a play badge, a Like / Comment / Share row), **Instagram** (square-cropped image preview as Instagram will show it, header with the account, the caption cut after 125 characters with "more", the heart / comment / send row; a video shows a 9:16 Reel frame with a play badge), **LinkedIn** (company page header with "Followers" line, the text with "...see more" after 3 lines, a link card, the image or video, a reaction row). A tab bar of only the selected platforms, with the platform logo; the tab of a platform with a blocking problem carries a warning dot. The preview reflects the typed text, the link, the picked file (an object URL, revoked on change) and the account name at once, with no server round trip. Empty state when nothing is selected: "Choose an account to see how it will look."

### Quality bar
Labels on every control, focus-visible rings, `aria-live` for the counters and the upload progress, errors next to the field, never colour alone, 44 px touch targets, `prefers-reduced-motion`. No `window.alert`. The Radix traps in the contract's section 9 apply to any Popover / Select you use (the schedule quick-choices should be plain buttons, not a Select, to avoid them).

## Files and structure
Your files are listed in the contract. Split the composer into small files (account picker, media uploader, schedule picker, checks, previews, the composer itself), pure logic in `lib/social/content-rules.ts` and `lib/social/composer-*.ts` with `node:test` tests (counting, platform rules, quick dates, deciding the primary action by role and status, building the `SocialPostInput`), and jsdom behaviour tests for the composer with `socialService` stubbed (`release` is called with `'now'` or an ISO time; a writer gets Submit for approval; a blocked check disables the primary button; `onSaved` is called; a refusal shows the server's sentence).

## Visual work
Build, then LOOK: Playwright + Edge on `http://localhost:3110/social-harness/composer` (a temporary page you create under `app/social-harness/composer/` that renders `SocialComposer` with realistic fixture props: three accounts (Facebook ready, Instagram ready, LinkedIn "Renew publishing"), an administrator viewer and a writer viewer chosen by `?as=writer`, and a post to edit chosen by `?post=draft|scheduled|failed`; API calls answered by `page.route` fixtures). Check 1440 / 1024 / 768 / 390 px, an Instagram post without an image (blocked), a 2,400-character text with Instagram and LinkedIn selected, a video that is too long, an upload in progress, a refused upload, writer and administrator, edit of a scheduled post. Screenshots into `_evidence/social-2026-12-29/c2/`. Fix what you see. Apply the Operate-mode rules and the craft floor (contract section 8).

## Done means
Your tests pass, `tsc` shows no error in your files, eslint clean on your files, the screenshots exist and you looked at them, every capability of the old `PostDialog` that still applies is present (save, submit, delete, image replace/remove, schedule, retry stays in the drawer), the harness folder `app/social-harness/composer` is listed in your report (the main session deletes it), and the report of the contract's section 10.
