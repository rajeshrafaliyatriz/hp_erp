<?php

namespace App\Console\Commands;

use App\Services\Group\GroupDelegates;
use App\Services\Org\DepartmentCenterRules;
use App\Support\OrgLocations;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Seed sample centers, per-center Sales departments, and center assignments for demo institutes.
 *
 *   php artisan org:demo-centers                    dry run: reports what exists and what it would create/move. Writes nothing.
 *   php artisan org:demo-centers --apply            create missing centers/Sales departments and assign up to 2 employees per center
 *   php artisan org:demo-centers --tenant=19        target one active institute (Adajan, Pal, Savarkundla)
 *   --database=live --confirm-live                  act on production (db3). Without --confirm-live a write to `live`/`db3` is refused.
 *
 * Idempotent: re-running `--apply` makes zero changes once the centers, Sales departments, and 2 employees per center are in place.
 * Never touches group delegates (`group_home_user_id IS NOT NULL`) or employees whose department belongs to another center.
 */
class OrgDemoCentersCommand extends Command
{
    protected $signature = 'org:demo-centers
                            {--apply : Write (the default is a dry run)}
                            {--tenant= : Restrict to one sub_institute_id}
                            {--confirm-live : Required to write to the live / db3 connection}
                            {--database= : Connection to act on (default: the app default)}';

    protected $description = 'Seed sample centers, Sales departments, and employee center assignments (dry run by default)';

    private const EMPLOYEES_PER_CENTER = 2;

    /** @var array<string, array{code: string, city: string, state: string, sort_order: int}> */
    private const CENTERS = [
        'Adajan' => ['code' => 'SRT-ADJ', 'city' => 'Surat', 'state' => 'Gujarat', 'sort_order' => 1],
        'Pal' => ['code' => 'SRT-PAL', 'city' => 'Surat', 'state' => 'Gujarat', 'sort_order' => 2],
        'Savarkundla' => ['code' => 'SVR-KND', 'city' => 'Savarkundla', 'state' => 'Gujarat', 'sort_order' => 3],
    ];

    /** @var array<string, list<string>> */
    private const BRANCH_CENTERS = [
        'DEMOB1' => ['Adajan', 'Pal'],
        'DEMOB2' => ['Savarkundla', 'Adajan'],
        'DEMOB3' => ['Pal', 'Savarkundla'],
    ];

    public function handle(): int
    {
        if ($connection = $this->option('database')) {
            DB::setDefaultConnection($connection);
            OrgLocations::forget();
            app()->forgetInstance('group.marker_column');
        }

        $name = DB::getDefaultConnection();
        $apply = (bool) $this->option('apply');

        $this->line(sprintf(
            'database: %s (%s) | mode: %s',
            $name,
            config("database.connections.{$name}.host"),
            $apply ? 'APPLY' : 'dry run'
        ));

        if ($apply && in_array($name, ['live', 'db3'], true) && ! $this->option('confirm-live')) {
            $this->error('That is the PRODUCTION database. Re-run with --confirm-live once you have the go.');

            return self::FAILURE;
        }

        if (! OrgLocations::ready()) {
            $this->error('Centers schema is not ready on this connection (org_locations / location_id missing). Run the center migrations first.');

            return self::FAILURE;
        }

        $targets = $this->resolveTargets();
        if ($targets === null) {
            return self::FAILURE;
        }

        if ($targets === []) {
            $this->warn('No active demo branch institutes (DEMOB1, DEMOB2, DEMOB3) found. Run group:demo-seed --apply first, or pass --tenant=.');

            return self::SUCCESS;
        }

        $hasDelegateMarker = GroupDelegates::markerColumnExists();
        $totals = ['centers_created' => 0, 'departments_created' => 0, 'employees_moved' => 0];

        foreach ($targets as [$tenant, $centerNames]) {
            $tid = (int) $tenant->id;
            $this->newLine();
            $this->info(sprintf('Institute #%d [%s] %s', $tid, $tenant->ShortCode ?: '-', $tenant->SchoolName ?: ''));

            $plannedUserIds = [];

            foreach ($centerNames as $centerName) {
                $meta = self::CENTERS[$centerName];

                $processCenter = function () use ($tid, $centerName, $meta, $apply, $hasDelegateMarker, &$plannedUserIds, &$totals): void {
                    [$centerId, $centerState] = $this->ensureCenter($tid, $centerName, $meta, $apply);
                    if ($centerState === 'created') {
                        $totals['centers_created']++;
                    }

                    [$salesDeptId, $deptState] = $this->ensureSalesDepartment($tid, $centerId, $centerName, $meta, $apply);
                    if ($deptState === 'created') {
                        $totals['departments_created']++;
                    }

                    [$already, $moved] = $this->assignEmployees($tid, $centerId, $salesDeptId, $apply, $hasDelegateMarker, $plannedUserIds);
                    if ($apply) {
                        $totals['employees_moved'] += count($moved);
                    }

                    $centerLabel = $centerId !== null ? "#{$centerId} {$centerName} ({$centerState})" : "{$centerName} ({$centerState})";
                    $deptLabel = $salesDeptId !== null ? "Sales #{$salesDeptId} ({$deptState})" : "Sales ({$deptState})";
                    $moveLabel = count($moved) > 0
                        ? sprintf('%s %d: %s', $apply ? 'moved' : 'would move', count($moved), implode(', ', $moved))
                        : '0 to move';

                    $this->line(sprintf('  center %-28s | dept %-34s | people: %d assigned, %s', $centerLabel, $deptLabel, $already, $moveLabel));
                };

                if ($apply) {
                    DB::transaction($processCenter);
                } else {
                    $processCenter();
                }
            }
        }

        $this->newLine();
        if (! $apply) {
            $this->warn('Dry run: nothing was written. Add --apply to write these changes.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Done: %d center(s) created, %d Sales department(s) created, %d employee(s) assigned.',
            $totals['centers_created'],
            $totals['departments_created'],
            $totals['employees_moved']
        ));

        return self::SUCCESS;
    }

    /**
     * @return list<array{0: object, 1: list<string>}>|null null on invalid --tenant
     */
    private function resolveTargets(): ?array
    {
        $tenantOpt = $this->option('tenant');

        if ($tenantOpt !== null && $tenantOpt !== '') {
            $tid = (int) $tenantOpt;
            if ($tid <= 0) {
                $this->error("Invalid --tenant value: {$tenantOpt}");

                return null;
            }

            $tenant = DB::table('school_setup')
                ->where('id', $tid)
                ->whereNull('deleted_at')
                ->first(['id', 'ShortCode', 'SchoolName']);

            if (! $tenant) {
                $this->error("Active institute #{$tid} was not found.");

                return null;
            }

            return [[$tenant, array_keys(self::CENTERS)]];
        }

        $branches = DB::table('school_setup')
            ->whereIn('ShortCode', array_keys(self::BRANCH_CENTERS))
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['id', 'ShortCode', 'SchoolName']);

        $targets = [];
        foreach ($branches as $branch) {
            $code = (string) $branch->ShortCode;
            $targets[] = [$branch, self::BRANCH_CENTERS[$code] ?? array_keys(self::CENTERS)];
        }

        return $targets;
    }

    /**
     * @param  array{code: string, city: string, state: string, sort_order: int}  $meta
     * @return array{0: ?int, 1: string}
     */
    private function ensureCenter(int $tenantId, string $name, array $meta, bool $apply): array
    {
        $existing = DB::table('org_locations')
            ->where('sub_institute_id', $tenantId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->whereNull('deleted_at')
            ->first(['id']);

        if ($existing) {
            return [(int) $existing->id, 'exists'];
        }

        if (! $apply) {
            return [null, 'would create'];
        }

        $now = now();
        $id = (int) DB::table('org_locations')->insertGetId([
            'sub_institute_id' => $tenantId,
            'name' => $name,
            'code' => $meta['code'],
            'city' => $meta['city'],
            'state' => $meta['state'],
            'status' => 1,
            'sort_order' => $meta['sort_order'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$id, 'created'];
    }

    /**
     * @param  array{code: string, city: string, state: string, sort_order: int}  $meta
     * @return array{0: ?int, 1: string}
     */
    private function ensureSalesDepartment(int $tenantId, ?int $centerId, string $centerName, array $meta, bool $apply): array
    {
        if ($centerId !== null) {
            $existing = DB::table('hrms_departments')
                ->where('sub_institute_id', $tenantId)
                ->where('parent_id', 0)
                ->whereRaw('LOWER(department) = ?', ['sales'])
                ->where('location_id', $centerId)
                ->whereNull('deleted_at')
                ->first(['id']);

            if ($existing) {
                return [(int) $existing->id, 'exists'];
            }

            if (DepartmentCenterRules::duplicateExists($tenantId, 0, 'Sales', $centerId)) {
                return [null, 'skipped: R3 conflict'];
            }

            if (! $apply) {
                return [null, 'would create'];
            }

            $now = now();
            $nextSort = (int) DB::table('hrms_departments')
                ->where('sub_institute_id', $tenantId)
                ->where('parent_id', 0)
                ->max('sort_order');

            $id = (int) DB::table('hrms_departments')->insertGetId([
                'department' => 'Sales',
                'parent_id' => 0,
                'code' => $meta['code'] . '-SLS',
                'description' => null,
                'sort_order' => $nextSort + 1,
                'tasks' => null,
                'roles_responsibility' => null,
                'status' => 1,
                'is_calculated' => 0,
                'sub_institute_id' => $tenantId,
                'location_id' => $centerId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return [$id, 'created'];
        }

        // Dry run where the center does not exist yet: still warn if an institute-wide Sales blocks R3.
        $wideConflict = DB::table('hrms_departments')
            ->where('sub_institute_id', $tenantId)
            ->where('parent_id', 0)
            ->whereRaw('LOWER(department) = ?', ['sales'])
            ->whereNull('location_id')
            ->whereNull('deleted_at')
            ->exists();

        return $wideConflict
            ? [null, 'would skip: R3 conflict']
            : [null, 'would create'];
    }

    /**
     * @param  list<int>  $plannedUserIds
     * @return array{0: int, 1: list<string>}
     */
    private function assignEmployees(
        int $tenantId,
        ?int $centerId,
        ?int $salesDeptId,
        bool $apply,
        bool $hasDelegateMarker,
        array &$plannedUserIds
    ): array {
        $already = $centerId !== null
            ? (int) DB::table('tbluser')
                ->where('sub_institute_id', $tenantId)
                ->where('status', 1)
                ->whereNull('deleted_at')
                ->when($hasDelegateMarker, fn ($q) => $q->whereNull('group_home_user_id'))
                ->where('location_id', $centerId)
                ->count()
            : 0;

        $deficit = max(0, self::EMPLOYEES_PER_CENTER - $already);
        if ($deficit === 0) {
            return [$already, []];
        }

        $candidates = DB::table('tbluser as u')
            ->leftJoin('hrms_departments as d', function ($join) {
                $join->on('d.id', '=', 'u.department_id')
                    ->on('d.sub_institute_id', '=', 'u.sub_institute_id');
            })
            ->where('u.sub_institute_id', $tenantId)
            ->where('u.status', 1)
            ->whereNull('u.deleted_at')
            ->when($hasDelegateMarker, fn ($q) => $q->whereNull('u.group_home_user_id'))
            ->whereNull('u.location_id')
            ->where(function ($q) {
                $q->whereNull('u.department_id')
                    ->orWhere('u.department_id', 0)
                    ->orWhere(function ($wide) {
                        $wide->whereNotNull('d.id')
                            ->whereNull('d.deleted_at')
                            ->whereNull('d.location_id');
                    });
            })
            ->when($plannedUserIds !== [], fn ($q) => $q->whereNotIn('u.id', $plannedUserIds))
            ->orderBy('u.is_admin')
            ->orderBy('u.id')
            ->limit($deficit)
            ->get(['u.id', 'u.first_name', 'u.last_name', 'u.email']);

        if ($candidates->isEmpty()) {
            return [$already, []];
        }

        $ids = $candidates->pluck('id')->map(fn ($v) => (int) $v)->all();

        if ($apply && $centerId !== null) {
            $update = [
                'location_id' => $centerId,
                'updated_at' => now(),
            ];
            if ($salesDeptId !== null) {
                $update['department_id'] = $salesDeptId;
            }

            DB::table('tbluser')
                ->where('sub_institute_id', $tenantId)
                ->whereIn('id', $ids)
                ->update($update);
        } else {
            $plannedUserIds = array_merge($plannedUserIds, $ids);
        }

        $labels = $candidates->map(function ($u) {
            $name = trim(trim((string) $u->first_name) . ' ' . trim((string) $u->last_name));

            return $name !== '' ? "#{$u->id} {$name}" : "#{$u->id} {$u->email}";
        })->all();

        return [$already, $labels];
    }
}
