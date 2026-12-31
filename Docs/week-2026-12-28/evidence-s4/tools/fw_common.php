<?php
/*
 * Shared start for the first-workflow run scripts (helper H2, 30 Dec 2026). Boots the application from the main tree and REFUSES to go on unless the default connection is the dev
 * host (202.47.117.220). It never reads the live connection, and it prints no credential.
 */
const FW_DEV_HOST = '202.47.117.220';
const FW_ORG = 99201;
const FW_ORG_OTHER = 99202;

chdir(dirname(__DIR__, 4));
require getcwd() . '/vendor/autoload.php';
$app = require getcwd() . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

function fw_guard(): void
{
    $cfg = config('database.connections.' . config('database.default'));
    echo 'connection ', config('database.default'), ' -> host ', $cfg['host'], ':', $cfg['port'], ', database ', $cfg['database'], "\n";
    if (! str_contains((string) $cfg['host'], FW_DEV_HOST)) {
        fwrite(STDERR, "REFUSED: the default connection is not the dev host\n");
        exit(2);
    }
}

function fw_dir(): string
{
    return dirname(__DIR__) . '/first-workflow';
}

/** The expectation file, written before the run. FW_EXPECTED names another file, only for the negative control that proves the comparison can fail. */
function fw_expected(): array
{
    return json_decode((string) file_get_contents(getenv('FW_EXPECTED') ?: fw_dir() . '/expected-before-run.json'), true, 512, JSON_THROW_ON_ERROR);
}

function fw_utc(): string
{
    return gmdate('Y-m-d H:i:s') . ' UTC';
}
