<?php

namespace Tests\Feature;

use App\Services\Competency\LegacySkillMap;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsLegacySkillWorld;
use Tests\TestCase;

/**
 * L1 THE LEGACY SKILL MIGRATION, track L1-A: `php artisan legacy-skills:migrate --step=M2,M3,M5` (7 Dec 2026). The REAL command and the REAL services run on in-memory tables (the two new tables are built by
 * the DRAFT migration itself). Organisations 8801 and 8802 are sentinels.
 *
 * Owner's rule (13-IMPLEMENTATION-CHECKLIST row L1): never drop an old table, never delete a legacy row, no loss, no duplicates, no cross-organisation leakage. So what is pinned here, and why:
 *  - a DRY RUN is the default, sends only SELECT statements, writes nothing and prints the audit's block (the numbers add up: "check ... OK");
 *  - --apply copies exactly what the rules say (M2 the shared catalogue under organisation 0, M3 the provenance stamp of every alive skill, M5 the old role-skill rows as a NON-ENFORCING reference), one map
 *    row for EVERY old row (so nothing is lost), duplicates collapsed to the highest level, level 6 kept as 5, words and blanks held, and READ BACK from the tables;
 *  - the legacy tables are byte-for-byte what they were (no row changed, none deleted);
 *  - a second run changes nothing; a run for one organisation touches nothing of another, and a role or skill of another organisation is never used;
 *  - a held row is picked up by the next run when its cause is fixed, and the rollback of that run puts it back; the rollback of a run removes exactly that run and keeps what a person has since built on;
 *  - a failure inside one organisation leaves nothing of it behind.
 */
class LegacySkillMigrateTest extends TestCase
{
    use BuildsLegacySkillWorld;

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/legacy-skills-test-' . bin2hex(random_bytes(4));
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

    /** @return array<string,string> a fingerprint of every legacy table: any change, deletion or insertion changes it */
    private function legacyFingerprint(): array
    {
        $out = [];
        foreach (['master_skills', 's_jobrole', 's_users_skills', 's_user_jobrole', 's_user_skill_jobrole'] as $table) {
            $out[$table] = md5(DB::table($table)->orderBy('id')->get()->toJson());
        }

        return $out;
    }

    private function migrate(array $args): array
    {
        $exit = Artisan::call('legacy-skills:migrate', array_merge(['--image-dir' => $this->imageDir], $args));

        return [$exit, Artisan::output()];
    }

    /** @return list<string> */
    private function files(string $kind): array
    {
        return glob($this->imageDir . '/legacy-skills-*-' . $kind . '.json') ?: [];
    }

    private function counts(): array
    {
        return [DB::table('legacy_skill_map')->count(), DB::table('role_skill_reference')->count(), DB::table('s_competency_activity_log')->count()];
    }

    // ---------------------------------------------------------------- the dry run

    public function test_a_dry_run_is_the_default_prints_the_audit_block_with_numbers_that_add_up_writes_nothing_and_sends_only_select_statements(): void
    {
        $this->newTables();
        $this->legacyWorld();
        $before = $this->counts();
        $fingerprint = $this->legacyFingerprint();
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = strtolower(ltrim($query->sql));
        });

        [$exit, $text] = $this->migrate(['--step' => 'all', '--tenant' => '8801']);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('DRY RUN (nothing is written)', $text);
        $this->assertMatchesRegularExpression('/^DRY step=M5 tenant=8801 run=dry-\d{8}-\d{6}-[0-9a-f]{4}\s*$/m', $text);
        $this->assertMatchesRegularExpression('/legacy rows \.+ 13\b/', $text);
        $this->assertMatchesRegularExpression('/reference rows \.+ 5\b.*collapsed duplicates \.+ 1\b/', $text);
        $this->assertMatchesRegularExpression('/held skill_not_in_library[ .]+1\b.*held role_unresolved[ .]+2\b.*held level_text[ .]+2\b/', $text);
        $this->assertMatchesRegularExpression('/held skill_ambiguous[ .]+1\b.*held role_deleted[ .]+1\b/', $text);
        $this->assertStringContainsString('check: 13 = 5 + 1 + 1 + 2 + 2 + 1 + 1   OK', $text);
        $this->assertStringContainsString('DRY step=M3 tenant=8801', $text);
        $this->assertStringContainsString('check: 7 = 3 + 3 + 1   OK', $text);
        $this->assertStringContainsString('DRY step=M2 tenant=0', $text);
        $this->assertStringContainsString('check: 7 = 4 + 3   OK', $text);
        $this->assertStringNotContainsString('tenant=8802', $text, 'only the organisation named is looked at');

        $this->assertSame($before, $this->counts(), 'a dry run writes nothing');
        $this->assertSame($fingerprint, $this->legacyFingerprint());
        $this->assertNotEmpty($statements, 'it did read');
        foreach ($statements as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^(insert|update|delete|replace|create|alter|drop|truncate)\b/', $sql, "a dry run sent: {$sql}");
        }
        $this->assertFalse(is_dir($this->imageDir), 'a dry run saves no file');
    }

    public function test_before_the_migration_a_dry_run_still_reads_and_says_so_and_apply_is_refused_without_writing(): void
    {
        $this->legacyWorld();

        [$exit, $text] = $this->migrate(['--step' => 'M5', '--tenant' => '8801']);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('are not on this connection yet', $text);
        $this->assertStringContainsString('check: 13 = 5 + 1 + 1 + 2 + 2 + 1 + 1   OK', $text, 'the numbers need only the old tables');

        [$exit, $text] = $this->migrate(['--step' => 'M5', '--tenant' => '8801', '--apply' => true]);
        $this->assertSame(2, $exit);
        $this->assertStringContainsString(LegacySkillMap::MIGRATION, $text);
        $this->assertFalse(Schema::hasTable('legacy_skill_map'), 'nothing was created');
        $this->assertFalse(is_dir($this->imageDir));
    }

    public function test_bad_arguments_are_refused(): void
    {
        $this->newTables();
        $this->legacyWorld();

        $this->assertSame(2, $this->migrate(['--tenant' => '8801'])[0], 'a step must be named');
        $this->assertSame(2, $this->migrate(['--step' => 'M9', '--tenant' => '8801'])[0]);
        $this->assertSame(2, $this->migrate(['--step' => 'M5'])[0], 'M5 needs an organisation');
        $this->assertSame(2, $this->migrate(['--step' => 'M5', '--tenant' => 'x'])[0]);
        $this->assertSame(2, $this->migrate(['--step' => 'M5', '--all' => true, '--apply' => true])[0], '--all is a dry run only');
        $this->assertSame([0, 0, 0], $this->counts());
        $this->assertSame(0, $this->migrate(['--step' => 'M5', '--all' => true])[0], 'every organisation can be looked at');
    }

    // ---------------------------------------------------------------- M5: the old role-skill rows become a reference

    public function test_m5_apply_writes_a_reference_per_role_and_skill_a_map_row_for_every_old_row_and_changes_no_legacy_row(): void
    {
        $this->newTables();
        $this->legacyWorld();
        $fingerprint = $this->legacyFingerprint();

        [$exit, $text] = $this->migrate(['--step' => 'M5', '--tenant' => '8801', '--apply' => true]);

        $this->assertSame(0, $exit, $text);
        $this->assertStringContainsString('RUN step=M5 tenant=8801', $text);
        $this->assertStringContainsString('legacy tables unchanged', $text);

        // the references, read back: (role, skill) => level
        $refs = DB::table('role_skill_reference')->orderBy('jobrole_id')->orderBy('skill_item_id')->get();
        $this->assertSame(
            ['301|101' => 5, '301|102' => 5, '301|103' => 4, '301|104' => 1, '302|102' => 2],
            $refs->mapWithKeys(fn ($r) => [$r->jobrole_id . '|' . $r->skill_item_id => (int) $r->required_level])->all(),
            'rows 1 and 2 name one skill: the highest level (5) survives; the 6 became 5; the word, the blank, the retired role, the twins, the missing skill and the other organisation\'s role are NOT references'
        );
        $this->assertSame([self::T], $refs->pluck('sub_institute_id')->unique()->values()->map(fn ($v) => (int) $v)->all());
        $this->assertNull($refs->first()->competency_id, 'a reference is not a requirement: nothing is promoted');
        $this->assertSame(2, (int) $refs->firstWhere(fn ($r) => $r->jobrole_id == 301 && $r->skill_item_id == 101)->legacy_row_id, 'the row that supplied the level');

        // the map: ONE row for EVERY old row of the organisation, and none for the other
        $map = DB::table('legacy_skill_map')->where('entity', 'role_skill')->orderBy('legacy_id')->get()->keyBy('legacy_id');
        $this->assertSame(range(1, 13), $map->keys()->map(fn ($k) => (int) $k)->all(), 'no old row is lost');
        $this->assertSame(0, DB::table('legacy_skill_map')->where('sub_institute_id', self::O)->count(), 'the other organisation was not touched');
        $refOf = fn (int $role, int $skill) => (int) $refs->firstWhere(fn ($r) => $r->jobrole_id == $role && $r->skill_item_id == $skill)->id;
        $this->assertSame($refOf(301, 101), (int) $map[1]->new_id);
        $this->assertSame($refOf(301, 101), (int) $map[2]->new_id, 'the collapsed row still has its own map row, pointing at the one reference');
        $this->assertSame('role_skill_reference', $map[2]->new_table);
        $this->assertSame('6', $map[3]->legacy_level, 'the original of the 6 is kept');
        $this->assertSame('O', $map[3]->source_framework, 'provenance: the O*NET letter and code travel with the row');
        $this->assertSame('2.A.1.b', $map[3]->source_code);
        $this->assertSame($refOf(301, 103), (int) $map[5]->new_id, 'a row with no role id is found by its unique live name');
        $this->assertSame($refOf(301, 104), (int) $map[11]->new_id, 'a row with no code is found by its title');
        foreach ([6 => 'role_deleted', 7 => 'skill_ambiguous', 8 => 'skill_not_in_library', 9 => 'level_text', 10 => 'role_unresolved', 12 => 'level_text', 13 => 'role_unresolved'] as $id => $reason) {
            $this->assertSame($reason, $map[$id]->skip_reason, "row {$id}");
            $this->assertNull($map[$id]->new_id, "row {$id} is held: it has no new row");
        }
        $this->assertSame('Intermediate', $map[9]->legacy_level, 'a held word is kept, never guessed');
        $this->assertSame(['run-'], array_unique(array_map(fn ($r) => substr($r, 0, 4), $map->pluck('run_id')->all())));

        $this->assertSame($fingerprint, $this->legacyFingerprint(), 'not one legacy row changed, was added or was removed');
        $this->assertSame(1, DB::table('s_competency_activity_log')->where('sub_institute_id', self::T)->where('action', 'legacy_skills_migrated')->count(), 'one audit row for the organisation and step');
    }

    public function test_the_other_organisations_own_rows_use_only_its_own_roles_and_skills(): void
    {
        $this->newTables();
        $this->legacyWorld();

        $this->migrate(['--step' => 'M5', '--tenant' => '8802', '--apply' => true]);

        $this->assertSame(['401|201' => 3, '401|202' => 4], DB::table('role_skill_reference')->orderBy('skill_item_id')->get()->mapWithKeys(fn ($r) => [$r->jobrole_id . '|' . $r->skill_item_id => (int) $r->required_level])->all());
        $this->assertSame(0, DB::table('legacy_skill_map')->where('sub_institute_id', self::T)->count(), 'organisation T was not touched');
        $map = DB::table('legacy_skill_map')->orderBy('legacy_id')->get()->keyBy('legacy_id');
        $this->assertSame('role_unresolved', $map[23]->skip_reason, 'organisation T\'s role id 301 is not a role of organisation O');
        $this->assertSame('skill_not_in_library', $map[24]->skip_reason, 'organisation T\'s skill "Own skill" is not O\'s');
        $this->assertSame(4, $map->count());
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->newTables();
        $this->legacyWorld();
        $this->migrate(['--step' => 'all', '--tenant' => '8801', '--apply' => true]);
        $this->assertCount(1, $this->files('summary'));
        $after = $this->counts();
        $map = DB::table('legacy_skill_map')->orderBy('id')->get()->toJson();
        $refs = DB::table('role_skill_reference')->orderBy('id')->get()->toJson();

        [$exit, $text] = $this->migrate(['--step' => 'all', '--tenant' => '8801', '--apply' => true]);

        $this->assertSame(0, $exit);
        $this->assertSame($after, $this->counts(), 'no map row, no reference and no audit row more');
        $this->assertSame($map, DB::table('legacy_skill_map')->orderBy('id')->get()->toJson(), 'not one map row was rewritten');
        $this->assertSame($refs, DB::table('role_skill_reference')->orderBy('id')->get()->toJson());
        $this->assertStringContainsString('Nothing to write', $text);
        $this->assertCount(1, $this->files('summary'), 'a run that wrote nothing saves no summary');

        $put = LegacySkillMap::put(['sub_institute_id' => self::T, 'entity' => 'role_skill', 'legacy_table' => 's_user_skill_jobrole', 'legacy_id' => 1, 'run_id' => 'x']);
        $this->assertFalse($put['created'], 'the map never writes a second row for one key');
        $this->assertSame($after[0], DB::table('legacy_skill_map')->count());
    }

    public function test_a_held_row_is_picked_up_when_its_cause_is_fixed_and_rolling_that_run_back_holds_it_again(): void
    {
        $this->newTables();
        $this->legacyWorld();
        $this->migrate(['--step' => 'M5', '--tenant' => '8801', '--apply' => true]);
        $firstMap = DB::table('legacy_skill_map')->where('legacy_id', '<>', 8)->orderBy('id')->get()->toJson();
        $this->assertSame('skill_not_in_library', DB::table('legacy_skill_map')->where('legacy_id', 8)->value('skip_reason'));
        $firstRunId = DB::table('legacy_skill_map')->where('legacy_id', 8)->value('run_id');

        // HR adopts the missing skill, then the run is repeated
        DB::table('s_users_skills')->insert(['id' => 109, 'title' => 'Missing skill', 'skill_code' => 'ZZZ', 'sub_institute_id' => self::T]);
        [$exit, $text] = $this->migrate(['--step' => 'M5', '--tenant' => '8801', '--apply' => true]);
        $this->assertSame(0, $exit, $text);

        $row = DB::table('legacy_skill_map')->where('legacy_id', 8)->first();
        $this->assertNull($row->skip_reason);
        $this->assertSame('role_skill_reference', $row->new_table);
        $this->assertSame(['301', '109', '3'], array_map('strval', array_values((array) DB::table('role_skill_reference')->where('id', $row->new_id)->first(['jobrole_id', 'skill_item_id', 'required_level']))));
        $this->assertSame(6, DB::table('role_skill_reference')->count());
        $this->assertSame($firstMap, DB::table('legacy_skill_map')->where('legacy_id', '<>', 8)->orderBy('id')->get()->toJson(), 'every other row is as the first run left it');
        $this->assertCount(2, $this->files('summary'));

        // take back the SECOND run only
        $second = collect($this->files('summary'))->first(fn ($f) => collect(json_decode((string) file_get_contents($f), true)['runs'])->sum('map_updated') > 0);
        $this->assertNotNull($second, 'the second run saved a summary that says it updated a held row');
        $this->migrate(['--rollback' => $second, '--apply' => true]);

        $this->assertSame(5, DB::table('role_skill_reference')->count(), 'the reference the second run created is gone, the five of the first run stay');
        $row = DB::table('legacy_skill_map')->where('legacy_id', 8)->first();
        $this->assertSame('skill_not_in_library', $row->skip_reason, 'the row is held again, exactly as the first run had it');
        $this->assertNull($row->new_id);
        $this->assertSame($firstRunId, $row->run_id, 'and it belongs to the first run again');
        $this->assertSame($firstMap, DB::table('legacy_skill_map')->where('legacy_id', '<>', 8)->orderBy('id')->get()->toJson());
    }

    // ---------------------------------------------------------------- the before-image, the summary, the held ids, the rollback

    public function test_apply_saves_a_summary_and_the_held_ids_and_rollback_removes_exactly_the_run_but_keeps_what_a_person_built_on(): void
    {
        $this->newTables();
        $this->legacyWorld();
        $fingerprint = $this->legacyFingerprint();

        $this->migrate(['--step' => 'all', '--tenant' => '8801,8802', '--apply' => true]);

        $before = glob($this->imageDir . '/legacy-skills-*-before.json');
        $summaryFiles = $this->files('summary');
        $this->assertCount(1, $before);
        $this->assertCount(1, $summaryFiles);
        $summary = json_decode((string) file_get_contents($summaryFiles[0]), true);
        $this->assertSame('legacy-skills-migrate/1', $summary['format']);
        $this->assertSame('summary', $summary['kind']);
        $this->assertStringContainsString('--rollback=', $summary['undo']);
        $this->assertSame(['M2', 'M3', 'M5'], array_values(array_unique(array_column($summary['runs'], 'step'))));
        $csv = glob($this->imageDir . '/legacy-skills-*-m5-tenant8801-held.csv');
        $this->assertCount(1, $csv, 'the ids of the held rows are saved');
        $lines = array_filter(array_map('trim', file($csv[0])));
        $this->assertSame('legacy_id,reason', array_shift($lines));
        $this->assertSame(['6,role_deleted', '7,skill_ambiguous', '8,skill_not_in_library', '9,level_text', '10,role_unresolved', '12,level_text', '13,role_unresolved'], array_values($lines), 'ids and reasons only: no name of anything');

        $mapBefore = DB::table('legacy_skill_map')->count();
        // a person promotes one reference to a real requirement afterwards: it must stay
        $kept = (int) DB::table('role_skill_reference')->where('jobrole_id', 302)->value('id');
        DB::table('role_skill_reference')->where('id', $kept)->update(['competency_id' => 555]);

        [$exit, $text] = $this->migrate(['--rollback' => $summaryFiles[0]]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Nothing was written', $text);
        $this->assertSame($mapBefore, DB::table('legacy_skill_map')->count(), 'the dry run of the rollback writes nothing');

        [$exit, $text] = $this->migrate(['--rollback' => $summaryFiles[0], '--apply' => true]);
        $this->assertSame(0, $exit, $text);

        $this->assertSame([$kept], DB::table('role_skill_reference')->pluck('id')->map(fn ($v) => (int) $v)->all(), 'only the promoted reference stays');
        $left = DB::table('legacy_skill_map')->get();
        $this->assertSame([$kept], $left->where('new_table', 'role_skill_reference')->pluck('new_id')->map(fn ($v) => (int) $v)->unique()->values()->all(), 'and the map rows that explain it stay with it');
        $this->assertSame([4], $left->pluck('legacy_id')->map(fn ($v) => (int) $v)->all(), 'row 4 is the one old row behind it (role 302, "Active Listening")');
        $this->assertSame($fingerprint, $this->legacyFingerprint(), 'the legacy tables are exactly as they were');
        $this->assertGreaterThan(0, DB::table('s_competency_activity_log')->where('action', 'legacy_skills_rolled_back')->count(), 'the rollback is audited too');
    }

    public function test_a_failure_inside_one_organisation_leaves_nothing_of_it_behind(): void
    {
        $this->newTables();
        $this->legacyWorld();
        // the last map row of organisation T cannot be written
        DB::statement("CREATE TRIGGER fail_row_13 BEFORE INSERT ON legacy_skill_map WHEN NEW.legacy_id = 13 AND NEW.entity = 'role_skill' BEGIN SELECT RAISE(ABORT, 'boom'); END");

        [$exit, $text] = $this->migrate(['--step' => 'M5', '--tenant' => '8801', '--apply' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FAILED', $text);
        $this->assertSame([0, 0, 0], $this->counts(), 'the references and the other map rows of the organisation were taken back with it');
        $this->assertSame([], $this->files('summary'), 'nothing was created, so there is nothing to undo');
    }

    // ---------------------------------------------------------------- M3 and M2

    public function test_m3_stamps_every_alive_skill_with_its_catalogue_origin_and_m2_records_the_shared_catalogue_once(): void
    {
        $this->newTables();
        $this->legacyWorld();
        $fingerprint = $this->legacyFingerprint();

        $this->migrate(['--step' => 'M2,M3', '--tenant' => '8801', '--apply' => true]);

        $items = DB::table('legacy_skill_map')->where('entity', 'skill_item')->where('sub_institute_id', self::T)->orderBy('legacy_id')->get()->keyBy('legacy_id');
        $this->assertSame([101, 102, 103, 104, 105, 107, 108], $items->keys()->map(fn ($k) => (int) $k)->all(), 'every ALIVE skill of the organisation (106 is deleted), none of organisation O');
        $this->assertSame(['S', 'ACC-AUD-4001-1.1', 1], [$items[101]->source_framework, $items[101]->source_code, (int) $items[101]->catalogue_id]);
        $this->assertSame(['O', '2.A.1.b', 3], [$items[102]->source_framework, $items[102]->source_code, (int) $items[102]->catalogue_id], 'an O*NET skill keeps its element id');
        $this->assertSame(['S', 'ACC-AUD-3002-1.1', 2], [$items[105]->source_framework, $items[105]->source_code, (int) $items[105]->catalogue_id], 'the catalogue id the adoption recorded wins over the code');
        $this->assertSame(['code_not_in_catalogue', null], [$items[103]->skip_reason, $items[103]->source_framework]);
        $this->assertSame(['no_code', null], [$items[104]->skip_reason, $items[104]->source_framework]);
        $this->assertSame(101, (int) $items[101]->new_id, 'the skill row IS the item: it stays where it is');
        $this->assertSame('s_users_skills', $items[101]->new_table);

        $catalogue = DB::table('legacy_skill_map')->where('entity', 'catalogue_ref')->where('sub_institute_id', 0)->get();
        $this->assertSame(7, $catalogue->count(), '4 catalogue skills + 3 catalogue roles');
        $this->assertSame(['E123', 'Chemistry'], [$catalogue->firstWhere(fn ($r) => $r->legacy_table === 's_jobrole' && $r->legacy_id == 3)->source_code, $catalogue->firstWhere(fn ($r) => $r->legacy_table === 's_jobrole' && $r->legacy_id == 2)->source_sector]);
        $this->assertSame(['S' => 3, 'O' => 2, 'E' => 2], $catalogue->groupBy('source_framework')->map->count()->sortDesc()->all());
        $this->assertNull($catalogue->first()->new_id, 'the catalogue is the shared reference: nothing new is made from it');
        $this->assertSame(0, DB::table('s_competency_activity_log')->where('sub_institute_id', 0)->count(), 'the catalogue has no organisation to audit');

        // M2 again, by another organisation's run: the catalogue is recorded ONCE
        $this->migrate(['--step' => 'M2,M3', '--tenant' => '8802', '--apply' => true]);
        $this->assertSame(7, DB::table('legacy_skill_map')->where('entity', 'catalogue_ref')->count());
        $this->assertSame($fingerprint, $this->legacyFingerprint());
    }
}
