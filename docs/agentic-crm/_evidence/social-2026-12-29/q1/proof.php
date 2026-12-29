<?php
/**
 * The proof, printed and saved by `python stack.py proof`, that this stack can reach nothing real: where the publish bases point, where media lives, which database, what the
 * `live` connection is, and what an HTTPS request does. Prints no secret: key NAMES and harmless values only.
 */

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require __DIR__ . '/lib.php';
q1_boot();
$facts = q1_guard('proof');

$disk = (array) config('filesystems.disks.digitalocean');
$probe = ['https_request_to_an_invalid_host' => null, 'plain_http_request_to_the_stand_in' => null];
try {
    // `.invalid` can never resolve: with the dead-proxy lock the failure names the proxy (127.0.0.1 port 9), without it the failure would say "could not resolve host".
    Http::timeout(8)->get('https://q1-egress-probe.invalid/');
    $probe['https_request_to_an_invalid_host'] = 'UNEXPECTED: it was answered';
} catch (Throwable $e) {
    $m = $e->getMessage();
    $probe['https_request_to_an_invalid_host'] = (str_contains($m, '127.0.0.1') && str_contains($m, 'port 9')) ? 'blocked: went to the dead proxy 127.0.0.1:9 (cURL: ' . (preg_match('/cURL error (\d+)/', $m, $mm) ? $mm[1] : '?') . ')' : 'failed WITHOUT the proxy lock: ' . substr($m, 0, 140);
}
try {
    $r = Http::timeout(8)->get('http://127.0.0.1:8200/__stats');
    $probe['plain_http_request_to_the_stand_in'] = 'HTTP ' . $r->status() . ' (bypasses the proxy: NO_PROXY works)';
} catch (Throwable $e) {
    $probe['plain_http_request_to_the_stand_in'] = 'not reachable (is the stand-in running?): ' . substr($e->getMessage(), 0, 100);
}

q1_out([
    'what' => 'Q1 proof: the publish bases point at the stand-in, media at the local media server, the database is DEV, `live` is dead',
    'database' => $facts,
    'social_publishing' => [
        'meta_graph_base' => config('social_publishing.meta_graph_base'),
        'linkedin_api_base' => config('social_publishing.linkedin_api_base'),
        'disk' => config('social_publishing.disk'), 'path' => config('social_publishing.path'),
        'max_image_kb' => config('social_publishing.max_image_kb'), 'max_video_kb' => config('social_publishing.max_video_kb'),
        'max_attempts' => config('social_publishing.max_attempts'), 'video_max_attempts' => config('social_publishing.video_max_attempts'),
        'container_polls' => config('social_publishing.container_polls'), 'container_poll_seconds' => config('social_publishing.container_poll_seconds'), 'video_polls' => config('social_publishing.video_polls'),
        'stale_minutes' => config('social_publishing.stale_minutes'), 'require_second_approver' => config('social_publishing.require_second_approver'),
    ],
    'versions' => ['meta_graph_version' => config('signals_connectors.meta.graph_version'), 'linkedin_version' => config('signals_connectors.linkedin.version')],
    'media_disk_digitalocean' => ['driver' => $disk['driver'] ?? null, 'root' => $disk['root'] ?? null, 'url' => $disk['url'] ?? null,
        'a_saved_file_would_be_shown_at' => Storage::disk('digitalocean')->url('public/g2g_social/99502/example.jpg')],
    'runtime' => ['app_env' => app()->environment(), 'app_debug' => config('app.debug'), 'queue' => config('queue.default'), 'cache' => config('cache.default'), 'log_channel' => config('logging.default'),
        'mail' => config('mail.default'), 'menu_rights_mode' => config('menu_rights_enforcement.mode'), 'audit_floor' => env('AUDIT_FLOOR'), 'timezone' => config('app.timezone')],
    'egress_locks' => ['HTTPS_PROXY' => getenv('HTTPS_PROXY'), 'NO_PROXY' => getenv('NO_PROXY'), 'probe' => $probe],
    'sentinels' => ['throwaway_tenant' => Q1_TENANT, 'outsider_tenant' => Q1_OUTSIDER],
]);
