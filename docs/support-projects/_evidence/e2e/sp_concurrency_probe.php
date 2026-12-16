<?php
/**
 * ONE side of the two-writers test (CONTRACT D5, Track A question Q4): the schedule route's compare-and-set takes a locked read and compares inside one transaction (`SELECT ... FOR UPDATE`).
 * SQLite cannot show that the lock works; MariaDB can. Two copies of this script, started at the same moment, send the SAME `expected` for ONE task with two DIFFERENT new due dates; exactly
 * one may win (200) and the other must lose (409 `schedule_changed`), and the stored date must be the winner's. Use sp_concurrency_run.sh, which starts both and judges the result.
 *
 *   php sp_concurrency_probe.php <session.json> <persona> <task_id> <new_due_date> <expected_planned_start|null> <expected_due_date> <start_at_epoch_ms> <label>
 *
 * It does not use a web server: it boots the application, builds the REAL request (PUT /api/task-management/workspace/{id}/schedule, JSON body with token, sub_institute_id, syear,
 * the new due_date, `expected`, `via`), waits for the shared start time and sends it through the HTTP kernel, so the two copies are two real database connections racing for the same row.
 * DEV only: a sentinel person and a sentinel task; refuses to run against live. Nothing is sent anywhere (run it with MAIL_MAILER=array QUEUE_CONNECTION=null).
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';

[$self, $sessionFile, $persona, $taskId, $newDue, $expStart, $expDue, $startAtMs, $label] = array_pad($argv, 9, null);
if ($label === null) {
    fwrite(STDERR, "usage: see the header of this file\n");
    exit(2);
}
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();   // the configuration must be loaded before config() is read (the first version failed with: Class "config" does not exist)
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
if (config('database.default') === 'live' || str_contains((string) config('database.connections.' . config('database.default') . '.host'), '128.199.17.97')) {
    fwrite(STDERR, "refusing to run on live.\n");
    exit(2);
}

$session = json_decode((string) file_get_contents($sessionFile), true);
$who = $session[$persona] ?? null;
if (! is_array($who) || empty($who['token'])) {
    fwrite(STDERR, "no token for persona $persona\n");
    exit(2);
}
if ((int) $who['tenant'] < 99000) {
    fwrite(STDERR, "refusing: this persona is not a sentinel tenant\n");
    exit(2);
}

$body = [
    'token' => $who['token'],
    'sub_institute_id' => (string) $who['tenant'],
    'syear' => (string) $who['syear'],
    'due_date' => $newDue,
    'via' => 'gantt',
    'expected' => ['planned_start_date' => $expStart === 'null' ? null : $expStart, 'due_date' => $expDue],
];
$request = Illuminate\Http\Request::create(
    '/api/task-management/workspace/' . (int) $taskId . '/schedule',
    'PUT', [], [], [],
    ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
    json_encode($body)
);

// Everything above (boot, token, request) is done BEFORE the shared start time, so the two copies race only on the database.
while ((int) (microtime(true) * 1000) < (int) $startAtMs) {
    usleep(100);
}
$sentAt = microtime(true);
$response = $kernel->handle($request);
$tookMs = (int) round((microtime(true) - $sentAt) * 1000);
$data = json_decode($response->getContent(), true);

echo json_encode([
    'label' => $label,
    'persona' => $persona,
    'new_due_date' => $newDue,
    'http_status' => $response->getStatusCode(),
    'code' => is_array($data) ? ($data['code'] ?? null) : null,
    'message' => is_array($data) ? substr((string) ($data['message'] ?? ''), 0, 120) : null,
    'stored_due_in_answer' => is_array($data) ? ($data['data']['schedule']['due_date'] ?? ($data['current']['due_date'] ?? null)) : null,
    'took_ms' => $tookMs,
], JSON_UNESCAPED_SLASHES) . "\n";
