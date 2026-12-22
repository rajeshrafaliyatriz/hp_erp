<?php

namespace Tests\Feature;

use App\Services\Competency\CapabilityScoreService;
use App\Support\Competency\UsableRatings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CapabilityScoreServiceTest extends TestCase
{
    private const TENANT = 9201;
    private const USER = 92;
    private const ROLE = 902;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('tbluser', function ($t) { $t->unsignedBigInteger('id')->primary(); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('jobtitle_id')->nullable(); $t->text('allocated_standards')->nullable(); });
        Schema::create('competency', function ($t) { $t->unsignedBigInteger('id')->primary(); $t->unsignedBigInteger('sub_institute_id'); $t->string('name'); $t->string('competency_type')->nullable(); $t->timestamp('deleted_at')->nullable(); });
        Schema::create('s_user_jobrole', function ($t) { $t->unsignedBigInteger('id')->primary(); $t->unsignedBigInteger('sub_institute_id'); $t->string('jobrole')->nullable(); $t->timestamp('deleted_at')->nullable(); });
        Schema::create('jobrole_competency_map', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('jobrole_id'); $t->unsignedBigInteger('competency_id'); $t->unsignedTinyInteger('required_proficiency'); $t->boolean('is_mandatory')->default(true); });
        Schema::create('competency_kasba_item', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('competency_id'); $t->string('kasba_type')->nullable(); $t->unsignedBigInteger('item_id')->nullable(); $t->string('item_label')->nullable(); $t->unsignedInteger('weight')->default(1); });
        Schema::create('competency_kasba_rating', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('kasba_item_id'); $t->unsignedTinyInteger('rating'); $t->unsignedBigInteger('assessor_id')->nullable(); $t->string('source')->nullable(); $t->timestamp('rated_at')->nullable(); });
        Schema::create('competency_capability_score_snapshots', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('user_id'); $t->date('snapshot_month'); $t->decimal('score', 6, 2)->nullable(); $t->dateTime('measured_at')->nullable(); $t->timestamps(); });
        Schema::create('competency_capability_score_items', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('snapshot_id'); $t->unsignedBigInteger('sub_institute_id'); $t->unsignedBigInteger('competency_id'); $t->unsignedTinyInteger('required_level'); $t->decimal('measured_level', 6, 2)->nullable(); $t->decimal('attainment', 6, 4); $t->decimal('confidence_factor', 4, 2); $t->decimal('weight', 8, 2); $t->string('state')->nullable(); $t->timestamps(); });
        DB::table('tbluser')->insert(['id' => self::USER, 'sub_institute_id' => self::TENANT, 'jobtitle_id' => self::ROLE]);
        DB::table('s_user_jobrole')->insert(['id' => self::ROLE, 'sub_institute_id' => self::TENANT, 'jobrole' => 'Developer']);
        DB::table('competency')->insert([['id' => 1, 'sub_institute_id' => self::TENANT, 'name' => 'Testing'], ['id' => 2, 'sub_institute_id' => self::TENANT, 'name' => 'Delivery']]);
        DB::table('jobrole_competency_map')->insert([['sub_institute_id' => self::TENANT, 'jobrole_id' => self::ROLE, 'competency_id' => 1, 'required_proficiency' => 4, 'is_mandatory' => 1], ['sub_institute_id' => self::TENANT, 'jobrole_id' => self::ROLE, 'competency_id' => 2, 'required_proficiency' => 2, 'is_mandatory' => 0]]);
        DB::table('competency_kasba_item')->insert([['id' => 11, 'sub_institute_id' => self::TENANT, 'competency_id' => 1, 'item_label' => 'Testing', 'weight' => 1], ['id' => 12, 'sub_institute_id' => self::TENANT, 'competency_id' => 2, 'item_label' => 'Delivery', 'weight' => 1]]);
    }

    /**
     * A quiz result (source lms_quiz) stores the learner as its assessor, and a library or automatic rating may store nobody.
     * The gap engine calls both verified (EngineRules::isSelfRating), so the score must not halve them: on 14 Dec 2026 the live
     * score read 90 / 100 for an employee with 5 of 5 requirements met because a quiz-verified competency counted as 0.5.
     */
    public function test_score_counts_quiz_and_library_evidence_as_verified_like_the_engine(): void
    {
        DB::table('competency_kasba_rating')->insert([
            ['sub_institute_id' => self::TENANT, 'user_id' => self::USER, 'kasba_item_id' => 11, 'rating' => 5, 'assessor_id' => self::USER, 'source' => 'lms_quiz', 'rated_at' => '2026-12-01 10:00:00'],
            ['sub_institute_id' => self::TENANT, 'user_id' => self::USER, 'kasba_item_id' => 12, 'rating' => 5, 'assessor_id' => null, 'source' => 'kasba_library', 'rated_at' => '2026-12-01 10:00:00'],
        ]);

        $score = app(CapabilityScoreService::class)->scoreFor(self::TENANT, self::USER);

        $this->assertSame(1.0, $score['items'][0]['confidence_factor']);
        $this->assertSame(1.0, $score['items'][1]['confidence_factor']);
        $this->assertNotSame('unverified', $score['items'][0]['state']);
        $this->assertNotSame('unverified', $score['items'][1]['state']);
    }

    /**
     * A rating the owner marked as test data is hidden by every other reader of the rating table (UsableRatings, the one path: TestRatingsOnePathTest).
     * The score read the table without that scope. The LEVEL still came from the engine, which is scoped, but the confidence factor asks 'is any rating here verified?'
     * of the unscoped rows, so a test-marked rating from somebody else made a self-rated competency look verified and the score read higher than the engine's own state.
     */
    public function test_score_ignores_ratings_marked_as_test_data_like_the_engine(): void
    {
        Schema::table('competency_kasba_rating', function ($t) { $t->boolean('is_test_data')->default(false); });
        UsableRatings::forget();
        DB::table('competency_kasba_rating')->insert([
            // the person's own rating, which is all the engine may see
            ['sub_institute_id' => self::TENANT, 'user_id' => self::USER, 'kasba_item_id' => 11, 'rating' => 2, 'assessor_id' => self::USER, 'source' => 'self', 'rated_at' => '2026-12-01 10:00:00', 'is_test_data' => 0],
            // an older rating by somebody else that the owner marked as test data
            ['sub_institute_id' => self::TENANT, 'user_id' => self::USER, 'kasba_item_id' => 11, 'rating' => 5, 'assessor_id' => 7, 'source' => 'assessment', 'rated_at' => '2026-11-01 10:00:00', 'is_test_data' => 1],
        ]);

        $score = app(CapabilityScoreService::class)->scoreFor(self::TENANT, self::USER);

        $this->assertSame(0.5, $score['items'][0]['confidence_factor'], 'only the self rating counts, so nothing here is verified');
        $this->assertSame('unverified', $score['items'][0]['state']);

        UsableRatings::forget();
    }

    public function test_score_applies_confidence_and_monthly_snapshot_is_updated_not_duplicated(): void
    {
        DB::table('competency_kasba_rating')->insert([
            ['sub_institute_id' => self::TENANT, 'user_id' => self::USER, 'kasba_item_id' => 11, 'rating' => 2, 'assessor_id' => self::USER, 'source' => 'self', 'rated_at' => '2026-12-01 10:00:00'],
            ['sub_institute_id' => self::TENANT, 'user_id' => self::USER, 'kasba_item_id' => 12, 'rating' => 2, 'assessor_id' => 7, 'source' => 'assessment', 'rated_at' => '2026-12-01 10:00:00'],
        ]);
        $service = app(CapabilityScoreService::class);
        $score = $service->scoreFor(self::TENANT, self::USER);

        $this->assertSame(50.0, $score['score']);
        $this->assertSame('unverified', $score['items'][0]['state']);
        $this->assertSame(1.0, $score['items'][1]['confidence_factor']);

        $service->snapshotForRating(self::TENANT, self::USER, now()->setDate(2026, 12, 11));
        $service->snapshotForRating(self::TENANT, self::USER, now()->setDate(2026, 12, 20));
        $this->assertSame(1, DB::table('competency_capability_score_snapshots')->count());
        $this->assertSame(2, DB::table('competency_capability_score_items')->count());
        $this->assertSame(50.0, (float) DB::table('competency_capability_score_snapshots')->value('score'));
    }
}
