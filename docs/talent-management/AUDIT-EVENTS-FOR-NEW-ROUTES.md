# Typed audit events for the Talent routes built on 21-23 Dec 2026 (prepared for the Audit session, not decided here)

Written 23 Dec 2026. The Audit session owns `app/Domain/Audit/Catalogue/*` and `app/Domain/Audit/Routes/*`; nothing in them was changed for this file. Today every write below is
already recorded by the generic floor (`http.change`: who, which route, when). A typed event gives the same write words a person can read ("Asha submitted her resignation").
[verified: `grep` of `app/Domain/Audit` for these routes finds nothing, 23 Dec 2026]

The format is the one the catalogue already uses: a row in `Routes/<Module>.php` (`'POST api/<uri>' => ['type' => 'module.event']`) and the event in `Catalogue/<Module>.php`
(`module`, `sub_module`, `tier`, `subject`, `label`, `summary`, optional `fields`, `changes => false` where the change is a count, not a field).

| Route | Suggested type | Module / sub-module / subject | Summary (`{actor}` does ...) | What must NOT be stored |
|---|---|---|---|---|
| `POST api/talent/applications/bulk/recruiter` | `recruitment.applications_recruiter_assigned` | recruitment / Applications / `job_application` | assigned a recruiter to several candidates at once (`changes => false`; detail: how many, which recruiter) | |
| `POST api/talent/applications/bulk/tags` | `recruitment.applications_tags_changed` | same | changed the tags of several candidates at once (`changes => false`; detail: tags added and removed, how many) | |
| `POST api/talent/applications/bulk/email` | `recruitment.applications_bulk_emailed` | same, tier `people` (it reaches candidates) | sent an e-mail to several candidates at once (`changes => false`; detail: `batch_id`, how many sent / failed / not sent, the subject) | the message text and every address |
| `POST api/talent/admin/offer-templates` | `recruitment.offer_template_created` | recruitment / Offer templates / `offer_template` | created the offer letter template {subject} (fields: `title`, `status`) | the letter text is a field shown as "changed", not as a value |
| `PUT api/talent/admin/offer-templates/{id}` | `recruitment.offer_template_updated` | same | changed the offer letter template {subject} (fields: `title`, `body` as "changed") | the letter text |
| `POST api/talent/admin/offer-templates/{id}/archive` | `recruitment.offer_template_archived` | same | archived the offer letter template {subject} (`changes => false`) | |
| `POST api/talent/admin/offer-templates/{id}/restore` | `recruitment.offer_template_restored` | same | restored the offer letter template {subject} (`changes => false`) | |
| `POST api/me/talent/onboarding/tasks/{id}/complete` | `onboarding.task_completed_by_employee` | onboarding / Tasks / the task | completed their own onboarding task {subject} (the actor is the subject) | |
| `POST api/me/talent/exit/resign` | `offboarding.resignation_submitted_by_employee` | offboarding / Cases / `offboarding_case`, tier `people` | submitted their resignation (fields: last working day, reason) | the notes box |
| `POST api/me/talent/exit/withdraw` | `offboarding.resignation_withdrawn_by_employee` | same | withdrew their resignation (`changes => false`) | |

Not routes that write, so no event: `POST api/talent/admin/offer-templates/preview` (makes a preview, saves nothing), every `GET`.

Two things the Audit session may want to know before it decides:

1. The employee routes under `me/talent/*` have no role gate by design (the token owner is the only subject), so the "actor" and the "subject" of those events are always the same person.
   An auditor reading the log can then tell a resignation the employee typed from one HR recorded for them (`api/offboarding/*`, already catalogued under `Offboarding.php`).
2. A withdrawn resignation is `cancelled` on the case and is left out of HR's own lists. The audit entry is therefore the only place HR can still see that the resignation was ever made:
   that is the reason `resignation_withdrawn_by_employee` should exist, and the reason the withdraw screen no longer promises that "HR keeps the record in their history".
