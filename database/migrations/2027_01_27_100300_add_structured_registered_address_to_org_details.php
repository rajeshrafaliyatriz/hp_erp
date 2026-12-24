<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Organisation Management, Track C: the registered address of the organisation in six parts (docs/organization-management/CONTRACT.md section 2.4).
 *
 * `org_details.registered_address` is one TEXT in the order "line 1, line 2, city, state, postal code, country" with every empty box left out, so nothing in it says which box a piece
 * came from and the screen could only split it by position (the screenshot that started this: City "Adajan Patiya", State "Surat", Postal code "Gujarat"). Six nullable columns keep the
 * parts. The old text STAYS and is still written (Onboarding proof, Talent offers, the AI source and the legacy settings page read it), so this adds and removes nothing that is read.
 *
 *   registered_address_line1   VARCHAR(191)    registered_city          VARCHAR(100)    registered_postal_code    VARCHAR(20)
 *   registered_address_line2   VARCHAR(191)    registered_state         VARCHAR(100)    registered_country_code   CHAR(2)  (ISO 3166)
 *
 * Existing rows stay NULL and nothing back-fills them: the profile read works the parts out of the old text on the way out (App\Domain\OrgProfile\RegisteredAddressParser) and the first save
 * through the new screen stores them. The code works before this file is run on a host (it writes the text only) and after.
 *
 * ── GUARDED AND REPEATABLE ─────────────────────────────────────────────────────────────────────
 * Each column is added only when `information_schema` says it is not there, so a second run, or a host where some column already exists, changes nothing. `down()` drops only the columns that
 * are there. MariaDB 10.1 (live): no Schema::hasTable / hasColumn (they throw there), no bound `SHOW COLUMNS ... LIKE ?`; one ALTER with only the missing columns; explicit nullable columns
 * with no DEFAULT expression. sqlite (the PHPUnit database) gets the same columns through Blueprint.
 *
 * RUN ONE FILE AT A TIME, on dev first, after the owner's word:
 *   php artisan migrate --pretend --path=database/migrations/2027_01_27_100300_add_structured_registered_address_to_org_details.php
 *   php artisan migrate --force --path=database/migrations/2027_01_27_100300_add_structured_registered_address_to_org_details.php
 * Reversal: `migrate:rollback --path=<this file>` runs `down()`, or by hand (it drops what was saved in the six columns):
 *   ALTER TABLE org_details DROP COLUMN registered_address_line1, DROP COLUMN registered_address_line2, DROP COLUMN registered_city,
 *     DROP COLUMN registered_state, DROP COLUMN registered_postal_code, DROP COLUMN registered_country_code;
 */
return new class extends Migration
{
    /** column => the definition after its name (MySQL / MariaDB) */
    private const COLUMNS = [
        'registered_address_line1' => 'VARCHAR(191) NULL',
        'registered_address_line2' => 'VARCHAR(191) NULL',
        'registered_city' => 'VARCHAR(100) NULL',
        'registered_state' => 'VARCHAR(100) NULL',
        'registered_postal_code' => 'VARCHAR(20) NULL',
        'registered_country_code' => 'CHAR(2) NULL',
    ];

    private const TABLE = 'org_details';

    public function up(): void
    {
        if (! $this->tableExists(self::TABLE)) {
            return;
        }

        $missing = array_values(array_filter(array_keys(self::COLUMNS), fn (string $column): bool => ! $this->columnExists(self::TABLE, $column)));

        if ($missing === []) {
            return;
        }

        if ($this->sql()) {
            DB::statement('ALTER TABLE `'.self::TABLE.'` '.implode(', ', array_map(
                fn (string $column): string => 'ADD COLUMN `'.$column.'` '.self::COLUMNS[$column],
                $missing
            )));

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) use ($missing) {
            foreach ($missing as $column) {
                match ($column) {
                    'registered_address_line1', 'registered_address_line2' => $table->string($column, 191)->nullable(),
                    'registered_city', 'registered_state' => $table->string($column, 100)->nullable(),
                    'registered_postal_code' => $table->string($column, 20)->nullable(),
                    'registered_country_code' => $table->string($column, 2)->nullable(),
                };
            }
        });
    }

    public function down(): void
    {
        if (! $this->tableExists(self::TABLE)) {
            return;
        }

        $present = array_values(array_filter(array_keys(self::COLUMNS), fn (string $column): bool => $this->columnExists(self::TABLE, $column)));

        if ($present === []) {
            return;
        }

        if ($this->sql()) {
            DB::statement('ALTER TABLE `'.self::TABLE.'` '.implode(', ', array_map(fn (string $column): string => 'DROP COLUMN `'.$column.'`', $present)));

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) use ($present) {
            $table->dropColumn($present);
        });
    }

    /** MySQL or MariaDB: raw DDL. Anything else (sqlite in the tests): Blueprint. */
    private function sql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * `migrate --pretend` runs no query, so every question to the database would be answered "nothing there" and the guard would end the file before it printed anything. While pretending,
     * the answers are the ones of a host that has the table and none of the columns: the statement printed is the one such a host would run.
     */
    private function pretending(): bool
    {
        return DB::pretending();
    }

    /** information_schema directly: live is MariaDB 10.1, where Schema::hasTable() / hasColumn() throw. sqlite has no information_schema. */
    private function tableExists(string $table): bool
    {
        if ($this->pretending()) {
            return true;
        }

        if (! $this->sql()) {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }

    private function columnExists(string $table, string $column): bool
    {
        if ($this->pretending()) {
            return false;
        }

        if (! $this->sql()) {
            return Schema::hasColumn($table, $column);
        }

        return DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [$table, $column]) !== [];
    }
};
