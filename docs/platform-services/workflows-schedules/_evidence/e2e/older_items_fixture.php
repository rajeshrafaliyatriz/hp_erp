<?php
/**
 * CONTROLLED TEST RECORDS for the real-browser pass of "My approvals" with the OLDER engines' items (Stage B, S6). DEV database only; sentinel organisations only.
 *
 *   php older_items_fixture.php seed     (after sentinel_seed.php has made the people)
 *   php older_items_fixture.php clean    (removes EXACTLY the ids it wrote, and only where the organisation is a sentinel one)
 *
 * What `seed` writes, all in organisation 99201 ("A") unless said otherwise:
 *   - one leave request of a_emp1 (22 to 24 Dec 2026, pending) with its HR step waiting since two days ago;
 *   - one offer step of the old platform engine, put to the HR manager role, waiting since one day ago (the offer record itself does not exist: the list must then say
 *     "Offer approval #<id>" and still offer the link);
 *   - the leave module's role matrix for A (HR Manager and Administrator: approve_leave at Organization scope; Department Head: Department scope; Employee: no right);
 *   - a leave request and an HR step in organisation B, which nobody of A may ever see.
 * The ids it writes go to older_items_fixture_manifest.json beside this script (no secrets) and `clean` reads them back.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

const SENT = [99201, 99202];
$cmd = $argv[1] ?? '';
$here = __DIR__;
$manifestFile = $here . '/older_items_fixture_manifest.json';
$people = json_decode((string) file_get_contents($here . '/sentinel_manifest.json'), true)['users'] ?? [];

if (! in_array($cmd, ['seed', 'clean'], true)) {
    fwrite(STDERR, "usage: older_items_fixture.php seed|clean\n");
    exit(2);
}

if ($cmd === 'seed') {
    if (is_file($manifestFile)) {
        fwrite(STDERR, "a fixture manifest already exists: run `clean` first\n");
        exit(3);
    }
    foreach (['a_emp1', 'a_hr', 'b_emp'] as $key) {
        $owner = DB::table('tbluser')->where('id', (int) ($people[$key] ?? 0))->value('sub_institute_id');
        if (! in_array((int) $owner, SENT, true)) {
            fwrite(STDERR, "REFUSED: $key is not a sentinel person (run sentinel_seed.php first)\n");
            exit(3);
        }
    }
    $now = gmdate('Y-m-d H:i:s');
    $ago = fn (int $hours) => gmdate('Y-m-d H:i:s', time() - $hours * 3600);
    $ids = ['hrms_leave_types' => [], 'hrms_emp_leaves' => [], 'hrms_leave_approval_steps' => [], 'g2g_platform_approval_steps' => [], 'hrms_leave_role_permissions' => []];

    foreach ([99201 => 'a_emp1', 99202 => 'b_emp'] as $tenant => $who) {
        $type = DB::table('hrms_leave_types')->insertGetId(['leave_type' => 'Casual Leave', 'sub_institute_id' => $tenant]);
        $leave = DB::table('hrms_emp_leaves')->insertGetId(['sub_institute_id' => $tenant, 'user_id' => (int) $people[$who], 'leave_type_id' => $type, 'from_date' => '2026-12-22', 'to_date' => '2026-12-24', 'status' => 'pending']);
        $step = DB::table('hrms_leave_approval_steps')->insertGetId(['leave_id' => $leave, 'sub_institute_id' => $tenant, 'step_order' => 1, 'approver_role' => 'hr', 'status' => 'pending', 'pending_since' => $ago(48),
            'source' => 'settings', 'created_at' => $ago(48), 'updated_at' => $ago(48)]);
        $ids['hrms_leave_types'][] = $type;
        $ids['hrms_emp_leaves'][] = $leave;
        $ids['hrms_leave_approval_steps'][] = $step;
    }
    $ids['g2g_platform_approval_steps'][] = DB::table('g2g_platform_approval_steps')->insertGetId(['sub_institute_id' => 99201, 'flow_key' => 'talent.recruitment.offer', 'subject_type' => 'talent_offer',
        'subject_id' => 990001, 'step_order' => 1, 'approver_role' => 'hr_manager', 'status' => 'pending', 'pending_since' => $ago(24), 'source' => 'platform', 'created_at' => $ago(24), 'updated_at' => $ago(24)]);
    foreach ([['HR Manager', 'Organization', 1], ['Administrator', 'Organization', 1], ['Department Head', 'Department', 1], ['Employee', 'Self', 0]] as [$role, $scope, $right]) {
        $ids['hrms_leave_role_permissions'][] = DB::table('hrms_leave_role_permissions')->insertGetId(['sub_institute_id' => 99201, 'role_name' => $role, 'scope' => $scope, 'approve_leave' => $right,
            'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
    }
    file_put_contents($manifestFile, json_encode(['written_at' => $now . ' UTC', 'ids' => $ids], JSON_PRETTY_PRINT));
    echo 'seeded: ' . json_encode(array_map('count', $ids)) . "\n";
    exit(0);
}

// clean
if (! is_file($manifestFile)) {
    echo "no manifest: nothing to clean\n";
    exit(0);
}
$ids = json_decode((string) file_get_contents($manifestFile), true)['ids'];
$out = [];
// children before parents: a leave points at its type (and at its person), a step at its leave; the database refuses the other order (found on the first run, 15 Dec 2026)
$order = ['hrms_leave_approval_steps', 'g2g_platform_approval_steps', 'hrms_emp_leaves', 'hrms_leave_types', 'hrms_leave_role_permissions'];
$ids = array_replace(array_flip($order), $ids);
foreach ($ids as $table => $list) {
    // every table here has sub_institute_id: the delete is refused for any row that is not a sentinel organisation's
    $out[$table] = $list === [] ? 0 : DB::table($table)->whereIn('id', $list)->whereIn('sub_institute_id', SENT)->delete();
}
unlink($manifestFile);
echo 'cleaned: ' . json_encode($out) . "\n";
foreach ($ids as $table => $list) {
    $left = $list === [] ? 0 : DB::table($table)->whereIn('id', $list)->count();
    echo "  $table: $left of " . count($list) . " ids left\n";
}
