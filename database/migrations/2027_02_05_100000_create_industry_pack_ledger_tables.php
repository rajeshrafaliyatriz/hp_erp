<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * INDUSTRY PACKS, STEP 2 (26 Dec 2026): WHAT EACH ORGANISATION RECEIVED. TWO NEW, EMPTY TABLES; NOTHING IS ALTERED.
 *
 *   php artisan migrate --path=database/migrations/2027_02_05_100000_create_industry_pack_ledger_tables.php
 *   php artisan migrate --database=live --path=database/migrations/2027_02_05_100000_create_industry_pack_ledger_tables.php     (live: scratch-table rehearsal first, see Docs/agentic-crm/DB-RULES.md)
 *
 *   industry_pack_applications   one row per (organisation, component): the latest run of `departments`, `roles`, `tasks`, `skills`, `kasba` or `competencies`, with what it wrote and why it failed if it did.
 *                                This is what "Resume" and the roster's "Industry pack" status read, so a closed browser leaves a resumable state instead of half an organisation.
 *   industry_pack_map            "pack row -> the organisation's row", one per row the organisation can later point at (department, role, skill, KASBA item, competency) and one per set of
 *                                children (the tasks of a role, the skill links of a role). `created` = 1 when the run made the row, 0 when it only linked a row the organisation already held, so a
 *                                rollback by `run_id` removes exactly what the run made and never an organisation's own row. It is also what makes a re-run a no-op and what stops a pack from bringing
 *                                back a row the organisation deleted on purpose. Modelled on `legacy_skill_map`.
 *
 * No new column on any existing table: ten of them carry triggers on the dev host and are the hottest tables of the product, so the provenance lives here (DB-RULES: additive; tenant column BIGINT UNSIGNED
 * NOT NULL and the first column of every unique key; no foreign keys; no JSON; utf8mb4_unicode_ci stated; nullable timestamps; guarded through information_schema; repeatable).
 *
 * KEY WIDTHS (utf8mb4 = 4 bytes a character, Compact row format on live: 767 bytes per column): uq_ipm = 8 + 24*4 + 80*4 = 424 bytes; uq_ipa = 8 + 24*4 = 104 bytes.
 *
 * UNDO: down() drops only these tables, and only while they are EMPTY.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->tableExists('industry_pack_applications')) {
            $this->make('industry_pack_applications', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->unsignedBigInteger('pack_id');
                $t->string('component', 24);
                $t->string('status', 12);
                $t->unsignedInteger('created_count')->default(0);
                $t->unsignedInteger('existing_count')->default(0);
                $t->unsignedInteger('collisions_count')->default(0);
                $t->string('run_id', 32);
                $t->string('error', 500)->nullable();
                $t->unsignedBigInteger('actor_id')->nullable();
                $t->timestamp('applied_at')->nullable();
                $t->timestamp('created_at')->nullable();
                $t->timestamp('updated_at')->nullable();
                $t->unique(['sub_institute_id', 'component'], 'uq_ipa');
                $t->index('run_id', 'ix_ipa_run');
            });
        }

        if (! $this->tableExists('industry_pack_map')) {
            $this->make('industry_pack_map', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->unsignedBigInteger('pack_id');
                $t->string('entity', 24);
                $t->string('pack_ref', 80);
                $t->string('new_table', 48);
                $t->unsignedBigInteger('new_id');
                $t->unsignedTinyInteger('created')->default(1);
                $t->string('run_id', 32);
                $t->timestamp('created_at')->nullable();
                $t->unique(['sub_institute_id', 'entity', 'pack_ref'], 'uq_ipm');
                $t->index('run_id', 'ix_ipm_run');
                $t->index(['new_table', 'new_id'], 'ix_ipm_new');
            });
        }
    }

    public function down(): void
    {
        foreach (['industry_pack_map', 'industry_pack_applications'] as $table) {
            if ($this->tableExists($table) && DB::table($table)->count() === 0) {
                Schema::dropIfExists($table);
            }
        }
    }

    private function make(string $table, callable $define): void
    {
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

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$table]
        ));
    }
};
