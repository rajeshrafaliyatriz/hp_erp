<?php

namespace Tests\Support;

use App\Services\Competency\LegacySkillMap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The old skill tables of the legacy skill migration (L1, track L1-A) as small in-memory tables, and a small world in them: the shared catalogue, two organisations (8801 = T, 8802 = O), their skills and roles, and
 * the old role-skill rows (13 of organisation T, 4 of organisation O) that exercise every rule: the family code, the collapse, the 6, the word, the blank, the retired role, the twin skills, the other
 * organisation's ids. Used by the migrate, reconcile and report tests.
 */
trait BuildsLegacySkillWorld
{
    private const T = 8801;

    private const O = 8802;

    private function buildLegacyTables(): void
    {
        Schema::create('master_skills', function ($t) {
            $t->bigIncrements('id');
            $t->string('category')->nullable();
            $t->string('skill_code', 50)->nullable();
            $t->string('skill_type', 50)->nullable();
            $t->string('title')->nullable();
        });
        Schema::create('s_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->string('sector')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('type', 1)->nullable();
            $t->string('code', 20)->nullable();
        });
        Schema::create('s_users_skills', function ($t) {
            $t->bigIncrements('id');
            $t->string('title');
            $t->string('skill_code', 50)->nullable();
            $t->string('category')->nullable();
            $t->unsignedBigInteger('catalogue_skill_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_user_skill_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->string('sector')->nullable();
            $t->string('track')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('skill')->nullable();
            $t->string('type')->nullable();
            $t->string('proficiency_level', 20)->nullable();
            $t->string('skill_code', 50)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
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
    }

    private function newTables(): void
    {
        // The migration has been promoted to database/migrations; the draft folder is only the fallback (as the other migration tests do).
        $real = database_path('migrations/' . LegacySkillMap::MIGRATION . '.php');
        (require (is_file($real) ? $real : base_path('Docs/capability-intelligence/tracks/2026-12-05/L1A-legacy-map/migration-draft/' . LegacySkillMap::MIGRATION . '.php')))->up();
    }

    /** The catalogue, two organisations' skills and roles, and the old role-skill rows (13 of organisation T, 4 of organisation O). */
    private function legacyWorld(): void
    {
        DB::table('master_skills')->insert([
            ['id' => 1, 'category' => 'Core', 'skill_code' => 'ACC-AUD-4001-1.1', 'skill_type' => 'S', 'title' => 'Auditing and Assurance Standards'],
            ['id' => 2, 'category' => 'Core', 'skill_code' => 'ACC-AUD-3002-1.1', 'skill_type' => 'S', 'title' => 'Audit Frameworks'],
            ['id' => 3, 'category' => 'Critical Core Skills', 'skill_code' => '2.A.1.b', 'skill_type' => 'O', 'title' => 'Active Listening'],
            ['id' => 4, 'category' => 'x', 'skill_code' => null, 'skill_type' => 'E', 'title' => 'An ESCO skill'],
        ]);
        DB::table('s_jobrole')->insert([
            ['id' => 1, 'sector' => 'Accounting', 'jobrole' => 'Auditor', 'type' => 'S', 'code' => null],
            ['id' => 2, 'sector' => 'Chemistry', 'jobrole' => 'Chemist', 'type' => 'O', 'code' => '19-2031.00'],
            ['id' => 3, 'sector' => 'Esco', 'jobrole' => 'Escoer', 'type' => 'E', 'code' => 'E123'],
        ]);

        $skills = [
            [101, 'Auditing and Assurance Standards', 'ACC-AUD-4001-1.1', null, self::T, null],
            [102, 'Active Listening', '2.A.1.b', null, self::T, null],
            [103, 'Own skill', 'OWN1', null, self::T, null],
            [104, 'No code skill', null, null, self::T, null],
            [105, 'Adopted', 'XX', 2, self::T, null],
            [106, 'Deleted skill', 'ACC-AUD-3002-1.1', null, self::T, '2026-01-01 00:00:00'],
            [107, 'Twin', null, null, self::T, null],
            [108, 'Twin', null, null, self::T, null],
            [201, 'Active Listening', '2.A.1.b', null, self::O, null],
            [202, 'Auditing and Assurance Standards', 'ACC-AUD-4001-1.1', null, self::O, null],
        ];
        foreach ($skills as [$id, $title, $code, $catalogue, $tenant, $deleted]) {
            DB::table('s_users_skills')->insert(['id' => $id, 'title' => $title, 'skill_code' => $code, 'catalogue_skill_id' => $catalogue, 'sub_institute_id' => $tenant, 'deleted_at' => $deleted]);
        }

        foreach ([[301, 'Auditor', self::T, null], [302, 'Chemist', self::T, null], [303, 'Retired role', self::T, '2026-02-01 00:00:00'], [304, 'Nurse', self::T, null], [305, 'nurse', self::T, null], [401, 'Auditor', self::O, null]] as [$id, $name, $tenant, $deleted]) {
            DB::table('s_user_jobrole')->insert(['id' => $id, 'jobrole' => $name, 'sub_institute_id' => $tenant, 'deleted_at' => $deleted]);
        }

        // id, tenant, role id, role name, skill, code, type, level
        $rows = [
            [1, self::T, 301, 'Auditor', 'Auditing and Assurance Standards', 'ACC-AUD-4001-1.1', 'S', '3'],
            [2, self::T, 301, 'Auditor', 'Auditing and Assurance Standards', 'ACC-AUD-3001-1.1', 'S', '5'],   // the level-3 family variant: the SAME skill, higher level: collapses into row 1
            [3, self::T, 301, 'Auditor', 'Active Listening', '2.A.1.b', 'O', '6'],                              // the old scale's 6
            [4, self::T, 302, 'Chemist', 'Active Listening', '2.A.1.b', 'O', '2'],
            [5, self::T, null, 'Auditor', 'Own skill', 'OWN1', 'S', '4'],                                        // no role id: found by its unique live name
            [6, self::T, 303, 'Retired role', 'Own skill', 'OWN1', 'S', '3'],                                    // a retired role
            [7, self::T, 304, 'Nurse', 'Twin', null, 'S', '3'],                                                  // two skills called Twin
            [8, self::T, 301, 'Auditor', 'Missing skill', 'ZZZ', 'S', '3'],                                      // not in the library
            [9, self::T, 301, 'Auditor', 'Own skill', 'OWN1', 'S', 'Intermediate'],                              // a word
            [10, self::T, null, 'Nurse', 'Own skill', 'OWN1', 'S', '3'],                                         // two live roles called Nurse
            [11, self::T, 301, 'Auditor', 'No code skill', null, 'S', '1'],                                      // found by title
            [12, self::T, 302, 'Chemist', 'Auditing and Assurance Standards', 'ACC-AUD-4001-1.1', 'S', null],    // a blank level
            [13, self::T, 401, 'Auditor', 'Own skill', 'OWN1', 'S', '3'],                                        // another organisation's role id: never used
            [21, self::O, 401, 'Auditor', 'Auditing and Assurance Standards', 'ACC-AUD-4001-1.1', 'S', '4'],
            [22, self::O, 401, 'Auditor', 'Active Listening', '2.A.1.b', 'O', '3'],
            [23, self::O, 301, 'Auditor', 'Active Listening', '2.A.1.b', 'O', '3'],                              // THIS organisation's row names organisation T's role id: held
            [24, self::O, 401, 'Auditor', 'Own skill', 'OWN1', 'S', '3'],                                         // organisation O has no skill "Own skill": organisation T's is never used
        ];
        foreach ($rows as [$id, $tenant, $roleId, $role, $skill, $code, $type, $level]) {
            DB::table('s_user_skill_jobrole')->insert([
                'id' => $id, 'sub_institute_id' => $tenant, 'jobrole_id' => $roleId, 'jobrole' => $role, 'skill' => $skill, 'skill_code' => $code, 'type' => $type, 'proficiency_level' => $level,
                'sector' => 'Sector', 'track' => 'Track',
            ]);
        }
    }

}
