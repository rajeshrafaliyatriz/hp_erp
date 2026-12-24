<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\BulkRecruitingSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsBulkRecruitingWorld;
use Tests\TestCase;

/**
 * The additive migration of the bulk actions on candidates (2026_12_22_120000_add_bulk_recruiting_tables), run for real on in-memory sqlite, both ways.
 *
 * What is proved: up() adds exactly the column, the two tables and their indexes; running it twice, or after a half-finished run, is safe and loses no data; down() removes
 * exactly what up() added and nothing else, and is safe on its own repetition; the unique index really refuses the same tag twice on one candidate; and the schema-readiness
 * helper the endpoints consult (BulkRecruitingSchema) follows the schema both ways, remembering only "yes".
 *
 * MariaDB 10.1 rules (no JSON columns, 767-byte index keys) cannot be run here, so what can be checked from the file is checked: the tag is varchar(40) and no column is JSON.
 */
class BulkRecruitingMigrationTest extends TestCase
{
    use BuildsBulkRecruitingWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBulkRecruitingWorld(applyMigration: false);
    }

    protected function tearDown(): void
    {
        $this->tearDownBulkRecruitingWorld();
        parent::tearDown();
    }

    private function hasRecruiterColumn(): bool
    {
        return Schema::hasColumn('talent_job_applications', 'recruiter_id');
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        return array_map(static fn ($c) => $c['name'], Schema::getColumns($table));
    }

    public function test_before_the_migration_the_new_things_do_not_exist_and_the_helper_says_so(): void
    {
        $this->assertFalse($this->hasRecruiterColumn());
        $this->assertFalse(Schema::hasTable('talent_application_tags'));
        $this->assertFalse(Schema::hasTable('talent_candidate_messages'));

        $this->assertFalse(BulkRecruitingSchema::hasRecruiterColumn());
        $this->assertFalse(BulkRecruitingSchema::hasTagsTable());
        $this->assertFalse(BulkRecruitingSchema::hasMessagesTable());
    }

    public function test_up_adds_the_column_the_two_tables_and_their_indexes(): void
    {
        $this->bwMigration()->up();

        $this->assertTrue($this->hasRecruiterColumn());
        $recruiter = collect(Schema::getColumns('talent_job_applications'))->firstWhere('name', 'recruiter_id');
        $this->assertTrue($recruiter['nullable'], 'recruiter_id is NULL for every existing application');
        $this->assertContains('talent_job_applications_recruiter_idx', array_column(Schema::getIndexes('talent_job_applications'), 'name'));

        $this->assertSame(
            ['id', 'sub_institute_id', 'application_id', 'tag', 'created_by', 'created_at', 'updated_at'],
            $this->columnsOf('talent_application_tags')
        );
        $tag = collect(Schema::getColumns('talent_application_tags'))->firstWhere('name', 'tag');
        $this->assertSame('varchar', $tag['type_name'], 'sqlite keeps no length; the length of 40 is asserted from the file in test_the_file_asks_for_no_json_columns');
        $this->assertFalse($tag['nullable']);

        $indexes = collect(Schema::getIndexes('talent_application_tags'))->keyBy('name');
        $this->assertSame(['application_id', 'tag'], $indexes['talent_application_tags_app_tag_unique']['columns']);
        $this->assertTrue($indexes['talent_application_tags_app_tag_unique']['unique']);
        $this->assertSame(['sub_institute_id', 'tag'], $indexes['talent_application_tags_tenant_tag_idx']['columns']);
        $this->assertFalse($indexes['talent_application_tags_tenant_tag_idx']['unique']);

        $this->assertSame(
            ['id', 'sub_institute_id', 'application_id', 'batch_id', 'sent_by', 'subject', 'body', 'result', 'reason', 'created_at', 'updated_at'],
            $this->columnsOf('talent_candidate_messages')
        );
        $columns = collect(Schema::getColumns('talent_candidate_messages'))->keyBy('name');
        $this->assertFalse($columns['batch_id']['nullable']);
        $this->assertFalse($columns['result']['nullable']);
        $this->assertFalse($columns['body']['nullable']);
        $this->assertTrue($columns['reason']['nullable']);
        $this->assertTrue($columns['sent_by']['nullable']);
        $messageIndexes = collect(Schema::getIndexes('talent_candidate_messages'))->keyBy('name');
        $this->assertSame(['sub_institute_id', 'application_id'], $messageIndexes['talent_candidate_messages_tenant_app_idx']['columns']);
        $this->assertSame(['batch_id'], $messageIndexes['talent_candidate_messages_batch_idx']['columns']);

        $this->assertTrue(BulkRecruitingSchema::hasRecruiterColumn());
        $this->assertTrue(BulkRecruitingSchema::hasTagsTable());
        $this->assertTrue(BulkRecruitingSchema::hasMessagesTable());
    }

    public function test_the_file_asks_for_no_json_columns(): void
    {
        $source = (string) file_get_contents(base_path('database/migrations/2026_12_22_120000_add_bulk_recruiting_tables.php'));
        $code = preg_replace('~/\*.*?\*/~s', '', $source) ?? $source;

        $this->assertStringNotContainsString('->json(', $code);
        $this->assertStringNotContainsString('->jsonb(', $code);
        $this->assertStringNotContainsString('->generatedAs(', $code);
        // the lengths live's 767-byte index keys depend on (utf8mb4: 40 x 4 + 8 = 168 bytes per key)
        $this->assertStringContainsString("string('tag', 40)", $code);
        $this->assertStringContainsString("string('batch_id', 36)", $code);
    }

    public function test_running_up_twice_is_safe_and_keeps_every_row(): void
    {
        $this->bwMigration()->up();
        $application = $this->bwApplication();
        DB::table('talent_job_applications')->where('id', $application)->update(['recruiter_id' => 9]);
        $this->bwTag($application, 'Java');
        DB::table('talent_candidate_messages')->insert([
            'sub_institute_id' => self::ORG, 'application_id' => $application, 'batch_id' => 'b', 'subject' => 's', 'body' => 'x', 'result' => 'sent',
        ]);

        $this->bwMigration()->up();
        $this->bwMigration()->up();

        $this->assertSame(9, $this->bwRecruiterOf($application));
        $this->assertSame(['Java'], $this->bwTagsOf($application));
        $this->assertSame(1, $this->bwCount('talent_candidate_messages'));
    }

    public function test_up_finishes_a_half_finished_run(): void
    {
        // the column was added by an earlier, interrupted run; the tables were not
        Schema::table('talent_job_applications', fn ($t) => $t->unsignedBigInteger('recruiter_id')->nullable());

        $this->bwMigration()->up();

        $this->assertTrue(Schema::hasTable('talent_application_tags'));
        $this->assertTrue(Schema::hasTable('talent_candidate_messages'));
        $this->assertTrue($this->hasRecruiterColumn());
    }

    public function test_down_removes_exactly_what_up_added_and_nothing_else(): void
    {
        $before = $this->columnsOf('talent_job_applications');
        $application = $this->bwApplication(['first_name' => 'Keep', 'last_name' => 'Me']);
        $posting = (int) DB::table('talent_job_postings')->value('id');

        $this->bwMigration()->up();
        $this->bwTag($application, 'Java');
        $this->assertNotSame($before, $this->columnsOf('talent_job_applications'));

        $this->bwMigration()->down();

        $this->assertSame($before, $this->columnsOf('talent_job_applications'), 'the application table has its original columns again');
        $this->assertNotContains('talent_job_applications_recruiter_idx', array_column(Schema::getIndexes('talent_job_applications'), 'name'));
        $this->assertFalse(Schema::hasTable('talent_application_tags'));
        $this->assertFalse(Schema::hasTable('talent_candidate_messages'));

        // untouched: the rows of the table that was altered, and the other tables
        $this->assertSame('Keep', DB::table('talent_job_applications')->where('id', $application)->value('first_name'));
        $this->assertSame(1, DB::table('talent_job_postings')->where('id', $posting)->count());
        $this->assertTrue(Schema::hasTable('talent_team_members'));
        $this->assertTrue(Schema::hasTable('tbluser'));
        $this->assertFalse(BulkRecruitingSchema::hasRecruiterColumn());
    }

    public function test_down_is_safe_when_nothing_was_applied_and_when_repeated(): void
    {
        $this->bwMigration()->down();
        $this->assertFalse($this->hasRecruiterColumn());

        $this->bwMigration()->up();
        $this->bwMigration()->down();
        $this->bwMigration()->down();

        $this->assertFalse($this->hasRecruiterColumn());
        $this->assertFalse(Schema::hasTable('talent_application_tags'));
    }

    public function test_the_migration_can_be_applied_again_after_it_was_rolled_back(): void
    {
        $this->bwMigration()->up();
        $this->bwMigration()->down();
        $this->bwMigration()->up();

        $this->assertTrue($this->hasRecruiterColumn());
        $this->assertTrue(Schema::hasTable('talent_application_tags'));
    }

    public function test_the_unique_index_refuses_the_same_tag_twice_on_one_candidate_but_not_on_two(): void
    {
        $this->bwMigration()->up();
        $first = $this->bwApplication();
        $second = $this->bwApplication();

        $this->bwTag($first, 'Java');
        $this->bwTag($second, 'Java');

        $this->expectException(QueryException::class);
        $this->bwTag($first, 'Java');
    }

    public function test_the_helper_asks_again_after_a_no_so_a_migration_applied_later_is_noticed(): void
    {
        $this->assertFalse(BulkRecruitingSchema::hasTagsTable());

        $this->bwMigration()->up();

        $this->assertTrue(BulkRecruitingSchema::hasTagsTable(), 'a "no" is not remembered');
        $this->assertTrue(BulkRecruitingSchema::hasRecruiterColumn());
    }

    public function test_the_helper_remembers_a_yes_until_it_is_told_to_forget(): void
    {
        $this->bwMigration()->up();
        $this->assertTrue(BulkRecruitingSchema::hasTagsTable());

        Schema::drop('talent_application_tags');
        $this->assertTrue(BulkRecruitingSchema::hasTagsTable(), 'a yes is kept for the rest of the process');

        BulkRecruitingSchema::forget();
        $this->assertFalse(BulkRecruitingSchema::hasTagsTable());
    }
}
