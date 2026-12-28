<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BASELINE of `talent_interview_panel` (talent finish run, D12, 24 Dec 2026): the table as the legacy code made it, for an installation that does not have it yet.
 *
 * One of five (see 2025_12_27_120000_create_baseline_talent_job_postings_table for the whole story). ON EVERY HOST THAT HAS THE TABLE THIS FILE DOES NOTHING: it asks first and returns.
 * Dated 27 Dec 2025, 12:00:02: `2025_12_27_120317_require_legacy_talent_interview_tables` refuses to go on without this table, and `2025_12_27_120318` points a foreign key at it.
 *
 * Nothing alters the shape of this table afterwards (`2026_09_03_140000_convert_talent_interview_tables_to_utf8mb4` only converts its character set, and skips a table that is already
 * utf8mb4, as a table made here is), so this IS the table as it is on dev and live (`SHOW COLUMNS`: docs/platform-services/onboarding/_evidence/c/schema-snapshot.json). `id` is
 * BIGINT UNSIGNED, which the foreign key of `talent_interview_schedules.panel_id` needs. Where the evidence shows only a type the column is nullable; `status` carries the four words the
 * ENUM holds on both hosts.
 *
 * MariaDB 10.1 safe: no JSON, no foreign key, an 8-byte index key, the index name given here. down() does nothing on purpose (it never knows whether it made the table or found it).
 *
 *   php artisan migrate --path=database/migrations/2025_12_27_120002_create_baseline_talent_interview_panel_table.php --pretend
 */
return new class extends Migration
{
    private const TABLE = 'talent_interview_panel';

    public function up(): void
    {
        if ($this->tableExists(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->string('panel_name', 50)->nullable();
            $table->mediumText('target_positions')->nullable();
            $table->longText('description')->nullable();
            $table->string('available_interviewers', 50)->nullable();
            $table->enum('status', ['available', 'assigned', 'inactive', 'active'])->nullable()->default('available');
            $table->timestamps();
            $table->softDeletes();

            $table->index('sub_institute_id', 'tip_tenant_idx');
        });
    }

    /** Nothing: see the class comment. */
    public function down(): void
    {
    }

    /** Schema::hasTable() is doubted on the live MariaDB 10.1 in this codebase; the catalogue is read directly there. */
    private function tableExists(string $table): bool
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return (int) (DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            )->c ?? 0) > 0;
        }

        return Schema::hasTable($table);
    }
};
