<?php

namespace Tests\Feature;

use App\Services\Competency\RoleSkillRequirementSource;
use App\Services\Competency\SkillLevelSource;
use App\Support\Competency\UsableRatings;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsSkillSourceWorld;
use Tests\TestCase;

/**
 * L1-C item 2: the ONE place the AI assistant's skill reports read "what level is this person at this skill?" and "what does this role need?".
 *
 * Levels: the engine's ratings of skill items (through the wrapper's item row, or a rating that names the skill itself), and the OLD matrix ONLY for a person and skill the engine has no usable
 * rating for. Requirements: `role_skill_reference`, a promoted row at the level HR set in `jobrole_competency_map`. Nothing of another organisation is ever read.
 */
class SkillLevelSourceTest extends TestCase
{
    use BuildsSkillSourceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        UsableRatings::forget();
        $this->buildSkillSourceTables();
        $this->skillSourceWorld();
    }

    /** @return array<string, string> "user|skill" => "level|source" */
    private function rows(int $tenant, bool $withMatrix = true): array
    {
        $out = [];
        foreach (SkillLevelSource::table('sm', $tenant, $withMatrix)->orderBy('sm.user_id')->orderBy('sm.skill_id')->get(['sm.user_id', 'sm.skill_id', 'sm.skill_level', 'sm.level_source']) as $row) {
            $out[$row->user_id . '|' . $row->skill_id] = $row->skill_level . '|' . $row->level_source;
        }

        return $out;
    }

    public function test_an_engine_rating_of_a_skill_item_is_read_as_that_skills_level(): void
    {
        $item = $this->skillItem(9001, 101);
        $this->engineRating(1, $item, 4);

        $this->assertSame(['1|101' => '4|engine'], $this->rows(self::T));
    }

    public function test_a_rating_that_names_the_skill_itself_is_read_too(): void
    {
        DB::table('competency_kasba_rating')->insert(['sub_institute_id' => self::T, 'user_id' => 2, 'kasba_item_id' => null, 'kasba_type' => 'skill', 'item_id' => 102, 'rating' => 3, 'source' => 'manual', 'rated_at' => '2026-12-01 10:00:00']);

        $this->assertSame(['2|102' => '3|engine'], $this->rows(self::T));
    }

    public function test_the_old_matrix_shows_only_where_the_engine_has_no_usable_rating(): void
    {
        $this->engineRating(1, $this->skillItem(9001, 101), 4);
        $this->matrixRow(1, 101, '2');   // same person and skill: the engine wins
        $this->matrixRow(1, 102, '3');   // the engine has nothing for this skill: the matrix shows
        $this->matrixRow(2, 101, '5');   // another person

        $this->assertSame(['1|101' => '4|engine', '1|102' => '3|legacy_matrix', '2|101' => '5|legacy_matrix'], $this->rows(self::T));
        $this->assertSame(['1|101' => '4|engine'], $this->rows(self::T, false), 'a caller can ask for the engine only');
    }

    public function test_a_rating_marked_as_test_data_does_not_count_and_the_matrix_row_returns(): void
    {
        $item = $this->skillItem(9001, 101);
        $this->engineRating(1, $item, 1, self::T, true);
        $this->matrixRow(1, 101, '3');

        $this->assertSame(['1|101' => '3|legacy_matrix'], $this->rows(self::T));
    }

    public function test_several_ratings_of_one_skill_give_one_row_with_the_highest_level(): void
    {
        $this->engineRating(1, $this->skillItem(9001, 101, self::T, 5001), 2);
        $this->engineRating(1, $this->skillItem(9002, 101, self::T, 5002), 4);

        $this->assertSame(['1|101' => '4|engine'], $this->rows(self::T));
    }

    public function test_nothing_of_another_organisation_is_read(): void
    {
        $this->engineRating(9, $this->skillItem(9501, 201, self::O), 5, self::O);
        $this->matrixRow(9, 201, '4', self::O);
        $this->engineRating(1, $this->skillItem(9001, 101), 3);

        $this->assertSame(['1|101' => '3|engine'], $this->rows(self::T));
        $this->assertSame(['9|201' => '5|engine'], $this->rows(self::O));
    }

    public function test_a_rating_of_a_skill_that_belongs_to_another_organisation_is_not_read(): void
    {
        // organisation T's item row points at organisation O's skill id: a data slip that must not leak O's skill into T's report
        $this->engineRating(1, $this->skillItem(9001, 201), 4);
        $this->matrixRow(2, 201, '3');

        $this->assertSame([], $this->rows(self::T));
    }

    public function test_matrix_rows_that_are_not_skills_or_are_deleted_or_unleveled_are_not_a_level(): void
    {
        $this->matrixRow(1, 101, '3', self::T, 'knowledge');
        $this->matrixRow(1, 102, '3', self::T, 'skill', '2026-01-01 00:00:00');
        $this->matrixRow(1, 103, '4', self::T, null);   // a NULL type is an old skill row: it counts

        $this->assertSame(['1|103' => '4|legacy_matrix'], $this->rows(self::T));
    }

    public function test_before_the_test_flag_exists_the_source_reads_exactly_as_before(): void
    {
        DB::statement('DROP TABLE competency_kasba_rating');
        \Illuminate\Support\Facades\Schema::create('competency_kasba_rating', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('kasba_type', 20)->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->unsignedTinyInteger('rating');
            $t->string('source', 32)->default('manual');
            $t->dateTime('rated_at')->nullable();
        });
        UsableRatings::forget();
        $this->engineRating(1, $this->skillItem(9001, 101), 4);

        $this->assertSame(['1|101' => '4|engine'], $this->rows(self::T));
    }

    public function test_levels_by_user_is_the_same_data_as_a_map_and_can_leave_the_matrix_out(): void
    {
        $this->engineRating(1, $this->skillItem(9001, 101), 4);
        $this->matrixRow(1, 102, '3');
        $this->matrixRow(2, 101, '2');

        $this->assertSame([1 => [101 => 4, 102 => 3], 2 => [101 => 2]], SkillLevelSource::levelsByUser(self::T, [1, 2]));
        $this->assertSame([1 => [101 => 4]], SkillLevelSource::levelsByUser(self::T, [1, 2], false));
        $this->assertSame([], SkillLevelSource::levelsByUser(self::T, [9]), 'a person of another organisation is not read');
    }

    public function test_the_derived_sql_can_be_embedded_in_a_hand_written_query(): void
    {
        $this->engineRating(1, $this->skillItem(9001, 101), 4);
        [$sql, $bindings] = SkillLevelSource::sql(self::T);
        $row = DB::selectOne('SELECT COUNT(*) AS c, AVG(sm.skill_level) AS a FROM (' . $sql . ') sm WHERE sm.user_id = ?', [...$bindings, 1]);

        $this->assertSame(1, (int) $row->c);
        $this->assertSame(4.0, (float) $row->a);
    }

    // ----- requirements

    public function test_a_role_needs_what_its_reference_rows_say(): void
    {
        $this->reference(301, 101, 4);
        $this->reference(301, 102, 2);
        $this->reference(302, 103, 3);
        $this->reference(401, 201, 5, self::O);

        $this->assertSame([301 => [101 => 4, 102 => 2]], RoleSkillRequirementSource::byRoleIds(self::T, [301]));
        $this->assertSame([301 => [101 => 4, 102 => 2], 302 => [103 => 3]], RoleSkillRequirementSource::byRoleIds(self::T, [301, 302, 401]), 'a role id of another organisation reads nothing');
    }

    public function test_a_promoted_reference_takes_the_level_hr_set(): void
    {
        $this->reference(301, 101, 3, self::T, 5555);
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => self::T, 'jobrole_id' => 301, 'competency_id' => 5555, 'required_proficiency' => 5]);
        // the same competency promoted for ANOTHER role must not leak its level
        $this->reference(302, 101, 2, self::T, 5555);
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => self::T, 'jobrole_id' => 302, 'competency_id' => 5555, 'required_proficiency' => 4]);

        $this->assertSame([301 => [101 => 5], 302 => [101 => 4]], RoleSkillRequirementSource::byRoleIds(self::T, [301, 302]));
    }

    public function test_the_skills_of_a_role_by_name_come_from_the_reference_with_title_and_level(): void
    {
        $this->reference(301, 101, 4);
        $this->reference(301, 102, 2);
        $this->reference(401, 201, 5, self::O);

        $rows = RoleSkillRequirementSource::skillsOfRoleName(self::T, 'Auditor');

        $this->assertSame([['skill_id' => 102, 'skill' => 'Active listening', 'proficiency_level' => 2, 'category' => 'Core'], ['skill_id' => 101, 'skill' => 'Audit standards', 'proficiency_level' => 4, 'category' => 'Core']],
            array_map(fn ($r) => array_intersect_key($r, array_flip(['skill_id', 'skill', 'proficiency_level', 'category'])), $rows ?? []));
        $this->assertNull(RoleSkillRequirementSource::skillsOfRoleName(self::T, 'Planner'), 'a role with no reference rows answers null so the caller can use the old table as a labelled fallback');
    }

    public function test_the_skills_of_a_role_by_id_for_the_person_list(): void
    {
        $this->reference(301, 101, 4);
        $this->reference(301, 104, 1);

        $this->assertSame([101, 104], array_column(RoleSkillRequirementSource::skillsOfRoleId(self::T, 301) ?? [], 'id'));
        $this->assertNull(RoleSkillRequirementSource::skillsOfRoleId(self::T, 302));
        $this->assertNull(RoleSkillRequirementSource::skillsOfRoleId(self::O, 301), 'another organisation reads nothing of this role');
    }

    public function test_without_the_reference_table_every_answer_is_null_so_the_old_path_runs(): void
    {
        DB::statement('DROP TABLE role_skill_reference');

        $this->assertFalse(RoleSkillRequirementSource::available());
        $this->assertNull(RoleSkillRequirementSource::skillsOfRoleName(self::T, 'Auditor'));
        $this->assertNull(RoleSkillRequirementSource::skillsOfRoleId(self::T, 301));
        $this->assertSame([], RoleSkillRequirementSource::byRoleIds(self::T, [301]));
    }
}
