<?php
/**
 * MASTER SETUP end-to-end proof: the sentinel organisations (21 Dec 2026). Writes to the DEV database only (the app's own connection). It refuses to run when the connection host
 * is the deployed database (128.199.17.97) or when APP_ENV is production. Written by a build agent that could not run it: the lead runs it and fixes whatever fails.
 *
 *   php docs/platform-services/master-setup/_evidence/e2e/ms_sentinel_seed.php <session-file.json OUTSIDE the repository>
 *
 * Five throwaway organisations:
 *   A 99801  yearly leave policy proof          B 99802  monthly leave policy proof          C 99803  paid-leave policy proof
 *   D 99804  never turned on: the old way (control)
 *   E  id from the REAL TenantProvisioner (the path "Create organisation" takes): nine roles, the default sidebar, an administrator, and nothing else.
 *
 * A-D are built by hand with FIXED ids (reserved for this run by the lead; 99501-99504, 99601-99610 and 99701-99702 belong to other sessions and are never touched). Each has the same
 * cast (Asha Admin, Hari HR, Priya Patel, Ravi Shah, Meera Joshi, Karan Mehta), two departments, four leave types with the legacy department allocation, a weekly-off pattern,
 * holidays, last month's attendance and a BASIC salary structure. Rights are COPIED from real profiles (read only: SRC_ADMIN, SRC_HR), the way the onboarding seed does.
 *
 * Every row carries one of the five organisation ids (or belongs to a row that does), so ms_sentinel_cleanup.php removes exactly these rows. Tokens (3 hours) go ONLY to the
 * session file the caller names and are never printed. A manifest of ids (no secrets) is written beside this script as ms_sentinel_manifest.json. The seed refuses to run while a
 * manifest exists, or while any of the ids 99801-99804 is in use.
 *
 * Nothing here sends a message of any kind.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use App\Services\Organization\StandardRoles;
use App\Services\Organization\TenantProvisioner;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

const SRC_ADMIN = 19;                 // administrator, many view rights (read only)
const SRC_HR = 2;                     // hr_manager (read only)
const SRC_EMPLOYEE_MENU = 300;        // Main Dashboard: the whole default sidebar of an Employee (SchoolSetupController::DEFAULT_MENU_RIGHTS['employee'])
const ORGS = ['A' => 99801, 'B' => 99802, 'C' => 99803, 'D' => 99804];
const MASTER_SETUP_LINK = '/platform-services/master-setup';
const HRMS_MODULE_LINK = '/platform-services/workflow?module=hrms';
const LEAVE_YEAR = 2026;              // the leave year the legacy allocation is written for (April 2026 to March 2027)
const BLOCKED_HOSTS = ['128.199.17.97'];

/** Who the six people are. dept null = none. joined null = no joining date (the brief gives dates only to the four employees). */
const CAST = [
    'admin' => ['first' => 'Asha', 'last' => 'Admin', 'role' => 'administrator', 'dept' => null, 'joined' => null, 'gender' => 'F', 'salary' => null],
    'hr' => ['first' => 'Hari', 'last' => 'HR', 'role' => 'hr_manager', 'dept' => 'Support', 'joined' => null, 'gender' => 'M', 'salary' => null],
    'priya' => ['first' => 'Priya', 'last' => 'Patel', 'role' => 'employee', 'dept' => 'Sales', 'joined' => '2022-06-10', 'gender' => 'F', 'salary' => 52000],
    'ravi' => ['first' => 'Ravi', 'last' => 'Shah', 'role' => 'employee', 'dept' => 'Sales', 'joined' => '2026-04-01', 'gender' => 'M', 'salary' => 31200],
    'meera' => ['first' => 'Meera', 'last' => 'Joshi', 'role' => 'employee', 'dept' => 'Sales', 'joined' => '2026-10-15', 'gender' => 'F', 'salary' => 26000],
    'karan' => ['first' => 'Karan', 'last' => 'Mehta', 'role' => 'employee', 'dept' => 'Support', 'joined' => '2025-01-06', 'gender' => 'M', 'salary' => 39000],
];
/** Who gets last month's attendance (Karan gets none, so his payroll days differ). */
const ATTENDS = ['priya', 'ravi', 'meera'];
/** The legacy department allocation: leave type code => days. Leave Without Pay (LTY004) has none, as in a real organisation. */
const ALLOCATION = ['LTY001' => 12, 'LTY002' => 8, 'LTY009' => 15];
const LEAVE_TYPES = [
    'LTY001' => ['name' => 'Casual Leave', 'sort' => 1],
    'LTY002' => ['name' => 'Sick Leave', 'sort' => 2],
    'LTY009' => ['name' => 'Earned Leave', 'sort' => 3],
    'LTY004' => ['name' => 'Leave Without Pay', 'sort' => 4],
];

function abort_seed(string $message, int $code = 3): void
{
    fwrite(STDERR, 'refusing to run: ' . $message . "\n");
    exit($code);
}

/** The columns this host really has (a migration is not a schema). */
function columns_of(string $table): array
{
    static $cache = [];

    return $cache[$table] ??= array_flip(Schema::getColumnListing($table));
}

/** Insert one row with only the columns this host has; returns the new id. */
function put(string $table, array $row): int
{
    return (int) DB::table($table)->insertGetId(array_intersect_key($row, columns_of($table)));
}

/** Insert many uniform rows (same keys in every row) with only the columns this host has. */
function put_many(string $table, array $rows): int
{
    if ($rows === []) {
        return 0;
    }
    $columns = columns_of($table);
    $clean = array_map(fn (array $row) => array_intersect_key($row, $columns), $rows);
    foreach (array_chunk($clean, 100) as $chunk) {
        DB::table($table)->insert($chunk);
    }

    return count($clean);
}

function grant(int $profileId, int $tenant, int $menuId, array $actions): void
{
    $row = ['profile_id' => $profileId, 'menu_id' => $menuId, 'can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) $tenant, 'created_at' => now()];
    foreach ($actions as $a) {
        $row["can_$a"] = 1;
    }
    DB::table('tblgroupwise_rights_g2g')->updateOrInsert(['profile_id' => $profileId, 'menu_id' => $menuId], $row);
}

/** Copy every right of a (read-only) source profile onto a sentinel profile, stamped with the sentinel tenant. */
function copy_rights(int $sourceProfile, int $targetProfile, int $tenant): int
{
    $n = 0;
    foreach (DB::table('tblgroupwise_rights_g2g')->where('profile_id', $sourceProfile)->get(['menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile']) as $row) {
        DB::table('tblgroupwise_rights_g2g')->insert((array) $row + ['profile_id' => $targetProfile, 'sub_institute_id' => (string) $tenant, 'created_at' => now()]);
        $n++;
    }

    return $n;
}

/** The first Monday-to-Friday day on or after $d. */
function first_weekday(Carbon $d): Carbon
{
    $d = $d->copy();
    while ($d->isSaturday() || $d->isSunday()) {
        $d->addDay();
    }

    return $d;
}

/**
 * What PayrollController::getTotalDays gives for a month with NO leave and NO Saturday punch (read in source, not run): attendance rows on non-Sunday, non-holiday days
 * + holiday days + Sundays that are not holidays - sandwich days; zero when there is no attendance at all. $holidayDays lists every holiday day inside the month (a day
 * listed twice counts twice, as in the controller).
 */
function payroll_mirror(Carbon $from, Carbon $to, array $holidayDays, array $attendanceDays): array
{
    $holidayCount = count($holidayDays);
    $holidayDates = array_values(array_unique($holidayDays));
    $sundays = [];
    for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
        if ($d->isSunday()) {
            $sundays[] = $d->format('Y-m-d');
        }
    }
    $weekDays = array_values(array_diff($sundays, $holidayDates));
    $weekOff = count($weekDays);

    $totalAtt = 0;
    $attArr = [];
    for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
        if ($d->isSunday()) {
            continue;
        }
        $day = $d->format('Y-m-d');
        if (in_array($day, $attendanceDays, true) && ! in_array($day, $holidayDates, true)) {
            $totalAtt++;
            $attArr[] = $day;
        }
    }

    $all = array_values(array_unique(array_merge($weekDays, $holidayDates)));
    sort($all);
    $sandwich = 0;
    foreach ($all as $date) {
        $prev = date('Y-m-d', strtotime('-1 day', strtotime($date)));
        $next = date('Y-m-d', strtotime('+1 day', strtotime($date)));
        if (! in_array($prev, $all, true) && ! in_array($next, $all, true) && ! in_array($prev, $attArr, true) && ! in_array($next, $attArr, true)) {
            $sandwich++;
        }
    }

    $total = max($totalAtt + $holidayCount + $weekOff - $sandwich, 0);
    if ($totalAtt === 0) {
        $total = 0;
    }

    return ['att' => $totalAtt, 'holidays' => $holidayCount, 'weekoff' => $weekOff, 'sandwich' => $sandwich, 'payroll_days' => $total];
}

// ── arguments and guards ─────────────────────────────────────────────────────
$sessionFile = $argv[1] ?? null;
if (! $sessionFile) {
    fwrite(STDERR, "usage: php ms_sentinel_seed.php <session-file.json outside the repo>\n");
    exit(2);
}
$repoRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/../../../../..'));
$sessionDir = realpath(dirname($sessionFile));
if ($sessionDir === false) {
    fwrite(STDERR, "the folder of the session file does not exist: " . dirname($sessionFile) . "\n");
    exit(2);
}
$sessionPath = str_replace('\\', '/', $sessionDir) . '/' . basename($sessionFile);
if ($repoRoot !== '' && stripos($sessionPath . '/', $repoRoot . '/') === 0) {
    fwrite(STDERR, "the session file holds live tokens and must be OUTSIDE the repository: " . $sessionPath . "\n");
    exit(2);
}

$connection = (string) config('database.default');
$host = (string) config("database.connections.$connection.host", '');
$database = (string) config("database.connections.$connection.database", '');
if (in_array($host, BLOCKED_HOSTS, true) || app()->environment('production')) {
    abort_seed("this is the deployed database or a production environment (host $host). The sentinel organisations are for DEV only.", 2);
}

$manifestFile = __DIR__ . '/ms_sentinel_manifest.json';
if (is_file($manifestFile)) {
    abort_seed('a manifest already exists. Run ms_sentinel_cleanup.php --apply first.');
}

foreach (['school_setup', 'tbluser', 'tbluserprofilemaster', 'tblgroupwise_rights_g2g', 'tblmenumaster_g2g', 'hrms_departments', 'hrms_leave_types', 'hrms_leave_allocation', 'hrms_holidays',
    'hrms_weekdays', 'hrms_attendances', 'payroll_types', 'employee_salary_structures', 'academic_year', 'org_details', 'personal_access_tokens'] as $table) {
    if (! Schema::hasTable($table)) {
        abort_seed("the table $table does not exist on this connection ($host / $database).");
    }
}
foreach (ORGS as $letter => $id) {
    if (DB::table('school_setup')->where('id', $id)->exists() || DB::table('tbluser')->where('sub_institute_id', $id)->exists() || DB::table('tbluserprofilemaster')->where('sub_institute_id', $id)->exists()) {
        abort_seed("organisation id $id (org $letter) is already in use. Run ms_sentinel_cleanup.php first, or ask the lead who owns it.");
    }
}

$masterMenuId = DB::table('tblmenumaster_g2g')->where('access_link', MASTER_SETUP_LINK)->value('id');
if ($masterMenuId === null) {
    abort_seed('the hidden menu row ' . MASTER_SETUP_LINK . ' does not exist (migration 2027_01_22_100100 has not run on this connection).');
}
$hrmsModuleMenuId = DB::table('tblmenumaster_g2g')->where('access_link', HRMS_MODULE_LINK)->value('id');
if ($hrmsModuleMenuId === null) {
    abort_seed('the Platform Services module row ' . HRMS_MODULE_LINK . ' does not exist on this connection.');
}
$masterMenuId = (int) $masterMenuId;
$hrmsModuleMenuId = (int) $hrmsModuleMenuId;
foreach ([SRC_ADMIN, SRC_HR] as $source) {
    if (DB::table('tblgroupwise_rights_g2g')->where('profile_id', $source)->count() === 0) {
        abort_seed("the source profile $source holds no rights rows on this connection, so there is nothing to copy.");
    }
}

// ── the calendar the seed is built on (computed at run time) ─────────────────
$now = Carbon::now();
$thisMonth = Carbon::create($now->year, $now->month, 1)->startOfDay();
$prevMonth = $thisMonth->copy()->subMonthNoOverflow()->startOfMonth();
$nextMonth = $thisMonth->copy()->addMonthNoOverflow()->startOfMonth();
$prevFrom = $prevMonth->copy()->startOfDay();
$prevTo = $prevMonth->copy()->endOfMonth()->startOfDay();

// Two holidays in the CURRENT month (first Monday-Friday on or after the 10th and the 20th) and one NEXT month (on or after the 10th).
$holidays = [
    ['name' => 'Test Holiday One', 'date' => first_weekday(Carbon::create($thisMonth->year, $thisMonth->month, 10))->format('Y-m-d')],
    ['name' => 'Test Holiday Two', 'date' => first_weekday(Carbon::create($thisMonth->year, $thisMonth->month, 20))->format('Y-m-d')],
    ['name' => 'Test Holiday Three', 'date' => first_weekday(Carbon::create($nextMonth->year, $nextMonth->month, 10))->format('Y-m-d')],
];

// One punch row per Monday-Friday day of the previous month.
$weekdaysPrev = [];
$sundaysPrev = 0;
$saturdaysPrev = 0;
for ($d = $prevFrom->copy(); $d->lte($prevTo); $d->addDay()) {
    if ($d->isSunday()) {
        $sundaysPrev++;
    } elseif ($d->isSaturday()) {
        $saturdaysPrev++;
    } else {
        $weekdaysPrev[] = $d->format('Y-m-d');
    }
}
$holidayDaysPrev = [];
foreach ($holidays as $h) {
    if ($h['date'] >= $prevFrom->format('Y-m-d') && $h['date'] <= $prevTo->format('Y-m-d')) {
        $holidayDaysPrev[] = $h['date'];
    }
}

/** A person's attendance days in the previous month: every Monday-Friday on or after the joining date. */
$attendanceDaysFor = function (string $key) use ($weekdaysPrev): array {
    if (! in_array($key, ATTENDS, true)) {
        return [];
    }
    $joined = CAST[$key]['joined'];

    return array_values(array_filter($weekdaysPrev, fn (string $day) => $joined === null || $day >= $joined));
};

// The numbers the proof will check, derived here by the same rules and written to the manifest and the printout.
$expected = [
    'run_month' => $thisMonth->format('Y-m'),
    'previous_month' => [
        'month' => $prevMonth->format('Y-m'), 'days' => $prevMonth->daysInMonth, 'weekdays_mon_fri' => count($weekdaysPrev), 'saturdays' => $saturdaysPrev, 'sundays' => $sundaysPrev,
        'holidays_in_month' => count($holidayDaysPrev),
    ],
    'holidays' => $holidays,
    'legacy_remaining_before_turn_on' => [],
    'payroll' => [],
];
foreach (CAST as $key => $person) {
    if ($person['role'] !== 'employee') {
        continue;
    }
    $casual = (float) ALLOCATION['LTY001'];
    $sick = (float) ALLOCATION['LTY002'];
    $earned = (float) ALLOCATION['LTY009'];
    $expected['legacy_remaining_before_turn_on'][$key] = ['casual' => $casual, 'sick' => $sick, 'earned' => $earned, 'leave_without_pay' => 0.0, 'overall_remaining' => $casual + $sick + $earned];
    $mirror = payroll_mirror($prevFrom, $prevTo, $holidayDaysPrev, $attendanceDaysFor($key));
    $mirror['attendance_rows'] = count($attendanceDaysFor($key));
    $mirror['basic_prorated'] = $mirror['payroll_days'] === 0 ? 0 : (int) round(($person['salary'] / $prevMonth->daysInMonth) * $mirror['payroll_days']);
    $expected['payroll'][$key] = $mirror;
}

// ── build ────────────────────────────────────────────────────────────────────
$manifest = ['created_at' => date('c'), 'notes' => 'ids only, no secrets', 'organisations' => [], 'orgs' => [], 'users' => [], 'expected' => $expected];
$session = [];
$passwordHash = Hash::make(bin2hex(random_bytes(16)));   // one unknown password for every sentinel person: they sign in with tokens only

$save_manifest = function () use (&$manifest, $manifestFile) {
    file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};

/** A token for a person (3 hours); the plain text goes only to the session array. */
$issue_token = function (string $label, int $userId, int $tenant, int $profileId, string $roleKey, string $userName, string $first, string $full, string $org) use (&$session) {
    $user = tbluserModel::findOrFail($userId);
    $token = $user->createToken('ms-e2e');
    DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['expires_at' => now()->addHours(3)]);
    $session[$label] = ['org' => $org, 'person' => $full, 'user_id' => $userId, 'tenant' => $tenant, 'profile_id' => $profileId, 'role_key' => $roleKey, 'token' => $token->plainTextToken, 'user_name' => $userName, 'first_name' => $first];
};

foreach (ORGS as $letter => $tenant) {
    $lower = strtolower($letter);

    // The organisation row: the shape TenantProvisioner writes (so it carries every column the app reads), with its own id. Contact fields are test addresses; the database
    // defaults keep outbound email OFF and the parent link empty. Written to the manifest at once, so even a failed run can be cleaned.
    DB::table('school_setup')->insert(array_intersect_key([
        'id' => $tenant, 'SchoolName' => "MS TEST ORG $letter (delete me)", 'ShortCode' => "MST$letter", 'ContactPerson' => null, 'Mobile' => null, 'Email' => "ms_e2e_$lower@ms-test.invalid",
        'client_id' => null, 'syear' => '2026', 'institute_type' => 'Services', 'is_lms' => 'N', 'SortOrder' => 0, 'expire_date' => now()->addYear()->toDateString(),
        'created_at' => now(), 'updated_at' => now(),
    ], columns_of('school_setup')));
    $manifest['organisations'][] = $tenant;
    $save_manifest();

    DB::transaction(function () use ($letter, $lower, $tenant, &$manifest, $issue_token, $passwordHash, $masterMenuId, $hrmsModuleMenuId, $holidays, $prevMonth, $thisMonth, $attendanceDaysFor) {
        $stamp = now();
        $info = ['tenant' => $tenant];

        // The academic year the sign-in checks, and a thin organisation profile (the name only).
        put('academic_year', array_merge(TenantProvisioner::academicTerm('2026', $stamp), ['sub_institute_id' => $tenant, 'created_at' => $stamp, 'updated_at' => $stamp]));
        put('org_details', ['sub_institute_id' => $tenant, 'legal_name' => "MS TEST ORG $letter", 'created_at' => $stamp, 'updated_at' => $stamp]);

        // The standard roles (all nine, the same service the provisioner uses); rights copied from real profiles, read only.
        app(StandardRoles::class)->ensureFor($tenant);
        $profiles = DB::table('tbluserprofilemaster')->where('sub_institute_id', $tenant)->whereNotNull('role_key')->pluck('id', 'role_key')->map(fn ($id) => (int) $id)->all();
        foreach (['administrator', 'hr_manager', 'employee'] as $needed) {
            if (! isset($profiles[$needed])) {
                throw new RuntimeException("the standard role $needed was not created for organisation $tenant");
            }
        }
        $info['profiles'] = $profiles;
        $info['rights_copied'] = [
            'administrator' => copy_rights(SRC_ADMIN, $profiles['administrator'], $tenant),
            'hr_manager' => copy_rights(SRC_HR, $profiles['hr_manager'], $tenant),
        ];
        grant($profiles['employee'], $tenant, SRC_EMPLOYEE_MENU, ['view']);
        // The Master Setup right: the hidden row, all four rights, the Administrator profile only. The HR profile must NOT hold it (it may have been copied), but holds the
        // Platform Services module row for HRMS with view only: the "module-row-only" person.
        grant($profiles['administrator'], $tenant, $masterMenuId, ['view', 'add', 'edit', 'delete']);
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profiles['hr_manager'])->where('menu_id', $masterMenuId)->delete();
        grant($profiles['hr_manager'], $tenant, $hrmsModuleMenuId, ['view']);

        // Two departments.
        $dept = [];
        foreach (['Sales', 'Support'] as $name) {
            $dept[$name] = put('hrms_departments', ['department' => $name, 'sub_institute_id' => $tenant, 'status' => 1, 'is_calculated' => 0, 'sort_order' => 0, 'created_at' => $stamp, 'updated_at' => $stamp]);
        }
        $info['departments'] = $dept;

        // The six people, and a 3-hour token for each.
        $userIds = [];
        $employeeNos = [];
        $n = 0;
        foreach (CAST as $key => $person) {
            $n++;
            $userName = "ms_e2e_{$lower}_$key";
            $employeeNo = 'MS' . $letter . '-' . sprintf('%03d', $n);
            $employeeNos[$key] = $employeeNo;
            $userId = put('tbluser', [
                'user_name' => $userName, 'email' => $userName . '@ms-test.invalid', 'password' => $passwordHash, 'first_name' => $person['first'], 'last_name' => $person['last'],
                'gender' => $person['gender'], 'sub_institute_id' => $tenant, 'user_profile_id' => $profiles[$person['role']], 'status' => 1, 'is_admin' => $person['role'] === 'administrator' ? 1 : 0,
                'department_id' => $person['dept'] === null ? null : $dept[$person['dept']], 'employee_no' => $employeeNo, 'joined_date' => $person['joined'],
                'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            $userIds[$key] = $userId;
            $manifest['users'][$lower . '_' . $key] = $userId;
            $issue_token($lower . '_' . $key, $userId, $tenant, $profiles[$person['role']], $person['role'], $userName, $person['first'], $person['first'] . ' ' . $person['last'], $letter);
        }
        $info['users'] = $userIds;

        // Leave types and the LEGACY department allocation for the leave year (no employee-level rows, no leave requests).
        $typeIds = [];
        foreach (LEAVE_TYPES as $code => $type) {
            $typeIds[$code] = put('hrms_leave_types', ['leave_type_id' => $code, 'leave_type' => $type['name'], 'sort_order' => $type['sort'], 'carry_forward' => 0, 'status' => 1, 'sub_institute_id' => $tenant, 'created_at' => $stamp, 'updated_at' => $stamp]);
        }
        $info['leave_types'] = $typeIds;
        $allocationRows = 0;
        foreach ($dept as $deptId) {
            foreach (ALLOCATION as $code => $days) {
                put('hrms_leave_allocation', ['employee_id' => null, 'department_id' => $deptId, 'leave_type_id' => $typeIds[$code], 'year' => LEAVE_YEAR, 'value' => $days, 'sub_institute_id' => $tenant, 'created_at' => $stamp, 'updated_at' => $stamp]);
                $allocationRows++;
            }
        }
        $info['allocation_rows'] = $allocationRows;

        // Weekly off: Sunday is the weekend, every other day (Saturday included) is a full day.
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            put('hrms_weekdays', ['day' => $day, 'day_type' => $day === 'sunday' ? 'weekend' : 'full', 'sub_institute_id' => $tenant, 'created_at' => $stamp, 'updated_at' => $stamp]);
        }

        // Holidays: payroll reads them with FIND_IN_SET on the department CSV, so BOTH department ids are in `department`.
        $holidayIds = [];
        foreach ($holidays as $h) {
            $holidayIds[] = put('hrms_holidays', ['holiday_name' => $h['name'], 'description' => 'Sentinel holiday for the Master Setup proof', 'day_type' => 'full', 'department' => $dept['Sales'] . ',' . $dept['Support'],
                'from_date' => $h['date'], 'to_date' => $h['date'], 'sub_institute_id' => $tenant, 'created_at' => $stamp, 'updated_at' => $stamp]);
        }
        $info['holiday_ids'] = $holidayIds;

        // Attendance: one punch row per Monday-Friday of the previous month for Priya, Ravi and Meera (Karan none).
        $attendance = [];
        foreach (ATTENDS as $key) {
            foreach ($attendanceDaysFor($key) as $day) {
                $attendance[] = ['user_id' => $userIds[$key], 'employee_no' => $employeeNos[$key], 'day' => $day, 'punchin_time' => "$day 09:30:00", 'punchout_time' => "$day 18:30:00",
                    'work_mode' => 'office', 'in_note' => 1, 'out_note' => 1, 'timestamp_diff' => '09:00:00', 'status' => 1, 'ipaddress_in' => '10.0.0.5', 'ipaddress_out' => '10.0.0.5',
                    'sub_institute_id' => $tenant, 'created_at' => $stamp, 'updated_at' => $stamp];
            }
        }
        $info['attendance_rows'] = put_many('hrms_attendances', $attendance);

        // Payroll: one allowance pay head BASIC (prorated by days: day_count 0) and a structure for each person who has a salary, for the calendar year(s) payroll will look in
        // (it searches the calendar year of the month it is computing). Shape confirmed in PayrollController::payrollStore (the head), employeeSalaryStructureStore (the structure writer) and getEmpMonthlyData (the reader): {"<payroll_types.id>": amount}.
        $basic = put('payroll_types', ['payroll_type' => 1, 'payroll_name' => 'BASIC', 'amount_type' => 1, 'status' => 1, 'sort_order' => 1, 'payroll_percentage' => '0', 'day_count' => '0',
            'sub_institute_id' => $tenant, 'created_at' => $stamp, 'updated_at' => $stamp]);
        $info['payroll_type_id'] = $basic;
        $structureYears = array_values(array_unique([(int) $prevMonth->year, (int) $thisMonth->year]));
        $structureRows = 0;
        foreach (CAST as $key => $person) {
            if ($person['salary'] === null) {
                continue;
            }
            foreach ($structureYears as $year) {
                put('employee_salary_structures', ['employee_id' => $userIds[$key], 'employee_salary_data' => json_encode([(string) $basic => $person['salary']]), 'year' => $year,
                    'sub_institute_id' => $tenant, 'created_at' => $stamp, 'updated_at' => $stamp]);
                $structureRows++;
            }
        }
        $info['salary_structure_rows'] = $structureRows;

        $manifest['orgs'][$letter] = $info;
    });
    $save_manifest();
}

// ── ORGANISATION E: through the REAL provisioner, and nothing added ──────────
$provisioner = app(TenantProvisioner::class);
$result = $provisioner->provision([
    'name' => 'MS TEST ORG E (delete me)', 'short_code' => $provisioner->deriveShortCode('MS TEST ORG E'), 'contact_person' => null, 'mobile' => null, 'email' => 'ms_e2e_e@ms-test.invalid', 'industry' => 'Services',
    'syear' => '2026', 'parent_sub_institute_id' => null, 'admin_first_name' => 'Asha', 'admin_last_name' => 'Admin', 'admin_email' => 'ms_e2e_e_admin@ms-test.invalid',
    'admin_password' => bin2hex(random_bytes(12)), 'admin_mobile' => null,
], null);
$E = (int) $result['tenant_id'];
$manifest['organisations'][] = $E;
$manifest['users']['e_admin'] = (int) $result['admin_user_id'];
$manifest['orgs']['E'] = ['tenant' => $E, 'client_id' => $result['client_id'], 'profiles' => $result['profiles'], 'admin_user_id' => $result['admin_user_id'], 'rights' => $result['rights']];
$save_manifest();

DB::transaction(function () use ($issue_token, $result, $E) {
    $issue_token('e_admin', (int) $result['admin_user_id'], $E, (int) $result['profiles']['administrator'], 'administrator', 'ms_e2e_e_admin@ms-test.invalid', 'Asha', 'Asha Admin', 'E');
});
$eRight = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $result['profiles']['administrator'])->where('menu_id', $masterMenuId)->first(['can_view', 'can_add', 'can_edit', 'can_delete']);
$manifest['orgs']['E']['master_setup_right_for_administrator'] = $eRight === null ? null : (array) $eRight;
$save_manifest();

file_put_contents($sessionPath, json_encode($session, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
@chmod($sessionPath, 0600);

$counts = [];
foreach ($manifest['orgs'] as $letter => $info) {
    $counts[$letter] = array_intersect_key($info, array_flip(['tenant', 'rights_copied', 'allocation_rows', 'attendance_rows', 'salary_structure_rows', 'master_setup_right_for_administrator']));
}
echo json_encode([
    'status' => 'seeded', 'connection' => ['host' => $host, 'database' => $database], 'organisations' => $manifest['organisations'], 'users' => $manifest['users'], 'tokens_written' => count($session),
    'session_file' => $sessionPath, 'manifest_file' => $manifestFile, 'per_org' => $counts, 'E_master_setup_right' => $manifest['orgs']['E']['master_setup_right_for_administrator'], 'expected' => $expected,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
