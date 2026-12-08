<?php

namespace Tests\Feature;

use App\Http\Controllers\user\tbluserController;
use App\Support\Competency\UsableRatings;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsSkillSourceWorld;
use Tests\TestCase;

/**
 * L1-C item 3: the Directory "Jobrole Skill" tab reads the migrated role-skill reference; the old role-skill text is a LABELLED fallback for what the migration held back (or for a database
 * where it has not run). Every row keeps the keys the tab already reads and gains one: `source` ('reference' or 'legacy').
 *
 * The world: role 301 (Auditor) of organisation T has three old rows. 5001 -> reference "Audit standards" at 4 (the old row carries the role's own descriptor); 5002 -> reference "Active listening" at 2;
 * 5003 names a skill the library does not hold (held back); 5004 repeats 5001 and was collapsed into it (it must not show twice).
 */
class DirectoryJobroleSkillTabTest extends TestCase
{
    use BuildsSkillSourceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        UsableRatings::forget();
    }

    private function migratedWorld(): void
    {
        $this->buildSkillSourceTables();
        $this->skillSourceWorld();
        $old = [
            [5001, 'Auditor', 'Audit standards', '4', 'Audit at level 4 means leading engagements', 'S', 'ACC-AUD-4001-1.1', 301],
            [5002, 'Auditor', 'Active listening', '2', null, 'O', '2.A.1.b', 301],
            [5003, 'Auditor', 'Mystery skill', '3', 'Held back', null, null, 301],
            [5004, 'Auditor', 'Audit standards', '3', null, 'S', 'ACC-AUD-4001-1.1', 301],
            [5005, 'Auditor', 'Other org skill', '3', null, null, null, 401],
        ];
        foreach ($old as [$id, $role, $skill, $level, $description, $type, $code, $roleId]) {
            DB::table('s_user_skill_jobrole')->insert([
                'id' => $id, 'jobrole' => $role, 'skill' => $skill, 'proficiency_level' => $level, 'proficiency_description' => $description, 'type' => $type, 'skill_code' => $code,
                'sub_institute_id' => $roleId === 401 ? self::O : self::T, 'jobrole_id' => $roleId, 'skill_id' => null,
            ]);
        }
        $this->reference(301, 101, 4, self::T, null, 5001, 'S', 'ACC-AUD-4001-1.1');
        $this->reference(301, 102, 2, self::T, null, 5002, 'O', '2.A.1.b');
        $this->mapRow(5003, null, self::T, 'skill_not_in_library');
        $this->mapRow(5004, (int) DB::table('role_skill_reference')->where('legacy_row_id', 5001)->value('id'), self::T);
        DB::table('s_skill_knowledge_ability')->insert([
            ['skill_id' => 101, 'proficiency_level' => '4', 'classification' => 'knowledge', 'classification_item' => 'Knows the auditing standards', 'sub_institute_id' => self::T],
            ['skill_id' => 101, 'proficiency_level' => '4', 'classification' => 'ability', 'classification_item' => 'Plans an audit', 'sub_institute_id' => self::T],
            ['skill_id' => 101, 'proficiency_level' => '2', 'classification' => 'knowledge', 'classification_item' => 'A level 2 statement', 'sub_institute_id' => self::T],
            ['skill_id' => 101, 'proficiency_level' => '4', 'classification' => 'behaviour', 'classification_item' => 'Challenges a client', 'sub_institute_id' => self::T],
            ['skill_id' => 101, 'proficiency_level' => '5', 'classification' => 'behaviour', 'classification_item' => 'Coaches others', 'sub_institute_id' => self::T],
        ]);
    }

    private function tab(): object
    {
        return new class extends tbluserController {
            public function tabRows(int $tenant, int $user): array
            {
                return $this->jobRoleSkills($tenant, $user);
            }

            public function editLists(int $tenant, int $role, array $rated): array
            {
                return $this->roleReferenceLists($tenant, $role, $rated);
            }
        };
    }

    public function test_the_tab_lists_the_reference_rows_then_what_the_migration_held_back_each_labelled(): void
    {
        $this->migratedWorld();

        $rows = $this->tab()->tabRows(self::T, 1);

        $this->assertSame(['Active listening', 'Audit standards', 'Mystery skill'], array_column($rows, 'skill'), 'the collapsed duplicate 5004 does not show twice; the held row still shows');
        $this->assertSame(['reference', 'reference', 'legacy'], array_column($rows, 'source'));

        $audit = $rows[1];
        $this->assertSame(5001, $audit['jobrole_skill_id'], 'the key of the old row is kept so a tick saved against it still lines up');
        $this->assertSame('Auditor', $audit['jobrole']);
        $this->assertSame(101, $audit['skill_id'], 'the skill is now found by KEY: skill_id was 0 on live for every old row');
        $this->assertSame('Audit standards', $audit['title']);
        $this->assertSame('Core', $audit['category']);
        $this->assertSame('4', $audit['proficiency_level']);
        $this->assertSame('Audit at level 4 means leading engagements', $audit['description'], 'the role\'s own descriptor still wins');
        $this->assertSame('S', $audit['skill_type']);
        $this->assertSame('ACC-AUD-4001-1.1', $audit['skill_code']);
        $this->assertSame(['Knows the auditing standards'], $audit['knowledge'], 'only the level-4 statements');
        $this->assertSame(['Plans an audit'], $audit['ability']);
        $this->assertSame(['Challenges a client'], $audit['behaviour'], 'this tab binds all four lists to the skill level');

        $held = $rows[2];
        $this->assertSame(0, $held['skill_id']);
        $this->assertSame('Held back', $held['description']);
        $this->assertSame('3', $held['proficiency_level']);
    }

    public function test_the_tab_shows_a_promoted_row_at_the_level_hr_set(): void
    {
        $this->migratedWorld();
        DB::table('role_skill_reference')->where('legacy_row_id', 5001)->update(['competency_id' => 7777]);
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => self::T, 'jobrole_id' => 301, 'competency_id' => 7777, 'required_proficiency' => 5]);

        $rows = $this->tab()->tabRows(self::T, 1);

        $this->assertSame('5', $rows[1]['proficiency_level']);
    }

    public function test_the_tab_never_shows_another_organisations_rows(): void
    {
        $this->migratedWorld();
        $this->reference(401, 201, 5, self::O, null, 5005);
        // a data slip: organisation T's role points at organisation O's skill id
        $this->reference(301, 201, 3, self::T);

        $this->assertSame(['Other org skill'], array_column($this->tab()->tabRows(self::O, 9), 'skill'), 'organisation O reads its own role');
        $this->assertNotContains('Other org skill', array_column($this->tab()->tabRows(self::T, 1), 'skill'));
        $this->assertSame([], $this->tab()->tabRows(self::T, 9), 'a person of another organisation is not reached through this organisation');
        $this->assertSame([], $this->tab()->editLists(self::T, 401, []) ['skills'], 'a role of another organisation reads nothing');
    }

    public function test_before_the_migration_the_tab_reads_the_old_rows_all_labelled_legacy(): void
    {
        $this->buildSkillSourceTables(true, false);
        $this->skillSourceWorld();
        DB::table('s_user_skill_jobrole')->insert([
            ['id' => 6001, 'jobrole' => 'Auditor', 'skill' => 'Audit standards', 'proficiency_level' => '4', 'sub_institute_id' => self::T, 'jobrole_id' => 301],
            ['id' => 6002, 'jobrole' => 'Auditor', 'skill' => 'Active listening', 'proficiency_level' => '2', 'sub_institute_id' => self::T, 'jobrole_id' => 301],
        ]);

        $rows = $this->tab()->tabRows(self::T, 1);

        $this->assertSame(['Active listening', 'Audit standards'], array_column($rows, 'skill'));
        $this->assertSame(['legacy', 'legacy'], array_column($rows, 'source'));
        $this->assertSame([6002, 6001], array_column($rows, 'jobrole_skill_id'));
    }

    public function test_the_edit_lists_add_the_reference_rows_in_the_shapes_the_form_reads(): void
    {
        $this->migratedWorld();

        $lists = $this->tab()->editLists(self::T, 301, []);

        $this->assertSame([5001, 5002, 5004], $lists['covered'], 'the old rows the reference already stands for (including the collapsed one): the legacy lists leave them out');
        $this->assertSame(['Active listening', 'Audit standards'], array_column($lists['skills'], 'title'));
        $this->assertSame(['Challenges a client', 'Coaches others'], array_column($lists['skills'][1]['behaviour'], 'item'), 'behaviour and attitude of the edit lists are not level bound');
        $this->assertSame(['Challenges a client', 'Coaches others'], $lists['jobroleSkills'][1]->behaviour);
        $this->assertSame(['Active listening', 'Audit standards'], array_map(fn ($o) => $o->title, $lists['jobroleSkills']));
        $audit = $lists['skills'][1];
        $this->assertSame([['id' => (int) DB::table('s_skill_knowledge_ability')->where('classification', 'knowledge')->where('proficiency_level', '4')->value('id'), 'item' => 'Knows the auditing standards']], $audit['knowledge'], 'the `skills` list keeps id AND label, as the tab needs a stable identity to confirm against');
        $plain = $lists['jobroleSkills'][1];
        $this->assertSame(['Knows the auditing standards'], $plain->knowledge, 'the `jobroleSkills` list keeps plain labels');
        $this->assertSame(2, $lists['total']);

        $rated = $this->tab()->editLists(self::T, 301, [101]);
        $this->assertSame(['Active listening'], array_column($rated['skills'], 'title'), 'a skill the person is already rated on leaves the "still to rate" list');
        $this->assertSame(2, count($rated['jobroleSkills']), 'the full role list keeps every skill');
    }

    public function test_the_edit_lists_are_empty_and_cover_nothing_before_the_migration(): void
    {
        $this->buildSkillSourceTables(true, false);
        $this->skillSourceWorld();

        $this->assertSame(['covered' => [], 'skills' => [], 'jobroleSkills' => [], 'total' => 0], $this->tab()->editLists(self::T, 301, []));
    }
}
