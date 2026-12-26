<?php
/*
 * Smoke probe (local clone only): does the interviewer's resume link work on the REAL storage adapter (s3, as on the live server)?
 * The environment names a closed local port as the "bucket's endpoint" and fake keys, so nothing can be reached: signing is arithmetic on the key (the code says so itself), and the
 * existence check fails at once with "connection refused", which the code catches. Prints host, path and the NAMES of the query fields of the signed address, never their values.
 */
chdir('D:/dev/w1-scratch/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (config('database.connections.mysql.host') !== '127.0.0.1' || (string) config('database.connections.mysql.port') !== '3307') {
    fwrite(STDERR, "REFUSED: not the local clone\n");
    exit(2);
}
if (config('filesystems.disks.digitalocean.driver') !== 's3' || ! str_starts_with((string) config('filesystems.disks.digitalocean.endpoint'), 'http://127.0.0.1:')) {
    fwrite(STDERR, "REFUSED: the disk must be s3 and its endpoint a closed local port\n");
    exit(2);
}

$brief = app(App\Services\Talent\InterviewBrief::class);
$t = microtime(true);
$out = $brief->resumeLink(173, 6, 63);   // Echo's interview, the employee (user 63) is on its panel
printf("took %.1f s\n", microtime(true) - $t);
if ($out === null || $out['url'] === null) {
    echo "NO LINK: " . json_encode($out) . "\n";
    exit(1);
}
$u = parse_url($out['url']);
parse_str($u['query'] ?? '', $q);
echo 'host: ' . ($u['host'] ?? '') . ':' . ($u['port'] ?? '') . "\n";
echo 'path: ' . ($u['path'] ?? '') . "\n";
echo 'query fields: ' . implode(', ', array_keys($q)) . "\n";
echo 'expires_at: ' . $out['expires_at'] . "\n";
echo 'X-Amz-Expires: ' . ($q['X-Amz-Expires'] ?? '(none)') . " seconds\n";
echo 'the address contains the stored public address of the file: ' . (str_contains($out['url'], 'e2e-spaces') ? 'YES (bad)' : 'no') . "\n";
