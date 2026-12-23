<?php

namespace Tests\Feature\Lms;

use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\ExistingAgentExecutor;
use App\Services\Ai\AiRequestScope;
use App\Services\Competency\AssessmentGenerator;
use App\Services\Lms\Assessment\G2gAssessmentBatch;
use App\Services\Lms\Assessment\G2gAssessmentWriter;
use App\Services\Lms\Assessment\G2gPendingAssessmentSource;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * In-memory sqlite only (refuses to run otherwise). The AI is replaced by a canned answer: no network, no cost.
 */
class G2gAssessmentEngineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName(), 'Refusing to run: not the in-memory test database.');
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');

        Schema::create('s_user_jobrole', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole');
        });
        Schema::create('competency', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('status')->default('active');
            $t->string('approve_status')->nullable();
            $t->softDeletes();
        });
        Schema::create('competency_kasba_item', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type');
            $t->string('item_label')->nullable();
        });
        Schema::create('jobrole_competency_map', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->default(3);
        });
        Schema::create('competency_assessment_test', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->string('scope_type')->default('jobrole');
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('title');
            $t->text('instructions')->nullable();
            $t->unsignedInteger('time_limit_minutes')->nullable();
            $t->decimal('pass_percent', 5, 2)->nullable();
            $t->boolean('is_open')->default(0);
            $t->string('model')->nullable();
            $t->string('status')->default('draft');
            $t->unsignedBigInteger('generated_by');
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('competency_assessment_question', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('test_id');
            $t->unsignedBigInteger('kasba_item_id');
            $t->string('cited_item_label')->nullable();
            $t->string('cited_kasba_type')->nullable();
            $t->unsignedBigInteger('cited_competency_id')->nullable();
            $t->string('cited_competency_name')->nullable();
            $t->string('cited_jobrole')->nullable();
            $t->unsignedTinyInteger('cited_required_proficiency')->nullable();
            $t->string('format');
            $t->text('question_text');
            $t->text('options')->nullable();
            $t->string('correct_option')->nullable();
            $t->text('model_answer')->nullable();
            $t->unsignedSmallInteger('max_score')->default(1);
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->timestamps();
        });

        // Tenant 6: two roles. Role 10 has two competencies with items; role 11 has none mapped.
        DB::table('s_user_jobrole')->insert([
            ['id' => 10, 'sub_institute_id' => 6, 'jobrole' => 'Sales Manager'],
            ['id' => 11, 'sub_institute_id' => 6, 'jobrole' => 'Unmapped Role'],
            ['id' => 12, 'sub_institute_id' => 7, 'jobrole' => 'Other Tenant Role'],
        ]);
        DB::table('competency')->insert([
            ['id' => 1, 'sub_institute_id' => 6, 'name' => 'Negotiation'],
            ['id' => 2, 'sub_institute_id' => 6, 'name' => 'Presentation'],
            ['id' => 3, 'sub_institute_id' => 7, 'name' => 'Other'],
        ]);
        DB::table('competency_kasba_item')->insert([
            ['id' => 100, 'sub_institute_id' => 6, 'competency_id' => 1, 'kasba_type' => 'skill', 'item_label' => 'Close a deal'],
            ['id' => 101, 'sub_institute_id' => 6, 'competency_id' => 2, 'kasba_type' => 'knowledge', 'item_label' => 'Slide design'],
            ['id' => 102, 'sub_institute_id' => 7, 'competency_id' => 3, 'kasba_type' => 'skill', 'item_label' => 'Other item'],
        ]);
        DB::table('jobrole_competency_map')->insert([
            ['sub_institute_id' => 6, 'jobrole_id' => 10, 'competency_id' => 1],
            ['sub_institute_id' => 6, 'jobrole_id' => 10, 'competency_id' => 2],
            ['sub_institute_id' => 7, 'jobrole_id' => 12, 'competency_id' => 3],
        ]);
    }

    /** A generator whose "AI" returns a fixed answer: two good questions, one citing an invented item, one broken MCQ. */
    private function generator(?array $canned = null): AssessmentGenerator
    {
        $canned ??= ['questions' => [
            ['kasba_item_id' => 100, 'format' => 'mcq', 'question_text' => 'What closes a deal?', 'options' => ['A', 'B', 'C'], 'correct_option' => 'B', 'max_score' => 2],
            ['kasba_item_id' => 101, 'format' => 'short_answer', 'question_text' => 'Explain slide design.', 'model_answer' => 'Clear, sparse slides.', 'max_score' => 3],
            ['kasba_item_id' => 999, 'format' => 'mcq', 'question_text' => 'Invented item', 'options' => ['A', 'B'], 'correct_option' => 'A'],
            ['kasba_item_id' => 100, 'format' => 'mcq', 'question_text' => 'Broken', 'options' => ['A', 'B'], 'correct_option' => 'Z'],
            ['kasba_item_id' => 102, 'format' => 'mcq', 'question_text' => 'Another tenant\'s item', 'options' => ['A', 'B'], 'correct_option' => 'A'],
        ]];

        return new class($canned) extends AssessmentGenerator {
            public function __construct(private array $canned)
            {
                parent::__construct(null);
            }

            protected function ask(int $sid, int $actor, string $jobrole, $items, array $formats, int $perItem): array
            {
                return $this->canned;
            }

            protected function modelName(): ?string
            {
                return 'test-model';
            }
        };
    }

    public function test_pending_lists_only_this_tenants_roles_that_have_items_and_no_test(): void
    {
        $source = new G2gPendingAssessmentSource();
        $items = $source->pending(6, 10);

        $this->assertSame([10], array_column($items, 'jobrole_id'), 'unmapped role and other tenants are not offered');
        $this->assertSame(2, $items[0]['item_count']);
        $this->assertSame(2, $items[0]['competency_count']);
        $this->assertSame(1, $source->countPending(6));
        $this->assertSame(1, $source->countPending(7));
    }

    public function test_dry_run_writes_nothing_and_never_calls_the_ai(): void
    {
        $out = G2gAssessmentBatch::make(1)->run(6, 3, true);

        $this->assertSame('dry_run', $out['status']);
        $this->assertSame(1, $out['would_generate_count']);
        $this->assertSame(0, DB::table('competency_assessment_test')->count());
    }

    public function test_generation_keeps_only_questions_that_cite_a_real_item_of_the_role_and_saves_a_draft(): void
    {
        $res = $this->generator()->generate(6, 5, 10);

        $this->assertSame('completed', $res['status']);
        $this->assertSame(2, $res['questions_saved'], 'invented item, broken MCQ and another tenant\'s item are dropped');
        $this->assertSame(0, $res['questions_requested'] - $res['questions_saved'] - $res['questions_dropped']);

        $test = DB::table('competency_assessment_test')->first();
        $this->assertSame('draft', $test->status, 'never published by the agent');
        $this->assertSame(10, (int) $test->jobrole_id);
        $this->assertSame('test-model', $test->model);

        $questions = DB::table('competency_assessment_question')->orderBy('sort_order')->get();
        $this->assertSame([100, 101], $questions->pluck('kasba_item_id')->map('intval')->all());
        $this->assertSame('Close a deal', $questions[0]->cited_item_label, 'the citation is written beside the question');
        $this->assertSame('Sales Manager', $questions[0]->cited_jobrole);
        $this->assertSame(2, (int) $questions[0]->max_score);
    }

    public function test_nothing_is_saved_when_no_question_cites_a_real_item(): void
    {
        $res = $this->generator(['questions' => [['kasba_item_id' => 999, 'format' => 'mcq', 'question_text' => 'x', 'options' => ['A', 'B'], 'correct_option' => 'A']]])->generate(6, 5, 10);

        $this->assertSame('failed', $res['status']);
        $this->assertSame(0, DB::table('competency_assessment_test')->count());
    }

    public function test_a_role_with_no_mapped_competencies_or_from_another_tenant_is_refused(): void
    {
        $this->assertSame('failed', $this->generator()->generate(6, 5, 11)['status']);
        $this->assertSame('failed', $this->generator()->generate(6, 5, 12)['status'], 'a role of another tenant is not found');
        $this->assertSame(0, DB::table('competency_assessment_test')->count());
    }

    public function test_a_rerun_does_not_create_a_second_test_for_the_same_role(): void
    {
        $writer = new G2gAssessmentWriter($this->generator(), 5);
        $first = $writer->process(6, ['jobrole_id' => 10]);
        $second = $writer->process(6, ['jobrole_id' => 10]);

        $this->assertSame('generated_assessment', $first['action']);
        $this->assertSame('verified_existing', $second['action']);
        $this->assertSame(1, DB::table('competency_assessment_test')->count());
        $this->assertSame(0, (new G2gPendingAssessmentSource())->countPending(6), 'it is no longer pending');
    }

    public function test_the_agent_is_registered_lists_only_unless_asked_and_refuses_learners(): void
    {
        $d = app(CentralAgentRegistry::class)->find('g2g:assessment_generation', 6);
        $this->assertNotNull($d);
        $this->assertSame('people_competency', $d->product);
        $this->assertContains('competency_kasba_item', $d->knowledgeSources['tables']);

        $admin = new AiRequestScope(1, 'admin', 6, [6], null, null, true, false);
        $out = app(ExistingAgentExecutor::class)->execute($d, $admin, ['limit' => 2], 'test');
        $this->assertSame('completed', $out['status']);
        $this->assertSame('dry_run', $out['result']['status']);
        $this->assertSame(0, DB::table('competency_assessment_test')->count());

        $student = new AiRequestScope(1, 'student', 6, [6], null, null, false, false);
        $this->assertSame('rejected', app(ExistingAgentExecutor::class)->execute($d, $student, [], 'test')['status']);
    }
}
