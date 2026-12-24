<?php
/**
 * Sets the creation moment of ONE support ticket of a sentinel organisation, so the proof can make a ticket "on Friday at 5:30 PM" without waiting for it. DEV only, one row, a SENTINEL organisation only.
 *
 *   php ms_ticket_set_created.php <ticket id> "<Y-m-d H:i:s in UTC>"
 *
 * Refuses: the deployed database or production; a ticket whose organisation is not one of ms_sentinel_manifest.json and still named "MS TEST ORG ...". Prints the row it changed (id, organisation, the new moment).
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

$id = (int) ($argv[1] ?? 0);
$at = (string) ($argv[2] ?? '');
if ($id <= 0 || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at) !== 1) {
    fwrite(STDERR, "usage: ms_ticket_set_created.php <ticket id> \"Y-m-d H:i:s\"\n");
    exit(2);
}

$known = array_map('intval', (json_decode((string) @file_get_contents(__DIR__ . '/ms_sentinel_manifest.json'), true)['organisations'] ?? []));
$ticket = DB::table('crm_tickets')->where('id', $id)->first(['id', 'sub_institute_id', 'created_at']);
if (! $ticket || ! in_array((int) $ticket->sub_institute_id, $known, true)
    || ! DB::table('school_setup')->where('id', $ticket->sub_institute_id)->where('SchoolName', 'like', 'MS TEST ORG %')->exists()) {
    fwrite(STDERR, "refusing: ticket $id is not a ticket of a sentinel organisation\n");
    exit(2);
}

DB::table('crm_tickets')->where('id', $id)->update(['created_at' => $at]);
echo json_encode(['id' => $id, 'organisation' => (int) $ticket->sub_institute_id, 'created_at' => $at]), PHP_EOL;
