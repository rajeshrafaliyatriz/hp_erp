<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController;
use App\Support\Competency\CompetencyDetails;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Competency details: type them, save them, read them back (FO3, decision DEC12 = "store them"; gap GAP7 "forms silently throw data away").
 *
 * The Competency form showed ten fields - department, a proficiency-scale note, business link, learning resources, assessment method, certifications, experience,
 * SOP link, related competencies, tags - and the server threw all ten away (the `competency` table has no column for them). They now live in a 1:1 side table
 * (`competency_detail`, built here by the DRAFT migration itself, so the code and the migration cannot drift apart).
 *
 * The REAL `store`, `update`, `show` and `clone` are driven; only the login lookup is replaced by a subclass. In-memory sqlite. Tenant ids 6101 / 6102 are sentinels.
 *
 * What is pinned, and why:
 *  - post then read: all ten values, each different, come back exactly - and each sits in ITS column (a value in the wrong column cannot hide);
 *  - an edit that does not carry the keys leaves the stored values alone (an older front end must not blank stored details), and one key changes only that key;
 *  - an explicit empty string - or null, which is what Laravel's ConvertEmptyStringsToNull turns it into on the wire - clears one field and only that one;
 *  - the table is NOT there yet (a back end deployed before the migration): store / update / show still work exactly as before, with no `details` block;
 *  - another organisation's competency is not found and nothing is written for it;
 *  - a clone keeps the details; a change writes ONE audit row and a re-send writes none; a failing audit never fails the save; a value over its limit is refused, not cut.
 */
class CompetencyDetailsTest extends TestCase
{
    private const T = 6101;

    private const OTHER = 6102;

    private const MIGRATION = '2027_01_10_090500_create_competency_detail_table.php';

    /** Ten different values, so a value that lands in the wrong column fails the comparison. */
    private const TYPED = [
        'department' => 'Operations',
        'proficiency_scale' => '1-5 level scale',
        'business_link' => 'https://example.test/business',
        'learning_resources' => 'Course A; guide B',
        'assessment_method' => 'Observation and MCQ',
        'certifications' => 'PMP, ITIL 4',
        'experience_projects' => 'Two migrations',
        'sop_link' => 'https://example.test/sop',
        'related_competencies' => 'Negotiation, Coaching',
        'tags' => 'core, leadership',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('framework_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code');
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('competency_type')->nullable();
            $t->string('criticality')->nullable();
            $t->string('status')->default('active');
            $t->string('approve_status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_frameworks', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
        });
        Schema::create('competency_kasba_item', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type')->default('skill');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
            $t->decimal('weight', 5, 2)->default(1);
            $t->timestamps();
        });
        Schema::create('competency_kasba_rating', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
        });
        Schema::create('competency_proficiency_levels', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedTinyInteger('level');
            $t->text('descriptor')->nullable();
            $t->text('indicators')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('s_proficiency_levels', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('proficiency_type')->nullable();
            $t->text('description')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('user_name')->nullable();
        });
        Schema::create('s_competency_activity_log', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name')->nullable();
            $t->string('action');
            $t->text('description')->nullable();
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name')->nullable();
            $t->text('changes')->nullable();
            $t->timestamps();
        });
        DB::table('tbluser')->insert(['id' => 7, 'first_name' => 'Hira', 'last_name' => 'Manager']);
    }

    /** Builds the side table with the DRAFT migration - or, once the lead has moved it, the real one. */
    private function withDetailsTable(): void
    {
        $real = database_path('migrations/' . self::MIGRATION);
        $path = is_file($real) ? $real : base_path('Docs/capability-intelligence/tracks/2026-12-05/A-fo3/migration-draft/' . self::MIGRATION);
        (require $path)->up();
    }

    private function controller(int $tenant): CompetencyLibraryCrudController
    {
        $controller = new class extends CompetencyLibraryCrudController {
            public int $tenant = 0;

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => 7];
            }
        };
        $controller->tenant = $tenant;

        return $controller;
    }

    private function reply($response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    }

    private function saveNew(array $payload, int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->store(Request::create('/x', 'POST', $payload)));
    }

    private function saveEdit(int $id, array $payload, int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->update(Request::create('/x', 'PUT', $payload), $id));
    }

    private function readBack(int $id, int $tenant = self::T): array
    {
        return $this->reply($this->controller($tenant)->show(Request::create('/x', 'GET'), $id));
    }

    private function details(int $id, int $tenant = self::T): ?array
    {
        return $this->readBack($id, $tenant)['body']['data']['details'] ?? null;
    }

    /** A competency saved through the real store, carrying all ten details. */
    private function withTen(string $name = 'Stakeholder Management', int $tenant = self::T): int
    {
        $this->withDetailsTable();
        $made = $this->saveNew(['name' => $name, 'details' => self::TYPED], $tenant);
        $this->assertSame(201, $made['status']);

        return (int) $made['body']['data']['id'];
    }

    public function test_ten_fields_typed_on_create_are_stored_and_read_back_exactly_each_in_its_own_column(): void
    {
        $this->withDetailsTable();

        $made = $this->saveNew(['name' => 'Stakeholder Management', 'description' => 'Builds relationships.', 'details' => self::TYPED]);

        $this->assertSame(201, $made['status']);
        $this->assertTrue($made['body']['data']['details_stored']);
        $id = (int) $made['body']['data']['id'];

        $read = $this->readBack($id);
        $this->assertSame(200, $read['status']);
        $this->assertSame(self::TYPED, $read['body']['data']['details'], 'what was typed must come back, every key');
        $this->assertSame('Builds relationships.', $read['body']['data']['description'], 'the core fields are untouched by the new block');

        $row = (array) DB::table('competency_detail')->first();
        foreach (self::TYPED as $key => $value) {
            $this->assertSame($value, $row[$key], "column {$key}");
        }
        $this->assertSame(1, DB::table('competency_detail')->count());
        $this->assertSame(self::T, (int) $row['sub_institute_id']);
        $this->assertSame($id, (int) $row['competency_id']);
    }

    public function test_a_competency_made_through_the_store_is_active_and_never_carries_the_illegal_status_one(): void
    {
        $this->withDetailsTable();

        $made = $this->saveNew(['name' => 'Status Check']);

        $this->assertSame(201, $made['status']);
        $this->assertSame('active', (string) DB::table('competency')->where('id', (int) $made['body']['data']['id'])->value('status'));
    }

    public function test_update_normalizes_legacy_numeric_active_status_to_the_lifecycle_word(): void
    {
        $this->withDetailsTable();

        $made = $this->saveNew(['name' => 'Status Update Check']);
        $id = (int) $made['body']['data']['id'];

        $updated = $this->saveEdit($id, ['status' => 1]);

        $this->assertSame(200, $updated['status']);
        $this->assertSame('active', (string) DB::table('competency')->where('id', $id)->value('status'));
    }

    public function test_a_competency_nobody_has_filled_in_still_carries_the_block_of_ten_empty_values(): void
    {
        // the situation of every competency that exists today, the moment the migration has run: there is no details row for it yet
        $this->withDetailsTable();
        $made = $this->saveNew(['name' => 'Written before the details existed']);
        $this->assertArrayNotHasKey('details_stored', $made['body']['data'], 'a request without details answers as it always did');

        $read = $this->readBack((int) $made['body']['data']['id']);

        $this->assertSame(array_fill_keys(array_keys(self::TYPED), null), $read['body']['data']['details'], 'the block is what tells the form this server keeps them');
        $this->assertSame(0, DB::table('competency_detail')->count(), 'and reading it creates nothing');
    }

    public function test_the_table_the_migration_builds_has_every_column_the_code_writes(): void
    {
        $this->withDetailsTable();

        $columns = Schema::getColumnListing('competency_detail');
        foreach (CompetencyDetails::requiredColumns() as $column) {
            $this->assertContains($column, $columns);
        }
        $this->assertTrue(CompetencyDetails::available());
    }

    public function test_an_edit_that_does_not_carry_the_details_leaves_every_stored_value_alone_and_one_key_changes_only_itself(): void
    {
        $id = $this->withTen();

        // an older front end: no `details` at all
        $this->assertSame(200, $this->saveEdit($id, ['name' => 'Renamed', 'description' => 'New text'])['status']);
        $this->assertSame(self::TYPED, $this->details($id), 'an edit without the keys must not blank them');

        // an empty block says nothing either
        $this->assertSame(200, $this->saveEdit($id, ['details' => []])['status']);
        $this->assertSame(self::TYPED, $this->details($id));

        // one key: only that key moves
        $this->assertSame(200, $this->saveEdit($id, ['details' => ['tags' => 'new tag']])['status']);
        $expected = self::TYPED;
        $expected['tags'] = 'new tag';
        $this->assertSame($expected, $this->details($id));
    }

    public function test_an_empty_string_or_null_clears_one_field_and_only_that_one(): void
    {
        $id = $this->withTen();

        // '' is what the form sends; null is what Laravel's ConvertEmptyStringsToNull makes of it on the wire; spaces are nothing
        $this->assertSame(200, $this->saveEdit($id, ['details' => ['tags' => '', 'sop_link' => null, 'department' => '   ']])['status']);

        $expected = self::TYPED;
        $expected['tags'] = null;
        $expected['sop_link'] = null;
        $expected['department'] = null;
        $this->assertSame($expected, $this->details($id));
        $this->assertNull(DB::table('competency_detail')->value('tags'), 'cleared means NULL, not an empty string');
    }

    public function test_without_the_side_table_store_update_and_show_work_exactly_as_before_and_the_details_block_is_absent(): void
    {
        // the back end is deployed and the migration has NOT run: no withDetailsTable()
        $plain = $this->saveNew(['name' => 'Coaching']);
        $this->assertSame(201, $plain['status']);
        $this->assertSame(['id', 'items_created'], array_keys($plain['body']['data']), 'a request without details answers exactly as it did');
        $id = (int) $plain['body']['data']['id'];

        $asked = $this->saveNew(['name' => 'Mentoring', 'details' => ['tags' => 'x']]);
        $this->assertSame(201, $asked['status'], 'asking for details with no table must not be a 500');
        $this->assertSame('Mentoring', DB::table('competency')->where('id', $asked['body']['data']['id'])->value('name'));
        $this->assertFalse($asked['body']['data']['details_stored'], 'and it must say they were not stored');
        $this->assertStringContainsString('details', $asked['body']['message']);

        $read = $this->readBack($id);
        $this->assertSame(200, $read['status']);
        $this->assertArrayNotHasKey('details', $read['body']['data']);

        $edit = $this->saveEdit($id, ['name' => 'Coaching 2']);
        $this->assertSame(200, $edit['status']);
        $this->assertSame('Competency updated.', $edit['body']['message']);
        $this->assertSame(['id' => $id, 'items_written' => null], $edit['body']['data']);

        $edit = $this->saveEdit($id, ['details' => ['tags' => 'y']]);
        $this->assertSame(200, $edit['status']);
        $this->assertFalse($edit['body']['data']['details_stored']);

        $this->assertFalse(Schema::hasTable('competency_detail'), 'nothing may create the table behind the migration\'s back');
        $this->assertFalse(CompetencyDetails::available());
        $this->assertSame(['details' => null, 'attachments' => []], CompetencyDetails::forDrawer($id, self::T));
    }

    public function test_another_organisations_competency_is_not_found_and_nothing_is_written_for_it(): void
    {
        $theirs = $this->withTen('Their competency', self::OTHER);
        $this->assertSame(1, DB::table('competency_detail')->count());

        $this->assertSame(404, $this->readBack($theirs)['status']);
        $this->assertSame(404, $this->saveEdit($theirs, ['details' => ['tags' => 'hijack']])['status']);

        $this->assertSame(self::TYPED, $this->details($theirs, self::OTHER), 'their details are untouched');
        $this->assertSame(1, DB::table('competency_detail')->count());
    }

    public function test_a_clone_carries_the_details_and_leaves_the_original_alone(): void
    {
        $id = $this->withTen();

        $copy = $this->reply($this->controller(self::T)->clone(Request::create('/x', 'POST', []), $id));

        $this->assertSame(200, $copy['status']);
        $copyId = (int) $copy['body']['data']['id'];
        $this->assertNotSame($id, $copyId);
        $this->assertSame(self::TYPED, $this->details($copyId), 'a copy that silently drops the details would be the same data loss');
        $this->assertSame(self::TYPED, $this->details($id));
        $this->assertSame(2, DB::table('competency_detail')->count());
    }

    public function test_a_change_writes_one_audit_row_naming_what_changed_and_a_resend_writes_none(): void
    {
        $id = $this->withTen();
        $this->assertSame(0, DB::table('s_competency_activity_log')->count());

        $this->saveEdit($id, ['details' => ['tags' => 'a, b', 'department' => 'Finance']]);

        $rows = DB::table('s_competency_activity_log')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('updated_competency_details', $rows[0]->action);
        $this->assertSame('competency', $rows[0]->subject_type);
        $this->assertSame($id, (int) $rows[0]->subject_id);
        $this->assertSame('Stakeholder Management', $rows[0]->subject_name);
        $this->assertSame('Hira Manager', $rows[0]->actor_name);
        // The real `changes` column is varchar(50) on dev AND live (all 612 stored values are cut at 50): a field-by-field diff cannot be stored there, so it must not be written there.
        // The readable diff is in `description` (text) - the old and the new value of exactly the two fields that changed, and nothing about the others.
        $this->assertTrue($rows[0]->changes === null || mb_strlen((string) $rows[0]->changes) <= 50, 'changes must fit the real varchar(50) column');
        $description = (string) $rows[0]->description;
        $this->assertStringContainsString('Tags: "core, leadership" -> "a, b"', $description);
        $this->assertStringContainsString('Department:', $description);
        $this->assertStringContainsString('"Finance"', $description);
        $this->assertStringNotContainsString('SOP', $description, 'only what changed is named');

        // the same values again, and an edit with no details at all
        $this->saveEdit($id, ['details' => ['tags' => 'a, b', 'department' => 'Finance']]);
        $this->saveEdit($id, ['name' => 'Renamed']);
        $this->assertSame(1, DB::table('s_competency_activity_log')->count(), 'nothing changed, nothing logged');
    }

    public function test_a_failing_audit_write_does_not_fail_the_save(): void
    {
        $id = $this->withTen();
        Schema::drop('s_competency_activity_log');

        $edit = $this->saveEdit($id, ['details' => ['tags' => 'saved anyway']]);

        $this->assertSame(200, $edit['status']);
        $this->assertSame('saved anyway', $this->details($id)['tags']);
    }

    public function test_a_value_over_its_limit_is_refused_not_silently_cut_and_the_limit_itself_is_kept_whole(): void
    {
        $id = $this->withTen();

        // live MariaDB is not strict and would cut an over-long value without a word, so the validator is the guard
        $tooLong = $this->saveEdit($id, ['details' => ['learning_resources' => str_repeat('L', 2001)]]);
        $this->assertSame(422, $tooLong['status']);
        $this->assertStringContainsString('Learning resources', $tooLong['body']['message']);
        $this->assertSame(422, $this->saveEdit($id, ['details' => ['department' => str_repeat('D', 192)]])['status']);
        $this->assertSame(self::TYPED, $this->details($id), 'a refused save changes nothing');

        $this->assertSame(200, $this->saveEdit($id, ['details' => ['learning_resources' => str_repeat('L', 2000), 'department' => str_repeat('D', 191)]])['status']);
        $stored = $this->details($id);
        $this->assertSame(2000, mb_strlen($stored['learning_resources']));
        $this->assertSame(191, mb_strlen($stored['department']));
    }

    public function test_the_drawer_attachments_are_built_from_the_stored_fields_in_a_fixed_order_and_skip_the_empty_ones(): void
    {
        $this->withDetailsTable();
        $made = $this->saveNew(['name' => 'Coaching', 'details' => [
            'department' => 'Operations', 'sop_link' => 'https://example.test/sop', 'learning_resources' => 'Course A', 'tags' => '',
        ]]);
        $id = (int) $made['body']['data']['id'];

        $drawer = CompetencyDetails::forDrawer($id, self::T);

        $this->assertSame([
            ['type' => 'Learning resources', 'value' => 'Course A'],
            ['type' => 'SOP and practice link', 'value' => 'https://example.test/sop'],
        ], $drawer['attachments']);
        $this->assertSame('Operations', $drawer['details']['department']);
        $this->assertNull($drawer['details']['tags']);
    }
}
