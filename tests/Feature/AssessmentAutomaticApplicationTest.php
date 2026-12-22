<?php

namespace Tests\Feature;

use App\Services\Competency\AssessmentScoringService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsEvidenceWorld;
use Tests\TestCase;

/** The automatic assessment rule writes the item, history and audit state together. */
class AssessmentAutomaticApplicationTest extends TestCase
{
    use BuildsEvidenceWorld;

    private const TENANT = 7701;
    private const EMPLOYEE = 63;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
        $this->buildLmsWorld(true);

        Schema::create('competency_assessment_test', function ($table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->decimal('pass_percent', 5, 2)->nullable();
        });
        Schema::create('competency_assessment_attempt', function ($table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('test_id');
            $table->unsignedBigInteger('user_id');
            $table->string('subject_type')->default('employee');
            $table->timestamp('submitted_at')->nullable();
            $table->decimal('percent', 5, 2)->nullable();
            $table->unsignedSmallInteger('awaiting_review')->default(0);
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('competency_assessment_attempt');
        Schema::dropIfExists('competency_assessment_test');
        parent::tearDown();
    }

    public function test_a_passed_assessment_auto_applies_item_writes_history_and_marks_the_proposal(): void
    {
        $items = $this->evCompetency(5, 'Automatic assessment', [1], self::TENANT);
        $item = $items[0];
        DB::table('competency_assessment_test')->insert([
            'id' => 8, 'sub_institute_id' => self::TENANT, 'pass_percent' => 60,
        ]);
        DB::table('competency_assessment_attempt')->insert([
            'id' => 2, 'sub_institute_id' => self::TENANT, 'test_id' => 8,
            'user_id' => self::EMPLOYEE, 'submitted_at' => now(), 'percent' => 80,
        ]);
        $proposal = DB::table('competency_assessment_rating_proposal')->insertGetId([
            'sub_institute_id' => self::TENANT, 'attempt_id' => 2, 'test_id' => 8,
            'user_id' => self::EMPLOYEE, 'subject_type' => 'employee', 'source' => 'assessment',
            'kasba_item_id' => $item, 'kasba_type' => 'skill', 'item_id' => 1,
            'item_label' => 'Automatic item', 'competency_id' => 5, 'questions' => 2,
            'scored_percent' => 80, 'proposed_rating' => 4, 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = app(AssessmentScoringService::class)->autoApplyEligible(2, self::TENANT);

        $this->assertSame(1, $result['applied']);
        $this->assertSame('auto_applied', DB::table('competency_assessment_rating_proposal')->where('id', $proposal)->value('status'));
        $this->assertSame(4, (int) DB::table('competency_kasba_rating')->where('kasba_item_id', $item)->value('rating'));
        $history = DB::table('competency_rating_history')->where('kasba_item_id', $item)->first();
        $this->assertSame('assessment', $history->source);
        $this->assertSame(2, (int) $history->source_ref_id);
        $this->assertStringContainsString('Automatically applied', $history->note);
        $evidence = DB::table('competency_evidence')
            ->where('sub_institute_id', self::TENANT)
            ->where('user_id', self::EMPLOYEE)
            ->where('source_type', 'assessment')
            ->where('source_id', 2)
            ->where('competency_id', 5)
            ->first();
        $this->assertNotNull($evidence, 'a passed automatic assessment must remain in the common evidence ledger');
        $this->assertSame('assessment_passed', $evidence->outcome);
        $this->assertSame('system', $evidence->verification);
    }

    public function test_an_automatic_lowering_of_a_non_self_rating_stays_pending(): void
    {
        $items = $this->evCompetency(6, 'Protected assessment', [1], self::TENANT);
        $item = $items[0];
        $this->evRate(self::EMPLOYEE, $item, 4, 'manual', self::TENANT);
        DB::table('competency_assessment_test')->insert(['id' => 9, 'sub_institute_id' => self::TENANT, 'pass_percent' => 60]);
        DB::table('competency_assessment_attempt')->insert([
            'id' => 3, 'sub_institute_id' => self::TENANT, 'test_id' => 9,
            'user_id' => self::EMPLOYEE, 'submitted_at' => now(), 'percent' => 60,
        ]);
        DB::table('competency_assessment_rating_proposal')->insert([
            'sub_institute_id' => self::TENANT, 'attempt_id' => 3, 'test_id' => 9,
            'user_id' => self::EMPLOYEE, 'subject_type' => 'employee', 'source' => 'assessment',
            'kasba_item_id' => $item, 'kasba_type' => 'skill', 'item_id' => 1,
            'item_label' => 'Protected item', 'competency_id' => 6, 'questions' => 2,
            'scored_percent' => 60, 'proposed_rating' => 3, 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = app(AssessmentScoringService::class)->autoApplyEligible(3, self::TENANT);

        $this->assertSame(1, $result['exceptions']);
        $this->assertSame('pending', DB::table('competency_assessment_rating_proposal')->value('status'));
        $this->assertSame(4, (int) DB::table('competency_kasba_rating')->where('kasba_item_id', $item)->value('rating'));
        $this->assertSame(0, DB::table('competency_rating_history')->count(), 'a protected automatic result creates no history row');
    }
}
