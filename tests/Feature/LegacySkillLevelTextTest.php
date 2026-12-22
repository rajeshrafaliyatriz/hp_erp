<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLegacyRatingWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * L1 THE LEGACY SKILL MIGRATION, track L1-B, step M7: the old LEVEL TEXT (`s_skill_knowledge_ability`, `s_proficiency_levels`, `s_user_skill_application`) becomes the description of a level of the wrapper
 * competency (`competency_proficiency_levels`), 7 Dec 2026. Only for wrappers the migration made or reused, only levels 1-5.
 *
 * The rules pinned here (the audit's part 3 row, and the decisions that row left open):
 *  - ONE description per level, never a choice between two: a level whose old rows carry SEVERAL different descriptions (18 % of the real groups) is HELD (`descriptor_conflict`) and writes nothing, so
 *    the rating screens keep showing the organisation's own wording for it;
 *  - a description is at most 500 characters COUNTED AS CHARACTERS; a longer one is HELD (`descriptor_too_long`), never cut;
 *  - the statements (knowledge, ability, attitude, behaviour) and the application text become the indicators, one line each with a kind prefix; level 6 and the words Basic / Intermediate / Advanced
 *    stay in the old tables (held, with the reason); another organisation's rows are never read;
 *  - a level somebody already wrote on the wrapper is never overwritten; the legacy tables are exactly what they were; a second run changes nothing; the rollback takes back the rows it wrote and keeps
 *    one a person has edited.
 */
class LegacySkillLevelTextTest extends TestCase
{
    use BuildsLegacyRatingWorld;
    use CreatesEventStore;

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/legacy-levels-test-' . bin2hex(random_bytes(4));
        $this->buildRatingTables();
        $this->ratingWorld();
        $this->levelWorld();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->imageDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->imageDir);
        parent::tearDown();
    }

    private function levelWorld(): void
    {
        $ka = function (int $skill, ?string $level, ?string $description, string $kind, string $item, int $tenant = self::RT) {
            DB::table('s_skill_knowledge_ability')->insert(['skill_id' => $skill, 'proficiency_level' => $level, 'proficiency_description' => $description, 'classification' => $kind, 'classification_item' => $item, 'sub_institute_id' => $tenant]);
        };

        // skill 101 (the wrapper will be made): level 3 one description; level 4 two descriptions; level 5 too long; level 2 none (the levels table supplies it); 6, a word and NULL stay
        $ka(101, '3', 'Document business processes and identify gaps', 'knowledge', 'Working paper documentation');
        $ka(101, '3', 'Document business processes and identify gaps', 'knowledge', 'Industry knowledge');
        $ka(101, '3', 'Document business processes and identify gaps', 'ability', 'Communicate gaps to business process owner');
        $ka(101, '4', 'Analyse the design of business processes', 'ability', 'Review findings');
        $ka(101, '4', 'Analyse the design for the banking sector', 'knowledge', 'COSO framework');
        $ka(101, '5', str_repeat('x', 501), 'knowledge', 'A very long level');
        $ka(101, '2', null, 'knowledge', 'Basic terminology');
        $ka(101, '6', 'Evaluate implications', 'knowledge', 'Strategy');
        $ka(101, 'Basic', 'Basic words', 'knowledge', 'Words');
        $ka(101, null, null, 'knowledge', 'No level at all');
        $ka(101, '1', 'This belongs to ANOTHER organisation and must never be read', 'knowledge', 'Foreign statement', self::RO);
        DB::table('s_proficiency_levels')->insert(['skill_id' => 101, 'proficiency_level' => '2', 'description' => 'From the proficiency levels table', 'sub_institute_id' => null]);
        DB::table('s_user_skill_application')->insert(['skill' => 'Auditing and Assurance Standards', 'skill_id' => 0, 'proficiency_level' => '3', 'application' => 'Tools may include: A, B', 'sub_institute_id' => self::RT]);

        // skill 102 (its wrapper 5002 exists): level 4 already written by a person; level 2 free; level 5 exactly 500 characters, with accents (counted as characters, not bytes)
        $ka(102, '4', 'Machine text for level four', 'ability', 'Listen actively');
        $ka(102, '2', 'Pay attention to the speaker', 'ability', 'Make eye contact');
        $ka(102, '5', str_repeat('é', 500), 'attitude', 'Patience');
        DB::table('competency_proficiency_levels')->insert(['sub_institute_id' => self::RT, 'competency_id' => 5002, 'level' => 4, 'descriptor' => 'HR text', 'indicators' => null, 'created_by' => 55, 'updated_by' => 55, 'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00']);

        // skill 103: only the levels table has a text
        DB::table('s_proficiency_levels')->insert(['skill_id' => 103, 'proficiency_level' => '3', 'description' => 'Only in the levels table', 'sub_institute_id' => null]);
    }

    private function migrate(array $args): array
    {
        $exit = Artisan::call('legacy-skills:migrate', array_merge(['--image-dir' => $this->imageDir], $args));

        return [$exit, Artisan::output()];
    }

    private function wrapperId(string $code): int
    {
        return (int) DB::table('competency')->where('sub_institute_id', self::RT)->where('code', $code)->value('id');
    }

    private function level(int $competency, int $level): ?object
    {
        return DB::table('competency_proficiency_levels')->where('competency_id', $competency)->where('level', $level)->first();
    }

    public function test_a_dry_run_numbers_add_up_and_it_writes_nothing(): void
    {
        $before = DB::table('competency_proficiency_levels')->count();
        $fingerprint = $this->ratingLegacyFingerprint();

        [$exit, $text] = $this->migrate(['--step' => 'M4,M7', '--tenant' => (string) self::RT]);

        $this->assertSame(0, $exit, $text);
        $this->assertMatchesRegularExpression('/^DRY step=M7 tenant=8811 run=dry-/m', $text);
        $this->assertMatchesRegularExpression('/skill-level groups \.+ 11\b/', $text);
        $this->assertMatchesRegularExpression('/level rows to write[ .]+5\b/', $text);
        $this->assertStringContainsString('check: 11 = 5 + 6   OK', $text);
        foreach (['descriptor_conflict 1', 'descriptor_too_long 1', 'level_exists 1', 'level_out_of_scale 1', 'level_text 2'] as $held) {
            $this->assertStringContainsString($held, $text);
        }
        $this->assertSame($before, DB::table('competency_proficiency_levels')->count());
        $this->assertSame($fingerprint, $this->ratingLegacyFingerprint());
    }

    public function test_apply_writes_one_description_per_level_with_the_statements_as_indicators_and_reads_back(): void
    {
        $fingerprint = $this->ratingLegacyFingerprint();
        $hr = json_encode($this->level(5002, 4));

        [$exit, $text] = $this->migrate(['--step' => 'M4,M7', '--tenant' => (string) self::RT, '--apply' => true]);
        $this->assertSame(0, $exit, $text);
        $this->assertStringContainsString('legacy tables unchanged (R8): OK', $text);

        $w101 = $this->wrapperId('SKILL-101');
        $l3 = $this->level($w101, 3);
        $this->assertNotNull($l3);
        $this->assertSame('Document business processes and identify gaps', $l3->descriptor);
        $this->assertSame("Knowledge: Working paper documentation\nKnowledge: Industry knowledge\nAbility: Communicate gaps to business process owner\nApplication: Tools may include: A, B", $l3->indicators);
        $this->assertSame(self::RT, (int) $l3->sub_institute_id);
        $this->assertNull($l3->created_by);

        $l2 = $this->level($w101, 2);
        $this->assertSame(['From the proficiency levels table', 'Knowledge: Basic terminology'], [$l2->descriptor, $l2->indicators], 'the levels table is the fallback when the statements carry no description');

        foreach ([1, 4, 5] as $level) {
            $this->assertNull($this->level($w101, $level), "level {$level} of skill 101 writes nothing");
        }
        $this->assertSame(2, DB::table('competency_proficiency_levels')->where('competency_id', $w101)->count());
        $this->assertSame(0, DB::table('competency_proficiency_levels')->where('indicators', 'like', '%ANOTHER organisation%')->orWhere('indicators', 'like', '%Foreign%')->count(), "another organisation's rows are never read");

        // the existing wrapper: a person's level is untouched, a free level is filled, 500 characters (not bytes) fit
        $this->assertSame($hr, json_encode($this->level(5002, 4)), 'a level somebody wrote is never overwritten');
        $this->assertSame('Pay attention to the speaker', $this->level(5002, 2)->descriptor);
        $this->assertSame(500, mb_strlen((string) $this->level(5002, 5)->descriptor));

        // a skill with only a levels-table text: descriptor only
        $l = $this->level($this->wrapperId('SKILL-103'), 3);
        $this->assertSame(['Only in the levels table', null], [$l->descriptor, $l->indicators]);

        // the map
        $map = DB::table('legacy_skill_map')->where('entity', 'level_text')->where('sub_institute_id', self::RT)->get();
        $this->assertCount(11, $map);
        $this->assertSame(5, $map->whereNotNull('new_id')->count());
        $reasons = $map->whereNull('new_id')->pluck('skip_reason')->sort()->values()->all();
        $this->assertSame(['descriptor_conflict', 'descriptor_too_long', 'level_exists', 'level_out_of_scale', 'level_text', 'level_text'], $reasons);
        foreach ($map->whereNotNull('new_id') as $row) {
            $this->assertSame('competency_proficiency_levels', $row->new_table);
            $this->assertNotNull(DB::table('competency_proficiency_levels')->where('id', $row->new_id)->first());
        }

        $this->assertSame($fingerprint, $this->ratingLegacyFingerprint());
    }

    public function test_a_second_run_changes_nothing_and_another_organisation_is_not_touched(): void
    {
        $this->migrate(['--step' => 'M4,M7', '--tenant' => (string) self::RT, '--apply' => true]);
        $after = [DB::table('competency_proficiency_levels')->count(), DB::table('legacy_skill_map')->count()];

        [$exit, $text] = $this->migrate(['--step' => 'M4,M7', '--tenant' => (string) self::RT, '--apply' => true]);

        $this->assertSame(0, $exit, $text);
        $this->assertStringContainsString('Nothing to write', $text);
        $this->assertSame($after, [DB::table('competency_proficiency_levels')->count(), DB::table('legacy_skill_map')->count()]);
        $this->assertSame(0, DB::table('legacy_skill_map')->where('sub_institute_id', self::RO)->count());
    }

    public function test_rollback_takes_back_the_rows_it_wrote_and_keeps_one_a_person_has_edited(): void
    {
        $this->migrate(['--step' => 'M4,M7', '--tenant' => (string) self::RT, '--apply' => true]);
        $summaries = glob($this->imageDir . '/legacy-skills-*-summary.json');
        $w101 = $this->wrapperId('SKILL-101');
        // HR edits level 3 of skill 101 after the run
        DB::table('competency_proficiency_levels')->where('competency_id', $w101)->where('level', 3)->update(['descriptor' => 'HR improved this', 'updated_by' => 77, 'updated_at' => now()->addMinute()]);

        [$exit, $text] = $this->migrate(['--rollback' => $summaries[0], '--apply' => true]);
        $this->assertSame(0, $exit, $text);

        $this->assertSame(1, DB::table('competency_proficiency_levels')->where('competency_id', $w101)->count(), 'only the level a person edited is left');
        $this->assertSame('HR improved this', $this->level($w101, 3)->descriptor);
        $this->assertNotNull($this->level(5002, 4), 'the level written by a person before the run was never ours');
        $this->assertNull($this->level(5002, 2));
        $this->assertNull($this->level(5002, 5));
        $this->assertSame(1, DB::table('legacy_skill_map')->where('entity', 'level_text')->whereNotNull('new_id')->count(), 'the map row of the kept level stays');
    }
}
