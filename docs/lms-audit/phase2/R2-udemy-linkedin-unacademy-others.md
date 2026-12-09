# R2. External learning providers: Udemy Business, LinkedIn Learning, Unacademy, Skillsoft, NPTEL/SWAYAM

Research only. Nothing here is built or planned (owner decision: external platforms, Coursera included, are research only). All pages retrieved 2026-12-09. No login, signup, vendor API call or message was made.

**How to read the evidence.** Claims cite a ledger id (U1, L3, S2, N1 ...); the ledger at the end holds the URL, the tag and the question for sales. Tags: **V** = verified from a primary page I fetched and read; **L** = lead (third party, or a vendor page seen only as a search-result excerpt); **U** = unverified / not found. Quotes are verbatim from the fetched page unless marked "paraphrase".

**Limits of this pass.** Every Udemy domain I tried returned HTTP 403 to my fetch tool, so Udemy's own pages are seen only as search excerpts (tag L); I did not work around the block. All other pages cited as V fetched normally.

---

## 1. Udemy Business

- **Routes documented.** REST and GraphQL APIs, xAPI, SSO, LMS/LXP connectors, plus an MCP server. Udemy's own guidance (excerpt): "Reporting: Utilize REST API for the full scope of data and complement that by using the xAPI for real-time data." [U1] The reference sits behind a per-tenant developer portal (search-tool summary, not seen) [U1].
- **Setup seen on a primary page.** Admin generates credentials: "your Client ID and Client Secret are generated"; Course Collection Sync API is enabled by ticket: "Submit a support ticket to Udemy Business Support" [U3]. GraphQL credentials come from the Udemy account team (paraphrase of the Oracle page) [U3].
- **Tier.** LMS/LXP integration, SSO and xAPI are Enterprise-plan only (excerpt, paraphrase) [U2]; Oracle's guide lists an active Udemy Business enterprise subscription as a requirement (paraphrase) [U3].
- **Price.** Team plan list price appears only in a search excerpt of the plans page; Enterprise is "Contact sales" [U5]. Not used for budgeting.
- **Data back.** Enrolment (auto-enrol toggle: "automatically be enrolled in Udemy"), progress and completion via xAPI/REST [U3]. Time spent, certificate id: not confirmed on any page I could read [U9].
- **Latency.** REST reporting "lag times that can range from 8 to 14 hours"; xAPI "near real-time with minimal lag, but they provide less information" [U1]. Rate limits: none found [U9].
- **Reuse and launch.** Embed vs link-out: no page found [U9]. With the toggle on, a learner launching from the LMS is enrolled on that click [U3]; SSO is configured separately (excerpt) [U2].
- **Privacy/residency.** Security FAQ says it is designed for GDPR with a template DPA [U10]; storage region for an Indian tenant not found [U9].
- **MCP.** Official Udemy Business MCP exists; needs "Udemy Business Enterprise Plan, and purchase the Udemy Business AI Connectors add-on" [U6]. Tools listed are catalog search (search_courses, search_learning_paths, search_lectures, search_labs, get_course_curriculum); no progress or enrolment tool is listed [U7].
- **Ownership.** Udemy now sits inside Coursera: "no immediate changes to course offerings, pricing, platform access, or existing agreements" [U8]. Treat Udemy Business as research-only under the same owner decision.

**Design note (not built, not planned).** Course row in `sub_std_map` (no provider, external-id or launch-URL column exists there: read in db-live-schema.sql lines 3-31); enrolment in `lms_course_enroll` (status enum in-progress/completed/enrolled/pending fits); `lms_assignments.source` (varchar 30) could tag the origin; certificate reference in `lms_certificates` (origin_key varchar 40, certificate_number); skill link in `course_competency_map`. Inferred from column names, untested. **Cheapest fallback:** link-out plus admin CSV export from Udemy's own reporting, imported by an admin (export route is L, not read).

## 2. LinkedIn Learning (enterprise)

- **Routes documented.** Three integration families: "Catalog Sync and AICC Reporting", "Catalog Sync and xAPI Reporting", "Defined Solutions" [L8]. Also REST (Content, Reporting), LTI 1.1, SAML SSO, SCIM, SFTP/HTTPS user feeds [L8, L7].
- **Tier.** "available to members of our Partner Program and organizations that have purchased LinkedIn Learning site licenses"; Reporting API needs "a LinkedIn Learning enterprise license and admin access" [L1].
- **Price.** Teams: "$379.88 USD per seat/year", "20 or fewer licenses"; that page does not mention LMS, SSO or API [L2]. Enterprise price: none found [L11].
- **Data back.** Reporting API engagement types include COMPLETIONS, PROGRESS_PERCENTAGE, SECONDS_VIEWED, DAYS_ACTIVE per learner and course [L4]. xAPI sends COMPLETED and PROGRESSED; completion is on by default, progress "Must be enabled by account administrator" [L3]. Certificate or enrolment-date field: none seen [L4].
- **Latency/limits.** xAPI completion "within minutes"; failed sends retried "every 12 hours for 5 days" (completions only) [L3]. Reporting API data "typically is pushed into our system by 8am PST the next day" [L4]. Rate limit: "calls that can be made in a 24 hour period, beginning at midnight UTC", number not published, HTTP 429 [L5].
- **Reuse and launch.** No SCORM: "LinkedIn Learning hosts and showcases its content on linkedin.com." AICC packages report back only when launched from the LMS; "always load LinkedIn Learning content in a new tab/window, not an iFrame" [L6]. LTI launch URLs deep-link to a course, video or path; "You cannot load LinkedIn Learning in an iFrame"; LTI is not for the mobile apps [L7]. xAPI reports completions wherever the learner studied [L3].
- **Privacy/residency.** Subprocessors listed in the USA (Microsoft, AWS, Box) [L9]; no Learning-specific India region found [L9]. LinkedIn does not support blocking linkedin.com: "we do not support this action" [L9].
- **MCP.** None found [L10].

**Design note (not built, not planned).** Same table mapping as Udemy; the stable key is the URN (e.g. `urn:li:lyndaCourse:...`), treated as opaque, held beside the `sub_std_map` row. Our LMS would have to accept xAPI with OAuth2 client credentials, or AICC HACP, to receive pushes [L3, L6]. **Cheapest fallback:** deep link plus admin CSV reports from the LinkedIn admin console, or learner-uploaded completion certificate (the API "uses the same reporting infrastructure that powers our CSV reports" [L1]).

## 3. Unacademy

**None found** for any corporate, enterprise, B2B or API offering. Official pages checked: `https://unacademy.com/` (header shows only "Log in" and "Join for free"), `/business` and `/enterprise` (both served the consumer page), `/about-us` (only consumer apps listed), `/terms`, and `developers.unacademy.com` (DNS lookup failed) [A1]. Terms bar reuse: "You agree not to distribute in any medium any part of the Platform, Content Provider Content or the Unacademy Content" [A2]. Leads only: API directory shows "No API resources recorded yet" [A3]; Inc42 calls Cohesive "the first true B2B product from Unacademy" but describes it as a code-deployment tool, not learning [A5]; upGrad reportedly completed buying Unacademy in September 2026 [A4].

**Design note (not built, not planned).** Link-out course in `sub_std_map`; `lms_certificates` row from a learner-uploaded certificate; no feed. **Cheapest fallback:** this is the fallback; no vendor route exists to automate.

## 4. Skillsoft Percipio (chosen over Pluralsight)

Why Skillsoft: public OpenAPI references, xAPI vocabulary, per-LMS connector pages and a rate limit are all readable. Pluralsight's developer portal returned an empty page and its help centre returned 403; only a search excerpt ("API access is available on team plans", paraphrase) was seen [S9].

- **Routes documented.** REST (Content Discovery, Reporting, User Management, Common) on US and EU hosts; xAPI where "Percipio sends learning record statements to a Learning Record Store"; connectors for Workday, Moodle, Totara, SuccessFactors, Oracle, Degreed and others [S1, S3, S6].
- **Tier/price.** Bearer token and organisation id come from the account team: "Contact your Skillsoft Account team to obtain a Skillsoft Platform Organization ID" [S2]. No public price [S8].
- **Data back.** xAPI verbs include completed, satisfied, passed, failed, scored, with duration and score; no enrolment verb [S3]. Learner Activity report by CSV, scheduled SFTP ("daily"), xAPI or REST [S4]. Certificate field not stated [S4].
- **Limits.** "25 requests / 15 seconds per unique service account" [S1]. Real-time vs batch xAPI: page silent [S3].
- **Reuse and launch.** "All Skillsoft content is hosted on our servers and must be viewed from there"; LMS must be on the public internet with HTTPS and a trusted certificate [S5]. Moodle route uses "Tin can launch and deep links" [S6]. SCORM status is unclear across pages [S10].
- **Residency.** EU data centre lets customers "restrict the storage and processing of their data within the EU"; no India statement [S7].
- **MCP.** None found [L10].

**Design note (not built, not planned).** Same mapping; org-level reporting API could feed `lms_course_enroll`. **Cheapest fallback:** the scheduled daily SFTP Learner Activity file, imported by a job.

## 5. India-relevant: NPTEL / SWAYAM (with NPTEL Industry Associate)

Chosen because its official pages state price, licence, a certificate and a company route in writing. FutureSkills Prime was checked and rejected: its partners page says only "Ease of integration with the multiple integration option" with no API, SSO or SCORM detail [N5].

- **Routes.** No API, LTI, SCORM or xAPI documented [N4]. Company route: NPTEL Industry Associate, a form then an MoU; "Some of our advanced courses can be used to upskill employees" [N3].
- **Price.** "Joining/enrolling for an NPTEL online course is free."; exam "Rs. 1000/- per course" [N1]. No NIA fee mentioned [N3].
- **Data back.** NPTEL issues an e-certificate: "NPTEL will share the e-certificate once the learner has passed" [N1]. No data feed documented [N4].
- **Reuse.** Conflicting on three pages: footer "Distributed under Creative Commons Attribution-NonCommercial-ShareAlike"; SWAYAM terms "for your personal use ... only" and "not to scrape, or otherwise download in bulk"; NIA page "copying up to 15 TB of NPTEL course videos ... FREE of cost" [N2]. Whether internal corporate training is "NonCommercial" is not answered by any page.
- **Launch.** Link-out to nptel.ac.in or SWAYAM; no SSO documented.

**Design note (not built, not planned).** Link-out row in `sub_std_map`; certificate as a `lms_certificates` row after admin verification; `course_competency_map` for the skill. **Cheapest fallback:** learner uploads the e-certificate, admin verifies.

---

## Comparison

| Provider | Public integration docs | Routes | Tier | Published price | Data back | Latency | Reuse | Launch | MCP |
|---|---|---|---|---|---|---|---|---|---|
| Udemy Business | Behind tenant portal; 403 to me | REST, GraphQL, xAPI, SSO | Enterprise (L) | Contact sales (L) | Enrol, progress, completion; rest unconfirmed | REST 8-14 h; xAPI near real-time (L) | Unknown | SSO deep link, auto-enrol | Yes, Enterprise + add-on |
| LinkedIn Learning | Full, public | AICC, xAPI, LTI 1.1, SSO, REST, SCIM | Site licence | Teams $379.88 USD; Enterprise none found | Completion, progress %, seconds, days active | xAPI minutes; REST next day | No SCORM; no iframe | New tab, SSO | None found |
| Unacademy | None | None found | n/a | n/a | n/a | n/a | Terms forbid | Consumer app | None |
| Skillsoft Percipio | Public OpenAPI + xAPI | REST, xAPI, SSO, connectors | Account team | Not public | Completion, score, duration | Unstated | Hosted only | Tin can / deep link | None found |
| NPTEL/SWAYAM | Terms and FAQ only | None | Free; MoU via NIA | Free; Rs. 1000 exam | E-certificate (manual) | n/a | CC BY-NC-SA vs personal-use | Link-out | None |

## What a mid-size Indian company can realistically get without a sales contract

- **NPTEL/SWAYAM:** free enrolment and videos, exam "Rs. 1000/- per course", an e-certificate; NIA MoU route has no fee mentioned [N1, N3]. No API, so completion is attested by upload.
- **LinkedIn Learning Teams:** self-serve at a published USD price for up to 20 seats [L2]. Whether LMS integration, SSO or API keys are included at that tier is not stated; the API page ties keys to "site licenses" [L1]. Above 20 seats, no published price [L11].
- **Udemy Business Team:** a list price appears in excerpts [U5], but LMS/LXP integration, SSO and xAPI are Enterprise-only [U2]. Without a contract: browse and deep link only.
- **Skillsoft:** nothing published; account team gates even the API token [S2, S8].
- **Unacademy:** nothing [A1].
- **Realistic floor:** link-out courses, learner-uploaded certificates, admin-verified completion. Anything automated needs an Enterprise or site-licence contract. Every INR price and Udemy's rate limit are unknown; no price was inferred.

## Facts, leads, unknowns

| # | Claim | Tag (2026-12-09) | URL | Question for the vendor's sales team |
|---|---|---|---|---|
| U1 | Udemy REST reporting lag 8-14 h; xAPI near real-time, less data; REST+xAPI paired | L (vendor page, excerpt; 403) | https://business-support.udemy.com/hc/articles/4405026170135 | Contractual freshness for completions; does xAPI carry duration and certificate id? |
| U2 | Udemy LMS/LXP integration, SSO, xAPI are Enterprise-only | L (excerpt) | https://business-support.udemy.com/hc/articles/1500000930822-Auto-Enrollment-of-Courses-via-Learning-Management-Systems | Is any API usable on Team? Where does Enterprise start for an Indian entity? |
| U3 | Client ID/secret in admin; Course Collection Sync by ticket; auto-enrol toggle; Enterprise subscription and GraphQL creds from account team | V (partner docs) | https://learn.microsoft.com/en-us/viva/learning/configure-udemy-content-source ; https://docs.oracle.com/en/cloud/saas/talent-management/faiol/integrate-udemy-business-with-oracle-learning.html | Is GraphQL access included or an add-on? |
| U5 | Team list price and "Contact sales" for Enterprise | L (excerpt; 403) | https://business.udemy.com/?p=156065 | INR quote and billing entity? |
| U6 | MCP needs Enterprise plan plus AI Connectors add-on | L (excerpt) | https://business-support.udemy.com/hc/en-us/sections/36228109239575-Enterprise-AI-integrations | Add-on price; any learner-progress tool? |
| U7 | MCP URL and five catalog tools, sign-in required | V (directory page) | https://claude.com/marketplace/connectors/udemy-business | Does it expose enrolment or completion? |
| U8 | Coursera completed the combination; no immediate change to pricing or agreements | V | https://blog.coursera.org/coursera-and-udemy-are-now-one-company-creating-the-worlds-most-comprehensive-skills-platform/ | Will API and xAPI terms move to Coursera paper? Deprecations? |
| U9 | Udemy time spent, certificate id, rate limit, embed rights, India residency | U | none found | Provide each in writing. |
| U10 | Security FAQ: GDPR design, template DPA | L (excerpt) | https://business.udemy.com/security-faq/ | DPA plus subprocessor list under Indian law? |
| L1 | API needs Partner Program or purchased site licence; Reporting needs enterprise licence | V | https://learn.microsoft.com/en-us/linkedin/learning/getting-started/request-access ; https://learn.microsoft.com/en-us/linkedin/learning/reporting/reporting-docs/reporting-api-faq | Does a Teams licence unlock API keys? |
| L2 | Teams $379.88 USD per seat/year, 20 or fewer licences; silent on LMS/SSO/API | V | https://learning.linkedin.com/products/linkedin-learning-for-teams | What integrations exist below Enterprise? |
| L3 | xAPI: completion within minutes, COMPLETED/PROGRESSED, retries 12 h x 5 days | V | https://learn.microsoft.com/en-us/linkedin/learning/integrations/xapi ; https://learn.microsoft.com/en-us/linkedin/learning/reporting/reporting-docs/xapi-admin | Sender IP ranges for allow-listing our endpoint? |
| L4 | Reporting API fields and next-day latency | V | https://learn.microsoft.com/en-us/linkedin/learning/integrations/learning-activity-reports | Any certificate or enrolment-date field? |
| L5 | Rate limit per app per 24 h, number unpublished | V | https://learn.microsoft.com/en-us/linkedin/learning/getting-started/api-foundations | Actual daily call counts? |
| L6 | No SCORM; AICC HACP; new tab not iframe | V | https://learn.microsoft.com/en-us/linkedin/learning/lms-integrations/integration-docs/standard-aicc | Is SCORM still unsupported? |
| L7 | LTI 1.1 (OAuth 1.0) launch URLs; no iframe | V | https://learn.microsoft.com/en-us/linkedin/learning/sso-auth/sso-docs/lti-implementation | LTI 1.3 roadmap? |
| L8 | Catalog sync refreshes daily; partner families | V | https://learn.microsoft.com/en-us/linkedin/learning/lms-integrations/integration-docs/lms-integrations-overview ; https://learn.microsoft.com/en-us/linkedin/learning (lists LTI, SCIM, SFTP/HTTPS user feeds) | Can a non-partner LMS get catalog sync? |
| L9 | Subprocessors USA; blocking linkedin.com unsupported | V | https://www.linkedin.com/legal/l/customer-subprocessors ; https://learn.microsoft.com/en-us/linkedin/learning/overview/overview-blocking-policy | India or Asia storage option? |
| L10 | No official MCP connector found (LinkedIn Learning, Skillsoft) | U | search only | MCP or agent API planned? |
| L11 | LinkedIn Enterprise (21+) price | U | none found | INR quote per seat? |
| A1 | No corporate/B2B/API page on Unacademy official site | V (negative, pages listed above) | https://unacademy.com/ | Any B2B licensing, SSO or API? |
| A2 | Terms bar redistribution and resale | V | https://unacademy.com/terms | Written reuse permission? |
| A3 | API directory lists no Unacademy API | L | https://www.apitracker.io/a/unacademy/apis | n/a |
| A4 | upGrad completed Unacademy acquisition, Sept 2026 | L (excerpt) | https://techcrunch.com/2026/09/01/indias-unacademy-sells-to-rival-upgrad-for-206m-about-94-less-than-its-peak-valuation/ | Is there an enterprise offering under upGrad? |
| A5 | Cohesive is a code-deployment tool, not learning | L | https://inc42.com/?p=295924 | n/a |
| S1 | Percipio REST APIs, US/EU hosts, 25 requests/15 s | V | https://documentation.skillsoft.com/en_us/pes/Integration/int_api_overview.htm | Daily or monthly quota? |
| S2 | Bearer token and org id from account team | V | https://documentation.skillsoft.com/en_us/pes/Integration/int_api_swagger_ref.htm | API in base licence? |
| S3 | xAPI: Percipio as LRP; verbs list | V | https://documentation.skillsoft.com/en_us/pes/Integration/int_xapi_supported_statements_vocabulary.htm | Real-time or batched? |
| S4 | Learner Activity via CSV, SFTP daily, xAPI, REST | V | https://documentation.skillsoft.com/en_us/pes/Integration/int_user_activity.htm | Certificate field? |
| S5 | Content hosted by Skillsoft; HTTPS and trusted certs | V | https://documentation.skillsoft.com/en_us/pes/A_Administrator/System_Integration_Self_Service/adm-int-content-selection-faqs.htm | Iframe exception terms? |
| S6 | Moodle: "Tin can launch and deep links" | V | https://documentation.skillsoft.com/en_us/pes/Integration/LMS-Integration/Moodle/int-Moodle-Integration-Overview.htm ; https://documentation.skillsoft.com/en_us/pes/Home-Integration.htm (connector list) | Generic launch route for a custom LMS? |
| S7 | EU data centre; no India statement | V (EU), U (India) | https://documentation.skillsoft.com/en_us/pes/A_Administrator/adm-gdpr.htm | India-region hosting? |
| S8 | Percipio price not public | U | none found | INR per learner? |
| S9 | Pluralsight: API on team plans (excerpt), pages unfetchable | L | https://developer.pluralsight.com/docs/getting-started/faqs | Not pursued. |
| S10 | SCORM support conflicting across Skillsoft pages | U | same as S5 | Is SCORM export offered? |
| N1 | NPTEL free; Rs. 1000/- exam; NPTEL e-certificate | V | https://nptel.ac.in/faq | Bulk certificate verification route? |
| N2 | Licence CC BY-NC-SA vs SWAYAM personal-use vs NIA 15 TB copy | V (conflict) | https://nptel.ac.in/ ; https://onlinecourses.nptel.ac.in/modules/nptel/assets/html/terms.html ; https://nptel.ac.in/nia | May a company host videos internally? |
| N3 | NIA: form then MoU; employee upskilling; no fee mentioned | V | https://nptel.ac.in/nia | What data does an Associate receive? |
| N4 | No API/LTI/SCORM/xAPI documented | U | none found | Any completion feed? |
| N5 | FutureSkills Prime: "multiple integration option", no detail; "at discounted prices" | V (quote), U (detail) | https://futureskillsprime.in/partners ; https://futureskillsprime.in/about-us | Which integrations, which standards? |
