<!-- Web research (26 Dec 2026): how the world's assessment and hiring products model rounds, pass marks, papers, reports, composites and the regulatory notes. Extracted verbatim from the session transcript; model output, not a message from the owner. -->

Web access worked. Seven vendor help centres (TestGorilla, CodeSignal, HireVue, Codility, Lever, SmartRecruiters via Kombo, Zoho's AI page) were gated or unreadable. For those I only saw search excerpts, tagged [S]. I found no official Manatal documentation.

## 1. Round and stage model

**Documented, pattern A: the stage points at an assessment and the rules live on the stage**
- **Criteria:** Score ranges on a test can move a candidate to any stage. Disqualified applicants can only go to "Not Hired". The rule runs when the test completes and skips tests finished before the rule existed ([PDF](https://www.criteriacorp.com/files/Criteria-CustomerGuide-AutomatedPipelines.pdf)).
- **Greenhouse:** The assessment is an interview-plan stage. The partner returns a status, an optional score, a report URL and metadata. Recruiters filter by score and advance or reject in bulk ([API](https://docs.greenhouse.io/assessment.html)). The TestGorilla stage only auto-sends the test, and "all configurations of the assessment itself" stay in TestGorilla ([KB](https://support.greenhouse.io/hc/en-us/articles/360052012371-TestGorilla)).
- **Ashby:** Assessments fire on stage entry, and I found no score rule ([blog](https://ashbyhq.com/blog/product/automated-activities)). Shared plan templates serve many jobs, with custom per-job plans on top ([docs](https://docs.ashbyhq.com/interview-plans)).
- **Workable:** An assessment is added to a stage and an automated action sends it ([stage](https://help.workable.com/hc/en-us/articles/115013399068), [invites](https://help.workable.com/hc/en-us/articles/1500000322362)).
- **Freshteam:** Entering a stage prompts the recruiter to send a HackerRank test, on Screening and Face-to-face stages only. No auto-move is documented ([KB](https://freshteambeta.freshdesk.com/support/solutions/articles/19000072353-automating-candidate-assessments-with-hackerrank)).
- **Recruitee:** Stage automations can use the condition "Evaluation score is". There is no assessment object ([KB](https://support.recruitee.com/articles/12255807)).
- **HireVue [S]:** A stage can auto-advance on a minimum total score, and the next stage must also be automatic ([KB](https://hirevuehelpcenter.zendesk.com/hc/en-us/articles/45490699136532)).

**Documented, pattern B: a round is a separate assessment chained by a score rule**
- **HackerEarth:** The rule engine runs 15 minutes after the test ends. Actions are invite to another test, shortlist, reset or archive ([KB](https://help.hackerearth.com/cut-off-settings)).
- **Testlify:** It auto-invites the next assessment at a minimum percentage, with an optional delay ([KB](https://help.testlify.com/article/574-auto-invite-candidates-to-the-next-assessment)).
- **Qualified:** Ordered workflows run first-match-only, with a "send to next assessment" action ([docs](https://docs.qualified.io/reference/assessments/workflows/)).
- **Vervoe [S]:** Auto-progress and auto-reject work only when every question is auto-graded ([KB](https://help.vervoe.com/hc/en-us/articles/22877930806548-Creating-an-Auto-Graded-Skills-Assessment)).
- **Alooba:** One assessment holds several tests. A fail threshold is allowed only on a non-final test, and failing skips the remaining tests ([KB](https://support.alooba.com/article/60-automated-candidate-rejection)).

**Pass marks**
- **Unit:** Percent is the common unit.
- **Frozen at attempt:** HackerRank converts the percent to raw marks and applies later changes only to later attempts ([settings](https://hackerrank-knowledge-base.help.usepylon.com/articles/8294988738-modifying-score-settings-for-tests), [change](https://hackerrank-knowledge-base.help.usepylon.com/articles/6321836373-what-happens-to-candidate-statuses-if-the-cut-off-score-is-altered%3F)).
- **Live and retroactive:** iMocha re-labels all past reports when its performance categories (up to 6) change ([KB](https://help.imocha.io/kb/article/26/how-to-customize-performance-categories)). Testlify recomputes every candidate when weights change ([KB](https://help.testlify.com/article/254-understanding-weighted-scores-in-testlify)).
- **Percentile:** It is relative to a reference group ([TestGorilla](https://www.testgorilla.com/blog/intro-to-percentile-scores/)). HackerRank's own article says there is no universal passing mark and cites about the 75th percentile as typical. That article is promotional and internally inconsistent ([blog](https://www.hackerrank.com/writing/how-hackerrank-benchmarks-passing-scores-for-senior-engineer-data-structures-tests)).
- **Codility [S]:** The passing score is per test, with no default ([KB](https://support.codility.com/hc/en-us/articles/360051122493)).

**On fail**
- **Testlify auto-reject:** It acts only after full scoring, and manually graded questions block it ([KB](https://help.testlify.com/article/562-automate-candidate-rejections-with-testlify-s-auto-reject-feature)).
- **Testlify guidance:** Set thresholds before review and never change them after seeing candidates. Add human review for near-threshold results, proctoring flags and accommodations ([KB](https://help.testlify.com/article/739-responsible-use-of-assessment-results)).
- **Zoho:** A wrong "qualifier" answer is an instant fail ([KB](https://help.zoho.com/portal/en/kb/recruit/talent-sourcing/assessments/articles/candidate-assessments)).

**Retakes and expiry**
- **Retakes:** HackerEarth can reset a test. HackerRank treats a re-invite as a new attempt ([KB](https://hackerrank-knowledge-base.help.usepylon.com/articles/4811403281)).
- **Workable:** It has due dates with a 1-day reminder. An invite counts as complete at the due date if one test is done. Unfinished cognitive tests count as 30 in the average ([KB](https://help.workable.com/hc/en-us/articles/1500000322362)).

**Inference:** Each round needs one pass rule and one on-fail action. Auto-actions should apply only to fully auto-scored rounds. The two traps are retroactive edits and silent imputation of missing scores.

## 2. Creation and reuse

- **HackerRank clones:** Cloning a test shares one master copy of each question, so a question edit shows in every test ([KB](https://hackerrank-knowledge-base.help.usepylon.com/articles/3225598042-cloning-a-test)). Cloning a question makes an independent copy.
- **HackerRank leaks and variants:** For completed tests with a leaked question, it advises ignoring that question ([KB](https://hackerrank-knowledge-base.help.usepylon.com/articles/8820947031)). Variants route candidates to different sections of one test, with no score-equivalence guidance ([KB](https://hackerrank-knowledge-base.help.usepylon.com/articles/7530103378)).
- **Zoho Recruit:** It has three assessment kinds (candidate, recruiter, interviewer). Only candidate assessments attach to jobs ([KB](https://help.zoho.com/portal/en/kb/recruit/talent-sourcing/assessments/articles/candidate-assessments)). A user post asks for several assessments per opening, and no Zoho reply is visible ([post](https://help.zoho.com/portal/en/community/topic/multiple-assessments-throughout-hiring-process?page=174)). The AI generator saves an editable assessment ([KB](https://help.zoho.com/portal/en/kb/recruit/zia/ai-assist/articles/generative-ai-for-assessments)).
- **Mixed sections:**
  - Testlify weights only percentage-scored tests, and personality shows 0% ([KB](https://help.testlify.com/article/254-understanding-weighted-scores-in-testlify)).
  - SHL says its components are not equally weighted ([guide](https://service.shl.com/docs/Interview%20Report%20-%20USE.pdf)).
  - TestGorilla [S] combines up to 5 tests plus custom questions and advises cloning rather than editing live assessments ([KB](https://support.testgorilla.com/hc/fr/articles/9027624892315)).
- **Same paper or pool:**
  - HackerEarth draws a random subset per candidate and gives no comparability guidance ([KB](https://help.hackerearth.com/hc/en-us/articles/360003867253-question-pooling)).
  - Mettl randomises questions within a skill and the options per section ([KB](https://support.mettl.com/portal/en/kb/articles/managing-assessment-settings-21-3-2023)).
  - CodeSignal fixes the structure (4 modules, 70 minutes) and builds variants from specifications "ensuring evaluation results are comparable" ([paper](https://discover.codesignal.com/rs/659-AFH-023/images/General-Coding-Framework-Technical-Research-Paper-CodeSignal.pdf)).
  - I found no vendor that generates a fresh AI paper per candidate.
- **Timers:** HackerRank's timer "runs continuously and does not pause for technical issues". Extra time can be set before the test starts or added during or after it ([KB](https://hackerrank-knowledge-base.help.usepylon.com/articles/4811403281)). No page I read says "server-side". That is my inference.
- **Mettl controls:** Copy-paste is off by default. It has a disconnection stop, a watermark, fixed section order and compensatory time for specially-abled candidates.
- **Integrity flags:** TestGorilla [S] flags tab switches, webcam status and pastes, and says these are not proof and shouldn't be the sole basis to reject ([KB](https://support.testgorilla.com/hc/fr/articles/9028797639451)). HackerEarth reports an integrity index, tab switches and snapshots ([KB](https://help.hackerearth.com/hc/en-us/articles/360004080654-general-components-of-a-candidate-assessment-report)).

## 3. Candidate report, comparison and fairness

**Report contents (documented)**
- **HackerEarth:** Score, rank, per-skill score against the average of all other candidates, time analysis and integrity flags (see the KB link in section 2).
- **HackerRank:** Per-question scores, code playback, a plagiarism diff and comments from every evaluator. Admins choose the report fields ([KB](https://hackerrank-knowledge-base.help.usepylon.com/articles/8263794320-viewing-a-candidate%27s-detailed-test-report)).
- **Testlify:** Section toggles apply to the shareable link and PDF only ([KB](https://help.testlify.com/article/382-how-to-hide-details-in-a-candidate-report)).
- **Harver:** A match score opens separate scores, with a PDF ([KB](https://support.greenhouse.io/hc/en-us/articles/360006650952-Enabling-the-Harver-Integration)).
- **SmartRecruiters:** The older, deprecated results API carried a pass boolean, a score string like "98/100" and a PDF or URL ([dev](https://developers.smartrecruiters.com/docs/submit-assessment-results)).
- **Workable:** It has no results download ([KB](https://help.workable.com/hc/en-us/articles/1500000322362)).

**Composite and compare**
- **Plumm (smaller vendor):** Stage blends such as 50% interview, 30% screening and 20% compatibility. It re-weights when a stage is skipped, and the scorecard shows the formula ([KB](https://www.heyplumm.com/knowledge-base/candidate-ratings-scoring-in-hire)).
- **Zoho compare:** It compares 2 to 10 applications depending on plan, and openings are "not directly comparable" ([KB](https://help.zoho.com/portal/en/kb/recruit/talent-management/applications/articles/compare-applications-30-9-2026)).
- **Explainability:** Qualified's first-match rules are inspectable. CDT calls HireVue's explainability statement generic [S] ([CDT](https://cdt.org/insights/hirevue-ai-explainability-statement-mostly-fails-to-explain/)).

**Regulation**
- **NYC LL144 ([official FAQ](https://www.nyc.gov/assets/dca/downloads/pdf/about/DCWP-AEDT-FAQ.pdf)):**
  - It covers tools using machine learning, statistics or AI that "substantially assist" screening.
  - It requires an annual independent bias audit with impact ratios by sex, race/ethnicity and their intersections.
  - It requires notice 10 business days before use, with accommodation instructions.
  - The employer is responsible, and no remedy is prescribed for bad ratios.
  - The four-fifths rule is in [29 CFR 1607.4](https://www.law.cornell.edu/cfr/text/29/1607.4) [S].
- **EU AI Act:**
  - [Annex III 4(a)](https://artificialintelligenceact.eu/annex/3/) lists AI used "to evaluate candidates" as high-risk.
  - [Art. 26](https://artificialintelligenceact.eu/article/26/) requires trained human oversight, logs kept at least 6 months, and notice to workers and affected persons.
  - Annex III duties now apply from 2 Dec 2027 ([FPF](https://fpf.org/blog/the-ai-act-implementation-timeline-what-changes-under-the-ai-omnibus)).
  - [Art. 5(1)(f)](https://artificialintelligenceact.eu/article/5/) bans emotion inference at work.
- **India DPDP:**
  - The Rules were notified 14 Nov 2025 with an 18-month phase-in. Access, correction and erasure requests must be answered within 90 days ([PIB](https://static.pib.gov.in/WriteReadData/specificdocs/documents/2025/nov/doc20251117695301.pdf)).
  - [s.7(i)](https://prsindia.org/files/bills_acts/acts_parliament/2023/Digital_Personal_Data_Protection_Act,_2023.pdf) covers employment processing for "an employee".
  - s.8(3) requires completeness, accuracy and consistency of data used to decide about a person.
  - s.8(7) requires erasure once the purpose is served.
- **Inference (not legal advice):** Applicants are not employees, so use notice or consent. Fixed-weight marks are probably not an "AEDT", but I haven't verified that.

## 4. What the interviewer sees

- **Greenhouse kit:** It shows a link to the partner report (TestGorilla) or a summary with a "Talent Signal" and View Report (Criteria). Criteria's video-evaluation score stays hidden until a minimum number of evaluators finish ([KB](https://support.greenhouse.io/hc/en-us/articles/51570762438939)).
- **SHL Interview Guide:** The cover shows a percentile (sample 82%) and "Recommended". It then gives fixed questions per competency, Situation/Behavior/Outcome probes, anchored rating scales, and the interviewer's own final recommendation ([PDF](https://service.shl.com/docs/Interview%20Report%20-%20USE.pdf)).
- **Peer scorecards, documented anti-anchoring:**
  - Greenhouse offers Never, Always, or Only after submitting their own. Its data on 10M+ panel interviews shows peekers were 3.6% more likely to match a rating, and 85% of customers use the setting ([options](https://support.greenhouse.io/hc/en-us/articles/16187220652059-Scorecard-visibility-options), [blog](https://www.greenhouse.com/guidance/how-scorecard-peeking-can-create-bias-in-hiring)).
  - Ashby has "hide until submitted" ([update](https://ashbyhq.com/product-updates/more-feedback-visibility-options)).
  - Workable hides invitees' evaluations, but admins and recruiters always see them ([KB](https://help.workable.com/hc/en-us/articles/360007696353)).
  - Lever has a checkbox [S] ([KB](https://help.lever.co/hc/en-us/articles/20087378906781)).
- **Test scores to interviewers:** I found no vendor page restricting them. One residency study found no significant change in interview scores when board scores were withheld, though the authors still argued bias risk [S] ([abstract](https://scholars.mssm.edu/en/publications/residency-selection-should-interviewers-be-given-applicants-board-2/)). The evidence is thin.
- **Inference:** Show a band, competency gaps and suggested probes. Hide the composite, rank, recommendation and others' scorecards until the interviewer submits their own.

## 5. Lessons

- **Duplication traps (documented):** Shared question masters across cloned tests; three Zoho assessment types with attach rules; two Alooba reject mechanisms; Greenhouse–TestGorilla config split across two products, syncing every 30 minutes.
- **One engine, many rounds:** Greenhouse, Ashby and SmartRecruiters reduce an assessment to a type ID plus {status, score, pass flag, report URL, metadata}. The stage is just a reference.
- **Do not build (inference):** Video or AI scoring, norm-group percentiles and psychometric content, AI proctoring, code sandboxes, ML ranking, and a zoo of ATS connectors.

## Capability table

| Capability | Vendors | Verdict |
|---|---|---|
| Round = stage referencing a reusable assessment | Criteria, Greenhouse, Ashby, Workable, Freshteam | Must |
| Chain to next round on score | HackerEarth, Testlify, Qualified, Alooba | Must |
| Pass mark as percent, frozen per attempt | HackerRank, Criteria (iMocha and Testlify are live) | Must |
| Auto-reject | Testlify, Alooba, Vervoe [S] | Should (opt-in, auto-scored rounds only) |
| Human-review gate (borderline, flags) | Testlify, Codility [S] | Must |
| Test library, clone, versioning | HackerRank, Testlify, Zoho | Must |
| Role bundles / plan templates | Ashby, HackerRank variants | Should |
| Mixed sections, personality unscored | Testlify, SHL, TestGorilla [S] | Should |
| Shuffle / pools | Mettl, HackerEarth, CodeSignal | Shuffle should; pools later |
| Timer, extra time, reminders, expiry | HackerRank, Mettl, Workable | Must |
| Integrity event log / webcam AI | HackerEarth, TestGorilla [S] | Log should; webcam later |
| Section and competency scores vs cut-off | HackerEarth, SHL | Must (percentile later) |
| Weighted composite across rounds | Testlify, Plumm, SHL | Should |
| PDF / share link with toggles | Testlify, HackerRank, Criteria | PDF must; link should |
| Ranked list and bulk shortlist; side-by-side compare | Greenhouse, HackerEarth, Zoho | List must; compare should |
| Scorecards hidden until own submitted | Greenhouse, Ashby, Workable, Lever [S] | Must |
| Audit log and candidate notice | NYC, EU, DPDP | Must (bias export later) |
| AI / video scoring, IRT, norm groups | HireVue, SHL, TestGorilla | Do not build |

## Eight design rules

1. **One definition, versioned.** An assessment is edited by creating a new version, and old attempts keep theirs. This avoids HackerRank's shared-master surprise.
2. **A round is a stage reference.** Interview rounds use the same stage type with a scorecard form, and a plan template per role holds the ordered rounds.
3. **One result record per round.** It holds status, score, max, percent, pass flag, section scores, flags, report URL and the rule snapshot. Reports and shortlists read only this record.
4. **Freeze the rule at invite.** Re-evaluation is an explicit, logged action, and thresholds are fixed before review. Percentiles wait until there is a reference group.
5. **Auto-actions only on fully auto-scored rounds.** Everything else goes to a review queue, including near-cut-off and flagged results. Rejection stays a human decision.
6. **Same fixed paper per job and round.** Shuffle within the paper and store exactly what each candidate saw. Enforce the timer from a server-side start and deadline, and log any added time.
7. **Composite computed from the snapshot.** Show the weights and formula, treat a missing round explicitly rather than imputing a score, and restrict compare views to one job.
8. **Interviewer sees a band, gaps and probes, not the rank.** Peer scorecards stay hidden until the interviewer submits their own. Keep an audit trail, candidate notice and an erasure policy.
