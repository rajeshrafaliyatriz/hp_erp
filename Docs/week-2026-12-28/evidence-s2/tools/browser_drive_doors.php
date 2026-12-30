<?php
/**
 * S2 / E: presses the two doors of the browser-pass case through the SERVICE (the same call the buttons make), so a browser run can start from "Door 1 closed" or "Door 2 closed"
 * without clicking through the screens again. Development database only; the live host is refused.
 *
 *   php Docs/week-2026-12-28/evidence-s2/tools/browser_drive_doors.php <seed.json> close1     closes work access (Door 1)
 *   php Docs/week-2026-12-28/evidence-s2/tools/browser_drive_doors.php <seed.json> close2     switches the login off (Door 2)
 *
 * The seed file is the one `browser_seed.php seed` wrote; `browser_seed.php clean` puts everything back.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: never the live host.\n");
    exit(2);
}

[$script, $file, $mode] = array_pad($argv, 3, null);
if (! $file || ! in_array($mode, ['close1', 'close2'], true)) {
    fwrite(STDERR, "usage: browser_drive_doors.php <seed.json> close1|close2\n");
    exit(2);
}

$d = json_decode((string) file_get_contents($file), true);
$service = app(App\Services\Talent\ExitAccessService::class);
$org = (int) $d['org'];
$case = (int) $d['case_id'];
$actor = (int) $d['hr']['user_id'];

$result = $mode === 'close1' ? $service->closeWork($org, $case, $actor) : $service->switchOffLogin($org, $case, $actor);
echo $mode . ': ' . ($result['message'] ?? json_encode($result)) . "\n";
