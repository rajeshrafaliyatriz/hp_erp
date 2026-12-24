# Offer templates: the contract (22 Dec 2026, build order item 2)

Owner decision (D2, 21 Dec): build offer templates, production ready. Administration > Templates lets Admin/HR write the offer letter text of their organisation; the letter a candidate receives is merged from it.

## Facts that shape the design [verified 22 Dec on dev 202.47.117.220 AND live 128.199.17.97, read-only SHOW COLUMNS]
- `talent_offer_templates` exists on both, **0 rows on both**, columns: `id, sub_institute_id, module_name varchar(255) NULL, title varchar(255) NULL, html_content longtext NOT NULL, sort_order int NULL, status int NULL, created_by NULL, created_at, updated_at`. **No `deleted_at`, no version column.** Live is MariaDB 10.1.48 (no JSON). => **No migration.** Archive = `status` 0, active = 1.
- `talent_offers.template_id` is `varchar(50) NULL` on both (the offer form already posts it; nothing uses it).
- No HTML sanitizer library is installed (no `symfony/html-sanitizer`, no `ezyang/htmlpurifier`) and the frontend has no rich-text editor: **no new dependency.** So templates are written in a tiny, safe-by-construction text format (below), never raw HTML.
- The letter is built in `TalentOfferController::sendOfferLetter()` from `resources/views/offer_letter2.blade.php` (dompdf) and its PDF URL is stored on the offer: a letter already sent never changes when a template changes. So **no template versions**: editing a template changes only letters made afterwards.
- BUG in the default letter, fixed here: `offer_letter2` hard-codes "at Studio Shodwe", the reference "#OFF-2026-SHD" and the signer's title "Head of People & Culture" for EVERY organisation.

## The template format ("letter text"), stored as canonical safe HTML in `html_content`
Authors write plain text with a few marks; the server converts it to a fixed HTML subset. Everything else is literal text (HTML-escaped), so there is no HTML input and no script surface.
| Write | Becomes |
|---|---|
| blank line between blocks | `<p>` per block; a single line break inside a block = `<br>` |
| `# Heading` / `## Smaller heading` | `<h2>` / `<h3>` |
| `- item` or `* item` lines | `<ul><li>` |
| `1. item` lines | `<ol><li>` |
| `**bold**`, `_italic_` | `<strong>`, `<em>` |
| a line with only `---` | `<hr>` |
| `{candidate_name}` ... | a detail merged in per letter (escaped) |
Subset emitted: `p br strong em h2 h3 ul ol li hr`, no attributes. `OfferLetterMarkup::toHtml($body)` and `::toBody($html)` are inverse for HTML this class produced (round-trip tested); any other tag in stored HTML is dropped to its text when read back or rendered (defence in depth: `::sanitize($html)` runs before every render).

Placeholders (single source: `OfferLetterMarkup::PLACEHOLDERS`, served by `GET .../placeholders`): `candidate_name, position, salary, start_date, deadline (reply-by date), offer_expires, manager_name, company_name, company_address, company_phone, company_email, company_website, company_cin, signer_name, today, reference`. An unknown `{name}` in a body is refused on save (422 listing them) and listed in a preview.

## Backend (hp_erp) `App\Http\Controllers\Api\Talent\OfferTemplateController`
Routes are ALREADY registered in `routes/api.php` (reads `subject:hr_elevated`, writes `subject:record_owners`); the agent must not edit routes. Identity from the token (`ResolvesApiIdentity`); tenant = the caller's; `created_by` = the caller (never from the request). Envelope `{status: 1|0, message, data}` like the sibling talent admin controllers.
| Route | Returns / does |
|---|---|
| `GET /talent/admin/offer-templates` | `data: [{id, title, status:'active'\|'archived', sort_order, used_by_offers:int, updated_at, created_by_name}]`, all of the tenant's templates, active first |
| `GET /talent/admin/offer-templates/placeholders` | `data: [{key, token:'{key}', label, sample}]` |
| `GET /talent/admin/offer-templates/{id}` | `data: {id, title, body, status, sort_order, updated_at}` (`body` = `toBody(html_content)`); other tenant = 404 |
| `POST /talent/admin/offer-templates/preview` | body `{body (required, <=20000)}` -> `data: {html, unknown_placeholders:[]}`: the FULL letter (the real blade with the sample values) |
| `POST /talent/admin/offer-templates` | `{title (req <=191, unique per tenant, case-insensitive), body (req <=20000), sort_order?}` -> 201 `data` like show. `module_name='offer_letter'`, `status=1` |
| `PUT /talent/admin/offer-templates/{id}` | same fields, all optional; renaming to another template's title = 422 |
| `POST .../{id}/archive`, `.../restore` | status 0 / 1, idempotent, returns show shape |
Rules: no delete endpoint; a template used by an offer stays usable by that offer when archived (archive only hides it from the picker). `GET /talent-templates` (existing `getTemplates`) keeps returning active ones ordered by `sort_order, title`.
Offer side: `TalentOfferController::store` validates a given `template_id`: must be the id of an ACTIVE template of the caller's tenant, else 422 ("Choose one of this organisation's letter templates."); empty = the standard letter. `sendOfferLetter` renders through a new `App\Services\Talent\OfferLetterRenderer::html(TalentOffer $offer, array $data): string` (blade `offer_letter2` with the extra variable `$bodyHtml` when a template applies; a missing/other-tenant template falls back to the standard letter and logs a warning) so it is testable without dompdf. `offer_letter2` shows `$bodyHtml` in place of the built-in greeting / details / signature block when it is set, and its own hard-coded company name / reference / signer title are fixed (company name from `$company_name`, reference `OFF-<year>-<offer id padded>`, the invented title removed).

## Frontend (g2gv0) Administration > Templates
Files: `services/talent/offer-templates.ts`, `hooks/use-offer-templates.ts`, `components/domain/talent/administration/offer-templates-panel.tsx` (+ small siblings), tests `lib/talent/offer-templates-*.test.tsx`; small edit to `administration/admin-center.tsx` (the `templates` tab renders the panel; the "not available yet" text and the "Templates is not counted" comment go).
Screen: a list (Title, Status, Used in N offers, Last changed) with "New template"; opening a row (or New) opens a side sheet: Title; the letter text in a plain textarea with a small toolbar (Bold, Italic, Heading, Bullet list, Numbered list, Divider: each wraps/prefixes the selected lines per the table above) and an "Insert a detail" selector filled from `/placeholders` (inserts `{token}` at the cursor); a live preview of the whole letter next to it (debounced `POST /preview`, shown in an iframe with `sandbox=""` and `srcdoc`, never as injected HTML); Save; Archive / Restore with a confirm that says archived templates stay usable by offers already using them. Plain words, a one-line help sentence ("Write the letter as you would write an email. A detail in curly brackets, like {candidate_name}, is filled in for each person."), real empty state ("No templates yet. Offers use the standard letter until you add one."), error states with Retry, labelled inputs, keyboard reachable, no uppercase-tracked labels, no icon tiles, selectors not free text for known lists. Writers only: when the server answers 403 to a write the sheet says so (an auditor may read).
