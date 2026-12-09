<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S2 (LMS course versions, owner decision D1, 9 Dec 2026). Live (DB3) only on the owner's "go":
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_100000_add_content_version_to_sub_std_map.php
 *
 * "THE SAME COURSE GETS A VERSION." A course's CONTENT version: an integer that starts at 1 and goes up only when a material change (lessons added, removed, reordered or retitled, or the
 * assessment paper or its questions changed) is published through POST /api/lms/courses/{id}/publish (App\Services\Lms\CourseVersions).
 *
 *   content_version   INT UNSIGNED NOT NULL DEFAULT 1
 *
 * Every existing course (and every row of sub_std_map that is not a course) reads 1: the default is a constant, so MariaDB 10.1 fills it without any other data moving. The Team Learning API
 * reads this exact name, so it is not to be renamed.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): additive only; no JSON; no foreign key; guarded by information_schema on MySQL / MariaDB and repeatable; down() removes only the column up() added.
 * The code checks that the column exists before it reads or writes it, so a back end deployed before this runs behaves exactly as before.
 */
return new class extends Migration
{
    private const TABLE = 'sub_std_map';

    private const COLUMN = 'content_version';

    public function up(): void
    {
        if (! $this->tableExists() || $this->columnExists()) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unsignedInteger(self::COLUMN)->default(1);
        });
    }

    public function down(): void
    {
        if ($this->tableExists() && $this->columnExists()) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropColumn(self::COLUMN);
            });
        }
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

        return ! empty(DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [self::TABLE]));
    }

    private function columnExists(): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasColumn(self::TABLE, self::COLUMN);
        }

        return ! empty(DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [self::TABLE, self::COLUMN]));
    }
};
