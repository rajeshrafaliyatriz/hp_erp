<?php

namespace Tests\Feature\Lms;

use App\Domain\AI\Core\ProductPackRegistry;
use App\Services\Lms\Content\G2gContentBatch;
use App\Services\Lms\Content\G2gContentWriter;
use App\Services\Lms\Content\G2gPendingCompetencySource;
use App\Services\Lms\Content\G2gProductPack;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Runs ONLY against the in-memory sqlite database (phpunit.xml). setUp refuses to run on anything else, because these
 * tests create tables and write rows. The AI is replaced by a canned outline: no network, no cost.
 */
class G2gContentEngineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName(), 'Refusing to run: not the in-memory test database.');
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');

        Schema::create('competency', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code')->nullable();
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('criticality')->nullable();
            $t->string('status')->default('active');
            $t->softDeletes();
        });
        Schema::create('s_user_jobrole', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole');
            $t->unsignedBigInteger('department_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('hrms_departments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('department');
            $t->softDeletes();
        });
        Schema::create('jobrole_competency_map', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->default(0);
            $t->boolean('is_mandatory')->default(0);
        });
        Schema::create('competency_kasba_item', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type');
            $t->string('item_label')->nullable();
        });
        Schema::create('course_competency_map', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('proficiency_level')->nullable();
            $t->boolean('is_primary')->default(0);
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('sub_std_map', function (Blueprint $t) {
            $t->id();
            $t->string('display_name');
            $t->unsignedBigInteger('standard_id');
            $t->string('subject_category')->nullable();
            $t->string('subject_type')->nullable();
            $t->string('jobrole')->nullable();
            $t->integer('sort_order')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('allow_grades')->nullable();
            $t->string('allow_content')->nullable();
            $t->string('elective_subject')->nullable();
            $t->string('add_content')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->softDeletes();
        });
        Schema::create('chapter_master', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->string('chapter_name');
            $t->text('chapter_desc')->nullable();
            $t->integer('sort_order')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamps();
        });
        Schema::create('content_master', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('subject_id');
            $t->unsignedBigInteger('chapter_id');
            $t->string('title');
            $t->text('description')->nullable();
            $t->string('file_type')->nullable();
            $t->string('url')->nullable();
            $t->string('content_category')->nullable();
            $t->integer('sort_order')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamps();
        });
        Schema::create('lms_course_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('course_id')->unique();
            $t->unsignedBigInteger('sub_institute_id');
            $t->boolean('sequential_unlock')->default(0);
            $t->text('description')->nullable();
            $t->string('language')->nullable();
            $t->boolean('is_mandatory')->default(0);
            $t->boolean('discussion_enabled')->default(0);
            $t->string('visibility')->nullable();
            $t->text('restrict_departments')->nullable();
            $t->text('restrict_roles')->nullable();
            $t->boolean('issue_certificate')->default(0);
            $t->boolean('recert_alerts')->default(0);
            $t->string('enrollment_rule')->nullable();
            $t->timestamps();
        });

        // Tenant 6: Sales department, a role in it, two competencies on that role (one mandatory).
        DB::table('hrms_departments')->insert(['id' => 3, 'sub_institute_id' => 6, 'department' => 'Sales']);
        DB::table('s_user_jobrole')->insert(['id' => 10, 'sub_institute_id' => 6, 'jobrole' => 'Sales Manager', 'department_id' => 3]);
        DB::table('competency')->insert([
            ['id' => 1, 'sub_institute_id' => 6, 'code' => 'NEG', 'name' => 'Negotiation', 'status' => 'active'],
            ['id' => 2, 'sub_institute_id' => 6, 'code' => 'PRS', 'name' => 'Presentation', 'status' => 'active'],
        ]);
        DB::table('jobrole_competency_map')->insert([
            ['sub_institute_id' => 6, 'jobrole_id' => 10, 'competency_id' => 1, 'required_proficiency' => 4, 'is_mandatory' => 0],
            ['sub_institute_id' => 6, 'jobrole_id' => 10, 'competency_id' => 2, 'required_proficiency' => 2, 'is_mandatory' => 1],
        ]);
        DB::table('competency_kasba_item')->insert(['sub_institute_id' => 6, 'competency_id' => 1, 'kasba_type' => 'skill', 'item_label' => 'Close a deal']);
    }

    private function writer(?array $outline = null): G2gContentWriter
    {
        $outline ??= [
            'title' => 'Negotiation Essentials',
            'summary' => 'Two sentences.',
            'slides' => [
                ['title' => 'Why negotiate', 'bullets' => ['a', 'b', 'c'], 'speaker_notes' => 'notes'],
                ['title' => 'Tactics', 'bullets' => ['d', 'e', 'f']],
            ],
        ];

        return new class($outline) extends G2gContentWriter {
            public int $calls = 0;

            public function __construct(private array $canned)
            {
                parent::__construct(null);
            }

            protected function generate(int $tenantId, array $item): array
            {
                $this->calls++;

                return $this->canned;
            }
        };
    }

    public function test_pending_lists_real_competencies_mandatory_first_with_their_department(): void
    {
        $source = new G2gPendingCompetencySource();
        $items = $source->pending(6, 10);

        $this->assertSame(2, $source->countPending(6));
        $this->assertSame([2, 1], array_column($items, 'competency_id'), 'mandatory role competency comes first');
        $this->assertSame(3, $items[0]['department_id']);
        $this->assertSame('Sales', $items[0]['department_name']);
        $this->assertSame(['Sales Manager'], $items[0]['jobrole_names']);
        $this->assertSame([['type' => 'skill', 'label' => 'Close a deal']], $items[1]['kasba']);
    }

    public function test_pending_is_tenant_scoped_and_skips_competencies_without_a_department(): void
    {
        $this->assertSame([], (new G2gPendingCompetencySource())->pending(7, 10));
        $this->assertSame(0, (new G2gPendingCompetencySource())->countPending(7));

        DB::table('competency')->insert(['id' => 3, 'sub_institute_id' => 6, 'name' => 'Orphan', 'status' => 'active']);
        $this->assertSame(2, (new G2gPendingCompetencySource())->countPending(6), 'a competency no role maps to is not offered');
    }

    public function test_status_vocabulary_differs_per_tenant_so_only_retired_competencies_are_skipped(): void
    {
        // Real data: 'active' (tenant 1), 'draft' / 'published' / '1' (tenant 6). Only explicitly retired values are out.
        $rows = [3 => 'draft', 4 => 'published', 5 => '1', 6 => 'inactive', 7 => 'Archived', 8 => ''];
        foreach ($rows as $id => $status) {
            DB::table('competency')->insert(['id' => $id, 'sub_institute_id' => 6, 'name' => "C{$id}", 'status' => $status]);
            DB::table('jobrole_competency_map')->insert(['sub_institute_id' => 6, 'jobrole_id' => 10, 'competency_id' => $id, 'required_proficiency' => 3, 'is_mandatory' => 0]);
        }

        $ids = array_column((new G2gPendingCompetencySource())->pending(6, 50), 'competency_id');
        sort($ids);

        $this->assertSame([1, 2, 3, 4, 5, 8], $ids, 'draft, published, 1 and blank are offered; inactive and Archived are not');
        $this->assertSame(6, (new G2gPendingCompetencySource())->countPending(6));
    }

    public function test_dry_run_writes_nothing_and_never_calls_the_ai(): void
    {
        $writer = $this->writer();
        $batch = new G2gContentBatch(new G2gPendingCompetencySource(), $writer);

        $out = $batch->run(6, 5, true);

        $this->assertSame('dry_run', $out['status']);
        $this->assertSame(2, $out['would_generate_count']);
        $this->assertSame(0, $writer->calls);
        $this->assertSame(0, DB::table('sub_std_map')->count());
    }

    public function test_writer_creates_a_hidden_draft_course_mapped_to_the_competency(): void
    {
        $item = (new G2gPendingCompetencySource())->pending(6, 1)[0]; // competency 2
        $res = $this->writer()->process(6, $item);

        $this->assertSame('generated_content', $res['action']);
        $course = DB::table('sub_std_map')->first();
        $this->assertSame(0, (int) $course->status, 'a draft: learners cannot see it');
        $this->assertSame(3, (int) $course->standard_id);
        $this->assertSame(2, DB::table('content_master')->where('subject_id', $course->id)->count());
        $this->assertSame(1, DB::table('chapter_master')->where('subject_id', $course->id)->count());
        $this->assertSame('restricted', DB::table('lms_course_settings')->where('course_id', $course->id)->value('visibility'));
        $this->assertSame(
            $item['competency_id'],
            (int) DB::table('course_competency_map')->where('course_id', $course->id)->value('competency_id')
        );
    }

    public function test_a_rerun_does_not_generate_the_same_competency_twice(): void
    {
        $writer = $this->writer();
        $batch = new G2gContentBatch(new G2gPendingCompetencySource(), $writer);

        $batch->run(6, 1);
        $this->assertSame(1, $writer->calls);
        $this->assertSame(1, (new G2gPendingCompetencySource())->countPending(6));

        // Same item handed over again by hand: nothing is generated or written.
        $again = $writer->process(6, ['competency_id' => 2, 'competency_name' => 'Presentation', 'department_id' => 3]);
        $this->assertSame('verified_existing', $again['action']);
        $this->assertSame(1, $writer->calls);
        $this->assertSame(1, DB::table('sub_std_map')->count());
    }

    public function test_an_empty_outline_saves_nothing(): void
    {
        $res = $this->writer(['title' => 'x', 'slides' => []])
            ->process(6, ['competency_id' => 1, 'competency_name' => 'Negotiation', 'department_id' => 3]);

        $this->assertSame('failed', $res['status']);
        $this->assertSame(0, DB::table('sub_std_map')->count());
        $this->assertSame(0, DB::table('course_competency_map')->count());
    }

    public function test_a_failure_while_saving_rolls_everything_back(): void
    {
        Schema::drop('lms_course_settings'); // the last write fails

        $res = $this->writer()->process(6, ['competency_id' => 1, 'competency_name' => 'Negotiation', 'department_id' => 3]);

        $this->assertSame('failed', $res['status']);
        $this->assertSame(0, DB::table('sub_std_map')->count());
        $this->assertSame(0, DB::table('chapter_master')->count());
        $this->assertSame(0, DB::table('content_master')->count());
    }

    public function test_a_duplicate_course_name_in_the_department_is_refused(): void
    {
        DB::table('sub_std_map')->insert(['display_name' => 'Negotiation Essentials', 'standard_id' => 3, 'sub_institute_id' => 6]);

        $res = $this->writer()->process(6, ['competency_id' => 1, 'competency_name' => 'Negotiation', 'department_id' => 3]);

        $this->assertSame('failed', $res['status']);
        $this->assertSame(1, DB::table('sub_std_map')->count());
    }

    private function contentAgent(): \App\Domain\AI\Orchestration\AgentDescriptor
    {
        return new \App\Domain\AI\Orchestration\AgentDescriptor(
            key: 'g2g:content_generation', name: 'G2G Content Generation Agent', product: 'people_competency', domain: 'lms',
            module: 'lms', source: 'content_engine', agentType: 'domain', purpose: 'p',
            runnerClass: G2gContentBatch::class, allowedRoles: ['admin', 'administrator', 'hr'],
        );
    }

    private function adminScope(string $role = 'admin'): \App\Services\Ai\AiRequestScope
    {
        return new \App\Services\Ai\AiRequestScope(
            userId: 1, role: $role, selectedInstituteId: 6, allowedInstituteIds: [6],
            userProfileId: 1, clientId: 1, isAdmin: $role === 'admin', isPlatformOwner: false,
        );
    }

    public function test_orchestrator_agent_only_lists_unless_generate_is_explicit(): void
    {
        $writer = $this->writer();
        $this->app->instance(G2gContentWriter::class, $writer);
        $executor = app(\App\Domain\AI\Orchestration\ExistingAgentExecutor::class);

        $listing = $executor->execute($this->contentAgent(), $this->adminScope(), [], 'run-1');
        $this->assertSame('completed', $listing['status']);
        $this->assertSame('dry_run', $listing['result']['status']);
        $this->assertSame(0, $writer->calls);
        $this->assertSame(0, DB::table('sub_std_map')->count());

        $generated = $executor->execute($this->contentAgent(), $this->adminScope(), ['generate' => true, 'limit' => 1], 'run-2');
        $this->assertSame(1, $generated['counters']['generated']);
        $this->assertSame(1, DB::table('sub_std_map')->count());
        $this->assertSame(0, (int) DB::table('sub_std_map')->value('status'));
    }

    public function test_a_learner_role_cannot_run_the_content_agent(): void
    {
        $res = app(\App\Domain\AI\Orchestration\ExistingAgentExecutor::class)
            ->execute($this->contentAgent(), $this->adminScope('student'), ['generate' => true], 'run-3');

        $this->assertSame('rejected', $res['status']);
        $this->assertSame(0, DB::table('sub_std_map')->count());
    }

    public function test_g2g_is_registered_with_the_shared_engine(): void
    {
        $registry = app(ProductPackRegistry::class);

        $this->assertInstanceOf(G2gProductPack::class, $registry->active());
        $this->assertInstanceOf(G2gPendingCompetencySource::class, $registry->active()->contentSource());
        $this->assertInstanceOf(G2gContentWriter::class, $registry->active()->contentWriter());
    }
}
