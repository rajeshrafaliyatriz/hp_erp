<?php
/**
 * Puts ONE document row into the library of a SENTINEL organisation, with the moment it was "added" chosen by the proof (the keeping time counts from it), so a proof can have "a document added a
 * year ago" without waiting a year. No file is stored: the lists read the row only. DEV only, one row, a SENTINEL organisation only.
 *
 *   php ms_document_rows.php <organisation id> <owner user id> "<title>" "<added at, Y-m-d H:i:s in UTC>" [source_system]
 *   php ms_document_rows.php clear <organisation id>        removes the rows this helper made in that sentinel organisation (their subject says so), so a proof can start again
 *
 * Refuses: the deployed database or production; an organisation that is not one of ms_sentinel_manifest.json and still named "MS TEST ORG ..."; an owner who is not that organisation's.
 * The cleanup sweep (ms_sentinel_cleanup.php) removes the rows with the organisation. Prints the row it made (id, organisation, owner, title, added at, source).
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
$owner = $clearing ? 0 : (int) ($argv[2] ?? 0);
$title = $clearing ? '' : (string) ($argv[3] ?? '');
$at = $clearing ? '' : (string) ($argv[4] ?? '');
$source = $clearing ? '' : (string) ($argv[5] ?? '');
if ($tenant <= 0 || (! $clearing && ($owner <= 0 || $title === '' || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at) !== 1))) {
    fwrite(STDERR, "usage: ms_document_rows.php <organisation id> <owner user id> \"<title>\" \"<Y-m-d H:i:s UTC>\" [source_system]   |   ms_document_rows.php clear <organisation id>\n");
    exit(2);
}

$known = array_map('intval', (json_decode((string) @file_get_contents(__DIR__ . '/ms_sentinel_manifest.json'), true)['organisations'] ?? []));
if (! in_array($tenant, $known, true) || ! DB::table('school_setup')->where('id', $tenant)->where('SchoolName', 'like', 'MS TEST ORG %')->exists()) {
    fwrite(STDERR, "refusing: organisation $tenant is not a sentinel organisation\n");
    exit(2);
}

if ($clearing) {
    $ids = DB::table('document_library')->where('sub_institute_id', $tenant)->where('subject', MARK)->pluck('id')->all();
    if ($ids !== []) {
        DB::table('document_library_stars')->whereIn('document_id', $ids)->delete();
    }
    echo json_encode(['cleared' => DB::table('document_library')->where('sub_institute_id', $tenant)->where('subject', MARK)->delete(), 'organisation' => $tenant]), PHP_EOL;
    exit(0);
}
if (! DB::table('tbluser')->where('id', $owner)->where('sub_institute_id', $tenant)->exists()) {
    fwrite(STDERR, "refusing: person $owner is not in organisation $tenant\n");
    exit(2);
}

$id = DB::table('document_library')->insertGetId([
    'sub_institute_id' => $tenant, 'owner_id' => $owner, 'title' => $title, 'original_file_name' => 'ms-proof.pdf', 'mime_type' => 'application/pdf', 'size' => 1000,
    'category' => 'personnel', 'document_type' => 'other', 'visibility' => 'private', 'processing_status' => 'done', 'subject' => MARK,
    'source_system' => $source === '' ? null : $source, 'created_by' => $owner, 'created_at' => $at, 'updated_at' => $at,
]);
echo json_encode(['id' => $id, 'organisation' => $tenant, 'owner' => $owner, 'title' => $title, 'added_at' => $at, 'source_system' => $source === '' ? null : $source]), PHP_EOL;
