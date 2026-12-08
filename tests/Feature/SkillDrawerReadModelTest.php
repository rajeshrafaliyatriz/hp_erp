<?php

namespace Tests\Feature;

use App\Http\Controllers\libraries\skillLibraryController;
use App\Support\Competency\UsableRatings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsSkillSourceWorld;
use Tests\TestCase;

/**
 * L1-C item 4: the skill drawer (GET skill_library/{id}/edit) reads the migrated role-skill reference for "mapped roles" and the engine's level text (`competency_proficiency_levels` of the
 * skill's own one-item competency, SKILL-<id>) for the proficiency levels. The old text stays as a labelled fallback for what the migration did not carry. Every row keeps its old keys and gains `source`.
 *
 * Skill 101 "Audit standards" of organisation T: referenced by role 301 (Auditor, level 4, the old row 5001 carries sector, track and the role's descriptor) and role 302 (Planner, level 2, no old row);
 * a third old row (5003) for a role the migration could not resolve is held back; 5004 repeats 5001 and was collapsed into it.
 */
class SkillDrawerReadModelTest extends TestCase
{
    use BuildsSkillSourceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        UsableRatings::forget();
        $this->buildSkillSourceTables();
        $this->skillSourceWorld();
        Schema::table('tbluser', function ($t) {
            $t->string('middle_name')->nullable();
        });
        Schema::table('s_user_jobrole', function ($t) {
            $t->string('description')->nullable();
            $t->string('jobrole_category')->nullable();
        });
        Schema::table('s_user_skill_jobrole', function ($t) {
            $t->string('sector')->nullable();
            $t->string('track')->nullable();
        });
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code')->nullable();
            $t->string('name')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency_proficiency_levels', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('level');
            $t->text('descriptor')->nullable();
            $t->text('indicators')->nullable();
        });

        DB::table('s_user_jobrole')->where('id', 301)->update(['description' => 'Leads audits', 'jobrole_category' => 'Assurance']);
        DB::table('s_user_skill_jobrole')->insert([
            ['id' => 5001, 'jobrole' => 'Auditor', 'skill' => 'Audit standards', 'proficiency_level' => '4', 'proficiency_description' => 'Leads engagements', 'sector' => 'Accounting', 'track' => 'Audit', 'sub_institute_id' => self::T, 'jobrole_id' => 301],
            ['id' => 5003, 'jobrole' => 'Retired role', 'skill' => 'Audit standards', 'proficiency_level' => '3', 'proficiency_description' => 'Held back', 'sector' => 'Accounting', 'track' => 'Audit', 'sub_institute_id' => self::T, 'jobrole_id' => null],
            ['id' => 5004, 'jobrole' => 'Auditor', 'skill' => 'Audit standards', 'proficiency_level' => '3', 'proficiency_description' => null, 'sector' => 'Accounting', 'track' => 'Audit', 'sub_institute_id' => self::T, 'jobrole_id' => 301],
            ['id' => 5009, 'jobrole' => 'Auditor', 'skill' => 'Audit standards', 'proficiency_level' => '5', 'proficiency_description' => 'Another organisation', 'sector' => 'X', 'track' => 'Y', 'sub_institute_id' => self::O, 'jobrole_id' => 401],
        ]);
        $first = $this->reference(301, 101, 4, self::T, null, 5001);
        $this->reference(302, 101, 2, self::T);
        $this->mapRow(5003, null, self::T, 'role_unresolved');
        $this->mapRow(5004, $first, self::T);
        DB::table('s_skill_knowledge_ability')->insert([
            ['skill_id' => 101, 'proficiency_level' => '2', 'classification' => 'knowledge', 'classification_item' => 'Old level 2 text', 'sub_institute_id' => self::T],
            ['skill_id' => 101, 'proficiency_level' => '4', 'classification' => 'knowledge', 'classification_item' => 'Old level 4 text', 'sub_institute_id' => self::T],
            ['skill_id' => 101, 'proficiency_level' => '6', 'classification' => 'knowledge', 'classification_item' => 'Old level 6 text', 'sub_institute_id' => self::T],
        ]);
    }

    private function drawer(): object
    {
        return new class extends skillLibraryController {
            public function roles(Request $request, int $skillId, ?string $skillName): array
            {
                return $this->mappedRolesOfSkill($request, $skillId, $skillName);
            }

            public function levels(Request $request, int $skillId): array
            {
                return $this->proficiencyLevelRows($request, $skillId);
            }
        };
    }

    private function asking(int $tenant): Request
    {
        return Request::create('/skill_library/101/edit', 'GET', ['sub_institute_id' => $tenant, 'formType' => 'user']);
    }

    public function test_the_mapped_roles_come_from_the_reference_then_the_held_old_rows_each_labelled(): void
    {
        $roles = $this->drawer()->roles($this->asking(self::T), 101, 'Audit standards');

        $this->assertSame(['Auditor', 'Planner', 'Retired role'], array_column($roles, 'jobrole'), 'the collapsed duplicate 5004 does not show twice; the held row still does');
        $this->assertSame(['reference', 'reference', 'legacy'], array_column($roles, 'source'));

        $auditor = $roles[0];
        $this->assertSame(5001, $auditor['id'], 'the old row\'s key is kept when there is one');
        $this->assertSame('4', $auditor['proficiency_level']);
        $this->assertSame('Leads engagements', $auditor['proficiency_description']);
        $this->assertSame('Accounting', $auditor['sector']);
        $this->assertSame('Audit', $auditor['track']);
        $this->assertSame('Leads audits', $auditor['description'], 'the role\'s own description and category');
        $this->assertSame('Assurance', $auditor['jobrole_category']);
        $this->assertSame('Audit standards', $auditor['skill']);
        $this->assertSame(101, $auditor['skill_id']);

        $planner = $roles[1];
        $this->assertSame('2', $planner['proficiency_level']);
        $this->assertNull($planner['proficiency_description']);
    }

    public function test_a_promoted_reference_shows_the_level_hr_set_and_another_organisation_is_never_read(): void
    {
        DB::table('role_skill_reference')->where('jobrole_id', 301)->update(['competency_id' => 9100]);
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => self::T, 'jobrole_id' => 301, 'competency_id' => 9100, 'required_proficiency' => 5]);

        $roles = $this->drawer()->roles($this->asking(self::T), 101, 'Audit standards');
        $this->assertSame('5', $roles[0]['proficiency_level']);

        // organisation O asking about the same skill id and name reads nothing of T's references and only its own old row
        $others = $this->drawer()->roles($this->asking(self::O), 101, 'Audit standards');
        $this->assertSame(['Auditor'], array_column($others, 'jobrole'));
        $this->assertSame(['legacy'], array_column($others, 'source'));
        $this->assertSame([5009], array_column($others, 'id'));
    }

    public function test_the_levels_come_from_the_skills_own_competency_and_the_old_text_fills_the_rest(): void
    {
        $wrapper = (int) DB::table('competency')->insertGetId(['sub_institute_id' => self::T, 'code' => 'SKILL-101', 'name' => 'Audit standards']);
        $this->skillItem(9001, 101, self::T, $wrapper);
        DB::table('competency_proficiency_levels')->insert([
            ['sub_institute_id' => self::T, 'competency_id' => $wrapper, 'level' => 3, 'descriptor' => 'Engine level 3', 'indicators' => 'Knowledge: a'],
            ['sub_institute_id' => self::T, 'competency_id' => $wrapper, 'level' => 4, 'descriptor' => 'Engine level 4', 'indicators' => 'Knowledge: b'],
        ]);

        $levels = $this->drawer()->levels($this->asking(self::T), 101);

        $this->assertSame(['2', '3', '4', '6'], array_column($levels, 'proficiency_level'));
        $this->assertSame(['legacy', 'engine', 'engine', 'legacy'], array_column($levels, 'source'));
        $this->assertSame('Engine level 4', $levels[2]['proficiency_description'], 'the engine\'s text for a level wins over the old text of the same level');
        $this->assertSame('Engine level 4', $levels[2]['description']);
        $this->assertSame('Knowledge: b', $levels[2]['indicators']);
    }

    public function test_a_skill_with_no_wrapper_keeps_its_old_levels_unchanged_but_labelled(): void
    {
        $levels = $this->drawer()->levels($this->asking(self::T), 101);

        $this->assertSame(['2', '4', '6'], array_column($levels, 'proficiency_level'));
        $this->assertSame(['legacy', 'legacy', 'legacy'], array_column($levels, 'source'));
    }

    public function test_a_wrapper_of_another_organisation_or_a_deleted_one_or_one_that_holds_other_items_is_never_used(): void
    {
        // organisation O's competency of the same code
        $foreign = (int) DB::table('competency')->insertGetId(['sub_institute_id' => self::O, 'code' => 'SKILL-101', 'name' => 'x']);
        $this->skillItem(9501, 101, self::O, $foreign);
        DB::table('competency_proficiency_levels')->insert(['sub_institute_id' => self::O, 'competency_id' => $foreign, 'level' => 3, 'descriptor' => 'Foreign text']);
        // a deleted wrapper of T
        $deleted = (int) DB::table('competency')->insertGetId(['sub_institute_id' => self::T, 'code' => 'SKILL-101', 'name' => 'x', 'deleted_at' => '2026-01-01 00:00:00']);
        $this->skillItem(9002, 101, self::T, $deleted);
        DB::table('competency_proficiency_levels')->insert(['sub_institute_id' => self::T, 'competency_id' => $deleted, 'level' => 3, 'descriptor' => 'Deleted text']);

        // a live competency of that code that holds the skill AMONG OTHER items: it describes the bundle, not the skill
        $bundle = (int) DB::table('competency')->insertGetId(['sub_institute_id' => self::T, 'code' => 'SKILL-101', 'name' => 'Bundle']);
        $this->skillItem(9003, 101, self::T, $bundle);
        $this->skillItem(9004, 102, self::T, $bundle);
        DB::table('competency_proficiency_levels')->insert(['sub_institute_id' => self::T, 'competency_id' => $bundle, 'level' => 3, 'descriptor' => 'Bundle text']);

        $levels = $this->drawer()->levels($this->asking(self::T), 101);

        $this->assertSame(['2', '4', '6'], array_column($levels, 'proficiency_level'), 'no engine level appears');
        $this->assertNotContains('Foreign text', array_column($levels, 'proficiency_description'));
        $this->assertNotContains('Bundle text', array_column($levels, 'proficiency_description'));
    }

    public function test_without_the_reference_table_the_old_rows_answer_all_labelled_legacy(): void
    {
        DB::statement('DROP TABLE role_skill_reference');

        $roles = $this->drawer()->roles($this->asking(self::T), 101, 'Audit standards');

        $this->assertSame(['legacy', 'legacy', 'legacy'], array_column($roles, 'source'));
        $this->assertCount(3, $roles);
    }
}
