<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S2 (LMS course versions, owner decision D1, 9 Dec 2026). Live (DB3) only on the owner's "go":
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_100300_add_course_version_to_lms_certificates.php
 *
 * WHICH VERSION A CERTIFICATE WAS EARNED ON. When a newer version of a course re-opens the people who completed it, their old certificate stays valid until it expires; this column says which
 * version of the course it certifies.
 *
 *   course_version   INT UNSIGNED NULL   stamped by the code when the certificate is issued (App\Services\Lms\CourseVersions::stampCompletion); NULL on a certificate issued before this ran.
 *
 * No default and no data change. Rules (docs/agentic-crm/DB-RULES.md): additive only; guarded by information_schema on MySQL / MariaDB and repeatable; down() removes only the column up() added.
 * The code checks that the column exists before it writes it, so a back end deployed before this runs behaves exactly as before.
 */
return new class extends Migration
{
    private const TABLE = 'lms_certificates';

    private const COLUMN = 'course_version';

    public function up(): void
    {
        if (! $this->tableExists() || $this->columnExists()) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unsignedInteger(self::COLUMN)->nullable();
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
