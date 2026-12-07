<?php

namespace Tests\Support;

use App\Services\Competency\LegacySkillMap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The tables and a small world for the SECOND half of the legacy skill migration (L1, track L1-B): the old matrix ratings (M6), the one-item wrapper competencies they need (M4), the level text (M7),
 * the promote action and the readers that follow. Organisations 8811 (RT) and 8812 (RO) are sentinels; people 701, 702, 704 belong to RT, 703 to RO.
 *
 * Every shape here is a copy of a shape MEASURED on dev (SELECT, 7 Dec 2026): the wrapper rows of organisation 1 (`SKILL-n`, type migrated, criticality medium, requires_assessment 1, status active,
 * ONE skill item of weight 1), the old matrix (52 rows with no organisation or person, one NULL level, two 6s, 20 rows whose skill belongs to another organisation), and the level text (several
 * distinct descriptions in 18 % of the skill-level groups).
 *
 * The matrix rows (all created and updated 2025-09-04 10:00:00 unless said):
 *    1  RT person 701  skill 101  level 3        -> a rating (a wrapper is created)
 *    2  RT person 701  skill 102  level 6        -> a rating of 5, the 6 kept (the wrapper EXISTS: it is reused)
 *    3  RT person 702  skill 101  level 4        -> a rating
 *    4  RT person 702  skill 103  level NULL     -> held no_level (unmeasured is not zero)
 *    5  RT person 702  skill 104  level 2        -> held skill_deleted
 *    6  RT person 701  skill 105  level 2        -> held wrapper_archived (the wrapper of 105 is archived)
 *    7  RT person 701  skill 107  level 2        -> held wrapper_shape (the SKILL-107 competency holds a skill item of ANOTHER skill, 106)
 *    8  RT person 701  skill 106  level Advanced -> held level_text
 *    9  RT person 704  skill 201  level 3        -> held skill_other_tenant (skill 201 belongs to RO)
 *   10  no organisation, no person  skill 101    -> held no_tenant (recorded under organisation 0)
 *   11  RT person 9999 skill 101  level 3        -> held person_missing
 *   12  RT person 702  skill 102  level 3        -> held newer_rating (person 702 rated item 7002 in June 2026)
 *   13  RO person 703  skill 201  level 5        -> a rating of organisation RO
 *   14  RT person 701  skill 103  level 5        -> a rating (a wrapper is created)
 *   15  RT person 702  skill 101  type knowledge -> held not_a_skill
 *   16  RT person 702  skill 101  level 2, older -> held superseded (row 3 is the same person and skill, newer)
 *   17  RT person 701  skill 101  level 1, deleted -> held legacy_deleted
 *   18  RT person 704  skill 102  level 2        -> held older_rating (person 704 rated item 7002 in January 2025: an older rating is not overwritten either)
 *   19  RT person 701  skill 108  level 3        -> held skill_archived (the skill itself is archived: approve_status Cancelled)
 */
trait BuildsLegacyRatingWorld
{
    private const RT = 8811;

    private const RO = 8812;

    private function buildRatingTables(): void
    {
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_users_skills', function ($t) {
            $t->bigIncrements('id');
            $t->string('title');
            $t->text('description')->nullable();
            $t->string('skill_code', 50)->nullable();
            $t->string('category')->nullable();
            $t->string('sub_category')->nullable();
            $t->string('competency_type', 50)->nullable();
            $t->string('department')->nullable();
            $t->text('proficiency_level')->nullable();
            $t->string('bussiness_links')->nullable();
            $t->text('learning_resources')->nullable();
            $t->text('assesment_method')->nullable();
            $t->text('certification_qualifications')->nullable();
            $t->text('experience_project')->nullable();
            $t->text('sop_practice_link')->nullable();
            $t->text('related_skills')->nullable();
            $t->text('custom_tags')->nullable();
            $t->string('approve_status', 20)->nullable();
            $t->unsignedBigInteger('catalogue_skill_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_skill_matrix', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('type', 20)->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('skill_level', 191)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('framework_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code', 64);
            $t->string('name', 191);
            $t->text('description')->nullable();
            $t->string('competency_type', 64)->nullable();
            $t->string('criticality', 32)->nullable();
            $t->tinyInteger('requires_assessment')->nullable();
            $t->string('status', 32)->default('active');
            $t->string('approve_status', 20)->nullable();
            $t->integer('version')->default(1);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->unique(['sub_institute_id', 'code'], 'uq_competency_tenant_code');
        });
        Schema::create('competency_kasba_item', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type', 20);
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label', 191)->nullable();
            $t->decimal('weight', 5, 2)->default(1);
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['competency_id', 'kasba_type', 'item_id'], 'uq_ck_item');
        });
        Schema::create('competency_detail', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('department', 191)->nullable();
            $t->string('proficiency_scale', 255)->nullable();
            $t->text('business_link')->nullable();
            $t->text('learning_resources')->nullable();
            $t->text('assessment_method')->nullable();
            $t->text('certifications')->nullable();
            $t->text('experience_projects')->nullable();
            $t->text('sop_link')->nullable();
            $t->text('related_competencies')->nullable();
            $t->text('tags')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['sub_institute_id', 'competency_id'], 'uq_competency_detail_tenant_competency');
        });
        Schema::create('competency_kasba_rating', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('kasba_type', 20)->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->unsignedBigInteger('cycle_id')->nullable();
            $t->unsignedInteger('round')->nullable();
            $t->tinyInteger('rating');
            $t->unsignedBigInteger('assessor_id')->nullable();
            $t->string('source', 32)->default('manual');
            $t->unsignedBigInteger('source_ref_id')->nullable();
            $t->text('note')->nullable();
            $t->dateTime('rated_at');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['sub_institute_id', 'user_id', 'kasba_item_id'], 'uq_ckr');
        });
        Schema::create('competency_rating_history', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('kasba_type', 20)->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label', 191)->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('course_id')->nullable();
            $t->unsignedTinyInteger('old_rating')->nullable();
            $t->unsignedTinyInteger('new_rating')->nullable();
            $t->string('source', 32)->default('manual');
            $t->unsignedBigInteger('source_ref_id')->nullable();
            $t->unsignedBigInteger('assessor_id')->nullable();
            $t->text('note')->nullable();
            $t->dateTime('changed_at');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('competency_proficiency_levels', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('level');
            $t->text('descriptor')->nullable();
            $t->text('indicators')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['competency_id', 'level'], 'uq_cpl_competency_level');
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $t->boolean('is_mandatory')->default(true);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unsignedSmallInteger('remediation_days')->nullable();
            $t->unique(['sub_institute_id', 'jobrole_id', 'competency_id'], 'uq_jcm');
        });
        Schema::create('s_skill_knowledge_ability', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('proficiency_level', 191)->nullable();
            $t->text('proficiency_description')->nullable();
            $t->string('classification', 191)->nullable();
            $t->string('classification_category', 191)->nullable();
            $t->string('classification_sub_category', 191)->nullable();
            $t->text('classification_item')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_proficiency_levels', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('proficiency_level', 191)->nullable();
            $t->text('description')->nullable();
            $t->string('proficiency_type', 191)->nullable();
            $t->text('type_description')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('s_user_skill_application', function ($t) {
            $t->bigIncrements('id');
            $t->string('skill', 191)->default('');
            $t->integer('skill_id')->default(0);
            $t->string('proficiency_level', 191)->nullable();
            $t->text('application')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('s_competency_activity_log', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name')->nullable();
            $t->string('action');
            $t->text('description')->nullable();
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name')->nullable();
            $t->text('changes')->nullable();
            $t->timestamps();
        });
        $this->createEventStoreTable();
        (require base_path('database/migrations/' . LegacySkillMap::MIGRATION . '.php'))->up();
    }

    /** The skills, people, existing wrappers, existing ratings and the old matrix described above. */
    private function ratingWorld(): void
    {
        $old = '2025-09-04 10:00:00';

        foreach ([[701, self::RT], [702, self::RT], [703, self::RO], [704, self::RT]] as [$id, $tenant]) {
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'user_name' => 'person' . $id, 'first_name' => 'Person', 'last_name' => (string) $id, 'status' => 1]);
        }

        $skills = [
            // id, tenant, title, code, approve_status, deleted_at, extra columns
            [101, self::RT, 'Auditing and Assurance Standards', 'ACC-AUD-4001-1.1', 'Approved', null, ['description' => 'Audit text', 'category' => 'Core', 'department' => 'Finance', 'proficiency_level' => 'Basic to expert', 'custom_tags' => 'audit,finance', 'related_skills' => 'Risk']],
            [102, self::RT, 'Active Listening', '2.A.1.b', 'Approved', null, ['department' => 'People', 'learning_resources' => 'Book A']],
            [103, self::RT, 'Own skill', 'OWN1', 'Pending', null, []],
            [104, self::RT, 'Deleted skill', 'DEL1', 'Approved', '2026-01-01 00:00:00', []],
            [105, self::RT, 'Archived wrapper skill', 'ARC1', 'Approved', null, []],
            [106, self::RT, 'Words skill', 'WRD1', 'Approved', null, []],
            [107, self::RT, 'Shape skill', 'SHP1', 'Approved', null, []],
            [108, self::RT, 'Cancelled skill', 'CAN1', 'Cancelled', null, []],
            [201, self::RO, 'Active Listening', '2.A.1.b', 'Approved', null, ['department' => 'Other org']],
        ];
        foreach ($skills as [$id, $tenant, $title, $code, $approve, $deleted, $extra]) {
            DB::table('s_users_skills')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'title' => $title, 'skill_code' => $code, 'approve_status' => $approve, 'deleted_at' => $deleted, 'created_at' => $old, 'updated_at' => $old] + $extra);
        }

        // THE WRAPPERS THAT ALREADY EXIST: 102 (the real shape of organisation 1's 199 rows), 105 (archived: soft-deleted), 107 (a SKILL-% competency with no skill item)
        $shape = ['sub_institute_id' => self::RT, 'competency_type' => 'migrated', 'criticality' => 'medium', 'requires_assessment' => 1, 'status' => 'active', 'version' => 1, 'created_at' => '2026-08-11 08:22:26', 'updated_at' => '2026-08-11 08:22:26'];
        DB::table('competency')->insert(['id' => 5002, 'code' => 'SKILL-102', 'name' => 'Active Listening', 'description' => 'Migrated by X-20 from s_users_skills #102.', 'approve_status' => 'Approved'] + $shape);
        DB::table('competency_kasba_item')->insert(['id' => 7002, 'sub_institute_id' => self::RT, 'competency_id' => 5002, 'kasba_type' => 'skill', 'item_id' => 102, 'weight' => 1, 'created_at' => '2026-08-11 08:22:26', 'updated_at' => '2026-08-11 08:22:26']);
        DB::table('competency')->insert(['id' => 5005, 'code' => 'SKILL-105', 'name' => 'Archived wrapper skill', 'deleted_at' => '2026-09-01 00:00:00'] + $shape);
        DB::table('competency_kasba_item')->insert(['id' => 7005, 'sub_institute_id' => self::RT, 'competency_id' => 5005, 'kasba_type' => 'skill', 'item_id' => 105, 'weight' => 1]);
        // a SKILL-% competency whose ONE skill item is for ANOTHER skill (106): the wrapper of skill 107 is not a wrapper of skill 107 (R7 still passes: it holds exactly one skill item)
        DB::table('competency')->insert(['id' => 5007, 'code' => 'SKILL-107', 'name' => 'Shape skill'] + $shape);
        DB::table('competency_kasba_item')->insert(['id' => 7007, 'sub_institute_id' => self::RT, 'competency_id' => 5007, 'kasba_type' => 'skill', 'item_id' => 106, 'weight' => 1]);
        // the existing wrapper's detail row: the department is set already (so it must NOT be overwritten), the rest is empty (so it may be filled)
        DB::table('competency_detail')->insert(['sub_institute_id' => self::RT, 'competency_id' => 5002, 'department' => 'Existing department', 'created_at' => '2026-08-11 08:22:26', 'updated_at' => '2026-08-11 08:22:26']);

        // existing ratings on the existing wrapper's item: 702 rated it in June 2026 (newer than the old matrix), 704 in January 2025 (older)
        foreach ([[702, 3, 'self', '2026-06-01 09:00:00'], [704, 4, 'self', '2025-01-01 09:00:00']] as [$user, $rating, $source, $at]) {
            DB::table('competency_kasba_rating')->insert(['sub_institute_id' => self::RT, 'user_id' => $user, 'kasba_item_id' => 7002, 'rating' => $rating, 'source' => $source, 'rated_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        }

        // id, tenant, user, type, skill, level, created = updated, deleted
        $rows = [
            [1, self::RT, 701, 'skill', 101, '3', $old, null],
            [2, self::RT, 701, 'skill', 102, '6', $old, null],
            [3, self::RT, 702, 'skill', 101, '4', $old, null],
            [4, self::RT, 702, 'skill', 103, null, $old, null],
            [5, self::RT, 702, 'skill', 104, '2', $old, null],
            [6, self::RT, 701, 'skill', 105, '2', $old, null],
            [7, self::RT, 701, 'skill', 107, '2', $old, null],
            [8, self::RT, 701, 'skill', 106, 'Advanced', $old, null],
            [9, self::RT, 704, 'skill', 201, '3', $old, null],
            [10, null, null, null, 101, '3', $old, null],
            [11, self::RT, 9999, 'skill', 101, '3', $old, null],
            [12, self::RT, 702, 'skill', 102, '3', $old, null],
            [13, self::RO, 703, 'skill', 201, '5', $old, null],
            [14, self::RT, 701, null, 103, '5', $old, null],
            [15, self::RT, 702, 'knowledge', 101, '3', $old, null],
            [16, self::RT, 702, 'skill', 101, '2', '2025-08-01 10:00:00', null],
            [17, self::RT, 701, 'skill', 101, '1', $old, '2025-10-01 00:00:00'],
            [18, self::RT, 704, 'skill', 102, '2', $old, null],
            [19, self::RT, 701, 'skill', 108, '3', $old, null],
        ];
        foreach ($rows as [$id, $tenant, $user, $type, $skill, $level, $at, $deleted]) {
            DB::table('s_skill_matrix')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'user_id' => $user, 'type' => $type, 'skill_id' => $skill, 'skill_level' => $level, 'created_at' => $at, 'updated_at' => $at, 'deleted_at' => $deleted]);
        }
    }

    /**
     * The tests that WRITE old ratings need the rating writer to take a rating's own time (request R1 of the L1-B hand-back, RatingWriter-R1-rated-at.patch). Until the lead has applied it, step M6
     * refuses to write (it would stamp 2025 ratings with today's date) and these tests are skipped, never failed and never loosened.
     */
    private function requireRatingTime(): void
    {
        if (! \App\Services\Competency\LegacySkillRatings::writerAcceptsRatedAt()) {
            $this->markTestSkipped('Needs request R1 of the L1-B hand-back: RatingWriter::ACCEPTS_RATED_AT (Docs/capability-intelligence/tracks/2026-12-05/L1B-legacy-ratings/RatingWriter-R1-rated-at.patch).');
        }
    }

    /** A fingerprint of every legacy table the commands only READ: any changed, deleted or added row changes it. @return array<string,string> */
    private function ratingLegacyFingerprint(): array
    {
        $out = [];
        foreach (['s_skill_matrix', 's_users_skills', 's_skill_knowledge_ability', 's_proficiency_levels', 's_user_skill_application', 'tbluser'] as $table) {
            $out[$table] = md5(DB::table($table)->orderBy('id')->get()->toJson());
        }

        return $out;
    }
}
