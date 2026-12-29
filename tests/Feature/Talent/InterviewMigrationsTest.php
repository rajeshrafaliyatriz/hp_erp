<?php

namespace Tests\Feature\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * THE TWO WAVE 2 MIGRATIONS (Talent interviewer programme, 26 Dec 2026, slice S4): `2027_02_04_110000_create_talent_interview_interviewers` and
 * `2027_02_04_120000_add_scorecard_and_meeting_columns`. Both are additive, re-runnable and reversible, and neither is ever applied by a builder.
 *
 * What is proved here: on sqlite (the PHPUnit database) each runs TWICE and the second run changes nothing, `down()` removes exactly what `up()` made and keeps every row of the tables it
 * only altered, the real keys exist and are UNIQUE, the stray column of the live feedback table is left alone, and the DDL a MariaDB host would run is read as text: no JSON column, no
 * generated column, no TIMESTAMP, no foreign key, no AFTER, every key name under 64 characters, BIGINT UNSIGNED ids, utf8mb4 stated, one ALTER per table. (A real PREPARE on MariaDB 10.1 is the
 * lead's rehearsal on a `zz_probe_` copy: there is no MariaDB here.)
 */
class InterviewMigrationsTest extends TestCase
{
    private const CREATE = '2027_02_04_110000_create_talent_interview_interviewers';

    private const ALTER = '2027_02_04_120000_add_scorecard_and_meeting_columns';

    protected function setUp(): void
    {
        parent::setUp();

        // the two tables the second migration alters, as the live host has them (the stray column included)
        Schema::create('talent_evaluation_form', function ($t) {
            $t->integerIncrements('id');
            $t->integer('job_id')->nullable();
            $t->integer('candidate_id')->nullable();
            $t->mediumText('recommendation')->nullable();
            $t->unsignedBigInteger('Column 11')->nullable();
            $t->timestamps();
        });
        Schema::create('talent_interview_schedules', function ($t) {
            $t->id();
            $t->string('location', 50)->nullable();
            $t->longText('additional_notes')->nullable();
        });
        DB::table('talent_evaluation_form')->insert(['job_id' => 1, 'candidate_id' => 2, 'recommendation' => 'hire', 'Column 11' => 9]);
        DB::table('talent_interview_schedules')->insert(['location' => 'Room 2', 'additional_notes' => 'HR only']);
    }

    private function migration(string $name): Migration
    {
        return require base_path("database/migrations/{$name}.php");
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        return Schema::getColumnListing($table);
    }

    public function test_the_table_is_made_once_with_its_keys_and_a_second_run_changes_nothing(): void
    {
        $this->migration(self::CREATE)->up();

        $this->assertTrue(RecordSchema::tableExists('talent_interview_interviewers'));
        $this->assertSame(
            ['id', 'sub_institute_id', 'interview_id', 'user_id', 'guest_name', 'guest_email', 'access_id', 'passcode_nonce', 'access_expires_at', 'access_revoked_at', 'failed_attempts', 'locked_until', 'last_opened_at', 'state', 'state_note', 'state_at', 'state_by', 'notified_at', 'reminders_sent', 'last_reminded_at', 'created_by', 'created_at', 'updated_at'],
            $this->columns('talent_interview_interviewers')
        );
        foreach (['tii_access_uq', 'tii_person_uq', 'tii_guest_uq', 'tii_user_idx'] as $index) {
            $this->assertTrue(RecordSchema::indexExists('talent_interview_interviewers', $index), $index);
        }

        DB::table('talent_interview_interviewers')->insert(['sub_institute_id' => 6, 'interview_id' => 1, 'user_id' => 12]);
        $this->migration(self::CREATE)->up();   // the second run
        $this->assertSame(1, DB::table('talent_interview_interviewers')->count(), 'a second run does not touch what is there');
    }

    public function test_one_row_per_person_per_interview_and_one_guest_per_email_per_interview_is_the_databases_rule_and_nulls_repeat(): void
    {
        $this->migration(self::CREATE)->up();
        $row = fn (array $over) => DB::table('talent_interview_interviewers')->insert($over + ['sub_institute_id' => 6, 'interview_id' => 1]);

        $row(['user_id' => 12]);
        $row(['user_id' => 15]);
        $row(['user_id' => null, 'guest_email' => 'a@guest.example.test', 'access_id' => 'IV-AAAAAAAA']);
        $row(['user_id' => null, 'guest_email' => 'b@guest.example.test', 'access_id' => 'IV-BBBBBBBB']);   // NULL user ids repeat
        $row(['user_id' => 12, 'interview_id' => 2]);                                                       // the same person, another interview
        $this->assertSame(5, DB::table('talent_interview_interviewers')->count());

        foreach ([['user_id' => 12], ['user_id' => null, 'guest_email' => 'a@guest.example.test', 'access_id' => 'IV-CCCCCCCC'], ['user_id' => null, 'guest_email' => 'c@guest.example.test', 'access_id' => 'IV-AAAAAAAA']] as $duplicate) {
            try {
                $row($duplicate);
                $this->fail('the unique key let a second row in: ' . json_encode($duplicate));
            } catch (\Illuminate\Database\QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('active', DB::table('talent_interview_interviewers')->value('state'), 'the default state');
        $this->assertSame(0, (int) DB::table('talent_interview_interviewers')->value('reminders_sent'));
    }

    public function test_the_table_goes_away_with_down_and_down_twice_is_harmless(): void
    {
        $this->migration(self::CREATE)->up();
        $this->migration(self::CREATE)->down();
        $this->assertFalse(RecordSchema::tableExists('talent_interview_interviewers'));
        $this->migration(self::CREATE)->down();
        $this->assertFalse(RecordSchema::tableExists('talent_interview_interviewers'));
    }

    public function test_the_scorecard_and_meeting_columns_are_added_once_with_their_keys_and_no_row_or_stray_column_is_touched(): void
    {
        $this->migration(self::ALTER)->up();

        $this->assertSame(['id', 'job_id', 'candidate_id', 'recommendation', 'Column 11', 'created_at', 'updated_at', 'interview_id', 'participant_id', 'entered_by', 'submitted_at', 'edited_at'], $this->columns('talent_evaluation_form'));
        $this->assertSame(['id', 'location', 'additional_notes', 'mode', 'meeting_link', 'instructions'], $this->columns('talent_interview_schedules'));
        $this->assertTrue(RecordSchema::indexExists('talent_evaluation_form', 'tef_interview_idx'));
        $this->assertTrue(RecordSchema::indexExists('talent_evaluation_form', 'tef_participant_uq'));
        $this->assertSame(['hire', 9], [DB::table('talent_evaluation_form')->value('recommendation'), (int) DB::table('talent_evaluation_form')->value('Column 11')], 'the old row, and the stray column, as they were');
        $this->assertSame(['Room 2', 'HR only'], [DB::table('talent_interview_schedules')->value('location'), DB::table('talent_interview_schedules')->value('additional_notes')]);

        $this->migration(self::ALTER)->up();   // the second run
        $this->assertSame(12, count($this->columns('talent_evaluation_form')));
        $this->assertSame(1, DB::table('talent_evaluation_form')->count());
    }

    public function test_the_old_rows_keep_null_participants_and_nulls_repeat_in_the_unique_key_but_a_person_cannot_have_two(): void
    {
        $this->migration(self::ALTER)->up();
        DB::table('talent_evaluation_form')->insert(['job_id' => 1, 'candidate_id' => 3]);   // a second old row: its participant is NULL too
        $this->assertSame(2, DB::table('talent_evaluation_form')->whereNull('participant_id')->count());

        DB::table('talent_evaluation_form')->insert(['job_id' => 1, 'candidate_id' => 3, 'participant_id' => 7]);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('talent_evaluation_form')->insert(['job_id' => 1, 'candidate_id' => 3, 'participant_id' => 7]);
    }

    public function test_down_removes_exactly_what_up_made_keys_first_and_keeps_every_row(): void
    {
        $this->migration(self::ALTER)->up();
        $this->migration(self::ALTER)->down();

        $this->assertSame(['id', 'job_id', 'candidate_id', 'recommendation', 'Column 11', 'created_at', 'updated_at'], $this->columns('talent_evaluation_form'));
        $this->assertSame(['id', 'location', 'additional_notes'], $this->columns('talent_interview_schedules'));
        $this->assertFalse(RecordSchema::indexExists('talent_evaluation_form', 'tef_participant_uq'));
        $this->assertSame(1, DB::table('talent_evaluation_form')->count());
        $this->assertSame(1, DB::table('talent_interview_schedules')->count());

        $this->migration(self::ALTER)->down();   // down twice
        $this->migration(self::ALTER)->up();     // and up again: nothing is left over
        $this->assertTrue(RecordSchema::columnExists('talent_evaluation_form', 'participant_id'));
    }

    public function test_a_column_that_is_already_there_is_skipped_and_the_rest_is_still_added(): void
    {
        Schema::table('talent_interview_schedules', function ($t) {
            $t->string('mode', 16)->nullable();
        });

        $this->migration(self::ALTER)->up();

        $this->assertSame(['id', 'location', 'additional_notes', 'mode', 'meeting_link', 'instructions'], $this->columns('talent_interview_schedules'));
    }

    public function test_a_host_that_has_neither_table_to_alter_is_left_alone(): void
    {
        Schema::drop('talent_evaluation_form');
        Schema::drop('talent_interview_schedules');

        $this->migration(self::ALTER)->up();
        $this->migration(self::ALTER)->down();

        $this->assertFalse(RecordSchema::tableExists('talent_evaluation_form'));
    }

    // ---- the DDL a MariaDB 10.1 host would run, as text ------------------------------------------------------------------------------------------------------------------------

    private function ddl(object $migration, string $method, array $arguments = []): string
    {
        $call = new \ReflectionMethod($migration, $method);
        $call->setAccessible(true);

        return (string) $call->invoke($migration, ...$arguments);
    }

    /** @return list<string> */
    private function everyStatement(): array
    {
        $create = $this->migration(self::CREATE);
        $alter = $this->migration(self::ALTER);

        return [
            $this->ddl($create, 'createStatement'),
            $this->ddl($alter, 'addStatement', ['talent_evaluation_form', ['interview_id', 'participant_id', 'entered_by', 'submitted_at', 'edited_at'], ['tef_interview_idx', 'tef_participant_uq']]),
            $this->ddl($alter, 'addStatement', ['talent_interview_schedules', ['mode', 'meeting_link', 'instructions'], []]),
        ];
    }

    public function test_the_ddl_is_safe_for_mariadb_10_1(): void
    {
        foreach ($this->everyStatement() as $sql) {
            foreach (['JSON', 'GENERATED', 'TIMESTAMP', 'FOREIGN KEY', 'REFERENCES', ' AFTER ', 'OVER (', 'WITH RECURSIVE', ' CHECK '] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, strtoupper($sql), $forbidden . ' in: ' . $sql);
            }
            $this->assertMatchesRegularExpression('/^(CREATE TABLE|ALTER TABLE) `/', $sql);
            preg_match_all('/(?:UNIQUE )?KEY `([a-z_]+)`/', $sql, $names);
            foreach ($names[1] as $name) {
                $this->assertLessThanOrEqual(64, strlen($name), $name);
            }
        }

        [$create, $cards, $schedules] = $this->everyStatement();

        $this->assertStringContainsString('ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', $create);
        $this->assertStringContainsString('`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT', $create);
        $this->assertStringContainsString('`guest_email` VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL', $create, '150, so the whole unique key stays under 767 bytes');
        $this->assertStringContainsString('`access_id` VARCHAR(16) CHARACTER SET ascii', $create);
        $this->assertStringContainsString('UNIQUE KEY `tii_access_uq` (`access_id`)', $create);
        $this->assertStringContainsString('UNIQUE KEY `tii_person_uq` (`interview_id`, `user_id`)', $create);
        $this->assertStringContainsString('UNIQUE KEY `tii_guest_uq` (`interview_id`, `guest_email`)', $create);
        $this->assertStringContainsString('KEY `tii_user_idx` (`sub_institute_id`, `user_id`)', $create);
        $this->assertStringContainsString('`submitted_at`', $cards);
        $this->assertStringContainsString('`access_expires_at` DATETIME NULL', $create);

        // ONE ALTER per table, every missing object in it
        $this->assertSame(1, substr_count($cards, 'ALTER TABLE'));
        foreach (['`interview_id` BIGINT UNSIGNED NULL', '`participant_id` BIGINT UNSIGNED NULL', '`entered_by` BIGINT UNSIGNED NULL', '`submitted_at` DATETIME NULL', '`edited_at` DATETIME NULL', 'ADD KEY `tef_interview_idx` (`interview_id`)', 'ADD UNIQUE KEY `tef_participant_uq` (`participant_id`)'] as $piece) {
            $this->assertStringContainsString($piece, $cards, $piece);
        }
        $this->assertSame(1, substr_count($schedules, 'ALTER TABLE'));
        foreach (['`mode` VARCHAR(16)', '`meeting_link` VARCHAR(500)', '`instructions` TEXT'] as $piece) {
            $this->assertStringContainsString($piece, $schedules, $piece);
        }
        $this->assertStringNotContainsString('DEFAULT', explode('`instructions`', $schedules)[1], 'a TEXT column cannot have a default on MariaDB 10.1');
        $this->assertStringNotContainsString('Column 11', $cards . $schedules . $create, 'the stray column of the live feedback table is never named');
    }
}
