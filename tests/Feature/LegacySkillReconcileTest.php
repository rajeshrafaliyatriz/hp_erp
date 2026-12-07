<?php

namespace Tests\Feature;

use App\Services\Competency\LegacySkillMap;
use App\Services\Competency\LegacySkillReconciler;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsLegacySkillWorld;
use Tests\TestCase;

/**
 * L1 THE LEGACY SKILL MIGRATION, track L1-A: `php artisan legacy-skills:reconcile` = R1-R9 of the audit (7 Dec 2026). The checks are SELECT statements the lead can also run by hand; here they run on in-memory
 * tables after a REAL migration run, and then each one is made to fail on purpose. What is pinned, and why:
 *  - after a full run every check passes, and a check that has nothing to look at says "not started" / "not run" / "n/a": it never claims a pass it did not earn;
 *  - LOSS is found: an old row without a map row (R1, R2), map rows that no longer add up to the old rows (R4), each named by id;
 *  - a LEAK is found: a reference or a map row that points across organisations (R3, R9);
 *  - a CHANGE to a legacy table or to the engine's own requirements is found (R8, R5) - against the M0 file taken before the run - and a SKILL competency with two items (R7);
 *  - the output never carries a name of a person or a role: ids and counts only.
 */
class LegacySkillReconcileTest extends TestCase
{
    use BuildsLegacySkillWorld;

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/legacy-skills-reconcile-' . bin2hex(random_bytes(4));
        $this->buildLegacyTables();
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code');
        });
        Schema::create('competency_kasba_item', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type');
            $t->unsignedBigInteger('item_id');
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->nullable();
        });
    }

    protected function tearDown(): void
    {
        foreach (glob($this->imageDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->imageDir);
        parent::tearDown();
    }

    /** The M0 file taken BEFORE the run, then a real run for both organisations. @return string the M0 file */
    private function migratedWorld(): string
    {
        $this->newTables();
        $this->legacyWorld();
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => self::T, 'jobrole_id' => 301, 'competency_id' => 9, 'required_proficiency' => 3]);
        Artisan::call('legacy-skills:report', ['--save' => true, '--image-dir' => $this->imageDir]);
        $m0 = glob($this->imageDir . '/legacy-skills-m0-*.json');
        $this->assertCount(1, $m0);
        $this->assertSame(0, Artisan::call('legacy-skills:migrate', ['--step' => 'all', '--tenant' => '8801,8802', '--apply' => true, '--image-dir' => $this->imageDir]));

        return $m0[0];
    }

    /** @return array{0: int, 1: string} */
    private function reconcile(array $args): array
    {
        $exit = Artisan::call('legacy-skills:reconcile', $args);

        return [$exit, Artisan::output()];
    }

    public function test_after_a_full_run_every_check_passes_and_the_ones_with_nothing_to_look_at_say_so(): void
    {
        $m0 = $this->migratedWorld();

        [$exit, $text] = $this->reconcile(['--tenant' => '8801,8802', '--baseline' => $m0]);

        $this->assertSame(0, $exit, $text);
        foreach (['R1 OK', 'R2 OK', 'R3 OK', 'R4 OK', 'R5 OK', 'R7 OK', 'R8 OK', 'R9 OK'] as $line) {
            $this->assertStringContainsString($line, $text);
        }
        $this->assertStringContainsString('R6 N/A', $text, 'there is no old matrix here, and step M6 belongs to the next track: not a pass, not a failure');
        $this->assertStringContainsString('organisation 8801: map 13 = migrated 6 + held 7; old rows 13', $text);
        $this->assertStringContainsString('organisation 8802: map 4 = migrated 2 + held 2; old rows 4', $text);
        $this->assertStringContainsString('s_user_skill_jobrole: 17 rows, checksum', $text);
        $this->assertStringContainsString('= baseline', $text);
        $this->assertStringContainsString('RESULT: no check failed', $text);
    }

    public function test_loss_is_found_an_old_row_or_a_skill_without_a_map_row_and_a_total_that_no_longer_adds_up(): void
    {
        $m0 = $this->migratedWorld();
        DB::table('legacy_skill_map')->where('sub_institute_id', self::T)->where('entity', 'role_skill')->where('legacy_id', 5)->delete();
        DB::table('legacy_skill_map')->where('sub_institute_id', self::T)->where('entity', 'skill_item')->where('legacy_id', 101)->delete();

        [$exit, $text] = $this->reconcile(['--tenant' => '8801,8802', '--baseline' => $m0]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('R1 FAIL', $text);
        $this->assertStringContainsString('organisation 8801: 1 alive skills have no map row; first ids 101', $text);
        $this->assertStringContainsString('R2 FAIL', $text);
        $this->assertStringContainsString('organisation 8801: 1 old role-skill rows have no map row; first ids 5', $text);
        $this->assertStringContainsString('R4 FAIL', $text);
        $this->assertStringContainsString('map 12 = migrated 5 + held 7; old rows 13   DIFFERENT', $text);
        $this->assertStringContainsString('R3 OK', $text, 'the checks that are fine stay fine');
        $this->assertStringContainsString('RESULT: 3 check(s) FAILED: R1, R2, R4', $text);
        $this->assertStringNotContainsString('Auditor', $text, 'ids and counts only');
        $this->assertStringNotContainsString('Own skill', $text);
    }

    public function test_a_leak_is_found_a_reference_or_a_map_row_that_points_across_organisations(): void
    {
        $m0 = $this->migratedWorld();
        // organisation O gets a reference to organisation T's role 301
        $leak = (int) DB::table('role_skill_reference')->insertGetId(['sub_institute_id' => self::O, 'jobrole_id' => 301, 'skill_item_id' => 201, 'required_level' => 3, 'run_id' => 'x']);
        // and one of O's map rows is made to point at a reference of T
        $tRef = (int) DB::table('role_skill_reference')->where('sub_institute_id', self::T)->value('id');
        $mapId = (int) DB::table('legacy_skill_map')->where('sub_institute_id', self::O)->where('entity', 'role_skill')->where('legacy_id', 21)->value('id');
        DB::table('legacy_skill_map')->where('id', $mapId)->update(['new_id' => $tRef]);

        [$exit, $text] = $this->reconcile(['--tenant' => '8801,8802', '--baseline' => $m0]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('R3 FAIL', $text);
        $this->assertStringContainsString("organisation 8802: 1 references point at a role or skill of another organisation or at one that is gone; first reference ids {$leak}", $text);
        $this->assertStringContainsString('R9 FAIL', $text);
        $this->assertStringContainsString("1 map rows point at a reference of another organisation; first map ids {$mapId}", $text);
    }

    public function test_a_changed_old_row_a_changed_engine_requirement_and_a_skill_competency_with_two_items_are_found(): void
    {
        $m0 = $this->migratedWorld();
        DB::table('s_user_skill_jobrole')->where('id', 1)->update(['proficiency_level' => '1']);                                  // an old row was changed
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => self::T, 'jobrole_id' => 302, 'competency_id' => 9, 'required_proficiency' => 4]);   // the engine got a requirement
        $c = (int) DB::table('competency')->insertGetId(['sub_institute_id' => self::T, 'code' => 'SKILL-101']);
        DB::table('competency_kasba_item')->insert([['competency_id' => $c, 'kasba_type' => 'skill', 'item_id' => 101], ['competency_id' => $c, 'kasba_type' => 'skill', 'item_id' => 102]]);

        [$exit, $text] = $this->reconcile(['--tenant' => '8801', '--baseline' => $m0]);

        $this->assertSame(1, $exit);
        $this->assertMatchesRegularExpression('/R8 FAIL.*s_user_skill_jobrole: 17 rows, checksum \d+   DIFFERENT \(baseline 17 rows, checksum \d+\)/s', $text);
        $this->assertStringContainsString('R5 FAIL', $text);
        $this->assertStringContainsString('organisation 8801: 2 requirements (baseline 1)   DIFFERENT', $text);
        $this->assertStringContainsString('R7 FAIL', $text);
        $this->assertStringContainsString("competency ids: {$c}", $text);
        $this->assertStringContainsString('R1 OK', $text);
    }

    public function test_an_organisation_that_has_not_started_is_told_apart_from_a_half_done_one_and_missing_tables_do_not_pass_silently(): void
    {
        $this->newTables();
        $this->legacyWorld();
        Artisan::call('legacy-skills:report', ['--save' => true, '--image-dir' => $this->imageDir]);
        $m0 = glob($this->imageDir . '/legacy-skills-m0-*.json')[0];

        [$exit, $text] = $this->reconcile(['--tenant' => '8801', '--baseline' => $m0]);
        $this->assertSame(0, $exit, 'nothing is half done: nothing started');
        $this->assertStringContainsString('R1 NOT YET', $text);
        $this->assertStringContainsString('organisation 8801: not started (7 rows)', $text);
        $this->assertStringContainsString('R2 NOT YET', $text);
        $this->assertStringContainsString('R4 NOT YET', $text);

        Schema::drop('role_skill_reference');
        Schema::drop('legacy_skill_map');
        [$exit, $text] = $this->reconcile(['--tenant' => '8801', '--baseline' => $m0]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('R1 NOT RUN', $text);
        $this->assertStringContainsString('the two new tables are not on this connection yet', $text);
        $this->assertStringContainsString('R8 OK', $text, 'the checks that need only the old tables still run');
    }

    public function test_arguments_are_checked_and_the_sql_flag_prints_only_select_statements(): void
    {
        $this->newTables();
        $this->legacyWorld();

        $this->assertSame(2, $this->reconcile([])[0], 'organisations must be named');
        $this->assertSame(2, $this->reconcile(['--tenant' => 'x'])[0]);
        file_put_contents($bad = sys_get_temp_dir() . '/legacy-not-m0-' . bin2hex(random_bytes(3)) . '.json', '{"format":"other"}');
        $this->assertSame(2, $this->reconcile(['--all' => true, '--baseline' => $bad])[0], 'a file that is not an M0 file is refused');
        @unlink($bad);

        [$exit, $text] = $this->reconcile(['--tenant' => '8801', '--sql' => true]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('-- R2', $text);
        $this->assertStringContainsString("LEFT JOIN legacy_skill_map m ON m.sub_institute_id = j.sub_institute_id AND m.entity = 'role_skill'", $text);
        $this->assertStringContainsString('j.sub_institute_id IN (8801)', $text);
        $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE|DROP|CREATE|ALTER|TRUNCATE|REPLACE)\b/i', $text);
        foreach (LegacySkillReconciler::statements([8801]) as $id => $list) {
            foreach ($list as $sql) {
                $this->assertMatchesRegularExpression('/^SELECT\b/', $sql, "{$id} sends a SELECT");
                $this->assertStringNotContainsString('WITH ', $sql, 'no CTE: live is MariaDB 10.1');
                $this->assertDoesNotMatchRegularExpression('/\b(OVER|JSON_\w+)\s*\(/i', $sql, 'no window function and no JSON function');
            }
        }
    }

    public function test_the_checksum_is_the_audits_expression_computed_independently(): void
    {
        $this->legacyWorld();

        $expected = 0;
        foreach (DB::table('s_user_skill_jobrole')->get() as $row) {
            $parts = [$row->id, $row->skill, $row->jobrole, $row->proficiency_level, $row->jobrole_id ?? 0];
            $expected += crc32(implode('|', array_filter($parts, fn ($p) => $p !== null)));
        }

        $now = LegacySkillReconciler::legacyChecksums()['s_user_skill_jobrole'];
        $this->assertSame(17, $now['rows']);
        $this->assertSame((string) $expected, $now['checksum'], 'SUM(CRC32(CONCAT_WS(\'|\', id, skill, jobrole, proficiency_level, IFNULL(jobrole_id, 0)))) as the audit wrote it');
        $this->assertSame(LegacySkillMap::MAP, 'legacy_skill_map');
    }
}
