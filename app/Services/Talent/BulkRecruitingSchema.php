<?php

namespace App\Services\Talent;

use App\Support\ColumnExists;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Is the database ready for the bulk actions on candidates (recruiter, tags, candidate e-mail)?
 *
 * WHY THIS EXISTS
 *
 * A migration is not a schema, and the code is deployed BEFORE the migration on some hosts: `2026_12_22_120000_add_bulk_recruiting_tables` adds a column to
 * `talent_job_applications` and two new tables, and until somebody runs it nothing here may fall over. The application list must keep answering exactly as it did, and the
 * bulk endpoints must say plainly that they need a database update (409) instead of throwing a 500 with an SQL error.
 *
 * WHY ColumnExists AND NOT Schema::hasColumn
 *
 * Schema::hasColumn() throws "Unknown column 'generation_expression'" on the live MariaDB 10.1; ColumnExists uses SHOW COLUMNS there (see its own docblock).
 * For tables, two comments in this codebase disagree about whether Schema::hasTable() is safe on that host (LegacyMariaDbSchemaGrammar says yes, the candidates migration
 * says no), so on MySQL / MariaDB the catalogue is read directly, the way that migration already runs on live.
 *
 * WHY ONLY "YES" IS REMEMBERED
 *
 * Each check costs a query, so a positive answer is kept for the rest of the process: a column or a table that exists does not stop existing. A NEGATIVE answer is asked
 * again every time. Remembering "no" would be wrong in a long-lived worker: the migration is applied, and the worker keeps answering 409 until somebody restarts it.
 * `forget()` empties the memory; tests call it because each of them builds its own database.
 */
final class BulkRecruitingSchema
{
    /** What the endpoints answer when the migration has not been applied on this host. */
    public const NOT_READY_MESSAGE = 'This needs a database update that has not been applied yet.';

    /** @var array<string, true> */
    private static array $known = [];

    public static function hasRecruiterColumn(): bool
    {
        return self::remember('column:talent_job_applications.recruiter_id', static fn () => ColumnExists::has('talent_job_applications', 'recruiter_id'));
    }

    public static function hasTagsTable(): bool
    {
        return self::remember('table:talent_application_tags', static fn () => self::tableExists('talent_application_tags'));
    }

    public static function hasMessagesTable(): bool
    {
        return self::remember('table:talent_candidate_messages', static fn () => self::tableExists('talent_candidate_messages'));
    }

    /** Empties what has been remembered (tests, which build a fresh database each). */
    public static function forget(): void
    {
        self::$known = [];
    }

    private static function tableExists(string $table): bool
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return (int) (DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            )->c ?? 0) > 0;
        }

        return Schema::hasTable($table);
    }

    /** @param callable(): bool $check */
    private static function remember(string $key, callable $check): bool
    {
        if (isset(self::$known[$key])) {
            return true;
        }

        if ($check()) {
            self::$known[$key] = true;

            return true;
        }

        return false;
    }
}
