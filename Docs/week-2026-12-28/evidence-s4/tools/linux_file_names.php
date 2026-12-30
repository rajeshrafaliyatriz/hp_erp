<?php
// Prints, for every scheduled entry of this application, the output file name it gets on a LINUX server (storage/logs/schedule-<sha1>.log): the framework hashes the mutex name,
// which contains DIRECTORY_SEPARATOR; on this Windows machine it is a backslash, on Linux a slash, so the hash is taken over the name with a slash. Nothing is read from a database.
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
Illuminate\Support\Facades\Artisan::call('list');   // loads routes/console.php, which registers the schedule
$schedule = $app->make(Illuminate\Console\Scheduling\Schedule::class);
foreach ($schedule->events() as $e) {
    $name = str_replace('\\', '/', $e->mutexName());
    $file = 'schedule-' . sha1($name) . '.log';
    $cmd = (string) ($e->command ?? '');
    $cmd = preg_replace("#^.*?artisan['\"]?\\s*#", '', $cmd);
    if ($cmd === '') { $cmd = 'callback: ' . (string) $e->description; }
    echo $file, "\t", $e->expression, "\t", $cmd, "\n";
}
