<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DRAFT (Track EV-A, S1, 7 Dec 2026). NOT in database/migrations yet: the lead moves it there and runs it on dev first. Live (DB3) only on the owner's "go".
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_091500_extend_competency_evidence.php
 *
 * ONE EVIDENCE TABLE FOR EVERY KIND OF FACT (docs: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md, section 2.2). `competency_evidence` already has the person, the competency, the
 * source and the direction; it has no organisation-wide uniqueness, no verification state, no course or task reference and no record of what the rule decided. This adds exactly that,
 * all nullable except `verification` (default 'system'), nothing renamed, retyped or dropped:
 *
 *   course_id      the course an assessment or a certificate came from
 *   task_id        the task a task fact came from
 *   verification   system | recorded | verified | rejected | withdrawn (a task is `recorded` when its own assignee approved it, `verified` when somebody else did)
 *   verified_by / verified_at   who checked it and when (NULL unless verified)
 *   level_allowed  the level the rule allowed for this fact (NULL = evidence only, no level)
 *   rule_key / applied_note     which rule decided and, in a sentence, why a level was or was not written
 *
 * and three keys: UNIQUE `uq_ce_fact` (organisation, person, source type, source id, competency) so a fact can never be written twice, `idx_ce_course` and `idx_ce_task`.
 * Rows whose competency is NULL (the old event-keyed rows) never collide in that key, so old rows are harmless. The table holds 0 rows on live and dev (SELECT, 7 Dec), and the migration
 * refuses to add the key if it ever finds a duplicate fact, with a message, rather than half-applying.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): additive only; no JSON, no default on the nullable columns; guarded per column and per key and repeatable (a second run, or a host that already has
 * some of it, adds only what is missing); existence is asked through information_schema on MySQL / MariaDB, never Schema::hasColumn() (it has thrown on live's 10.1). The code checks for
 * the columns it writes before it writes them (App\Services\Competency\EvidenceRecorder), so a back end deployed before this runs behaves as it did.
 */
return new class extends Migration
{
    private const TABLE = 'competency_evidence';

    public function up(): void
    {
        if (! $this->tableExists()) {
            return;
        }

        $missing = array_values(array_filter(
            ['course_id', 'task_id', 'verification', 'verified_by', 'verified_at', 'level_allowed', 'rule_key', 'applied_note'],
            fn (string $column) => ! $this->columnExists($column)
        ));

        if ($missing !== []) {
            Schema::table(self::TABLE, function (Blueprint $table) use ($missing) {
                if (in_array('course_id', $missing, true)) {
                    $table->unsignedBigInteger('course_id')->nullable()->after('competency_id');
                }
                if (in_array('task_id', $missing, true)) {
                    $table->unsignedBigInteger('task_id')->nullable()->after('course_id');
                }
                if (in_array('verification', $missing, true)) {
                    $table->string('verification', 12)->default('system')->after('direction');
                }
                if (in_array('verified_by', $missing, true)) {
                    $table->unsignedBigInteger('verified_by')->nullable();
                }
                if (in_array('verified_at', $missing, true)) {
                    $table->dateTime('verified_at')->nullable();
                }
                if (in_array('level_allowed', $missing, true)) {
                    $table->unsignedTinyInteger('level_allowed')->nullable();
                }
                if (in_array('rule_key', $missing, true)) {
                    $table->string('rule_key', 40)->nullable();
                }
                if (in_array('applied_note', $missing, true)) {
                    $table->string('applied_note', 191)->nullable();
                }
            });
        }

        if (! $this->indexExists('uq_ce_fact')) {
            $this->refuseDuplicateFacts();
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['sub_institute_id', 'user_id', 'source_type', 'source_id', 'competency_id'], 'uq_ce_fact');
            });
        }
        if (! $this->indexExists('idx_ce_course')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index(['sub_institute_id', 'course_id'], 'idx_ce_course');
            });
        }
        if (! $this->indexExists('idx_ce_task')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index(['sub_institute_id', 'task_id'], 'idx_ce_task');
            });
        }
    }

    public function down(): void
    {
        if (! $this->tableExists()) {
            return;
        }

        foreach (['uq_ce_fact', 'idx_ce_course', 'idx_ce_task'] as $index) {
            if ($this->indexExists($index)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($index) {
                    $index === 'uq_ce_fact' ? $table->dropUnique($index) : $table->dropIndex($index);
                });
            }
        }

        $present = array_values(array_filter(
            ['course_id', 'task_id', 'verification', 'verified_by', 'verified_at', 'level_allowed', 'rule_key', 'applied_note'],
            fn (string $column) => $this->columnExists($column)
        ));
        if ($present !== []) {
            Schema::table(self::TABLE, function (Blueprint $table) use ($present) {
                $table->dropColumn($present);
            });
        }
    }

    /** The unique key cannot be added over duplicate facts: say so instead of failing half-way. */
    private function refuseDuplicateFacts(): void
    {
        $duplicates = DB::table(self::TABLE)
            ->whereNotNull('competency_id')
            ->whereNotNull('source_id')
            ->select('sub_institute_id', 'user_id', 'source_type', 'source_id', 'competency_id')
            ->groupBy('sub_institute_id', 'user_id', 'source_type', 'source_id', 'competency_id')
            ->havingRaw('COUNT(*) > 1')
            ->limit(1)
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException('competency_evidence holds duplicate facts (same organisation, person, source and competency). Resolve them before adding uq_ce_fact; nothing was changed for the key.');
        }
    }

    private function isMariaDb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function tableExists(): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasTable(self::TABLE);
        }

        return ! empty(DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [self::TABLE]));
    }

    private function columnExists(string $column): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasColumn(self::TABLE, $column);
        }

        return ! empty(DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [self::TABLE, $column]));
    }

    private function indexExists(string $index): bool
    {
        if (! $this->isMariaDb()) {
            return collect(DB::select('PRAGMA index_list(' . self::TABLE . ')'))->contains(fn ($row) => ($row->name ?? null) === $index);
        }

        return ! empty(DB::select('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1', [self::TABLE, $index]));
    }
};
