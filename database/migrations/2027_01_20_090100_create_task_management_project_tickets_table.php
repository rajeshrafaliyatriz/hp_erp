<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SUPPORT PROJECTS, migration 2 of 3 (Docs/support-projects/CONTRACT.md D3): which tickets belong to which Support Project.
 *
 * A ticket is LINKED to a project, never copied: this table holds the link and nothing else. The ticket's own task (task_links, source 'ticket') is not filed in
 * task_management_project_tasks, because filing it would make it visible tenant-wide (LinkedTaskService::visibleToSql: "anyone when it is on a project") and leak the ticket's text.
 *
 *   UNIQUE (sub_institute_id, ticket_id)   a ticket belongs to AT MOST ONE project of its organisation (the tenant is in every unique key: DB-RULES 4)
 *   KEY    (sub_institute_id, project_id)  "the tickets of this project"
 *
 * No foreign keys (DB-RULES 5): the pointers are loose and `support-projects:integrity` lists a link whose ticket or project is gone. The tenant column is BIGINT UNSIGNED NOT NULL;
 * the timestamps are declared NULL DEFAULT NULL so the first one does not gain ON UPDATE on a host with explicit_defaults_for_timestamp = OFF (live); no JSON column; no indexed varchar.
 * The charset is stated in the raw DDL (DB-RULES: dev's database default is latin1).
 *
 * Guarded and repeatable: a host that already has the table is left alone. Raw CREATE TABLE for mysql / mariadb, Blueprint for sqlite (the PHPUnit database). `down()` drops only this table.
 *
 * RUN ON ONE HOST AT A TIME, one file (the owner's "go" for live, after the zz_probe_ rehearsal):
 *   php artisan migrate --path=database/migrations/2027_01_20_090100_create_task_management_project_tickets_table.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_20_090100_create_task_management_project_tickets_table.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('task_management_project_tickets')) {
            return;
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(<<<'SQL'
CREATE TABLE `task_management_project_tickets` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `ticket_id` BIGINT UNSIGNED NOT NULL,
  `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tm_project_ticket_unique` (`sub_institute_id`, `ticket_id`),
  KEY `tm_project_ticket_project_idx` (`sub_institute_id`, `project_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

            return;
        }

        Schema::create('task_management_project_tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('ticket_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['sub_institute_id', 'ticket_id'], 'tm_project_ticket_unique');
            $table->index(['sub_institute_id', 'project_id'], 'tm_project_ticket_project_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_management_project_tickets');
    }
};
