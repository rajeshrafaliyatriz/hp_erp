<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ONBOARDING (Platform Services), the one new table: what the data cannot prove (Docs/platform-services/onboarding/CONTRACT.md section 5).
 *
 * Progress itself is never stored: the engine reads real rows at request time. This table keeps only the three things no row can say:
 *   `skipped`       somebody decided a step does not apply to them (an organisation step, user_id 0, or one person's own step), and why
 *   `acknowledged`  somebody read a step that data cannot prove ("read how approvals work")
 *   `seen`          somebody opened a journey (step_key `journey:<module>`), so a journey that is new to them can be marked as such
 * Reopening deletes the row. Only keys the catalogue defines are ever written (the service checks; the table cannot).
 *
 * `user_id` is 0 for the whole organisation (a step with scope `org`) and the person's id for their own steps. `sub_institute_id` is NOT NULL and the first column of the
 * unique key (DB-RULES.md), so two organisations can never share a row and the same person cannot hold two states for one step. No foreign key, no JSON column (live is
 * MariaDB 10.1.48), `ROW_FORMAT=DYNAMIC`, utf8mb4_unicode_ci stated because dev's database default is latin1. Guarded and safe to run twice.
 *
 *   php artisan migrate --path=database/migrations/2027_01_20_100000_create_g2g_onboarding_state.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_20_100000_create_g2g_onboarding_state.php     (only on the owner's word)
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->tableExists('g2g_onboarding_state')) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            Schema::create('g2g_onboarding_state', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('user_id')->default(0);
                $table->string('step_key', 96);
                $table->string('status', 16);
                $table->string('note', 255)->nullable();
                $table->unsignedBigInteger('actor_id');
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->unique(['sub_institute_id', 'user_id', 'step_key'], 'uq_onboarding_state');
                $table->index(['sub_institute_id', 'user_id'], 'idx_onboarding_state_person');
            });

            return;
        }

        DB::statement(<<<'SQL'
CREATE TABLE `g2g_onboarding_state` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `step_key` VARCHAR(96) NOT NULL,
  `status` VARCHAR(16) NOT NULL,
  `note` VARCHAR(255) NULL DEFAULT NULL,
  `actor_id` BIGINT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_onboarding_state` (`sub_institute_id`, `user_id`, `step_key`),
  KEY `idx_onboarding_state_person` (`sub_institute_id`, `user_id`)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    /** Reverses ONLY what this file created. The rows go with the table: they hold nothing that data cannot be re-derived from except skips and acknowledgements. */
    public function down(): void
    {
        Schema::dropIfExists('g2g_onboarding_state');
    }

    /** information_schema directly: Schema::hasTable() throws on live's MariaDB 10.1. sqlite has no information_schema. */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
