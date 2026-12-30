# Social Media Publishing: delete and edit a post that is already on the network (30 Dec 2026)

Owner's ask: "a post that was already posted: delete it, or edit it, from the Social Media Publishing screen".

## What the networks allow (read from their own docs on 30 Dec 2026; none of it tried on a real account yet)

| Network | Delete | Edit text | Why |
|---|---|---|---|
| LinkedIn page | yes | yes (the words only; never the picture or video) | Posts API: `DELETE /rest/posts/{urn}` (header `X-RestLi-Method: DELETE`, 204) and `POST /rest/posts/{urn}` with `X-RestLi-Method: PARTIAL_UPDATE` and `{"patch":{"$set":{"commentary":"..."}}}` (204). Same `w_organization_social` grant we already hold. |
| Facebook Page | yes | yes (the words only) | Page Post node: `DELETE /{page_post_id}`, `POST /{page_post_id}` with `message`. The Meta page says delete is for "select developers" through the API: if Meta refuses, the screen shows Meta's words and the link to delete by hand. For a Page video the id is the video's id (`POST /{video_id}` with `description`, `DELETE /{video_id}`; Meta's own page for the video node is silent on both, so the first real use is the test). |
| Instagram | no | no | Caption cannot be edited by any API. Delete exists only with the permission `instagram_manage_contents`, which this app does not ask for. Screen says: "Instagram does not let other apps change or delete a post. Open it in Instagram." + link. |
| YouTube | no | no | `videos.update` / `videos.delete` need the scope `youtube` or `youtube.force-ssl`; the grant we hold is `youtube.upload` + `youtube.readonly`. Screen says: "Changing or deleting a YouTube video needs a permission this app does not ask for yet. Use YouTube Studio." + link. |

## Rules

- Only an administrator (same group as approve / publish: `profile:admin`) and a person with the screen's `edit` / `delete` right.
- Delete is irreversible on the network: the request must carry `confirm: true`, else 409 `confirmation_required`.
- The record stays: a deleted account is NOT removed from our tables. Its target gets status `removed`; the post's history gets a line. When every account of a post is removed the post's status is `removed`; a mix stays `published`.
- Only a target in status `published` with a saved post id may be deleted or edited.
- Edit is one text for the whole post. It is sent to every published account that allows it (LinkedIn, Facebook); the others are reported as skipped. The saved text of the post becomes the new text if at least one account took it; the history says exactly which account took it and which did not.
- Nothing is posted, deleted or edited on a real account by any test or by development.

## API (all inside `Route::prefix('social')`, same auth as the other routes; errors are the usual `{status: 0, code, message}`)

`POST /api/social/posts/{id}/targets/{targetId}/remove`   body `{ "confirm": true }`
 -> 200 `{ status: 1, data: <post>, message: "Deleted from LinkedIn." }`
 -> errors: 409 `confirmation_required`, 409 `wrong_status` (not published), 422 `not_supported` (Instagram, YouTube; message = the sentence above), 422 `no_post_id`, 409 `not_enabled` / `token_expired` (publish permission), 422 `refused` (the network refused: message carries its words), 429 `rate_limited`, 502 `unclear` ("The network did not give a clear answer. Look at the account, then try again; deleting twice is safe.").

`POST /api/social/posts/{id}/edit-published`   body `{ "message": "new words" }`
 -> 200 `{ status: 1, data: <post>, results: [ { target_id, platform, account_name, outcome: "updated" | "failed" | "skipped", message: string | null } ] }`
 -> 422 `not_supported` when no published account allows an edit (message = why), 409 `wrong_status` when the post is still being sent, 422 `invalid` (empty or too long).

`<post>` is the existing post shape with three additions:
 - `status` may be `"removed"`; `counts.removed` is added to the list's counts.
 - every target's `status` may be `"removed"`.
 - every target has `remote: { can_remove: boolean, can_edit: boolean, why_not: string | null }`. `why_not` is the plain sentence for a PUBLISHED target that cannot be deleted or edited (Instagram, YouTube, a post confirmed by hand that has no saved id); null for every other target.

## Front end (g2gv0, the existing post drawer; no new screen)

- A published target row gets "Delete from LinkedIn" (destructive confirm through the drawer's existing `ask`), only for an administrator and only when `remote.can_remove`. When `remote.why_not` is set, show that sentence and the target's permalink as "Open it".
- A post with at least one `remote.can_edit` target gets "Edit published text": an inline panel with the current words, the character counter (limits from `accounts`), the button "Update on LinkedIn and Facebook" (names built from the editable targets) and Cancel. After the answer, each account's result is shown (updated / failed with the reason / skipped with the reason).
- Status `removed`: chip "Removed" (neutral), a "Removed" tab with its count in the list, calendar and legends handle it.
