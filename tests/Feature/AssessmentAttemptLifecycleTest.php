<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\AiAssessmentController;
use App\Services\Competency\AssessmentScoringService;
use App\Services\Competency\RatingWriter;
use App\Services\DeepSeekService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AssessmentAttemptLifecycleTest extends TestCase
{
    public const TENANT = 6;
    public const EMPLOYEE = 63;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tbluser', function ($table) {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('jobtitle_id')->nullable();
            $table->text('allocated_standards')->nullable();
        });
        Schema::create('competency_assessment_test', function ($table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('jobrole_id');
            $table->string('title');
            $table->string('status');
            $table->timestamp('deleted_at')->nullable();
            $table->unsignedTinyInteger('is_open')->default(0);
            $table->unsignedSmallInteger('time_limit_minutes')->nullable();
        });
        Schema::create('competency_assessment_attempt', function ($table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('test_id');
            $table->unsignedBigInteger('user_id');
            $table->string('subject_type')->default('employee');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->string('status')->default('assigned');
            $table->timestamps();
        });
        Schema::create('competency_assessment_question', function ($table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('test_id');
            $table->string('format');
            $table->string('correct_option')->nullable();
            $table->text('options')->nullable();
            $table->decimal('max_score', 5, 2)->default(1);
        });
        Schema::create('competency_assessment_response', function ($table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('test_id');
            $table->unsignedBigInteger('question_id');
            $table->unsignedBigInteger('user_id');
            $table->string('subject_type')->default('employee');
            $table->text('answer_text')->nullable();
            $table->string('selected_option')->nullable();
            $table->decimal('score', 5, 2)->nullable();
            $table->string('scored_by')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
        });

        DB::table('tbluser')->insert([
            'id' => self::EMPLOYEE,
            'sub_institute_id' => self::TENANT,
            'jobtitle_id' => 4342,
        ]);
        foreach ([7, 8] as $testId) {
            DB::table('competency_assessment_test')->insert([
                'id' => $testId,
                'sub_institute_id' => self::TENANT,
                'jobrole_id' => 4342,
                'title' => "Test {$testId}",
                'status' => 'published',
                'is_open' => 1,
                'time_limit_minutes' => 20,
            ]);
            DB::table('competency_assessment_question')->insert([
                'id' => $testId * 10,
                'sub_institute_id' => self::TENANT,
                'test_id' => $testId,
                'format' => 'mcq',
                'options' => '["Yes","No"]',
                'correct_option' => 'Yes',
                'max_score' => 1,
            ]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        foreach (['competency_assessment_response', 'competency_assessment_question', 'competency_assessment_attempt', 'competency_assessment_test', 'tbluser'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_start_for_a_new_test_is_not_blocked_by_an_expired_old_test(): void
    {
        Carbon::setTestNow('2026-12-11 12:00:00');
        DB::table('competency_assessment_attempt')->insert([
            'sub_institute_id' => self::TENANT,
            'test_id' => 7,
            'user_id' => self::EMPLOYEE,
            'subject_type' => 'employee',
            'started_at' => '2026-12-11 11:00:00',
            'status' => 'in_progress',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->controller()->start(Request::create('/competency/ai-assessment/start', 'POST', ['test_id' => 8]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull(DB::table('competency_assessment_attempt')->where('test_id', 8)->value('started_at'));
        $this->assertSame('in_progress', DB::table('competency_assessment_attempt')->where('test_id', 8)->value('status'));
        $this->assertSame('in_progress', DB::table('competency_assessment_attempt')->where('test_id', 7)->value('status'));
    }

    public function test_submit_scopes_expiry_to_the_test_in_the_answers(): void
    {
        Carbon::setTestNow('2026-12-11 12:00:00');
        foreach ([7, 8] as $testId) {
            DB::table('competency_assessment_attempt')->insert([
                'sub_institute_id' => self::TENANT,
                'test_id' => $testId,
                'user_id' => self::EMPLOYEE,
                'subject_type' => 'employee',
                'started_at' => $testId === 7 ? '2026-12-11 11:00:00' : '2026-12-11 11:55:00',
                'status' => 'in_progress',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->app->instance(AssessmentScoringService::class, new AssessmentScoringService(
            $this->createMock(DeepSeekService::class),
            $this->createMock(RatingWriter::class),
        ));
        $response = $this->controller()->submit(Request::create('/competency/ai-assessment/submit', 'POST', [
            'test_id' => 8,
            'answers' => [['question_id' => 80, 'selected_option' => 'Yes']],
            'final' => false,
        ]), $this->app->make(AssessmentScoringService::class));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, DB::table('competency_assessment_response')->where('test_id', 8)->count());
        $this->assertSame('in_progress', DB::table('competency_assessment_attempt')->where('test_id', 7)->value('status'));
    }

    public function test_start_closes_an_expired_attempt_with_a_friendly_reason(): void
    {
        Carbon::setTestNow('2026-12-11 12:00:00');
        DB::table('competency_assessment_attempt')->insert([
            'sub_institute_id' => self::TENANT,
            'test_id' => 8,
            'user_id' => self::EMPLOYEE,
            'subject_type' => 'employee',
            'started_at' => '2026-12-11 11:00:00',
            'status' => 'in_progress',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->controller()->start(Request::create('/competency/ai-assessment/start', 'POST', ['test_id' => 8]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('time_expired', $response->getData(true)['reason']);
        $this->assertSame('expired', DB::table('competency_assessment_attempt')->where('test_id', 8)->value('status'));
    }

    private function controller(): AiAssessmentController
    {
        return new class extends AiAssessmentController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => AssessmentAttemptLifecycleTest::TENANT, 'user_id' => AssessmentAttemptLifecycleTest::EMPLOYEE];
            }

            protected function resolveJobRoleId($user): ?int
            {
                return 4342;
            }
        };
    }
}
