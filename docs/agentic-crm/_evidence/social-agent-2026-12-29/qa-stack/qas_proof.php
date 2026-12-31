<?php
/** READ ONLY: proof that every external base of the agent points at the local stand-in, which disk the media goes to, which database, and what an HTTPS request does. Prints no secret. */
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require __DIR__ . '/qas_lib.php';
qas_boot();
$facts = qas_guard('proof');

$disk = (string) config('social_publishing.disk');
$diskCfg = (array) config("filesystems.disks.$disk");
$secretish = fn (string $v) => $v === '' ? '(empty)' : '(set, dummy: ' . (str_starts_with($v, 'qas-dummy') || str_starts_with($v, 'qasaccount') ? 'yes' : 'NO !!!') . ')';
$https = 'not tried';
try {
    $r = Http::timeout(4)->get('https://example.invalid/');
    $https = 'answered ' . $r->status() . ' (UNEXPECTED)';
} catch (Throwable $e) {
    $https = 'failed as intended: ' . get_class($e);
}
qas_out([
    'database' => $facts,
    'deepseek' => ['base' => config('deepseek.base_url'), 'key' => $secretish((string) config('deepseek.api_key')), 'min_balance' => config('deepseek.min_balance_usd'), 'model' => config('deepseek.model')],
    'gemini' => ['base' => config('ai.provider.gemini.base_url'), 'key' => $secretish((string) config('ai.provider.gemini.api_key')), 'extra_keys' => count((array) config('ai.provider.gemini.extra_api_keys')), 'driver' => config('ai.provider.driver')],
    'huggingface' => ['base' => config('social_agent.hf.base'), 'token' => $secretish((string) config('social_agent.hf.token')), 'models' => config('social_agent.hf.models')],
    'cloudflare' => ['base' => config('social_agent.cf.base'), 'token' => $secretish((string) config('social_agent.cf.token')), 'account' => $secretish((string) config('social_agent.cf.account'))],
    'pollinations' => ['base' => config('social_agent.pollinations.base'), 'enabled' => config('social_agent.pollinations.enabled')],
    'publish_bases' => [config('social_publishing.meta_graph_base'), config('social_publishing.linkedin_api_base'), config('social_publishing.youtube_api_base'), config('social_publishing.youtube_upload_base')],
    'media_disk' => ['name' => $disk, 'driver' => $diskCfg['driver'] ?? null, 'root' => $diskCfg['root'] ?? null, 'url' => $diskCfg['url'] ?? null],
    'agent' => ['enabled' => config('social_agent.enabled'), 'daily' => config('social_agent.daily_enabled'), 'tmp_dir' => config('social_agent.picture.tmp_dir'), 'picture_order' => config('social_agent.picture.order'),
        'spawn_key' => config('social_agent.spawn', 'ABSENT (default true)'), 'max_runs_per_day' => config('social_agent.max_runs_per_tenant_day')],
    'second_approver_required' => config('social_publishing.require_second_approver'),
    'https_request' => $https,
    'cache_store' => config('cache.default'),
    'ffmpeg' => ['path' => config('social_agent.video.ffmpeg'), 'enabled' => config('social_agent.video.enabled')],
]);
