<?php

namespace App\Console\Commands;

use App\Services\Payroll\LeaveCountingPolicy;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Switch on the corrected payroll leave counting, per organisation, from a payroll month. Master Setup, Track 2, 21 Dec 2026.
 *
 *   php artisan payroll:leave-count-from                          DRY RUN: the impact report for every organisation, start month = next calendar month
 *   php artisan payroll:leave-count-from --tenant=3 --tenant=6    the same, for these organisations only
 *   php artisan payroll:leave-count-from --month=2027-02          a different start month
 *   php artisan payroll:leave-count-from --apply                  write `tenant_setting.payroll.leave_count_from` (no --tenant = every organisation)
 *
 * WHAT THE SETTING DOES. `PayrollController::getTotalDays` stops paying `pending` leave, stops reading withdrawn (soft-deleted) leave, and stops letting a rejected or sent-back leave
 * cut a holiday or weekly off, for payroll months ON OR AFTER the start month (see App\Services\Payroll\LeaveCountingPolicy). Every earlier month, locked month and old payslip keeps
 * today's arithmetic. Until this command writes a month for an organisation, nothing changes for it.
 *
 * THE IMPACT REPORT, which the owner asked to see before any deploy: for each organisation and each of the THREE PAYROLL MONTHS BEFORE the start month, how many leave rows overlapping that
 * month are `pending` (would stop being paid) and how many are withdrawn (would stop being read), how many people they belong to, and whether a payroll month lock already covers the
 * month. It describes what the rule WOULD have changed in the recent past, as a size of the thing; it does not touch those months. People are counted through the EMPLOYEE's organisation
 * (`tbluser.sub_institute_id`), the same way `getTotalDays` now reads leave.
 *
 * SAFETY. This command only ever SELECTs from the leave, user, school and payroll tables. Its single write is one row per organisation in `tenant_setting`, and only with --apply:
 * `updateOrInsert` on the unique key `(sub_institute_id, setting_key)`. It never runs an UPDATE or DELETE on leave or payroll tables. `--apply` refuses a start month earlier than the
 * current calendar month, because an earlier month is history that must not move.
 *
 * WHY IT WRITES `tenant_setting` ITSELF. `TenantSettings::save()` only stores the keys in `TenantSettings::DEFAULTS`, and `payroll.leave_count_from` is not one of them (it would be
 * silently ignored), so the row is written here, for this one key, exactly the way `TenantSettings::save()` writes its own (created_at only on insert).
 */
class PayrollLeaveCountFrom extends Command
{
    protected $signature = 'payroll:leave-count-from
                            {--month= : First payroll month that uses the corrected leave counting, as YYYY-MM (default: next calendar month)}
                            {--tenant=* : Only this sub_institute_id (repeat the option for more than one)}
                            {--apply : Write the setting. Without it this is a dry run and nothing is written}';

    protected $description = 'Impact report for, and activation of, the corrected payroll leave counting from a payroll month (dry run unless --apply)';

    private const HISTORY_MONTHS = 3;

    private const MONTH_LABELS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $month = $this->option('month');
        if ($month === null || $month === '') {
            $month = now()->startOfMonth()->addMonth()->format('Y-m');
        } else {
            $month = LeaveCountingPolicy::validMonth($month);
            if ($month === null) {
                $this->error('--month must be a real month as YYYY-MM, for example 2027-01.');

                return self::FAILURE;
            }
        }

        // An earlier month is history: its payslips and locks must not move.
        if ($apply && $month < now()->format('Y-m')) {
            $this->error("Refused: {$month} is before the current month (" . now()->format('Y-m') . '). The corrected counting starts from the next payroll month, never from a past one.');

            return self::FAILURE;
        }

        $tenants = $this->resolveTenants();
        if ($tenants === null) {
            return self::FAILURE;
        }

        if ($tenants === []) {
            $this->warn('No organisation to report on.');

            return self::SUCCESS;
        }

        $history = $this->historyMonths($month);

        $this->line(($apply ? 'APPLY' : 'DRY RUN') . ": corrected leave counting from payroll month {$month}; impact measured on "
            . implode(', ', array_map(fn (Carbon $m) => $m->format('Y-m'), $history)) . '.');

        $detail = [];
        $summary = [];

        foreach ($tenants as $tenant) {
            $locks = $this->lockedMonths($tenant);
            $people = [];
            $pendingTotal = $withdrawnTotal = $lockedAffected = 0;

            foreach ($history as $monthStart) {
                $rows = $this->affectedRows($tenant, $monthStart);
                $pending = $rows->where('kind', 'pending')->count();
                $withdrawn = $rows->where('kind', 'withdrawn')->count();
                $who = $rows->pluck('user_id')->unique();
                $locked = $this->isLocked($locks, $monthStart);

                foreach ($who as $userId) {
                    $people[$userId] = true;
                }

                $pendingTotal += $pending;
                $withdrawnTotal += $withdrawn;
                if ($locked && ($pending + $withdrawn) > 0) {
                    $lockedAffected++;
                }

                if ($pending + $withdrawn > 0 || $locked) {
                    $detail[] = [$tenant, $monthStart->format('Y-m'), $pending, $withdrawn, $who->count(), $locked ? 'locked' : 'open'];
                }
            }

            $current = $this->storedStartMonth($tenant);

            $summary[] = [
                $tenant,
                $pendingTotal,
                $withdrawnTotal,
                count($people),
                $lockedAffected,
                $current ?? 'none',
                $apply ? $this->applyTo($tenant, $month, $current) : "would set {$month}",
            ];
        }

        if ($detail !== []) {
            $this->line('');
            $this->line('Months with leave that would be counted differently, or already locked:');
            $this->table(['Organisation', 'Month', 'Pending (paid today)', 'Withdrawn (counted today)', 'People', 'Payroll month'], $detail);
        }

        $this->line('');
        $this->table(
            ['Organisation', 'Pending', 'Withdrawn', 'People (3 months)', 'Months locked with such leave', 'Setting now', $apply ? 'Result' : 'Dry run'],
            $summary
        );

        if (! $apply) {
            $this->line('Nothing was written. Read the report with HR, then add --apply to write payroll.leave_count_from = ' . $month . ' for ' . count($tenants) . ' organisation(s).');
        } else {
            LeaveCountingPolicy::flush();
        }

        return self::SUCCESS;
    }

    /**
     * The organisations to work on: the ones named, or every organisation in `school_setup`. Null (after printing why) when the input is not usable.
     *
     * A tenant id is a positive integer; anything else is a typo, and a typo on a command that writes should stop, not be guessed at (the F-134 lesson of `leave:escalate`).
     *
     * @return list<int>|null
     */
    private function resolveTenants(): ?array
    {
        $named = (array) $this->option('tenant');

        if ($named !== []) {
            $ids = [];
            foreach ($named as $value) {
                if (! is_string($value) && ! is_int($value)) {
                    $this->error('--tenant must be a positive whole number.');

                    return null;
                }
                $value = trim((string) $value);
                if (! ctype_digit($value) || (int) $value < 1) {
                    $this->error("--tenant '{$value}' is not a positive whole number.");

                    return null;
                }
                $ids[(int) $value] = true;
            }
            $ids = array_keys($ids);

            if (self::hasTable('school_setup')) {
                $known = DB::table('school_setup')->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
                $unknown = array_values(array_diff($ids, $known));
                if ($unknown !== []) {
                    $this->error('No such organisation: ' . implode(', ', $unknown) . '.');

                    return null;
                }
            }

            sort($ids);

            return $ids;
        }

        if (! self::hasTable('school_setup')) {
            $this->error('There is no school_setup table to list the organisations from; name them with --tenant.');

            return null;
        }

        $query = DB::table('school_setup')->orderBy('id');
        if (self::hasColumn('school_setup', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** The three calendar months before the start month, oldest first (first day of each). @return list<Carbon> */
    private function historyMonths(string $month): array
    {
        $start = Carbon::createFromFormat('!Y-m', $month)->startOfMonth();
        $out = [];

        for ($back = self::HISTORY_MONTHS; $back >= 1; $back--) {
            $out[] = $start->copy()->subMonthsNoOverflow($back);
        }

        return $out;
    }

    /**
     * The leave rows of this organisation's employees that overlap the month and would be counted differently: pending and not withdrawn ("pending"), or withdrawn ("withdrawn").
     * `cancelled` is excluded, as payroll excludes it.
     *
     * @return \Illuminate\Support\Collection<int, object{id:int, user_id:int, kind:string}>
     */
    private function affectedRows(int $tenant, Carbon $monthStart)
    {
        $from = $monthStart->format('Y-m-d');
        $to = $monthStart->copy()->endOfMonth()->format('Y-m-d');

        return DB::table('hrms_emp_leaves as hel')
            ->join('tbluser as emp', 'emp.id', '=', 'hel.user_id')
            ->where('emp.sub_institute_id', $tenant)
            ->where('hel.status', '!=', 'cancelled')
            ->where('hel.from_date', '<=', $to)
            ->whereRaw('COALESCE(hel.to_date, hel.from_date) >= ?', [$from])
            ->where(function ($q) {
                $q->whereNotNull('hel.deleted_at')
                    ->orWhere('hel.status', 'pending');
            })
            ->get(['hel.id', 'hel.user_id', 'hel.status', 'hel.deleted_at'])
            ->map(fn ($row) => (object) [
                'id' => (int) $row->id,
                'user_id' => (int) $row->user_id,
                'kind' => $row->deleted_at !== null ? 'withdrawn' : 'pending',
            ]);
    }

    /**
     * The payroll month locks that are in force for the organisation: `locked_at` set and not reopened since (the rule of `PayrollMonthLock::state`). Read here in one query.
     *
     * @return list<array{month: string, year: int}>
     */
    private function lockedMonths(int $tenant): array
    {
        if (! self::hasTable('payroll_month_locks')) {
            return [];
        }

        return DB::table('payroll_month_locks')
            ->where('sub_institute_id', $tenant)
            ->whereNotNull('locked_at')
            ->get(['month', 'year', 'locked_at', 'reopened_at'])
            ->filter(fn ($lock) => $lock->reopened_at === null || $lock->reopened_at < $lock->locked_at)
            ->map(fn ($lock) => ['month' => strtolower(substr((string) $lock->month, 0, 3)), 'year' => (int) $lock->year])
            ->values()
            ->all();
    }

    /**
     * Is this calendar month locked? Months are stored as 'Aug' or 'july' (first three letters, case-insensitive), and January to March of a payroll year are filed under the year
     * the payroll year STARTED in or the one it ends in depending on the writer (the screen sends one, `monthlyPayrollStore` checks the other), so both spellings count.
     */
    private function isLocked(array $locks, Carbon $monthStart): bool
    {
        $label = strtolower(self::MONTH_LABELS[$monthStart->month - 1]);
        $years = [$monthStart->year];
        if ($monthStart->month <= 3) {
            $years[] = $monthStart->year - 1;
        }

        foreach ($locks as $lock) {
            if ($lock['month'] === $label && in_array($lock['year'], $years, true)) {
                return true;
            }
        }

        return false;
    }

    private function storedStartMonth(int $tenant): ?string
    {
        $stored = DB::table('tenant_setting')
            ->where('sub_institute_id', $tenant)
            ->where('setting_key', LeaveCountingPolicy::KEY)
            ->value('setting_value');

        return $stored === null ? null : (string) $stored;
    }

    /** The command's one write: the setting row for one organisation. Returns what to print. */
    private function applyTo(int $tenant, string $month, ?string $current): string
    {
        if ($current === $month) {
            return 'unchanged';
        }

        DB::table('tenant_setting')->updateOrInsert(
            ['sub_institute_id' => $tenant, 'setting_key' => LeaveCountingPolicy::KEY],
            fn (bool $exists) => $exists
                ? ['setting_value' => $month, 'updated_at' => now()]
                : ['setting_value' => $month, 'updated_at' => now(), 'created_at' => now()]
        );

        return $current === null ? "set {$month}" : "changed {$current} -> {$month}";
    }

    /** information_schema directly: `Schema::hasTable()` throws on live's MariaDB 10.1. sqlite (the PHPUnit database) has no information_schema, so it keeps the Schema call. */
    private static function hasTable(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }

    private static function hasColumn(string $table, string $column): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasColumn($table, $column);
        }

        return DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [$table, $column]) !== [];
    }
}
