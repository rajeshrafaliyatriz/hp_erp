<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditQuery;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\AuditViewer;
use App\Domain\Audit\LabelRegistry;
use App\Domain\Audit\Legacy\LegacyBackfill;
use App\Domain\Audit\Legacy\LegacyIds;
use App\Domain\Audit\Legacy\LegacyMapper;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE OLD AUDIT TRAILS IN THE CENTRAL LOG (track B2), ON THE IN-MEMORY DATABASE.
 *
 * Proves: a dry run writes nothing; an import is idempotent and a batch can be rolled back alone; rows with no organisation are skipped and counted; the sentence says what the old
 * row says and marks a change the old log cut at 50 characters; an old row shows in the central list and in "my activity" with `data_quality` legacy, and to nobody who may not see
 * it; the detail of an old entry is one note (and a protected value stays hidden); and a page that mixes events and old rows neither skips nor repeats a row.
 *
 * What this CANNOT prove (sqlite): the real column types and strict mode (the dev run does), FULLTEXT.
 */
class AuditLegacyTest extends TestCase
{
    use CreatesEventStore;

    private const COLUMNS = ['sub_institute_id', 'user_id', 'actor_name', 'action', 'description', 'subject_type', 'subject_id', 'subject_name', 'changes', 'created_at'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createEventStoreTable();

        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
        });

        foreach (['s_competency_activity_log' => null, 's_performance_activity_log' => 'review_id', 'talent_onboarding_activity_log' => 'journey_id'] as $table => $extra) {
            Schema::create($table, function ($t) use ($extra) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id')->nullable();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('actor_name')->nullable();
                $t->string('action');
                $t->text('description')->nullable();
                $t->string('subject_type')->nullable();
                $t->unsignedBigInteger('subject_id')->nullable();
                $t->string('subject_name')->nullable();
                $t->text('changes')->nullable();
                $t->string('created_at')->nullable();
                $t->string('updated_at')->nullable();

                if ($extra !== null) {
                    $t->unsignedBigInteger($extra)->nullable();
                }
            });
        }

        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_092000_create_g2g_audit_legacy'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        DB::table('tbluser')->insert([
            ['id' => 145, 'first_name' => 'Milan', 'last_name' => 'Baldaniya', 'user_name' => 'milan', 'sub_institute_id' => 1],
            ['id' => 77, 'first_name' => 'Asha', 'last_name' => 'Patel', 'user_name' => 'asha', 'sub_institute_id' => 1],
            ['id' => 88, 'first_name' => 'Esha', 'last_name' => 'Shah', 'user_name' => 'esha', 'sub_institute_id' => 1],
            ['id' => 99, 'first_name' => 'Other', 'last_name' => 'Tenant', 'user_name' => 'other', 'sub_institute_id' => 2],
        ]);

        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
    }

    /** The cut value of the old varchar(50) column: exactly 50 characters, not JSON. */
    private function cutChange(): string
    {
        return substr('[{"field":"status","label":"Status","old":"draft","new":"done"}]', 0, 50);
    }

    /** Four old rows in organisation 1, one in organisation 2, one with organisation 0 and one with no organisation at all. */
    private function seedOldTrails(): void
    {
        $cols = self::COLUMNS;
        $row = fn (array $v) => array_combine($cols, array_pad($v, count($cols), null));

        DB::table('s_competency_activity_log')->insert([
            $row([1, 77, 'Asha Patel', 'created_competency', 'Created competency "Teamwork"', 'competency', 5, 'Teamwork', null, '2026-08-01 10:00:00']),
            $row([1, 145, 'Milan Baldaniya', 'completed_plan_action', 'Completed plan action "Mentoring"', 'development_plan', 9, 'Mentoring', $this->cutChange(), '2026-08-02 10:00:00']),
            $row([1, null, null, 'legacy_skills_migrated', 'Legacy skill migration M3: 129 recorded, 0 updated.', 'legacy_skill_migration', null, 'Legacy skill migration', null, '2026-08-03 10:00:00']),
            $row([1, 77, 'Asha Patel', 'commented_certification', 'Original certificate sighted and filed.', 'certification', 3, null, null, '2026-08-04 10:00:00']),
            $row([2, 99, 'Other Tenant', 'created_competency', 'Created competency "Elsewhere"', 'competency', 6, 'Elsewhere', null, '2026-08-01 10:00:00']),
            $row([0, 77, 'Asha Patel', 'created_competency', 'Created competency "No organisation"', 'competency', 7, null, null, '2026-08-01 10:00:00']),
            $row([null, 77, 'Asha Patel', 'created_competency', 'Created competency "Empty organisation"', 'competency', 8, null, null, '2026-08-01 10:00:00']),
        ]);
        DB::table('s_performance_activity_log')->insert([
            $row([1, 88, 'Esha Shah', 'advanced_stage', 'moved stage from Self Review to Manager Review for Mahika Setty', 'review', 4, 'Mahika Setty', '[{"field":"stage","label":"Stage","old":"Self Review","new":"Manager Review"}]', '2026-08-02 10:00:00']),
        ]);
        DB::table('talent_onboarding_activity_log')->insert([
            $row([1, 145, 'Milan Baldaniya', 'updated_journey', 'updated onboarding journey OHB-2026-0001', 'journey', 1, null, '[{"field":"candidate_phone","label":"Phone","old":"2536147845","new":null}]', '2026-08-05 10:00:00']),
        ]);
    }

    private function backfill(bool $apply, string $batch = 'bf-20261215-100000'): array
    {
        return (new LegacyBackfill())->run(LegacyBackfill::tablesFor('all'), $apply, $batch);
    }

    /** The full tier. (An auditor: `AuditViewer::FULL_TIER` lists 'administrator', which `RoleKey::satisfies()` does not know as an alias, so only 'admin'/'auditor' reach it today.) */
    private function admin(): AuditViewer
    {
        return new AuditViewer(145, 1, 'auditor');
    }

    // ------------------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_dry_run_writes_nothing_and_counts_everything(): void
    {
        $this->seedOldTrails();

        $report = $this->backfill(false);
        $competency = $report['sources']['s_competency_activity_log'];

        $this->assertSame(0, DB::table('g2g_audit_legacy')->count(), 'a dry run does not write');
        $this->assertSame(7, $competency['rows']);
        $this->assertSame(4 + 1, $competency['imported'], 'four rows of organisation 1 and one of organisation 2 would be copied');
        $this->assertSame(2, $competency['skipped'], 'organisation 0 and an empty organisation are skipped and counted');
        $this->assertSame(1, $competency['cut']);
        $this->assertSame(1, $competency['system']);
        $this->assertSame($competency['rows'], $competency['imported'] + $competency['existing'] + $competency['skipped'], 'the reconciliation adds up');
        $this->assertNotEmpty($competency['examples']);
        $this->assertSame(7 + 1 + 1, array_sum(array_column($report['sources'], 'rows')));
    }

    public function test_an_import_is_idempotent_and_keeps_the_old_rows_words(): void
    {
        $this->seedOldTrails();

        $first = $this->backfill(true);
        $count = DB::table('g2g_audit_legacy')->count();
        $second = $this->backfill(true, 'bf-20261215-100500');

        $this->assertSame(5 + 1 + 1, $count);
        $this->assertSame($count, DB::table('g2g_audit_legacy')->count(), 'a second run adds nothing');
        $this->assertSame(0, array_sum(array_column($second['sources'], 'imported')));
        $this->assertSame($count, array_sum(array_column($second['sources'], 'existing')));
        $this->assertSame(7, array_sum(array_column($first['sources'], 'imported')));

        $row = DB::table('g2g_audit_legacy')->where('source_table', 's_competency_activity_log')->where('source_id', 1)->first();
        $this->assertSame('2026-08-01 10:00:00.000', $row->occurred_at, 'the original time');
        $this->assertSame([77, 'Asha Patel', 'user', 'competency', 'business', 'legacy', 'competency.created_competency'], [(int) $row->actor_id, $row->actor_label, $row->actor_kind, $row->module, $row->tier, $row->data_quality, $row->type]);
        $this->assertSame('Asha Patel created competency "Teamwork"', $row->summary);
        $this->assertSame([5, 'competency', 'Teamwork', null], [(int) $row->entity_id, $row->entity_type, $row->subject_label, $row->subject_user_id], 'no person is invented for a record');

        $old = json_decode($row->detail, true);
        $this->assertSame('Created competency "Teamwork"', $old['description'], 'the old words, untouched');
        $this->assertSame('2026-08-01 10:00:00', $old['created_at']);

        $this->assertSame(0, DB::table('g2g_event')->count(), 'nothing is written to the event store: no consumer can react to an old row');
    }

    public function test_an_old_row_whose_action_is_already_an_event_is_not_copied_a_second_time(): void
    {
        $this->seedOldTrails();
        $before = DB::table('s_competency_activity_log')->count();

        // One real action, made after the module joined the Audit Log: the controller wrote its old trail row AND the platform wrote a real event, seconds apart, same person.
        DB::table('s_competency_activity_log')->insert(array_combine(self::COLUMNS, [1, 77, 'Asha Patel', 'updated_framework', 'Updated framework "F"', 'framework', 2, 'F', null, '2026-12-22 10:00:03']));
        app(\App\Services\Events\EventRecorder::class)->record('competency.framework_updated', 1, 'framework', 2, 77, [], null, null, null, null, null, '2026-12-22 10:00:04.000');
        // Another action of the same person in the same module, an hour later and with no event: a genuine old-trail-only row, which must still be copied.
        DB::table('s_competency_activity_log')->insert(array_combine(self::COLUMNS, [1, 77, 'Asha Patel', 'deleted_framework', 'Deleted framework "G"', 'framework', 3, 'G', null, '2026-12-22 11:30:00']));
        // The same person in the same minute in ANOTHER organisation or another module: not the same action.
        DB::table('s_performance_activity_log')->insert(array_combine(self::COLUMNS, [1, 77, 'Asha Patel', 'advanced_stage', 'moved stage', 'review', 4, 'X', null, '2026-12-22 10:00:03']));

        $report = $this->backfill(true, 'bf-20261222-100000');

        $copied = DB::table('g2g_audit_legacy')->where('source_table', 's_competency_activity_log')->pluck('summary', 'source_id')->all();
        $texts = implode(' | ', array_map('strval', $copied));

        $this->assertStringNotContainsString('updated framework "F"', $texts, 'the action the event store already holds is not copied: the central list would show it twice');
        $this->assertStringContainsString('deleted framework "G"', $texts, 'an old row with no event beside it is still copied');
        $this->assertStringContainsString('created competency "Teamwork"', $texts, 'and so is every row from before the module joined');
        $this->assertSame(1, $report['sources']['s_competency_activity_log']['skip_reasons']['superseded_by_event'] ?? 0);
        $this->assertSame(2, DB::table('g2g_audit_legacy')->where('source_table', 's_performance_activity_log')->count(), 'both performance rows (the seeded one and the one beside the competency event) are copied: another MODULE\'s old row is not mistaken for the same action');
        $this->assertSame($before + 2, DB::table('s_competency_activity_log')->count(), 'the old table was never touched');

        // the central list shows the action once: the event, not the event plus a copy
        $titles = array_map(fn (array $e) => $e['summary'], (new AuditQuery($this->admin()))->page(['module' => 'competency', 'limit' => 100])['entries']);
        $this->assertSame(1, count(array_filter($titles, fn ($s) => str_contains((string) $s, 'framework') && ! str_contains((string) $s, 'deleted'))), implode(' || ', $titles));
    }

    public function test_a_rollback_removes_exactly_one_batch(): void
    {
        $this->seedOldTrails();
        $this->backfill(true, 'bf-20261215-100000');
        $first = DB::table('g2g_audit_legacy')->count();

        DB::table('s_competency_activity_log')->insert(array_combine(self::COLUMNS, [1, 77, 'Asha Patel', 'created_framework', 'Created framework "F"', 'framework', 2, null, null, '2026-08-06 10:00:00']));
        $second = $this->backfill(true, 'bf-20261215-110000');
        $this->assertSame(1, array_sum(array_column($second['sources'], 'imported')), 'only the new row is copied in the second batch');

        $removed = (new LegacyBackfill())->rollback('bf-20261215-100000');

        $this->assertSame($first, $removed);
        $this->assertSame(1, DB::table('g2g_audit_legacy')->count());
        $this->assertSame('bf-20261215-110000', DB::table('g2g_audit_legacy')->value('batch_id'));
        $this->assertSame(7 + 1, DB::table('s_competency_activity_log')->count(), 'the old table was never touched');
    }

    public function test_the_command_dry_runs_by_default_applies_and_rolls_back(): void
    {
        $this->seedOldTrails();

        $this->assertSame(0, Artisan::call('audit:backfill'));
        $this->assertStringContainsString('DRY RUN', Artisan::output());
        $this->assertSame(0, DB::table('g2g_audit_legacy')->count());

        $this->assertSame(0, Artisan::call('audit:backfill', ['--apply' => true, '--source' => 'competency']));
        $output = Artisan::output();
        $this->assertSame(5, DB::table('g2g_audit_legacy')->count());
        preg_match('/--rollback=(bf-\d{8}-\d{6})/', $output, $m);
        $this->assertNotEmpty($m, 'the batch id is printed');

        $this->assertSame(0, Artisan::call('audit:backfill', ['--rollback' => $m[1]]));
        $this->assertSame(0, DB::table('g2g_audit_legacy')->count());
        $this->assertSame(1, Artisan::call('audit:backfill', ['--rollback' => 'whatever']), 'not a batch id: refused');
    }

    public function test_the_sentence_says_what_the_old_row_says_and_marks_a_change_the_old_log_cut(): void
    {
        $this->seedOldTrails();
        $this->backfill(true);
        $summary = fn (int $id) => DB::table('g2g_audit_legacy')->where('source_table', 's_competency_activity_log')->where('source_id', $id)->value('summary');

        $this->assertSame('Milan Baldaniya completed plan action "Mentoring" (the old log stored only the first 50 characters of this change)', $summary(2));
        $this->assertSame('Legacy skill migration M3: 129 recorded, 0 updated.', $summary(3), 'a system row that is not a verb sentence keeps the old sentence as it is');
        $this->assertSame('Asha Patel commented certification: Original certificate sighted and filed.', $summary(4), 'free text is introduced by the action, never glued to a name');

        $valid = json_encode([['f' => str_repeat('x', 40)]]);
        $this->assertSame(50, strlen($valid));
        $mapped = LegacyMapper::map('s_competency_activity_log', (object) ['id' => 1, 'sub_institute_id' => 1, 'user_id' => 1, 'actor_name' => 'A', 'action' => 'updated_x', 'description' => 'Updated x', 'changes' => $valid, 'created_at' => '2026-08-01 10:00:00'], 'bf-x', '2026-12-15 10:00:00.000');
        $this->assertTrue($mapped['cut_but_valid']);
        $this->assertFalse($mapped['cut'], 'exactly 50 characters but complete JSON: not cut, not marked');
        $this->assertStringNotContainsString('stored only', $mapped['row']['summary']);

        $long = LegacyMapper::sentence('created_x', str_repeat('word ', 200), 'Asha', true, true);
        $this->assertLessThanOrEqual(500, mb_strlen($long), 'always fits the summary column');
        $this->assertStringEndsWith('of this change)', $long);
    }

    public function test_an_old_row_shows_in_the_central_list_in_mine_and_to_nobody_who_may_not_see_it(): void
    {
        $this->seedOldTrails();
        $this->backfill(true);

        $entries = (new AuditQuery($this->admin()))->page([])['entries'];
        $this->assertCount(6, $entries, 'organisation 1 only: 4 competency + 1 performance + 1 onboarding, and nothing of organisation 2');
        $one = collect($entries)->firstWhere('summary', 'Asha Patel created competency "Teamwork"');
        $this->assertSame('legacy', $one['data_quality']);
        $this->assertGreaterThan(LegacyIds::offset(), $one['id']);
        $this->assertSame(['competency', 'Created competency'], [$one['module']['key'], $one['action']['label']]);
        $this->assertEquals(['id' => 77, 'name' => 'Asha Patel', 'kind' => 'user', 'acting_for' => null, 'name_is_current' => false], $one['actor']);
        $this->assertSame(0, $one['change_count']);

        $mine = (new AuditQuery(new AuditViewer(77, 1, 'employee')))->page([], 'mine')['entries'];
        $this->assertSame(['Asha Patel commented certification: Original certificate sighted and filed.', 'Asha Patel created competency "Teamwork"'], array_column($mine, 'summary'), 'what I did, newest first, and nothing of anybody else');

        $this->assertCount(1, (new AuditQuery(new AuditViewer(99, 2, 'auditor')))->page([])['entries'], 'another organisation sees only its own old row');
        $employee = (new AuditQuery(new AuditViewer(88, 1, 'employee')))->page([])['entries'];
        $this->assertSame(['Esha Shah moved stage from Self Review to Manager Review for Mahika Setty'], array_column($employee, 'summary'), 'a person with no wider role sees only their own');

        // The detail: the same scope. The note, never a before/after.
        $detail = (new AuditQuery($this->admin()))->find($one['id']);
        $this->assertSame([], $detail['changes']);
        $this->assertSame('Old log entry', $detail['note']['label']);
        $this->assertStringContainsString('Created competency "Teamwork"', $detail['note']['text']);
        $this->assertSame('s_competency_activity_log', $detail['technical']['source_table']);
        $this->assertNull((new AuditQuery(new AuditViewer(88, 1, 'employee')))->find($one['id']), 'an entry of somebody else: answers like one that does not exist');
        $this->assertNull((new AuditQuery(new AuditViewer(99, 2, 'auditor')))->find($one['id']), 'an entry of another organisation: the same');
        $this->assertNotNull((new AuditQuery(new AuditViewer(77, 1, 'employee')))->find($one['id'], 'mine'), 'but the actor reads their own in "my activity"');

        $phone = collect($entries)->firstWhere('module.key', 'onboarding');
        $text = (new AuditQuery($this->admin()))->find($phone['id'])['note']['text'];
        $this->assertStringContainsString('Phone: changed (value hidden)', $text);
        $this->assertStringNotContainsString('2536147845', $text, 'a protected value is never shown');

        $facets = (new AuditQuery($this->admin()))->facets();
        $this->assertContains('competency', array_column($facets['modules'], 'key'));
        $this->assertContains('competency.created_competency', array_column($facets['actions'], 'type'));
    }

    public function test_the_filters_apply_to_the_old_rows_too(): void
    {
        $this->seedOldTrails();
        $this->backfill(true);
        $query = new AuditQuery($this->admin());

        $this->assertCount(1, $query->page(['module' => 'performance'])['entries']);
        $this->assertCount(4, $query->page(['module' => 'competency'])['entries']);
        $this->assertCount(1, $query->page(['mode' => 'automatic'])['entries'], 'the row the system did');
        $this->assertCount(5, $query->page(['mode' => 'manual'])['entries']);
        $this->assertCount(2, $query->page(['q' => 'Asha'])['entries'], 'a search finds a name in the old sentence');
        $this->assertCount(1, $query->page(['from' => '2026-08-05', 'to' => '2026-08-05', 'actor_id' => 145])['entries']);
        $this->assertCount(1, $query->page(['action' => 'performance.advanced_stage'])['entries']);
        $this->assertCount(0, $query->page(['outcome' => 'failure'])['entries']);
    }

    public function test_a_page_that_mixes_events_and_old_rows_neither_skips_nor_repeats(): void
    {
        $this->seedOldTrails();
        $this->backfill(true);

        // Events at the same instants as old rows (ties across the two sources) and between them.
        foreach (['2026-08-01 10:00:00.000', '2026-08-02 10:00:00.000', '2026-08-02 10:00:00.000', '2026-08-02 11:00:00.000', '2026-08-03 10:00:00.000', '2026-08-04 09:00:00.000', '2026-08-05 10:00:00.000'] as $n => $at) {
            DB::table('g2g_event')->insert([
                'event_uuid' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'leave.decided', 'sub_institute_id' => 1, 'entity_type' => 'leave', 'entity_id' => $n + 1,
                'actor_id' => 145, 'payload' => '{}', 'occurred_at' => $at, 'recorded_at' => $at,
            ]);
        }

        $query = new AuditQuery($this->admin());
        $all = array_column($query->page(['limit' => 100])['entries'], 'id');
        $this->assertCount(7 + 6, $all);
        $this->assertCount(13, array_unique($all));
        $this->assertSame(7, count(array_filter($all, fn ($id) => $id < LegacyIds::offset())), 'seven events');

        foreach ([1, 2, 3, 5] as $size) {
            $seen = [];
            $cursor = null;
            $steps = 0;

            do {
                $page = $query->page(['limit' => $size, 'cursor' => $cursor]);
                $seen = array_merge($seen, array_column($page['entries'], 'id'));
                $cursor = $page['next_cursor'];
            } while ($cursor !== null && ++$steps < 40); // a cursor that does not advance must fail the test, not hang it

            $this->assertSame($all, $seen, "limit {$size}: the same rows in the same order, none skipped, none twice");
        }

        $times = array_column($query->page(['limit' => 100])['entries'], 'occurred_at');
        $sorted = $times;
        rsort($sorted);
        $this->assertSame($sorted, $times, 'newest first across both sources');
    }

    public function test_without_the_copy_table_the_api_behaves_as_before(): void
    {
        Schema::drop('g2g_audit_legacy');
        AuditSchema::flush();

        DB::table('g2g_event')->insert([
            'event_uuid' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'leave.decided', 'sub_institute_id' => 1, 'entity_type' => 'leave', 'entity_id' => 1,
            'actor_id' => 145, 'payload' => '{}', 'occurred_at' => '2026-08-01 10:00:00.000', 'recorded_at' => '2026-08-01 10:00:00.000',
        ]);

        $query = new AuditQuery($this->admin());
        $page = $query->page(['limit' => 5]);

        $this->assertFalse(AuditSchema::hasLegacyTable());
        $this->assertCount(1, $page['entries']);
        $this->assertNull($page['next_cursor']);
        $this->assertNull($query->find(LegacyIds::toEntryId(1)), 'an old-entry id on a host without the copy is just not found');
        $this->assertCount(1, $query->page(['cursor' => rtrim(strtr(base64_encode(json_encode(['2026-09-01 00:00:00.000', 99])), '+/', '-_'), '=')])['entries'], 'a cursor of the older two-part form still works');
        $this->assertSame(0, Artisan::call('audit:backfill'), 'a dry run needs only the old tables');
        $this->assertSame(1, Artisan::call('audit:backfill', ['--apply' => true]), 'applying without the copy table is refused');
    }
}
