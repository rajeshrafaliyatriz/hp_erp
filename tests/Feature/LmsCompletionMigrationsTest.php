<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * S1 (9 Dec 2026): the three additive migrations - up, a guarded repeat, down - on the in-memory SQLite database (the only database this test touches). On MariaDB 10.1 the same
 * files take the information_schema branches; the DDL is plain Blueprint (no JSON, constant default, no foreign keys).
 */
class LmsCompletionMigrationsTest extends TestCase
{
    private const SETTINGS = '2027_01_10_095000_add_sessions_count_to_lms_course_settings';

    private const ENROLMENT = '2027_01_10_095100_add_completed_at_to_lms_course_enroll';

    private const HISTORY = '2027_01_10_095200_create_lms_course_completion_history_table';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('lms_course_settings', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('course_id')->unique();
            $t->unsignedTinyInteger('passing_score')->nullable();
        });
        Schema::create('lms_course_enroll', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id')->default(0);
            $t->string('status')->default('enrolled');
            $t->date('end_date')->nullable();
        });
    }

    private function migration(string $name): object
    {
        return require base_path('database/migrations/' . $name . '.php');
    }

    public function test_sessions_count_is_added_with_the_default_of_today_and_existing_rows_keep_todays_behaviour(): void
    {
        DB::table('lms_course_settings')->insert(['course_id' => 7, 'passing_score' => 60]);
        $this->assertFalse(Schema::hasColumn('lms_course_settings', 'sessions_count'));

        $this->migration(self::SETTINGS)->up();

        $this->assertTrue(Schema::hasColumn('lms_course_settings', 'sessions_count'));
        $this->assertSame(1, (int) DB::table('lms_course_settings')->where('course_id', 7)->value('sessions_count'), 'an existing row counts sessions, as it always did');
        $this->assertSame(60, (int) DB::table('lms_course_settings')->where('course_id', 7)->value('passing_score'), 'no other data moved');

        DB::table('lms_course_settings')->insert(['course_id' => 8]);
        $this->assertSame(1, (int) DB::table('lms_course_settings')->where('course_id', 8)->value('sessions_count'), 'a new row defaults to on');
    }

    public function test_completed_at_is_added_nullable_and_the_deadline_is_untouched(): void
    {
        DB::table('lms_course_enroll')->insert(['user_id' => 63, 'status' => 'completed', 'end_date' => '2026-12-31']);

        $this->migration(self::ENROLMENT)->up();

        $this->assertTrue(Schema::hasColumn('lms_course_enroll', 'completed_at'));
        $row = DB::table('lms_course_enroll')->first();
        $this->assertNull($row->completed_at, 'a row completed before this ran keeps NULL: no data is invented');
        $this->assertSame('2026-12-31', $row->end_date);
    }

    public function test_the_history_table_has_the_agreed_columns_and_its_index(): void
    {
        $this->migration(self::HISTORY)->up();

        $this->assertTrue(Schema::hasTable('lms_course_completion_history'));
        $columns = Schema::getColumnListing('lms_course_completion_history');
        $this->assertEqualsCanonicalizing(['id', 'sub_institute_id', 'user_id', 'course_id', 'course_version', 'completed_at', 'source', 'certificate_id', 'created_at'], $columns, 'no updated_at, no deleted_at: append-only');

        $indexes = collect(Schema::getIndexes('lms_course_completion_history'))->keyBy('name');
        $this->assertTrue($indexes->has('idx_lcch_user_course'));
        $this->assertSame(['sub_institute_id', 'user_id', 'course_id'], $indexes['idx_lcch_user_course']['columns']);

        DB::table('lms_course_completion_history')->insert(['sub_institute_id' => 7701, 'user_id' => 63, 'course_id' => 100, 'completed_at' => '2026-12-09 10:00:00', 'source' => 'lessons_only']);
        $row = DB::table('lms_course_completion_history')->first();
        $this->assertNull($row->course_version);
        $this->assertNull($row->certificate_id);
    }

    public function test_every_migration_is_guarded_a_second_up_changes_nothing_and_a_row_survives_it(): void
    {
        foreach ([self::SETTINGS, self::ENROLMENT, self::HISTORY] as $name) {
            $this->migration($name)->up();
        }
        DB::table('lms_course_settings')->insert(['course_id' => 9, 'sessions_count' => 0]);
        DB::table('lms_course_enroll')->insert(['user_id' => 63, 'status' => 'completed', 'completed_at' => '2026-12-09 10:00:00']);
        DB::table('lms_course_completion_history')->insert(['sub_institute_id' => 7701, 'user_id' => 63, 'course_id' => 100, 'completed_at' => '2026-12-09 10:00:00', 'source' => 'override']);

        foreach ([self::SETTINGS, self::ENROLMENT, self::HISTORY] as $name) {
            $this->migration($name)->up();   // a second run: no error, nothing dropped, nothing duplicated
        }

        $this->assertSame(0, (int) DB::table('lms_course_settings')->where('course_id', 9)->value('sessions_count'));
        $this->assertSame('2026-12-09 10:00:00', DB::table('lms_course_enroll')->value('completed_at'));
        $this->assertSame(1, DB::table('lms_course_completion_history')->count());
    }

    public function test_down_removes_only_what_up_added_and_a_second_down_is_harmless(): void
    {
        foreach ([self::SETTINGS, self::ENROLMENT, self::HISTORY] as $name) {
            $this->migration($name)->up();
        }

        foreach ([self::SETTINGS, self::ENROLMENT, self::HISTORY] as $name) {
            $this->migration($name)->down();
            $this->migration($name)->down();
        }

        $this->assertFalse(Schema::hasColumn('lms_course_settings', 'sessions_count'));
        $this->assertFalse(Schema::hasColumn('lms_course_enroll', 'completed_at'));
        $this->assertFalse(Schema::hasTable('lms_course_completion_history'));
        // the columns that were there before are still there
        $this->assertTrue(Schema::hasColumn('lms_course_settings', 'passing_score'));
        $this->assertTrue(Schema::hasColumn('lms_course_enroll', 'end_date'));
    }
}
