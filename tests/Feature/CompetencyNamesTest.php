<?php

namespace Tests\Feature;

use App\Support\Competency\CompetencyNames;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * QF3 - the name behind a saved "competency id" (Docs/capability-intelligence/_evidence/2026-12-04/qf3-competency-id-probe.md).
 *
 * One test per kind of row that was MEASURED on dev and live, so the rule is pinned by the real shapes of the data:
 *   A  competency of this organisation only (tenant 6: plan 2247, competency 443, a skill of ANOTHER organisation shares the number)
 *   B  skill of this organisation only
 *   C2 both exist, row older than the competency  -> the skill (all 868 colliding rows of tenant 1)
 *   C3 both exist, row not older                  -> the competency (0 rows today; the rule's other half)
 *   D  neither exists                             -> "Unknown competency (id n)"
 * plus tenant isolation, a null id, unknown times and key preservation.
 */
class CompetencyNamesTest extends TestCase
{
    private const T = 6201;

    private const O = 6202;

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

        // A - tenant T competency 10; the SAME number is a skill of tenant O (the plan 2247 shape)
        $this->competency(10, self::T, 'Secure Software Engineering', '2026-08-20 09:00:00');
        $this->skill(10, self::O, 'Automated Operation Monitoring');
        // A2 - competency only
        $this->competency(11, self::T, 'Software Testing and Quality', '2026-08-21 09:00:00');
        // B - skill only; B2 - the competency with that number belongs to ANOTHER organisation, so it does not count
        $this->skill(20, self::T, 'Business Continuity Management');
        $this->skill(21, self::T, 'Cyber Security');
        $this->competency(21, self::O, 'Some other tenant competency', '2026-08-22 09:00:00');
        // C - both exist in tenant T, competency created 2026-08-10 10:00:00 (id 31: skill-era row; id 32: newer row; id 33: same words)
        $this->competency(31, self::T, 'Financial Planning', '2026-08-10 10:00:00');
        $this->skill(31, self::T, 'Business Continuity Management');
        $this->competency(32, self::T, 'Climate Reporting', '2026-08-10 10:00:00');
        $this->skill(32, self::T, 'Business Development');
        $this->competency(33, self::T, 'Risk Management', '2026-08-10 10:00:00');
        $this->skill(33, self::T, 'risk management');
    }

    private function competency(int $id, int $tenant, string $name, ?string $createdAt): void
    {
        DB::table('competency')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'name' => $name, 'created_at' => $createdAt]);
    }

    private function skill(int $id, int $tenant, string $title): void
    {
        DB::table('s_users_skills')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'title' => $title]);
    }

    public function test_A_a_competency_of_this_organisation_wins_over_another_organisations_skill_with_the_same_number(): void
    {
        $r = CompetencyNames::lookupMany(self::T, [0 => ['id' => 10, 'saved_at' => '2026-10-01 00:00:00']]);

        $this->assertSame('Secure Software Engineering', $r[0]['name']);
        $this->assertSame(CompetencyNames::FROM_COMPETENCY, $r[0]['source']);
        // the old behaviour printed this one:
        $this->assertNotSame('Automated Operation Monitoring', $r[0]['name']);
    }

    public function test_A2_a_competency_with_no_skill_of_that_number_is_the_competency(): void
    {
        $this->assertSame('Software Testing and Quality', CompetencyNames::resolve(self::T, 11, '2026-10-01 00:00:00'));
    }

    public function test_B_a_skill_of_this_organisation_is_the_skill_even_when_another_organisations_competency_has_the_number(): void
    {
        $this->assertSame('Business Continuity Management', CompetencyNames::resolve(self::T, 20, '2026-03-01 00:00:00'));
        $this->assertSame('Cyber Security', CompetencyNames::resolve(self::T, 21, '2026-03-01 00:00:00'));
    }

    public function test_C2_a_row_saved_before_the_competency_existed_holds_a_skill_id(): void
    {
        $r = CompetencyNames::lookupMany(self::T, [0 => ['id' => 31, 'saved_at' => '2026-04-05 11:42:17']]);

        $this->assertSame('Business Continuity Management', $r[0]['name'], 'tenant 1 skill-era rows must keep their skill title');
        $this->assertSame(CompetencyNames::FROM_SKILL, $r[0]['source']);
    }

    public function test_C3_a_row_saved_on_or_after_the_competency_holds_a_competency_id(): void
    {
        $this->assertSame('Climate Reporting', CompetencyNames::resolve(self::T, 32, '2026-09-01 00:00:00'));
        // exactly the same second counts as "not older"
        $this->assertSame('Climate Reporting', CompetencyNames::resolve(self::T, 32, '2026-08-10 10:00:00'));
        // one second earlier is older
        $this->assertSame('Business Development', CompetencyNames::resolve(self::T, 32, '2026-08-10 09:59:59'));
    }

    public function test_unknown_save_time_prefers_the_competency_because_new_writers_save_competency_ids(): void
    {
        $this->assertSame('Climate Reporting', CompetencyNames::resolve(self::T, 32, null));
        $this->assertSame('Climate Reporting', CompetencyNames::resolve(self::T, 32, 'not a date'));
    }

    public function test_same_words_in_both_tables_give_the_same_name_whichever_wins(): void
    {
        $a = CompetencyNames::resolve(self::T, 33, '2026-03-01 00:00:00');
        $b = CompetencyNames::resolve(self::T, 33, '2026-12-01 00:00:00');

        $this->assertSame(strtolower($a), strtolower($b));
    }

    public function test_D_a_number_nothing_matches_is_labelled_unknown_never_blank_and_never_another_organisations_word(): void
    {
        $r = CompetencyNames::lookupMany(self::T, [0 => ['id' => 99, 'saved_at' => null]]);

        $this->assertSame('Unknown competency (id 99)', $r[0]['name']);
        $this->assertNull($r[0]['source']);
    }

    public function test_a_null_or_zero_id_has_no_name(): void
    {
        $r = CompetencyNames::resolveMany(self::T, [0 => ['id' => null], 1 => ['id' => 0], 2 => ['id' => '']]);

        $this->assertSame([0 => null, 1 => null, 2 => null], $r);
    }

    public function test_tenant_isolation_the_same_number_resolves_inside_each_organisation_only(): void
    {
        // organisation O has no competency 10 of its own, only a skill 10 - so for O it IS that skill
        $this->assertSame('Automated Operation Monitoring', CompetencyNames::resolve(self::O, 10, '2026-10-01 00:00:00'));
        // and organisation T never sees O's competency 21 name
        $this->assertNotSame('Some other tenant competency', CompetencyNames::resolve(self::T, 21, '2026-10-01 00:00:00'));
    }

    public function test_many_rows_resolve_in_one_call_and_keep_their_keys(): void
    {
        $r = CompetencyNames::resolveMany(self::T, [
            'action-1' => ['id' => 10, 'saved_at' => '2026-10-01'],
            'action-2' => ['id' => 31, 'saved_at' => '2026-04-05'],
            'action-3' => ['id' => 99],
            'action-4' => ['id' => null],
        ]);

        $this->assertSame([
            'action-1' => 'Secure Software Engineering',
            'action-2' => 'Business Continuity Management',
            'action-3' => 'Unknown competency (id 99)',
            'action-4' => null,
        ], $r);
    }

    public function test_the_category_columns_come_from_the_same_row_as_the_name(): void
    {
        DB::table('competency')->where('id', 10)->update(['competency_type' => 'technical']);
        DB::table('s_users_skills')->where('id', 20)->update(['category' => 'Compliance & Regulatory Skills', 'sub_category' => 'Industry compliance', 'competency_type' => 'Skill']);

        $r = CompetencyNames::lookupMany(self::T, [
            'a' => ['id' => 10, 'saved_at' => '2026-10-01'],
            'b' => ['id' => 20, 'saved_at' => '2026-03-01'],
            'd' => ['id' => 99],
        ]);

        // competency: its competency_type is the category (the library's word), no sub-category; NOT the other organisation's skill's columns
        $this->assertSame(['technical', null, 'technical'], [$r['a']['category'], $r['a']['sub_category'], $r['a']['competency_type']]);
        // skill: its own three columns
        $this->assertSame(['Compliance & Regulatory Skills', 'Industry compliance', 'Skill'], [$r['b']['category'], $r['b']['sub_category'], $r['b']['competency_type']]);
        // unknown: nothing
        $this->assertSame([null, null, null], [$r['d']['category'], $r['d']['sub_category'], $r['d']['competency_type']]);
    }

    public function test_a_soft_deleted_competency_keeps_its_name_for_historical_rows(): void
    {
        DB::table('competency')->where('id', 11)->update(['deleted_at' => '2026-11-01 00:00:00']);

        $this->assertSame('Software Testing and Quality', CompetencyNames::resolve(self::T, 11, '2026-10-01'));
    }
}
