<?php
/**
 * Gives ONE person of a SENTINEL organisation a grade the way the system stores it today: the `level` text of their `org_designation` row (the row Mobility's promotion completion also writes).
 * A proof needs "Priya is on G3" without the Add / Edit Employee grade box, which a later part builds. DEV only, one row, a SENTINEL organisation only.
 *
 *   php ms_designation_row.php <organisation id> <user id> "<level as typed, e.g. G3>"
 *   php ms_designation_row.php clear <organisation id>        removes the rows this helper made in that sentinel organisation (their designation says so), so a proof can start again
 *
 * Refuses: the deployed database or production; an organisation that is not one of ms_sentinel_manifest.json and still named "MS TEST ORG ..."; a person who is not that organisation's.
 * The cleanup sweep (ms_sentinel_cleanup.php) removes the rows with the organisation.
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

const MARK = 'ms proof (delete me)';
$clearing = ($argv[1] ?? '') === 'clear';
$tenant = (int) ($clearing ? ($argv[2] ?? 0) : ($argv[1] ?? 0));
$user = $clearing ? 0 : (int) ($argv[2] ?? 0);
$level = $clearing ? '' : (string) ($argv[3] ?? '');
if ($tenant <= 0 || (! $clearing && ($user <= 0 || $level === ''))) {
    fwrite(STDERR, "usage: ms_designation_row.php <organisation id> <user id> \"<level>\"   |   ms_designation_row.php clear <organisation id>\n");
    exit(2);
}

$known = array_map('intval', (json_decode((string) @file_get_contents(__DIR__ . '/ms_sentinel_manifest.json'), true)['organisations'] ?? []));
if (! in_array($tenant, $known, true) || ! DB::table('school_setup')->where('id', $tenant)->where('SchoolName', 'like', 'MS TEST ORG %')->exists()) {
    fwrite(STDERR, "refusing: organisation $tenant is not a sentinel organisation\n");
    exit(2);
}

if ($clearing) {
    echo json_encode(['cleared' => DB::table('org_designation')->where('sub_institute_id', $tenant)->where('designation', MARK)->delete(), 'organisation' => $tenant]), PHP_EOL;
    exit(0);
}
if (! DB::table('tbluser')->where('id', $user)->where('sub_institute_id', $tenant)->exists()) {
    fwrite(STDERR, "refusing: person $user is not in organisation $tenant\n");
    exit(2);
}

$id = DB::table('org_designation')->insertGetId([
    'sub_institute_id' => $tenant, 'user_id' => $user, 'branch' => '', 'level' => $level, 'designation' => MARK,
    'created_by' => $user, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
]);
echo json_encode(['id' => $id, 'organisation' => $tenant, 'user' => $user, 'level' => $level]), PHP_EOL;
