<?php
// DEV ONLY. Dumps the REAL answers of the reader endpoints of /api/platform/releases for ONE synthetic account (email ends .invalid),
// through the real router and middleware (in-process, no web server), so the front end's normalisers can be run on them.
//   php seam_dump.php <user_id> <outdir>
// It mints one 1-hour token for that account, deletes it again in `finally`, and never prints it. Reads only: no release is created or changed.
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (DB::getDefaultConnection() !== 'mysql' || (string) config('database.connections.mysql.host') === '128.199.17.97') {
    fwrite(STDERR, "refusing: this script only runs against the dev connection\n");
    exit(2);
}

[$script, $id, $dir] = array_pad($argv, 3, null);
if (!$id || !$dir) {
    fwrite(STDERR, "usage: seam_dump.php <user_id> <outdir>\n");
    exit(2);
}
$user = tbluserModel::find((int) $id);
if (!$user || !str_ends_with((string) $user->email, '.invalid')) {
    fwrite(STDERR, "refusing: user $id is not a synthetic account\n");
    exit(2);
}
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}

$minted = $user->createToken('releases-seam', ['*'], now()->addHour());
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);

$get = function (string $uri) use ($http, $minted, $dir): array {
    $request = Request::create($uri, 'GET', [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer ' . $minted->plainTextToken,
    ]);
    $response = $http->handle($request);

    return [$response->getStatusCode(), $response->getContent()];
};

try {
    $files = [
        'summary' => '/api/platform/releases/summary',
        'list' => '/api/platform/releases?per_page=50',
        'detail' => '/api/platform/releases/1.0.0',
        'detail-edit' => '/api/platform/releases/1.0.0?include=docs',
        'doc' => '/api/platform/releases/1.0.0/docs/how-releases-work',
        'search' => '/api/platform/releases/search?q=' . rawurlencode('Gantt'),
        'search-version' => '/api/platform/releases/search?q=' . rawurlencode('approvals') . '&version=1.0.0',
        'modules' => '/api/platform/releases/modules',
    ];
    foreach ($files as $name => $uri) {
        [$status, $body] = $get($uri);
        file_put_contents("$dir/$name.json", json_encode(['status' => $status, 'body' => json_decode($body, true)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        echo str_pad($name, 15), " HTTP $status  ", strlen($body), " bytes\n";
    }
} finally {
    $n = DB::table('personal_access_tokens')->where('id', $minted->accessToken->id)->delete();
    echo "token deleted: $n\n";
}
