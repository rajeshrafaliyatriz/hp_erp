<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DRAFT (X1, 7 Dec 2026). NOT in database/migrations yet: the lead moves it there and runs it on dev first. Live only on the owner's "go".
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_093000_add_test_data_flag_to_competency_kasba_rating.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_10_093000_add_test_data_flag_to_competency_kasba_rating.php     (after the owner's go)
 *
 * A RATING CAN BE MARKED AS TEST DATA, so it stops counting and stays on file. Four columns on `competency_kasba_rating`:
 *
 *   is_test_data     TINYINT(1) NOT NULL DEFAULT 0    1 = marked as test data. Every existing row gets 0, so nothing changes the moment this runs.
 *   test_marked_at   DATETIME NULL                    when it was marked
 *   test_marked_by   BIGINT UNSIGNED NULL             the person who marked it (NULL = the artisan command, which has no logged-in person)
 *   test_reason      VARCHAR(191) NULL                why, in words (191 = the length that is safe in any index on utf8mb4)
 *
 * Nothing marks a row here: this only adds the columns. The readers (App\Support\Competency\UsableRatings) skip a marked row and, until this has run, ask information_schema whether the
 * flag column exists and read exactly as they always did; `capability:mark-test-ratings` is the one thing that sets the flag, and only on the owner's word, one group at a time.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): additive only (nothing renamed, retyped or dropped; the one NOT NULL column has a default, so no existing row is rewritten with a different meaning);
 * no JSON (live is MariaDB 10.1: TINYINT, DATETIME, BIGINT and VARCHAR only); no foreign key and no index (the flag is read together with the organisation and person filters that already
 * have indexes, and a one-value-in-a-million column is not worth one); guarded per column and repeatable (a second run, or a host that already has some of the columns, adds only what is
 * missing); raw DDL for MySQL / MariaDB, Blueprint for sqlite (the PHPUnit database) so the tests build the very columns this file builds. Existence is asked through information_schema,
 * never Schema::hasColumn() (it has thrown on live's 10.1). The code checks for the flag column before it reads or writes it, so a back end deployed BEFORE this runs behaves exactly as it did.
 *
 * Before the live run: SHOW COLUMNS FROM competency_kasba_rating on both hosts, and compare the `migrations` tables of both (a migration is not a schema).
 */
return new class extends Migration
{
    private const TABLE = 'competency_kasba_rating';

    /** column => the MariaDB definition. */
    private const COLUMNS = [
        'is_test_data'   => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = marked as test data: it does not count and it stays on file'",
        'test_marked_at' => "DATETIME NULL COMMENT 'When it was marked as test data'",
        'test_marked_by' => "BIGINT UNSIGNED NULL COMMENT 'Who marked it; NULL = the capability:mark-test-ratings command'",
        'test_reason'    => "VARCHAR(191) NULL COMMENT 'Why it was marked, in words'",
    ];

    public function up(): void
    {
        // This file only ADDS to the rating table. It never creates it.
        if (! $this->tableExists()) {
            return;
        }

        $missing = array_values(array_filter(array_keys(self::COLUMNS), fn (string $column) => ! $this->columnExists($column)));
        if ($missing === []) {
            return;
        }

        if ($this->isMariaDb()) {
            $adds = array_map(fn (string $column) => 'ADD COLUMN `' . $column . '` ' . self::COLUMNS[$column], $missing);
            DB::statement('ALTER TABLE `' . self::TABLE . '` ' . implode(', ', $adds));

            return;
        }

        // sqlite (the PHPUnit database): the same columns through the portable builder.
        Schema::table(self::TABLE, function (Blueprint $table) use ($missing) {
            if (in_array('is_test_data', $missing, true)) {
                $table->boolean('is_test_data')->default(false);
            }
            if (in_array('test_marked_at', $missing, true)) {
                $table->dateTime('test_marked_at')->nullable();
            }
            if (in_array('test_marked_by', $missing, true)) {
                $table->unsignedBigInteger('test_marked_by')->nullable();
            }
            if (in_array('test_reason', $missing, true)) {
                $table->string('test_reason', 191)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! $this->tableExists()) {
            return;
        }

        $present = array_values(array_filter(array_keys(self::COLUMNS), fn (string $column) => $this->columnExists($column)));
        if ($present === []) {
            return;
        }

        if ($this->isMariaDb()) {
            $drops = array_map(fn (string $column) => 'DROP COLUMN `' . $column . '`', $present);
            DB::statement('ALTER TABLE `' . self::TABLE . '` ' . implode(', ', $drops));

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

    private function tableExists(): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasTable(self::TABLE);
        }

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [self::TABLE]
        ));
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
