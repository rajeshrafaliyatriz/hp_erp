<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\CandidateAssessmentService;
use App\Services\Talent\RoundSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsTalentRoundsWorld;
use Tests\TestCase;

/**
 * A HOST THAT HAS NOT RUN `2027_02_04_100000` BEHAVES EXACTLY AS BEFORE (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3).
 *
 * The application is deployed before or after the migration, on every host separately, so every reader and writer of a test or a sitting asks RoundSchema first. This class builds the world
 * WITHOUT the migration (one template per role with the old unique key, one sitting per application, no test numbers) and goes through the routes that changed: the invitation, the template list and
 * save, the results list, the candidate's page, the decision, and the routes that only exist with rounds (they answer 409, never a database error).
 */
class TalentRoundUnmigratedHostTest extends TestCase
{
    use BuildsTalentRoundsWorld;

    private int $recruiter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRoundsWorld(false);
        $this->recruiter = $this->hsPerson('Rita', 22);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    public function test_the_host_is_really_without_the_columns_and_the_invitation_is_the_old_one(): void
    {
        $this->assertFalse(RoundSchema::available());
        $this->assertFalse(Schema::hasColumn('talent_candidate_assessments', 'round_no'));

        $template = $this->assessmentTemplate(self::R_ACCOUNTANT);
        [$a, $b] = [$this->roundApplication(), $this->roundApplication()];

        [$status, $first] = $this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $a . '/assessment/invite');

        $this->assertSame(200, $status, json_encode($first));
        $this->assertNull($first['data']['round_no'], 'no test numbers on this host');
        $this->assertNull($first['data']['attempt_no']);
        $this->assertSame('Assessment created and emailed to the candidate.', $first['message']);
        $this->assertSame($template, $first['data']['blueprint_id']);

        $this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $b . '/assessment/invite');
        $this->assertSame(2, $this->generator->written, 'a fresh paper for every invitation, as before');
        $this->assertNotSame(DB::table('talent_candidate_assessments')->where('application_id', $a)->value('test_id'), DB::table('talent_candidate_assessments')->where('application_id', $b)->value('test_id'));

        // a second invitation of the same application starts the one sitting over (the old rule: the unmigrated world of TalentAssessmentResultTest keeps pinning it)
        $before = (int) DB::table('talent_candidate_assessments')->where('application_id', $a)->value('id');
        [$status] = $this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $a . '/assessment/invite');
        $this->assertSame(200, $status);
        $this->assertSame(1, DB::table('talent_candidate_assessments')->where('application_id', $a)->count());
        $this->assertSame($before, (int) DB::table('talent_candidate_assessments')->where('application_id', $a)->value('id'));
        $this->assertSame(3, $this->generator->written);
    }

    public function test_the_template_list_and_save_are_the_old_ones_and_the_picker_has_no_new_keys(): void
    {
        [$status, $saved] = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints', [
            'jobrole_id' => self::R_ACCOUNTANT, 'title' => 'Exam', 'test_types' => ['aptitude'], 'question_count' => 6, 'total_marks' => 30, 'qualification_marks' => 18,
        ]);
        $this->assertSame(200, $status, json_encode($saved));

        // the old rule: one template per role, and the answer says so
        [$status, $duplicate] = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints', [
            'jobrole_id' => self::R_ACCOUNTANT, 'title' => 'Another', 'test_types' => ['aptitude'], 'question_count' => 6, 'total_marks' => 30, 'qualification_marks' => 18,
        ]);
        $this->assertSame(422, $status);
        $this->assertSame('duplicate_jobrole', $duplicate['reason']);

        // the pass mark is marks and is required, as before
        [$status] = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints', ['jobrole_id' => self::R_CLERK, 'title' => 'X', 'test_types' => ['aptitude'], 'question_count' => 6, 'total_marks' => 30, 'pass_percent' => 60]);
        $this->assertSame(422, $status);

        [, $list] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/blueprints');
        $this->assertArrayNotHasKey('round_no', $list['data'][0]);
        $this->assertFalse($list['rounds_ready'], 'the list says plainly that this host has no rounds yet');
        $this->assertTrue($list['data'][0]['is_active']);

        [, $roles] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/jobroles');
        $this->assertArrayNotHasKey('tests', $roles['data'][0]);

        // a delete is a delete even when candidates were sent the test (nothing here can pause)
        $id = (int) $saved['data']['id'];
        DB::table('talent_candidate_assessments')->insert(['sub_institute_id' => self::HS_T, 'application_id' => 1, 'blueprint_id' => $id, 'status' => 'invited', 'token_hash' => hash('sha256', 'z')]);
        [$status, $removed] = $this->asStaff($this->recruiter, 'DELETE', '/api/talent/assessment/blueprints/' . $id);
        $this->assertSame(200, $status);
        $this->assertSame('Blueprint removed.', $removed['message']);
        $this->assertNotNull(DB::table('talent_assessment_blueprints')->where('id', $id)->value('deleted_at'));
    }

    public function test_the_routes_that_need_rounds_answer_409_never_a_database_error(): void
    {
        $template = $this->assessmentTemplate(self::R_ACCOUNTANT);

        foreach ([
            ['POST', '/api/talent/assessment/blueprints/' . $template . '/paper', ['questions' => [['question_text' => 'Q', 'options' => ['A', 'B'], 'correct_option' => 'A']]]],
            ['POST', '/api/talent/assessment/blueprints/' . $template . '/paper/publish', []],
            ['POST', '/api/talent/assessment/blueprints/' . $template . '/copy-plan', ['to_jobrole_id' => self::R_CLERK]],
            ['POST', '/api/talent/assessment/blueprints/reorder', ['jobrole_id' => self::R_ACCOUNTANT, 'order' => [$template]]],
            ['POST', '/api/talent/assessment/sittings/1/re-evaluate', []],
        ] as [$method, $uri, $body]) {
            [$status, $answer] = $this->asStaff($this->recruiter, $method, $uri, $body);
            $this->assertSame(409, $status, $uri . ' ' . json_encode($answer));
            $this->assertSame('This needs a database update that has not been applied yet.', $answer['message']);
        }

        // the paper of a test reads as "none", and a pause works (it only needs the column every host has)
        [$status, $paper] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/blueprints/' . $template . '/paper');
        $this->assertSame(200, $status);
        $this->assertNull($paper['data']['paper']);
        $this->assertFalse($paper['data']['rounds_ready']);
    }

    public function test_the_results_list_the_candidates_page_and_the_decision_keep_the_old_shape_and_the_old_rule(): void
    {
        $s = $this->competencySitting([5, 4, 2, 5]);
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['blueprint_id' => $this->assessmentTemplate(self::R_ACCOUNTANT)]);

        $decision = $this->sittingService()->finaliseAndShortlist(DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->first(), self::HS_T, null);

        $this->assertTrue($decision['qualified']);
        $this->assertTrue($decision['moved'], 'the old rule moves the application inside the decision');
        $this->assertArrayNotHasKey('auto', $decision);
        $this->assertSame('Interview Scheduled', DB::table('talent_job_applications')->where('id', $s['application'])->value('status'));
        $this->assertSame('Qualified. The application has moved to Interview Scheduled.', $decision['message']);

        [, $list] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/candidates');
        $this->assertArrayNotHasKey('round_no', $list['data'][0]);
        $this->assertArrayNotHasKey('actions', $list['data'][0]);
        $this->assertArrayNotHasKey('needs_decision', $list['summary']);
        $this->assertArrayNotHasKey('rounds_ready', $list);

        [, $applications] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/applications');
        $this->assertArrayNotHasKey('tests', $applications['data'][0]);

        $this->assertSame(CandidateAssessmentService::engineKey((object) ['id' => 9, 'round_no' => null, 'candidate_id' => 57, 'application_id' => 3]), 57, 'the old engine key: the candidate');
        $this->assertSame(CandidateAssessmentService::engineKey((object) ['id' => 9, 'round_no' => null, 'candidate_id' => null, 'application_id' => 3]), 3, 'or the application when there is no candidate, as it always was');
    }
}
