<?php
/**
 * Seeds sentinel organisations 99904 (target) and 99905 (foreign admin) on the DEV database for the T2/T3 probe. Refuses if either id has any row anywhere.
 * People carry the marker `ss4` / `SS99904` in their names and codes, test e-mail addresses are @example.test, nobody is a real person.
 * Tokens go ONLY to ss_t23_state.json in the scratchpad. Nothing here sends a message.
 *
 *   php ss_t23_seed.php
 */
require __DIR__ . '/ss_t23_lib.php';

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\Hash;

ss_open_log('ss_t23_seed_output.txt');

foreach ([SS_ORG, SS_FOREIGN] as $org) {
    foreach (['school_setup' => 'id', 'tbluser' => 'sub_institute_id', 'hrms_shifts' => 'sub_institute_id', 'hrms_departments' => 'sub_institute_id', 'tbluserprofilemaster' => 'sub_institute_id', 'talent_job_postings' => 'sub_institute_id'] as $t => $c) {
        if (DB::table($t)->where($c, $org)->exists()) { fwrite(STDERR, "REFUSED: $org already has rows in $t\n"); exit(3); }
    }
}
if (ss_state() !== []) { fwrite(STDERR, "REFUSED: state file exists\n"); exit(3); }

$week = function (string $mask, ?string $in, ?string $out, ?array $sat = null): array {
    $row = [];
    foreach (SS_DAYS as $i => $n) {
        $on = ($mask[$i] ?? '0') === '1';
        $row[$n] = $on ? 1 : 0;
        $row[$n . '_in_date'] = $on ? $in : null;
        $row[$n . '_out_date'] = $on ? $out : null;
    }
    if ($sat && $row['saturday'] === 1) { $row['saturday_in_date'] = $sat[0]; $row['saturday_out_date'] = $sat[1]; }

    return $row;
};

$state = ['created_at' => now()->toDateTimeString(), 'org' => [], 'foreign' => [], 'talent' => []];

foreach ([SS_ORG, SS_FOREIGN] as $org) {
    DB::table('school_setup')->insert(array_intersect_key([
        'id' => $org, 'SchoolName' => "SS TEST ORG $org (delete me)", 'ShortCode' => "SS$org", 'Email' => "ss_$org@ss-test.invalid", 'syear' => '2026', 'institute_type' => 'Services',
        'is_lms' => 'N', 'SortOrder' => 0, 'expire_date' => now()->addYear()->toDateString(), 'created_at' => now(), 'updated_at' => now(),
    ], ss_cols('school_setup')));
}

$mk = function (int $org) {
    $p = [];
    foreach ([['admin', 'Administrator', 'administrator', 1], ['hr', 'HR Manager', 'hr_manager', 2], ['employee', 'Employee', 'employee', 3]] as [$key, $name, $role, $sort]) {
        $p[$key] = ss_put('tbluserprofilemaster', ['sub_institute_id' => $org, 'name' => $name, 'role_key' => $role, 'status' => 1, 'sort_order' => $sort, 'created_at' => now()]);
    }

    return $p;
};
$profiles = $mk(SS_ORG);
$fprofiles = $mk(SS_FOREIGN);

$d1 = ss_put('hrms_departments', ['sub_institute_id' => SS_ORG, 'department' => 'ss4_D1_Operations', 'status' => 1, 'is_calculated' => 0, 'created_at' => now()]);
$d2 = ss_put('hrms_departments', ['sub_institute_id' => SS_ORG, 'department' => 'ss4_D2_Sales', 'status' => 1, 'is_calculated' => 0, 'created_at' => now()]);
$f1 = ss_put('hrms_departments', ['sub_institute_id' => SS_FOREIGN, 'department' => 'ss5_F1_Foreign', 'status' => 1, 'is_calculated' => 0, 'created_at' => now()]);

$person = function (int $org, string $key, string $first, string $last, int $profile, ?int $dept, array $roster, ?string $joined) {
    return ss_put('tbluser', array_merge([
        'sub_institute_id' => $org, 'first_name' => $first, 'last_name' => $last, 'user_name' => "ss_{$org}_{$key}",
        'email' => "ss_{$org}_{$key}@example.test", 'password' => Hash::make(bin2hex(random_bytes(8))), 'user_profile_id' => $profile,
        'department_id' => $dept, 'status' => 1, 'joined_date' => $joined, 'employee_no' => "SS{$org}{$key}", 'created_at' => now(),
    ], $roster));
};
$none = $week('0000000', null, null);
$monFri = $week('1111100', '09:00:00', '18:00:00');

$people = [
    'admin'  => $person(SS_ORG, 'admin', 'ss4admin', 'Sample', $profiles['admin'], null, $none, null),
    'hr'     => $person(SS_ORG, 'hr', 'ss4hr', 'Sample', $profiles['hr'], null, $none, null),
    'viewer' => $person(SS_ORG, 'viewer', 'ss4viewer', 'Sample', $profiles['employee'], $d2, $monFri, '2024-02-01'),
    'est1'   => $person(SS_ORG, 'est1', 'ss4est1', 'Sample', $profiles['employee'], $d1, $monFri, '2023-05-01'),
    'est2'   => $person(SS_ORG, 'est2', 'ss4est2', 'Sample', $profiles['employee'], $d1, $monFri, '2023-06-01'),
    'est3'   => $person(SS_ORG, 'est3', 'ss4est3', 'Sample', $profiles['employee'], $d1, $monFri, '2023-07-01'),
    'adopt'  => $person(SS_ORG, 'adopt', 'ss4adopt', 'Sample', $profiles['employee'], $d1, $week('1111100', '10:00:00', '19:00:00'), '2022-01-10'),
];
$fpeople = [
    'admin' => $person(SS_FOREIGN, 'admin', 'ss5admin', 'Sample', $fprofiles['admin'], null, $none, null),
    'e1'    => $person(SS_FOREIGN, 'e1', 'ss5e1', 'Sample', $fprofiles['employee'], $f1, $monFri, '2023-01-01'),
];

$tok = fn (int $id, string $name) => tbluserModel::find($id)->createToken($name, ['*'], now()->addHours(6))->plainTextToken;
$state['org'] = ['profiles' => $profiles, 'depts' => ['D1' => $d1, 'D2' => $d2], 'people' => $people, 'tokens' => ['admin' => $tok($people['admin'], 'ss_t23_admin'), 'hr' => $tok($people['hr'], 'ss_t23_hr'), 'viewer' => $tok($people['viewer'], 'ss_t23_viewer')]];
$state['foreign'] = ['profiles' => $fprofiles, 'depts' => ['F1' => $f1], 'people' => $fpeople, 'tokens' => ['admin' => $tok($fpeople['admin'], 'ss_t23_fadmin'), 'e1' => $tok($fpeople['e1'], 'ss_t23_fe1')]];

// Talent: one posting per department, one application + one offer per case (a..e). Offer hours as in the brief.
$p1 = ss_put('talent_job_postings', ['title' => 'ss4 posting for D1', 'department_id' => $d1, 'status' => 'Active', 'sub_institute_id' => SS_ORG, 'created_by' => $people['admin'], 'employment_type' => 'Full-Time']);
$p2 = ss_put('talent_job_postings', ['title' => 'ss4 posting for D2', 'department_id' => $d2, 'status' => 'Active', 'sub_institute_id' => SS_ORG, 'created_by' => $people['admin'], 'employment_type' => 'Full-Time']);
$future = now()->addDays(14)->toDateString();
$cases = [
    // key => [posting, first, last, email, start_date, in, out]
    'a' => [$p1, 'Hire', 'AlphaMorning', 'ss_99904_hire_a@example.test', $future, '06:00:00', '14:00:00'],
    'b' => [$p1, 'Hire', 'BravoCustom', 'ss_99904_hire_b@example.test', '2026-12-01', '10:00:00', '19:00:00'],
    'c' => [$p1, 'Hire', 'CharlieDefault', 'ss_99904_hire_c@example.test', $future, null, null],
    'd' => [$p2, 'Hire', 'DeltaUnset', 'ss_99904_hire_d@example.test', $future, null, null],
    'e' => [$p1, 'Adopt', 'EchoExisting', 'ss_99904_adopt@example.test', $future, '06:00:00', '14:00:00'],
];
foreach ($cases as $k => [$post, $first, $last, $email, $start, $in, $out]) {
    $app = ss_put('talent_job_applications', ['job_id' => $post, 'first_name' => $first, 'last_name' => $last, 'email' => $email, 'mobile' => '0000000000', 'status' => 'Offer', 'sub_institute_id' => SS_ORG, 'created_by' => $people['admin']]);
    $offer = ss_put('talent_offers', ['application_id' => $app, 'job_id' => $post, 'position' => 'ss4 position ' . $k, 'status' => 'sent', 'start_date' => $start, 'sub_institute_id' => SS_ORG, 'created_by' => $people['admin'], 'punchintime' => $in, 'punchouttime' => $out, 'sent_at' => now()]);
    $state['talent'][$k] = ['posting' => $post, 'application' => $app, 'offer' => $offer, 'email' => $email, 'start_date' => $start, 'in' => $in, 'out' => $out];
}
ss_state_save($state);

ss_say('seeded 99904 and 99905 (tokens in the scratchpad state file, not printed)');
ss_say('99904 profiles ' . json_encode($profiles) . ' depts D1=' . $d1 . ' D2=' . $d2 . ' people ' . json_encode($people));
ss_say('99905 profiles ' . json_encode($fprofiles) . ' dept F1=' . $f1 . ' people ' . json_encode($fpeople));
ss_say('talent ' . json_encode($state['talent']));
