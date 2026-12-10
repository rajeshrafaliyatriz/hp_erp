<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The smallest in-memory world the capability engine reads: competencies, their KASBA items, one rating per (person, item), the history the writer appends, and
 * the role requirement the gap compares against. Only the columns the engine touches are created.
 *
 * Sentinel tenant ids (6101 / 6102) so a wrong id in a SQL binding is easy to spot; people 101-103; role 900.
 *
 * This is for CHARACTERIZATION tests: it describes what ProficiencyService, ResolvesCompetencyGap and RatingWriter do TODAY, including the things we know are wrong
 * (Docs/capability-intelligence/00-ANALYSIS.md CI-01, CI-04, CI-06, 03-GAP-ANALYSIS.md GAP1/GAP2/GAP5). A test that pins a known defect says so in its name, and is
 * rewritten deliberately - never silently - when the defect is fixed.
 */
trait BuildsCompetencyEngineWorld
{
    protected const TENANT = 6101;

    protected const OTHER_TENANT = 6102;

    protected const PERSON_A = 101;

    protected const PERSON_B = 102;

    protected const PERSON_C = 103;

    protected const ROLE = 900;

    protected function buildCompetencyEngineWorld(): void
    {
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code')->nullable();
            $t->string('name');
        });

        Schema::create('competency_kasba_item', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type')->default('skill');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
            $t->decimal('weight', 5, 2)->default(1);
        });

        Schema::create('competency_kasba_rating', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('kasba_type')->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->tinyInteger('rating');
            $t->unsignedBigInteger('assessor_id')->nullable();
            $t->string('source')->default('manual');
            $t->unsignedBigInteger('source_ref_id')->nullable();
            $t->text('note')->nullable();
            $t->dateTime('rated_at');
            $t->timestamps();
        });

        Schema::create('competency_rating_history', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('kasba_type')->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('course_id')->nullable();
            $t->tinyInteger('old_rating')->nullable();
            $t->tinyInteger('new_rating')->nullable();
            $t->string('source')->nullable();
            $t->unsignedBigInteger('source_ref_id')->nullable();
            $t->unsignedBigInteger('assessor_id')->nullable();
            $t->text('note')->nullable();
            $t->dateTime('changed_at');
            $t->dateTime('created_at')->nullable();
        });

        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            // NULLABLE on purpose: 628 of 2,251 live tenant-7 requirement rows have no level (CI-04).
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $t->boolean('is_mandatory')->default(true);
        });
    }

    /**
     * One competency with one KASBA item per entry of $weights. Returns the item ids in the same order.
     *
     * @param  list<float|int>  $weights
     * @return list<int>
     */
    protected function competency(int $id, string $name, array $weights, int $tenant = self::TENANT): array
    {
        DB::table('competency')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'code' => 'C' . $id, 'name' => $name]);

        $itemIds = [];
        foreach ($weights as $i => $weight) {
            $itemIds[] = (int) DB::table('competency_kasba_item')->insertGetId([
                'sub_institute_id' => $tenant,
                'competency_id' => $id,
                'kasba_type' => 'skill',
                'item_label' => $name . ' item ' . ($i + 1),
                'weight' => $weight,
            ]);
        }

        return $itemIds;
    }

    protected function rate(
        int $userId,
        int $itemId,
        int $rating,
        string $source = 'manual',
        ?int $assessorId = 999,
        string $ratedAt = '2026-12-01 10:00:00',
        int $tenant = self::TENANT
    ): void {
        DB::table('competency_kasba_rating')->insert([
            'sub_institute_id' => $tenant,
            'user_id' => $userId,
            'kasba_item_id' => $itemId,
            'rating' => $rating,
            'assessor_id' => $assessorId,
            'source' => $source,
            'rated_at' => $ratedAt,
            'created_at' => $ratedAt,
            'updated_at' => $ratedAt,
        ]);
    }

    /** (Not called `requires`: PHPUnit's TestCase already has a final method of that name.) */
    protected function needsLevel(int $competencyId, ?int $level, bool $mandatory = true, int $role = self::ROLE, int $tenant = self::TENANT): void
    {
        DB::table('jobrole_competency_map')->insert([
            'sub_institute_id' => $tenant,
            'jobrole_id' => $role,
            'competency_id' => $competencyId,
            'required_proficiency' => $level,
            'is_mandatory' => $mandatory ? 1 : 0,
        ]);
    }
}
