<?php

namespace Tests\Feature;

use App\Services\Competency\CapabilityPlanService;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class CapabilityPlanServiceTest extends TestCase
{
    private const TENANT = 9101;
    private const USER = 91;
    private const COMPETENCY = 901;
    private const COURSE = 1901;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('s_competency_development_plans', function ($t) {
            $t->bigIncrements('id'); $t->unsignedBigInteger('sub_institute_id'); $t->string('title'); $t->text('objective')->nullable();
            $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('competency_id'); $t->string('status')->default('active'); $t->unsignedTinyInteger('progress')->default(0);
            $t->dateTime('completed_at')->nullable(); $t->string('approval_status')->nullable(); $t->unsignedTinyInteger('auto_managed')->nullable();
            $t->decimal('starting_level', 4, 2)->nullable(); $t->unsignedTinyInteger('target_level')->nullable(); $t->string('source')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('s_competency_plan_actions', function ($t) {
            $t->bigIncrements('id'); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('plan_id'); $t->string('title'); $t->text('description')->nullable();
            $t->string('action_type'); $t->string('status')->default('pending'); $t->unsignedBigInteger('competency_id')->nullable(); $t->unsignedBigInteger('owner_id')->nullable();
            $t->unsignedInteger('sequence')->default(0); $t->dateTime('completed_at')->nullable(); $t->unsignedBigInteger('course_id')->nullable(); $t->unsignedBigInteger('task_id')->nullable();
            $t->unsignedTinyInteger('target_level')->nullable(); $t->unsignedTinyInteger('auto_managed')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('lms_assignments', function ($t) {
            $t->bigIncrements('id'); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('course_id');
            $t->string('status'); $t->unsignedBigInteger('development_plan_id')->nullable(); $t->timestamp('created_at')->nullable(); $t->timestamp('updated_at')->nullable(); $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency_kasba_item', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('competency_id'); $t->string('kasba_type')->nullable(); $t->unsignedBigInteger('item_id')->nullable(); $t->unsignedInteger('weight')->default(1); $t->string('item_label')->nullable(); });
        Schema::create('competency_kasba_rating', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('kasba_item_id'); $t->unsignedTinyInteger('rating'); $t->string('source')->nullable(); $t->timestamp('rated_at')->nullable(); });
        Schema::create('competency_evidence', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('competency_id'); $t->string('source_type'); $t->unsignedBigInteger('source_id'); $t->string('verification')->nullable(); });
        app()->instance(EventRecorder::class, Mockery::mock(EventRecorder::class)->shouldIgnoreMissing());
    }

    public function test_gap_creates_one_reusable_plan_and_outcomes_drive_progress(): void
    {
        $service = app(CapabilityPlanService::class);
        $first = $service->ensureGapPlan(self::TENANT, self::USER, self::COMPETENCY, 'Quality', 3, 2.0, self::COURSE, 7);
        $second = $service->ensureGapPlan(self::TENANT, self::USER, self::COMPETENCY, 'Quality', 3, 2.0, self::COURSE, 7);

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame($first['plan_id'], $second['plan_id']);
        $this->assertSame(1, DB::table('s_competency_development_plans')->count());
        $this->assertSame(2, DB::table('s_competency_plan_actions')->count());

        DB::table('lms_assignments')->insert([
            'sub_institute_id' => self::TENANT, 'user_id' => self::USER, 'course_id' => self::COURSE, 'status' => 'Completed',
            'development_plan_id' => $first['plan_id'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        $service->syncForCourse(self::TENANT, self::USER, self::COURSE);

        $this->assertSame('completed', DB::table('s_competency_plan_actions')->where('action_type', 'training')->value('status'));
        $this->assertSame(50, (int) DB::table('s_competency_development_plans')->value('progress'));
        $this->assertSame('active', DB::table('s_competency_development_plans')->value('status'), 'course completion is not verified proficiency');

        DB::table('competency_kasba_item')->insert(['id' => 1, 'sub_institute_id' => self::TENANT, 'competency_id' => self::COMPETENCY, 'weight' => 1, 'item_label' => 'Quality']);
        DB::table('competency_kasba_rating')->insert(['sub_institute_id' => self::TENANT, 'user_id' => self::USER, 'kasba_item_id' => 1, 'rating' => 3, 'source' => 'assessment', 'rated_at' => now()]);
        $this->assertSame(3.0, app(\App\Services\Competency\ProficiencyService::class)->rollUp(self::TENANT, self::USER, [self::COMPETENCY])[self::COMPETENCY]['level']);
        $this->assertSame(3, (int) DB::table('s_competency_development_plans')->value('target_level'));
        $service->syncForRating(self::TENANT, self::USER, self::COMPETENCY);

        $this->assertSame(100, (int) DB::table('s_competency_development_plans')->value('progress'));
        $this->assertSame('completed', DB::table('s_competency_development_plans')->value('status'));
        $this->assertNotNull(DB::table('s_competency_plan_actions')->where('action_type', 'milestone')->value('completed_at'));
    }

    public function test_gap_relinks_an_open_assignment_left_on_a_completed_plan(): void
    {
        $oldPlan = DB::table('s_competency_development_plans')->insertGetId([
            'sub_institute_id' => self::TENANT,
            'title' => 'Old plan',
            'objective' => 'Old',
            'user_id' => self::USER,
            'competency_id' => 902,
            'status' => 'completed',
            'progress' => 100,
            'approval_status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $assignment = DB::table('lms_assignments')->insertGetId([
            'sub_institute_id' => self::TENANT,
            'user_id' => self::USER,
            'course_id' => self::COURSE,
            'status' => 'Not Started',
            'development_plan_id' => $oldPlan,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $created = app(CapabilityPlanService::class)->ensureGapPlan(
            self::TENANT,
            self::USER,
            self::COMPETENCY,
            'Quality',
            3,
            1.0,
            self::COURSE,
            7,
        );

        $this->assertNotSame($oldPlan, $created['plan_id']);
        $this->assertSame($created['plan_id'], (int) DB::table('lms_assignments')->where('id', $assignment)->value('development_plan_id'));
    }
}
