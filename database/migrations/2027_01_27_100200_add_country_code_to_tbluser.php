<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Organisation Management > Employee record: the COUNTRY of an employee's address (docs/organization-management/CONTRACT.md, section 2.3).
 *
 * `tbluser.country_code` = the two-letter ISO code of the country the address is in ("IN"), placed after `pincode`. NULL for everyone today: nothing back-fills it (the address text
 * already on a row does not say which country it is in, and a guess would be a wrong fact), and every reader treats NULL as "not recorded". The Employee Directory is the only writer;
 * its rule accepts a code from `resources/data/locations/countries.json` or nothing.
 *
 * Additive, nullable, guarded and repeatable. A CHAR(2) with no default adds no index and no constraint; no foreign key (MariaDB 10.1 ignores CHECK, and `tbluser` already carries many
 * inbound foreign keys). It goes after `pincode` when that column exists (it does on every host: `2025_04_30_083830_create_tbluser_table.php` creates it), at the end otherwise. `down()`
 * drops the column only if it is there.
 *
 * On MariaDB a missing `tbluser` is NOT skipped: the ALTER fails loudly. A silent skip would be recorded as "run" and never retried. Only the sqlite test database (which builds its own
 * tables) skips a missing `tbluser`.
 *
 * A `--pretend` run cannot ask the database anything (every SELECT answers empty), so there it prints the statement for the usual host, where `pincode` exists.
 *
 *   php artisan migrate --path=database/migrations/2027_01_27_100200_add_country_code_to_tbluser.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_27_100200_add_country_code_to_tbluser.php   (only after the owner's go and a zz_probe_ rehearsal)
 */
return new class extends Migration
{
    private const TABLE = 'tbluser';

    private const COLUMN = 'country_code';

    public function up(): void
    {
        if (RecordSchema::columnExists(self::TABLE, self::COLUMN)) {
            return;
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $after = (DB::connection()->pretending() || RecordSchema::columnExists(self::TABLE, 'pincode')) ? ' AFTER `pincode`' : '';

            DB::statement('ALTER TABLE `' . self::TABLE . '` ADD COLUMN `' . self::COLUMN . '` CHAR(2) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL' . $after);

            return;
        }

        // sqlite: the PHPUnit database. A test that has no `tbluser` has nothing to add to.
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->char(self::COLUMN, 2)->nullable();
        });
    }

    public function down(): void
    {
        if (! RecordSchema::columnExists(self::TABLE, self::COLUMN)) {
            return;
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE `' . self::TABLE . '` DROP COLUMN `' . self::COLUMN . '`');

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropColumn(self::COLUMN);
        });
    }
};
