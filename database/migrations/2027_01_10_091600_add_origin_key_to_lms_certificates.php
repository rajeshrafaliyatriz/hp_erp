<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DRAFT (Track EV-A, S1, 7 Dec 2026). NOT in database/migrations yet: the lead moves it there and runs it on dev first. Live (DB3) only on the owner's "go".
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_091600_add_origin_key_to_lms_certificates.php
 *
 * ONE ORIGINAL CERTIFICATE PER ENROLMENT (EVIDENCE-ARCHITECTURE.md, hazard H1 and section 2.5). Two comments in the code and an old migration say a unique index on
 * `lms_certificates.enrollment_id` exists. It does not, on either host (SHOW CREATE TABLE dev, SHOW INDEX live, 7 Dec), and it could not simply be added: a re-issue copies the
 * enrolment id onto the new row. So the guard is a separate column:
 *
 *   origin_key  VARCHAR(40) NULL   'enrol:<enrolment id>' on the ORIGINAL certificate of that enrolment; NULL on every re-issue and on a certificate with no enrolment.
 *   UNIQUE KEY uq_cert_origin (origin_key)   NULLs never collide, so re-issues are untouched; a second original for the same enrolment is refused by the database.
 *
 * THE BACK-FILL (the only data this changes). Every existing certificate that is not deleted, is not a re-issue (supersedes IS NULL) and carries an enrolment id gets
 * 'enrol:<enrollment_id>' - the lowest certificate id wins if two share an enrolment. Measured on live (SELECT, 7 Dec): 4 certificates, all `CERT-`, 0 duplicates by (person, course).
 * Idempotent: only rows with origin_key NULL are looked at and a key already taken is skipped, so a second run changes nothing.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): additive only (one nullable column, one key); no JSON; guarded and repeatable; information_schema for existence on MySQL / MariaDB.
 * The code checks for the column before it uses it (App\Services\Lms\CourseCertificateIssuer), so a back end deployed before this runs issues certificates as it did.
 */
return new class extends Migration
{
    private const TABLE = 'lms_certificates';

    public function up(): void
    {
        if (! $this->tableExists()) {
            return;
        }

        if (! $this->columnExists('origin_key')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->string('origin_key', 40)->nullable()->after('enrollment_id');
            });
        }

        $this->backfill();

        if (! $this->indexExists('uq_cert_origin')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique('origin_key', 'uq_cert_origin');
            });
        }
    }

    public function down(): void
    {
        if (! $this->tableExists()) {
            return;
        }

        if ($this->indexExists('uq_cert_origin')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique('uq_cert_origin');
            });
        }
        if ($this->columnExists('origin_key')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropColumn('origin_key');
            });
        }
    }

    /** Key the original certificate of each enrolment. Portable (no UPDATE ... JOIN), a handful of rows. */
    private function backfill(): void
    {
        $taken = DB::table(self::TABLE)->whereNotNull('origin_key')->pluck('origin_key')->flip()->all();

        $rows = DB::table(self::TABLE)
            ->whereNull('origin_key')
            ->whereNotNull('enrollment_id')
            ->whereNull('supersedes')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['id', 'enrollment_id']);

        foreach ($rows as $row) {
            $key = 'enrol:' . (int) $row->enrollment_id;
            if (isset($taken[$key])) {
                continue;
            }

            DB::table(self::TABLE)->where('id', $row->id)->whereNull('origin_key')->update(['origin_key' => $key]);
            $taken[$key] = true;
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
