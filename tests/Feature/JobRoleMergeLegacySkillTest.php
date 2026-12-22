<?php

namespace Tests\Feature;

use App\Services\Org\JobRoleMergeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * L1 THE LEGACY SKILL MIGRATION, track L1-A, step L5: a job role merge moves the role-skill REFERENCES with it (7 Dec 2026).
 *
 * `role_skill_reference` (the old role-skill rows as a non-enforcing reference) is keyed by (organisation, role, skill): UNIQUE. A merge that simply re-pointed the loser's rows would throw SQLSTATE 23000 and
 * roll the whole merge back the moment both roles hold the same skill - a merge that works today would stop working once the table has rows. So:
 *  - a reference only the retired role holds moves to the survivor (the blanket re-point), and the map row that explains it still points at it;
 *  - a skill BOTH hold collapses: the survivor keeps the higher level, takes the competency a person promoted it to if it has none, the loser's row goes and the map rows that pointed at it follow;
 *  - another organisation's references are never touched; the preview counts the references before anyone confirms.
 * `legacy_skill_map` itself has no role column, so it needs no entry in the list.
 * The service tests its columns through information_schema, which sqlite does not have: the test subclass answers that one question from the schema builder.
 */
class JobRoleMergeLegacySkillTest extends TestCase
{
    private const T = 8811;

    private const O = 8812;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->string('allocated_standards')->nullable();
        });
        $real = database_path('migrations/2027_01_10_092000_create_legacy_skill_map_tables.php');
        (require (is_file($real) ? $real : base_path('Docs/capability-intelligence/tracks/2026-12-05/L1A-legacy-map/migration-draft/2027_01_10_092000_create_legacy_skill_map_tables.php')))->up();

        DB::table('s_user_jobrole')->insert([
            ['id' => 1, 'jobrole' => 'Auditor', 'department_id' => 1, 'status' => 'Active', 'sub_institute_id' => self::T],
            ['id' => 2, 'jobrole' => 'Senior Auditor', 'department_id' => 1, 'status' => 'Active', 'sub_institute_id' => self::T],
            ['id' => 3, 'jobrole' => 'Auditor', 'department_id' => 1, 'status' => 'Active', 'sub_institute_id' => self::O],
        ]);
    }

    private function service(): JobRoleMergeService
    {
        return new class extends JobRoleMergeService {
            protected function hasColumn($db, string $table, string $column): bool
            {
                return Schema::hasColumn($table, $column);
            }
        };
    }

    private function reference(int $tenant, int $role, int $skill, int $level, ?int $competency = null): int
    {
        return (int) DB::table('role_skill_reference')->insertGetId([
            'sub_institute_id' => $tenant, 'jobrole_id' => $role, 'skill_item_id' => $skill, 'required_level' => $level, 'competency_id' => $competency, 'run_id' => 'r1',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function map(int $tenant, int $legacyId, int $referenceId): int
    {
        return (int) DB::table('legacy_skill_map')->insertGetId([
            'sub_institute_id' => $tenant, 'entity' => 'role_skill', 'legacy_table' => 's_user_skill_jobrole', 'legacy_id' => $legacyId, 'new_table' => 'role_skill_reference', 'new_id' => $referenceId,
            'run_id' => 'r1', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_a_merge_moves_the_references_collapses_a_shared_skill_to_the_higher_level_and_never_touches_another_organisation(): void
    {
        $lostShared = $this->reference(self::T, 1, 10, 3);                // the retired role's reference for skill 10, level 3
        $lostOnly = $this->reference(self::T, 1, 11, 2);                  // only the retired role holds skill 11
        $keptShared = $this->reference(self::T, 2, 10, 4);                // the survivor holds skill 10 at level 4
        $keptPromoted = $this->reference(self::T, 2, 12, 1, 77);          // a person promoted this one to competency 77
        $other = $this->reference(self::O, 3, 10, 2);                     // another organisation's role with the same skill
        $m1 = $this->map(self::T, 101, $lostShared);
        $m2 = $this->map(self::T, 102, $lostOnly);
        $m3 = $this->map(self::T, 103, $keptShared);
        $mo = $this->map(self::O, 201, $other);

        $impact = $this->service()->impact(1, 2, self::T);
        $this->assertContains(['label' => 'skill references (not enforced)', 'count' => 2], $impact['breakdown'], 'the preview counts the references before anyone confirms');

        $result = $this->service()->merge(1, 2, self::T, null, null, false);

        $this->assertSame(1, $result['moved']['role_skill_reference'] ?? 0, 'one reference moved; the shared one was settled first, not re-pointed');
        $this->assertSame(1, $result['references_folded']);

        $rows = DB::table('role_skill_reference')->where('sub_institute_id', self::T)->orderBy('skill_item_id')->get()->keyBy('skill_item_id');
        $this->assertSame([10, 11, 12], $rows->keys()->map(fn ($k) => (int) $k)->all(), 'no reference lost, none duplicated');
        $this->assertSame([2, 2, 2], $rows->pluck('jobrole_id')->map(fn ($v) => (int) $v)->all(), 'all of them now belong to the surviving role');
        $this->assertSame(4, (int) $rows[10]->required_level, 'the higher level survives: 4, not the retired role\'s 3');
        $this->assertSame($keptShared, (int) $rows[10]->id);
        $this->assertSame($lostOnly, (int) $rows[11]->id, 'the reference only the retired role had moved as it was');
        $this->assertSame(77, (int) $rows[12]->competency_id, 'what a person promoted stays promoted');
        $this->assertNull(DB::table('role_skill_reference')->where('id', $lostShared)->first(), 'the loser\'s row of the shared skill is gone');

        $this->assertSame($keptShared, (int) DB::table('legacy_skill_map')->where('id', $m1)->value('new_id'), 'the map row that pointed at the loser follows to the survivor');
        $this->assertSame($lostOnly, (int) DB::table('legacy_skill_map')->where('id', $m2)->value('new_id'));
        $this->assertSame($keptShared, (int) DB::table('legacy_skill_map')->where('id', $m3)->value('new_id'));
        $this->assertSame(4, DB::table('legacy_skill_map')->count(), 'no map row lost');

        $stay = DB::table('role_skill_reference')->where('id', $other)->first();
        $this->assertSame([3, 10, 2], [(int) $stay->jobrole_id, (int) $stay->skill_item_id, (int) $stay->required_level], 'another organisation\'s reference is as it was');
        $this->assertSame($other, (int) DB::table('legacy_skill_map')->where('id', $mo)->value('new_id'));
    }

    public function test_the_survivor_is_raised_to_the_retired_roles_higher_level_and_takes_its_promotion_when_it_has_none(): void
    {
        $survivor = $this->reference(self::T, 2, 10, 2);                  // not promoted, level 2
        $loser = $this->reference(self::T, 1, 10, 5, 55);                 // level 5, promoted to competency 55
        $m = $this->map(self::T, 101, $loser);

        $result = $this->service()->merge(1, 2, self::T, null, null, false);

        $this->assertSame(1, $result['references_folded']);
        $row = DB::table('role_skill_reference')->where('sub_institute_id', self::T)->get();
        $this->assertCount(1, $row);
        $this->assertSame([$survivor, 5, 55], [(int) $row[0]->id, (int) $row[0]->required_level, (int) $row[0]->competency_id], 'level 5 and the promotion survive on the one row');
        $this->assertSame($survivor, (int) DB::table('legacy_skill_map')->where('id', $m)->value('new_id'));
    }
}
