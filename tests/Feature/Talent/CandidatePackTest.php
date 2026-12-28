<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Services\Talent\CandidateCompetencyRollup;
use App\Services\Talent\CandidatePack;
use App\Services\Talent\ShortlistVerdict;
use InvalidArgumentException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\Support\BuildsCandidatePackWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE CANDIDATE PACK (Talent interviewer programme, wave 1, 26 Dec 2026): one read model of a candidate, two audiences.
 *
 * What is proved here, with the numbers worked out by hand:
 *   - the HR pack holds the whole picture and the interviewer pack holds ONLY the allow-list, which is one constant;
 *   - SENTINEL SCAN: every value an interviewer must never see (salary, e-mail, mobile, notes, the offer, the recruiter, the AI's view, another candidate, a tag, who decided) is seeded with a
 *     unique marker, found in the HR pack (so the scan is not empty), and found NOWHERE in the JSON of the interviewer pack;
 *   - the BAND at every edge of the bar, the probes (authored level descriptions first, else the items the candidate lost marks on), and "pending" for a paper nobody has marked;
 *   - a host that lacks a table or a column answers with what it has; another organisation's rows are never read.
 *
 * The world: BuildsCandidatePackWorld (organisations 6 and 7). The Accountant's template: 20 marks, pass mark 10, so the bar is 50 percent. The organisation's capability scale is the default one
 * (level 5 from 90 percent, 4 from 75, 3 from 60, 2 from 40, otherwise 1).
 */
class CandidatePackTest extends TestCase
{
    use BuildsCandidatePackWorld;
    use CreatesEventStore;

    // markers an interviewer must never see
    private const M_SALARY = 7654321;

    private const M_EMAIL = 'zz-marker-mail@candidates.invalid';

    private const M_MOBILE = '9990001234';

    private const M_EVAL_NOTE = 'EVAL-NOTE-MARKER-9f3';

    private const M_SCHEDULE_NOTE = 'SCHEDULE-NOTE-MARKER-2c1';

    private const M_OFFER_ID = 913742;

    private const M_OFFER_SALARY = 'OFFER-SALARY-MARKER-31x';

    private const M_OFFER_NOTE = 'OFFER-NOTE-MARKER-77a';

    private const M_RECOMMEND = 'AI-RECOMMENDATION-MARKER-5kz';

    private const M_KEYWORDS = 'KEYWORDS-MARKER-aa1';

    private const M_COMMENTS = 'REVIEW-COMMENTS-MARKER-bb2';

    private const M_TAG = 'TAG-MARKER-xk';

    private const M_RECRUITER = 'Zxqrecruiter';

    private const M_DECIDER = 'Zzdecider';

    private const M_OTHER_CANDIDATE = 'Zzother Candidatemarker';

    private const M_RESUME = 'resume_6_Meera.pdf';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPackWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    private function pack(int $application, string $audience = CandidatePack::HR, ?int $viewer = null, int $tenant = self::HS_T): ?array
    {
        return app(CandidatePack::class)->for($application, $tenant, $audience, $viewer);
    }

    private function sitting(int $id): object
    {
        return DB::table('talent_candidate_assessments')->where('id', $id)->first();
    }

    /** A decided competency paper of the Accountant: marks per question, the template linked, decided by the real rule, the roll-up kept. */
    private function decidedSitting(array $scores, string $strategy = 'competency'): array
    {
        $s = $this->competencySitting($scores, 57, $strategy);
        // the world made the application with a bare name: give it the profile of this suite's candidate
        DB::table('talent_job_applications')->where('id', $s['application'])->update([
            'first_name' => 'Meera', 'middle_name' => 'K', 'last_name' => 'Shah', 'experience' => '4 years', 'education' => 'B.Com', 'skills' => 'Tally, Excel; GST filing|Reconciliation',
            'certifications' => 'CA Inter', 'current_location' => 'Pune', 'employment_type' => 'Full-Time', 'applied_date' => '2026-12-10 09:30:00',
            'resume_path' => 'https://files.invalid/resume_6_Meera.pdf',
        ]);
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['blueprint_id' => $this->assessmentTemplate(self::R_ACCOUNTANT)]);
        $this->sittingService()->finaliseAndShortlist($this->sitting($s['sitting']), self::HS_T, null);

        return $s;
    }

    // ── the contract: audiences, null, the one constant ──────────────────────────────────────────────────────────────────────────

    public function test_only_the_two_audiences_exist_and_there_is_no_default(): void
    {
        $application = $this->packApplication();

        foreach (['', 'public', 'HR', 'candidate', 'admin'] as $audience) {
            try {
                $this->pack($application, $audience);
                $this->fail('"' . $audience . '" is not an audience');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('audience', $e->getMessage());
            }
        }

        $this->assertSame('hr', CandidatePack::HR);
        $this->assertSame('interviewer', CandidatePack::INTERVIEWER);
        $this->assertSame('hr', $this->pack($application, CandidatePack::HR)['audience']);
        $this->assertSame('interviewer', $this->pack($application, CandidatePack::INTERVIEWER)['audience']);

        $signature = (new ReflectionMethod(CandidatePack::class, 'for'))->getParameters();
        $this->assertSame(['applicationId', 'tenantId', 'audience', 'viewerUserId'], array_map(fn ($p) => $p->getName(), $signature));
        $this->assertFalse($signature[2]->isOptional(), 'the audience has no default: the caller says who is reading');
        $this->assertTrue($signature[3]->isOptional());
    }

    public function test_an_application_that_is_missing_deleted_or_of_another_organisation_is_null_for_both_audiences(): void
    {
        $mine = $this->packApplication();
        $theirs = $this->packApplication([], 'Assessment', self::HS_T2);
        $gone = $this->packApplication();
        DB::table('talent_job_applications')->where('id', $gone)->update(['deleted_at' => self::HS_NOW]);

        foreach ([CandidatePack::HR, CandidatePack::INTERVIEWER] as $audience) {
            $this->assertNull($this->pack(987654, $audience), 'no such application');
            $this->assertNull($this->pack($theirs, $audience), 'another organisation\'s application is the same null as a missing one');
            $this->assertNull($this->pack($mine, $audience, null, self::HS_T2), 'and mine, asked as the other organisation');
            $this->assertNull($this->pack($gone, $audience), 'a deleted application');
            $this->assertNotNull($this->pack($mine, $audience));
        }
    }

    public function test_the_pack_is_resolved_from_the_container_so_that_a_consumer_can_swap_it(): void
    {
        $fake = new class extends CandidatePack {
            public function for(int $applicationId, int $tenantId, string $audience, ?int $viewerUserId = null): ?array
            {
                return ['fake' => $applicationId];
            }
        };
        $this->app->instance(CandidatePack::class, $fake);

        $this->assertSame(['fake' => 5], app(CandidatePack::class)->for(5, 6, CandidatePack::INTERVIEWER));
    }

    // ── what an interviewer may see: exactly the allow-list ──────────────────────────────────────────────────────────────────────

    /**
     * Every key of `$pack` is named by `$allow`, down to the rows of every list.
     *
     * @param  array<string, mixed>  $pack
     * @param  array<string, mixed>  $allow
     */
    private function assertWithinAllowList(array $pack, array $allow, string $where = 'pack'): void
    {
        foreach ($pack as $key => $value) {
            $this->assertArrayHasKey($key, $allow, $where . '.' . $key . ' is not on the interviewer allow-list');

            if ($allow[$key] === true) {
                $this->assertTrue($value === null || is_scalar($value) || (is_array($value) && array_is_list($value)), $where . '.' . $key . ' is a plain value');

                continue;
            }

            if ($value === null) {
                continue;
            }

            $rows = array_is_list($value) ? $value : [$value];
            foreach ($rows as $i => $row) {
                $this->assertIsArray($row);
                $this->assertWithinAllowList($row, $allow[$key], $where . '.' . $key . (array_is_list($value) ? '[' . $i . ']' : ''));
            }
        }
    }

    public function test_the_interviewer_pack_holds_only_the_named_keys_and_the_hr_only_blocks_are_not_there(): void
    {
        $s = $this->decidedSitting([5, 4, 2, 5]);
        $schedule = $this->schedule($s['application'], ['interviewer_id' => '[12,15]', 'round_no' => 1]);
        $this->assertGreaterThan(0, $schedule);

        $pack = $this->pack($s['application'], CandidatePack::INTERVIEWER, 12);

        $this->assertSame(['pack_version', 'audience', 'generated_at', 'application', 'resume', 'screening', 'assessment', 'verdict', 'interviews'], array_keys($pack));
        $this->assertWithinAllowList($pack, CandidatePack::INTERVIEWER_ALLOW);
        $this->assertSame(['id', 'name', 'job_title', 'department', 'applied_on', 'stage', 'profile'], array_keys($pack['application']));
        $this->assertSame(['experience', 'education', 'skills', 'certifications', 'current_location', 'employment_type'], array_keys($pack['application']['profile']));
        $this->assertSame(['has_file'], array_keys($pack['resume']));
        $this->assertSame(['summary'], array_keys($pack['screening']));
        $this->assertSame(['rounds_total', 'complete', 'rounds'], array_keys($pack['assessment']));
        $this->assertSame(['round_no', 'name', 'kind', 'state', 'band', 'competencies', 'probes'], array_keys($pack['assessment']['rounds'][0]));
        $this->assertSame(['competency_id', 'name', 'required_level', 'level', 'gap', 'mandatory'], array_keys($pack['assessment']['rounds'][0]['competencies'][0]));
        $this->assertSame(['value', 'label', 'reason'], array_keys($pack['verdict']));
        $this->assertSame(['interview_no', 'date', 'time', 'status', 'is_mine'], array_keys($pack['interviews'][0]));
        foreach (['scorecards', 'offer', 'history'] as $hrOnly) {
            $this->assertArrayNotHasKey($hrOnly, $pack);
        }
    }

    public function test_a_key_the_pack_gains_later_is_invisible_to_an_interviewer_until_it_is_named_in_the_one_constant(): void
    {
        $project = new ReflectionMethod(CandidatePack::class, 'project');
        $pack = app(CandidatePack::class);

        $copied = $project->invoke($pack, [
            'pack_version' => 1,
            'invented_block' => ['salary' => 9],
            'application' => ['id' => 4, 'name' => 'A', 'brand_new_key' => 'LATER', 'profile' => ['skills' => ['x', 'y'], 'smuggled' => ['an' => 'object']]],
            'assessment' => ['rounds' => [['round_no' => 1, 'percent' => 77, 'competencies' => [['name' => 'C', 'score_percent' => 50]]]]],
        ], CandidatePack::INTERVIEWER_ALLOW);

        $this->assertSame([
            'pack_version' => 1,
            'application' => ['id' => 4, 'name' => 'A', 'profile' => ['skills' => ['x', 'y']]],
            'assessment' => ['rounds' => [['round_no' => 1, 'competencies' => [['name' => 'C']]]]],
        ], $copied, 'named keys only: the new key, the new block, the percent and the object under a leaf key are all left behind');

        // an object under a key that is a leaf is never copied whole
        $this->assertSame([], $project->invoke($pack, ['resume' => ['has_file' => ['a' => ['b' => 1]]]], ['resume' => ['has_file' => true]])['resume']);
    }

    /** @return list<string> */
    private function leafPaths(array $allow, string $prefix = ''): array
    {
        $out = [];
        foreach ($allow as $key => $rule) {
            $out = array_merge($out, $rule === true ? [$prefix . $key] : $this->leafPaths($rule, $prefix . $key . '.'));
        }

        return $out;
    }

    public function test_the_allow_list_names_nothing_an_interviewer_must_never_have(): void
    {
        $forbidden = ['salary', 'expected_salary', 'email', 'mobile', 'phone', 'offer', 'notes', 'note', 'tags', 'recruiter', 'consent', 'percent', 'score', 'max_score', 'pass_percent', 'margin', 'composite', 'rank',
            'answers', 'answer', 'key', 'fit_percent', 'ai', 'review', 'recommendation', 'url', 'candidate_id', 'sitting_id', 'scorecards', 'history', 'by', 'source', 'needs_decision', 'why', 'interviewers'];

        foreach ($this->leafPaths(CandidatePack::INTERVIEWER_ALLOW) as $path) {
            $leaf = substr($path, (int) strrpos('.' . $path, '.'));
            $this->assertNotContains($leaf, $forbidden, $path . ' must not be on the interviewer allow-list');
        }
    }

    // ── the sentinel scan ────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Everything an interviewer must never see, seeded with a marker, around one candidate who sat a paper and has an interview. */
    private function worldWithMarkers(): array
    {
        $recruiter = $this->packPerson(self::M_RECRUITER, 'Markerson');
        $decider = $this->packPerson(self::M_DECIDER, 'Person');

        $s = $this->decidedSitting([5, 4, 2, 5]);
        DB::table('talent_job_applications')->where('id', $s['application'])->update([
            'status' => 'Assessment',   // the rule moved a qualified candidate on: put them back where a decision is still to be taken
            'email' => self::M_EMAIL, 'mobile' => self::M_MOBILE, 'expected_salary' => self::M_SALARY + 0.5, 'recruiter_id' => $recruiter, 'candidate_id' => 4455,
            'shortlist_verdict' => 'advance', 'shortlist_source' => 'person', 'shortlist_by' => $decider, 'shortlist_at' => '2026-12-24 11:00:00', 'shortlist_reason' => 'Strong on ledgers',
        ]);
        $job = (int) DB::table('talent_job_applications')->where('id', $s['application'])->value('job_id');

        DB::table('talent_offers')->insert(['id' => self::M_OFFER_ID, 'sub_institute_id' => self::HS_T, 'job_id' => $job, 'application_id' => $s['application'], 'position' => 'Accountant',
            'status' => 'sent', 'salary' => self::M_OFFER_SALARY, 'notes' => self::M_OFFER_NOTE, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        DB::table('talent_evaluation_form')->insert(['job_id' => $job, 'candidate_id' => $s['application'], 'panel_id' => 3, 'sub_institute_id' => self::HS_T, 'notes' => self::M_EVAL_NOTE,
            'recommendation' => 'hire', 'status' => 'submitted', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        $this->schedule($s['application'], ['interviewer_id' => '[12,15]', 'round_no' => 1, 'panel_id' => 3, 'additional_notes' => self::M_SCHEDULE_NOTE]);
        DB::table('talent_screening_results')->insert(['candidate_id' => $s['application'], 'competency_match' => 83, 'cultural_fit' => 'High', 'predicted_success' => 'Likely', 'overall_fit_score' => 91,
            'ranking_score' => 77, 'skill_gaps' => json_encode(['Cost accounting', 'Audit planning']), 'strengths' => json_encode(['Tally (Advanced)', 'GST filing']), 'recommendation' => self::M_RECOMMEND,
            'sub_institute_id' => self::HS_T, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        DB::table('talent_resume_screenings')->insert(['sub_institute_id' => self::HS_T, 'application_id' => $s['application'], 'ai_score' => 71.5, 'keywords_matched' => self::M_KEYWORDS,
            'comments' => self::M_COMMENTS, 'reviewed_by' => $recruiter, 'reviewed_at' => '2026-12-22 09:00:00', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        DB::table('talent_application_tags')->insert(['sub_institute_id' => self::HS_T, 'application_id' => $s['application'], 'tag' => self::M_TAG, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);

        // another candidate of the same organisation, with a paper and an interview of their own
        [$firstName, $lastName] = explode(' ', self::M_OTHER_CANDIDATE);
        $other = $this->packApplication(['first_name' => $firstName, 'last_name' => $lastName, 'email' => 'other@candidates.invalid']);
        $this->gradedSitting($other, 18, 'graded', true, 58);
        $this->schedule($other, ['interviewer_id' => '[12]', 'round_no' => 1]);

        return $s + ['recruiter' => $recruiter, 'decider' => $decider, 'other' => $other];
    }

    public function test_sentinel_scan_none_of_the_hr_only_values_appears_anywhere_in_the_interviewer_json_but_all_of_them_are_in_the_hr_json(): void
    {
        $w = $this->worldWithMarkers();

        $hr = json_encode($this->pack($w['application'], CandidatePack::HR, 12));
        $interviewer = json_encode($this->pack($w['application'], CandidatePack::INTERVIEWER, 12));

        $markers = [
            'salary' => (string) self::M_SALARY, 'e-mail' => self::M_EMAIL, 'mobile' => self::M_MOBILE, 'the evaluation note' => self::M_EVAL_NOTE, 'the HR-private note of the schedule' => self::M_SCHEDULE_NOTE,
            'the offer id' => (string) self::M_OFFER_ID, 'the offer salary' => self::M_OFFER_SALARY, 'the offer note' => self::M_OFFER_NOTE, 'the AI recommendation' => self::M_RECOMMEND,
            'the CV keywords' => self::M_KEYWORDS, 'the reviewer\'s comments' => self::M_COMMENTS, 'the recruiter' => self::M_RECRUITER, 'who decided' => self::M_DECIDER,
            'the resume file' => self::M_RESUME,
        ];
        $carriedByHr = array_diff_key($markers, ['the evaluation note' => 1, 'the HR-private note of the schedule' => 1, 'the offer salary' => 1, 'the offer note' => 1, 'the CV keywords' => 0]);

        // the scan is not empty: what HR is allowed to read IS in the HR pack
        foreach (['salary', 'e-mail', 'mobile', 'the offer id', 'the AI recommendation', 'the CV keywords', 'the reviewer\'s comments', 'the recruiter', 'who decided', 'the resume file'] as $what) {
            $this->assertStringContainsString($markers[$what], (string) $hr, 'the HR pack carries ' . $what);
        }
        $this->assertNotEmpty($carriedByHr);

        // ...and none of it is in the interviewer's, nor the other candidate, nor a tag
        foreach ($markers + ['another candidate' => 'Candidatemarker', 'another candidate\'s e-mail' => 'other@candidates.invalid', 'a tag' => self::M_TAG] as $what => $marker) {
            $this->assertStringNotContainsString($marker, (string) $interviewer, 'the interviewer pack must not carry ' . $what);
        }

        // no numbers of the result either: they are in the HR pack and not in the interviewer's
        foreach (['"percent"', '"score"', '"max_score"', '"pass_percent"', '"margin"', '"composite"', '"rank"', '"fit_percent"', '"answers"', '"ranking_score"', '"overall_fit_score"', '"competency_match"', '"expected_salary"', '"recruiter"', '"consent"'] as $key) {
            $this->assertStringNotContainsString($key, (string) $interviewer, $key . ' is not an interviewer key');
        }
        foreach (['"percent"', '"score"', '"pass_percent"', '"expected_salary"', '"recruiter"'] as $key) {
            $this->assertStringContainsString($key, (string) $hr);
        }
    }

    public function test_what_an_interviewer_is_meant_to_see_is_there_and_the_decision_reason_is_in_the_pack_for_the_brief_to_withhold(): void
    {
        $w = $this->worldWithMarkers();

        $pack = $this->pack($w['application'], CandidatePack::INTERVIEWER, 12);

        $this->assertSame($w['application'], $pack['application']['id']);
        $this->assertSame('Meera K Shah', $pack['application']['name']);
        $this->assertSame('Accountant', $pack['application']['job_title']);
        $this->assertSame('2026-12-10', $pack['application']['applied_on']);
        $this->assertSame('Assessment', $pack['application']['stage']);
        $this->assertSame(['Tally', 'Excel', 'GST filing', 'Reconciliation'], $pack['application']['profile']['skills'], 'split at commas, semicolons and bars');
        $this->assertSame(['CA Inter'], $pack['application']['profile']['certifications']);
        $this->assertSame('B.Com', $pack['application']['profile']['education']);
        $this->assertSame('Pune', $pack['application']['profile']['current_location']);
        $this->assertSame('Full-Time', $pack['application']['profile']['employment_type']);
        $this->assertTrue($pack['resume']['has_file']);
        $this->assertSame(['Tally (Advanced)', 'GST filing'], $pack['screening']['summary']['strengths']);
        $this->assertSame(['Cost accounting', 'Audit planning'], $pack['screening']['summary']['gaps']);
        // the verdict reaches the pack with its reason; InterviewBrief (slice S2) withholds the reason until the viewer's own scorecard is in
        $this->assertSame(['value' => 'advance', 'label' => 'Move to interview', 'reason' => 'Strong on ledgers'], $pack['verdict']);
        $this->assertSame([['interview_no' => 1, 'date' => null, 'time' => null, 'status' => 'Scheduled', 'is_mine' => true]], $pack['interviews']);
    }

    // ── the bands ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_band_at_every_edge_of_the_bar(): void
    {
        // the bar is 50 percent (pass mark 10 of 20); a score of s is 5 x s percent
        $cases = [
            'bar + 15 exactly' => [13.0, 'graded', true, 'strong'],
            'a hair under bar + 15' => [12.9, 'graded', true, 'meets'],
            'on the bar' => [10.0, 'graded', true, 'meets'],
            'a hair under the bar' => [9.9, 'graded', false, 'borderline'],
            'bar - 10 exactly' => [8.0, 'graded', false, 'borderline'],
            'a hair under bar - 10' => [7.9, 'graded', false, 'below'],
            'nothing right' => [0.0, 'graded', false, 'below'],
            'full marks' => [20.0, 'graded', true, 'strong'],
            'submitted, an answer waits for a person' => [8.0, 'submitted', null, 'pending'],
            'not decided although graded' => [8.0, 'graded', null, 'pending'],
            'invited, nothing yet' => [0.0, 'invited', null, 'pending'],
            'started' => [0.0, 'started', null, 'pending'],
        ];

        foreach ($cases as $name => [$score, $status, $qualified, $band]) {
            $application = $this->packApplication();
            $this->gradedSitting($application, $score, $status, $qualified);

            foreach ([CandidatePack::HR, CandidatePack::INTERVIEWER] as $audience) {
                $round = $this->pack($application, $audience)['assessment']['rounds'][0];
                $this->assertSame($band, $round['band'], $name . ' (' . $audience . ')');
            }
        }
    }

    public function test_a_sitting_that_carries_its_own_frozen_pass_percent_is_judged_on_that_bar(): void
    {
        Schema::table('talent_candidate_assessments', fn ($t) => $t->decimal('pass_percent', 5, 2)->nullable());

        $application = $this->packApplication();
        $sitting = $this->gradedSitting($application, 13, 'graded', true);   // 65 percent: strong against 50, but against 70 it is 5 under
        DB::table('talent_candidate_assessments')->where('id', $sitting)->update(['pass_percent' => 70]);

        $round = $this->pack($application)['assessment']['rounds'][0];

        $this->assertSame('borderline', $round['band']);
        $this->assertSame(70.0, $round['pass_percent']);
        $this->assertSame(-5.0, $round['margin']);
    }

    public function test_the_numbers_behind_the_band_are_hr_only_and_worked_out_from_the_marks(): void
    {
        $application = $this->packApplication();
        $this->gradedSitting($application, 13, 'graded', true);

        $hr = $this->pack($application)['assessment']['rounds'][0];
        $interviewer = $this->pack($application, CandidatePack::INTERVIEWER)['assessment']['rounds'][0];

        $this->assertSame(13.0, $hr['score']);
        $this->assertSame(20.0, $hr['max_score']);
        $this->assertSame(65.0, $hr['percent']);
        $this->assertSame(50.0, $hr['pass_percent']);
        $this->assertSame(15.0, $hr['margin']);
        $this->assertSame(10, $hr['qualification_marks']);
        $this->assertTrue($hr['qualified']);
        $this->assertSame(1.0, $hr['weight']);
        $this->assertSame(1, $hr['attempt_no']);
        $this->assertSame([], $hr['attempts']);
        $this->assertSame(['auto' => 0, 'ai' => 0, 'manual' => 0], $hr['marked_by']);
        $this->assertSame(0, $hr['awaiting']);
        $this->assertSame([], $hr['flags']);
        $this->assertSame(['round_no', 'name', 'kind', 'state', 'band', 'competencies', 'probes'], array_keys($interviewer));
        $this->assertSame('Template 101', $hr['name'], 'the template\'s title names the round');
        $this->assertSame('simple', $hr['kind'], 'no competency rows and no strategy: a simple paper');
    }

    public function test_a_paper_nobody_has_marked_is_pending_with_the_flag_and_never_a_fail(): void
    {
        $s = $this->competencySitting([null, null, null, 5]);
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['blueprint_id' => $this->assessmentTemplate(self::R_ACCOUNTANT)]);
        $this->sittingService()->finaliseAndShortlist($this->sitting($s['sitting']), self::HS_T, null);

        $hr = $this->pack($s['application'])['assessment']['rounds'][0];
        $interviewer = $this->pack($s['application'], CandidatePack::INTERVIEWER)['assessment']['rounds'][0];

        $this->assertSame('submitted', $hr['state']);
        $this->assertSame('pending', $hr['band']);
        $this->assertNull($hr['qualified'], 'not judged: neither passed nor failed');
        $this->assertSame(3, $hr['awaiting']);
        $this->assertContains('awaiting_marks', $hr['flags']);
        $this->assertSame('pending', $interviewer['band']);

        // the ledger could not be measured: a level of null and a gap of null, never 0, and nothing to probe
        $ledger = $interviewer['competencies'][0];
        $this->assertSame(self::C_LEDGER, $ledger['competency_id']);
        $this->assertNull($ledger['level']);
        $this->assertNull($ledger['gap']);
        $this->assertSame([], $interviewer['probes']);
    }

    public function test_the_competencies_carry_the_level_the_requirement_and_the_gap(): void
    {
        $s = $this->decidedSitting([4, 2, 2, 3]);   // ledger: level 3 against 4; reports: level 3 against 3

        $round = $this->pack($s['application'], CandidatePack::INTERVIEWER)['assessment']['rounds'][0];

        $this->assertSame('competency', $round['kind']);
        $this->assertSame([
            ['competency_id' => self::C_LEDGER, 'name' => 'General Ledger', 'required_level' => 4, 'level' => 3, 'gap' => 1, 'mandatory' => true],
            ['competency_id' => self::C_REPORTS, 'name' => 'Financial Reporting', 'required_level' => 3, 'level' => 3, 'gap' => 0, 'mandatory' => false],
        ], $round['competencies']);

        $hr = $this->pack($s['application'])['assessment']['rounds'][0]['competencies'];
        $this->assertSame([53.33, 60.0], array_column($hr, 'score_percent'));
        $this->assertSame([2, 1], array_column($hr, 'measured_items'));
    }

    // ── the probes ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function describeLevels(int $competency, array $levels): void
    {
        foreach ($levels as $level => $text) {
            DB::table('competency_proficiency_levels')->insert(['competency_id' => $competency, 'level' => $level, 'descriptor' => $text, 'indicators' => null]);
        }
    }

    public function test_probes_come_from_the_organisations_own_level_descriptions_from_the_required_level_downwards_three_at_most(): void
    {
        $this->describeLevels(self::C_LEDGER, [2 => 'Posts simple entries', 3 => 'Reconciles a ledger', 4 => 'Explains variances to a manager', 5 => 'Designs the chart of accounts']);
        $s = $this->decidedSitting([1, 1, 1, 5]);   // ledger: level 1 against 4 (a gap of 3); reports: level 5 against 3

        $round = $this->pack($s['application'], CandidatePack::INTERVIEWER)['assessment']['rounds'][0];

        $this->assertSame([['competency' => 'General Ledger', 'topics' => ['Explains variances to a manager', 'Reconciles a ledger', 'Posts simple entries']]], $round['probes'],
            'levels 4, 3 and 2 (the three the candidate has not shown, the required one first); level 5 is above the requirement; Financial Reporting meets its bar');
    }

    public function test_only_the_levels_between_the_candidate_and_the_requirement_are_probed(): void
    {
        $this->describeLevels(self::C_LEDGER, [3 => 'Reconciles a ledger', 4 => 'Explains variances to a manager']);
        $s = $this->decidedSitting([4, 2, 2, 3]);   // ledger: level 3 against 4: only level 4 is not shown yet

        $this->assertSame([['competency' => 'General Ledger', 'topics' => ['Explains variances to a manager']]],
            $this->pack($s['application'], CandidatePack::INTERVIEWER)['assessment']['rounds'][0]['probes'], 'what the organisation wrote for level 3 is already shown: it is not a probe, and nothing is invented to fill the list');
    }

    public function test_without_authored_levels_the_probes_are_the_items_the_candidate_lost_marks_on_most_marks_first(): void
    {
        $s = $this->decidedSitting([1, 1, 1, 5]);   // 'Double-entry rules' lost 4 of 5; 'Posting journal entries' lost 4 + 4 of 10

        $round = $this->pack($s['application'], CandidatePack::INTERVIEWER)['assessment']['rounds'][0];

        $this->assertSame([['competency' => 'General Ledger', 'topics' => ['Posting journal entries', 'Double-entry rules']]], $round['probes']);
    }

    public function test_a_level_description_of_another_organisation_is_not_a_probe_and_a_simple_round_has_none(): void
    {
        // the competency belongs to organisation 6: a description is only read through its own organisation's competency
        DB::table('competency')->where('id', self::C_LEDGER)->update(['sub_institute_id' => self::HS_T2]);
        $this->describeLevels(self::C_LEDGER, [4 => 'Another organisation\'s words']);
        $s = $this->decidedSitting([1, 1, 1, 5]);

        $this->assertSame([['competency' => 'General Ledger', 'topics' => ['Posting journal entries', 'Double-entry rules']]],
            $this->pack($s['application'], CandidatePack::INTERVIEWER)['assessment']['rounds'][0]['probes']);

        $simple = $this->packApplication();
        $this->gradedSitting($simple, 4, 'graded', false);
        $this->assertSame([], $this->pack($simple, CandidatePack::INTERVIEWER)['assessment']['rounds'][0]['probes']);
    }

    public function test_the_kind_of_a_round_follows_the_template_once_it_says_so(): void
    {
        $s = $this->decidedSitting([5, 4, 2, 5]);
        $this->assertSame('competency', $this->pack($s['application'])['assessment']['rounds'][0]['kind']);

        Schema::table('talent_assessment_blueprints', fn ($t) => $t->string('kind', 12)->nullable());
        DB::table('talent_assessment_blueprints')->update(['kind' => 'simple']);

        $this->assertSame('simple', $this->pack($s['application'])['assessment']['rounds'][0]['kind'], 'the declared kind wins over the guess');
    }

    // ── the rounds, several of them ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_several_sittings_fit_one_round_each_and_a_retake_replaces_the_earlier_attempt(): void
    {
        Schema::table('talent_candidate_assessments', function ($t) {
            $t->unsignedSmallInteger('round_no')->nullable();
            $t->unsignedSmallInteger('attempt_no')->default(1);
            $t->dateTime('superseded_at')->nullable();
        });

        $application = $this->packApplication();
        $first = $this->gradedSitting($application, 6, 'graded', false, 60);
        $retake = $this->gradedSitting($application, 15, 'graded', true, 61);
        $second = $this->gradedSitting($application, 12, 'graded', true, 62);
        DB::table('talent_candidate_assessments')->where('id', $first)->update(['round_no' => 1, 'attempt_no' => 1, 'superseded_at' => self::HS_NOW]);
        DB::table('talent_candidate_assessments')->where('id', $retake)->update(['round_no' => 1, 'attempt_no' => 2]);
        DB::table('talent_candidate_assessments')->where('id', $second)->update(['round_no' => 2, 'attempt_no' => 1]);

        $rounds = $this->pack($application)['assessment']['rounds'];

        $this->assertSame([1, 2], array_column($rounds, 'round_no'));
        $this->assertSame([$retake, $second], array_column($rounds, 'sitting_id'));
        $this->assertSame(2, $rounds[0]['attempt_no']);
        $this->assertSame([['sitting_id' => $first, 'attempt_no' => 1, 'state' => 'graded', 'percent' => 30.0, 'qualified' => false, 'submitted_at' => self::HS_NOW]], $rounds[0]['attempts']);
        $this->assertSame(['strong', 'meets'], array_column($rounds, 'band'), 'round 1 from the retake (75 percent), round 2 from its own sitting (60 percent)');

        $pack = $this->pack($application);
        $this->assertSame(2, $pack['assessment']['rounds_total']);
        $this->assertTrue($pack['assessment']['complete']);
    }

    public function test_the_total_counts_the_tests_of_the_plan_and_complete_means_every_one_was_sat_and_decided(): void
    {
        $application = $this->packApplication();
        $job = (int) DB::table('talent_job_applications')->where('id', $application)->value('job_id');
        DB::table('talent_job_postings')->where('id', $job)->update(['jobrole_id' => self::R_ACCOUNTANT]);
        $this->assessmentTemplate(self::R_ACCOUNTANT);

        $none = $this->pack($application)['assessment'];
        $this->assertSame(1, $none['rounds_total'], 'the role has a test and the candidate has not been sent it');
        $this->assertFalse($none['complete']);
        $this->assertSame([], $none['rounds']);

        $this->gradedSitting($application, 15, 'submitted', null);
        $this->assertFalse($this->pack($application)['assessment']['complete'], 'sat, not decided');

        DB::table('talent_candidate_assessments')->where('application_id', $application)->update(['status' => 'graded', 'qualified' => 1]);
        $this->assertTrue($this->pack($application)['assessment']['complete']);

        $bare = $this->packApplication(['job_id' => $this->hsPosting('Clerk')], 'Assessment');   // a posting with no job role: no plan
        $nothing = $this->pack($bare)['assessment'];
        // the HR pack carries the composite too (slice S7a, wave 4: CandidateCompositeTest has its own tests); with nothing sat it has no figure
        $this->assertNull($nothing['composite']['percent']);
        unset($nothing['composite']);
        $this->assertSame(['rounds_total' => 0, 'complete' => false, 'rounds' => []], $nothing);
    }

    // ── the verdict ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_verdict_reads_no_decision_yet_then_the_stored_one_and_hr_also_sees_who_when_and_why(): void
    {
        $application = $this->packApplication();

        $this->assertSame(['value' => null, 'label' => 'No decision yet', 'reason' => null], $this->pack($application, CandidatePack::INTERVIEWER)['verdict']);

        $decider = $this->packPerson('Zeba', 'Khan');
        DB::table('talent_job_applications')->where('id', $application)->update([
            'shortlist_verdict' => 'hold', 'shortlist_source' => 'person', 'shortlist_by' => $decider, 'shortlist_at' => '2026-12-24 11:00:00', 'shortlist_reason' => 'Waiting for the second test',
        ]);

        $this->assertSame(['value' => 'hold', 'label' => 'Hold', 'reason' => 'Waiting for the second test'], $this->pack($application, CandidatePack::INTERVIEWER)['verdict']);
        $hr = $this->pack($application)['verdict'];
        $this->assertSame('person', $hr['source']);
        $this->assertSame('Zeba Khan', $hr['by']);
        $this->assertSame('2026-12-24 11:00:00', $hr['at']);
        $this->assertFalse($hr['needs_decision']);
        $this->assertSame([], $hr['why']);

        // a word the list does not know is never shown as a decision
        DB::table('talent_job_applications')->where('id', $application)->update(['shortlist_verdict' => 'shortlisted']);
        $this->assertSame('No decision yet', $this->pack($application)['verdict']['label']);
    }

    public function test_a_decision_is_wanted_when_a_test_was_not_passed_or_a_pass_is_still_in_assessment_and_nobody_decided(): void
    {
        $failed = $this->packApplication();
        $this->gradedSitting($failed, 6, 'graded', false);
        $verdict = $this->pack($failed)['verdict'];
        $this->assertTrue($verdict['needs_decision']);
        $this->assertSame(['Template 101 is below the pass mark.'], $verdict['why']);

        $passedStillWaiting = $this->packApplication();
        $this->gradedSitting($passedStillWaiting, 15, 'graded', true);
        $verdict = $this->pack($passedStillWaiting)['verdict'];
        $this->assertTrue($verdict['needs_decision']);
        $this->assertSame(['Passed the test and is still in Assessment.'], $verdict['why']);

        $moved = $this->packApplication([], 'Interview Scheduled');
        $this->gradedSitting($moved, 15, 'graded', true);
        $this->assertFalse($this->pack($moved)['verdict']['needs_decision'], 'a pass that moved on needs nobody');

        $notSat = $this->packApplication();
        $this->assertFalse($this->pack($notSat)['verdict']['needs_decision']);

        $waitingForMarks = $this->packApplication();
        $this->gradedSitting($waitingForMarks, 8, 'submitted', null);
        $this->assertFalse($this->pack($waitingForMarks)['verdict']['needs_decision'], 'a paper being marked is not "below the mark"');

        DB::table('talent_job_applications')->where('id', $failed)->update(['shortlist_verdict' => 'decline', 'shortlist_source' => 'person']);
        $this->assertFalse($this->pack($failed)['verdict']['needs_decision'], 'once a person has decided');

        $interviewer = $this->pack($passedStillWaiting, CandidatePack::INTERVIEWER)['verdict'];
        $this->assertArrayNotHasKey('needs_decision', $interviewer);
        $this->assertArrayNotHasKey('why', $interviewer);
    }

    public function test_a_pass_with_a_test_still_to_come_wants_nobody_until_every_test_of_the_plan_is_sat_and_passed(): void
    {
        Schema::table('talent_candidate_assessments', function ($t) {
            $t->unsignedSmallInteger('round_no')->nullable();
            $t->unsignedSmallInteger('attempt_no')->default(1);
            $t->dateTime('superseded_at')->nullable();
        });
        // a plan of two tests for the role (the live key of one template per role is what the round plan will change)
        Schema::table('talent_assessment_blueprints', fn ($t) => $t->dropUnique('tab_tenant_jobrole_unique'));
        $this->assessmentTemplate(self::R_ACCOUNTANT);
        $this->assessmentTemplate(self::R_ACCOUNTANT, ['title' => 'Second test']);

        $application = $this->packApplication();
        DB::table('talent_job_postings')->where('id', DB::table('talent_job_applications')->where('id', $application)->value('job_id'))->update(['jobrole_id' => self::R_ACCOUNTANT]);
        $first = $this->gradedSitting($application, 15, 'graded', true, 70);
        DB::table('talent_candidate_assessments')->where('id', $first)->update(['round_no' => 1]);

        $waiting = $this->pack($application);
        $this->assertSame(2, $waiting['assessment']['rounds_total']);
        $this->assertFalse($waiting['assessment']['complete']);
        $this->assertFalse($waiting['verdict']['needs_decision'], 'passed the first of two: the second is still to come');

        $second = $this->gradedSitting($application, 14, 'graded', true, 71);
        DB::table('talent_candidate_assessments')->where('id', $second)->update(['round_no' => 2]);

        $done = $this->pack($application)['verdict'];
        $this->assertTrue($done['needs_decision']);
        $this->assertSame(['Passed every test and is still in Assessment.'], $done['why']);

        DB::table('talent_candidate_assessments')->where('id', $second)->update(['qualified' => 0]);
        $this->assertSame(['Template 101 is below the pass mark.'], $this->pack($application)['verdict']['why'], 'a test that was not passed is named; the pass is not mentioned');
    }

    public function test_on_a_host_without_the_shortlist_columns_the_verdict_is_null_for_both_audiences_and_the_rest_still_answers(): void
    {
        $s = $this->decidedSitting([5, 4, 2, 5]);
        (require base_path('database/migrations/2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications.php'))->down();
        $this->assertFalse(ShortlistVerdict::available());

        foreach ([CandidatePack::HR, CandidatePack::INTERVIEWER] as $audience) {
            $pack = $this->pack($s['application'], $audience);
            $this->assertNull($pack['verdict'], $audience);
            $this->assertCount(1, $pack['assessment']['rounds'], $audience);
        }
    }

    // ── the interviews ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $over */
    private function schedule(int $application, array $over = [], int $tenant = self::HS_T): int
    {
        $job = (int) DB::table('talent_job_applications')->where('id', $application)->value('job_id');

        return (int) DB::table('talent_interview_schedules')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'applicant_id' => $application, 'job_id' => $job, 'round_no' => '1', 'status' => 'Scheduled',
            'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
    }

    public function test_is_mine_reads_every_way_the_panel_is_stored_and_twelve_is_never_a_hundred_and_twelve(): void
    {
        $application = $this->packApplication();
        $this->schedule($application, ['round_no' => '1', 'interview_date' => '2026-12-20 00:00:00', 'time' => '10:30:00', 'status' => 'Completed', 'interviewer_id' => '[12,15]']);
        $this->schedule($application, ['round_no' => '2', 'interview_date' => '2026-12-22 00:00:00', 'time' => '14:00:00', 'interviewer_id' => '["12","15"]']);
        $this->schedule($application, ['round_no' => '3', 'interview_date' => '2026-12-24 00:00:00', 'time' => '09:15:00', 'interviewer_id' => '12,15']);
        $this->schedule($application, ['round_no' => '4', 'interview_date' => '2026-12-26 00:00:00', 'time' => '11:00:00', 'interviewer_id' => '112']);
        $this->schedule($application, ['round_no' => '5', 'interview_date' => '2026-12-28 00:00:00', 'time' => '11:00:00', 'interviewer_id' => '[112,"x",null,7.5]']);
        $this->schedule($application, ['round_no' => '6', 'interview_date' => '2026-12-30 00:00:00', 'time' => '11:00:00', 'interviewer_id' => null]);

        $of = fn (?int $viewer) => array_column($this->pack($application, CandidatePack::INTERVIEWER, $viewer)['interviews'], 'is_mine', 'interview_no');

        $this->assertSame([1 => true, 2 => true, 3 => true, 4 => false, 5 => false, 6 => false], $of(12));
        $this->assertSame([1 => false, 2 => false, 3 => false, 4 => true, 5 => true, 6 => false], $of(112));
        $this->assertSame([1 => true, 2 => true, 3 => true, 4 => false, 5 => false, 6 => false], $of(15));
        $this->assertSame([1 => false, 2 => false, 3 => false, 4 => false, 5 => false, 6 => false], $of(null), 'no reader: no interview is theirs');
        $this->assertSame([1 => false, 2 => false, 3 => false, 4 => false, 5 => false, 6 => false], $of(7), 'a number that is on no panel');

        $first = $this->pack($application, CandidatePack::INTERVIEWER, 12)['interviews'][0];
        $this->assertSame(['interview_no' => 1, 'date' => '2026-12-20', 'time' => '10:30', 'status' => 'Completed', 'is_mine' => true], $first);
    }

    public function test_interviews_are_oldest_first_and_a_deleted_one_or_another_organisations_is_left_out(): void
    {
        $application = $this->packApplication();
        $this->schedule($application, ['round_no' => '2', 'interview_date' => '2026-12-22 00:00:00']);
        $this->schedule($application, ['round_no' => '1', 'interview_date' => '2026-12-20 00:00:00']);
        $this->schedule($application, ['round_no' => '3', 'interview_date' => '2026-12-24 00:00:00', 'deleted_at' => self::HS_NOW]);
        $this->schedule($application, ['round_no' => '9', 'interview_date' => '2026-12-26 00:00:00'], self::HS_T2);

        $this->assertSame([1, 2], array_column($this->pack($application, CandidatePack::INTERVIEWER)['interviews'], 'interview_no'));
    }

    public function test_hr_sees_who_is_on_the_panel_and_how_many_scorecards_each_interview_has_as_feedback_attaches_today(): void
    {
        $esha = $this->packPerson('Esha', 'Rao');
        $application = $this->packApplication();
        $job = (int) DB::table('talent_job_applications')->where('id', $application)->value('job_id');
        $early = $this->schedule($application, ['round_no' => '1', 'interview_date' => '2026-12-20 00:00:00', 'panel_id' => 3, 'interviewer_id' => '[' . $esha . ']']);
        $late = $this->schedule($application, ['round_no' => '2', 'interview_date' => '2026-12-22 00:00:00', 'panel_id' => 3, 'interviewer_id' => '[' . $esha . ',999]']);
        $other = $this->schedule($application, ['round_no' => '3', 'interview_date' => '2026-12-24 00:00:00', 'panel_id' => 4]);
        foreach ([3, 3, 4] as $panel) {
            DB::table('talent_evaluation_form')->insert(['job_id' => $job, 'candidate_id' => $application, 'panel_id' => $panel, 'sub_institute_id' => self::HS_T, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        }
        DB::table('talent_evaluation_form')->insert(['job_id' => $job, 'candidate_id' => $application, 'panel_id' => 4, 'sub_institute_id' => self::HS_T, 'deleted_at' => self::HS_NOW, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);

        $pack = $this->pack($application);

        $this->assertSame([0, 2, 1], array_column($pack['interviews'], 'feedback_count'), 'two scorecards on panel 3 are the LATEST interview of that panel\'s (storeFeedback settles the latest); one on panel 4; the deleted one does not count');
        $this->assertSame([['id' => $esha, 'name' => 'Esha Rao']], $pack['interviews'][0]['interviewers']);
        $this->assertSame([['id' => $esha, 'name' => 'Esha Rao'], ['id' => 999, 'name' => null]], $pack['interviews'][1]['interviewers'], 'a person who is not in the organisation has no name');
        $this->assertSame(['available' => true, 'count' => 3, 'old' => 0], $pack['scorecards']);
        $this->assertSame([$early, $late, $other], DB::table('talent_interview_schedules')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    // ── HR only ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_hr_pack_carries_the_application_the_ai_the_review_the_offer_and_the_consent(): void
    {
        $w = $this->worldWithMarkers();

        $pack = $this->pack($w['application']);

        $this->assertSame(self::M_EMAIL, $pack['application']['email']);
        $this->assertSame(self::M_MOBILE, $pack['application']['mobile']);
        $this->assertSame(7654321.5, $pack['application']['expected_salary']);
        $this->assertSame(['id' => $w['recruiter'], 'name' => 'Zxqrecruiter Markerson'], $pack['application']['recruiter']);
        $this->assertSame(4455, $pack['application']['candidate_id']);
        $this->assertSame('Assessment', $pack['application']['status']);
        $this->assertSame('assessment', $pack['application']['stage_key']);
        $this->assertSame(['status' => 'not_recorded'], $pack['application']['consent'], 'no consent table on this host: the honest word');
        $this->assertSame(self::M_RESUME, basename((string) $pack['resume']['url']));
        $this->assertSame(['competency_match' => 83, 'cultural_fit' => 'High', 'predicted_success' => 'Likely', 'overall_fit_score' => 91, 'ranking_score' => 77, 'recommendation' => self::M_RECOMMEND], $pack['screening']['ai']);
        $this->assertSame(71.5, $pack['screening']['review']['ai_score']);
        $this->assertSame('Zxqrecruiter Markerson', $pack['screening']['review']['reviewed_by']);
        $this->assertSame(['id' => self::M_OFFER_ID, 'status' => 'sent'], $pack['offer']);
        $this->assertSame(['available' => true, 'count' => 1, 'old' => 0], $pack['scorecards']);
        $this->assertSame('Zzdecider Person', $pack['verdict']['by']);
        $this->assertSame(['percent', 'complete', 'parts', 'missing', 'formula'], array_keys($pack['assessment']['composite']), 'the composite arrived with slice S7a (wave 4): it is HR\'s alone');
        $this->assertArrayNotHasKey('reference', $pack['application'], 'there is no such column to read: the key is not invented');
        $this->assertSame('hr', $pack['audience']);
        $this->assertSame(1, $pack['pack_version']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/', $pack['generated_at']);
    }

    public function test_the_hr_round_names_who_marked_the_answers_and_how_long_it_took(): void
    {
        $s = $this->decidedSitting([5, 4, 2, 5]);
        DB::table('competency_assessment_response')->where('id', $s['responses'][0])->update(['scored_by' => 'auto']);
        DB::table('competency_assessment_response')->where('id', $s['responses'][1])->update(['scored_by' => 'ai']);
        DB::table('competency_assessment_attempt')->where('id', $s['attempt'])->update(['started_at' => '2026-12-23 09:00:00', 'submitted_at' => '2026-12-23 09:50:00']);
        DB::table('talent_assessment_blueprints')->update(['time_limit_minutes' => 30]);

        $round = $this->pack($s['application'])['assessment']['rounds'][0];

        $this->assertSame(['auto' => 1, 'ai' => 1, 'manual' => 2], $round['marked_by']);
        $this->assertSame(3000, $round['time_taken_s']);
        $this->assertSame(1200, $round['overtime_s'], '50 minutes against a limit of 30');
        $this->assertSame(0, $round['awaiting']);
    }

    /** Wave 4 (28 Dec 2026): HR's screen says "Time taken 14 min of 20", so the round carries the limit that was ENFORCED (frozen on the sitting); the interviewer's round carries no such key. */
    public function test_the_hr_round_carries_the_limit_that_was_enforced_and_the_interviewers_does_not(): void
    {
        $s = $this->decidedSitting([5, 4, 2, 5]);

        // this world is the older shape (no test numbers on the sittings): the limit is the one of the paper, which is what the candidate was always told; none = untimed = null
        DB::table('competency_assessment_test')->update(['time_limit_minutes' => null]);
        $this->assertNull($this->pack($s['application'])['assessment']['rounds'][0]['time_limit_minutes'], 'no limit: untimed');

        $testId = (int) DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->value('test_id');
        DB::table('competency_assessment_test')->where('id', $testId)->update(['time_limit_minutes' => 25]);
        $round = $this->pack($s['application'])['assessment']['rounds'][0];

        $this->assertArrayHasKey('time_limit_minutes', $round);
        $this->assertSame(25, $round['time_limit_minutes']);

        $theirs = $this->pack($s['application'], CandidatePack::INTERVIEWER)['assessment']['rounds'][0];
        $this->assertArrayNotHasKey('time_limit_minutes', $theirs, 'the interviewer is never told how long the test was');
    }

    // ── a host that lacks tables or columns ──────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_missing_the_optional_tables_answers_with_what_it_has(): void
    {
        $w = $this->worldWithMarkers();

        foreach (['talent_candidate_competency_scores', 'talent_screening_results', 'talent_resume_screenings', 'talent_evaluation_form', 'talent_offers', 'talent_interview_schedules', 'competency_proficiency_levels'] as $table) {
            Schema::drop($table);
        }

        foreach ([CandidatePack::HR, CandidatePack::INTERVIEWER] as $audience) {
            $pack = $this->pack($w['application'], $audience, 12);

            $this->assertSame('Meera K Shah', $pack['application']['name'], $audience);
            $this->assertSame([], $pack['screening']['summary']['strengths'], $audience);
            $this->assertSame([], $pack['interviews'], $audience);
            $this->assertCount(1, $pack['assessment']['rounds'], $audience);
            $this->assertSame([], $pack['assessment']['rounds'][0]['competencies'], $audience . ': no per-competency result kept on this host');
            $this->assertSame([], $pack['assessment']['rounds'][0]['probes'], $audience);
            $this->assertSame('competency', $pack['assessment']['rounds'][0]['kind'], $audience . ': the sitting itself says its paper was written from the competencies of the role');
        }

        $hr = $this->pack($w['application']);
        $this->assertNull($hr['screening']['ai']);
        $this->assertNull($hr['screening']['review']);
        $this->assertNull($hr['offer']);
        $this->assertSame(['available' => false, 'count' => 0, 'old' => 0], $hr['scorecards']);
    }

    public function test_a_host_missing_the_sittings_table_or_the_profile_columns_still_answers(): void
    {
        $application = $this->packApplication();
        Schema::drop('talent_candidate_assessments');

        $pack = $this->pack($application, CandidatePack::INTERVIEWER);
        $this->assertSame(['rounds_total' => 0, 'complete' => false, 'rounds' => []], $pack['assessment']);

        // a database that never had the profile columns: the profile is empty, not an error
        Schema::table('talent_job_applications', fn ($t) => $t->dropColumn(['education', 'skills', 'certifications', 'current_location', 'employment_type', 'resume_path']));
        $bare = $this->pack($application, CandidatePack::INTERVIEWER)['application']['profile'];
        $this->assertSame(['experience' => '4 years', 'education' => null, 'skills' => [], 'certifications' => [], 'current_location' => null, 'employment_type' => null], $bare);
        $this->assertFalse($this->pack($application, CandidatePack::INTERVIEWER)['resume']['has_file']);
    }

    // ── tenant isolation ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_rows_of_another_organisation_that_point_at_the_application_are_never_read(): void
    {
        $s = $this->decidedSitting([5, 4, 2, 5]);
        $application = $s['application'];

        // damaged data: rows of organisation 7 that name this application and this sitting
        DB::table('talent_candidate_assessments')->insert(['sub_institute_id' => self::HS_T2, 'application_id' => $application, 'candidate_id' => 99, 'status' => 'graded', 'score' => 20, 'max_score' => 20,
            'percent' => 100, 'qualified' => 1, 'token_hash' => hash('sha256', 'foreign'), 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        DB::table('talent_candidate_competency_scores')->insert(['sub_institute_id' => self::HS_T2, 'candidate_assessment_id' => $s['sitting'], 'application_id' => $application, 'competency_id' => 9001,
            'competency_name' => 'Foreign competency', 'required_level' => 5, 'level' => 1, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        $this->schedule($application, ['round_no' => '8', 'interview_date' => '2026-12-26 00:00:00'], self::HS_T2);
        DB::table('talent_screening_results')->insert(['candidate_id' => $application, 'sub_institute_id' => self::HS_T2, 'strengths' => json_encode(['Foreign strength']), 'skill_gaps' => json_encode([]),
            'recommendation' => 'foreign', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        DB::table('talent_offers')->insert(['sub_institute_id' => self::HS_T2, 'application_id' => $application, 'status' => 'sent', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);

        $json = json_encode([$this->pack($application), $this->pack($application, CandidatePack::INTERVIEWER)]);

        $this->assertStringNotContainsString('Foreign', (string) $json);
        $this->assertStringNotContainsString('"interview_no":8', (string) $json);
        $this->assertCount(1, $this->pack($application)['assessment']['rounds']);
        $this->assertCount(2, $this->pack($application)['assessment']['rounds'][0]['competencies']);
        $this->assertNull($this->pack($application)['offer']);
        $this->assertSame([], $this->pack($application, CandidatePack::INTERVIEWER)['screening']['summary']['strengths']);
    }

    public function test_a_removed_sitting_or_screening_is_not_read(): void
    {
        $s = $this->decidedSitting([5, 4, 2, 5]);
        DB::table('talent_screening_results')->insert(['candidate_id' => $s['application'], 'sub_institute_id' => self::HS_T, 'strengths' => json_encode(['Gone']), 'skill_gaps' => json_encode([]),
            'recommendation' => 'x', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW, 'deleted_at' => self::HS_NOW]);
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['deleted_at' => self::HS_NOW]);

        $pack = $this->pack($s['application'], CandidatePack::INTERVIEWER);

        $this->assertSame([], $pack['assessment']['rounds']);
        $this->assertSame([], $pack['screening']['summary']['strengths']);
    }

    // ── the round of the screen is the round of the pack ─────────────────────────────────────────────────────────────────────────

    public function test_the_current_round_is_the_same_round_the_report_shows_and_keeps_its_internal_keys_to_itself(): void
    {
        $s = $this->decidedSitting([5, 4, 2, 5]);

        $current = app(CandidatePack::class)->currentRound($s['application'], self::HS_T);
        $inReport = $this->pack($s['application'])['assessment']['rounds'][0];

        $this->assertSame($s['attempt'], $current['_attempt_id']);
        $this->assertSame($s['test'], $current['_test_id']);
        $this->assertSame(57, $current['_engine_user']);
        foreach (array_keys($inReport) as $key) {
            $this->assertFalse(str_starts_with($key, '_'), $key . ' is internal and never leaves the pack');
            $this->assertEquals($current[$key], $inReport[$key], $key . ' is the same in the report and in the round the Screening tab reads');
        }
        $this->assertNull(app(CandidatePack::class)->currentRound(987654, self::HS_T));
        $this->assertNull(app(CandidatePack::class)->currentRound($s['application'], self::HS_T2));
    }

    // ── the history, through the audit's own read layer ──────────────────────────────────────────────────────────────────────────

    private function eventStore(): void
    {
        $this->createEventStoreTable();
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    public function test_the_history_is_the_last_twenty_lines_of_the_ledger_for_a_reader_the_audit_layer_lets_read_it_and_nothing_for_anyone_else(): void
    {
        $this->eventStore();
        $admin = $this->hsPerson('Ada', 20);
        $hr = $this->hsPerson('Hari', 19);
        $recruiter = $this->hsPerson('Rita', 22);
        $application = $this->packApplication();
        $other = $this->packApplication();

        for ($i = 1; $i <= 22; $i++) {
            Audit::event('recruitment.application_stage_changed')->tenant(self::HS_T)->actor($admin)->subject('job_application', $application, 'Meera K Shah')
                ->at('2026-12-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT) . ' 10:00:00.000')->idempotency('t-' . $i)->write();
        }
        Audit::event('recruitment.application_stage_changed')->tenant(self::HS_T)->actor($admin)->subject('job_application', $other, 'Someone else')->at('2026-12-23 10:00:00.000')->write();
        Audit::event('recruitment.application_stage_changed')->tenant(self::HS_T2)->actor($admin)->subject('job_application', $application, 'Another organisation')->at('2026-12-24 10:00:00.000')->write();

        $history = $this->pack($application, CandidatePack::HR, $admin)['history'];

        $this->assertCount(20, $history, 'at most twenty');
        $this->assertSame('2026-12-22T10:00:00.000Z', $history[0]['at'], 'newest first');
        $this->assertSame('2026-12-03T10:00:00.000Z', $history[19]['at']);
        $this->assertSame('Application moved to another stage', $history[0]['action']);
        $this->assertSame('success', $history[0]['outcome']);
        $this->assertStringContainsString('Meera K Shah', (string) $history[0]['summary']);
        $this->assertStringNotContainsString('Someone else', (string) json_encode($history), 'the lines of another candidate are not here');
        $this->assertStringNotContainsString('Another organisation', (string) json_encode($history), 'nor the lines of another organisation');

        // the layer lets only the administrator and the auditor read the history of a record that is not a person: HR and a recruiter get an empty list, not a wider one
        $this->assertSame([], $this->pack($application, CandidatePack::HR, $hr)['history']);
        $this->assertSame([], $this->pack($application, CandidatePack::HR, $recruiter)['history']);
        $this->assertSame([], $this->pack($application, CandidatePack::HR, null)['history']);
        $this->assertArrayNotHasKey('history', $this->pack($application, CandidatePack::INTERVIEWER, $admin), 'and the pack of an interviewer has none, whoever reads it');
    }

    public function test_a_host_without_the_event_store_answers_an_empty_history(): void
    {
        $admin = $this->hsPerson('Ada', 20);
        $application = $this->packApplication();

        $this->assertSame([], $this->pack($application, CandidatePack::HR, $admin)['history']);
    }

    public function test_the_competency_rollup_class_is_what_keeps_the_rows_the_pack_reads(): void
    {
        $s = $this->decidedSitting([5, 4, 2, 5]);

        $this->assertTrue(CandidateCompetencyRollup::available());
        $this->assertSame(2, DB::table(CandidateCompetencyRollup::TABLE)->where('candidate_assessment_id', $s['sitting'])->count());
        $this->assertSame([self::C_LEDGER, self::C_REPORTS], array_column($this->pack($s['application'])['assessment']['rounds'][0]['competencies'], 'competency_id'), 'the mandatory competency first, as the screen has always shown them');
    }
}
