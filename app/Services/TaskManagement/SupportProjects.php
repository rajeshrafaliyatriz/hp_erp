<?php

namespace App\Services\TaskManagement;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the code needs to know about "a Support Project" before it asks the database (Docs/support-projects/CONTRACT.md D1, D3, D12).
 *
 * A Support Project is an ordinary row of `task_management_projects` whose `project_kind` is SUPPORT. Nothing here is a second project system: it names the kind, the two menu rows
 * the rights hang on, and answers one question that matters on a host that runs this code BEFORE its migration has run (dev and live get the migration on different days, and the
 * Task Management screens must not break on the days between): "do the new columns exist yet?". While they do not, every project is a STANDARD one, which is exactly what it was.
 *
 * The answer is remembered for the life of the application instance (one request in production; one test in PHPUnit, where the container is rebuilt per test), never in a static: a
 * static would carry a test's schema into the next test's.
 */
final class SupportProjects
{
    public const KIND_STANDARD = 'STANDARD';

    public const KIND_SUPPORT = 'SUPPORT';

    /** The menu row the Support Projects screens and routes hang their rights on (matched by access_link, never by id: the ids differ between hosts). */
    public const MENU_LINK = '/module/crm/support/projects';

    /** The Support root, the parent of the row above. */
    public const ROOT_LINK = '/module/crm/support';

    /** The right that lets a person read a ticket's own text. */
    public const TICKETS_LINK = '/module/crm/support/tickets';

    private const MEMO = 'support_projects.schema';

    /** Are the two columns of CONTRACT section 3 migration 1 on `task_management_projects`? */
    public static function ready(): bool
    {
        return self::schema()['columns'];
    }

    /**
     * Are the two tables a project and its task links live in there, WITH the columns the project-authority question reads (TaskEditAccess)? Every real host has them; a minimal test
     * world builds a projects table with only the columns it needs (the neighbouring suite SupportQueueAndProjectLinkTest has no `archived_at`), and a permission check must not turn
     * that into a 500: it answers "no project grants anything", which is what the check did before it existed.
     */
    public static function projectTablesReady(): bool
    {
        return self::schema()['projects'];
    }

    /** Is the ticket link table there? */
    public static function ticketsReady(): bool
    {
        return self::schema()['tickets'];
    }

    /** Forget what was learnt about the schema (a test that builds or drops these tables mid-way; the migrations' own tests). */
    public static function forget(): void
    {
        if (function_exists('app') && app()->bound(self::MEMO)) {
            app()->forgetInstance(self::MEMO);
        }
        Cache::forget(self::cacheKey());
    }

    /** SUPPORT or STANDARD, for any project row; a row without the column (a host before the migration) is STANDARD. */
    public static function kindOf(?object $project): string
    {
        $kind = strtoupper(trim((string) ($project->project_kind ?? '')));

        return $kind === self::KIND_SUPPORT ? self::KIND_SUPPORT : self::KIND_STANDARD;
    }

    public static function isSupport(?object $project): bool
    {
        return self::kindOf($project) === self::KIND_SUPPORT;
    }

    /**
     * What this host has, read once per request and, behind that, once per minute for everybody (the answer changes only when a migration runs, and a request that asked the catalogue
     * four times for it would pay for the guard on every call of every project screen). The cache key carries the connection, so dev and live never share an answer. After a migration
     * runs the answer is stale for at most a minute; forget() clears it for the migration's own tests and for a test that builds or drops these tables mid-way.
     *
     * @return array{columns: bool, tickets: bool, projects: bool}
     */
    private static function schema(): array
    {
        $app = app();
        if (! $app->bound(self::MEMO)) {
            $app->instance(self::MEMO, Cache::remember(self::cacheKey(), 60, fn () => [
                'columns' => Schema::hasColumns('task_management_projects', ['project_kind', 'parent_project_id']),
                'tickets' => Schema::hasTable('task_management_project_tickets'),
                'projects' => Schema::hasTable('task_management_project_tasks')
                    && Schema::hasColumns('task_management_project_tasks', ['task_id', 'project_id'])
                    && Schema::hasColumns('task_management_projects', ['sub_institute_id', 'syear', 'status', 'archived_at', 'created_by', 'manager_id', 'sponsor_id']),
            ]));
        }

        return $app->make(self::MEMO);
    }

    private static function cacheKey(): string
    {
        return 'support_projects.schema.' . DB::getDefaultConnection();
    }
}
