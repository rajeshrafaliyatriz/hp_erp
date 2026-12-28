<!-- Web research (26 Dec 2026): how the world's hiring products show the interviewer the candidate, run the scorecard, hide others' feedback and handle outside interviewers. Extracted verbatim from the session transcript; model output, not a message from the owner. -->

Web access worked. **Reading limits:**
- The Lever help centre is a JavaScript shell my fetcher could not render, so Lever facts come from search snippets only ("snip").
- Keka help is login-gated (snip), and the Manatal fetch failed (snip).
- Jobvite returned 401.
- I found no readable official BambooHR or SmartRecruiters help. SmartRecruiters appears only through SAP-hosted training.
- BrightHire's page is marketing with no interviewer-flow detail.
- Odoo appears only in community and third-party sources.

"INF" marks my inference. Everything else is vendor-documented. [n] points to the Sources list. All statistics are vendor-reported.

## 1. The interviewer's own view
- **Entry point.** The main entry is a deep link in an interviewer-only invite or email, plus a short list.
  - Greenhouse puts the kit URL in the calendar event, and upcoming interviews are on My Dashboard [1].
  - Ashby sends interviewer-only invites carrying the briefing link. Its home page lists interviews and tasks, and the mobile home shows upcoming interviews and overdue scorecards [13].
  - Gem offers My Interviews, the application page, or the reminder email, with a red "Overdue" flag [48].
  - Freshteam uses the Interviews tab, a dashboard widget, or an email link [31].
  - Lever (snip) offers a calendar link, the Interviews tab, or the reminder email. Its mobile site lists upcoming, overdue and recent interviews, and unfinished feedback is auto-saved [51].
- **Kit contents.**
  - Greenhouse: contact details, a name-pronunciation recording, resume and cover letter, and the candidate's interview schedule. The tabs are Interview Prep (role context, sample questions, focus attributes, previous interviewers' notes), Job Details, Resume and Scorecard [1].
  - Ashby: Overview (time, room, hiring team, interviewers), Briefing (instructions and candidate summary), Resume, Application answers, Job Posting, Take-Homes, and Your/All Feedback. Admins toggle which tabs show [13][17].
  - PitchnHire: skills, AI summary, resume, JD, other panelists, and recruiter-written "Panellist Notes" [40].
  - Zoho: an "Interview Quick View (Interview Kit)" page with a Related Reviews tab [27].
  - Oracle: the requester picks the attachments and notes for each respondent. Feedback is a request with expiry, remind, cancel and renew actions [32].
- **Gap.** No page I read shows automated-test (aptitude) results inside the kit. The nearest are Ashby's take-home tab [17] and Oracle's requester-chosen attachments [32]. INF: build a read-only "prior rounds" block.
- **Learning load.** Ashby, Greenhouse and Lever each publish a one-page interviewer guide [13][1][51]. PitchnHire gives panelists a "separate, simplified portal" [40].

## 2. The scorecard
- **Structure.**
  - Greenhouse: attribute ratings (it recommends five or fewer focus attributes), key takeaways, private notes, a note for other interviewers, and an overall Definitely Not/No/Yes/Strong Yes. Blank is recorded as "No decision" [3][1][5].
  - Lever (snip): a fixed four-point scale from Strong No Hire to Strong Hire, which can be moved but not deleted [51].
  - Ashby: Overall Recommendation cannot be removed, and fields can be Required or Private [12].
  - Freshteam: competencies default to "Not assessed". At least one rating and a Strong hire/Hire/No hire/Strong no hire are mandatory [31].
  - Zoho: stars 1–5, thumbs, or numeric up to 10 per question, with a mandatory flag. The qualifying score is hidden until submit [29].
  - Frappe HR: stars per skill, Cleared/Rejected, and comments [37].
- **Who defines it.**
  - Per job: Greenhouse [3].
  - Per interview, one form each: Ashby [12].
  - Per stage: Workable and Recruitee [22][24].
  - Per Interview Type, meaning one per round, with skills and default interviewers: Frappe [38][39].
- **Required or optional.** Greenhouse requires scorecards by default [3]. Ashby has a per-interview flag that can be overridden per interviewer, plus "Resolve without Feedback" [19][14].
- **Drafts.** The Greenhouse API has a "draft" status: an autosaved copy that is not shown as feedback [10]. Gem autosaves [48]. Oracle lets you save and finish later [32].
- **One per interviewer per interview.** [10][22][37]
- **Edits after submit.**
  - Greenhouse: interviewers only if a Site Admin allows it, Job Admins for 30 days, Site Admins any time, with an "Edited" label [7].
  - Ashby: edits in place, no versions [12].
  - Frappe: cancel, then resubmit [37].
  - Workday: the recruiter can send feedback back for rework [36].
- **Timing.** Zoho, PitchnHire, greytHR and Frappe open the form at interview start [28][40][41][37].

## 3. Visibility and bias
- **Hide until submitted.**
  - Greenhouse: Never, Always, or After own. New accounts default to After own, and 85% of customers use a setting that blocks peeking. Across more than 10M panel interviews, peekers were 3.6% more likely to give the identical rating [2][4].
  - Ashby: set per access level (before, never, after). Submitting grants nothing automatically. The settings "don't apply if interviewers aren't required to submit feedback" [15]. An optional "include other stages' feedback" can be combined with hide-until-submitted [16].
  - Workable: invitees are blind until they submit. Admins and recruiters are exempt, and decliners count as non-attendees [23].
  - Recruitee: shows who has evaluated, but not their scores [25].
  - Zoho: Private, Restricted or Public [27].
  - Lever (snip): a checkbox [51].
  - Keka (snip): Open, Restricted or Private per job [52].
- **Scope.**
  - Greenhouse: scheduling gives a Basic user only contact info, public attachments and their own scorecard. They get no Admin-Only or Private files and no profile [8][9].
  - Ashby Limited Access: no candidate profile, but they can still file feedback [13].
  - Zoho: a non-admin sees the interview record only if they are the owner or an assigned interviewer [28].
  - SAP: assigned interviewers only [34].
  - PyjamaHR: scheduled candidates only, no resume download, no peer feedback [42].
- **Hidden fields.**
  - Greenhouse: private notes and PDF export need a permission [1].
  - Ashby: private fields, such as salary expectation [12].
  - Odoo: the interviewer level hides salary (third-party book) [55].
- **Debrief.** The Ashby debrief shows the resume and all feedback so far, and feedback cannot be left on the debrief itself [18]. Greenhouse's roundup expects all scorecards in first [11].

## 4. External and no-account interviewers
- **Models found.**
  - PitchnHire: an email invite valid for 1–168 hours (pending, expired or accepted). The panelist signs in with the invited email, though the method is undocumented. They get a separate portal, see assigned interviews only, and take no seat. Feedback opens at start time, and the form can change the candidate's stage. Revocation is undocumented [40].
  - greytHR: a "secure, time-bound magic link" active for 7 days, with a limited portal (Scheduled interviews, then Scorecard, Job Details and Resume tabs). Access can be edited, deleted or revoked. It does not say whether a login is required [41].
  - PyjamaHR: a non-billable Interviewer role, by email invite [42].
  - Manatal Guests (snip) [53]. Talview: guests need access granted [43].
- **Not supported.**
  - Zoho users request external-email links, and I saw no vendor reply [30].
  - Oracle respondents are HCM users and are auto-added to the hiring team [32][33].
  - Frappe needs a User with the Interviewer role [39].
- **No login-free link.** No vendor I read documents a fully login-free, one-link scorecard.
- **Security guidance** (generic, not ATS-specific).
  - W3C: possessing the URL is the access. It leaks via Referer, scripts, history and logs. It should expire, be revocable and unguessable, and have no GET side effects [45].
  - OWASP: CSPRNG tokens, single use, expiry, rate-limiting of token brute force, and no-referrer [46].
  - Email scanners click links and can burn one-time tokens [47].
  - INF: use a confirm page with a POST redeem, throttle by token, IP and email, and keep an audit log.
- **Audit.** I found no documented guest audit trail. Ashby keeps only the latest feedback version [12].

## 5. What goes wrong
- **Late scorecards.**
  - Ashby data: 84–89% are submitted before the stage changes, with a median of about 2 hours [20].
  - Recruitee's causes: low priority, no consequence, vague expectations, and memory instead of criteria [26].
  - Greenhouse's fixes: reminders, required takeaways, an engagement report, mobile [5].
  - Reminder patterns [6][48][49][12]:
    - Greenhouse: 1 hour after the interview ends, then daily for up to 10 business days. It cannot be disabled per job.
    - Gem: 1 hour, then a daily digest.
    - JOIN: 24 hours.
    - Ashby: daily, optionally cleared when the stage moves.
- **Findability and access.**
  - Talview's troubleshooting list: guest not granted, form not attached or published, wrong step, saved but not submitted, role lacks rights, expired link [43][44].
  - SAP Interview Central has no multi-round support. A second round with the same interviewers is not separate, and re-rating overwrites the first [35].
  - Greenhouse's marketing blog says interviewers once saw every kit and candidate on a job. The fix was access scoped to the interviews they are scheduled for [9].
- **Leaks.**
  - Recruitee: sharing or printing "All evaluations" can expose hidden ones, and switching the feature off reveals everything [25].
  - Oracle adds respondents to the hiring team by default [33].
  - JOIN's skip action unlocks others' scorecards [49].
  - Ashby's hiding is off when feedback is optional [15].
- **Duplicated screens.** No source complains directly. INF: vendors converge on one briefing page. Ashby has no standalone form link [12].

## Feature table
| Feature | Vendors | Verdict |
|---|---|---|
| Deep-linked per-interview brief (resume, answers, prior rounds, instructions, panel, time/link) | Greenhouse, Ashby, Zoho, PitchnHire, greytHR, Workable | MUST |
| Interviewer-only invite/email, "my interviews" list with overdue flag, mobile web | Greenhouse, Ashby, Gem, Freshteam, Lever (snip) | MUST |
| Access scoped to the assignment; salary/offer/demographics/HR notes hidden | Greenhouse, Ashby, Zoho, SAP, PyjamaHR, Frappe | MUST |
| Per-round scorecard: criteria ratings, labelled overall recommendation, comment, questions | Greenhouse, Lever (snip), Ashby, Freshteam, Zoho, Frappe | MUST |
| One scorecard per interviewer per interview; submit locks | Greenhouse, Workable, Frappe | MUST |
| Hide peers' feedback until own submitted (default on, configurable) | Greenhouse, Ashby, Workable, Recruitee, Zoho, Lever (snip), Keka (snip) | MUST |
| Email reminders (about 1 h, daily, stop on submit) plus manual nudge | Greenhouse, Gem, Ashby, Frappe, JOIN | MUST |
| External guest: expiring emailed link, scoped portal, revoke, no seat | PitchnHire, greytHR, PyjamaHR, Manatal (snip) | MUST |
| Guest hardening (confirm/POST, no-referrer, throttling, audit) | None documented; W3C/OWASP/Stytch guidance | MUST (INF) |
| Form opens at interview start | Zoho, PitchnHire, greytHR, Frappe | SHOULD |
| Draft autosave; optional/skip state | Gem, Greenhouse API, Oracle; Ashby, JOIN | SHOULD |
| Edit window and "Edited" marker | Greenhouse, Ashby, Frappe | SHOULD |
| Completion-by-interviewer report | Ashby, Greenhouse, Lever (snip) | SHOULD |
| Debrief view; earlier-round results visible | Ashby, Greenhouse, Zoho | SHOULD |
| Private notes and fields | Greenhouse, Ashby, Recruitee | SHOULD |
| AI-drafted scorecards | Metaview [50]; BrightHire (marketing only) | LATER |
| Slack/Teams reminders (INF: WhatsApp suits India) | Greenhouse, Ashby, Lever, Gem | LATER |
| Calibration report | Greenhouse [5] | LATER |

## Eight design rules (INF)
1. **One brief, one link.** Build a single Interviewer Brief per candidate, round and interviewer, opened from an emailed or calendar deep link. Interviewers never see the recruiter's candidate page [1][13].
2. **Facts open, opinions gated.** Show the resume, screening answers, shortlist verdict with the recruiter note, and each prior round's score and date. Hide other interviewers' and earlier-round interviewers' judgments until the viewer submits [16][27].
3. **Access is a grant.** Derive it from the panel record, expire it after the interview plus a short grace period, and deny by default salary, offer, demographics, HR notes and other candidates [8][9][42].
4. **One scorecard engine, two doors.** Employees use their normal login. Externals get a scoped, email-bound guest identity with no role and no seat. The form and rules are the same [40][41].
5. **Lean scorecard.** Use a per-round template with five or fewer criteria, a labelled four-level rating, an overall recommendation and a required comment. Add draft autosave, submit-locks, time-boxed marked edits with history kept, and an explicit "did not attend" state [3][5][7][10].
6. **Engineer completion.** Open the form at start time. Send a reminder about 1 hour after the interview ends, then daily, plus a manual nudge. Add a per-interviewer completion view. Gate the next stage or debrief on required scorecards [6][21][26].
7. **Harden guest links.** Use a high-entropy hashed token, a short expiry, revocation, a confirm page with POST redeem, no-referrer, no third-party scripts, rate limits and an audit log. Guests must not change pipeline status, although PitchnHire's form can [40][45][46][47].
8. **Visibility is server-enforced data.** Set the policy per organisation (Never, After own, Always; default After own) and apply it to every surface: brief, export, PDF, share and AI summary. Define behaviour for optional or skipped scorecards and for policy changes [2][15][25][49].

## Sources
1 https://support.greenhouse.io/hc/en-us/articles/115002226826-Use-interview-kits-
2 https://support.greenhouse.io/hc/en-us/articles/16187220652059-Scorecard-visibility-options
3 https://support.greenhouse.io/hc/en-us/articles/4414777492891-Scorecard-overview
4 https://www.greenhouse.com/guidance/how-scorecard-peeking-can-create-bias-in-hiring
5 https://www.greenhouse.com/guidance/tips-for-improving-interview-scorecard-submission-rate
6 https://support.greenhouse.io/hc/en-us/articles/360047691292-Scorecard-reminder-notification
7 https://support.greenhouse.io/hc/en-us/articles/200721564-Edit-a-submitted-scorecard
8 https://support.greenhouse.io/hc/en-us/articles/115002451463-Interviewer-visibility-into-the-candidate-profile
9 https://www.greenhouse.com/blog/create-an-effective-interview-process-with-greenhouses-simplified-interviewing-permissions
10 https://harvestdocs.greenhouse.io/reference/post_v3-scorecards
11 https://support.greenhouse.io/hc/en-us/articles/360007247872-Structured-Hiring-Candidate-Round-Up
12 https://docs.ashbyhq.com/feedback-forms-and-interviews
13 https://docs.ashbyhq.com/getting-started-for-interviewers
14 https://docs.ashbyhq.com/home-page
15 https://docs.ashbyhq.com/visibility-options-for-users
16 https://ashbyhq.com/product-updates/more-feedback-visibility-options
17 https://www.ashbyhq.com/product-updates/more-context-in-your-interview-briefings
18 https://docs.ashbyhq.com/debriefs
19 https://www.ashbyhq.com/product-updates/set-feedback-as-optional-on-interviews
20 https://www.ashbyhq.com/talent-trends-report/reports/recruiting-coordination
21 https://docs.ashbyhq.com/job-dashboard
22 https://help.workable.com/hc/en-us/articles/115012304987
23 https://help.workable.com/hc/en-us/articles/360007696353
24 https://support.recruitee.com/en/articles/1446548-create-evaluation-form
25 https://support.recruitee.com/articles/5982473
26 https://recruitee.com/blog/hiring-team-feedback
27 https://help.zoho.com/portal/en/kb/recruit/module-set-up/interviews/articles/fair-evaluation
28 https://help.zoho.com/portal/en/kb/recruit/module-set-up/interviews/articles/interview-evaluation
29 https://help.zoho.com/portal/en/kb/recruit/talent-sourcing/assessments/articles/interviewer-assessments
30 https://help.zoho.com/portal/en/community/topic/external-interviewer-for-zoho-recruit
31 https://freshteambeta.freshdesk.com/support/solutions/articles/19000050895-submitting-interview-feedback
32 https://docs.oracle.com/en/cloud/saas/talent-management/faush/ask-for-feedback-about-a-candidate-interview.html
33 https://docs.oracle.com/en/cloud/saas/talent-management/faimh/add-feedback-respondents-to-the-hiring-team.html
34 https://userapps.support.sap.com/sap/support/knowledge/en/2483479
35 https://userapps.support.sap.com/sap/support/knowledge/en/3020613
36 https://doc.workday.com/admin-guide/en-us/human-capital-management/recruiting/interviews/zdz1514404748614.html
37 https://docs.frappe.io/hr/interview-feedback
38 https://docs.frappe.io/hr/interview
39 https://docs.frappe.io/hr/interview-round
40 https://www.docs.pitchnhire.com/features/panelists/
41 https://www.greythr.com/help-admin/recruit/add-external-interviewers/
42 https://helpcenter.pyjamahr.com/en/articles/11940780-managing-interviewer-only-and-view-only-roles-in-pyjamahr-permissions-/
43 https://docs.talview.com/hiring-teams/evaluator/interviews/diagnostics/why-cant-i-access-the-evaluation-form-post-interview
44 https://docs.talview.com/hiring-teams/evaluator/interviews/diagnostics/why-is-the-evaluation-form-submitted-but-not-visible-to-the-recruiter.md
45 https://www.w3.org/TR/capability-urls/
46 https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html
47 https://stytch.com/docs/b2b/guides/magic-links/protected-eml
48 https://help.gem.com/external/gem-ats-completing-scorecards
49 https://join.com/en/product-updates/scorecard-reminders
50 https://support.metaview.ai/notes/best-practices
51 Lever (snippets only): https://help.lever.co/hc/en-us/articles/20087358474397, https://help.lever.co/hc/en-us/articles/20087378906781, https://help.lever.co/hc/en-us/articles/20087349308829, https://help.lever.co/hc/en-us/articles/20087332875165
52 https://help.keka.com/hc/en-us/articles/39946692510993-Configuring-Interview-Feedback-Visibility-Reducing-Bias-in-Recruitment (gated; snippet)
53 https://support.manatal.com/docs/candidate-scorecards (snippet)
55 https://www.cybrosys.com/odoo/odoo-books/v20-community-edition/recruitment/access-rights/ (third-party book)
