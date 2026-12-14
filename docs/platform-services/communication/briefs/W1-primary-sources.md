# W1: read the primary sources on e-mail, WhatsApp, SMS and privacy rules (Phase 1, web only)

Read `COMMON-RULES.md` section 1 and 4 first (you write NO files, run NO commands, and return everything as your final message). You have only web tools. The lead will save your report as `_evidence/web-reports/01-provider-and-legal-primary-sources.md` and re-check two of your claims.

## Why

The plan rests on a handful of facts about Google, Meta, Indian telecom and privacy rules that so far come from search snippets and one vendor blog each. Replace every snippet with the primary page. For each topic below give: the exact URL; the page's own "last updated" or version if shown; 1 to 3 SHORT verbatim quotes (at most 25 words each) that carry the fact; and "What it means for a system that sends e-mail, SMS and WhatsApp for organisations in India" in one or two sentences. Mark each source **primary** (the provider, regulator, RFC editor or standards body itself) or **secondary** (anything else). If a primary page cannot be fetched, say so and do not substitute a blog without marking it secondary. If a page contradicts the claim in the question, say so FIRST.

## A. Google (developers.google.com, support.google.com)

1. The Gmail API scope list: the classification (non-sensitive / sensitive / restricted) of `gmail.send`, `gmail.compose`, `gmail.readonly`, `gmail.modify`, `https://mail.google.com/`.
2. OAuth app verification: what verification of a *sensitive* scope requires; what a *restricted* scope additionally requires (the security assessment, how often, who may do it); the cap on users of an unverified app.
3. OAuth 2.0 documentation, section on refresh token expiration: the rule for an app whose publishing status is "Testing" with user type External, and any other expiry rule (six months unused, password change, per-client token count limits).
4. Gmail API sending limits and quotas: the quota cost of `users.messages.send`, daily sending limits for consumer and Workspace accounts, and what the API returns when a limit is hit.
5. `users.messages.send` reference: request body (`raw`, encoding), size limit, response fields.
6. The published Gmail API discovery document: the exact URL, and confirm that it loads and contains the `users.messages.send` method.
7. Google's e-mail sender guidelines: authentication (SPF, DKIM, DMARC) for all senders and for bulk senders, the bulk-sender threshold, one-click unsubscribe (who it applies to; the statement about transactional mail), the user-reported spam-rate thresholds.

## B. Meta WhatsApp Business Platform (developers.facebook.com/documentation/business-messaging/whatsapp)

1. The send-message endpoint and the payload of a TEMPLATE message (name, language, components, parameters) and of a free-form text message; the API version current today.
2. Webhooks: the payload of a message STATUS update (the status values, timestamps, the error object and a few error codes), how `X-Hub-Signature-256` is computed and verified, the verification handshake (`hub.verify_token`), retry behaviour of Meta's webhook delivery.
3. Messaging policy: the opt-in requirement (exact wording), the 24-hour customer service window, what may be sent outside it.
4. Message templates: categories (marketing, utility, authentication), approval states, rejection reasons, language rules.
5. Pricing: the per-message model, what is free, the rates page for India, and any announced change dated 2026 (service messages).
6. Business-scoped user IDs and usernames: the changelog entries and dates, which webhook fields now carry a BSUID, whether sending to a phone number keeps working, and what a business must change.
7. The test phone number and the recipient allowlist for it (how many recipients, how they are verified).
8. Whether Meta publishes a machine-readable schema for the Cloud API (OpenAPI or Postman): the URL, or "none found".

## C. India SMS (TRAI, DLT)

1. The TRAI regulation text or official summary that requires an entity, a header (sender ID) and a content template to be registered (TCCCPR 2018 and later amendments): the primary URL (trai.gov.in, PIB or the Gazette).
2. Changes since 2024 that matter: the header suffix rule (from May 2025), message traceability / telemarketer chain binding, URL and call-back number whitelisting, and the dates they took effect.
3. The official DLT portals of the main operators (Jio, Airtel, Vi, BSNL): URLs, and what each registered ID is called (Entity ID, Header ID, Template ID).
4. What happens to a message whose template is not registered or does not match (blocked? penalised?).
5. Consent rules for promotional versus transactional and service messages and the time-of-day restriction.

## D. E-mail standards and other providers

1. Yahoo Sender Hub requirements (senders.yahooinc.com).
2. Microsoft's Outlook.com sender requirements: the announcement, the enforcement date, what happens to non-compliant mail.
3. The sentences of RFC 8058 (one-click unsubscribe), RFC 6376 (DKIM), RFC 7489 (DMARC), RFC 7208 (SPF) and RFC 5322 that a TRANSACTIONAL sender must satisfy (required headers, alignment). Short quotes only.

## E. India: Digital Personal Data Protection Rules 2025

1. The official text or PIB release: commencement dates for each phase (state clearly if sources disagree about the consent-manager date), notice content, consent withdrawal, retention and erasure, breach reporting time.
2. Which obligations touch sending a message to a person (consent, purpose limitation, notice, withdrawal, retention of logs and message content).

## Return format (at most 3,500 words)

Topic by topic, A1, A2 ... E2, each as described above. End with: **Contradictions and surprises** (anything that changes a claim in `../PLAN-APPROVED-2026-12-14.md` Part 1 or 2: the six claims to check are (i) `gmail.send` is Sensitive, not Restricted; (ii) a "Testing" external app's refresh token expires after 7 days; (iii) WhatsApp bills per delivered message since 1 July 2025; (iv) BSUIDs now appear in webhooks (Nov 2026 changelog); (v) India DLT needs entity + header + template; (vi) Gmail bulk threshold is 5,000 a day with a 0.3% spam-rate ceiling) and **Not found** (what you could not get from a primary source).
