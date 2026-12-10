<?php

namespace Tests\Feature;

use App\Services\Competency\LegacySkillMap;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLegacyRatingWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * L1 THE LEGACY SKILL MIGRATION, track L1-B, step M4: `php artisan legacy-skills:migrate --step=M4` (7 Dec 2026). A WRAPPER is a one-item competency (`SKILL-<skill id>`, type migrated) that a legacy rating, and
 * later a promoted role requirement, needs: the engine rates competencies, the old matrix rated skills. It is made ONLY for a skill that carries a legacy rating, in exactly the shape of the 199 rows
 * organisation 1 already has (those are REAL and stay byte-identical), and an existing wrapper is reused, never duplicated.
 *
 * What is pinned here, and why:
 *  - a dry run writes nothing and its numbers add up ("check ... OK");
 *  - --apply makes the wrappers in that shape, ONE skill item each, copies the ten detail columns only where the target is empty, READ BACK from the tables;
 *  - an existing wrapper is reused: its competency row is byte-identical afterwards, the detail it already holds is not overwritten;
 *  - an archived wrapper and a SKILL-% competency that holds the item of a different skill are never touched (held, with the reason), a skill that is deleted or archived gets nothing;
 *  - the legacy tables are exactly what they were; a second run changes nothing; a run for one organisation touches nothing of another;
 *  - the rollback removes the wrappers the run made, puts a detail row back as it was, and KEEPS a wrapper somebody has built on.
 */
class LegacySkillWrapperTest extends TestCase
{
    use BuildsLegacyRatingWorld;
    use CreatesEventStore;

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/legacy-wrappers-test-' . bin2hex(random_bytes(4));
        $this->buildRatingTables();
        $this->ratingWorld();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->imageDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->imageDir);
        parent::tearDown();
    }

    private function migrate(array $args): array
    {
        $exit = Artisan::call('legacy-skills:migrate', array_merge(['--image-dir' => $this->imageDir], $args));

        return [$exit, Artisan::output()];
    }

    /** @return array<string,int> */
    private function counts(): array
    {
        return [
            'competency' => DB::table('competency')->count(), 'item' => DB::table('competency_kasba_item')->count(), 'detail' => DB::table('competency_detail')->count(),
            'map' => DB::table('legacy_skill_map')->count(), 'refs' => DB::table('role_skill_reference')->count(), 'ratings' => DB::table('competency_kasba_rating')->count(),
        ];
    }

    private function wrapper(string $code, int $tenant = self::RT): ?object
    {
        return DB::table('competency')->where('sub_institute_id', $tenant)->where('code', $code)->first();
    }

    // ---------------------------------------------------------------- the dry run

    public function test_a_dry_run_prints_numbers_that_add_up_writes_nothing_and_sends_only_select_statements(): void
    {
        $before = $this->counts();
        $fingerprint = $this->ratingLegacyFingerprint();
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = strtolower(ltrim($query->sql));
        });

        [$exit, $text] = $this->migrate(['--step' => 'M4', '--tenant' => (string) self::RT]);

        $this->assertSame(0, $exit, $text);
        $this->assertMatchesRegularExpression('/^DRY step=M4 tenant=8811 run=dry-\d{8}-\d{6}-[0-9a-f]{4}\s*$/m', $text);
        $this->assertMatchesRegularExpression('/rated skills \.+ 5\b/', $text);
        $this->assertMatchesRegularExpression('/wrappers to create[ .]+2\b.*reused[ .]+1\b/', $text);
        $this->assertMatchesRegularExpression('/held wrapper_archived[ .]+1\b.*held wrapper_shape[ .]+1\b/', $text);
        $this->assertStringContainsString('check: 5 = 2 + 1 + 1 + 1   OK', $text);
        $this->assertStringNotContainsString('tenant=8812', $text);

        $this->assertSame($before, $this->counts(), 'a dry run writes nothing');
        $this->assertSame($fingerprint, $this->ratingLegacyFingerprint());
        foreach ($statements as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^(insert|update|delete|replace|create|alter|drop|truncate)\b/', $sql, "a dry run sent: {$sql}");
        }
        $this->assertFalse(is_dir($this->imageDir), 'a dry run saves no file');
    }

    // ---------------------------------------------------------------- the apply

    public function test_apply_makes_wrappers_in_the_shape_of_organisation_ones_199_rows_with_one_skill_item_and_the_detail_copied_where_empty(): void
    {
        $fingerprint = $this->ratingLegacyFingerprint();

        [$exit, $text] = $this->migrate(['--step' => 'M4', '--tenant' => (string) self::RT, '--apply' => true]);
        $this->assertSame(0, $exit, $text);
        $this->assertStringContainsString('legacy tables unchanged (R8): OK', $text);

        // wrappers 101 and 103 exist, in the shape of the 199 rows (read back)
        $w = $this->wrapper('SKILL-101');
        $this->assertNotNull($w);
        $this->assertSame(['Auditing and Assurance Standards', 'migrated', 'medium', 1, 'active', 1, 'Approved', null], [$w->name, $w->competency_type, $w->criticality, (int) $w->requires_assessment, $w->status, (int) $w->version, $w->approve_status, $w->framework_id]);
        $this->assertNull($w->deleted_at);
        $this->assertStringContainsString('s_users_skills #101', (string) $w->description);
        $this->assertSame(self::RT, (int) $w->sub_institute_id);

        $items = DB::table('competency_kasba_item')->where('competency_id', $w->id)->get();
        $this->assertCount(1, $items, 'ONE skill item');
        $this->assertSame(['skill', 101, 1.0, self::RT], [$items[0]->kasba_type, (int) $items[0]->item_id, (float) $items[0]->weight, (int) $items[0]->sub_institute_id]);

        $own = $this->wrapper('SKILL-103');
        $this->assertNotNull($own);
        $this->assertSame('Pending', $own->approve_status, 'the review state of the skill is copied');
        $this->assertSame(0, DB::table('competency_detail')->where('competency_id', $own->id)->count(), 'a skill with none of the ten columns gets no detail row');

        // the ten detail columns of skill 101 were copied under their new names
        $detail = DB::table('competency_detail')->where('competency_id', $w->id)->first();
        $this->assertNotNull($detail);
        $this->assertSame(['Finance', 'Basic to expert', 'audit,finance', 'Risk', null], [$detail->department, $detail->proficiency_scale, $detail->tags, $detail->related_competencies, $detail->learning_resources]);

        // nothing for the others: deleted 104, words 106 (no rating that can be migrated), archived 108, the skill 201 of the OTHER organisation
        foreach (['SKILL-104', 'SKILL-106', 'SKILL-108', 'SKILL-201'] as $code) {
            $this->assertNull($this->wrapper($code), "{$code} must not be made");
        }
        $this->assertNull($this->wrapper('SKILL-201', self::RO), 'organisation RO was not asked');

        // the map says where every skill went; held skills say why
        $map = DB::table('legacy_skill_map')->where('entity', 'skill_competency')->where('sub_institute_id', self::RT)->get()->keyBy('legacy_id');
        $this->assertSame(['competency', (int) $w->id, null], [$map[101]->new_table, (int) $map[101]->new_id, $map[101]->skip_reason]);
        $this->assertSame((int) $own->id, (int) $map[103]->new_id);
        $this->assertSame([5002, 'wrapper_reused'], [(int) $map[102]->new_id, $map[102]->skip_reason], 'an existing wrapper is mapped, and says it was reused');
        $this->assertSame([null, 'wrapper_archived'], [$map[105]->new_id, $map[105]->skip_reason]);
        $this->assertSame([null, 'wrapper_shape'], [$map[107]->new_id, $map[107]->skip_reason]);
        $this->assertCount(5, $map);
        $this->assertSame(1, DB::table('s_competency_activity_log')->where('sub_institute_id', self::RT)->where('action', 'legacy_skills_migrated')->count());

        $this->assertSame($fingerprint, $this->ratingLegacyFingerprint(), 'no legacy row changed');
    }

    public function test_an_existing_wrapper_is_reused_byte_identical_and_its_existing_detail_is_not_overwritten(): void
    {
        $wrapperBefore = json_encode(DB::table('competency')->where('id', 5002)->first());
        $itemBefore = json_encode(DB::table('competency_kasba_item')->where('id', 7002)->first());

        $this->migrate(['--step' => 'M4', '--tenant' => (string) self::RT, '--apply' => true]);

        $this->assertSame($wrapperBefore, json_encode(DB::table('competency')->where('id', 5002)->first()), 'the competency row of an existing wrapper is byte-identical');
        $this->assertSame($itemBefore, json_encode(DB::table('competency_kasba_item')->where('id', 7002)->first()));
        $this->assertSame(1, DB::table('competency')->where('sub_institute_id', self::RT)->where('code', 'SKILL-102')->count(), 'never a second SKILL-102');

        $detail = DB::table('competency_detail')->where('competency_id', 5002)->first();
        $this->assertSame('Existing department', $detail->department, 'what is there is never overwritten');
        $this->assertSame('Book A', $detail->learning_resources, 'what was empty is filled from the skill');
        $this->assertSame(1, DB::table('competency_detail')->where('competency_id', 5002)->count());
    }

    public function test_an_archived_wrapper_and_a_competency_that_does_not_hold_the_skills_own_item_are_never_touched(): void
    {
        $archived = json_encode(DB::table('competency')->where('id', 5005)->first());
        $shape = json_encode(DB::table('competency')->where('id', 5007)->first());
        $itemsBefore = DB::table('competency_kasba_item')->whereIn('competency_id', [5005, 5007])->count();

        $this->migrate(['--step' => 'M4', '--tenant' => (string) self::RT, '--apply' => true]);

        $this->assertSame($archived, json_encode(DB::table('competency')->where('id', 5005)->first()), 'an archived competency is never brought back');
        $this->assertSame($shape, json_encode(DB::table('competency')->where('id', 5007)->first()), 'a competency that holds the item of a different skill is never repaired');
        $this->assertSame($itemsBefore, DB::table('competency_kasba_item')->whereIn('competency_id', [5005, 5007])->count());
        $this->assertSame(0, DB::table('competency')->where('sub_institute_id', self::RT)->where('code', 'SKILL-105')->whereNull('deleted_at')->count());
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->migrate(['--step' => 'M4', '--tenant' => (string) self::RT, '--apply' => true]);
        $after = $this->counts();

        [$exit, $text] = $this->migrate(['--step' => 'M4', '--tenant' => (string) self::RT, '--apply' => true]);

        $this->assertSame(0, $exit, $text);
        $this->assertStringContainsString('Nothing to write', $text);
        $this->assertSame($after, $this->counts());
    }

    public function test_a_run_for_one_organisation_touches_nothing_of_another_and_the_other_gets_its_own_wrapper(): void
    {
        $this->migrate(['--step' => 'M4', '--tenant' => (string) self::RO, '--apply' => true]);

        $this->assertNotNull($this->wrapper('SKILL-201', self::RO), 'organisation RO has its own wrapper for its own skill');
        $this->assertSame(0, DB::table('competency')->where('sub_institute_id', self::RT)->where('code', 'SKILL-101')->count());
        $this->assertSame(0, DB::table('legacy_skill_map')->where('sub_institute_id', self::RT)->count());
        $this->assertSame(0, DB::table('competency_kasba_item')->where('sub_institute_id', self::RT)->where('item_id', 101)->count());
        $this->assertSame(0, (int) DB::table('competency')->where('sub_institute_id', self::RO)->where('code', 'SKILL-101')->count());
    }

    // ---------------------------------------------------------------- the rollback

    public function test_rollback_removes_the_wrappers_the_run_made_puts_the_detail_back_and_keeps_a_wrapper_somebody_built_on(): void
    {
        $detailBefore = json_encode(DB::table('competency_detail')->where('competency_id', 5002)->first());
        $this->migrate(['--step' => 'M4', '--tenant' => (string) self::RT, '--apply' => true]);
        $this->assertSame(2, DB::table('competency')->where('sub_institute_id', self::RT)->where('code', 'like', 'SKILL-10%')->whereIn('code', ['SKILL-101', 'SKILL-103'])->count());
        $summary = glob($this->imageDir . '/legacy-skills-*-summary.json');
        $this->assertCount(1, $summary);

        // HR adds a requirement for the wrapper of 103 after the run: that wrapper is built on
        $w103 = $this->wrapper('SKILL-103');
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => self::RT, 'jobrole_id' => 1, 'competency_id' => $w103->id, 'required_proficiency' => 3, 'is_mandatory' => 0]);

        [$exit, $text] = $this->migrate(['--rollback' => $summary[0]]);
        $this->assertSame(0, $exit, $text);
        $this->assertStringContainsString('would remove', $text);
        $this->assertNotNull($this->wrapper('SKILL-101'), 'a dry run of the rollback removes nothing');

        [$exit, $text] = $this->migrate(['--rollback' => $summary[0], '--apply' => true]);
        $this->assertSame(0, $exit, $text);

        $this->assertNull($this->wrapper('SKILL-101'), 'the wrapper the run made is gone');
        $this->assertSame(0, DB::table('competency_kasba_item')->where('item_id', 101)->count());
        $this->assertSame(0, DB::table('competency_detail')->where('department', 'Finance')->count(), 'its detail row is gone with it');
        $this->assertNotNull($this->wrapper('SKILL-103'), 'a wrapper with a requirement on it is KEPT');
        $this->assertSame(1, DB::table('competency_kasba_item')->where('competency_id', $w103->id)->count());
        $this->assertSame($detailBefore, json_encode(DB::table('competency_detail')->where('competency_id', 5002)->first()), 'the detail the run filled is put back as it was');
        $this->assertNotNull(DB::table('competency')->where('id', 5002)->first(), 'the existing wrapper is never removed');
        $this->assertSame(1, DB::table('legacy_skill_map')->where('entity', 'skill_competency')->where('legacy_id', 103)->count(), 'the map row of a kept wrapper stays');
        $this->assertSame(0, DB::table('legacy_skill_map')->where('entity', 'skill_competency')->where('legacy_id', 101)->count());
        $this->assertSame(0, DB::table('legacy_skill_map')->where('entity', 'skill_competency')->whereIn('legacy_id', [102, 105, 107])->count());
        $this->assertSame(1, DB::table('s_competency_activity_log')->where('action', 'legacy_skills_rolled_back')->count());
    }

    public function test_the_apply_is_refused_when_the_map_tables_are_missing_and_writes_nothing(): void
    {
        \Illuminate\Support\Facades\Schema::drop('role_skill_reference');
        $before = DB::table('competency')->count();

        [$exit, $text] = $this->migrate(['--step' => 'M4', '--tenant' => (string) self::RT, '--apply' => true]);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString(LegacySkillMap::MIGRATION, $text);
        $this->assertSame($before, DB::table('competency')->count());
    }
}
