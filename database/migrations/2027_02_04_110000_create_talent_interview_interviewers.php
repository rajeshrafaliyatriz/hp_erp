<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recruitment > Interviews: WHO IS ON AN INTERVIEW, one row per person per interview (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4; plan, migration ledger row 3).
 *
 *   talent_interview_interviewers   NEW. One row for every PERSON on an interview: an employee (`user_id` set, a derived index of the schedule's own `interviewer_id` list, written by
 *                                   App\Services\Talent\InterviewRoster) or an outside guest (`user_id` NULL, the row is the primary store: slice S5 adds them). The row is what a scorecard, a
 *                                   reminder and a "did not attend" hang on, so feedback has an author and an interview for the first time.
 *
 * The guest columns (`access_id`, `passcode_nonce`, `access_expires_at`, `access_revoked_at`, `failed_attempts`, `locked_until`, `last_opened_at`) are made NOW so that slice S5 needs no second
 * ALTER. The passcode is never stored: it is derived from the application key, the participant and `passcode_nonce`.
 *
 * Keys (the three UNIQUE ones are what makes "one row per person per interview" a fact of the database and not a hope of the code):
 *   tii_access_uq   (access_id)                     a guest's id, not secret; NULL for employees (NULLs repeat)
 *   tii_person_uq   (interview_id, user_id)         one row per employee per interview; NULLs repeat for guests
 *   tii_guest_uq    (interview_id, guest_email)     one row per guest e-mail per interview; NULLs repeat for employees. `guest_email` is VARCHAR(150) so the key is 8 + 600 bytes
 *   tii_user_idx    (sub_institute_id, user_id)     the "My interviews" lookup
 *
 * Live is MariaDB 10.1.48: plain types only (no JSON column, no generated column, no CTE), no foreign key (`interview_id` points at talent_interview_schedules, `user_id` at tbluser, loosely),
 * BIGINT UNSIGNED ids like the sibling tables, DATETIME (never TIMESTAMP: 10.1 gives a TIMESTAMP an implicit ON UPDATE), the string columns say their character set (utf8mb4 / utf8mb4_unicode_ci,
 * and ascii for the two access columns, which hold nothing but letters and digits), every key name is under 64 characters and no single key column is over 767 bytes. No data is written. The table is
 * probed first (information_schema through RecordSchema; sqlite for the PHPUnit database), so a second run changes nothing; `down()` drops exactly the table `up()` made.
 *
 * Code that reads the table tolerates its absence (RecordSchema::hasTable), so the application can be deployed before this file runs: until then the interviews are found the way they always
 * were (the schedule's own list), the HR Interviews tab and the old POST /evaluation path work unchanged, and nothing about pending feedback is tracked.
 *
 *   php artisan migrate --path=database/migrations/2027_02_04_110000_create_talent_interview_interviewers.php --pretend
 *   (only the lead applies it, after the owner's go and a zz_probe_ rehearsal; a builder never runs it against a real database)
 *
 * WHAT THE LEAD READS FROM THE LIVE DATABASE BEFORE APPLYING:
 *   SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'talent_interview_interviewers';   -- 0
 *   then, AFTER applying, run the hand-run backfill: php artisan talent:interviewers-backfill --tenant=<id> --dry-run
 */
return new class extends Migration
{
    private const TABLE = 'talent_interview_interviewers';

    public function up(): void
    {
        if (RecordSchema::tableExists(self::TABLE)) {
            return;
        }

        $this->onMariaDb() ? DB::statement($this->createStatement()) : $this->createPortable();
    }

    public function down(): void
    {
        if (! RecordSchema::tableExists(self::TABLE)) {
            return;
        }

        Schema::drop(self::TABLE);
    }

    // ─── MariaDB / MySQL ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The one CREATE TABLE (a test reads it to prove it holds no JSON, no generated column, no TIMESTAMP and no foreign key). */
    private function createStatement(): string
    {
        return 'CREATE TABLE `' . self::TABLE . '` ('
            . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`sub_institute_id` BIGINT UNSIGNED NOT NULL, '
            . '`interview_id` BIGINT UNSIGNED NOT NULL, '
            . '`user_id` BIGINT UNSIGNED NULL, '
            . '`guest_name` VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL, '
            . '`guest_email` VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL, '
            . '`access_id` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_general_ci NULL, '
            . '`passcode_nonce` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_general_ci NULL, '
            . '`access_expires_at` DATETIME NULL, '
            . '`access_revoked_at` DATETIME NULL, '
            . '`failed_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0, '
            . '`locked_until` DATETIME NULL, '
            . '`last_opened_at` DATETIME NULL, '
            . "`state` VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active', "
            . '`state_note` VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL, '
            . '`state_at` DATETIME NULL, '
            . '`state_by` BIGINT UNSIGNED NULL, '
            . '`notified_at` DATETIME NULL, '
            . '`reminders_sent` SMALLINT UNSIGNED NOT NULL DEFAULT 0, '
            . '`last_reminded_at` DATETIME NULL, '
            . '`created_by` BIGINT UNSIGNED NULL, '
            . '`created_at` DATETIME NULL, '
            . '`updated_at` DATETIME NULL, '
            . 'PRIMARY KEY (`id`), '
            . 'UNIQUE KEY `tii_access_uq` (`access_id`), '
            . 'UNIQUE KEY `tii_person_uq` (`interview_id`, `user_id`), '
            . 'UNIQUE KEY `tii_guest_uq` (`interview_id`, `guest_email`), '
            . 'KEY `tii_user_idx` (`sub_institute_id`, `user_id`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    }

    // ─── sqlite: the PHPUnit database ────────────────────────────────────────────────────────────────────────────────────────────────

    private function createPortable(): void
    {
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('interview_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('guest_name', 120)->nullable();
            $table->string('guest_email', 150)->nullable();
            $table->string('access_id', 16)->nullable();
            $table->string('passcode_nonce', 32)->nullable();
            $table->dateTime('access_expires_at')->nullable();
            $table->dateTime('access_revoked_at')->nullable();
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->dateTime('locked_until')->nullable();
            $table->dateTime('last_opened_at')->nullable();
            $table->string('state', 16)->default('active');
            $table->string('state_note', 191)->nullable();
            $table->dateTime('state_at')->nullable();
            $table->unsignedBigInteger('state_by')->nullable();
            $table->dateTime('notified_at')->nullable();
            $table->unsignedSmallInteger('reminders_sent')->default(0);
            $table->dateTime('last_reminded_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->unique('access_id', 'tii_access_uq');
            $table->unique(['interview_id', 'user_id'], 'tii_person_uq');
            $table->unique(['interview_id', 'guest_email'], 'tii_guest_uq');
            $table->index(['sub_institute_id', 'user_id'], 'tii_user_idx');
        });
    }

    private function onMariaDb(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
