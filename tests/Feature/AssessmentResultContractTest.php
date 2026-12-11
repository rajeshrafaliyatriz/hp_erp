<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\AiAssessmentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The live MariaDB driver returns DECIMAL values as strings. The assessment
 * result endpoint must keep its numeric contract so browser components do not
 * have to guess whether a score is text or a number.
 */
class AssessmentResultContractTest extends TestCase
{
    public const TENANT = 6;
    public const EMPLOYEE = 63;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('competency_assessment_test', function ($table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('jobrole_id');
            $table->string('title');
            $table->decimal('pass_percent', 5, 2)->nullable();
            $table->string('scope_type')->default('competency');
            $table->unsignedBigInteger('time_limit_minutes')->nullable();
        });

        Schema::create('competency_assessment_attempt', function ($table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('test_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->decimal('total_score', 8, 2)->nullable();
            $table->decimal('max_score', 8, 2)->nullable();
            $table->decimal('percent', 5, 2)->nullable();
            $table->unsignedSmallInteger('awaiting_review')->default(0);
            $table->string('status')->default('submitted');
            $table->timestamps();
        });

        Schema::create('competency_assessment_question', function ($table) {
            $table->id();
            $table->unsignedBigInteger('test_id');
            $table->text('question_text');
            $table->string('format');
            $table->decimal('max_score', 5, 2);
            $table->string('cited_item_label')->nullable();
            $table->string('cited_kasba_type')->nullable();
            $table->string('cited_competency_name')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
        });

        Schema::create('competency_assessment_response', function ($table) {
            $table->id();
            $table->unsignedBigInteger('question_id');
            $table->unsignedBigInteger('user_id');
            $table->decimal('score', 5, 2)->nullable();
            $table->string('scored_by')->nullable();
            $table->timestamp('answered_at')->nullable();
        });

        Schema::create('competency_assessment_rating_proposal', function ($table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('attempt_id');
            $table->string('item_label')->nullable();
            $table->string('kasba_type')->nullable();
            $table->unsignedSmallInteger('questions')->default(0);
            $table->decimal('scored_percent', 5, 2)->nullable();
            $table->unsignedTinyInteger('proposed_rating')->nullable();
            $table->unsignedTinyInteger('current_rating')->nullable();
            $table->string('status')->default('pending');
        });
    }

    protected function tearDown(): void
    {
        foreach ([
            'competency_assessment_rating_proposal',
            'competency_assessment_response',
            'competency_assessment_question',
            'competency_assessment_attempt',
            'competency_assessment_test',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_my_result_returns_numeric_contract_for_decimal_database_values(): void
    {
        DB::table('competency_assessment_test')->insert([
            'id' => 8,
            'sub_institute_id' => self::TENANT,
            'jobrole_id' => 4342,
            'title' => 'Contract test',
            'pass_percent' => '60.00',
            'scope_type' => 'competency',
            'time_limit_minutes' => 30,
        ]);

        DB::table('competency_assessment_attempt')->insert([
            'id' => 2,
            'sub_institute_id' => self::TENANT,
            'test_id' => 8,
            'user_id' => self::EMPLOYEE,
            'started_at' => '2026-12-10 10:00:00',
            'submitted_at' => '2026-12-10 10:15:00',
            'total_score' => '9.00',
            'max_score' => '12.00',
            'percent' => '75.00',
            'awaiting_review' => 0,
            'status' => 'submitted',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('competency_assessment_question')->insert([
            'id' => 11,
            'test_id' => 8,
            'question_text' => 'What is tested?',
            'format' => 'mcq',
            'max_score' => '2.00',
            'cited_item_label' => 'Testing',
            'cited_kasba_type' => 'knowledge',
            'cited_competency_name' => 'Software Testing and Quality',
            'sort_order' => 1,
        ]);

        DB::table('competency_assessment_response')->insert([
            'question_id' => 11,
            'user_id' => self::EMPLOYEE,
            'score' => '1.50',
            'scored_by' => 'auto',
            'answered_at' => '2026-12-10 10:05:00',
        ]);

        DB::table('competency_assessment_rating_proposal')->insert([
            'sub_institute_id' => self::TENANT,
            'attempt_id' => 2,
            'item_label' => 'Testing',
            'kasba_type' => 'knowledge',
            'questions' => '2',
            'scored_percent' => '75.00',
            'proposed_rating' => '3',
            'current_rating' => '2',
            'status' => 'pending',
        ]);

        $controller = new class extends AiAssessmentController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => AssessmentResultContractTest::TENANT, 'user_id' => AssessmentResultContractTest::EMPLOYEE];
            }
        };

        $response = $controller->myResult(Request::create('/competency/ai-assessment/my-result', 'GET', ['test_id' => 8]));
        $data = $response->getData(true)['data'];

        $this->assertTrue(is_int($data['attempt']['total_score']) || is_float($data['attempt']['total_score']));
        $this->assertTrue(is_int($data['attempt']['max_score']) || is_float($data['attempt']['max_score']));
        $this->assertTrue(is_int($data['attempt']['percent']) || is_float($data['attempt']['percent']));
        $this->assertTrue(is_int($data['attempt']['pass_percent']) || is_float($data['attempt']['pass_percent']));
        $this->assertIsInt($data['attempt']['time_limit_minutes']);
        $this->assertTrue(is_int($data['questions'][0]['max_score']) || is_float($data['questions'][0]['max_score']));
        $this->assertTrue(is_int($data['questions'][0]['score']) || is_float($data['questions'][0]['score']));
        $this->assertIsInt($data['proposals'][0]['questions']);
        $this->assertTrue(is_int($data['proposals'][0]['scored_percent']) || is_float($data['proposals'][0]['scored_percent']));
        $this->assertIsInt($data['proposals'][0]['proposed_rating']);
        $this->assertTrue($data['passed']);
    }
}
