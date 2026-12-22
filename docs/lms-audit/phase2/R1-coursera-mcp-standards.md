# R1. Coursera, the Claude connector, and tracking standards (research only)

Retrieved 2026-12-09. Owner decision: Coursera and every external platform is RESEARCH ONLY; nothing here is built or planned. No sign-up, login, vendor API call or message was made; only public pages were read.

**Method caveats.** (1) The fetch tool returns model-extracted text, so quotes are as returned. (2) Coursera's developer portal `dev.coursera.com` is a client-rendered app: direct fetch returned an empty page, so its content was read from search-result extracts of the same URLs. Those rows are tagged `verified-extract`. (3) `adlnet.gov` refused connections (ECONNREFUSED / ENOTFOUND), so SCORM rests on a third-party page and is tagged `lead (third party)`. (4) The Coursera help article that the connector blog and listing both point to returned 301 and then 404, so it was not read.

Tags: `verified` = primary page fetched, quote seen. `verified-extract` = primary URL, text seen only via search extract. `lead (third party)`. `unverified`.

## 1. Coursera for Business: documented integrations

| Topic | What Coursera documents | Quote | Primary URL | Tag |
|---|---|---|---|---|
| LMS/LXP count, custom work | 30+ pre-built; custom via Enterprise Solutions Architects | "over 30 popular LMS and LXP providers"; "we can help you implement nearly any integration." | coursera.org/business/ebook/coursera-for-business-integration-fact-sheet | verified |
| SSO | SAML 2.0 | "Create a seamless login experience for learners using SSO (SAML 2.0)." | coursera.org/business/integrations | verified |
| Progress (marketing level) | Progress and activity visible in LMS/LXP; "Coursera APIs" named, no spec on this page | "Track learner engagement, insights, and progress all in one place."; "Bring continuity to the learning experience with Coursera APIs." | fact-sheet URL above | verified |
| REST Business API | Enrollment report: paginated progress per user per item (course, specialization, video, learning path); OAuth 2.0 client-credentials app key and secret from the portal | `/api/businesses.v1/{orgId}/enrollmentReports`; "App created" | dev.coursera.com/docs/coursera-for-business-api-product/1/overview and dev.coursera.com/get-started | verified-extract |
| xAPI | Coursera sends statements to the customer's LMS/LXP endpoint; verbs PROGRESSED and COMPLETED; providers Degreed, EdCast, Workday, and "Standard xAPI" for any other platform; setup is client ID, secret, OAuth URL and tracking URL typed into the Coursera admin dashboard; learners need an External ID | `/xapi/statements`; "You must be an organization admin to access the Settings menu and configuration tool." | dev.coursera.com/docs/coursera-ent-xapi/1/overview | verified-extract |
| LTI | Native LTI for four named LMSs, Enterprise only | "Native LTI integrations to connect with Canvas, Blackboard, Moodle, and D2L" | coursera.org/business/compare-plans | verified |
| Catalog sync | Not on Coursera's own pages. Cornerstone's guide says daily sync; "Only purchased courses are synchronized"; "Only courses launched from the Learning Management System can be tracked" | "The Learning Management System (LMS) course catalog is synchronized on a daily basis." | help.csod.com/help/csod_0/Content/Integrations/Learning/Coursera_Integration/Coursera_-_Catalog_Synchronization.htm | lead (third party) |
| Certificate data | No certificate field seen in the API or xAPI extracts; the integrations page says only "courses, certificates, and learning data" in general terms | n/a | coursera.org/business/integrations | unverified |
| Certificate verification | A 2013 post says anyone can validate on Coursera at a verify link; current URL format and any machine-readable check not confirmed | "Anyone you share your certificate with can validate its authenticity directly on Coursera" (2 May 2013) | blog.coursera.org/the-anatomy-of-a-verified-certificate-shareable | verified (dated 2013) |

**Who can use them, and price.** The plan table shows two columns, "Team" ("For up to 499 Users") and "Enterprise" ("For 500+ Users"). SSO, "APIs for custom reporting and syncing student analytics", and native LTI are each "Not included in Team" and "Included in Enterprise". The Team price cell showed only "Loading...", Enterprise is "Tailored to your company", and the FAQ says "enterprise-level integrations for an extra fee." That FAQ line conflicts with the table, so which integrations cost extra is unknown. No prices are inferred. (compare-plans, verified.) The page uses "student" wording, so it may blend business and campus offers. The partner-programme and minimum-seat terms were not found.

**Content reuse (embed or link out).**
- Individual terms (effective 1 Jan 2026): "a limited, personal, non-exclusive, non-transferable, and revocable license right to use our Services"; "Reproduce, transfer, sell, resell, or otherwise misuse any content from our Services"; "If you are an organization already using our Services, separate terms apply." (coursera.org/about/terms, verified)
- Organizations Agreement (effective 17 Dec 2025): "Courses under this Agreement shall be used for Organization's standard learning and development training purposes". It is silent on embedding, hosting outside Coursera, and API use. (coursera.org/about/terms-for-enterprise, verified)
- Reading: no document permits embedding or re-hosting. Link-out or Coursera-hosted launch is the only documented pattern. This is inference. The order form may differ.

**Privacy and residency.** Security page: "The scope of this report is limited to the controls supporting the Coursera platform"; "data is encrypted at rest and in transit using industry best standards". Data hosting region is not stated. The Organizations Agreement incorporates a Data Protection Addendum by link. (coursera.org/about/security, verified)

**Context.** 8 Jul 2026: "Since our recent closing of the Coursera and Udemy combination" (blog.coursera.org/accelerating-product-and-platform-innovations-across-coursera-and-udemy/, verified).

## 2. The Claude connector and MCP

**What exists (verified, claude.com/marketplace/connectors/coursera and claude.com/connectors/coursera).**
- Description: "Bring your organization's trusted Coursera catalog into the flow of your Claude conversations."
- Tools (names only, no descriptions): `coursera_roleplay_practice`, `search_courses`, `search_videos`, `search_hands_on_learning`, `get_course_material`, `coursera_learning_canvas`.
- Auth: "Sign-in Required" (method not described). Publisher: "Made by Coursera", "Anthropic verified". Connector URL `https://api.coursera.com/mcp`. Listing says "Added May 2026"; the blog is dated 17 Jun 2026 and says it "is now listed in the Connector Directory".
- Plans: the listing states none. The blog says only "Enterprise learners can ask work-related questions in Claude" and "Learn more about how customers can access the connector", which links to the unreadable support article. The companion plugin "Requires the Coursera connector to be enabled for catalog search and content delivery." (claude.com/plugins/learn-with-coursera)

**Consumer-side or server API: the explicit distinction.**
- It is a per-user connector inside the Claude app. Evidence: sign-in required; blog audience is "Enterprise learners" asking questions "in Claude"; Claude's support page says an Owner enables connectors for a Team or Enterprise organization and members must still authenticate ("it doesn't automatically grant anyone access."), support.claude.com/en/articles/11176164 (verified).
- MCP's HTTP authorization is OAuth 2.1 where the client makes requests "on behalf of a resource owner" (modelcontextprotocol.io/specification/latest/basic/authorization, verified). So the connector searches the signed-in learner's organization catalog from Claude.
- It is not documented as a server API for our LMS. No page describes a service credential, a machine-to-machine path, or permission for non-Claude clients. That negative is `unverified`.
- Separate and unproven: Coursera's webinar page says "Enterprise MCP Server allows you to securely ground your own internal AI tools with verified learning context." (coursera.org/enterprise/resources/webinar/integrations-and-the-flow-of-work, verified). The plan table lists the row "AI/LLM integrations, including Microsoft, OpenAI, and our Enterprise MCP Server" as "Not included in Enterprise", possibly a page error. No docs, tools, auth or price were found.
- None of the six tool names is enrol or progress.

**Other learning platforms (only what can be cited).**

| Platform | Finding | URL | Tag |
|---|---|---|---|
| Udemy Business | Directory listing; "Udemy Business MCP brings our comprehensive AI-powered skills development platform directly into your AI tools."; tools `search_courses`, `search_learning_paths`, `search_lectures`, `search_labs`, `get_course_curriculum`; `https://api.udemy.com/mcp`; sign-in required; Anthropic verified; added Jan 2026 | claude.com/marketplace/connectors/udemy-business | verified |
| O'Reilly | Directory listing; one tool `search_oreilly_content`; sign-in required; added Jun 2026 | claude.com/marketplace/connectors/oreilly | verified |
| Pluralsight | Official press release 14 Oct 2026: AI MCP, "available today at no additional cost"; names Claude Code among supported tools; no Claude directory listing found (a guessed listing URL returned 404, which is not proof) | pluralsight.com/newsroom/press-releases/pluralsight-launches-ai-mcp-bringing-expert-led-learning-into-ai | verified (release); listing unverified |
| LinkedIn Learning, Skillsoft, Unacademy | No official MCP server or directory listing found; only third-party hosts (e.g. StackOne for LinkedIn Learning) | n/a | unverified (absence) |
| Official MCP registry | `search=` for coursera, skillsoft, pluralsight, unacademy returned zero servers. `udemy` returned only `dev.cotlet/udemy`, a third-party instructor-side tool. `linkedin` returned many unrelated social tools; none readable as LinkedIn Learning | registry.modelcontextprotocol.io/v0.1/servers?search=... | verified (as queried) |

## 3. Standards: what each lets an LMS do with an external course

**xAPI (IEEE 9274.1.1-2023; ADL spec).** IEEE page: "describes a JavaScript Object Notation (JSON) data model format"; status Active Standard, published 2023-10-06 (standards.ieee.org/ieee/9274.1.1/7321/). ADL: xAPI is "a technical specification that aims to facilitate the documentation and communication of learning experiences"; an LRS is "responsible for receiving, storing, and providing access to Learning Records"; it can "track learning experiences of individuals beyond formal, structured computer-based training." (github.com/adlnet/xAPI-Spec, xAPI-About.md)
- Can: receive completion and progress statements from an external course. Coursera's documented xAPI is exactly this push model, with our side as the receiving endpoint.
- Cannot: enrol, launch or authenticate a learner; carry a certificate by itself; prove authenticity beyond trusting the sender.

**cmi5.** "interoperable runtime communication between Learning Management Systems (LMS) and Assignable Units (AU)"; "An Assignable Unit MUST conform to all requirements as specified in xAPI". The LMS registers learners, launches an AU by URL, and reads Completed or Passed statements (github.com/AICC/CMI-5_Spec_Current, cmi5_spec.md).
- Can: enrol, launch and track in one standard, even for URL-referenced content.
- Cannot: apply without a cmi5 course package. Coursera documents no cmi5 support (absence, unverified).

**LTI 1.3 and Deep Linking (1EdTech).** "a technical standard (not a product) used to connect learning tools with an institution's learning environment" (1edtech.org/standards/lti). Deep Linking "allows a teacher or platform (LMS) user to integrate content gathered from an external tool"; Assignment and Grade Services "provides a way to create a gradebook column and post grades associated with a resource link." Deep Linking spec: "The platform redirects the user's browser to an endpoint hosted by the tool." (imsglobal.org/spec/lti-dl/v2p0)
- Can: our LMS as platform picks a course from the tool, launches without a second login, and receives a grade or completion score.
- Cannot: deliver a certificate or competency. It needs registration with the tool. Coursera lists only Canvas, Blackboard, Moodle and D2L, so a custom platform is unconfirmed.

**SCORM 2004 4th Edition (ADL).** ADL host unreachable; third-party scorm.com says the edition "adds 4 new features and 30-something clarifications/enhancements/bug fixes to SCORM 2004" (post of 2 Jan 2009, beta then) and the runtime API adapter "must reside in a window that is the opener window or a parent frame." (scorm.com/blog/scorm-2004-4th-edition/, scorm.com/scorm-explained/technical-scorm/scorm-2004-overview-for-developers/; lead (third party))
- Can: package and track content that runs inside our LMS window.
- Cannot: track a remote third-party site (no browser API handshake). No evidence Coursera publishes SCORM packages or permits repackaging.

**Open Badges 3.0 and W3C Verifiable Credentials.** 1EdTech: each credential is "digitally signed by its issuing organization as Verifiable Credentials." OB 3.0: "an Assertion is also a Verifiable Credential (VC)." (1edtech.org/standards/open-badges, imsglobal.org/spec/ob/v3p0/). W3C VC 2.0, Recommendation 15 May 2025: "A tamper-evident credential whose authorship can be cryptographically verified." (w3.org/TR/vc-data-model-2.0/)
- Can: store and independently verify a signed certificate, if the issuer provides one.
- Cannot: help when the issuer gives only a PDF or a web verify page. Coursera issuing OB3 or VC is not documented. One third-party page links Credly badges to IBM courses on Coursera (lead only).

**Model Context Protocol (spec version 2026-07-28).** MCP "uses JSON-RPC 2.0 messages" between Hosts ("LLM applications that initiate connections"), Clients and Servers; servers offer Resources, Prompts and Tools. Authorization is "OPTIONAL"; over HTTP it follows OAuth 2.1, and "Hosts must obtain explicit user consent before invoking any tool." (modelcontextprotocol.io/specification/latest and .../basic/authorization, verified)
- Can: let an app search a catalog and fetch material through whatever tools a server exposes.
- Cannot: define enrolment, completion or certificates. Those exist only if the vendor builds such tools.

## 4. DESIGN NOTES ONLY. Not built, not planned.

Our model, as given: course in `sub_std_map`; enrolment `lms_course_enroll`; allocation `lms_assignments.source`; certificate `lms_certificates`; competency link `course_competency_map`; gap inbox asks for courses. Source reading (not a probe): a draft migration says one original certificate per enrolment, with `enrollment_id` and a re-issue pointer.

| Mechanism | Course record | Enrol and allocate | Completion and certificate | Missing |
|---|---|---|---|---|
| A. Link-out fallback (no vendor API) | `sub_std_map` row with external URL, vendor name, duration; manual `course_competency_map` rows | Admin assigns; `lms_assignments.source` marks external; learner self-enrols in `lms_course_enroll` as "external" | Learner uploads certificate; admin opens the vendor verify URL, then marks complete and files evidence in `lms_certificates` | An external-link course type, upload field, and admin verify step |
| B. Business API poll | Same as A | Match on learner email or External ID | Poll enrollment report for progress and completed flag; no certificate field seen | Enterprise access, credentials, learner ID mapping, schema |
| C. xAPI push | Same as A | Same as B | We host the receiving endpoint and OAuth token endpoint; map COMPLETED to `lms_course_enroll`; certificate absent | Receiver, security review, Coursera onboarding of a non-listed "Standard xAPI" target |
| D. LTI 1.3 Deep Linking | Deep-link item becomes the course | LTI launch from our LMS | Grade return only | We would need to become an LTI platform; Coursera support for a custom platform unconfirmed |
| E. MCP connector | Discovery feeds the gap inbox (suggest, then admin curates) | None | None | Per-user OAuth and unknown non-Claude client rights |
| F. Open Badge or VC upload | Same as A | Same as A | Verify signature offline; store as `lms_certificates` evidence | Issuer must provide OB3 or VC; not documented for Coursera |

**Cheapest fallback (A):** admin picks a Coursera course for a gap, creates a link-out course with a competency mapping and an `lms_assignments` row; the learner finishes it on Coursera and uploads the certificate; the admin checks it at the Coursera verify URL and marks the enrolment complete. It needs no API, no contract tier, and keeps evidence in our tables. Cost: manual effort; trust rests on the admin check.

## 5. Facts, leads, unknowns

| # | Claim | Tag | URL | One question for Coursera sales |
|---|---|---|---|---|
| 1 | 30+ LMS/LXP integrations; custom via Solution Architects | verified | coursera.org/business/ebook/coursera-for-business-integration-fact-sheet | Can a self-built LMS not on your list be onboarded, and at what fee? |
| 2 | SAML 2.0 SSO documented | verified | coursera.org/business/integrations | Is SSO available below 500 seats? |
| 3 | REST Business API with enrollment reports, client-credentials OAuth | verified-extract | dev.coursera.com/get-started | Which contract tier unlocks app creation and the enrollment report? |
| 4 | Coursera pushes xAPI (PROGRESSED, COMPLETED) incl. "Standard xAPI" | verified-extract | dev.coursera.com/docs/coursera-ent-xapi/1/overview | Is a custom receiver accepted under "Standard xAPI" and who tests it? |
| 5 | SSO, API, native LTI included in Enterprise, not Team; 500+ users | verified | coursera.org/business/compare-plans | Is there a seat or spend minimum for Enterprise? |
| 6 | FAQ says integrations cost extra; table says included | verified (conflict) | coursera.org/business/compare-plans | Which integrations carry an extra fee and how much? |
| 7 | No usable price visible; Enterprise "Tailored to your company" | verified | coursera.org/business/compare-plans | Per-seat price for our headcount? |
| 8 | Native LTI named for Canvas, Blackboard, Moodle, D2L only | verified | coursera.org/business/compare-plans | Does LTI 1.3 launch work with a custom platform? |
| 9 | Daily catalog sync (via Cornerstone) | lead (third party) | help.csod.com (link in section 1) | Is there a catalog API or feed we can pull? |
| 10 | Certificate field in API or xAPI payload | unverified | n/a | Does any payload carry a certificate ID, URL and date? |
| 11 | Verify link existed in 2013 | verified (2013) | blog.coursera.org/the-anatomy-of-a-verified-certificate-shareable | Is `coursera.org/verify/<code>` current, and is there a machine check? |
| 12 | Individual terms: personal, non-commercial; org terms separate | verified | coursera.org/about/terms | May we show course titles, descriptions and links in our catalog? |
| 13 | Org Agreement silent on embedding, hosting, API | verified | coursera.org/about/terms-for-enterprise | Does the order form allow metadata storage and deep links? |
| 14 | SOC 2 scope limited to platform; residency not stated | verified | coursera.org/about/security | Which region holds learner data for our tenant? |
| 15 | Connector listing: 6 tools, sign-in, Anthropic verified, plans not stated | verified | claude.com/marketplace/connectors/coursera | Which Coursera plan is needed to use the connector? |
| 16 | Blog 17 Jun 2026: enterprise learners, org catalog | verified | blog.coursera.org/coursera-connector-for-claude/ | Does it require a Business or Enterprise licence? |
| 17 | Connector access help article unreadable (301 then 404) | verified (fetch fact) | business.coursera.help/hc/articles/000002420 | Send us the admin-000002420 article. |
| 18 | Connector is a per-user app, with no server-to-server path documented | unverified (absence) | n/a | Can api.coursera.com/mcp be called from a non-Claude client with a service credential? |
| 19 | "Enterprise MCP Server" exists as a marketing line | verified (line only) | coursera.org/enterprise/resources/webinar/integrations-and-the-flow-of-work | What are its tools, auth, plan and price? |
| 20 | Plan table row for Enterprise MCP Server says "Not included in Enterprise" | verified (as printed) | coursera.org/business/compare-plans | Is that a typo? |
| 21 | Udemy Business and O'Reilly directory connectors | verified | claude.com/marketplace/connectors/udemy-business | After the Coursera and Udemy combination, is one enterprise API planned? |
| 22 | Pluralsight official MCP; Claude Code listed | verified (release) | pluralsight.com/newsroom/press-releases/... | (Not a Coursera question.) |
| 23 | No official MCP for LinkedIn Learning, Skillsoft, Unacademy | unverified (absence) | n/a | (Ask each vendor directly.) |
| 24 | cmi5, SCORM and OB3 support for Coursera | unverified | n/a | Do you issue cmi5, SCORM or Open Badge 3.0 evidence? |
| 25 | Credly badges for IBM courses on Coursera | lead (third party) | credly.com (search result) | Do Coursera for Business learners get Credly badges? |
| 26 | SCORM 2004 4th Ed facts | lead (third party) | scorm.com/blog/scorm-2004-4th-edition/ | (Standards question, not for Coursera.) |
