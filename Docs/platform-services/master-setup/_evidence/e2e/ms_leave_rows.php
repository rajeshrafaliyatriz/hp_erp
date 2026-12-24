<?php
/**
 * Puts ONE approved leave request into a SENTINEL organisation so a proof can have "leave taken in February" without waiting for it. DEV only, one row, a SENTINEL organisation only.
 *
 *   php ms_leave_rows.php <organisation id> <user id> <leave type id> <from Y-m-d> <to Y-m-d>
 *   php ms_leave_rows.php clear <organisation id>        removes the rows this helper made in that sentinel organisation (their comment says so), so a proof can start again
 *
 * Refuses: the deployed database or production; an organisation that is not one of ms_sentinel_manifest.json and still named "MS TEST ORG ..."; a person or a leave type that is not that
 * organisation's. Prints the row it made (id, organisation, person, days). The cleanup sweep (ms_sentinel_cleanup.php) removes it with the organisation.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$host = (string) config('database.connections.' . config('database.default') . '.host', '');
if ($host === '128.199.17.97' || app()->environment('production')) {
    fwrite(STDERR, "refusing: the deployed database or production\n");
    exit(2);
}

$clearing = ($argv[1] ?? '') === 'clear';
if ($clearing) {
    $argv = [$argv[0], $argv[2] ?? 0, 1, 1, '2000-01-01', '2000-01-01'];   // only the organisation matters: the checks below still run for it
}
[$tenant, $user, $type] = [(int) ($argv[1] ?? 0), (int) ($argv[2] ?? 0), (int) ($argv[3] ?? 0)];
[$from, $to] = [(string) ($argv[4] ?? ''), (string) ($argv[5] ?? '')];
$day = '/^\d{4}-\d{2}-\d{2}$/';
if ($tenant <= 0 || $user <= 0 || $type <= 0 || preg_match($day, $from) !== 1 || preg_match($day, $to) !== 1 || $to < $from) {
    fwrite(STDERR, "usage: ms_leave_rows.php <organisation id> <user id> <leave type id> <from Y-m-d> <to Y-m-d>\n");
    exit(2);
}

$known = array_map('intval', (json_decode((string) @file_get_contents(__DIR__ . '/ms_sentinel_manifest.json'), true)['organisations'] ?? []));
if (! in_array($tenant, $known, true) || ! DB::table('school_setup')->where('id', $tenant)->where('SchoolName', 'like', 'MS TEST ORG %')->exists()) {
    fwrite(STDERR, "refusing: organisation $tenant is not a sentinel organisation\n");
    exit(2);
}
if ($clearing) {
    $gone = DB::table('hrms_emp_leaves')->where('sub_institute_id', $tenant)->where('comment', 'ms proof (delete me)')->delete();
    echo json_encode(['cleared' => $gone, 'organisation' => $tenant]), PHP_EOL;
    exit(0);
}
if (! DB::table('tbluser')->where('id', $user)->where('sub_institute_id', $tenant)->exists()) {
    fwrite(STDERR, "refusing: person $user is not in organisation $tenant\n");
    exit(2);
}
if (! DB::table('hrms_leave_types')->where('id', $type)->where('sub_institute_id', $tenant)->exists()) {
    fwrite(STDERR, "refusing: leave type $type is not organisation $tenant's\n");
    exit(2);
}

$days = (int) ((strtotime($to) - strtotime($from)) / 86400) + 1;
$id = DB::table('hrms_emp_leaves')->insertGetId([
    'sub_institute_id' => $tenant, 'user_id' => $user, 'leave_type_id' => $type, 'day_type' => '1', 'from_date' => $from, 'to_date' => $to,
    'chargeable_days' => $days, 'comment' => 'ms proof (delete me)', 'status' => 'approved', 'created_by' => $user, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
]);
echo json_encode(['id' => $id, 'organisation' => $tenant, 'user' => $user, 'from' => $from, 'to' => $to, 'days' => $days]), PHP_EOL;
