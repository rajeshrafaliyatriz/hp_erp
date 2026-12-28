<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recruitment > Candidate assessments: the per-competency result of a candidate's paper, and how the paper was written (Talent round 2, 25 Dec 2026, track B).
 *
 *   talent_candidate_competency_scores   NEW. One row per competency a candidate's paper measured: the level the candidate reached, the level the role required, the percent earned, how many
 *                                        KASBA items it was measured on. Written by App\Services\Talent\CandidateCompetencyRollup when the paper is decided and again after every human mark (it
 *                                        deletes the sitting's rows and writes them again in one transaction, so it is idempotent). UNIQUE (candidate_assessment_id, competency_id).
 *   talent_candidate_assessments.fit_percent   NEW, nullable DECIMAL(5,2): how closely the candidate's competency levels match what the role requires (0 to 100). NULL until the paper is
 *                                        decided, and for a paper written from the skills catalogue (it carries no competency, so there is nothing to compare).
 *   talent_candidate_assessments.strategy      NEW, nullable VARCHAR(20): 'competency' (the questions cite the role's own KASBA items) or 'catalogue' (written from the skills catalogue). Decided
 *                                        at INVITE time and kept on the sitting, not on the template: the role's competency map can change between two invitations.
 *
 * Why not on the blueprint: a template says what to ask (kinds, count, marks, pass mark); how the paper is built depends on what the role's map holds on the day of the invitation. A row
 * with no `strategy` (every sitting that exists today: live holds none) is read as "not recorded".
 *
 * Both tables: no foreign keys (loose pointers, as every talent_* table), no JSON column, no data written (live is MariaDB 10.1.48). Ids are BIGINT UNSIGNED like the sibling tables;
 * DATETIME written by the code, never TIMESTAMP; the widest key is (sub_institute_id, application_id) = 16 bytes and the longest key name is 29 characters. Additive and re-runnable: each
 * object is probed first (information_schema through RecordSchema; sqlite for the PHPUnit database), so a second run changes nothing. `down()` drops exactly what this file made.
 *
 * Code that reads either object tolerates their absence (RecordSchema::hasTable / hasColumn), so the application can be deployed before this file runs: the sitting is simply decided
 * without a per-competency result until it has.
 *
 *   php artisan migrate --path=database/migrations/2027_02_03_110000_add_candidate_assessment_competency_scores.php
 *   php artisan migrate --database=live --path=database/migrations/2027_02_03_110000_add_candidate_assessment_competency_scores.php   (only after the owner's go and a zz_probe_ rehearsal)
 *
 * WHAT THE LEAD READS FROM THE LIVE DATABASE BEFORE APPLYING:
 *   SHOW COLUMNS FROM talent_candidate_assessments;   -- fit_percent / strategy absent (they are skipped when present); expected 0 rows in the table
 *   SELECT COUNT(*) FROM talent_candidate_assessments;
 */
return new class extends Migration
{
    private const SCORES = 'talent_candidate_competency_scores';

    private const SITTINGS = 'talent_candidate_assessments';

    /** column => the MariaDB definition (the sqlite twin is in addToSittingsPortable()). */
    private const SITTING_COLUMNS = [
        'fit_percent' => 'DECIMAL(5,2) NULL DEFAULT NULL',
        'strategy' => 'VARCHAR(20) NULL DEFAULT NULL',
    ];

    public function up(): void
    {
        $raw = $this->onMariaDb();

        if (! RecordSchema::tableExists(self::SCORES)) {
            $raw ? $this->createScoresRaw() : $this->createScoresPortable();
        }

        // sqlite (PHPUnit): a test that has no sittings table has nothing to add to. MariaDB: the table is part of 2026_09_04_110000, which has run on every host.
        if (! $raw && ! Schema::hasTable(self::SITTINGS)) {
            return;
        }

        $missing = array_values(array_filter(
            array_keys(self::SITTING_COLUMNS),
            fn (string $column): bool => ! RecordSchema::columnExists(self::SITTINGS, $column)
        ));

        if ($missing === []) {
            return;
        }

        if ($raw) {
            // one statement, both columns, so the host is never left with one of the two
            $clauses = array_map(fn (string $column): string => 'ADD COLUMN `' . $column . '` ' . self::SITTING_COLUMNS[$column], $missing);
            DB::statement('ALTER TABLE `' . self::SITTINGS . '` ' . implode(', ', $clauses));

            return;
        }

        $this->addToSittingsPortable($missing);
    }

    public function down(): void
    {
        if (RecordSchema::tableExists(self::SCORES)) {
            Schema::drop(self::SCORES);
        }

        if (! $this->onMariaDb() && ! Schema::hasTable(self::SITTINGS)) {
            return;
        }

        $present = array_values(array_filter(
            array_keys(self::SITTING_COLUMNS),
            fn (string $column): bool => RecordSchema::columnExists(self::SITTINGS, $column)
        ));

        if ($present === []) {
            return;
        }

        if ($this->onMariaDb()) {
            DB::statement('ALTER TABLE `' . self::SITTINGS . '` ' . implode(', ', array_map(fn (string $column): string => 'DROP COLUMN `' . $column . '`', $present)));

            return;
        }

        Schema::table(self::SITTINGS, function (Blueprint $table) use ($present) {
            $table->dropColumn($present);
        });
    }

    // ─── MariaDB / MySQL ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function createScoresRaw(): void
    {
        DB::statement('CREATE TABLE `' . self::SCORES . '` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `sub_institute_id` BIGINT UNSIGNED NOT NULL,
            `candidate_assessment_id` BIGINT UNSIGNED NOT NULL,
            `application_id` BIGINT UNSIGNED NOT NULL,
            `jobrole_id` BIGINT UNSIGNED NULL DEFAULT NULL,
            `competency_id` BIGINT UNSIGNED NOT NULL,
            `competency_name` VARCHAR(191) NOT NULL,
            `required_level` TINYINT UNSIGNED NULL DEFAULT NULL,
            `is_mandatory` TINYINT(1) NOT NULL DEFAULT 0,
            `score_percent` DECIMAL(5,2) NULL DEFAULT NULL,
            `level` TINYINT UNSIGNED NULL DEFAULT NULL,
            `measured_items` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` DATETIME NULL DEFAULT NULL,
            `updated_at` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `tccs_assessment_competency_uq` (`candidate_assessment_id`, `competency_id`),
            KEY `tccs_tenant_application_idx` (`sub_institute_id`, `application_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    // ─── sqlite: the PHPUnit database ────────────────────────────────────────────────────────────────────────────────────────────────

    private function createScoresPortable(): void
    {
        Schema::create(self::SCORES, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('candidate_assessment_id');
            $table->unsignedBigInteger('application_id');
            $table->unsignedBigInteger('jobrole_id')->nullable();
            $table->unsignedBigInteger('competency_id');
            $table->string('competency_name', 191);
            $table->unsignedTinyInteger('required_level')->nullable();
            $table->boolean('is_mandatory')->default(false);
            $table->decimal('score_percent', 5, 2)->nullable();
            $table->unsignedTinyInteger('level')->nullable();
            $table->unsignedInteger('measured_items')->default(0);
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->unique(['candidate_assessment_id', 'competency_id'], 'tccs_assessment_competency_uq');
            $table->index(['sub_institute_id', 'application_id'], 'tccs_tenant_application_idx');
        });
    }

    /** @param list<string> $columns */
    private function addToSittingsPortable(array $columns): void
    {
        Schema::table(self::SITTINGS, function (Blueprint $table) use ($columns) {
            foreach ($columns as $column) {
                match ($column) {
                    'fit_percent' => $table->decimal('fit_percent', 5, 2)->nullable(),
                    'strategy' => $table->string('strategy', 20)->nullable(),
                };
            }
        });
    }

    private function onMariaDb(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
