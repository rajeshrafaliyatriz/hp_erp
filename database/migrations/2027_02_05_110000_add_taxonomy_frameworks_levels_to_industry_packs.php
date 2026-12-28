<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * INDUSTRY PACKS, STEP 3 (26 Dec 2026): THE REST OF WHAT A SET-UP ORGANISATION HOLDS. FOUR NEW TABLES AND FOUR NEW COLUMNS ON THE PACK'S OWN TABLES; NOTHING OF THE PRODUCT'S IS TOUCHED.
 *
 *   php artisan migrate --path=database/migrations/2027_02_05_110000_add_taxonomy_frameworks_levels_to_industry_packs.php
 *   php artisan migrate --database=live --path=database/migrations/2027_02_05_110000_add_taxonomy_frameworks_levels_to_industry_packs.php     (live: scratch-table rehearsal first, Docs/agentic-crm/DB-RULES.md)
 *
 * The first pack (steps 1 and 2) carried departments, roles, tasks, skills, KASBA items, competencies and what each role requires. An audit of what tenants 6, 3, 1 and a freshly created tenant 28 hold
 * (Docs/industry-packs/AUDIT-2026-12-26-WHAT-WAS-MISSING.md) found four more kinds of setup-once content that a new organisation starts without:
 *
 *   industry_pack_taxonomy          the competency GROUPS (a competency type) and CATEGORIES under them: the two-level tree of the Competency Library (`competency_taxonomy`). `parent_ref` NULL = a group.
 *   industry_pack_frameworks        named bundles of competencies, optionally for one job role (`s_competency_frameworks`); `industry_pack_framework_items` = the members with their default level.
 *   industry_pack_levels            the STANDARD proficiency text: the organisation's five-level scale (`s_proficiency_levels`) and the five-level descriptors of knowledge, ability, attitude and behaviour
 *                                   (`s_proficiency_knowledge` ...). One `scale` column tells which; the text is the same for every industry (it was identical in tenants 1 to 8).
 *   industry_pack_competencies.taxonomy_ref   the category a competency is filed under (NULL = not filed).
 *   industry_packs.taxonomy_count / frameworks_count / levels_count   what the form shows beside each tick.
 *
 * Why the new tables are the pack's and not tenant tables: the same reason as step 1. They hold the master; the organisation's own rows are written by IndustryPackApplier, mapped in `industry_pack_map`, and
 * only when the organisation does not already hold the same thing (frameworks and scale rows have NO unique key in the product, so the applier is the only thing standing between a re-run and a duplicate).
 *
 * Rules (DB-RULES): additive; no foreign keys; no JSON; utf8mb4_unicode_ci and InnoDB stated; nullable timestamps; guarded through information_schema and repeatable; ALTERs only on the pack's own tables.
 * UNDO: down() drops the four new tables while they are EMPTY; the columns stay (a column that holds data is never dropped by a rollback).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->addColumn('industry_packs', 'taxonomy_count', 'INT UNSIGNED NOT NULL DEFAULT 0', fn (Blueprint $t) => $t->unsignedInteger('taxonomy_count')->default(0));
        $this->addColumn('industry_packs', 'frameworks_count', 'INT UNSIGNED NOT NULL DEFAULT 0', fn (Blueprint $t) => $t->unsignedInteger('frameworks_count')->default(0));
        $this->addColumn('industry_packs', 'levels_count', 'INT UNSIGNED NOT NULL DEFAULT 0', fn (Blueprint $t) => $t->unsignedInteger('levels_count')->default(0));
        $this->addColumn('industry_pack_competencies', 'taxonomy_ref', 'VARCHAR(64) NULL', fn (Blueprint $t) => $t->string('taxonomy_ref', 64)->nullable());

        $this->create('industry_pack_taxonomy', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('ref', 64);
            $t->string('parent_ref', 64)->nullable();
            $t->string('name', 191);
            $t->unsignedInteger('sort_order')->default(0);
            $t->unique(['pack_id', 'ref'], 'uq_ipx_ref');
        });

        $this->create('industry_pack_frameworks', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('ref', 64);
            $t->string('name', 191);
            $t->text('description')->nullable();
            $t->string('version', 30)->nullable();
            $t->string('jobrole', 191)->nullable();
            $t->string('role_ref', 64)->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->unique(['pack_id', 'ref'], 'uq_ipf_ref');
        });

        $this->create('industry_pack_framework_items', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('framework_ref', 64);
            $t->string('competency_code', 64);
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $t->index(['pack_id', 'framework_ref'], 'ix_ipfi_framework');
        });

        $this->create('industry_pack_levels', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('scale', 16);
            $t->unsignedTinyInteger('level');
            $t->string('word', 191);
            $t->text('description')->nullable();
            $t->unique(['pack_id', 'scale', 'level'], 'uq_ipl_scale_level');
        });
    }

    public function down(): void
    {
        foreach (['industry_pack_levels', 'industry_pack_framework_items', 'industry_pack_frameworks', 'industry_pack_taxonomy'] as $table) {
            if ($this->tableExists($table) && DB::table($table)->count() === 0) {
                Schema::dropIfExists($table);
            }
        }
    }

    private function addColumn(string $table, string $column, string $mariaDefinition, callable $portable): void
    {
        if (! $this->tableExists($table) || $this->columnExists($table, $column)) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$mariaDefinition}");

            return;
        }

        Schema::table($table, function (Blueprint $t) use ($portable) {
            $portable($t);
        });
    }

    private function create(string $table, callable $define): void
    {
        if ($this->tableExists($table)) {
            return;
        }

        Schema::create($table, function (Blueprint $t) use ($define) {
            if ($this->isMariaDb()) {
                $t->engine = 'InnoDB';
                $t->charset = 'utf8mb4';
                $t->collation = 'utf8mb4_unicode_ci';
            }

            $define($t);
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

        return ! empty(DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]));
    }

    private function columnExists(string $table, string $column): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasColumn($table, $column);
        }

        return ! empty(DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [$table, $column]));
    }
};
