<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE CENTER HALF OF THE TRANSFER HISTORY.
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_090300_add_location_columns_to_s_mobility_transfers.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_10_090300_add_location_columns_to_s_mobility_transfers.php
 *
 * `s_mobility_transfers` already is the transfer history (from/to department id and name, effective_date, status, remarks; 103 rows on dev, 105 on live, all
 * Completed). A transfer between centers reuses it instead of a second history table: four nullable columns, written like the department pair
 * (an id and the name as it was at the time, so the history still reads right after a center is renamed).
 *
 * Additive, nullable, guarded per column and repeatable (a half-run ALTER can be finished by running it again). See docs/organization-structure/PLAN.md.
 */
return new class extends Migration
{
    private const TABLE = 's_mobility_transfers';

    /** column => MariaDB definition */
    private const COLUMNS = [
        'from_location_id' => 'BIGINT UNSIGNED NULL',
        'to_location_id' => 'BIGINT UNSIGNED NULL',
        'from_location' => 'VARCHAR(191) NULL',
        'to_location' => 'VARCHAR(191) NULL',
    ];

    public function up(): void
    {
        $missing = array_values(array_filter(array_keys(self::COLUMNS), fn ($c) => ! $this->columnExists($c)));

        if ($missing === []) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement('ALTER TABLE `' . self::TABLE . '` ' . implode(', ', array_map(fn ($c) => 'ADD COLUMN `' . $c . '` ' . self::COLUMNS[$c], $missing)));

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) use ($missing) {
            foreach ($missing as $c) {
                str_ends_with($c, '_id') ? $table->unsignedBigInteger($c)->nullable() : $table->string($c, 191)->nullable();
            }
        });
    }

    public function down(): void
    {
        $present = array_values(array_filter(array_keys(self::COLUMNS), fn ($c) => $this->columnExists($c)));

        if ($present === []) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement('ALTER TABLE `' . self::TABLE . '` ' . implode(', ', array_map(fn ($c) => 'DROP COLUMN `' . $c . '`', $present)));

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) use ($present) {
            $table->dropColumn($present);
        });
    }

    private function isMariaDb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function columnExists(string $column): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasColumn(self::TABLE, $column);
        }

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [self::TABLE, $column]
        ));
    }
};
