<?php
/**
 * Runs the REAL quote expiry pass (`QuoteSweep::run`) for ONE sentinel organisation and prints what it did. DEV only. It moves only that organisation's open quotes past their valid-till
 * date, and only when the organisation has saved a number of days for its quotes in Master Setup; it sends nothing and touches no invoice.
 *
 *   php ms_quote_sweep_run.php <organisation id>
 *
 * Refuses: the deployed database or production; an organisation that is not one of ms_sentinel_manifest.json and still named "MS TEST ORG ...". Prints {"checked": n, "expired": n}.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Crm\Sales\QuoteSweep;
use Illuminate\Support\Facades\DB;

$host = (string) config('database.connections.' . config('database.default') . '.host', '');
if ($host === '128.199.17.97' || app()->environment('production')) {
    fwrite(STDERR, "refusing: the deployed database or production\n");
    exit(2);
}

$tenant = (int) ($argv[1] ?? 0);
$known = array_map('intval', (json_decode((string) @file_get_contents(__DIR__ . '/ms_sentinel_manifest.json'), true)['organisations'] ?? []));
if ($tenant <= 0 || ! in_array($tenant, $known, true) || ! DB::table('school_setup')->where('id', $tenant)->where('SchoolName', 'like', 'MS TEST ORG %')->exists()) {
    fwrite(STDERR, "refusing: give the id of an organisation of ms_sentinel_seed.php\n");
    exit(2);
}

echo json_encode(QuoteSweep::run(500, null, $tenant)), PHP_EOL;
