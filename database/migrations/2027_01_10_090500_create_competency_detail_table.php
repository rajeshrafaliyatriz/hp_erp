<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DRAFT (FO3, 5 Dec 2026, decision DEC12 = A). NOT in database/migrations yet: the lead moves it there and runs it on dev first. Live only on the owner's "go".
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_090500_create_competency_detail_table.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_10_090500_create_competency_detail_table.php     (after the owner's go)
 *
 * COMPETENCY DETAILS: the ten fields the Competency form shows - department, a proficiency-scale note, business link, learning resources, assessment method,
 * certifications and qualifications, experience and projects, SOP / practice link, related competencies, tags - used to be typed, saved and thrown away, because the
 * `competency` table has no column for any of them (gap GAP7). They live here instead: ONE row per competency, 1:1, so `competency` itself does not grow ten
 * mostly-empty columns and the rows nothing has filled in cost nothing.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): additive; tenant column BIGINT UNSIGNED NOT NULL and part of the one unique index; no foreign keys (a loose pointer,
 * `competency_id`); no JSON (live is MariaDB 10.1) - ordinary TEXT / VARCHAR columns; utf8mb4_unicode_ci stated; nullable timestamps only (live runs
 * explicit_defaults_for_timestamp OFF); guarded and repeatable. No `deleted_at`: the details follow the competency, which is soft-deleted. Lengths are enforced by the
 * controller's validator (live is not strict and would truncate silently): department 191, proficiency scale 255, the rest 2,000 characters.
 *
 * The code writes exactly these columns and checks for ALL of them before it touches the table (App\Support\Competency\CompetencyDetails::COLUMNS), so a back end deployed
 * BEFORE this runs behaves exactly as it did, and a same-named table of another shape is treated as absent.
 */
return new class extends Migration
{
    private const TABLE = 'competency_detail';

    public function up(): void
    {
        if ($this->tableExists()) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement(
                'CREATE TABLE `competency_detail` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `competency_id` BIGINT UNSIGNED NOT NULL,
                    `department` VARCHAR(191) NULL,
                    `proficiency_scale` VARCHAR(255) NULL,
                    `business_link` TEXT NULL,
                    `learning_resources` TEXT NULL,
                    `assessment_method` TEXT NULL,
                    `certifications` TEXT NULL,
                    `experience_projects` TEXT NULL,
                    `sop_link` TEXT NULL,
                    `related_competencies` TEXT NULL,
                    `tags` TEXT NULL,
                    `created_by` BIGINT UNSIGNED NULL,
                    `updated_by` BIGINT UNSIGNED NULL,
                    `created_at` TIMESTAMP NULL,
                    `updated_at` TIMESTAMP NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_competency_detail_tenant_competency` (`sub_institute_id`, `competency_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }

        // sqlite (the PHPUnit database): the same columns through the portable builder, so the tests build the very table this file builds.
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('competency_id');
            $table->string('department', 191)->nullable();
            $table->string('proficiency_scale', 255)->nullable();
            $table->text('business_link')->nullable();
            $table->text('learning_resources')->nullable();
            $table->text('assessment_method')->nullable();
            $table->text('certifications')->nullable();
            $table->text('experience_projects')->nullable();
            $table->text('sop_link')->nullable();
            $table->text('related_competencies')->nullable();
            $table->text('tags')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['sub_institute_id', 'competency_id'], 'uq_competency_detail_tenant_competency');
        });
    }

    public function down(): void
    {
        if ($this->tableExists()) {
            Schema::dropIfExists(self::TABLE);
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

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [self::TABLE]
        ));
    }
};
