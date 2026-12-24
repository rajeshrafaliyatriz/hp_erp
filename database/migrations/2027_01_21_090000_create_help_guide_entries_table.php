<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HELP GUIDE / SUPPORT, migration 1 of 3 (Docs/platform-services/help-guide/02-CONTRACT.md section 2.1): `help_guide_entries`, the PLACEMENT of a guide.
 *
 * Checked against: PHPUnit (in-memory sqlite) only. NOT yet run on dev (`mysql`, MariaDB 10.11) or on db3 (`live`, MariaDB 10.1.48): the lead applies it, one file at a time, with the
 * owner's "go" for db3 and after the zz_probe_ rehearsal of Docs/agentic-crm/DB-RULES.md.
 *
 * A guide is a normal `document_library` row (`document_type = 'help_guide'`); this table says WHERE it shows: which module (`module_link`, the access_link of a level-1 menu row or
 * of a configured pseudo-module), which screen if any (`place_link`), what kind of guide it is, who may read it (`required_link`) and whether it is published. Links are stored, not menu
 * ids, because the ids differ between hosts (Communication is 513 on dev and 508 on db3) and the links match. One guide may have several entries. The title of a guide is the title of
 * its document; an entry never stores one.
 *
 *   KEY    (status, scope, module_link)               the list a person reads
 *   KEY    (document_id)                              "where is this document placed" (the library, the version branch, the delete check)
 *   KEY    (sub_institute_id)                         "the placements of this organisation" (the author's view)
 *   UNIQUE (document_id, module_link, place_link)     one placement once. `place_link` is NULL for "the whole module", and a database never treats two NULLs as equal, so for that
 *                                                     case the writer (HelpGuideEntries) checks it itself and a soft-deleted placement is restored, not duplicated.
 *
 * No foreign keys and no JSON column (DB-RULES 5 and "No JSON column type on live"): `document_id` is a loose pointer because a document is soft-deleted, not removed, and an entry whose
 * document is deleted simply stops resolving (contract 4.3 rule 3). Every varchar that is indexed is at most 191 characters (the Compact row format of live: 767 bytes per column).
 * The timestamps are declared NULL DEFAULT NULL so the first one does not gain ON UPDATE on a host with explicit_defaults_for_timestamp = OFF (live). The charset is stated in the raw DDL
 * (dev's database default is latin1).
 *
 * Guarded and repeatable: a host that already has the table is left alone. Raw CREATE TABLE for mysql / mariadb, Blueprint for sqlite. `down()` drops only this table.
 *
 *   php artisan migrate --path=database/migrations/2027_01_21_090000_create_help_guide_entries_table.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_21_090000_create_help_guide_entries_table.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('help_guide_entries')) {
            return;
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(<<<'SQL'
CREATE TABLE `help_guide_entries` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `document_id` BIGINT UNSIGNED NOT NULL,
  `scope` VARCHAR(10) NOT NULL,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `module_link` VARCHAR(191) NOT NULL,
  `place_link` VARCHAR(191) NULL DEFAULT NULL,
  `content_type` VARCHAR(20) NOT NULL,
  `required_link` VARCHAR(191) NULL DEFAULT NULL,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` VARCHAR(10) NOT NULL DEFAULT 'draft',
  `summary` VARCHAR(255) NULL DEFAULT NULL,
  `verified_commit` VARCHAR(40) NULL DEFAULT NULL,
  `verified_at` TIMESTAMP NULL DEFAULT NULL,
  `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  `deleted_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `hg_entries_status_scope_module_idx` (`status`, `scope`, `module_link`),
  KEY `hg_entries_document_idx` (`document_id`),
  KEY `hg_entries_org_idx` (`sub_institute_id`),
  UNIQUE KEY `hg_entries_placement_unique` (`document_id`, `module_link`, `place_link`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

            return;
        }

        Schema::create('help_guide_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('document_id');
            $table->string('scope', 10);
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('module_link', 191);
            $table->string('place_link', 191)->nullable();
            $table->string('content_type', 20);
            $table->string('required_link', 191)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('status', 10)->default('draft');
            $table->string('summary', 255)->nullable();
            $table->string('verified_commit', 40)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();

            $table->index(['status', 'scope', 'module_link'], 'hg_entries_status_scope_module_idx');
            $table->index('document_id', 'hg_entries_document_idx');
            $table->index('sub_institute_id', 'hg_entries_org_idx');
            $table->unique(['document_id', 'module_link', 'place_link'], 'hg_entries_placement_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('help_guide_entries');
    }
};
