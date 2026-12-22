<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * task_links: joins one `task` row to the record it came from (a support ticket,
 * a CRM calendar event, or a CRM record somebody was assigned).
 *
 *   UNIQUE (sub_institute_id, source_type, source_id)  one task per source record,
 *     which is also the idempotency rule: a retry, a double click or a race
 *     cannot create a second task.
 *   UNIQUE (sub_institute_id, task_id)                 a task has at most one source.
 *
 * Additive and guarded (DB-RULES): no foreign keys, lowercase singular type
 * names, tenant column BIGINT UNSIGNED NOT NULL, explicit utf8mb4_unicode_ci,
 * `created_at`/`updated_at` declared NULL DEFAULT NULL so the first
 * timestamp column does not gain ON UPDATE on a host with
 * explicit_defaults_for_timestamp = OFF (live). down() removes only this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('task_links')) {
            return;
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(<<<'SQL'
CREATE TABLE `task_links` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `task_id` BIGINT UNSIGNED NOT NULL,
  `source_type` VARCHAR(40) NOT NULL,
  `source_id` BIGINT UNSIGNED NOT NULL,
  `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `task_links_source_unique` (`sub_institute_id`, `source_type`, `source_id`),
  UNIQUE KEY `task_links_task_unique` (`sub_institute_id`, `task_id`),
  KEY `task_links_task_idx` (`task_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

            return;
        }

        Schema::create('task_links', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('task_id');
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['sub_institute_id', 'source_type', 'source_id'], 'task_links_source_unique');
            $table->unique(['sub_institute_id', 'task_id'], 'task_links_task_unique');
            $table->index('task_id', 'task_links_task_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_links');
    }
};
