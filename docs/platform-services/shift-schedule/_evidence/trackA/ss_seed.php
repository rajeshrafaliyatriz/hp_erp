<?php
/**
 * Track A sentinel data for the Shift / Attendance / Schedule merge (22 Dec 2026). DEV database only: it refuses to run on the deployed host
 * (128.199.17.97), on APP_ENV=production, or while any of the sentinel ids is in use. Scratch prefix `ss_`.
 *
 *   php Docs/platform-services/shift-schedule/_evidence/trackA/ss_seed.php <session-file.json OUTSIDE the repository>
 *
 * Organisation 99901 (main) and 99902 (the isolation check). Tokens go ONLY to the session file and are never printed. ss_cleanup.php removes exactly these rows.
 * Nothing here sends a message of any kind.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

const ORGS = [99901, 99902];

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97') || config('app.env') === 'production') { fwrite(STDERR, "REFUSED: not the dev database\n"); exit(2); }
$session = $argv[1] ?? null;
if (!$session || str_contains(realpath(dirname($session)) ?: '', 'hp_erp' . DIRECTORY_SEPARATOR . 'Docs')) { fwrite(STDERR, "give a session file path OUTSIDE the repository\n"); exit(2); }
foreach (ORGS as $t) {
    foreach (['tbluser', 'hrms_shifts', 'tbluserprofilemaster', 'hrms_departments'] as $table) {
        if (DB::table('school_setup')->where('id', $t)->exists()) { fwrite(STDERR, "REFUSED: school_setup $t exists
"); exit(3); }
        if (DB::table($table)->where('sub_institute_id', $t)->exists()) { fwrite(STDERR, "REFUSED: $t already has rows in $table\n"); exit(3); }
    }
}

function cols(string $t): array { static $c = []; return $c[$t] ??= array_flip(Schema::getColumnListing($t)); }
function put(string $t, array $row): int { return (int) DB::table($t)->insertGetId(array_intersect_key($row, cols($t))); }

$flags = fn (array $days, ?string $in, ?string $out, array $sat = []) => [];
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

$manifest = ['orgs' => [], 'created_at' => now()->toDateTimeString()];
$sessionOut = [];

foreach (ORGS as $t) {
    // The organisation row (profiles carry a foreign key to it on dev).
    DB::table('school_setup')->insert(array_intersect_key([
        'id' => $t, 'SchoolName' => "SS TEST ORG $t (delete me)", 'ShortCode' => "SS$t", 'Email' => "ss_$t@ss-test.invalid", 'syear' => '2026', 'institute_type' => 'Services',
        'is_lms' => 'N', 'SortOrder' => 0, 'expire_date' => now()->addYear()->toDateString(), 'created_at' => now(), 'updated_at' => now(),
    ], cols('school_setup')));
    $adminProfile = put('tbluserprofilemaster', ['sub_institute_id' => $t, 'name' => 'Administrator', 'role_key' => 'administrator', 'status' => 1, 'sort_order' => 1, 'created_at' => now()]);
    $hrProfile = put('tbluserprofilemaster', ['sub_institute_id' => $t, 'name' => 'HR Manager', 'role_key' => 'hr_manager', 'status' => 1, 'sort_order' => 2, 'created_at' => now()]);
    $empProfile = put('tbluserprofilemaster', ['sub_institute_id' => $t, 'name' => 'Employee', 'role_key' => 'employee', 'status' => 1, 'sort_order' => 3, 'created_at' => now()]);
    $deptA = put('hrms_departments', ['sub_institute_id' => $t, 'department' => 'ss_Operations', 'status' => 1, 'is_calculated' => 0, 'created_at' => now()]);
    $deptB = put('hrms_departments', ['sub_institute_id' => $t, 'department' => 'ss_Sales', 'status' => 1, 'is_calculated' => 0, 'created_at' => now()]);

    $people = [];
    $cast = $t === 99901
        ? [
            'admin' => ['Asha', 'Admin', $adminProfile, null, $week('0000000', null, null), null],
            'hr' => ['Hari', 'HR', $hrProfile, null, $week('0000000', null, null), null],
            'e1' => ['Una', 'Unset', $empProfile, $deptA, $week('0000000', null, null), '2024-01-10'],
            'e2' => ['Mona', 'MonFri', $empProfile, $deptA, $week('1111100', '09:00:00', '18:00:00'), '2023-05-01'],
            'e3' => ['Sana', 'SatHalf', $empProfile, $deptA, $week('1111110', '09:00:00', '18:00:00', ['09:00:00', '14:00:00']), '2022-03-15'],
            'e4' => ['Fala', 'FlagsOnly', $empProfile, $deptA, $week('1111110', null, null), '2024-07-01'],
            'e5' => ['Owen', 'OwnHours', $empProfile, $deptB, $week('1111100', '10:00:00', '19:00:00'), '2021-09-09'],
            'e6' => ['Newt', 'NewJoin', $empProfile, $deptB, $week('0000000', null, null), now()->subDays(40)->toDateString()],
            'e7' => ['Dell', 'Deleted', $empProfile, $deptA, $week('1111100', '09:00:00', '18:00:00'), '2022-01-01'],
        ]
        : [
            'admin' => ['Bina', 'Other', $adminProfile, null, $week('0000000', null, null), null],
            'e1' => ['Kai', 'Foreign', $empProfile, $deptA, $week('1111100', '09:00:00', '18:00:00'), '2023-01-01'],
        ];

    foreach ($cast as $key => [$first, $last, $profile, $dept, $roster, $joined]) {
        $id = put('tbluser', array_merge([
            'sub_institute_id' => $t, 'first_name' => $first, 'last_name' => $last, 'user_name' => "ss_{$t}_{$key}",
            'email' => "ss_{$t}_{$key}@example.test", 'password' => Hash::make(bin2hex(random_bytes(8))), 'user_profile_id' => $profile,
            'department_id' => $dept, 'status' => 1, 'joined_date' => $joined, 'employee_no' => "SS{$t}{$key}", 'created_at' => now(),
            'deleted_at' => $key === 'e7' ? now() : null,
        ], $roster));
        $people[$key] = $id;
        if (in_array($key, ['admin', 'hr', 'e1'], true) && ($t === 99901 || $key === 'admin')) {
            $user = tbluserModel::find($id);
            $sessionOut["{$t}_{$key}"] = ['org' => $t, 'person' => $key, 'user_id' => $id, 'token' => $user->createToken('ss_' . $t . '_' . $key, ['*'], now()->addHours(6))->plainTextToken];
        }
    }

    $manifest['orgs'][$t] = ['profiles' => ['admin' => $adminProfile, 'hr' => $hrProfile, 'employee' => $empProfile], 'departments' => ['A' => $deptA, 'B' => $deptB], 'people' => $people];
}

file_put_contents($session, json_encode($sessionOut, JSON_PRETTY_PRINT));
file_put_contents(__DIR__ . '/ss_manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));
echo "seeded orgs " . implode(',', ORGS) . "; manifest written; session tokens: " . count($sessionOut) . " (not printed)\n";
foreach ($manifest['orgs'] as $t => $o) { echo "$t people: " . json_encode($o['people']) . " departments: " . json_encode($o['departments']) . "\n"; }
