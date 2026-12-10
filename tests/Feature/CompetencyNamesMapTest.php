<?php

namespace Tests\Feature;

use App\Services\Competency\LegacySkillMap;
use App\Support\Competency\CompetencyNames;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * L1, track L1-B, step M8 (7 Dec 2026): a saved "competency id" that is really a SKILL id (the skill-era rows: tenant 1 holds 972) also resolves to the WRAPPER competency the migration made for that
 * skill, through the legacy skill map, as a third lookup. NO DATA IS REWRITTEN: the saved number stays what it is.
 *
 * What does NOT change, and is pinned so it cannot drift: the name, the source ('skill') and the category columns of such an id are exactly what QF3 made them (the plan engines read `source` to decide
 * that a plan holding a skill-era id has no engine verdict, and a wrapper must not turn it into one by a side door); only a new optional key `wrapper_competency_id` is added. It is filled only from a
 * map row of THIS organisation that points at a live competency of THIS organisation; a held map row, another organisation's row or a competency that is gone answer null. Without the map tables the
 * lookup is the one it always was.
 */
class CompetencyNamesMapTest extends TestCase
{
    private const T = 8821;

    private const O = 8822;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('competency_type')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('s_users_skills', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title');
            $t->string('category')->nullable();
            $t->string('sub_category')->nullable();
            $t->string('competency_type')->nullable();
        });
        (require base_path('database/migrations/' . LegacySkillMap::MIGRATION . '.php'))->up();

        // skill-era numbers of organisation T: 31 (a skill with a wrapper), 32 (a skill with no wrapper), 33 (held map row), 34 (the map points at a deleted competency), 35 (the map row is ANOTHER organisation's)
        foreach ([31 => 'Cyber Security', 32 => 'Cloud Basics', 33 => 'Held skill', 34 => 'Gone wrapper skill', 35 => 'Foreign map skill'] as $id => $title) {
            DB::table('s_users_skills')->insert(['id' => $id, 'sub_institute_id' => self::T, 'title' => $title, 'category' => 'Core']);
        }
        DB::table('competency')->insert(['id' => 900, 'sub_institute_id' => self::T, 'name' => 'Cyber Security', 'competency_type' => 'migrated', 'created_at' => '2026-08-11 08:22:26']);
        DB::table('competency')->insert(['id' => 901, 'sub_institute_id' => self::T, 'name' => 'Gone wrapper skill', 'competency_type' => 'migrated', 'created_at' => '2026-08-11 08:22:26', 'deleted_at' => '2026-09-01 00:00:00']);
        DB::table('competency')->insert(['id' => 902, 'sub_institute_id' => self::O, 'name' => 'Other organisation wrapper', 'competency_type' => 'migrated', 'created_at' => '2026-08-11 08:22:26']);

        $row = fn (int $tenant, int $skill, ?int $newId, ?string $reason) => DB::table('legacy_skill_map')->insert([
            'sub_institute_id' => $tenant, 'entity' => 'skill_competency', 'legacy_table' => 's_users_skills', 'legacy_id' => $skill, 'new_table' => $newId === null ? null : 'competency', 'new_id' => $newId,
            'skip_reason' => $reason, 'run_id' => 'run-test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row(self::T, 31, 900, null);
        $row(self::T, 33, null, 'wrapper_archived');
        $row(self::T, 34, 901, null);
        $row(self::O, 35, 900, null);   // organisation O's map row for the same skill number: not T's
        $row(self::T, 36, 902, null);   // a skill number that does not exist in T whose map row points at ANOTHER organisation's competency
    }

    public function test_a_skill_era_id_also_resolves_to_its_wrapper_but_keeps_its_name_and_source(): void
    {
        $r = CompetencyNames::lookupMany(self::T, [0 => ['id' => 31, 'saved_at' => '2026-04-05 11:42:17']])[0];

        $this->assertSame('Cyber Security', $r['name']);
        $this->assertSame(CompetencyNames::FROM_SKILL, $r['source'], 'the plan engines read this: a wrapper must not turn a skill-era plan into a competency plan');
        $this->assertSame('Core', $r['category']);
        $this->assertSame(900, $r['wrapper_competency_id']);
    }

    public function test_every_other_case_answers_null_and_the_old_answers_are_unchanged(): void
    {
        $found = CompetencyNames::lookupMany(self::T, [
            'no-map' => ['id' => 32], 'held' => ['id' => 33], 'gone' => ['id' => 34], 'foreign' => ['id' => 35],
            'competency' => ['id' => 900], 'unknown' => ['id' => 99], 'null' => ['id' => null],
        ]);

        foreach (['no-map', 'held', 'gone', 'foreign'] as $key) {
            $this->assertNull($found[$key]['wrapper_competency_id'], $key);
            $this->assertSame(CompetencyNames::FROM_SKILL, $found[$key]['source'], $key);
        }
        $this->assertSame('Cloud Basics', $found['no-map']['name']);
        $this->assertSame(CompetencyNames::FROM_COMPETENCY, $found['competency']['source']);
        $this->assertNull($found['competency']['wrapper_competency_id'], 'a number that already is a competency has no wrapper to find');
        $this->assertSame('Unknown competency (id 99)', $found['unknown']['name']);
        $this->assertNull($found['unknown']['wrapper_competency_id']);
        $this->assertNull($found['null']['wrapper_competency_id']);
    }

    public function test_a_map_row_that_points_at_another_organisations_competency_is_never_followed(): void
    {
        // organisation O has a skill 37 and a map row for it that (wrongly) names competency 900, which belongs to T: O must get null, and T must not see O's skill at all
        DB::table('s_users_skills')->insert(['id' => 37, 'sub_institute_id' => self::O, 'title' => 'O skill']);
        DB::table('legacy_skill_map')->insert([
            'sub_institute_id' => self::O, 'entity' => 'skill_competency', 'legacy_table' => 's_users_skills', 'legacy_id' => 37, 'new_table' => 'competency', 'new_id' => 900,
            'run_id' => 'run-test', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $inO = CompetencyNames::lookupMany(self::O, [0 => ['id' => 37]])[0];
        $this->assertSame(['O skill', null], [$inO['name'], $inO['wrapper_competency_id']]);

        $inT = CompetencyNames::lookupMany(self::T, [0 => ['id' => 37]])[0];
        $this->assertSame('Unknown competency (id 37)', $inT['name']);
        $this->assertNull($inT['wrapper_competency_id']);
    }

    public function test_without_the_map_tables_the_lookup_is_the_one_it_always_was(): void
    {
        Schema::drop('role_skill_reference');
        Schema::drop('legacy_skill_map');

        $r = CompetencyNames::lookupMany(self::T, [0 => ['id' => 31, 'saved_at' => '2026-04-05']])[0];

        $this->assertSame(['Cyber Security', CompetencyNames::FROM_SKILL, null], [$r['name'], $r['source'], $r['wrapper_competency_id']]);
    }
}
