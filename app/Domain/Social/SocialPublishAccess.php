<?php

namespace App\Domain\Social;

use App\Domain\Signals\Connectors\ConnectorCredentialResolver;
use App\Domain\Signals\Connectors\ConnectorProviderCatalog;
use App\Domain\Signals\Connectors\ConnectorProviderReadiness;
use App\Domain\Signals\Connectors\SocialConnectorTokenManager;
use App\Support\ColumnExists;
use App\Domain\Signals\Ingestion\DataConnector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The publish permission, asked for separately from reading. It writes the publish_* columns only: a refusal or a failure here leaves the read
 * token, the connection status and the sync schedule exactly as they were.
 *
 * One exception, on success only: LinkedIn ends every earlier token when a person grants a different set of permissions. So the LinkedIn
 * sign-in asks for reading AND publishing, and the new token takes over reading (see keepLinkedInReading).
 */
class SocialPublishAccess
{
    public const TYPES = ['facebook_page', 'instagram_business', 'linkedin', 'youtube'];

    private const YOUTUBE_SCOPES = ['https://www.googleapis.com/auth/youtube.upload', 'https://www.googleapis.com/auth/youtube.readonly'];

    private const SCOPES = [
        'facebook_page' => ['pages_show_list', 'pages_read_engagement', 'pages_manage_posts'],
        'instagram_business' => ['instagram_basic', 'pages_show_list', 'pages_read_engagement', 'instagram_content_publish'],
    ];

    private const LINKEDIN_PUBLISH_SCOPE = 'w_organization_social';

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
        if ($connector->type === 'youtube') {
            // A separate grant: no include_granted_scopes, and the token is kept apart from the one signal sync reads with.
            return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
                'client_id' => $this->credentials->clientId('youtube', $tenant),
                'redirect_uri' => $this->readiness->redirectUri('youtube'),
                'response_type' => 'code',
                'state' => $this->state($connector, $userId, 'youtube', $returnOrigin),
                'scope' => implode(' ', self::YOUTUBE_SCOPES),
                'access_type' => 'offline',
                'prompt' => 'consent',
            ]);
        }
        if ($connector->type === 'linkedin') {
            $scopes = array_merge(ConnectorProviderCatalog::find('linkedin')['scopes'], [self::LINKEDIN_PUBLISH_SCOPE]);

            return 'https://www.linkedin.com/oauth/v2/authorization?' . http_build_query([
                'client_id' => $this->credentials->clientId('linkedin', $tenant),
                'redirect_uri' => $this->readiness->redirectUri('linkedin'),
                'response_type' => 'code',
                'state' => $this->state($connector, $userId, 'linkedin', $returnOrigin),
                'scope' => implode(' ', $scopes),
            ]);
        }
        $configId = trim((string) config('social_publishing.login_config_id'));
        if ($configId === '' && $this->credentials->loginConfigId('meta', $tenant, (string) $connector->type) !== null) {
            throw new SocialPostRefused(503, 'publish_config_missing', 'This Meta app uses Facebook Login for Business. Create a Configuration with the publish permissions and set META_PUBLISH_LOGIN_CONFIG_ID on the server.');
        }

        $query = [
            'client_id' => $this->credentials->clientId('meta', $tenant),
            'redirect_uri' => $this->readiness->redirectUri('meta'),
            'response_type' => 'code',
            'state' => $this->state($connector, $userId, 'meta', $returnOrigin),
        ] + ($configId !== ''
            ? ['config_id' => $configId, 'override_default_response_type' => 'true']
            : ['scope' => implode(',', self::SCOPES[$connector->type]), 'auth_type' => 'rerequest']);

        return 'https://www.facebook.com/' . config('signals_connectors.meta.graph_version') . '/dialog/oauth?' . http_build_query($query);
    }

    private function state(DataConnector $connector, int $userId, string $provider, ?string $returnOrigin): string
    {
        $state = Str::random(48);
        Cache::put('signals:connector-oauth:' . hash('sha256', $state), [
            'tenant_id' => (int) $connector->sub_institute_id, 'connector_id' => (int) $connector->id, 'user_id' => $userId,
            'provider' => $provider, 'purpose' => 'publish', 'return_origin' => $returnOrigin,
        ], now()->addMinutes(10));

        return $state;
    }

    /** The person cancelled or the platform refused. An earlier granted permission is kept. */
    public function declined(DataConnector $connector): void
    {
        $this->note($connector, 'Publish permission was not granted. Reading and signal sync are not affected.');
    }

    /** @return bool true when publishing is now enabled */
    public function complete(DataConnector $connector, string $code, int $userId): bool
    {
        $platform = match ($connector->type) { 'linkedin' => 'LinkedIn', 'youtube' => 'Google', default => 'Meta' };
        try {
            $grant = match ($connector->type) {
                'linkedin' => $this->linkedInGrant($connector, $code),
                'youtube' => $this->youTubeGrant($connector, $code),
                default => ['access_token' => $this->pageToken($connector, $this->userToken($connector, $code))],
            };
        } catch (SocialPostRefused $e) {
            $this->note($connector, $e->getMessage());

            return false;
        } catch (\Throwable $e) {
            Log::warning('social.publish_access_failed', ['tenant' => $connector->sub_institute_id, 'connector' => $connector->id, 'exception' => get_class($e)]);
            $this->note($connector, $platform . ' could not be reached. Please try again.');

            return false;
        }
        $connector->forceFill([
            'publish_credentials' => $grant, 'publish_status' => 'granted', 'publish_account_id' => $connector->external_account_id,
            'publish_error' => null, 'publish_connected_at' => now(), 'publish_connected_by' => $userId,
        ])->save();

        return true;
    }

    /**
     * A working YouTube access token, renewed from the refresh token when it is about to run out (Google's last an hour).
     *
     * @return array{0: string, 1: ?string, 2: bool} token, problem, and whether the problem may pass by itself
     */
    public function youTubeToken(DataConnector $connector): array
    {
        $grant = (array) $connector->publish_credentials;
        if (strtotime((string) ($grant['access_expires_at'] ?? '')) > time() + 600) {
            return [(string) $grant['access_token'], null, false];
        }
        $tenant = (int) $connector->sub_institute_id;
        try {
            $response = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'refresh_token',
                'refresh_token' => (string) ($grant['refresh_token'] ?? ''),
                'client_id' => $this->credentials->clientId('youtube', $tenant),
                'client_secret' => $this->credentials->clientSecret('youtube', $tenant),
            ]);
        } catch (\Throwable) {
            return ['', 'Google could not be reached to renew the publish permission.', true];
        }
        if ($response->json('error') === 'invalid_grant') {
            $message = 'The publish permission has ended. Choose “Renew publishing” on the Connectors screen, then retry.';
            $connector->forceFill(['publish_status' => 'expired', 'publish_error' => $message])->save();

            return ['', $message, false];
        }
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            return ['', 'Google did not renew the publish permission.', true];
        }
        // Somebody may have disconnected meanwhile: never write a token back onto a connector that no longer has the permission.
        $fresh = $connector->fresh();
        if (! $fresh || $fresh->publish_status !== 'granted') {
            return ['', 'Publishing is not enabled for this account.', false];
        }
        $fresh->forceFill(['publish_credentials' => ['access_token' => $token, 'access_expires_at' => $this->expiry($response->json('expires_in'))] + $grant])->save();

        return [$token, null, false];
    }

    /** Deliberately not `expires_at`: that means the PERMISSION ends then, and this is only the hourly access token. */
    private function expiry(mixed $seconds): string
    {
        return now()->addSeconds(is_numeric($seconds) ? (int) $seconds : 3600)->toIso8601String();
    }

    /** @return array{access_token: string, refresh_token: string, access_expires_at: string} */
    private function youTubeGrant(DataConnector $connector, string $code): array
    {
        $tenant = (int) $connector->sub_institute_id;
        $response = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $this->credentials->clientId('youtube', $tenant),
            'client_secret' => $this->credentials->clientSecret('youtube', $tenant),
            'redirect_uri' => $this->readiness->redirectUri('youtube'),
        ]);
        $token = $response->json('access_token');
        $refresh = $response->json('refresh_token');
        if (! $response->successful() || ! is_string($token) || $token === '' || ! is_string($refresh) || $refresh === '') {
            throw new SocialPostRefused(502, 'exchange_failed', 'Google did not complete the sign-in. Please try again.');
        }
        // Google lets a person untick single permissions.
        $granted = preg_split('/\s+/', (string) $response->json('scope', ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (array_diff(self::YOUTUBE_SCOPES, $granted) !== []) {
            throw new SocialPostRefused(403, 'permission_refused', 'Google did not grant the permission to upload. Tick every box on the Google screen. Reading and signal sync are not affected.');
        }
        $channels = Http::withToken($token)->timeout(20)->get('https://www.googleapis.com/youtube/v3/channels', ['part' => 'id', 'mine' => 'true']);
        if (! $channels->successful() || ! collect((array) $channels->json('items', []))->pluck('id')->contains((string) $connector->external_account_id)) {
            throw new SocialPostRefused(403, 'account_not_granted', 'The channel signed in is not the connected channel. Try again and choose the right one.');
        }

        return ['access_token' => $token, 'refresh_token' => $refresh, 'access_expires_at' => $this->expiry($response->json('expires_in'))];
    }

    /**
     * A LinkedIn read sign-in asks for reading only, which ends the publish token. Say so at once instead of letting a scheduled post fail.
     */
    public function afterReadSignIn(DataConnector $connector): void
    {
        $token = (string) (((array) $connector->publish_credentials)['access_token'] ?? '');
        if ($connector->publish_status !== 'granted' || $token === '') {
            return;
        }
        try {
            if ($this->linkedInProbe($connector, $token) !== 401) {
                return;
            }
        } catch (\Throwable) {
            return;   // could not tell: publishing finds out and reports it
        }
        $connector->forceFill(['publish_status' => 'expired', 'publish_error' => 'Reconnecting ended the publish permission. Enable publishing again.'])->save();
    }

    /**
     * What a LinkedIn READ sign-in must ask for. Once somebody in the organisation may publish, a read-only request would end every token
     * that carries the publish permission, so the same set is asked for again.
     *
     * @return list<string>
     */
    public function linkedInReadScopes(int $tenant): array
    {
        $scopes = ConnectorProviderCatalog::find('linkedin')['scopes'];

        return $this->linkedInPublishers($tenant)?->exists() ? array_merge($scopes, [self::LINKEDIN_PUBLISH_SCOPE]) : $scopes;
    }

    /** LinkedIn refused the publish scope during a read sign-in: stop asking for it, so the next try can succeed. */
    public function linkedInScopeRefused(int $tenant): void
    {
        $this->linkedInPublishers($tenant)?->update([
            'publish_status' => 'refused',
            'publish_error' => 'LinkedIn no longer grants the publish permission to this app. Click Connect again for reading, then check the app products.',
        ]);
    }

    private function linkedInPublishers(int $tenant): ?\Illuminate\Database\Eloquent\Builder
    {
        return ColumnExists::has('g2g_data_connectors', 'publish_status')
            ? DataConnector::where('sub_institute_id', $tenant)->where('type', 'linkedin')->where('publish_status', 'granted')
            : null;
    }

    /**
     * Revokes a LinkedIn connector's tokens, except one that another connector of the organisation also uses (one sign-in can serve several).
     *
     * @return string the result for the read token, or `shared` when it was left alone
     */
    public function revokeLinkedIn(DataConnector $connector, SocialConnectorTokenManager $tokens): string
    {
        $values = fn (DataConnector $c) => array_filter([
            ((array) $c->credentials)['access_token'] ?? null, ((array) $c->credentials)['refresh_token'] ?? null,
            ((array) $c->publish_credentials)['access_token'] ?? null,
        ]);
        $held = DataConnector::where('sub_institute_id', $connector->sub_institute_id)->where('type', 'linkedin')->whereKeyNot($connector->id)
            ->where('connection_status', '!=', 'disconnected')->get()->flatMap(function (DataConnector $c) use ($values) {
                try {
                    return $values($c);
                } catch (\Throwable) {
                    return [];
                }
            })->all();

        $read = (array) $connector->credentials;
        $readToken = ($read['refresh_token'] ?? null) ?: ($read['access_token'] ?? null);
        $result = in_array($readToken, $held, true) ? 'shared' : $tokens->revoke($connector);

        $publish = (string) (((array) $connector->publish_credentials)['access_token'] ?? '');
        if ($publish !== '' && $publish !== ($read['access_token'] ?? '') && ! in_array($publish, $held, true)) {
            $copy = clone $connector;
            $copy->credentials = ['access_token' => $publish];
            $tokens->revoke($copy);
        }

        return $result;
    }

    private function probeOrZero(DataConnector $connector, string $token): int
    {
        try {
            return $this->linkedInProbe($connector, $token);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return array{access_token: string, expires_at?: string} */
    private function linkedInGrant(DataConnector $connector, string $code): array
    {
        $tenant = (int) $connector->sub_institute_id;
        $response = Http::asForm()->timeout(20)->post('https://www.linkedin.com/oauth/v2/accessToken', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $this->credentials->clientId('linkedin', $tenant),
            'client_secret' => $this->credentials->clientSecret('linkedin', $tenant),
            'redirect_uri' => $this->readiness->redirectUri('linkedin'),
        ]);
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new SocialPostRefused(502, 'exchange_failed', 'LinkedIn did not complete the sign-in. Please try again.');
        }
        $grant = ['access_token' => $token];
        if (is_numeric($response->json('expires_in'))) {
            $grant['expires_at'] = now()->addSeconds((int) $response->json('expires_in'))->toIso8601String();
        }
        // First, whatever else happens: the earlier read token may already be dead.
        $this->keepLinkedInReading($connector, $grant, $response->json('refresh_token'));

        $granted = preg_split('/[\s,]+/', (string) $response->json('scope', ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($granted !== [] && ! in_array(self::LINKEDIN_PUBLISH_SCOPE, $granted, true)) {
            throw new SocialPostRefused(403, 'permission_refused', 'LinkedIn did not grant ' . self::LINKEDIN_PUBLISH_SCOPE . '. Reading and signal sync are not affected.');
        }
        if ($this->linkedInProbe($connector, $token) === 403) {
            throw new SocialPostRefused(403, 'account_not_granted', 'The person who signed in does not administer this Page on LinkedIn.');
        }

        return $grant;
    }

    /**
     * Gives the new token to the connectors that read with it: this one, and any other LinkedIn connector of the organisation whose own
     * token has just stopped working. A connector the new token cannot read (another person's Page) is never touched.
     */
    private function keepLinkedInReading(DataConnector $connector, array $grant, mixed $refreshToken): void
    {
        $readers = DataConnector::where('sub_institute_id', $connector->sub_institute_id)->where('type', 'linkedin')
            ->where('connection_status', '!=', 'disconnected')->get();
        foreach ($readers as $reader) {
            try {
                $old = (array) $reader->credentials;
                $current = (string) ($old['access_token'] ?? '');
                if ($current === '') {
                    continue;
                }
                $new = $this->probeOrZero($reader, $grant['access_token']);   // 0 = no answer
                if (in_array($new, [401, 403], true)) {
                    continue;
                }
                // This connector takes the new token unless it is definitely refused. Another one does so only when the new token is
                // shown to read its Page, or its own token is shown to be dead.
                if ((int) $reader->id !== (int) $connector->id && $new !== 200 && $this->probeOrZero($reader, $current) !== 401) {
                    continue;
                }
                unset($old['refresh_token'], $old['expires_at']);
                $reader->credentials = $grant + (is_string($refreshToken) && $refreshToken !== '' ? ['refresh_token' => $refreshToken] : []) + $old;
                if ($reader->connection_status === 'token_expired') {
                    $reader->forceFill([
                        'connection_status' => 'connected', 'last_error' => null,
                        'next_sync_at' => $reader->schedule_enabled
                            ? now((string) ($reader->schedule_timezone ?: 'UTC'))->addMinutes((int) ($reader->schedule_interval_minutes ?: 60))
                            : null,
                    ]);
                }
                $reader->save();
            } catch (\Throwable $e) {
                Log::warning('social.linkedin_read_token_kept', ['tenant' => $reader->sub_institute_id, 'connector' => $reader->id, 'exception' => get_class($e)]);
            }
        }
        $connector->refresh();
    }

    /** The HTTP status of reading one post of the connector's Page with this token. */
    private function linkedInProbe(DataConnector $connector, string $token): int
    {
        return Http::withToken($token)->timeout(20)
            ->withHeaders(['Linkedin-Version' => (string) config('signals_connectors.linkedin.version'), 'X-Restli-Protocol-Version' => '2.0.0', 'X-RestLi-Method' => 'FINDER'])
            ->get('https://api.linkedin.com/rest/posts', ['author' => 'urn:li:organization:' . $connector->external_account_id, 'q' => 'author', 'count' => 1])
            ->status();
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
