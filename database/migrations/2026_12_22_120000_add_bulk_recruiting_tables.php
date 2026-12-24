<?php

use App\Support\ColumnExists;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bulk actions on candidates (22 Dec 2026): who recruits a candidate, the tags HR puts on candidates, and a record of every e-mail HR sends to candidates in bulk.
 *
 *   php artisan migrate --database=mysql --path=database/migrations/2026_12_22_120000_add_bulk_recruiting_tables.php
 *   php artisan migrate --database=live  --path=database/migrations/2026_12_22_120000_add_bulk_recruiting_tables.php
 *
 * Three additive things, each created only when it is not already there (so running it twice, or after a half-finished run, is safe):
 *
 *   talent_job_applications.recruiter_id   bigint unsigned NULL, indexed. A `tbluser.id` of the same organisation, chosen from the hiring team (Recruiter / HR Manager).
 *                                          No foreign key: the codebase keeps references by id and re-checks the tenant when it uses them.
 *   talent_application_tags                one row per (candidate, tag). UNIQUE (application_id, tag), so a candidate cannot carry the same tag twice.
 *   talent_candidate_messages              one row per candidate per bulk e-mail batch, whatever the result (sent / not_sent / failed). The audit trail of what HR sent.
 *
 * ── WHY IT LOOKS THE WAY IT DOES (live is MariaDB 10.1.48) ───────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   - No JSON columns, no generated columns: every column is a plain type.
 *   - utf8mb4 index keys are capped at 767 bytes on live's ROW_FORMAT=Compact. `tag` is varchar(40) = 160 bytes, so UNIQUE (application_id, tag) is 168 bytes and
 *     (sub_institute_id, tag) is 168 bytes. A varchar(191) tag would have been 772 bytes plus the id and would have failed on live while passing on dev.
 *   - Index names are given explicitly, so they stay short and stay the same on every host.
 *   - `tag` carries utf8mb4_unicode_ci on MySQL / MariaDB so the UNIQUE index treats "Java" and "java" as the same tag. SQLite has no such collation and compares bytes, so the
 *     code checks the case-insensitive rule itself as well; the index is the backstop, not the only guard.
 *   - Guards use SHOW COLUMNS (App\Support\ColumnExists), not Schema::hasColumn(), which throws error 1054 on the live MariaDB 10.1 host.
 *
 * down() removes exactly what up() adds and nothing else: the index and the column, then the two tables.
 */
return new class extends Migration
{
    private const APPLICATIONS = 'talent_job_applications';

    private const RECRUITER_INDEX = 'talent_job_applications_recruiter_idx';

    public function up(): void
    {
        if (! ColumnExists::has(self::APPLICATIONS, 'recruiter_id')) {
            Schema::table(self::APPLICATIONS, function (Blueprint $table) {
                $table->unsignedBigInteger('recruiter_id')->nullable();
                $table->index('recruiter_id', self::RECRUITER_INDEX);
            });
        }

        if (! $this->tableExists('talent_application_tags')) {
            $caseInsensitive = $this->isMySql();

            Schema::create('talent_application_tags', function (Blueprint $table) use ($caseInsensitive) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('application_id');

                $tag = $table->string('tag', 40);
                if ($caseInsensitive) {
                    $tag->collation('utf8mb4_unicode_ci');
                }

                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->unique(['application_id', 'tag'], 'talent_application_tags_app_tag_unique');
                $table->index(['sub_institute_id', 'tag'], 'talent_application_tags_tenant_tag_idx');
            });
        }

        if (! $this->tableExists('talent_candidate_messages')) {
            Schema::create('talent_candidate_messages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('application_id');
                $table->string('batch_id', 36);
                $table->unsignedBigInteger('sent_by')->nullable();
                $table->string('subject', 191);
                $table->text('body');
                $table->string('result', 20);
                $table->string('reason', 191)->nullable();
                $table->timestamps();

                $table->index(['sub_institute_id', 'application_id'], 'talent_candidate_messages_tenant_app_idx');
                $table->index('batch_id', 'talent_candidate_messages_batch_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('talent_candidate_messages');
        Schema::dropIfExists('talent_application_tags');

        if (ColumnExists::has(self::APPLICATIONS, 'recruiter_id')) {
            Schema::table(self::APPLICATIONS, function (Blueprint $table) {
                $table->dropIndex(self::RECRUITER_INDEX);
                $table->dropColumn('recruiter_id');
            });
        }
    }

    private function isMySql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /** Schema::hasTable() is doubted on the live MariaDB 10.1 in this codebase; the catalogue is read directly there (as the candidates migration does). */
    private function tableExists(string $table): bool
    {
        if ($this->isMySql()) {
            return (int) (DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            )->c ?? 0) > 0;
        }

        return Schema::hasTable($table);
    }
};
