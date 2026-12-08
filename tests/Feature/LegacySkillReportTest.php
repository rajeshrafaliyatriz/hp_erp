<?php

namespace Tests\Feature;

use App\Services\Competency\LegacySkillMap;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsLegacySkillWorld;
use Tests\TestCase;

/**
 * L1 THE LEGACY SKILL MIGRATION, track L1-A: step M0, `php artisan legacy-skills:report` - the READ-ONLY preflight (7 Dec 2026). What is pinned, and why:
 *  - the counts per organisation, the audit's baselines and the checksum of the old role-skill table are printed, and `--save` writes them as the M0 file the reconciliation compares with later;
 *  - a column the migration reads that a database does not have is NAMED before anything is run (live has missed migrations before);
 *  - `--compare=<connection>` shows how the tables and the migrations of two databases differ, read-only;
 *  - it sends only SELECT statements, so it is safe to run on any database the lead names.
 */
class LegacySkillReportTest extends TestCase
{
    use BuildsLegacySkillWorld;

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/legacy-skills-report-' . bin2hex(random_bytes(4));
        $this->buildLegacyTables();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->imageDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->imageDir);
        parent::tearDown();
    }

    private function report(array $args = []): string
    {
        $this->assertSame(0, Artisan::call('legacy-skills:report', array_merge(['--image-dir' => $this->imageDir], $args)));

        return Artisan::output();
    }

    public function test_the_report_prints_the_counts_the_baselines_and_the_checksum_and_saves_them_as_the_m0_file_sending_only_select(): void
    {
        $this->legacyWorld();
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = strtolower(ltrim($query->sql));
        });

        $text = $this->report(['--save' => true]);

        $this->assertStringContainsString('legacy-skills:report (M0, read-only) - connection sqlite', $text);
        $this->assertStringContainsString('Columns the migration reads: MISSING', $text, 'the fixture has no competency tables: said plainly');
        $this->assertStringContainsString('not on this connection yet (migration ' . LegacySkillMap::MIGRATION . ')', $text);
        $this->assertMatchesRegularExpression('/organisation 8801\s+alive skills 7\s+old role-skill rows 13\s+engine requirements 0/', $text);
        $this->assertMatchesRegularExpression('/organisation 8802\s+alive skills 2\s+old role-skill rows 4/', $text);
        $this->assertStringContainsString('R5 organisation 6: 0 engine requirements (baseline 22)   DIFFERENT', $text, 'the audit\'s baselines are shown with a flag where this database differs');
        $this->assertStringContainsString('R8 s_user_skill_jobrole: 17 rows, checksum', $text);

        $files = glob($this->imageDir . '/legacy-skills-m0-*.json');
        $this->assertCount(1, $files);
        $m0 = json_decode((string) file_get_contents($files[0]), true);
        $this->assertSame('legacy-skills-m0/1', $m0['format']);
        $this->assertSame([self::T => 13, self::O => 4], array_map('intval', $m0['role_skill']));
        $this->assertSame([self::T => 7, self::O => 2], array_map('intval', $m0['alive_skills']));
        $this->assertSame(17, $m0['legacy']['s_user_skill_jobrole']['rows']);
        $this->assertNull($m0['legacy']['s_skill_matrix'], 'a table that is not here is null, not a number');

        foreach ($statements as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^(insert|update|delete|replace|create|alter|drop|truncate)\b/', $sql, "the report sent: {$sql}");
        }
        $this->assertSame(0, DB::table('s_user_skill_jobrole')->whereNotNull('skill_id')->count());
    }

    public function test_a_column_the_migration_reads_is_named_when_it_is_missing_and_one_organisation_can_be_asked_for(): void
    {
        $this->newTables();
        $this->legacyWorld();
        Schema::table('s_users_skills', fn ($t) => $t->dropColumn('catalogue_skill_id'));

        $text = $this->report(['--tenant' => '8802']);

        $this->assertStringContainsString('MISSING', $text);
        $this->assertStringContainsString('s_users_skills catalogue_skill_id', $text);
        $this->assertStringContainsString('The two new tables (legacy_skill_map, role_skill_reference): there.', $text);
        $this->assertStringContainsString('organisation 8802', $text);
        $this->assertStringNotContainsString('organisation 8801 ', $text);
    }

    public function test_compare_shows_how_two_databases_differ_in_columns_and_migrations(): void
    {
        config(['database.connections.second' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        $this->legacyWorld();
        Schema::create('migrations', fn ($t) => $t->string('migration'));
        DB::table('migrations')->insert([['migration' => '2027_01_10_090700_create_competency_taxonomy_tables'], ['migration' => '2027_01_10_091300_add_pl5_notification_templates']]);

        $second = Schema::connection('second');
        $second->create('s_users_skills', function ($t) {
            $t->bigIncrements('id');
            $t->string('title');
            $t->string('skill_code', 50)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->string('only_there')->nullable();
        });
        $second->create('migrations', fn ($t) => $t->string('migration'));
        DB::connection('second')->table('migrations')->insert([['migration' => '2027_01_10_090700_create_competency_taxonomy_tables']]);

        $text = $this->report(['--compare' => 'second']);

        $this->assertStringContainsString('Compared with second (read-only):', $text);
        $this->assertStringContainsString('s_users_skills.catalogue_skill_id: only on sqlite', $text);
        $this->assertStringContainsString('s_users_skills.only_there: only on second', $text);
        $this->assertStringContainsString('master_skills: only on sqlite', $text, 'a table the other database does not have');
        $this->assertStringContainsString('migrations only on sqlite: 1', $text);
        $this->assertStringContainsString('2027_01_10_091300_add_pl5_notification_templates', $text);
        $this->assertStringContainsString('migrations only on second: none', $text);

        $this->assertSame(2, Artisan::call('legacy-skills:report', ['--compare' => 'no_such_connection']), 'a connection that is not configured is refused');
    }
}
