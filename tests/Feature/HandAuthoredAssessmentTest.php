<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\AiAssessmentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * An administrator or HR can write a competency assessment by hand, with no paid AI call.
 *
 * Before this, the only way to make one was the AI generator, so a tenant without the AI key had no assessment path at all and the
 * automatic loop (gap -> course -> assessment -> verified level) could not be finished (doc 17, 11 Dec 2026). The hand-written test is stored
 * exactly like a generated one, as a draft, and goes through the same Review / Publish / take / auto-apply path. The one difference is that a
 * bad question is REFUSED with a reason, never silently dropped, because a person wrote it and should be told.
 */
class HandAuthoredAssessmentTest extends TestCase
{
    private const TENANT = 6;
    private const OTHER_TENANT = 7;
    private const ROLE = 4342;
    private const OTHER_ROLE = 9001;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('s_user_jobrole', function ($t) { $t->unsignedBigInteger('id')->primary(); $t->unsignedBigInteger('sub_institute_id'); $t->string('jobrole'); $t->timestamp('deleted_at')->nullable(); });
        Schema::create('competency', function ($t) { $t->unsignedBigInteger('id')->primary(); $t->unsignedBigInteger('sub_institute_id'); $t->string('name'); $t->string('approve_status')->nullable(); $t->timestamp('deleted_at')->nullable(); });
        Schema::create('competency_kasba_item', function ($t) { $t->unsignedBigInteger('id')->primary(); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('competency_id'); $t->string('kasba_type')->nullable(); $t->string('item_label'); });
        Schema::create('jobrole_competency_map', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('jobrole_id'); $t->unsignedBigInteger('competency_id'); $t->unsignedTinyInteger('required_proficiency'); });
        Schema::create('competency_assessment_test', function ($t) {
            $t->bigIncrements('id'); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('jobrole_id'); $t->string('scope_type')->default('jobrole');
            $t->unsignedBigInteger('competency_id')->nullable(); $t->unsignedBigInteger('kasba_item_id')->nullable(); $t->string('title', 191);
            $t->unsignedInteger('time_limit_minutes')->nullable(); $t->decimal('pass_percent', 5, 2)->nullable(); $t->boolean('is_open')->default(false);
            $t->string('model', 100)->nullable(); $t->string('status')->default('draft'); $t->unsignedBigInteger('generated_by')->nullable(); $t->timestamps(); $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency_assessment_question', function ($t) {
            $t->bigIncrements('id'); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('test_id'); $t->unsignedBigInteger('kasba_item_id');
            $t->string('cited_item_label')->nullable(); $t->string('cited_kasba_type')->nullable(); $t->unsignedBigInteger('cited_competency_id')->nullable();
            $t->string('cited_competency_name')->nullable(); $t->string('cited_jobrole')->nullable(); $t->unsignedTinyInteger('cited_required_proficiency')->nullable();
            $t->string('format'); $t->text('question_text'); $t->text('options')->nullable(); $t->string('correct_option')->nullable(); $t->text('model_answer')->nullable();
            $t->unsignedSmallInteger('max_score')->default(1); $t->unsignedSmallInteger('sort_order')->default(0); $t->timestamps();
        });

        DB::table('s_user_jobrole')->insert([['id' => self::ROLE, 'sub_institute_id' => self::TENANT, 'jobrole' => 'Full Stack Developer'], ['id' => self::OTHER_ROLE, 'sub_institute_id' => self::OTHER_TENANT, 'jobrole' => 'Teacher']]);
        DB::table('competency')->insert([['id' => 442, 'sub_institute_id' => self::TENANT, 'name' => 'Back-End Design and Development'], ['id' => 444, 'sub_institute_id' => self::TENANT, 'name' => 'Software Testing and Quality']]);
        DB::table('competency_kasba_item')->insert([
            ['id' => 704, 'sub_institute_id' => self::TENANT, 'competency_id' => 442, 'kasba_type' => 'knowledge', 'item_label' => 'Server-side architecture patterns and API design'],
            ['id' => 705, 'sub_institute_id' => self::TENANT, 'competency_id' => 442, 'kasba_type' => 'skill', 'item_label' => 'Building scalable server-side systems and APIs'],
            ['id' => 800, 'sub_institute_id' => self::TENANT, 'competency_id' => 999, 'kasba_type' => 'skill', 'item_label' => 'An item the role does not require'],
        ]);
        DB::table('jobrole_competency_map')->insert([['sub_institute_id' => self::TENANT, 'jobrole_id' => self::ROLE, 'competency_id' => 442, 'required_proficiency' => 3]]);
    }

    private function controller(): AiAssessmentController
    {
        return new class extends AiAssessmentController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => 6, 'user_id' => 28];
            }
        };
    }

    private function mcq(int $item, string $text, array $options, string $correct): array
    {
        return ['kasba_item_id' => $item, 'format' => 'mcq', 'question_text' => $text, 'options' => $options, 'correct_option' => $correct];
    }

    /** @param array<string,mixed> $over */
    private function author(array $questions, array $over = [])
    {
        $body = array_merge(['jobrole_id' => self::ROLE, 'scope_type' => 'competency', 'competency_id' => 442, 'title' => 'Back-End Design check', 'pass_percent' => 75, 'time_limit_minutes' => 20, 'questions' => $questions], $over);

        return $this->controller()->author(Request::create('/competency/ai-assessment/author', 'POST', $body));
    }

    private function fullSet(): array
    {
        return [
            $this->mcq(704, 'Which HTTP verb is idempotent?', ['PUT', 'POST'], 'PUT'),
            $this->mcq(704, 'What does REST stand for?', ['Representational State Transfer', 'Remote State Transfer'], 'Representational State Transfer'),
            $this->mcq(705, 'Which helps a service scale out?', ['Stateless handlers', 'Sticky sessions only'], 'Stateless handlers'),
            $this->mcq(705, 'What does a queue between services give you?', ['Buffering under load', 'Faster disk'], 'Buffering under load'),
        ];
    }

    public function test_a_hand_written_test_is_saved_as_a_draft_like_a_generated_one_and_needs_no_ai(): void
    {
        $response = $this->author($this->fullSet());

        $this->assertSame(201, $response->getStatusCode(), json_encode($response->getData(true)));
        $data = $response->getData(true)['data'];
        $this->assertSame('draft', $data['status_is']);
        $this->assertSame(4, $data['questions_saved']);
        $this->assertSame(0, $data['questions_dropped'] ?? 0);

        $test = DB::table('competency_assessment_test')->first();
        $this->assertSame('human-authored', $test->model);
        $this->assertSame('draft', $test->status);
        $this->assertSame(28, (int) $test->generated_by);
        $this->assertSame('competency', $test->scope_type);
        $this->assertSame(442, (int) $test->competency_id);
        $this->assertSame(6, (int) $test->sub_institute_id);

        $questions = DB::table('competency_assessment_question')->orderBy('sort_order')->get();
        $this->assertCount(4, $questions);
        $this->assertSame('mcq', $questions[0]->format);
        $this->assertSame('PUT', $questions[0]->correct_option);
        $this->assertSame(['PUT', 'POST'], json_decode($questions[0]->options, true));
        $this->assertSame('Server-side architecture patterns and API design', $questions[0]->cited_item_label);
        $this->assertSame('Back-End Design and Development', $questions[0]->cited_competency_name);
        $this->assertSame('Full Stack Developer', $questions[0]->cited_jobrole);
        $this->assertSame(3, (int) $questions[0]->cited_required_proficiency);
        $this->assertSame(1, (int) $questions[0]->max_score);
    }

    public function test_an_item_with_fewer_than_two_questions_is_refused_because_it_could_never_move_a_level(): void
    {
        $response = $this->author([
            $this->mcq(704, 'Which HTTP verb is idempotent?', ['PUT', 'POST'], 'PUT'),
            $this->mcq(705, 'Which helps a service scale out?', ['Stateless handlers', 'Sticky sessions only'], 'Stateless handlers'),
            $this->mcq(705, 'What does a queue between services give you?', ['Buffering under load', 'Faster disk'], 'Buffering under load'),
        ]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Server-side architecture patterns and API design', $response->getData(true)['message']);
        $this->assertStringContainsString('at least 2', $response->getData(true)['message']);
        $this->assertSame(0, DB::table('competency_assessment_test')->count());
        $this->assertSame(0, DB::table('competency_assessment_question')->count());
    }

    public function test_a_correct_answer_that_is_not_one_of_the_options_is_refused_and_named_by_number(): void
    {
        $set = $this->fullSet();
        $set[2]['correct_option'] = 'Something not offered';

        $response = $this->author($set);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Question 3', $response->getData(true)['message']);
        $this->assertSame(0, DB::table('competency_assessment_test')->count());
    }

    public function test_duplicate_options_and_options_too_long_to_match_are_refused(): void
    {
        $set = $this->fullSet();
        $set[0]['options'] = ['PUT', ' put '];
        $duplicate = $this->author($set);
        $this->assertSame(422, $duplicate->getStatusCode());
        $this->assertStringContainsString('Question 1', $duplicate->getData(true)['message']);

        $set = $this->fullSet();
        $long = str_repeat('x', 300);
        $set[1]['options'] = [$long, 'Short'];
        $set[1]['correct_option'] = $long;
        $tooLong = $this->author($set);
        $this->assertSame(422, $tooLong->getStatusCode());
        $this->assertStringContainsString('Question 2', $tooLong->getData(true)['message']);

        $this->assertSame(0, DB::table('competency_assessment_test')->count());
    }

    public function test_a_question_for_an_item_the_role_does_not_require_is_refused(): void
    {
        $set = $this->fullSet();
        $set[3]['kasba_item_id'] = 800;

        $response = $this->author($set);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Question 4', $response->getData(true)['message']);
        $this->assertSame(0, DB::table('competency_assessment_test')->count());
    }

    public function test_a_list_where_text_or_a_number_belongs_is_refused_cleanly_not_a_crash(): void
    {
        foreach ([
            [0, 'question_text', ['x']],
            [1, 'kasba_item_id', [704]],
            [2, 'correct_option', ['Stateless handlers']],
            [3, 'options', [['Buffering under load'], 'Faster disk']],
            [0, 'max_score', ['2']],
        ] as [$index, $field, $value]) {
            $set = $this->fullSet();
            $set[$index][$field] = $value;

            $response = $this->author($set);

            $this->assertSame(422, $response->getStatusCode(), $field . ' as a list must be refused with a 422');
            $this->assertStringContainsString('Question ' . ($index + 1), $response->getData(true)['message'], $field);
        }
        $this->assertSame(0, DB::table('competency_assessment_test')->count());
    }

    public function test_another_organisations_job_role_is_not_found_and_nothing_is_saved(): void
    {
        $response = $this->author($this->fullSet(), ['jobrole_id' => self::OTHER_ROLE]);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(0, DB::table('competency_assessment_test')->count());
    }

    /**
     * Guards the shared code: the generator and the hand-written path store a draft through the same two private methods, so this pins what the
     * generator has always done (the AI's model name, its own citation of the item, bad questions dropped and counted rather than refused).
     */
    public function test_the_ai_generator_still_stores_its_draft_the_same_way(): void
    {
        $ai = new class extends \App\Services\DeepSeekService {
            public function isConfigured(): bool { return true; }
            public function model(): string { return 'stub-model'; }
            public function chatJson(array $messages, array $options = []): array
            {
                return ['questions' => [
                    ['kasba_item_id' => 704, 'format' => 'mcq', 'question_text' => 'Generated one?', 'options' => ['A1', 'B1'], 'correct_option' => 'A1', 'max_score' => 2],
                    ['kasba_item_id' => 705, 'format' => 'mcq', 'question_text' => 'Generated two?', 'options' => ['A2', 'B2'], 'correct_option' => 'Z9'],
                    ['kasba_item_id' => 12345, 'format' => 'mcq', 'question_text' => 'Not an item of this role', 'options' => ['A', 'B'], 'correct_option' => 'A'],
                ]];
            }
        };

        $response = $this->controller()->generate(Request::create('/competency/ai-assessment/generate', 'POST', ['jobrole_id' => self::ROLE, 'scope_type' => 'competency', 'competency_id' => 442]), $ai);

        $this->assertSame(201, $response->getStatusCode(), json_encode($response->getData(true)));
        $body = $response->getData(true);
        $this->assertSame(1, $body['data']['questions_saved']);
        $this->assertSame(1, $body['questions_dropped'], 'dropped is requested (2 items x 1 per item) minus saved, not the count the model returned wrongly');
        $test = DB::table('competency_assessment_test')->first();
        $this->assertSame('stub-model', $test->model);
        $this->assertSame('draft', $test->status);
        $this->assertSame('Capability assessment — Back-End Design and Development', $test->title);
        $this->assertSame(28, (int) $test->generated_by);
        $question = DB::table('competency_assessment_question')->first();
        $this->assertSame(704, (int) $question->kasba_item_id);
        $this->assertSame(2, (int) $question->max_score);
        $this->assertSame('Server-side architecture patterns and API design', $question->cited_item_label);
        $this->assertSame('A1', $question->correct_option);
    }

    public function test_only_multiple_choice_can_be_written_by_hand_because_everything_else_needs_a_paid_marker(): void
    {
        $set = $this->fullSet();
        $set[0] = ['kasba_item_id' => 704, 'format' => 'short_answer', 'question_text' => 'Explain REST.', 'model_answer' => 'Resources over HTTP.'];

        $response = $this->author($set);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, DB::table('competency_assessment_test')->count());
    }
}
