<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * READ-ONLY integrity check for the center structure (docs/organization-structure/PLAN.md, section 7.3; docs/agentic-crm/DB-RULES.md rule 5).
 *
 *   php artisan org:check
 *   php artisan org:check --connection=live
 *   php artisan org:check --tenant=19
 *
 * Changes nothing. For each rule it prints how many rows break it and the first 20 ids; the exit code is 1 when anything is broken, so it can gate a rollout.
 *
 *   1  an employee whose center is not the center of their department (R7)
 *   2  a department that points at a center that is missing, deleted, or belongs to another institute
 *   3  a child department whose center is not its parent's center (R4)
 *   4  an employee that points at a center that is missing, deleted, or belongs to another institute
 *   5  two centers of one institute with the same name (R1)
 *
 * Not a problem, only reported as a note: links to an INACTIVE center (deactivating keeps the links by design, R9), and people or departments with no center
 * (existing data stays unassigned until an admin assigns it, decision D2). Group delegates are never counted.
 */
class OrgCheckCommand extends Command
{
    protected $signature = 'org:check
        {--connection= : Database connection to inspect (default: the app default)}
        {--tenant= : Restrict to one sub_institute_id}';

    protected $description = 'Read-only check of the center structure: employees, departments and centers that disagree (changes nothing)';

    private const SHOW = 20;

    public function handle(): int
    {
        $db = DB::connection($this->option('connection') ?: null);
        $schema = $db->getSchemaBuilder();

        if (! $schema->hasTable('org_locations')
            || ! $schema->hasColumn('hrms_departments', 'location_id')
            || ! $schema->hasColumn('tbluser', 'location_id')) {
            $this->info('Centers are not installed on this connection (org_locations / location_id are missing). Nothing to check.');

            return self::SUCCESS;
        }

        $tenant = $this->option('tenant') !== null && $this->option('tenant') !== '' ? (int) $this->option('tenant') : null;
        $delegates = $schema->hasColumn('tbluser', 'group_home_user_id');

        $people = fn () => $db->table('tbluser as u')
            ->whereNull('u.deleted_at')
            ->when($delegates, fn ($q) => $q->whereNull('u.group_home_user_id'))
            ->when($tenant !== null, fn ($q) => $q->where('u.sub_institute_id', $tenant));

        $departments = fn (string $alias = 'd') => $db->table('hrms_departments as ' . $alias)
            ->whereNull($alias . '.deleted_at')
            ->when($tenant !== null, fn ($q) => $q->where($alias . '.sub_institute_id', $tenant));

        $problems = 0;

        // 1. employee center != department center
        $problems += $this->report(
            'Employees whose center is not their department\'s center (R7)',
            $people()
                ->join('hrms_departments as d', fn ($j) => $j->on('d.id', '=', 'u.department_id')->on('d.sub_institute_id', '=', 'u.sub_institute_id'))
                ->whereNull('d.deleted_at')
                ->whereNotNull('d.location_id')
                ->where(fn ($q) => $q->whereNull('u.location_id')->orWhereColumn('u.location_id', '<>', 'd.location_id'))
        );

        // 2. department -> missing / deleted / other-tenant center
        $problems += $this->report(
            'Departments pointing at a center that is missing, deleted or another institute\'s',
            $departments()
                ->leftJoin('org_locations as l', fn ($j) => $j->on('l.id', '=', 'd.location_id')->on('l.sub_institute_id', '=', 'd.sub_institute_id')->whereNull('l.deleted_at'))
                ->whereNotNull('d.location_id')
                ->whereNull('l.id'),
            'd.id'
        );

        // 3. child department center != parent center
        $problems += $this->report(
            'Child departments whose center is not their parent\'s center (R4)',
            $departments('c')
                ->join('hrms_departments as p', fn ($j) => $j->on('p.id', '=', 'c.parent_id')->on('p.sub_institute_id', '=', 'c.sub_institute_id'))
                ->whereNull('p.deleted_at')
                ->whereNotNull('p.location_id')
                ->where(fn ($q) => $q->whereNull('c.location_id')->orWhereColumn('c.location_id', '<>', 'p.location_id')),
            'c.id'
        );

        // 4. employee -> missing / deleted / other-tenant center
        $problems += $this->report(
            'Employees pointing at a center that is missing, deleted or another institute\'s',
            $people()
                ->leftJoin('org_locations as l', fn ($j) => $j->on('l.id', '=', 'u.location_id')->on('l.sub_institute_id', '=', 'u.sub_institute_id')->whereNull('l.deleted_at'))
                ->whereNotNull('u.location_id')
                ->whereNull('l.id')
        );

        // 5. duplicate center names inside one institute
        $dupes = $db->table('org_locations')
            ->whereNull('deleted_at')
            ->when($tenant !== null, fn ($q) => $q->where('sub_institute_id', $tenant))
            ->groupBy('sub_institute_id', DB::raw('LOWER(name)'))
            ->havingRaw('COUNT(*) > 1')
            ->select('sub_institute_id', DB::raw('LOWER(name) as lname'), DB::raw('COUNT(*) as n'))
            ->get();

        $problems += $this->line5($dupes);

        // notes (never failures)
        $inactive = (int) $db->table('org_locations as l')
            ->whereNull('l.deleted_at')
            ->where('l.status', 0)
            ->when($tenant !== null, fn ($q) => $q->where('l.sub_institute_id', $tenant))
            ->count();
        $unassigned = (int) $people()->where('u.status', 1)->whereNull('u.location_id')->count();
        $wide = (int) $departments()->whereNull('d.location_id')->count();

        $this->newLine();
        $this->line("Notes: {$inactive} inactive center(s); {$unassigned} active employee(s) with no center yet; {$wide} institute-wide department(s). None of these is a problem.");
        $this->newLine();
        $this->{$problems === 0 ? 'info' : 'error'}($problems === 0 ? 'org:check: 0 problems.' : "org:check: {$problems} problem row(s) - see above.");

        return $problems === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** Print one rule's result; returns the number of broken rows. */
    private function report(string $title, $query, string $idColumn = 'u.id'): int
    {
        $count = (int) (clone $query)->count();
        $this->line(sprintf('%-4s %s: %d', $count === 0 ? 'OK' : 'FAIL', $title, $count));

        if ($count > 0) {
            $ids = (clone $query)->orderBy($idColumn)->limit(self::SHOW)->pluck($idColumn)->all();
            $this->line('       first ' . count($ids) . ' id(s): ' . implode(', ', $ids));
        }

        return $count;
    }

    private function line5($dupes): int
    {
        $count = $dupes->count();
        $this->line(sprintf('%-4s %s: %d', $count === 0 ? 'OK' : 'FAIL', 'Centers sharing a name inside one institute (R1)', $count));

        foreach ($dupes->take(self::SHOW) as $d) {
            $this->line("       institute {$d->sub_institute_id}: \"{$d->lname}\" x{$d->n}");
        }

        return $count;
    }
}
