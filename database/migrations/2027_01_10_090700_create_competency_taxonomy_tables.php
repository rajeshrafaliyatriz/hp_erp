<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DRAFT (FO2, 5 Dec 2026, decisions DEC5 = A and DEC16 = A). NOT in database/migrations yet: the lead moves it there and runs it on dev first. Live only on the owner's "go".
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_090700_create_competency_taxonomy_tables.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_10_090700_create_competency_taxonomy_tables.php     (after the owner's go)
 *
 * THE COMPETENCY TAXONOMY: a small managed TWO-level tree (group, then category) that competencies are filed under. Until now a competency's "category" was the free-text column
 * `competency.competency_type` (live: technical, Functional, clinical ... and "migrated" on 199 rows, which is a provenance marker, not a category). That column is NOT touched here or
 * by the code that uses these tables: the old names stay exactly as they are and stay visible until a category is assigned.
 *
 * TWO NEW TABLES, NOTHING ALTERED
 *   competency_taxonomy        the tree. parent_id 0 = a GROUP; otherwise a CATEGORY and parent_id is the id of its group. Unique (organisation, parent, name): two siblings cannot share a name
 *                              (the utf8mb4_unicode_ci collation makes that comparison ignore capitals on MariaDB; the code also checks it itself, because the PHPUnit database does not).
 *   competency_taxonomy_link   which category a competency is filed under: ONE row per competency (unique organisation + competency). `taxonomy_id` points at a CATEGORY.
 *
 * WHY A LINK TABLE AND NOT A `taxonomy_id` COLUMN ON `competency` (measured 5 Dec: 266 competencies on live, 244 on dev; 21 other tables point at competency.id): the migration only ADDS tables, so
 * nothing that already reads or writes `competency` can be affected, on a table the running application shares; a back end deployed before this runs behaves exactly as today (no query reads a column
 * that is not there); and the link row records who filed it and when, which is what makes the seed's rollback exact.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): additive; tenant column BIGINT UNSIGNED NOT NULL and part of every unique index; no foreign keys (loose pointers: parent_id, competency_id, taxonomy_id);
 * no JSON (live is MariaDB 10.1); utf8mb4_unicode_ci stated; nullable timestamps only (live runs explicit_defaults_for_timestamp OFF); guarded and repeatable. Names are varchar(191), so the unique
 * key is 8 + 8 + 764 bytes - inside the 767-byte per-column limit of live's Compact row format. A node that is empty can be deleted for real; one that holds categories or competencies is refused
 * by the code (no deleted_at: nothing in this feature is ever "soft"-hidden).
 *
 * The code writes exactly these columns and checks for ALL of them in BOTH tables before it touches either (App\Services\Competency\CompetencyTaxonomy::available()), so a same-named table of
 * another shape is treated as absent.
 */
return new class extends Migration
{
    private const TREE = 'competency_taxonomy';

    private const LINK = 'competency_taxonomy_link';

    public function up(): void
    {
        $this->createTree();
        $this->createLink();
    }

    public function down(): void
    {
        // Only what up() created, and only if it is there.
        if ($this->tableExists(self::LINK)) {
            Schema::dropIfExists(self::LINK);
        }
        if ($this->tableExists(self::TREE)) {
            Schema::dropIfExists(self::TREE);
        }
    }

    private function createTree(): void
    {
        if ($this->tableExists(self::TREE)) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement(
                'CREATE TABLE `competency_taxonomy` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `parent_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    `name` VARCHAR(191) NOT NULL,
                    `created_by` BIGINT UNSIGNED NULL,
                    `updated_by` BIGINT UNSIGNED NULL,
                    `created_at` TIMESTAMP NULL,
                    `updated_at` TIMESTAMP NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_competency_taxonomy_tenant_parent_name` (`sub_institute_id`, `parent_id`, `name`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }

        // sqlite (the PHPUnit database): the same columns through the portable builder, so the tests build the very tables this file builds.
        Schema::create(self::TREE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('parent_id')->default(0);
            $table->string('name', 191);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['sub_institute_id', 'parent_id', 'name'], 'uq_competency_taxonomy_tenant_parent_name');
        });
    }

    private function createLink(): void
    {
        if ($this->tableExists(self::LINK)) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement(
                'CREATE TABLE `competency_taxonomy_link` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `competency_id` BIGINT UNSIGNED NOT NULL,
                    `taxonomy_id` BIGINT UNSIGNED NOT NULL,
                    `created_by` BIGINT UNSIGNED NULL,
                    `updated_by` BIGINT UNSIGNED NULL,
                    `created_at` TIMESTAMP NULL,
                    `updated_at` TIMESTAMP NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_competency_taxonomy_link_tenant_competency` (`sub_institute_id`, `competency_id`),
                    KEY `ix_competency_taxonomy_link_node` (`sub_institute_id`, `taxonomy_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }

        Schema::create(self::LINK, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('competency_id');
            $table->unsignedBigInteger('taxonomy_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['sub_institute_id', 'competency_id'], 'uq_competency_taxonomy_link_tenant_competency');
            $table->index(['sub_institute_id', 'taxonomy_id'], 'ix_competency_taxonomy_link_node');
        });
    }

    private function isMariaDb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function tableExists(string $table): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasTable($table);
        }

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$table]
        ));
    }
};
