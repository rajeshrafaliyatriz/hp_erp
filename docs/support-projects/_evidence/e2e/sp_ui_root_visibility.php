<?php
/**
 * Temporary DEV-only fixture switch for S9. The production Support root is
 * tenant 6-only; the shape-D browser tenant is 99605, so its sidebar cannot
 * expose the child right even though the child row is granted. Open the root
 * to all tenants for the browser proof, then restore the exact original value.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (config('database.default') === 'live') {
    fwrite(STDERR, "refusing the live database\n");
    exit(2);
}
$mode = $argv[1] ?? '';
$root = DB::table('tblmenumaster_g2g')->where('access_link', '/module/crm/support')->whereNull('deleted_at')->first(['id', 'sub_institute_id']);
if (! $root) {
    fwrite(STDERR, "Support root not found\n");
    exit(3);
}
if ($mode === 'open' && (string) $root->sub_institute_id === '6') {
    DB::table('tblmenumaster_g2g')->where('id', $root->id)->update(['sub_institute_id' => '']);
} elseif ($mode === 'restore' && (string) $root->sub_institute_id === '') {
    DB::table('tblmenumaster_g2g')->where('id', $root->id)->update(['sub_institute_id' => '6']);
} elseif (! in_array($mode, ['open', 'restore'], true)) {
    fwrite(STDERR, "usage: php sp_ui_root_visibility.php open|restore\n");
    exit(4);
}
echo json_encode(['mode' => $mode, 'root_id' => (int) $root->id, 'before' => (string) $root->sub_institute_id, 'after' => (string) DB::table('tblmenumaster_g2g')->where('id', $root->id)->value('sub_institute_id')]) . "\n";
