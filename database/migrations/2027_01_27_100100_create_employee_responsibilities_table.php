<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Organisation Management > Employee record: the RESPONSIBILITIES of an employee (docs/organization-management/CONTRACT.md, section 2.2).
 *
 * What a person is accountable for, in their own words ("Month-end close", "First line of support for the Pune centre"), each tied to one of the seven levels of responsibility
 * (1 to 7; the level names and descriptions live in `s_level_responsibility`, which this table does not copy). Up to twenty per person. The person's own LEVEL is not stored here: it is
 * worked out from `tbluser.subject_ids`, as it always was.
 *
 * Shape decisions, all from docs/agentic-crm/DB-RULES.md: `sub_institute_id` BIGINT UNSIGNED NOT NULL leading the only index; no foreign keys (`user_id` is a loose pointer to `tbluser.id`);
 * no JSON column (live is MariaDB 10.1.48); timestamps `TIMESTAMP NULL DEFAULT NULL`, written explicitly (live has explicit_defaults_for_timestamp = OFF); the index is 8 + 8 + 5 bytes, under
 * the 767-byte limit of live's Compact row format; explicit utf8mb4 / utf8mb4_unicode_ci (dev's database default is latin1). `sort_order` is NOT NULL DEFAULT 0, as in the emergency-contacts table.
 *
 * Additive and re-runnable (guarded through information_schema). A new table: `down()` drops only the table `up()` creates.
 *
 *   php artisan migrate --path=database/migrations/2027_01_27_100100_create_employee_responsibilities_table.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_27_100100_create_employee_responsibilities_table.php   (only after the owner's go and a zz_probe_ rehearsal)
 */
return new class extends Migration
{
    private const INDEX = 'ix_employee_responsibilities_person';

    public function up(): void
    {
        if (RecordSchema::tableExists(RecordSchema::RESPONSIBILITIES)) {
            return;
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('CREATE TABLE `' . RecordSchema::RESPONSIBILITIES . '` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `level` TINYINT UNSIGNED NOT NULL,
                `title` VARCHAR(150) NOT NULL,
                `details` VARCHAR(500) NULL DEFAULT NULL,
                `sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                `deleted_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                `created_at` TIMESTAMP NULL DEFAULT NULL,
                `updated_at` TIMESTAMP NULL DEFAULT NULL,
                `deleted_at` TIMESTAMP NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `' . self::INDEX . '` (`sub_institute_id`, `user_id`, `deleted_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

            return;
        }

        // sqlite: the PHPUnit database.
        Schema::create(RecordSchema::RESPONSIBILITIES, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedTinyInteger('level');
            $table->string('title', 150);
            $table->string('details', 500)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->index(['sub_institute_id', 'user_id', 'deleted_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (RecordSchema::tableExists(RecordSchema::RESPONSIBILITIES)) {
            Schema::drop(RecordSchema::RESPONSIBILITIES);
        }
    }
};
