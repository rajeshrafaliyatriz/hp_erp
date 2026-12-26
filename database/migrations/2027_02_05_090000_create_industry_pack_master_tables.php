<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * INDUSTRY PACKS, STEP 1 (26 Dec 2026): THE MASTER. ELEVEN NEW, EMPTY TABLES; NOTHING IS ALTERED AND NOTHING IS COPIED HERE.
 *
 *   php artisan migrate --path=database/migrations/2027_02_05_090000_create_industry_pack_master_tables.php
 *   php artisan migrate --database=live --path=database/migrations/2027_02_05_090000_create_industry_pack_master_tables.php     (only after the owner's "go")
 *
 * WHAT A PACK IS. One complete, frozen, versioned starter set for ONE industry (the 43 names in `s_industries.industries`): its departments, job roles, the tasks of each role, the skills and the
 * role-skill links and, where somebody has authored them, KASBA items, competencies and what each role requires. It is the platform's own master: it does NOT point at another organisation (tenant 6 is a
 * customer of the pack like any other), and nothing here is a tenant row. It is read by `App\Services\IndustryPack\*` and COPIED into an organisation on request; the copy is the organisation's own.
 *
 *   industry_packs                     one row per (industry, version); `status` draft -> published (frozen) -> retired; the counts are what the form shows before anything is copied.
 *   industry_pack_departments          the department tree of the industry (one level: `s_industries.department = sub_department` on 317 of 317 rows).
 *   industry_pack_roles                job roles, each with the `ref` of its department.
 *   industry_pack_tasks                tasks of a role, by the `ref` of the role.
 *   industry_pack_skills               the skill library entries the roles use.
 *   industry_pack_role_skills          role -> skill links with the level.
 *   industry_pack_items                knowledge / ability / attitude / behaviour items (a skill item is an `industry_pack_skills` row).
 *   industry_pack_competencies         competencies (+ `_competency_items` the KASBA items of each, `_competency_levels` the 1-5 descriptors).
 *   industry_pack_role_competencies    what each role requires, by `ref`.
 *
 * `ref` IS THE PACK'S OWN KEY. Rows point at each other by ref inside one pack_id, never by a database id, so a pack can be rebuilt, compared and copied without any id of the global catalogue or of a
 * tenant leaking in. The catalogue id a row came from is kept in `catalogue_*_id` as PROVENANCE only.
 *
 * RULES FOLLOWED (docs/agentic-crm/DB-RULES.md): additive; no foreign keys (loose pointers); no JSON; utf8mb4_unicode_ci and InnoDB stated; nullable timestamps only (live runs
 * explicit_defaults_for_timestamp OFF); guarded through information_schema (live is MariaDB 10.1) and repeatable; key widths under the 767-byte per-column limit of the Compact row format. There is no tenant
 * column BECAUSE these are platform master tables, the same as `s_industries` and `s_jobrole`; the per-organisation record of what was copied is the next file (the ledger and the map).
 *
 * UNDO: down() drops only these tables, and only while they are EMPTY (a table holding rows is a pack: it is never dropped by a rollback; the owner decides).
 */
return new class extends Migration
{
    /** @var list<string> in creation order; dropped in reverse. */
    private const TABLES = [
        'industry_packs',
        'industry_pack_departments',
        'industry_pack_roles',
        'industry_pack_tasks',
        'industry_pack_skills',
        'industry_pack_role_skills',
        'industry_pack_items',
        'industry_pack_competencies',
        'industry_pack_competency_items',
        'industry_pack_competency_levels',
        'industry_pack_role_competencies',
    ];

    public function up(): void
    {
        $this->create('industry_packs', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('industry', 191);
            $t->unsignedInteger('version');
            $t->string('status', 16)->default('draft');
            $t->string('source_note', 255)->nullable();
            // sha1 of the content of the pack: an identical rebuild is recognised and writes nothing (DB-RULES: a re-run changes nothing).
            $t->string('content_hash', 40)->nullable();
            foreach (['departments', 'roles', 'tasks', 'skills', 'role_skills', 'items', 'competencies', 'competency_items', 'role_competencies'] as $count) {
                $t->unsignedInteger($count . '_count')->default(0);
            }
            $t->unsignedBigInteger('built_by')->nullable();
            $t->timestamp('built_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['industry', 'version'], 'uq_ip_industry_version');
            $t->index('status', 'ix_ip_status');
        });

        $this->create('industry_pack_departments', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('ref', 64);
            $t->string('name', 191);
            $t->unsignedInteger('sort_order')->default(0);
            $t->unique(['pack_id', 'ref'], 'uq_ipd_ref');
        });

        $this->create('industry_pack_roles', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('ref', 64);
            $t->string('department_ref', 64)->nullable();
            $t->string('jobrole', 191);
            $t->string('track', 191)->nullable();
            $t->string('jobrole_category', 50)->nullable();
            $t->text('description')->nullable();
            $t->text('performance_expectation')->nullable();
            $t->text('related_jobrole')->nullable();
            $t->string('education', 191)->nullable();
            $t->string('experience', 191)->nullable();
            $t->string('training', 191)->nullable();
            $t->unsignedBigInteger('catalogue_jobrole_id')->nullable();
            $t->unique(['pack_id', 'ref'], 'uq_ipr_ref');
            $t->index(['pack_id', 'department_ref'], 'ix_ipr_dept');
        });

        $this->create('industry_pack_tasks', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('role_ref', 64);
            $t->string('critical_work_function', 191)->nullable();
            $t->string('task', 191);
            $t->string('task_type', 25)->nullable();
            $t->string('sector', 50)->nullable();
            $t->string('track', 50)->nullable();
            $t->unsignedBigInteger('catalogue_task_id')->nullable();
            $t->index(['pack_id', 'role_ref'], 'ix_ipt_role');
        });

        $this->create('industry_pack_skills', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('ref', 64);
            $t->string('title', 191);
            $t->string('skill_code', 50)->nullable();
            $t->string('category', 191)->nullable();
            $t->string('sub_category', 191)->nullable();
            $t->string('micro_category', 191)->nullable();
            $t->text('description')->nullable();
            $t->unsignedBigInteger('catalogue_skill_id')->nullable();
            $t->unique(['pack_id', 'ref'], 'uq_ips_ref');
        });

        $this->create('industry_pack_role_skills', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('role_ref', 64);
            $t->string('skill_ref', 64);
            $t->string('skill', 191);
            $t->string('skill_code', 50)->nullable();
            $t->string('type', 16)->nullable();
            $t->string('proficiency_level', 20)->nullable();
            $t->string('sector', 191)->nullable();
            $t->string('track', 191)->nullable();
            $t->index(['pack_id', 'role_ref'], 'ix_iprs_role');
            $t->index(['pack_id', 'skill_ref'], 'ix_iprs_skill');
        });

        $this->create('industry_pack_items', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('ref', 64);
            $t->string('kasba_type', 16);
            $t->string('title', 191);
            $t->string('category', 191)->nullable();
            $t->string('sub_category', 191)->nullable();
            $t->text('description')->nullable();
            $t->unique(['pack_id', 'ref'], 'uq_ipi_ref');
        });

        $this->create('industry_pack_competencies', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('code', 64);
            $t->string('name', 191);
            $t->text('description')->nullable();
            $t->string('competency_type', 64)->nullable();
            $t->string('criticality', 32)->nullable();
            $t->unsignedTinyInteger('requires_assessment')->default(0);
            $t->unique(['pack_id', 'code'], 'uq_ipc_code');
        });

        $this->create('industry_pack_competency_items', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('competency_code', 64);
            $t->string('kasba_type', 16);
            $t->string('item_ref', 64)->nullable();
            $t->string('item_label', 191);
            $t->decimal('weight', 5, 2)->nullable();
            $t->index(['pack_id', 'competency_code'], 'ix_ipci_comp');
        });

        $this->create('industry_pack_competency_levels', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('competency_code', 64);
            $t->unsignedTinyInteger('level');
            $t->text('descriptor')->nullable();
            $t->text('indicators')->nullable();
            $t->index(['pack_id', 'competency_code'], 'ix_ipcl_comp');
        });

        $this->create('industry_pack_role_competencies', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('pack_id');
            $t->string('role_ref', 64);
            $t->string('competency_code', 64);
            $t->unsignedTinyInteger('required_proficiency')->nullable();
            $t->unsignedTinyInteger('is_mandatory')->default(1);
            $t->unsignedSmallInteger('remediation_days')->nullable();
            $t->index(['pack_id', 'role_ref'], 'ix_iprc_role');
            $t->index(['pack_id', 'competency_code'], 'ix_iprc_comp');
        });
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            if ($this->tableExists($table) && DB::table($table)->count() === 0) {
                Schema::dropIfExists($table);
            }
        }
    }

    /** Create a table unless it is already there, with the engine and collation of its neighbours stated (dev's database default is latin1). */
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

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$table]
        ));
    }
};
