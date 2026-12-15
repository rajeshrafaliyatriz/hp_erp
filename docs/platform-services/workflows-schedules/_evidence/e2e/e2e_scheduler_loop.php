<?php
/**
 * What `php artisan schedule:work` does, for the engine's own clock entry only: wait for the start of every minute, then run ONE fresh PHP process of
 * e2e_scheduler_once.php (a fresh process each minute, as schedule:work does). No web server, no browser and no test script is involved in firing the workflow.
 *
 *   php Docs/platform-services/workflows-schedules/_evidence/e2e/e2e_scheduler_loop.php <minutes> <logfile>
 */
$minutes = max(1, (int) ($argv[1] ?? 3));
$log = $argv[2] ?? (__DIR__ . '/e2e_scheduler_loop.log');
$php = PHP_BINARY;
$once = __DIR__ . '/e2e_scheduler_once.php';
file_put_contents($log, sprintf("[%s UTC] loop started, %d minute(s), pid %d\n", gmdate('Y-m-d H:i:s'), $minutes, getmypid()));
for ($i = 0; $i < $minutes; $i++) {
    $wait = 60 - (int) gmdate('s');
    sleep($wait === 60 ? 0 : $wait);
    $started = gmdate('H:i:s');
    $out = []; $code = 0;
    exec(escapeshellarg($php) . ' ' . escapeshellarg($once) . ' 2>&1', $out, $code);
    file_put_contents($log, sprintf("[%s UTC] schedule:run exit=%d\n   %s\n", $started, $code, implode("\n   ", $out)), FILE_APPEND);
}
file_put_contents($log, sprintf("[%s UTC] loop finished\n", gmdate('Y-m-d H:i:s')), FILE_APPEND);
