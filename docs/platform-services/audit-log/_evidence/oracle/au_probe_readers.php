<?php
/**
 * AU-016 PROBE (15 Dec 2026): can an ORDINARY EMPLOYEE read an organisation's event payloads through the two older audit readers? Dev database, throwaway organisation 99301/99302
 * (seed first, clean up after). It only READS. It prints the HTTP status and how many rows and which payload keys came back, never a value.
 *
 *   php au_seed.php <session.json>; php au_probe_readers.php <session.json>; php au_cleanup.php
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();

use App\Services\Events\EventRecorder;
use Illuminate\Http\Request;

$session = json_decode(file_get_contents($argv[1] ?? ''), true);
$manifest = json_decode(file_get_contents(__DIR__ . '/au_manifest.json'), true);

// One real event in the test organisation, so there is something to read. A rights-style payload with a harmless made-up value.
app(EventRecorder::class)->record('probe.reader_check', 99301, 'role', (int) $manifest['profile_ids']['A_viewer'], (int) $manifest['users']['a_admin'], ['note' => 'AU-016 probe payload', 'secret_looking_key' => 'not-a-secret']);

function call(string $uri, string $person): array
{
    global $kernel, $session, $app;
    $request = Request::create($uri, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $session[$person]['token']]);
    $app['auth']->forgetGuards();
    $response = $kernel->handle($request);
    $json = json_decode((string) $response->getContent(), true);
    $kernel->terminate($request, $response);

    return [$response->getStatusCode(), $json];
}

foreach (['a_employee' => 'ordinary employee', 'b_employee' => 'employee of ANOTHER organisation'] as $person => $label) {
    [$status, $json] = call('/api/talent/admin/audit-logs', $person);
    $rows = $json['data'] ?? [];
    $withPayload = array_filter((array) $rows, fn ($r) => is_array($r) && ! empty($r['payload']));
    echo sprintf("%-34s /api/talent/admin/audit-logs  HTTP %d  rows=%d  rows_with_payload=%d  payload keys of first=%s\n", $label, $status, count((array) $rows), count($withPayload), json_encode($withPayload ? array_keys(array_values($withPayload)[0]['payload']) : []));
}

[$status, $json] = call('/api/performance/activity', 'a_employee');
echo sprintf("%-34s /api/performance/activity     HTTP %d  top-level keys=%s\n", 'ordinary employee', $status, json_encode(array_keys((array) $json)));
