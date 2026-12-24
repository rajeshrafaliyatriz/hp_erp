<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Organisation Management > Employee record: the EMERGENCY CONTACTS of an employee (docs/organization-management/CONTRACT.md, section 2.1).
 *
 * Up to five people to call when something happens to the employee: a name, how they are related, a phone number (and a second one), an e-mail, and which one is the main contact. They are
 * personal data of a third person, so the rows are tenant-scoped, soft-deleted and never copied into the audit log (the audit says that a contact was added or changed, not who or what).
 * `phone_number` holds digits only; the calling code sits beside it in `phone_country_code` (for example `+91`). At most one live row per person has `is_primary = 1`: the service keeps
 * that inside a transaction, because the database is not asked to (no unique index can express "one per person among the live rows" on MariaDB 10.1).
 *
 * Shape decisions, all from docs/agentic-crm/DB-RULES.md:
 *   - `sub_institute_id` BIGINT UNSIGNED NOT NULL and the first column of the only index (a read for another organisation finds nothing).
 *   - No foreign keys (`user_id` is a loose pointer to `tbluser.id`), no JSON column (live is MariaDB 10.1.48).
 *   - Timestamps are `TIMESTAMP NULL DEFAULT NULL`, written explicitly: live has explicit_defaults_for_timestamp = OFF, so nothing here is left to an implicit default.
 *   - Index (sub_institute_id, user_id, deleted_at) = 8 + 8 + 5 bytes, far under the 767-byte limit of live's Compact row format.
 *   - Explicit utf8mb4 / utf8mb4_unicode_ci in the DDL (dev's database default is latin1).
 *
 * Additive and re-runnable (guarded through information_schema). A new table: `down()` drops only the table `up()` creates.
 *
 *   php artisan migrate --path=database/migrations/2027_01_27_100000_create_employee_emergency_contacts_table.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_27_100000_create_employee_emergency_contacts_table.php   (only after the owner's go and a zz_probe_ rehearsal)
 */
return new class extends Migration
{
    private const INDEX = 'ix_employee_emergency_contacts_person';

    public function up(): void
    {
        if (RecordSchema::tableExists(RecordSchema::EMERGENCY_CONTACTS)) {
            return;
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('CREATE TABLE `' . RecordSchema::EMERGENCY_CONTACTS . '` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `full_name` VARCHAR(150) NOT NULL,
                `relationship` VARCHAR(30) NOT NULL,
                `relationship_other` VARCHAR(60) NULL DEFAULT NULL,
                `phone_country_code` VARCHAR(6) NOT NULL,
                `phone_number` VARCHAR(20) NOT NULL,
                `alt_phone_country_code` VARCHAR(6) NULL DEFAULT NULL,
                `alt_phone_number` VARCHAR(20) NULL DEFAULT NULL,
                `email` VARCHAR(191) NULL DEFAULT NULL,
                `is_primary` TINYINT(1) NOT NULL DEFAULT 0,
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
        Schema::create(RecordSchema::EMERGENCY_CONTACTS, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('user_id');
            $table->string('full_name', 150);
            $table->string('relationship', 30);
            $table->string('relationship_other', 60)->nullable();
            $table->string('phone_country_code', 6);
            $table->string('phone_number', 20);
            $table->string('alt_phone_country_code', 6)->nullable();
            $table->string('alt_phone_number', 20)->nullable();
            $table->string('email', 191)->nullable();
            $table->unsignedTinyInteger('is_primary')->default(0);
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
        if (RecordSchema::tableExists(RecordSchema::EMERGENCY_CONTACTS)) {
            Schema::drop(RecordSchema::EMERGENCY_CONTACTS);
        }
    }
};
