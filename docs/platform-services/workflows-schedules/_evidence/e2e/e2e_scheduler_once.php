<?php
/**
 * ONE minute of Laravel's real scheduler, restricted to the engine's own clock entry. DEV only.
 *
 *   php Docs/platform-services/workflows-schedules/_evidence/e2e/e2e_scheduler_once.php
 *
 * Why not plain `php artisan schedule:run`: on the shared dev database it would also fire communications:dispatch, reports:send-scheduled, gtm:tick,
 * tasks:sync-crm-assignments --apply and a dozen other tasks that belong to other sessions (and could send messages). So this boots the application, lets
 * routes/console.php register the real schedule, REMOVES every event except `automations:tick`, and then runs the genuine `schedule:run` command. Everything
 * the engine's entry relies on (the cron expression, the `when` guard, withoutOverlapping(5), onOneServer() on the database cache lock, the task ledger hooks, the
 * child process that runs the command) is therefore Laravel's own, unchanged.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
$kernel->call('list');   // loads the commands, which registers routes/console.php's schedule

$schedule = $app->make(Illuminate\Console\Scheduling\Schedule::class);
$property = new ReflectionProperty($schedule, 'events');
$property->setAccessible(true);
$all = $property->getValue($schedule);
$mine = array_values(array_filter($all, fn ($event) => str_contains((string) $event->command, 'automations:tick')));
$property->setValue($schedule, $mine);
fwrite(STDERR, sprintf("[%s] scheduler has %d events registered, %d kept (automations:tick)\n", gmdate('H:i:s'), count($all), count($mine)));
if (count($mine) !== 1) {
    exit(2);
}
$exit = $kernel->call('schedule:run');
echo $kernel->output();
exit($exit);
