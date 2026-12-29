<?php

namespace App\Domain\Social;

use App\Domain\Signals\Connectors\ConnectorCredentialResolver;
use App\Domain\Signals\Connectors\ConnectorProviderReadiness;
use App\Domain\Signals\Ingestion\DataConnector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The publish permission, asked for separately from reading. It writes ONLY the publish_* columns: a refusal or a failure here leaves the read
 * token, the connection status and the sync schedule exactly as they were.
 */
class SocialPublishAccess
{
    public const TYPES = ['facebook_page', 'instagram_business'];

    private const SCOPES = [
        'facebook_page' => ['pages_show_list', 'pages_read_engagement', 'pages_manage_posts'],
        'instagram_business' => ['instagram_basic', 'pages_show_list', 'pages_read_engagement', 'instagram_content_publish'],
    ];

    private const REQUIRED = ['facebook_page' => 'pages_manage_posts', 'instagram_business' => 'instagram_content_publish'];

    public function __construct(private readonly ConnectorCredentialResolver $credentials, private readonly ConnectorProviderReadiness $readiness)
    {
    }

    public function authorizationUrl(DataConnector $connector, int $userId, ?string $returnOrigin): string
    {
        $tenant = (int) $connector->sub_institute_id;
        $readiness = $this->readiness->check((string) $connector->type, $tenant);
        if (! $readiness['ready']) {
            throw new SocialPostRefused(503, 'provider_not_configured', $readiness['message']);
        }
        if (! $connector->external_account_id || $connector->connection_status === 'disconnected') {
            throw new SocialPostRefused(422, 'not_connected', 'Connect the account and choose the Page first.');
        }
        $configId = trim((string) config('social_publishing.login_config_id'));
        if ($configId === '' && $this->credentials->loginConfigId('meta', $tenant, (string) $connector->type) !== null) {
            throw new SocialPostRefused(503, 'publish_config_missing', 'This Meta app uses Facebook Login for Business. Create a Configuration with the publish permissions and set META_PUBLISH_LOGIN_CONFIG_ID on the server.');
        }

        $state = Str::random(48);
        Cache::put('signals:connector-oauth:' . hash('sha256', $state), [
            'tenant_id' => $tenant, 'connector_id' => (int) $connector->id, 'user_id' => $userId,
            'provider' => 'meta', 'purpose' => 'publish', 'return_origin' => $returnOrigin,
        ], now()->addMinutes(10));

        $query = [
            'client_id' => $this->credentials->clientId('meta', $tenant),
            'redirect_uri' => $this->readiness->redirectUri('meta'),
            'response_type' => 'code',
            'state' => $state,
        ] + ($configId !== ''
            ? ['config_id' => $configId, 'override_default_response_type' => 'true']
            : ['scope' => implode(',', self::SCOPES[$connector->type]), 'auth_type' => 'rerequest']);

        return 'https://www.facebook.com/' . config('signals_connectors.meta.graph_version') . '/dialog/oauth?' . http_build_query($query);
    }

    /** The person cancelled or Meta refused. An earlier granted permission is kept. */
    public function declined(DataConnector $connector): void
    {
        $this->note($connector, 'Publish permission was not granted. Reading and signal sync are not affected.');
    }

    /** @return bool true when publishing is now enabled */
    public function complete(DataConnector $connector, string $code, int $userId): bool
    {
        try {
            $token = $this->pageToken($connector, $this->userToken($connector, $code));
        } catch (SocialPostRefused $e) {
            $this->note($connector, $e->getMessage());

            return false;
        } catch (\Throwable $e) {
            Log::warning('social.publish_access_failed', ['tenant' => $connector->sub_institute_id, 'connector' => $connector->id, 'exception' => get_class($e)]);
            $this->note($connector, 'Meta could not be reached. Please try again.');

            return false;
        }
        $connector->forceFill([
            'publish_credentials' => ['access_token' => $token], 'publish_status' => 'granted', 'publish_account_id' => $connector->external_account_id,
            'publish_error' => null, 'publish_connected_at' => now(), 'publish_connected_by' => $userId,
        ])->save();

        return true;
    }

    private function note(DataConnector $connector, string $message): void
    {
        $connector->forceFill([
            'publish_error' => mb_substr($message, 0, 500),
            'publish_status' => $connector->publish_status === 'granted' ? 'granted' : 'refused',
        ])->save();
    }

    private function userToken(DataConnector $connector, string $code): string
    {
        $tenant = (int) $connector->sub_institute_id;
        $app = ['client_id' => $this->credentials->clientId('meta', $tenant), 'client_secret' => $this->credentials->clientSecret('meta', $tenant)];
        $short = Http::timeout(20)->get($this->url('oauth/access_token'), $app + ['redirect_uri' => $this->readiness->redirectUri('meta'), 'code' => $code]);
        $long = $short->successful() ? Http::timeout(20)->get($this->url('oauth/access_token'), $app + ['grant_type' => 'fb_exchange_token', 'fb_exchange_token' => $short->json('access_token')]) : null;
        $token = $long?->successful() ? $long->json('access_token') : null;
        if (! is_string($token) || $token === '') {
            throw new SocialPostRefused(502, 'exchange_failed', 'Meta did not complete the sign-in. Please try again.');
        }

        $permissions = Http::withToken($token)->timeout(20)->get($this->url('me/permissions'));
        $granted = collect((array) $permissions->json('data', []))->where('status', 'granted')->pluck('permission')->all();
        $required = self::REQUIRED[$connector->type];
        if (! in_array($required, $granted, true)) {
            throw new SocialPostRefused(403, 'permission_refused', "Meta did not grant {$required}. Reading and signal sync are not affected.");
        }

        return $token;
    }

    /** The Page token for exactly the account this connector already reads; no other account can be picked here. */
    private function pageToken(DataConnector $connector, string $userToken): string
    {
        $wanted = (string) $connector->external_account_id;
        $instagram = $connector->type === 'instagram_business';
        $fields = 'id,access_token,instagram_business_account{id}';
        $matches = fn (array $page) => (string) ($instagram ? ($page['instagram_business_account']['id'] ?? '') : ($page['id'] ?? '')) === $wanted
            && is_string($page['access_token'] ?? null);

        $after = null;
        for ($i = 0; $i < 20; $i++) {
            $response = Http::withToken($userToken)->timeout(20)->get($this->url('me/accounts'), array_filter(['fields' => $fields, 'limit' => 100, 'after' => $after]));
            foreach ((array) $response->json('data', []) as $page) {
                if ($matches($page)) {
                    return $page['access_token'];
                }
            }
            $next = $response->json('paging.cursors.after');
            if (! $response->successful() || ! is_string($next) || $next === '' || $next === $after) {
                break;
            }
            $after = $next;
        }

        // A Page reached through a Business portfolio may be missing from the list above: ask for the Pages chosen on the consent screen.
        $appToken = $this->credentials->clientId('meta', (int) $connector->sub_institute_id) . '|' . $this->credentials->clientSecret('meta', (int) $connector->sub_institute_id);
        $debug = Http::withToken($appToken)->timeout(20)->get($this->url('debug_token'), ['input_token' => $userToken]);
        $ids = collect((array) $debug->json('data.granular_scopes', []))->flatMap(fn ($scope) => (array) ($scope['target_ids'] ?? []))
            ->map(fn ($id) => (string) $id)->filter(fn (string $id) => preg_match('/^\d{5,30}$/', $id) === 1)->unique()->take(50);
        foreach ($ids as $id) {
            $page = Http::withToken($userToken)->timeout(20)->get($this->url($id), ['fields' => $fields]);
            if ($page->successful() && $matches((array) $page->json())) {
                return $page->json('access_token');
            }
        }

        throw new SocialPostRefused(403, 'account_not_granted', 'The connected account was not among those allowed on the Meta screen. Try again and select it.');
    }

    private function url(string $path): string
    {
        return 'https://graph.facebook.com/' . config('signals_connectors.meta.graph_version') . '/' . $path;
    }
}
