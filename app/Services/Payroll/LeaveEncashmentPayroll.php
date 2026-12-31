<?php

namespace App\Services\Payroll;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE PAY LINE OF A CASHED-IN LEAVE (Master Setup, Track 5B, 22 Dec 2026): how the money of an approved request reaches payroll, without one line of `PayrollController` changing.
 *
 * WHAT PAYROLL ALREADY DOES, and the only door used (read in `PayrollController`, `Docs/platform-services/master-setup/_evidence/p1-encashment-payroll-path.md` section 2):
 *   - `getEmpMonthlyData` reads the person's salary structure of the CALENDAR year of the month (`$searchedYear`: the screen sends the financial-year start year and the code adds one for
 *     Jan, Feb and Mar), then for every active pay head that is IN the structure it adds the amount of `hrms_emp_payroll_deduction` filed under the same tenant, person, month, calendar
 *     year and head. So the row is written under the calendar year of the month, never the financial year, and the head must be in the structure or the row is silently ignored.
 *   - a head with `day_count = '1'` is not pro-rated by the days worked; an allowance (`payroll_type = 1`) adds to the net pay.
 *   - the month is checked against `payroll_month_locks` with the same calendar-year spelling when a month is saved, so this class asks the same question the same way.
 *
 * WHAT THIS CLASS DOES, in two steps so that a refusal never leaves half a pay line behind:
 *   `plan()`  read only. Picks the payroll month (this month; the next one when this one is locked; a refusal when both are), reads the person's BASIC for that calendar year, and checks the
 *             head "Leave encashment" if the organisation already has one. Every refusal is a `DomainException` whose message is a sentence a person can read.
 *   `post()`  writes: the head on first use, the head into the person's salary structure at 0 when it is absent, and the pay row. The row's amount is the SUM of the person's approved requests
 *             of that payroll month (recomputed from the requests, so it is repeatable and never adds to a number read back from the pay row). The caller's transaction covers all of it.
 *
 * KNOWN LIMITS (said, not hidden): payroll zeroes every line of a person with no payable days in the month (`getEmpMonthlyData`: `if ($totalDay == 0)`), and an already saved payslip keeps its
 * saved figures until payroll saves it again. Tax is whatever payroll already does with an allowance.
 */
final class LeaveEncashmentPayroll
{
    /** The name of the pay head, as it shows on the payroll screens. It must never be BASIC, GRADE PAY, D.A, PF or PT: payroll finds those by name. */
    public const HEAD = 'Leave encashment';

    /** The pay table the line is written to (payroll's own "Payroll Deduction" table: it adds to an allowance as well as to a deduction). */
    public const PAY_TABLE = 'hrms_emp_payroll_deduction';

    /** The requests the pay row is the sum of (one row per request: `LeaveEncashmentEngine`). */
    public const REQUEST_TABLE = 'hrms_leave_encashment';

    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    private const MONTH_NAMES = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    private PayrollMonthLock $lock;

    public function __construct(?PayrollMonthLock $lock = null)
    {
        $this->lock = $lock ?? new PayrollMonthLock();
    }

    // ── the payroll month ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The payroll month a line approved on `$today` goes to: the calendar month of that day in the organisation's clock, or the next one when that is locked.
     * `locked` is true only when BOTH are locked (nothing can be approved then); `refusal` then holds the sentence.
     *
     * @return array{month: string, number: int, year: int, name: string, days: int, moved: bool, locked: bool, refusal: ?string}
     */
    public function monthFor(int $tenant, string $today): array
    {
        $year = (int) substr($today, 0, 4);
        $number = (int) substr($today, 5, 2);
        $nextNumber = $number === 12 ? 1 : $number + 1;
        $nextYear = $number === 12 ? $year + 1 : $year;

        if (! $this->lock->isLocked($tenant, self::MONTHS[$number - 1], $year)) {
            return $this->month($number, $year, false, false);
        }
        if (! $this->lock->isLocked($tenant, self::MONTHS[$nextNumber - 1], $nextYear)) {
            return $this->month($nextNumber, $nextYear, true, false);
        }

        $first = $this->month($number, $year, false, true);
        $second = $this->month($nextNumber, $nextYear, true, true);

        return array_merge($first, ['refusal' => 'Payroll for ' . $first['name'] . ' and ' . $second['name'] . ' is locked. Ask payroll to reopen a month.']);
    }

    /** @return array{month: string, number: int, year: int, name: string, days: int, moved: bool, locked: bool, refusal: ?string} */
    private function month(int $number, int $year, bool $moved, bool $locked): array
    {
        return [
            'month' => self::MONTHS[$number - 1],
            'number' => $number,
            'year' => $year,
            'name' => self::MONTH_NAMES[$number - 1] . ' ' . $year,
            'days' => CarbonImmutable::create($year, $number, 1)->daysInMonth,
            'moved' => $moved,
            'locked' => $locked,
            'refusal' => null,
        ];
    }

    // ── BASIC and the value of a day ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What a day is worth for the person in the payroll month `$month` (from `monthFor`): BASIC and the days of the month, or null when it cannot be worked out. For a screen that only
     * wants to show an estimate: never throws a refusal.
     *
     * @param  array{year: int, days: int, number: int}  $month
     * @return array{basic: int, month_days: int, per_day: float}|null
     */
    public function estimate(int $tenant, int $userId, array $month): ?array
    {
        try {
            $basic = $this->basicFor($tenant, $userId, (int) $month['year']);
        } catch (DomainException) {
            return null;
        }

        // what one day is divided by: the days of the month unless the organisation chose another way (Master Setup > Leaving the company > one day of pay): ONE rule shared with the final dues
        $divisor = \App\Services\People\DayOfPay::divisor($tenant, $userId, (int) $month['year'], (int) $month['number']);

        return ['basic' => $basic['amount'], 'month_days' => $divisor, 'per_day' => round($basic['amount'] / max($divisor, 1), 6)];
    }

    /**
     * The person's BASIC for a calendar year, or a refusal in words. BASIC is the active pay head of the organisation named BASIC that is in the person's salary structure of that year; it
     * must be a fixed amount (not a percentage) and more than 0. Nothing is ever guessed.
     *
     * @return array{amount: int, head_id: int, structure_id: int, structure: array<int|string, mixed>, name: string}
     *
     * @throws DomainException
     */
    public function basicFor(int $tenant, int $userId, int $year): array
    {
        $name = $this->personName($tenant, $userId);

        // read the way payroll reads it: the first structure of the person for the calendar year (deleted_at is not looked at by payroll either)
        $structure = DB::table('employee_salary_structures')
            ->where('sub_institute_id', $tenant)->where('employee_id', $userId)->where('year', $year)
            ->orderBy('id')->first();
        if ($structure === null) {
            throw new DomainException($name . ' has no salary set up for ' . $year . ', so the value of a day cannot be worked out. Ask payroll to set it up.');
        }
        $data = json_decode((string) $structure->employee_salary_data, true);
        $data = is_array($data) ? $data : [];

        // payroll takes every head with status 1 (it does not look at deleted_at), so this does too
        $candidates = DB::table('payroll_types')
            ->where('sub_institute_id', $tenant)->where('status', 1)
            ->whereRaw('UPPER(TRIM(payroll_name)) = ?', ['BASIC'])
            ->orderBy('id')->get(['id', 'amount_type']);
        if ($candidates->isEmpty()) {
            throw new DomainException('Your payroll has no pay head named BASIC, so the value of a day cannot be worked out. Ask payroll to add it.');
        }

        $inSalary = $candidates->filter(static fn ($head): bool => array_key_exists((int) $head->id, $data))->values();
        if ($inSalary->isEmpty()) {
            throw new DomainException($name . ' has no BASIC amount in the salary for ' . $year . ', so the value of a day cannot be worked out. Ask payroll to correct the salary.');
        }
        if ($inSalary->count() > 1) {
            throw new DomainException('More than one pay head in your payroll is named BASIC. Ask payroll to keep only one of them.');
        }

        $head = $inSalary[0];
        if ((int) $head->amount_type !== 1) {
            throw new DomainException('BASIC is a percentage in your payroll, not a fixed amount, so the value of a day cannot be worked out. Ask payroll to make it a fixed amount.');
        }

        $raw = $data[(int) $head->id];
        $amount = is_numeric($raw) ? (int) round((float) $raw) : 0;
        if ($amount <= 0) {
            throw new DomainException('The BASIC of ' . $name . ' for ' . $year . ' is 0, so a day is worth nothing. Ask payroll to correct the salary.');
        }

        return ['amount' => $amount, 'head_id' => (int) $head->id, 'structure_id' => (int) $structure->id, 'structure' => $data, 'name' => $name];
    }

    // ── plan (read only) and post (writes) ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * Everything that can refuse, checked BEFORE anything is written.
     *
     * @return array{month: string, number: int, year: int, name: string, days: int, moved: bool, locked: bool, refusal: ?string, basic: int, basic_head_id: int, structure_id: int, person: string, head_id: ?int}
     *
     * @throws DomainException
     */
    public function plan(int $tenant, int $userId, string $today): array
    {
        $month = $this->monthFor($tenant, $today);
        if ($month['locked']) {
            throw new DomainException((string) $month['refusal']);
        }

        $basic = $this->basicFor($tenant, $userId, $month['year']);
        // the divisor of a day, the same one the screen's estimate used (`estimate`): the days of the month unless the organisation chose another way (S2 / D)
        $month['days'] = \App\Services\People\DayOfPay::divisor($tenant, $userId, $month['year'], $month['number']);
        $head = $this->findHead($tenant, false);
        if ($head !== null) {
            $this->assertFits((int) $head->id);
        }

        return $month + [
            'basic' => $basic['amount'],
            'basic_head_id' => $basic['head_id'],
            'structure_id' => $basic['structure_id'],
            'person' => $basic['name'],
            'head_id' => $head !== null ? (int) $head->id : null,
        ];
    }

    /**
     * Writes the pay line of a request that has just been approved (its row already says `approved`, the payroll month and its amount): the head, the head in the salary structure, the pay row.
     * Call it inside the transaction that approves.
     *
     * @param  array{month: string, year: int, structure_id: int}  $plan  what `plan()` returned
     * @return array{head_id: int, amount: int, created_head: bool, added_to_salary: bool}
     *
     * @throws DomainException
     */
    public function post(int $tenant, int $userId, int $actorId, array $plan): array
    {
        $head = $this->findHead($tenant, true);
        $created = false;
        if ($head === null) {
            $sort = (int) DB::table('payroll_types')->where('sub_institute_id', $tenant)->max('sort_order');
            $headId = (int) DB::table('payroll_types')->insertGetId([
                'payroll_type' => 1,                 // an allowance: it adds to the net pay
                'payroll_name' => self::HEAD,
                'amount_type' => 1,                  // a fixed amount
                'status' => 1,
                'day_count' => '1',                  // not pro-rated by the days worked
                'sort_order' => $sort + 1,
                'sub_institute_id' => $tenant,
                'payroll_percentage' => '0',
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $created = true;
        } else {
            $headId = (int) $head->id;
        }
        $this->assertFits($headId);

        // the head must be IN the person's salary structure or payroll ignores the row
        $structure = DB::table('employee_salary_structures')->where('id', $plan['structure_id'])->first();
        $data = $structure !== null ? json_decode((string) $structure->employee_salary_data, true) : null;
        $data = is_array($data) ? $data : [];
        $added = false;
        if ($structure !== null && ! array_key_exists($headId, $data)) {
            $data[$headId] = 0;
            DB::table('employee_salary_structures')->where('id', $plan['structure_id'])->update(['employee_salary_data' => json_encode((object) $data), 'updated_at' => now()]);
            $added = true;
        }

        // the pay row: the sum of the person's approved requests of this payroll month, recomputed
        // a LOCKING read: it sees what the other approval committed whatever this transaction has already read (the pay row must be the sum of ALL the approved requests)
        $amount = (int) DB::table(self::REQUEST_TABLE)
            ->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('status', 'approved')
            ->where('payroll_month', $plan['month'])->where('payroll_year', $plan['year'])
            ->lockForUpdate()
            ->sum('amount');

        $key = ['sub_institute_id' => $tenant, 'employee_id' => $userId, 'month' => $plan['month'], 'year' => $plan['year'], 'deduction_type' => $headId];
        $row = DB::table(self::PAY_TABLE)->where($key)->orderBy('id')->first();
        if ($row === null) {
            DB::table(self::PAY_TABLE)->insert($key + ['deduction_amount' => $amount, 'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now()]);
        } else {
            DB::table(self::PAY_TABLE)->where('id', $row->id)->update(['deduction_amount' => $amount, 'updated_by' => $actorId, 'updated_at' => now()]);
        }

        return ['head_id' => $headId, 'amount' => $amount, 'created_head' => $created, 'added_to_salary' => $added];
    }

    /** Has payroll already saved this person's payslip for the month? (Then it keeps its figures until payroll saves it again.) */
    public function payslipSaved(int $tenant, int $userId, string $month, int $year): bool
    {
        if (! self::tableExists('employee_monthly_salary_data')) {
            return false;
        }

        return DB::table('employee_monthly_salary_data')->where('sub_institute_id', $tenant)->where('employee_id', $userId)->where('month', $month)->where('year', $year)->exists();
    }

    // ── the head ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The organisation's pay head "Leave encashment", or null when it has none yet. A head of that name that is not set up to pay a fixed amount in full is a refusal: it is never changed here.
     *
     * @throws DomainException
     */
    private function findHead(int $tenant, bool $lock): ?object
    {
        $query = DB::table('payroll_types')
            ->where('sub_institute_id', $tenant)->whereNull('deleted_at')
            ->whereRaw('LOWER(TRIM(payroll_name)) = ?', [strtolower(self::HEAD)])
            ->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();   // two approvals at once must not make two heads (a gap lock on the organisation's heads)
        }

        $heads = $query->get(['id', 'payroll_type', 'amount_type', 'status', 'day_count']);
        foreach ($heads as $head) {
            if ((int) $head->payroll_type === 1 && (int) $head->amount_type === 1 && (int) $head->status === 1 && (string) $head->day_count === '1') {
                return $head;
            }
        }
        if ($heads->isNotEmpty()) {
            throw new DomainException('A pay head named "' . self::HEAD . '" already exists but is not set up to pay a fixed extra amount in full: it must be an allowance, switched on, a fixed amount, with "Day wise count" ticked. Ask payroll to correct it.');
        }

        return null;
    }

    /**
     * The pay table keeps the head's number in a column that is a TINYINT on some hosts (largest 127): a bigger number would be clamped silently by a non-strict host and the line would be
     * filed under the wrong head. So the width of the real column is read, and a head that does not fit is refused.
     *
     * @throws DomainException
     */
    private function assertFits(int $headId): void
    {
        $limit = $this->deductionTypeLimit();
        if ($limit !== null && $headId > $limit) {
            throw new DomainException('Payroll on this system cannot yet keep a line for the pay head "' . self::HEAD . '", because the payroll table is too narrow for the number of that head. Ask your system administrator to widen it.');
        }
    }

    /** The largest head number the pay table can hold, or null when it is wide enough for any. A column that cannot be read is treated as the narrowest. */
    private function deductionTypeLimit(): ?int
    {
        $type = null;
        try {
            if (DB::getDriverName() === 'sqlite') {
                foreach (DB::select("PRAGMA table_info('" . self::PAY_TABLE . "')") as $column) {
                    if (($column->name ?? null) === 'deduction_type') {
                        $type = (string) ($column->type ?? '');
                    }
                }
            } else {
                $row = DB::selectOne('SELECT COLUMN_TYPE AS column_type FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [self::PAY_TABLE, 'deduction_type']);
                $type = $row !== null ? (string) $row->column_type : null;
            }
        } catch (QueryException) {
            $type = null;
        }

        $type = strtolower(trim((string) $type));
        if ($type === '') {
            return 127;
        }
        $unsigned = str_contains($type, 'unsigned');

        return match (true) {
            str_starts_with($type, 'tinyint') => $unsigned ? 255 : 127,
            str_starts_with($type, 'smallint') => $unsigned ? 65535 : 32767,
            str_starts_with($type, 'mediumint') => $unsigned ? 16777215 : 8388607,
            $type === 'int' || str_starts_with($type, 'int(') || str_starts_with($type, 'int ') => $unsigned ? 4294967295 : 2147483647,
            default => null,   // bigint, sqlite's integer
        };
    }

    // ── small helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function personName(int $tenant, int $userId): string
    {
        $row = DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->first(['first_name', 'last_name']);
        $name = $row === null ? '' : trim(trim((string) ($row->first_name ?? '')) . ' ' . trim((string) ($row->last_name ?? '')));

        return $name !== '' ? $name : 'This person';
    }

    /** information_schema directly (Schema::hasTable() throws on live's MariaDB 10.1); sqlite, the PHPUnit database, has none. */
    private static function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
}
