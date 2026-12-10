<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L1-C: the small world the consumer re-point tests share. Two organisations (T = 7101, O = 7102), their people, roles and skills, the OLD matrix, the engine's rating tables and the migrated
 * role-skill reference. Every table is the minimum the readers touch; the columns carry the real names.
 */
trait BuildsSkillSourceWorld
{
    private const T = 7101;

    private const O = 7102;

    private function buildSkillSourceTables(bool $withTestFlag = true, bool $withReference = true): void
    {
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('allocated_standards')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->date('terminated_date')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->bigIncrements('id');
            $t->string('department')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_users_skills', function ($t) {
            $t->bigIncrements('id');
            $t->string('title');
            $t->string('category')->nullable();
            $t->string('sub_category')->nullable();
            $t->text('description')->nullable();
            $t->string('proficiency_level')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_skill_matrix', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('type')->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('skill_level')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency_kasba_item', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->string('kasba_type', 20)->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
        });
        Schema::create('competency_kasba_rating', function ($t) use ($withTestFlag) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('kasba_type', 20)->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->unsignedTinyInteger('rating');
            $t->string('source', 32)->default('manual');
            $t->dateTime('rated_at')->nullable();
            if ($withTestFlag) {
                $t->tinyInteger('is_test_data')->default(0);
            }
        });
        if ($withReference) {
            Schema::create('role_skill_reference', function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->unsignedBigInteger('jobrole_id');
                $t->unsignedBigInteger('skill_item_id');
                $t->unsignedTinyInteger('required_level');
                $t->unsignedBigInteger('competency_id')->nullable();
                $t->string('source_framework', 1)->nullable();
                $t->string('source_code', 64)->nullable();
                $t->unsignedBigInteger('legacy_row_id')->nullable();
            });
            Schema::create('legacy_skill_map', function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->string('entity', 24);
                $t->string('legacy_table', 48);
                $t->unsignedBigInteger('legacy_id');
                $t->string('new_table', 48)->nullable();
                $t->unsignedBigInteger('new_id')->nullable();
                $t->string('skip_reason', 40)->nullable();
            });
        }
        Schema::create('user_rating_details', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->text('skill_ids')->nullable();
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $t->boolean('is_mandatory')->default(0);
        });
        Schema::create('s_user_skill_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->string('jobrole')->nullable();
            $t->string('skill')->nullable();
            $t->string('proficiency_level', 20)->nullable();
            $t->text('proficiency_description')->nullable();
            $t->string('type')->nullable();
            $t->string('skill_code', 50)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_skill_knowledge_ability', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('proficiency_level', 20)->nullable();
            $t->string('classification')->nullable();
            $t->text('classification_item')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    /** Two organisations, three people in T (Asha, Ben, Cara) and one in O (Dev), four skills in T and one in O. */
    private function skillSourceWorld(): void
    {
        DB::table('hrms_departments')->insert([
            ['id' => 11, 'department' => 'Finance', 'parent_id' => 1, 'sub_institute_id' => self::T],
            ['id' => 12, 'department' => 'Ops', 'parent_id' => 1, 'sub_institute_id' => self::T],
            ['id' => 21, 'department' => 'Other', 'parent_id' => 1, 'sub_institute_id' => self::O],
        ]);
        DB::table('s_user_jobrole')->insert([
            ['id' => 301, 'jobrole' => 'Auditor', 'sub_institute_id' => self::T, 'deleted_at' => null],
            ['id' => 302, 'jobrole' => 'Planner', 'sub_institute_id' => self::T, 'deleted_at' => null],
            ['id' => 401, 'jobrole' => 'Auditor', 'sub_institute_id' => self::O, 'deleted_at' => null],
        ]);
        DB::table('tbluser')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'first_name' => 'Asha', 'last_name' => 'A', 'department_id' => 11, 'allocated_standards' => 301],
            ['id' => 2, 'sub_institute_id' => self::T, 'first_name' => 'Ben', 'last_name' => 'B', 'department_id' => 11, 'allocated_standards' => 301],
            ['id' => 3, 'sub_institute_id' => self::T, 'first_name' => 'Cara', 'last_name' => 'C', 'department_id' => 12, 'allocated_standards' => 302],
            ['id' => 9, 'sub_institute_id' => self::O, 'first_name' => 'Dev', 'last_name' => 'D', 'department_id' => 21, 'allocated_standards' => 401],
        ]);
        DB::table('s_users_skills')->insert([
            ['id' => 101, 'title' => 'Audit standards', 'category' => 'Core', 'status' => 'Active', 'sub_institute_id' => self::T],
            ['id' => 102, 'title' => 'Active listening', 'category' => 'Core', 'status' => 'Active', 'sub_institute_id' => self::T],
            ['id' => 103, 'title' => 'Budgeting', 'category' => 'Technical', 'status' => 'Active', 'sub_institute_id' => self::T],
            ['id' => 104, 'title' => 'Unused skill', 'category' => 'Technical', 'status' => 'Active', 'sub_institute_id' => self::T],
            ['id' => 201, 'title' => 'Other org skill', 'category' => 'Core', 'status' => 'Active', 'sub_institute_id' => self::O],
        ]);
    }

    /** One skill item of an organisation (the one-item competency that wraps a skill). */
    private function skillItem(int $itemRowId, int $skillId, int $tenant = self::T, int $competencyId = 0): int
    {
        DB::table('competency_kasba_item')->insert(['id' => $itemRowId, 'sub_institute_id' => $tenant, 'competency_id' => $competencyId ?: $itemRowId + 5000, 'kasba_type' => 'skill', 'item_id' => $skillId]);

        return $itemRowId;
    }

    private function engineRating(int $user, int $itemRowId, int $rating, int $tenant = self::T, bool $test = false, string $at = '2026-12-01 10:00:00'): void
    {
        $row = ['sub_institute_id' => $tenant, 'user_id' => $user, 'kasba_item_id' => $itemRowId, 'rating' => $rating, 'source' => 'manual', 'rated_at' => $at];
        if ($test) {
            $row['is_test_data'] = 1;
        }
        DB::table('competency_kasba_rating')->insert($row);
    }

    private function matrixRow(int $user, int $skill, ?string $level, int $tenant = self::T, ?string $type = 'skill', ?string $deleted = null): void
    {
        DB::table('s_skill_matrix')->insert(['user_id' => $user, 'sub_institute_id' => $tenant, 'type' => $type, 'skill_id' => $skill, 'skill_level' => $level, 'deleted_at' => $deleted]);
    }

    private function reference(int $role, int $skillItem, int $level, int $tenant = self::T, ?int $competency = null, ?int $legacyRow = null, ?string $framework = null, ?string $code = null): int
    {
        $id = (int) DB::table('role_skill_reference')->insertGetId([
            'sub_institute_id' => $tenant, 'jobrole_id' => $role, 'skill_item_id' => $skillItem, 'required_level' => $level, 'competency_id' => $competency, 'legacy_row_id' => $legacyRow,
            'source_framework' => $framework, 'source_code' => $code,
        ]);
        if ($legacyRow !== null && DB::getSchemaBuilder()->hasTable('legacy_skill_map')) {
            $this->mapRow($legacyRow, $id, $tenant);
        }

        return $id;
    }

    /** The map row of one old role-skill row: migrated into a reference row, or (null) held back. */
    private function mapRow(int $legacyId, ?int $referenceId, int $tenant = self::T, ?string $held = null): void
    {
        DB::table('legacy_skill_map')->insert([
            'sub_institute_id' => $tenant, 'entity' => 'role_skill', 'legacy_table' => 's_user_skill_jobrole', 'legacy_id' => $legacyId,
            'new_table' => $referenceId === null ? null : 'role_skill_reference', 'new_id' => $referenceId, 'skip_reason' => $held,
        ]);
    }
}
