<?php
/**
 * Track B sentinel organisation 99903 for the real-browser pass of the Shift / Attendance / Schedule merge (22 Dec 2026). DEV database only: it refuses to run on
 * the deployed host (128.199.17.97), on APP_ENV=production, or while 99903 already has rows. Built the way Track A's ss_seed.php builds 99901 and 99902 (which this does
 * NOT touch), plus the menu rights a signed-in person needs to open the screens in the sidebar. Scratch prefix `ss_`.
 *
 *   php ss_b_seed.php <session-file.json OUTSIDE the repository>
 *   php ss_b_cleanup.php --apply        removes exactly these rows
 *
 * Tokens go ONLY to the session file and are never printed. Nothing here sends a message of any kind.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

const ORG = 99903;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97') || config('app.env') === 'production') { fwrite(STDERR, "REFUSED: not the dev database\n"); exit(2); }
$session = $argv[1] ?? null;
if (!$session || str_contains(realpath(dirname($session)) ?: '', 'hp_erp' . DIRECTORY_SEPARATOR . 'Docs')) { fwrite(STDERR, "give a session file path OUTSIDE the repository\n"); exit(2); }
foreach (['tbluser', 'hrms_shifts', 'tbluserprofilemaster', 'hrms_departments', 'school_setup'] as $table) {
    $col = $table === 'school_setup' ? 'id' : 'sub_institute_id';
    if (DB::table($table)->where($col, ORG)->exists()) { fwrite(STDERR, "REFUSED: " . ORG . " already has rows in $table\n"); exit(3); }
}

function cols(string $t): array { static $c = []; return $c[$t] ??= array_flip(Schema::getColumnListing($t)); }
function put(string $t, array $row): int { return (int) DB::table($t)->insertGetId(array_intersect_key($row, cols($t))); }

$week = function (string $mask, ?string $in, ?string $out, ?array $sat = null): array {
    $names = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    $row = [];
    foreach ($names as $i => $n) {
        $on = ($mask[$i] ?? '0') === '1';
        $row[$n] = $on ? 1 : 0;
        $row[$n . '_in_date'] = $on ? $in : null;
        $row[$n . '_out_date'] = $on ? $out : null;
    }
    if ($sat && $row['saturday'] === 1) { $row['saturday_in_date'] = $sat[0]; $row['saturday_out_date'] = $sat[1]; }
    return $row;
};

DB::table('school_setup')->insert(array_intersect_key([
    'id' => ORG, 'SchoolName' => 'SS TEST ORG ' . ORG . ' (delete me)', 'ShortCode' => 'SS' . ORG, 'Email' => 'ss_' . ORG . '@ss-test.invalid', 'syear' => '2026', 'institute_type' => 'Services',
    'is_lms' => 'N', 'SortOrder' => 0, 'expire_date' => now()->addYear()->toDateString(), 'created_at' => now(), 'updated_at' => now(),
], cols('school_setup')));

$profiles = [];
foreach ([['admin', 'Administrator', 'administrator', 1], ['hr', 'HR Manager', 'hr_manager', 2], ['employee', 'Employee', 'employee', 3]] as [$key, $name, $role, $sort]) {
    $profiles[$key] = put('tbluserprofilemaster', ['sub_institute_id' => ORG, 'name' => $name, 'role_key' => $role, 'status' => 1, 'sort_order' => $sort, 'created_at' => now()]);
}
$deptA = put('hrms_departments', ['sub_institute_id' => ORG, 'department' => 'ss_Operations', 'status' => 1, 'is_calculated' => 0, 'created_at' => now()]);
$deptB = put('hrms_departments', ['sub_institute_id' => ORG, 'department' => 'ss_Sales', 'status' => 1, 'is_calculated' => 0, 'created_at' => now()]);

// [first, last, profile, department, roster, joined]. Two people with no schedule, one on hours of their own that differ, one with a half-day Saturday, the rest Monday to Friday.
$cast = [
    'admin' => ['Asha', 'Admin', 'admin', null, $week('0000000', null, null), null],
    'hr' => ['Hari', 'HR', 'hr', null, $week('0000000', null, null), null],
    'e1' => ['Una', 'Unset', 'employee', $deptA, $week('0000000', null, null), '2024-01-10'],
    'e2' => ['Mona', 'MonFri', 'employee', $deptA, $week('1111100', '09:00:00', '18:00:00'), '2023-05-01'],
    'e3' => ['Sana', 'SatHalf', 'employee', $deptA, $week('1111110', '09:00:00', '18:00:00', ['09:00:00', '14:00:00']), '2022-03-15'],
    'e4' => ['Owen', 'OwnHours', 'employee', $deptB, $week('1111100', '10:00:00', '19:00:00'), '2021-09-09'],
    'e5' => ['Newt', 'NewJoin', 'employee', $deptB, $week('0000000', null, null), now()->subDays(40)->toDateString()],
    'e6' => ['Priya', 'Patel', 'employee', $deptB, $week('1111100', '09:00:00', '18:00:00'), '2022-08-01'],
    'e7' => ['Raj', 'Shah', 'employee', $deptA, $week('1111100', '09:00:00', '18:00:00'), '2020-02-02'],
    'e8' => ['Dev', 'Mehta', 'employee', $deptA, $week('1111100', '09:00:00', '18:00:00'), '2019-11-11'],
];

$out = [];
foreach ($cast as $key => [$first, $last, $profileKey, $dept, $roster, $joined]) {
    $id = put('tbluser', array_merge([
        'sub_institute_id' => ORG, 'first_name' => $first, 'last_name' => $last, 'user_name' => 'ss_' . ORG . '_' . $key,
        'email' => 'ss_' . ORG . '_' . $key . '@example.test', 'password' => Hash::make(bin2hex(random_bytes(8))), 'user_profile_id' => $profiles[$profileKey],
        'department_id' => $dept, 'status' => 1, 'joined_date' => $joined, 'employee_no' => 'SS' . ORG . $key, 'created_at' => now(),
    ], $roster));
    if (in_array($key, ['admin', 'hr', 'e1', 'e2'], true)) {
        $user = tbluserModel::find($id);
        $out['b_' . $key] = [
            'org' => ORG, 'person' => $key, 'user_id' => $id, 'user_name' => 'ss_' . ORG . '_' . $key, 'first_name' => $first, 'profile_id' => $profiles[$profileKey],
            'role' => ['admin' => 'administrator', 'hr' => 'hr_manager'][$key] ?? 'employee',
            'token' => $user->createToken('ss_b_' . $key, ['*'], now()->addHours(8))->plainTextToken,
        ];
    }
    $out['_ids'][$key] = $id;
}

// The menu rights a person needs to find the screens in the sidebar (the module roots first: the shell shows no screen of a module whose root the profile may not see).
$all = [
    '/module/hrit-solutions', '/module/hrit-solutions/attendance-management', '/module/hrit-solutions/attendance-management/manage-employee-attendance',
    '/module/hrit-solutions/attendance-management/my-office-hours', '/module/hrit-solutions/attendance-management/attendance-tracking',
    '/module/organizational-management', '/module/organizational-management/user-management', '/module/organizational-management/user-management/employee-directory',
    '/module/organizational-management/organization-setup', '/module/organizational-management/organization-setup/shift-master',
];
$employeeOnly = ['/module/hrit-solutions', '/module/hrit-solutions/attendance-management', '/module/hrit-solutions/attendance-management/my-office-hours', '/module/hrit-solutions/attendance-management/attendance-tracking'];
$granted = 0;
foreach ($profiles as $key => $profileId) {
    $links = $key === 'employee' ? $employeeOnly : $all;
    foreach (DB::table('tblmenumaster_g2g')->whereIn('access_link', $links)->pluck('id') as $menuId) {
        DB::table('tblgroupwise_rights_g2g')->updateOrInsert(
            ['profile_id' => $profileId, 'menu_id' => $menuId],
            ['sub_institute_id' => (string) ORG, 'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1, 'dashboard_right' => 0, 'is_mobile' => 0, 'created_at' => now()],
        );
        $granted++;
    }
}

file_put_contents($session, json_encode($out, JSON_PRETTY_PRINT));
echo 'seeded ' . ORG . '; people ' . json_encode($out['_ids']) . '; departments A=' . $deptA . ' B=' . $deptB . '; profiles ' . json_encode($profiles) . "; rights rows $granted; tokens not printed\n";
