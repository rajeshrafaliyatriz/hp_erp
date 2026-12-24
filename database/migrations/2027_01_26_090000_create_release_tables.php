<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Platform Services > Releases and Version docs: the three tables the release notes and the version documents live in
 * (Docs/platform-services/releases/CONTRACT.md section 4).
 *
 *   g2g_releases       one numbered version of the product (1.0.0): its status, its dates, who published it and when, and `rev`, the number a save must carry back.
 *   g2g_release_items  one change inside a release: a kind, an optional module, a title. (A "line" on the screen.)
 *   g2g_release_docs   one page of documentation belonging to one release (markdown).
 *
 * THE ONE DELIBERATE EXCEPTION TO DB-RULES RULE 4 (a tenant column): these tables have NO `sub_institute_id`. A release is the same product for every organisation, exactly as
 * `platform_owners` (2026_09_08_100000) is the same list of people above every organisation. Who may WRITE is `platform_owners`; who may READ which line is decided in the API from the
 * reader's own menu rights, never from a column here. Nothing else about the rules changes:
 *   - no foreign keys (loose pointers only: `release_id`, `published_by` ...), no JSON column (live is MariaDB 10.1.48): the body of a document is LONGTEXT holding markdown;
 *   - DATETIME columns written explicitly by the code, never TIMESTAMP (live has explicit_defaults_for_timestamp = OFF, which adds ON UPDATE to the first NOT NULL one);
 *   - every indexed varchar is short: the widest key here is `slug` (120 x 4 + 8 = 488 bytes), well under the 767 bytes of live's Compact row format with utf8mb4;
 *   - live is NOT strict, so a length the database does not enforce is enforced by the writer (App\Domain\Releases\ReleaseWriter), not assumed here.
 *
 * Additive and re-runnable: each table is checked through information_schema (Schema::hasTable() throws on live's 10.1 outside a sqlite branch), so a second run changes nothing.
 * `down()` drops exactly these three tables and nothing else.
 *
 *   php artisan migrate --path=database/migrations/2027_01_26_090000_create_release_tables.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_26_090000_create_release_tables.php   (only after the owner's go and a zz_probe_ rehearsal)
 */
return new class extends Migration
{
    private const RELEASES = 'g2g_releases';

    private const ITEMS = 'g2g_release_items';

    private const DOCS = 'g2g_release_docs';

    public function up(): void
    {
        $raw = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);

        if (! $this->tableExists(self::RELEASES)) {
            $raw ? $this->createReleasesRaw() : $this->createReleasesPortable();
        }

        if (! $this->tableExists(self::ITEMS)) {
            $raw ? $this->createItemsRaw() : $this->createItemsPortable();
        }

        if (! $this->tableExists(self::DOCS)) {
            $raw ? $this->createDocsRaw() : $this->createDocsPortable();
        }
    }

    public function down(): void
    {
        foreach ([self::DOCS, self::ITEMS, self::RELEASES] as $table) {
            if ($this->tableExists($table)) {
                Schema::drop($table);
            }
        }
    }

    // ─── MariaDB / MySQL: the exact DDL of the contract ──────────────────────────────────────────────────────────────────────────────

    private function createReleasesRaw(): void
    {
        // status: draft | upcoming | published | withdrawn.  source: manual | github (imported from merged pull requests).
        DB::statement('CREATE TABLE `' . self::RELEASES . '` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `version` VARCHAR(20) NOT NULL,
            `ver_major` INT UNSIGNED NOT NULL,
            `ver_minor` INT UNSIGNED NOT NULL,
            `ver_patch` INT UNSIGNED NOT NULL,
            `title` VARCHAR(160) NOT NULL,
            `summary` VARCHAR(500) NULL DEFAULT NULL,
            `status` VARCHAR(12) NOT NULL DEFAULT \'draft\',
            `release_date` DATE NULL DEFAULT NULL,
            `published_at` DATETIME NULL DEFAULT NULL,
            `published_by` BIGINT UNSIGNED NULL DEFAULT NULL,
            `revised_at` DATETIME NULL DEFAULT NULL,
            `revised_by` BIGINT UNSIGNED NULL DEFAULT NULL,
            `withdrawn_at` DATETIME NULL DEFAULT NULL,
            `withdrawn_by` BIGINT UNSIGNED NULL DEFAULT NULL,
            `withdraw_reason` VARCHAR(255) NULL DEFAULT NULL,
            `rev` INT UNSIGNED NOT NULL DEFAULT 1,
            `source` VARCHAR(12) NOT NULL DEFAULT \'manual\',
            `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
            `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
            `created_at` DATETIME NULL DEFAULT NULL,
            `updated_at` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `g2g_rel_version_uq` (`version`),
            KEY `g2g_rel_status_ver_idx` (`status`, `ver_major`, `ver_minor`, `ver_patch`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    private function createItemsRaw(): void
    {
        // kind: new | improved | fixed | security | deprecated | removed.  module_label is a snapshot (menu names change).  refs: "hp_erp#677 g2gv0#472", shown to platform owners only.
        DB::statement('CREATE TABLE `' . self::ITEMS . '` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `release_id` BIGINT UNSIGNED NOT NULL,
            `kind` VARCHAR(12) NOT NULL,
            `module_link` VARCHAR(191) NULL DEFAULT NULL,
            `module_label` VARCHAR(80) NULL DEFAULT NULL,
            `title` VARCHAR(200) NOT NULL,
            `detail` VARCHAR(600) NULL DEFAULT NULL,
            `admin_action` VARCHAR(255) NULL DEFAULT NULL,
            `refs` VARCHAR(255) NULL DEFAULT NULL,
            `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` DATETIME NULL DEFAULT NULL,
            `updated_at` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `g2g_relitem_rel_idx` (`release_id`, `sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    private function createDocsRaw(): void
    {
        // body is markdown.
        DB::statement('CREATE TABLE `' . self::DOCS . '` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `release_id` BIGINT UNSIGNED NOT NULL,
            `slug` VARCHAR(120) NOT NULL,
            `title` VARCHAR(200) NOT NULL,
            `module_link` VARCHAR(191) NULL DEFAULT NULL,
            `module_label` VARCHAR(80) NULL DEFAULT NULL,
            `body` LONGTEXT NOT NULL,
            `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
            `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
            `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
            `created_at` DATETIME NULL DEFAULT NULL,
            `updated_at` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `g2g_reldoc_slug_uq` (`release_id`, `slug`),
            KEY `g2g_reldoc_rel_idx` (`release_id`, `sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    // ─── sqlite: the PHPUnit database ────────────────────────────────────────────────────────────────────────────────────────────────

    private function createReleasesPortable(): void
    {
        Schema::create(self::RELEASES, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('version', 20);
            $table->unsignedInteger('ver_major');
            $table->unsignedInteger('ver_minor');
            $table->unsignedInteger('ver_patch');
            $table->string('title', 160);
            $table->string('summary', 500)->nullable();
            $table->string('status', 12)->default('draft');
            $table->date('release_date')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->unsignedBigInteger('published_by')->nullable();
            $table->dateTime('revised_at')->nullable();
            $table->unsignedBigInteger('revised_by')->nullable();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdraw_reason', 255)->nullable();
            $table->unsignedInteger('rev')->default(1);
            $table->string('source', 12)->default('manual');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->unique('version', 'g2g_rel_version_uq');
            $table->index(['status', 'ver_major', 'ver_minor', 'ver_patch'], 'g2g_rel_status_ver_idx');
        });
    }

    private function createItemsPortable(): void
    {
        Schema::create(self::ITEMS, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('release_id');
            $table->string('kind', 12);
            $table->string('module_link', 191)->nullable();
            $table->string('module_label', 80)->nullable();
            $table->string('title', 200);
            $table->string('detail', 600)->nullable();
            $table->string('admin_action', 255)->nullable();
            $table->string('refs', 255)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->index(['release_id', 'sort_order'], 'g2g_relitem_rel_idx');
        });
    }

    private function createDocsPortable(): void
    {
        Schema::create(self::DOCS, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('release_id');
            $table->string('slug', 120);
            $table->string('title', 200);
            $table->string('module_link', 191)->nullable();
            $table->string('module_label', 80)->nullable();
            $table->longText('body');
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->unique(['release_id', 'slug'], 'g2g_reldoc_slug_uq');
            $table->index(['release_id', 'sort_order'], 'g2g_reldoc_rel_idx');
        });
    }

    /** information_schema directly: Schema::hasTable() throws on live's MariaDB 10.1. sqlite (the PHPUnit database) has no information_schema. */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
