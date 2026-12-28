# S1 candidate pack: public API (for builder S2). Written 26 Dec 2026, first version. The class exists and `php -l` passes.

File: `C:\Users\MILAN\Downloads\hp_erp\app\Services\Talent\CandidatePack.php` (namespace `App\Services\Talent`). Resolve it from the container: `app(\App\Services\Talent\CandidatePack::class)` (its only constructor argument, `?HiringStages`, is optional, so `app()` and `new` both work, and a test can `app()->instance(CandidatePack::class, $fake)`).

## Call

```php
public function for(int $applicationId, int $tenantId, string $audience, ?int $viewerUserId = null): ?array
```

- `CandidatePack::HR = 'hr'`, `CandidatePack::INTERVIEWER = 'interviewer'`. Any other audience throws `InvalidArgumentException`. There is no default audience.
- Returns `null` when the application is not in this tenant or is soft-deleted: the caller answers 404 (same body for "missing" and "other tenant").
- `$viewerUserId` (the reader's `tbluser.id`) only drives `interviews[].is_mine`. `null` = no interview is marked mine.
- The caller authorises (is the viewer on the panel?). The pack only scopes by tenant.
- The interviewer pack is built by copying NAMED KEYS ONLY from the constant `CandidatePack::INTERVIEWER_ALLOW` (the one allow-list). Never copy it; never build a second pack.

## The interviewer pack: exactly these keys (anything else is a bug; readers must ignore unknown keys)

```
pack_version        int (1)
audience            "interviewer"
generated_at        ISO 8601 string
application
  id                int
  name              string ("Unnamed" when blank)
  job_title         string|null
  department        string|null
  applied_on        "Y-m-d"|null
  stage             string  (the organisation's own word for the board stage, e.g. "Assessment", "Interview")
  profile
    experience, education, current_location, employment_type   string|null
    skills[], certifications[]                                  list of short strings (max 40 each)
resume
  has_file          bool       (NO url: S2's signed-link endpoint is the only way to open the file)
screening
  summary
    strengths[]     list of <= 3 short strings
    gaps[]          list of <= 3 short strings
assessment
  rounds_total      int  (tests planned or sat; 0 when the role has no template and nobody sat one)
  complete          bool (every test of the plan is sat AND decided)
  rounds[]          list (0 or 1 element today; the loop groups by round_no when slice S3 adds it)
    round_no        int (1 today)
    name            string (the template's title, else the paper's, else "Test N")
    kind            "simple" | "competency"
    state           "invited" | "started" | "submitted" | "graded"
    band            "strong" | "meets" | "borderline" | "below" | "pending"
    competencies[]  { competency_id:int, name:string, required_level:int|null, level:int|null, gap:int|null, mandatory:bool }
                    gap = max(0, required_level - level), 0 = requirement met, null = not measured yet or no requirement
    probes[]        { competency:string, topics:list<string, <= 3> }   (only competencies BELOW the required level; none for a "simple" round)
verdict             null on a host without the five shortlist columns; otherwise
  value             "advance" | "hold" | "decline" | null (null = no decision yet)
  label             "Move to interview" | "Hold" | "Do not move forward" | "No decision yet"
  reason            string|null   (S2: withhold until the viewer's own scorecard is submitted; in wave 1 never show it)
interviews[]        oldest first
  interview_no      int  (the schedule's round_no counter; falls back to the position 1, 2, ...)
  date              "Y-m-d"|null
  time              "HH:MM"|null
  status            string (stored word, e.g. "Scheduled", "Completed", "Cancelled"; "Scheduled" when blank)
  is_mine           bool
```

Bands: strong = pass bar + 15 points or more; meets = at or over the bar; borderline = up to 10 points under; below = further under; pending = not graded, or an answer still waits for a human mark, or no bar known. The interviewer never gets a percent, score, pass mark, margin, composite, rank, answer, answer key, AI match or recommendation. It never contains salary, e-mail, mobile, offer, notes, tags, recruiter, consent, other candidates, or scorecards.

Probes: deterministic, no AI. For each competency below its required level: up to 3 of the organisation's authored level descriptions (`ProficiencyDescriptions::forCompetencies`), from the required level down to the first level the candidate has not shown (texts cut at 240 characters); if the organisation wrote none, up to 3 labels of the paper's KASBA items the candidate lost marks on, most marks lost first.

## HR pack (audience `hr`): the same keys plus (S2 does not need these, listed for completeness)

`application`: `status` (stored word), `stage_key`, `email`, `mobile`, `expected_salary` (float|null), `job_id`, `jobrole_id`, `recruiter {id,name}|null`, `candidate_id`, `consent {status}|null`. `resume.url`. `screening.ai {competency_match, cultural_fit, predicted_success, overall_fit_score, ranking_score, recommendation}|null`, `screening.review {ai_score, keywords_matched, comments, reviewed_by, reviewed_at}|null`. Per round: `sitting_id, attempt_no, attempts[], score, max_score, percent, pass_percent, margin, qualified (bool|null), qualification_marks, weight, fit_percent, strategy, title, invited_at, submitted_at, graded_at, expires_at, link_used, time_taken_s, overtime_s, marked_by {auto, ai, manual}, awaiting, flags[]`; per competency also `score_percent, measured_items`. `verdict`: `source, by (name), at, needs_decision, why[]`. `interviews[]`: `interviewers [{id,name}]`, `feedback_count`. Top level: `scorecards {available, count}`, `offer {id,status}|null`, `history[]` (<= 20). No `composite` (slice S7). No `application.reference` (there is no such column in the source).

## Status at 13:36 (26 Dec): the class is COMPLETE, not just a skeleton

All parts are built and tested (`tests/Feature/Talent/CandidatePackTest.php`, 36 tests, green): application + profile, resume flag, CV screening summary, rounds with band + competencies + probes, verdict, interviews with `is_mine`, and the HR-only blocks. You can wire `InterviewBrief` to the real class now. `history` (HR only) is read through the audit layer's own `AuditQuery` / `AuditViewer`; that layer lets only an administrator or an auditor read the history of a record that is not a person, so an HR or recruiter reader gets `[]` there (not your concern: the interviewer pack has no `history`).

The verdict columns need migration `2027_02_04_090000` (mine; never applied). On a host without them `verdict` is `null` in both audiences.

## Other public method

`currentRound(int $applicationId, int $tenantId): ?array` returns the HR-shaped current round (with internal `_attempt_id`, `_test_id`, `_engine_user`, `_blueprint_id` keys). `TalentAssessmentController::result()` uses it. You do not need it.

## What S2 must do

1. `InterviewBrief` calls `app(CandidatePack::class)->for($applicationId, $tenantId, CandidatePack::INTERVIEWER, $viewer->id)` and merges only viewer / interview context on top (never re-adds a key the allow-list removed).
2. `null` = 404. `verdict` may be `null` (old host): render nothing for the decision.
3. The pack's `interviews[]` carries every interview of the application (also other people's, with `is_mine` false). The brief decides which one is "the current one" from its own interview id: the pack has no interview id on purpose.
4. `is_mine` here uses a small private parser (ints, strings, "12,15", JSON; 12 never matches 112). When your `InterviewRoster::parse()` exists, tell the lead and the pack will call it.
