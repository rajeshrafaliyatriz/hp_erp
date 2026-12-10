<?php

namespace Tests\Feature;

use App\Services\Competency\ProficiencyService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsLegacyRatingWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * L1 THE LEGACY SKILL MIGRATION, track L1-B, step M6: the old matrix ratings (`s_skill_matrix`) become ratings of the new model, through `RatingWriter::writeItem` and nothing else (7 Dec 2026).
 * The REAL command and the REAL writer run on in-memory tables; the world and its 19 matrix rows are described in BuildsLegacyRatingWorld.
 *
 * The owner's rules (checklist row L1): never delete a legacy row, no loss, no duplicate, no leak across organisations. What is pinned here:
 *  - EVERY matrix row gets ONE map row, migrated or held WITH A REASON (no_level, skill_deleted, wrapper_archived, newer_rating ...): 17 = 4 + 13 for organisation 8811;
 *  - a rating is written with the source `legacy_matrix` (never 'self' or 'manual'), the old time as its `rated_at`, 6 as 5 with the original in the note and the map, a NULL level SKIPPED (unmeasured
 *    is not zero), READ BACK from the rating, history and event tables and through the engine's own roll-up;
 *  - an existing rating, newer OR older, is never overwritten; rows with no organisation, no person, no such person or a skill of another organisation are held;
 *  - the legacy tables are exactly what they were; a second run changes nothing; one organisation never touches another;
 *  - held rows are looked at again (a missing wrapper that M4 makes later), a rating a person has since changed is kept by the rollback.
 */
class LegacySkillRatingTest extends TestCase
{
    use BuildsLegacyRatingWorld;
    use CreatesEventStore;

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/legacy-ratings-test-' . bin2hex(random_bytes(4));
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

    private function applyBoth(?string $tenant = null): array
    {
        return $this->migrate(['--step' => 'M4,M6', '--tenant' => $tenant ?? (string) self::RT, '--apply' => true]);
    }

    private function itemOf(int $skillId, int $tenant = self::RT): ?int
    {
        $id = DB::table('competency_kasba_item')->where('sub_institute_id', $tenant)->where('kasba_type', 'skill')->where('item_id', $skillId)->value('id');

        return $id === null ? null : (int) $id;
    }

    private function rating(int $user, int $item, int $tenant = self::RT): ?object
    {
        return DB::table('competency_kasba_rating')->where('sub_institute_id', $tenant)->where('user_id', $user)->where('kasba_item_id', $item)->first();
    }

    // ---------------------------------------------------------------- the dry run

    public function test_a_dry_run_numbers_add_up_for_every_matrix_row_and_it_writes_nothing(): void
    {
        $before = [DB::table('competency_kasba_rating')->count(), DB::table('competency_rating_history')->count(), DB::table('legacy_skill_map')->count(), DB::table('g2g_event')->count()];
        $fingerprint = $this->ratingLegacyFingerprint();
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = strtolower(ltrim($query->sql));
        });

        [$exit, $text] = $this->migrate(['--step' => 'M4,M6', '--tenant' => (string) self::RT]);

        $this->assertSame(0, $exit, $text);
        $this->assertMatchesRegularExpression('/^DRY step=M6 tenant=8811 run=dry-/m', $text);
        $this->assertMatchesRegularExpression('/legacy rows \.+ 17\b/', $text);
        $this->assertMatchesRegularExpression('/ratings to write[ .]+4\b/', $text);
        $this->assertStringContainsString('check: 17 = 4 + 13   OK', $text);
        foreach (['level_text 1', 'newer_rating 1', 'older_rating 1', 'no_level 1', 'skill_deleted 1', 'skill_archived 1', 'skill_other_tenant 1', 'person_missing 1', 'not_a_skill 1', 'superseded 1', 'legacy_deleted 1', 'wrapper_archived 1', 'wrapper_shape 1'] as $held) {
            $this->assertStringContainsString($held, $text);
        }
        $this->assertMatchesRegularExpression('/^DRY step=M6 tenant=0 run=dry-/m', $text, 'the rows with no organisation are looked at once, under organisation 0');
        $this->assertStringContainsString('check: 1 = 0 + 1   OK', $text);

        $this->assertSame($before, [DB::table('competency_kasba_rating')->count(), DB::table('competency_rating_history')->count(), DB::table('legacy_skill_map')->count(), DB::table('g2g_event')->count()]);
        $this->assertSame($fingerprint, $this->ratingLegacyFingerprint());
        foreach ($statements as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^(insert|update|delete|replace|create|alter|drop|truncate)\b/', $sql, "a dry run sent: {$sql}");
        }
    }

    // ---------------------------------------------------------------- the apply, read back

    public function test_apply_writes_the_ratings_through_the_writer_and_every_matrix_row_gets_one_map_row(): void
    {
        $this->requireRatingTime();
        $fingerprint = $this->ratingLegacyFingerprint();
        $newer = json_encode($this->rating(702, 7002));
        $older = json_encode($this->rating(704, 7002));

        [$exit, $text] = $this->applyBoth();
        $this->assertSame(0, $exit, $text);
        $this->assertStringContainsString('legacy tables unchanged (R8): OK', $text);

        $i101 = $this->itemOf(101);
        $i103 = $this->itemOf(103);
        $this->assertNotNull($i101);
        $this->assertNotNull($i103);

        // 1. the four ratings, read back
        $r1 = $this->rating(701, $i101);
        $this->assertSame([3, 'legacy_matrix', 1], [(int) $r1->rating, $r1->source, (int) $r1->source_ref_id]);
        $this->assertSame('2025-09-04 10:00:00', substr((string) $r1->rated_at, 0, 19), 'the rating carries the time of the OLD row, not the time of the migration');
        $this->assertNull($r1->assessor_id);
        $this->assertStringContainsString('old skill matrix', (string) $r1->note);

        $r2 = $this->rating(701, 7002);
        $this->assertSame([5, 'legacy_matrix', 2], [(int) $r2->rating, $r2->source, (int) $r2->source_ref_id]);
        $this->assertStringContainsString('6', (string) $r2->note, 'the original level 6 stays in the note');

        $this->assertSame(4, (int) $this->rating(702, $i101)->rating);
        $this->assertSame(5, (int) $this->rating(701, $i103)->rating);
        $this->assertSame(6, DB::table('competency_kasba_rating')->where('sub_institute_id', self::RT)->count(), '2 that existed + 4 new');
        $this->assertSame(4, DB::table('competency_kasba_rating')->where('source', 'legacy_matrix')->count());
        $this->assertSame(0, DB::table('competency_kasba_rating')->where('sub_institute_id', self::RO)->count());

        // 2. an existing rating, newer or older, is untouched
        $this->assertSame($newer, json_encode($this->rating(702, 7002)));
        $this->assertSame($older, json_encode($this->rating(704, 7002)));

        // 3. the history the writer appends, and the events: the graph hears about them, nobody is told to learn anything
        $history = DB::table('competency_rating_history')->where('source', 'legacy_matrix')->orderBy('id')->get();
        $this->assertCount(4, $history);
        $this->assertSame([null, 3, 'skill'], [$history[0]->old_rating, (int) $history[0]->new_rating, $history[0]->kasba_type]);
        $this->assertNotNull($history[0]->competency_id);
        $this->assertSame(4, DB::table('g2g_event')->where('type', 'competency_kasba_rating.changed')->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'competency.rating_changed')->count());

        // 4. the engine's own roll-up reads them
        $w101 = (int) DB::table('competency')->where('sub_institute_id', self::RT)->where('code', 'SKILL-101')->value('id');
        $roll = app(ProficiencyService::class)->rollUp(self::RT, 701, [$w101, 5002]);
        $this->assertEquals(3.0, $roll[$w101]['level']);
        $this->assertEquals(5.0, $roll[5002]['level']);

        // 5. the map: ONE row per matrix row, with the reason when held
        $map = DB::table('legacy_skill_map')->where('entity', 'rating')->where('sub_institute_id', self::RT)->get()->keyBy('legacy_id');
        $this->assertCount(17, $map);
        $this->assertSame([(int) $r1->id, null], [(int) $map[1]->new_id, $map[1]->skip_reason]);
        $this->assertSame('6', $map[2]->legacy_level, 'the 6 is kept in the map');
        $this->assertSame((int) $r2->id, (int) $map[2]->new_id);
        $held = [4 => 'no_level', 5 => 'skill_deleted', 6 => 'wrapper_archived', 7 => 'wrapper_shape', 8 => 'level_text', 9 => 'skill_other_tenant', 11 => 'person_missing', 12 => 'newer_rating',
            15 => 'not_a_skill', 16 => 'superseded', 17 => 'legacy_deleted', 18 => 'older_rating', 19 => 'skill_archived'];
        foreach ($held as $id => $reason) {
            $this->assertSame([null, $reason], [$map[$id]->new_id, $map[$id]->skip_reason], "matrix row {$id}");
        }
        $this->assertSame('no_tenant', DB::table('legacy_skill_map')->where('entity', 'rating')->where('sub_institute_id', 0)->where('legacy_id', 10)->value('skip_reason'));
        $this->assertSame(0, DB::table('legacy_skill_map')->where('entity', 'rating')->where('sub_institute_id', self::RO)->count());

        $this->assertSame($fingerprint, $this->ratingLegacyFingerprint(), 'no legacy row changed');

        // the held rows are listed by id and reason, and nothing else (never a name of a person)
        $csv = glob($this->imageDir . '/legacy-skills-*-m6-tenant8811-held.csv');
        $this->assertCount(1, $csv);
        $lines = array_filter(array_map('trim', file($csv[0])));
        $this->assertSame('legacy_id,reason', array_shift($lines));
        $this->assertCount(13, $lines);
        $this->assertContains('12,newer_rating', $lines);
        $this->assertStringNotContainsString('Person', implode(' ', $lines), 'no name of a person (the test people are called "Person nnn")');
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->requireRatingTime();
        $this->applyBoth();
        $after = [DB::table('competency_kasba_rating')->count(), DB::table('competency_rating_history')->count(), DB::table('legacy_skill_map')->count(), DB::table('g2g_event')->count(), DB::table('competency')->count()];

        [$exit, $text] = $this->applyBoth();

        $this->assertSame(0, $exit, $text);
        $this->assertStringContainsString('Nothing to write', $text);
        $this->assertSame($after, [DB::table('competency_kasba_rating')->count(), DB::table('competency_rating_history')->count(), DB::table('legacy_skill_map')->count(), DB::table('g2g_event')->count(), DB::table('competency')->count()]);
    }

    public function test_a_run_for_one_organisation_writes_only_its_own_ratings(): void
    {
        $this->requireRatingTime();
        [$exit, $text] = $this->migrate(['--step' => 'M4,M6', '--tenant' => (string) self::RO, '--apply' => true]);
        $this->assertSame(0, $exit, $text);

        $item = $this->itemOf(201, self::RO);
        $this->assertNotNull($item);
        $this->assertSame(5, (int) $this->rating(703, $item, self::RO)->rating);
        $this->assertSame(0, DB::table('competency_kasba_rating')->where('sub_institute_id', self::RT)->where('source', 'legacy_matrix')->count());
        $this->assertSame(0, DB::table('legacy_skill_map')->where('sub_institute_id', self::RT)->count());
        $this->assertSame(0, DB::table('competency')->where('sub_institute_id', self::RT)->where('code', 'SKILL-101')->count());
    }

    // ---------------------------------------------------------------- held rows are looked at again

    public function test_a_row_held_for_a_missing_wrapper_is_picked_up_after_the_wrapper_exists_and_what_was_written_is_left_alone(): void
    {
        $this->requireRatingTime();
        [$exit, $text] = $this->migrate(['--step' => 'M6', '--tenant' => (string) self::RT, '--apply' => true]);
        $this->assertSame(0, $exit, $text);

        $map = DB::table('legacy_skill_map')->where('entity', 'rating')->where('sub_institute_id', self::RT)->get()->keyBy('legacy_id');
        $this->assertSame('wrapper_missing', $map[1]->skip_reason, 'no wrapper for skill 101 yet');
        $this->assertSame('wrapper_missing', $map[14]->skip_reason);
        $this->assertNull($map[2]->skip_reason, 'the wrapper of skill 102 existed: written');
        $written = json_encode($this->rating(701, 7002));

        $this->migrate(['--step' => 'M4', '--tenant' => (string) self::RT, '--apply' => true]);
        [$exit, $text] = $this->migrate(['--step' => 'M6', '--tenant' => (string) self::RT, '--apply' => true]);
        $this->assertSame(0, $exit, $text);

        $map = DB::table('legacy_skill_map')->where('entity', 'rating')->where('sub_institute_id', self::RT)->get()->keyBy('legacy_id');
        $this->assertNull($map[1]->skip_reason);
        $this->assertNotNull($map[1]->new_id);
        $this->assertNotNull($map[3]->new_id);
        $this->assertNotNull($map[14]->new_id);
        $this->assertSame(17, $map->count(), 'still one map row per matrix row');
        $this->assertSame($written, json_encode($this->rating(701, 7002)), 'a migrated rating is never rewritten');
        $this->assertSame(4, DB::table('competency_kasba_rating')->where('source', 'legacy_matrix')->count());
    }

    // ---------------------------------------------------------------- rollback

    public function test_rollback_withdraws_the_ratings_through_the_writer_keeps_the_history_and_keeps_a_rating_a_person_changed_since(): void
    {
        $this->requireRatingTime();
        $this->applyBoth();
        $summaries = glob($this->imageDir . '/legacy-skills-*-summary.json');
        $this->assertCount(1, $summaries);

        // person 702 re-rates skill 101 themselves after the run: that rating is theirs now
        $i101 = $this->itemOf(101);
        DB::table('competency_kasba_rating')->where('user_id', 702)->where('kasba_item_id', $i101)->update(['rating' => 2, 'source' => 'self', 'updated_at' => now()]);

        [$exit, $text] = $this->migrate(['--rollback' => $summaries[0]]);
        $this->assertSame(0, $exit, $text);
        $this->assertSame(3, DB::table('competency_kasba_rating')->where('sub_institute_id', self::RT)->where('source', 'legacy_matrix')->count(), 'a dry run of the rollback removes nothing');

        [$exit, $text] = $this->migrate(['--rollback' => $summaries[0], '--apply' => true]);
        $this->assertSame(0, $exit, $text);

        $this->assertSame(0, DB::table('competency_kasba_rating')->where('source', 'legacy_matrix')->count(), 'the three ratings nobody touched are gone');
        $kept = $this->rating(702, $i101);
        $this->assertNotNull($kept, 'the rating a person changed is kept');
        $this->assertSame(['self', 2], [$kept->source, (int) $kept->rating]);
        $this->assertSame(2, DB::table('competency_kasba_rating')->where('kasba_item_id', 7002)->count(), 'the two earlier ratings are untouched');

        // the history is append-only: the four import rows stay, and each withdrawal (through RatingWriter::clearItem) adds one that says the rating went back to unmeasured
        $history = DB::table('competency_rating_history')->where('source', 'legacy_matrix')->orderBy('id')->get();
        $this->assertCount(7, $history);
        $this->assertSame(3, $history->whereNull('new_rating')->count(), 'three withdrawal rows');
        $this->assertSame(4, $history->whereNotNull('new_rating')->count(), 'the four import rows are still there');

        $this->assertSame(1, DB::table('legacy_skill_map')->where('entity', 'rating')->where('sub_institute_id', self::RT)->whereNotNull('new_id')->count(), 'the map row of the kept rating stays');
        $this->assertSame(0, DB::table('legacy_skill_map')->where('entity', 'rating')->where('sub_institute_id', self::RT)->whereNull('new_id')->count(), 'the held rows of the run are taken back');
        $this->assertSame(1, DB::table('competency')->where('sub_institute_id', self::RT)->where('code', 'SKILL-101')->count(), 'the wrapper that holds a rating a person made stays');
        $this->assertSame(0, DB::table('competency')->where('sub_institute_id', self::RT)->where('code', 'SKILL-103')->count(), 'the wrapper nobody built on goes');
    }

    // ---------------------------------------------------------------- the world without the tables

    public function test_without_the_old_matrix_the_step_says_so_and_does_nothing(): void
    {
        Schema::drop('s_skill_matrix');

        [$exit, $text] = $this->migrate(['--step' => 'M6', '--tenant' => (string) self::RT]);

        $this->assertSame(0, $exit, $text);
        $this->assertStringContainsString('s_skill_matrix', $text);
        $this->assertStringContainsString('not on this connection', $text);
    }
}
