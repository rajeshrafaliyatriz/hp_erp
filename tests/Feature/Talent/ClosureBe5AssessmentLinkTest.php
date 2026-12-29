<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\CandidateAssessmentResponseController;
use App\Services\Competency\AssessmentScoringService;
use App\Services\Talent\CandidateAssessmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Closure run of 24 Dec 2026, track BE-5, item 3 (the cold review's CR1-12): THE PUBLIC ASSESSMENT LINK AFTER A DELETE.
 *
 * Deleting a requisition deletes its applications, but a candidate who held an assessment link could still open the paper and submit answers: the public controller never looked at the
 * application's or the requisition's `deleted_at` (the staff list does). The answers were stored against an application nobody could see. Now `show`, `saveAnswer` and `submit` all answer
 * HTTP 410 "This assessment is no longer open." when the application behind the link is deleted (or gone), or its requisition is deleted; what the candidate saved earlier is not touched.
 *
 * A small world of its own (there was none for this controller): the sitting, one test with two questions, the application and the requisition. The service that marks a submitted paper is
 * replaced by one that marks nothing (the marker is another feature's, and calls an AI service); everything the controller itself writes is real, on in-memory sqlite.
 */
class ClosureBe5AssessmentLinkTest extends TestCase
{
    private const ORG = 6;

    private const CLOSED = 'This assessment is no longer open.';

    private string $token;

    private int $application;

    private int $job;

    private int $sitting;

    private int $mcq;

    private int $essay;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Schema::create('talent_job_postings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->id();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('first_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('institute_detail', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('organization_name')->nullable();
        });
        Schema::create('talent_candidate_assessments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('application_id');
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->unsignedBigInteger('blueprint_id')->nullable();
            $t->unsignedBigInteger('test_id')->nullable();
            $t->unsignedBigInteger('attempt_id')->nullable();
            $t->char('token_hash', 64)->nullable();
            $t->dateTime('token_expires_at')->nullable();
            $t->dateTime('token_used_at')->nullable();
            $t->string('status', 20)->default('invited');
            $t->dateTime('invited_at')->nullable();
            $t->dateTime('submitted_at')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency_assessment_test', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title')->nullable();
            $t->text('instructions')->nullable();
            $t->integer('time_limit_minutes')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency_assessment_question', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('test_id');
            $t->string('format', 20)->nullable();
            $t->text('question_text')->nullable();
            $t->text('options')->nullable();
            $t->string('correct_option')->nullable();
            $t->text('model_answer')->nullable();
            $t->decimal('max_score', 8, 2)->default(1);
            $t->integer('sort_order')->default(0);
        });
        Schema::create('competency_assessment_attempt', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('test_id');
            $t->unsignedBigInteger('user_id');
            $t->string('subject_type', 20)->nullable();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('submitted_at')->nullable();
            $t->string('status', 20)->nullable();
            $t->timestamps();
        });
        Schema::create('competency_assessment_response', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('test_id');
            $t->unsignedBigInteger('question_id');
            $t->unsignedBigInteger('user_id');
            $t->string('subject_type', 20)->nullable();
            $t->text('answer_text')->nullable();
            $t->string('selected_option')->nullable();
            $t->decimal('score', 8, 2)->nullable();
            $t->string('scored_by', 20)->nullable();
            $t->dateTime('answered_at')->nullable();
            $t->timestamps();
        });

        DB::table('institute_detail')->insert(['sub_institute_id' => self::ORG, 'organization_name' => 'Acme Learning']);
        $this->job = (int) DB::table('talent_job_postings')->insertGetId(['sub_institute_id' => self::ORG, 'title' => 'Accountant']);
        $this->application = (int) DB::table('talent_job_applications')->insertGetId(['job_id' => $this->job, 'first_name' => 'Asha', 'sub_institute_id' => self::ORG]);
        $test = (int) DB::table('competency_assessment_test')->insertGetId(['sub_institute_id' => self::ORG, 'title' => 'Accounting basics', 'instructions' => 'Answer both.', 'time_limit_minutes' => 30]);
        $this->mcq = (int) DB::table('competency_assessment_question')->insertGetId([
            'sub_institute_id' => self::ORG, 'test_id' => $test, 'format' => 'mcq', 'question_text' => 'Which is an asset?', 'options' => json_encode(['Cash', 'Debt']), 'correct_option' => 'Cash', 'max_score' => 1, 'sort_order' => 1,
        ]);
        $this->essay = (int) DB::table('competency_assessment_question')->insertGetId([
            'sub_institute_id' => self::ORG, 'test_id' => $test, 'format' => 'text', 'question_text' => 'Explain accruals.', 'max_score' => 5, 'sort_order' => 2,
        ]);
        $this->token = str_repeat('b', 64);
        $this->sitting = (int) DB::table('talent_candidate_assessments')->insertGetId([
            'sub_institute_id' => self::ORG, 'application_id' => $this->application, 'candidate_id' => 900, 'test_id' => $test, 'token_hash' => hash('sha256', $this->token),
            'token_expires_at' => now()->addDays(7), 'status' => 'invited', 'invited_at' => now(),
        ]);
    }

    /** The controller with the marker replaced by one that marks nothing. */
    private function controller(): CandidateAssessmentResponseController
    {
        $assessments = new class extends CandidateAssessmentService {
            public function __construct()
            {
            }

            public function finaliseAndShortlist(object $assessment, int $tenantId, ?int $actorId): array
            {
                return ['ok' => true, 'score' => 0.0, 'max' => 0.0, 'percent' => null, 'qualified' => false, 'awaiting' => 0, 'moved' => false, 'message' => 'not marked here'];
            }
        };
        $scoring = \Mockery::mock(AssessmentScoringService::class);
        $scoring->shouldReceive('scoreMultipleChoice')->andReturn(null);

        return new CandidateAssessmentResponseController($assessments, $scoring);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function press(string $method, ?string $token = null, array $body = []): array
    {
        $token ??= $this->token;
        $verb = $method === 'show' ? 'GET' : 'POST';
        $response = $this->controller()->{$method}(Request::create('/api/candidate-assessment/' . $token, $verb, $body), $token);

        return [$response->getStatusCode(), (array) json_decode((string) $response->getContent(), true)];
    }

    private function answerQuestion(int $question, string $answer): array
    {
        return $this->press('saveAnswer', null, ['question_id' => $question] + ($question === $this->mcq ? ['selected_option' => $answer] : ['answer' => $answer]));
    }

    /** @return list<array<string, mixed>> every answer row, whole */
    private function theAnswers(): array
    {
        return DB::table('competency_assessment_response')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    private function sittingRow(): array
    {
        return (array) DB::table('talent_candidate_assessments')->where('id', $this->sitting)->first();
    }

    /** Every refusal is HTTP 410 in the same words, and says nothing of the paper. */
    private function assertClosed(array $answer, string $which): void
    {
        [$code, $body] = $answer;

        $this->assertSame(410, $code, $which);
        $this->assertSame(0, $body['status'], $which);
        $this->assertSame(self::CLOSED, $body['message'], $which);
        $this->assertArrayNotHasKey('data', $body, $which . ': nothing of the paper');
        $this->assertStringNotContainsString('Accounting basics', (string) json_encode($body), $which);
    }

    // ── while the application is live ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_paper_is_opened_answered_resumed_and_submitted_while_the_application_is_live(): void
    {
        [$code, $page] = $this->press('show');
        $this->assertSame(200, $code);
        $this->assertSame('Accounting basics', $page['data']['title']);
        $this->assertCount(2, $page['data']['questions']);

        $this->assertSame(200, $this->answerQuestion($this->mcq, 'Cash')[0]);
        $this->assertSame(200, $this->answerQuestion($this->essay, 'Income earned but not yet received.')[0]);
        $this->assertCount(2, $this->theAnswers());

        [, $resumed] = $this->press('show');
        // CHANGED ON PURPOSE (interviewer programme, wave 2, 26 Dec 2026): the multiple-choice pick comes back too. It used to come back empty (show() read `answer_text` only, and a pick lives in
        // `selected_option`), so a candidate who closed the tab and reopened the link saw their pick gone.
        $this->assertSame(['Cash', 'Income earned but not yet received.'], array_column($resumed['data']['questions'], 'answer'), 'the saved pick and the saved text answer both come back on resume');

        [$submitCode, $submitted] = $this->press('submit');
        $this->assertSame(200, $submitCode, json_encode($submitted));
        $this->assertSame('submitted', $this->sittingRow()['status']);
        $this->assertNotNull($this->sittingRow()['token_used_at']);
    }

    // ── after the application is deleted ────────────────────────────────────────────────────────────────────────────────────────

    public function test_after_the_application_is_deleted_the_paper_cannot_be_opened_answered_or_submitted_and_earlier_answers_stay_as_they_were(): void
    {
        $this->answerQuestion($this->mcq, 'Cash');
        $this->answerQuestion($this->essay, 'My earlier answer.');
        $answersBefore = $this->theAnswers();
        $sittingBefore = $this->sittingRow();

        DB::table('talent_job_applications')->where('id', $this->application)->update(['deleted_at' => now()]);

        $this->assertClosed($this->press('show'), 'show');
        $this->assertClosed($this->answerQuestion($this->essay, 'A LATE ANSWER NOBODY CAN READ'), 'saveAnswer');
        $this->assertClosed($this->press('submit'), 'submit');

        $this->assertSame($answersBefore, $this->theAnswers(), 'what the candidate saved before is not touched, and nothing new was written');
        $this->assertSame($sittingBefore, $this->sittingRow(), 'the sitting is as it was: not submitted, no token burned');
    }

    public function test_after_the_requisition_is_deleted_the_paper_is_closed_too(): void
    {
        $this->answerQuestion($this->mcq, 'Cash');
        $answersBefore = $this->theAnswers();
        $sittingBefore = $this->sittingRow();

        // the application row is still live here (a legacy half-deleted requisition): the requisition's own delete is enough
        DB::table('talent_job_postings')->where('id', $this->job)->update(['deleted_at' => now()]);

        $this->assertClosed($this->press('show'), 'show');
        $this->assertClosed($this->answerQuestion($this->essay, 'late'), 'saveAnswer');
        $this->assertClosed($this->press('submit'), 'submit');
        $this->assertSame($answersBefore, $this->theAnswers());
        $this->assertSame($sittingBefore, $this->sittingRow());
    }

    public function test_an_application_that_is_gone_altogether_leaves_nothing_behind_the_link(): void
    {
        DB::table('talent_job_applications')->where('id', $this->application)->delete();

        $this->assertClosed($this->press('show'), 'show');
        $this->assertClosed($this->answerQuestion($this->mcq, 'Cash'), 'saveAnswer');
        $this->assertClosed($this->press('submit'), 'submit');
        $this->assertSame([], $this->theAnswers());
    }

    public function test_a_candidate_whose_application_has_no_requisition_is_not_shut_out(): void
    {
        DB::table('talent_job_applications')->where('id', $this->application)->update(['job_id' => null]);

        $this->assertSame(200, $this->press('show')[0]);
        $this->assertSame(200, $this->answerQuestion($this->mcq, 'Cash')[0]);
    }

    public function test_the_other_refusals_keep_their_own_words(): void
    {
        [$unknownCode, $unknown] = $this->press('show', str_repeat('c', 64));
        $this->assertSame(410, $unknownCode);
        $this->assertSame('This assessment link is not valid.', $unknown['message']);

        DB::table('talent_candidate_assessments')->where('id', $this->sitting)->update(['token_used_at' => now()]);
        [$usedCode, $used] = $this->press('show');
        $this->assertSame(410, $usedCode);
        $this->assertSame('This assessment link has already been used.', $used['message']);

        DB::table('talent_candidate_assessments')->where('id', $this->sitting)->update(['token_used_at' => null, 'token_expires_at' => now()->subDay()]);
        [$expiredCode, $expired] = $this->press('show');
        $this->assertSame(410, $expiredCode);
        $this->assertStringStartsWith('This assessment link has expired.', $expired['message']);
    }
}
