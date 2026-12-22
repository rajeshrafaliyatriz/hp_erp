<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\AiAssessmentController;
use App\Http\Controllers\Api\Competency\AssessmentReviewController;
use App\Services\Competency\AssessmentScoringService;
use App\Services\Competency\RatingWriter;
use App\Services\DeepSeekService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LegacyAssessmentDataTest extends TestCase
{
    public const TENANT = 6;
    public const EMPLOYEE = 63;
    private const TEST = 7;
    private const QUESTION = 35;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tbluser', function ($table) {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('jobtitle_id')->nullable();
            $table->text('allocated_standards')->nullable();
        });
        Schema::create('s_user_jobrole', function ($table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('jobrole')->nullable();
        });
        Schema::create('competency_assessment_test', function ($table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('jobrole_id');
            $table->string('title');
            $table->text('instructions')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->string('status');
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency_assessment_question', function ($table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('test_id');
            $table->string('format');
            $table->text('question_text');
            $table->text('options')->nullable();
            $table->string('correct_option')->nullable();
            $table->text('model_answer')->nullable();
            $table->decimal('max_score', 5, 2)->default(1);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('cited_item_label')->nullable();
            $table->string('cited_kasba_type')->nullable();
            $table->string('cited_competency_name')->nullable();
            $table->unsignedTinyInteger('cited_required_proficiency')->nullable();
        });
        Schema::create('competency_assessment_response', function ($table) {
            $table->id();
            $table->unsignedBigInteger('question_id');
            $table->unsignedBigInteger('user_id');
            $table->text('answer_text')->nullable();
            $table->string('selected_option')->nullable();
            $table->timestamp('answered_at')->nullable();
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
        });
    }

    protected function tearDown(): void
    {
        foreach (['competency_assessment_attempt', 'competency_assessment_response', 'competency_assessment_question', 'competency_assessment_test', 's_user_jobrole', 'tbluser'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_employee_and_review_reads_convert_legacy_option_maps(): void
    {
        DB::table('tbluser')->insert([
            'id' => self::EMPLOYEE,
            'sub_institute_id' => self::TENANT,
            'jobtitle_id' => 4342,
            'allocated_standards' => null,
        ]);
        DB::table('s_user_jobrole')->insert(['id' => 4342, 'jobrole' => 'Full Stack Developer']);
        DB::table('competency_assessment_test')->insert([
            'id' => self::TEST,
            'sub_institute_id' => self::TENANT,
            'jobrole_id' => 4342,
            'title' => 'Legacy test',
            'instructions' => null,
            'published_at' => '2026-12-10 10:00:00',
            'status' => 'published',
            'deleted_at' => null,
        ]);
        DB::table('competency_assessment_question')->insert([
            'id' => self::QUESTION,
            'sub_institute_id' => self::TENANT,
            'test_id' => self::TEST,
            'format' => 'mcq',
            'question_text' => 'Which option is correct?',
            'options' => '{"A":"Correct text","B":"Wrong text"}',
            'correct_option' => 'A',
            'max_score' => '1.00',
            'sort_order' => 1,
        ]);
        DB::table('competency_assessment_response')->insert([
            'question_id' => self::QUESTION,
            'user_id' => self::EMPLOYEE,
            'selected_option' => 'A',
            'answer_text' => 'Correct text',
            'answered_at' => '2026-12-10 10:05:00',
        ]);

        $employeeController = new class extends AiAssessmentController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => LegacyAssessmentDataTest::TENANT, 'user_id' => LegacyAssessmentDataTest::EMPLOYEE];
            }

            protected function resolveJobRoleId($user): ?int
            {
                return 4342;
            }
        };
        $mine = $employeeController->mine(Request::create('/competency/ai-assessment/mine', 'GET'));
        $mineQuestion = $mine->getData(true)['data']['questions'][0];

        $this->assertSame(['Correct text', 'Wrong text'], $mineQuestion['options']);
        $this->assertSame('Correct text', $mineQuestion['selected_option']);

        $reviewController = new class(new AssessmentScoringService(
            $this->createMock(DeepSeekService::class),
            $this->createMock(RatingWriter::class),
        )) extends AssessmentReviewController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => LegacyAssessmentDataTest::TENANT, 'user_id' => 28];
            }
        };
        $review = $reviewController->show(Request::create('/competency/ai-assessment/tests/7', 'GET'), self::TEST);
        $reviewQuestion = $review->getData(true)['data']['questions'][0];

        $this->assertSame(['Correct text', 'Wrong text'], $reviewQuestion['options']);
        $this->assertSame('Correct text', $reviewQuestion['correct_option']);
    }
}
