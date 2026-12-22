<?php
/**
 * Makes ONE sentinel person a platform owner (the offer / take-back tests need exactly one), 15 Dec 2026. Writes to the DEV database only.
 *
 *   php Docs/platform-services/field-settings/_evidence/e2e/fs_e2e_platform_owner.php <user id>      add the row
 *   php Docs/platform-services/field-settings/_evidence/e2e/fs_e2e_platform_owner.php <user id> --remove
 *
 * It REFUSES any person who is not in a sentinel organisation (99501-99504), so it cannot elevate a real account. The row carries the same note the seed script's own row does, and
 * `fs_e2e_cleanup.php` removes every platform-owner row of a sentinel person.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$userId = (int) ($argv[1] ?? 0);
$remove = in_array('--remove', $argv, true);

if (config('database.default') !== 'mysql') {
    fwrite(STDERR, "refusing to run: this script is for the dev connection only.\n");
    exit(2);
}

$org = (int) DB::table('tbluser')->where('id', $userId)->value('sub_institute_id');

if (! in_array($org, [99501, 99502, 99503, 99504], true)) {
    fwrite(STDERR, "refusing: user {$userId} is not in a sentinel organisation (99501-99504).\n");
    exit(2);
}

if ($remove) {
    echo 'removed ' . DB::table('platform_owners')->where('user_id', $userId)->delete() . " platform-owner row(s) of user {$userId}\n";
    exit(0);
}

if (DB::table('platform_owners')->where('user_id', $userId)->whereNull('revoked_at')->exists()) {
    echo "user {$userId} is already a platform owner\n";
    exit(0);
}

DB::table('platform_owners')->insert(['user_id' => $userId, 'note' => 'fs e2e sentinel (delete me)', 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
echo "user {$userId} (organisation {$org}) is now a platform owner, for the test only\n";
