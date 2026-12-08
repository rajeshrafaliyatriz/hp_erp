<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsLegacyRatingWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * L1, track L1-B: the reconciliation checks R6 and R7 become LIVE with steps M4 and M6 (7 Dec 2026), and R9 learns the new map rows. Read-only: the command only sends SELECT.
 *
 *   R6  the old matrix rows that carry an organisation, a person and a level (the audit's number, 116 on dev and live) = the map's rating rows that are not an administrative hold; AND every old matrix
 *       row has a map row (nothing lost). Before step M6 it says it has not started; it is never a pass it did not earn.
 *   R7  every `SKILL-%` competency holds exactly ONE skill item; it prints HOW MANY it looked at, so an OK on an empty set cannot pass for a proof.
 *   R9  no map row points at a rating, a level or an old matrix row of ANOTHER organisation.
 */
class LegacySkillReconcileRatingsTest extends TestCase
{
    use BuildsLegacyRatingWorld;
    use CreatesEventStore;

    private string $imageDir;

    private string $m0 = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/legacy-reconcile-b-' . bin2hex(random_bytes(4));
        $this->buildRatingTables();
        $this->ratingWorld();
        // the old role-skill table is read by R2, R4 and R8: an empty one here
        Schema::create('s_user_skill_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->string('jobrole')->nullable();
            $t->string('skill')->nullable();
            $t->string('proficiency_level', 20)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        // the M0 file: what R5 and R8 are compared with (the audit's own numbers belong to the real database, not to this world)
        Artisan::call('legacy-skills:report', ['--save' => true, '--image-dir' => $this->imageDir]);
        $this->m0 = (glob($this->imageDir . '/legacy-skills-m0-*.json') ?: [''])[0];
        $this->assertNotSame('', $this->m0);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->imageDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->imageDir);
        parent::tearDown();
    }

    /** @return array<string, array{status:string, lines:list<string>}> */
    private function reconcile(string $tenants): array
    {
        $exit = Artisan::call('legacy-skills:reconcile', ['--tenant' => $tenants, '--baseline' => $this->m0, '--json' => true]);
        $decoded = json_decode(Artisan::output(), true);
        $this->assertIsArray($decoded, 'the command prints JSON');
        $out = ['exit' => $exit];
        foreach ($decoded['results'] as $r) {
            $out[$r['id']] = ['status' => $r['status'], 'lines' => $r['lines']];
        }

        return $out;
    }

    private function apply(string $tenant): void
    {
        $this->requireRatingTime();
        $this->assertSame(0, Artisan::call('legacy-skills:migrate', ['--step' => 'M4,M6', '--tenant' => $tenant, '--apply' => true, '--image-dir' => $this->imageDir]), Artisan::output());
    }

    public function test_before_step_m6_r6_says_it_has_not_started_and_r7_says_how_many_it_looked_at(): void
    {
        $r = $this->reconcile((string) self::RT);

        $this->assertSame('n/a', $r['R6']['status']);
        $this->assertStringContainsString('step M6', $r['R6']['lines'][0]);
        $this->assertSame('ok', $r['R7']['status']);
        $this->assertStringContainsString('3 SKILL-% competencies', implode(' ', $r['R7']['lines']), 'the three that exist before the migration: each holds exactly one skill item');
    }

    public function test_after_m4_and_m6_r6_and_r7_pass_with_the_numbers_shown(): void
    {
        $this->apply((string) self::RT);

        $r = $this->reconcile((string) self::RT);

        $this->assertSame('ok', $r['R6']['status'], json_encode($r['R6']));
        $this->assertStringContainsString('15', implode(' ', $r['R6']['lines']), 'the 15 matrix rows of organisation RT that carry a person and a level');
        $this->assertStringContainsString('every old matrix row has a map row', implode(' ', $r['R6']['lines']));
        $this->assertSame('ok', $r['R9']['status'], json_encode($r['R9']));
        $this->assertSame('ok', $r['R8']['status'], json_encode($r['R8']));
        $this->assertSame(0, $r['exit']);
    }

    public function test_r6_fails_and_names_the_matrix_row_when_a_map_row_is_missing(): void
    {
        $this->apply((string) self::RT);
        DB::table('legacy_skill_map')->where('entity', 'rating')->where('sub_institute_id', self::RT)->where('legacy_id', 12)->delete();

        $r = $this->reconcile((string) self::RT);

        $this->assertSame('fail', $r['R6']['status']);
        $this->assertStringContainsString('12', implode(' ', $r['R6']['lines']));
        $this->assertSame(1, $r['exit']);
    }

    public function test_r7_fails_and_names_a_wrapper_that_holds_two_skill_items(): void
    {
        $this->apply((string) self::RT);
        $w = (int) DB::table('competency')->where('sub_institute_id', self::RT)->where('code', 'SKILL-101')->value('id');
        DB::table('competency_kasba_item')->insert(['sub_institute_id' => self::RT, 'competency_id' => $w, 'kasba_type' => 'skill', 'item_id' => 103, 'weight' => 1]);

        $r = $this->reconcile((string) self::RT);

        $this->assertSame('fail', $r['R7']['status']);
        $this->assertStringContainsString((string) $w, implode(' ', $r['R7']['lines']));
    }

    public function test_r9_fails_when_a_map_row_points_at_a_rating_a_level_or_a_matrix_row_of_another_organisation(): void
    {
        $this->apply((string) self::RT);
        $this->assertSame('ok', $this->reconcile((string) self::RT)['R9']['status']);

        // a rating row of organisation RO is wired to a map row of RT; a level row of RO to another; a matrix row of RO to a third
        DB::table('competency_kasba_rating')->insert(['id' => 9001, 'sub_institute_id' => self::RO, 'user_id' => 703, 'kasba_item_id' => 1, 'rating' => 3, 'source' => 'manual', 'rated_at' => now()]);
        DB::table('competency_proficiency_levels')->insert(['id' => 9002, 'sub_institute_id' => self::RO, 'competency_id' => 5002, 'level' => 1]);
        DB::table('legacy_skill_map')->where('entity', 'rating')->where('sub_institute_id', self::RT)->where('legacy_id', 1)->update(['new_id' => 9001]);
        DB::table('legacy_skill_map')->where('entity', 'rating')->where('sub_institute_id', self::RT)->where('legacy_id', 2)->update(['new_table' => 'competency_proficiency_levels', 'new_id' => 9002]);
        DB::table('legacy_skill_map')->where('entity', 'rating')->where('sub_institute_id', self::RT)->where('legacy_id', 3)->update(['legacy_id' => 13]);   // matrix row 13 belongs to RO

        $r = $this->reconcile((string) self::RT);

        $this->assertSame('fail', $r['R9']['status']);
        $text = implode(' ', $r['R9']['lines']);
        $this->assertStringContainsString('rating', $text);
        $this->assertStringContainsString('level', $text);
        $this->assertStringContainsString('matrix', $text);
    }
}
