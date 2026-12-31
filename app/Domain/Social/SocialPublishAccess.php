<?php

namespace App\Domain\Social;

use App\Domain\Signals\Connectors\ConnectorCredentialResolver;
use App\Domain\Signals\Connectors\ConnectorProviderCatalog;
use App\Domain\Signals\Connectors\ConnectorProviderReadiness;
use App\Domain\Signals\Connectors\SocialConnectorTokenManager;
use App\Domain\Signals\Ingestion\DataConnector;
use App\Support\ColumnExists;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The publish permission, asked for separately from reading. It writes the publish_* columns: a refusal or a failure here leaves the read
 * token, the connection status and the sync schedule exactly as they were.
 *
 * One exception, on a LinkedIn sign-in that gave a token: LinkedIn ends every earlier token when a person grants a different set of permissions, so the
 * new token also takes over reading (see keepLinkedInReading), and a later reading sign-in asks for the same set (see linkedInReadScopes).
 *
 * Meta (Facebook Page, Instagram): the Page token for exactly the account the connector reads. LinkedIn: the member's token (60 days, no refresh unless LinkedIn
 * gave this app refresh tokens), whose granted scope must include w_organization_social. YouTube: a separate Google grant for the same channel, with a refresh token
 * (the hourly access token is renewed by youTubeToken()).
 */
class SocialPublishAccess
{
    public const TYPES = ['facebook_page', 'instagram_business', 'linkedin', 'youtube'];

    private const YOUTUBE_SCOPES = ['https://www.googleapis.com/auth/youtube.upload', 'https://www.googleapis.com/auth/youtube.readonly'];

    private const SCOPES = [
        'facebook_page' => ['pages_show_list', 'pages_read_engagement', 'pages_manage_posts'],
        'instagram_business' => ['instagram_basic', 'pages_show_list', 'pages_read_engagement', 'instagram_content_publish'],
    ];

    private const REQUIRED = ['facebook_page' => 'pages_manage_posts', 'instagram_business' => 'instagram_content_publish', 'linkedin' => 'w_organization_social'];

    /** w_organization_social posts as the page; r_organization_social lets us look for a post again after an unclear answer. */
    private const LINKEDIN_SCOPES = ['r_organization_social', 'w_organization_social'];

    /** Every LinkedIn access token lives 60 days (documented); used only when the answer does not say. */
    private const LINKEDIN_LIFETIME_SECONDS = 5184000;

    /** A refresh token (only some LinkedIn apps get one) is used when the access token ends within this many days. */
    private const REFRESH_WITHIN_DAYS = 2;

    public function __construct(
        private readonly ConnectorCredentialResolver $credentials,
        private readonly ConnectorProviderReadiness $readiness,
        private readonly LinkedInPublisher $linkedin,
    ) {
    }

    public function authorizationUrl(DataConnector $connector, int $userId, ?string $returnOrigin): string
    {
        $tenant = (int) $connector->sub_institute_id;
        $readiness = $this->readiness->check((string) $connector->type, $tenant);
        if (! $readiness['ready']) {
            throw new SocialPostRefused(503, 'provider_not_configured', $readiness['message']);
        }
        if (! $connector->external_account_id || $connector->connection_status === 'disconnected') {
            throw new SocialPostRefused(422, 'not_connected', match ($connector->type) {
                'linkedin' => 'Connect the account and enter the LinkedIn organisation ID first.',
                'youtube' => 'Connect the YouTube channel first.',
                default => 'Connect the account and choose the Page first.',
            });
        }
        if ($connector->type === 'youtube') {
            // A separate grant: no include_granted_scopes, and the token is kept apart from the one signal sync reads with.
            return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
                'client_id' => $this->credentials->clientId('youtube', $tenant),
                'redirect_uri' => $this->readiness->redirectUri('youtube'),
                'response_type' => 'code',
                'state' => $this->rememberState($connector, $userId, $returnOrigin, 'youtube'),
                'scope' => implode(' ', self::YOUTUBE_SCOPES),
                'access_type' => 'offline',
                'prompt' => 'consent',
            ]);
        }
        if ($connector->type === 'linkedin') {
            return $this->linkedInAuthorizationUrl($connector, $userId, $returnOrigin, $tenant);
        }
        $configId = trim((string) config('social_publishing.login_config_id'));
        if ($configId === '' && $this->credentials->loginConfigId('meta', $tenant, (string) $connector->type) !== null) {
            throw new SocialPostRefused(503, 'publish_config_missing', 'This Meta app uses Facebook Login for Business. Create a Configuration with the publish permissions and set META_PUBLISH_LOGIN_CONFIG_ID on the server.');
        }

        $state = $this->rememberState($connector, $userId, $returnOrigin, 'meta');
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
        ] + $this->expiryColumn($grant))->save();

        return true;
    }

    /**
     * A working YouTube access token, renewed from the refresh token when it is about to run out (Google's last an hour).
     * Google ending the grant (`invalid_grant`) is the end of the publish permission: the connector shows "Renew publishing".
     *
     * @return array{0: string, 1: ?string, 2: bool, 3: string} token, problem, whether the problem may pass by itself, the plain word for the problem
     */
    public function youTubeToken(DataConnector $connector): array
    {
        $grant = (array) $connector->publish_credentials;
        if (strtotime((string) ($grant['access_expires_at'] ?? '')) > time() + 600 && (string) ($grant['access_token'] ?? '') !== '') {
            return [(string) $grant['access_token'], null, false, PublishOutcome::OTHER];
        }
        $tenant = (int) $connector->sub_institute_id;
        if ((string) ($grant['refresh_token'] ?? '') === '') {
            return ['', 'Publishing is not enabled for this account. Enable it on the Connectors screen, then retry.', false, PublishOutcome::NOT_ENABLED];
        }
        try {
            $response = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'refresh_token',
                'refresh_token' => (string) $grant['refresh_token'],
                'client_id' => $this->credentials->clientId('youtube', $tenant),
                'client_secret' => $this->credentials->clientSecret('youtube', $tenant),
            ]);
        } catch (\Throwable) {
            return ['', 'Google could not be reached to renew the publish permission.', true, PublishOutcome::OTHER];
        }
        if ($response->json('error') === 'invalid_grant') {
            $message = 'The publish permission has ended. Choose “Renew publishing” on the Connectors screen, then retry.';
            $connector->forceFill(['publish_status' => 'expired', 'publish_error' => $message])->save();

            return ['', $message, false, PublishOutcome::TOKEN_EXPIRED];
        }
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            return ['', 'Google did not renew the publish permission.', true, PublishOutcome::OTHER];
        }
        // Somebody may have disconnected meanwhile: never write a token back onto a connector that no longer has the permission.
        $fresh = $connector->fresh();
        if (! $fresh || $fresh->publish_status !== 'granted') {
            return ['', 'Publishing is not enabled for this account.', false, PublishOutcome::NOT_ENABLED];
        }
        $fresh->forceFill(['publish_credentials' => ['access_token' => $token, 'access_expires_at' => $this->youTubeExpiry($response->json('expires_in'))] + $grant])->save();

        return [$token, null, false, PublishOutcome::OTHER];
    }

    /**
     * LinkedIn only, and only when LinkedIn gave this app a refresh token (they are limited to approved partners): a new access token shortly before the old one ends.
     * It never throws and never makes things worse: when it cannot refresh, the date in publish_expires_at simply runs out and the screens ask for a renewal.
     */
    public function refreshIfDue(DataConnector $connector): void
    {
        if ($connector->type !== 'linkedin' || ! in_array($connector->publish_status, ['granted', 'expired'], true) || ! $this->refreshDue($connector)) {
            return;
        }
        try {
            Cache::lock('social:linkedin-refresh:' . $connector->id, 30)->block(5, function () use ($connector) {
                $connector->refresh();   // another worker may have refreshed while this one waited
                if (! $this->refreshDue($connector)) {
                    return;
                }
                $stored = (array) $connector->publish_credentials;
                $tenant = (int) $connector->sub_institute_id;
                $response = Http::asForm()->timeout(20)->post('https://www.linkedin.com/oauth/v2/accessToken', [
                    'grant_type' => 'refresh_token', 'refresh_token' => (string) $stored['refresh_token'],
                    'client_id' => $this->credentials->clientId('linkedin', $tenant), 'client_secret' => $this->credentials->clientSecret('linkedin', $tenant),
                ]);
                $token = $response->successful() ? $response->json('access_token') : null;
                if (! is_string($token) || $token === '') {
                    return;
                }
                $expires = now()->addSeconds(is_numeric($response->json('expires_in')) ? max(60, (int) $response->json('expires_in')) : self::LINKEDIN_LIFETIME_SECONDS);
                $stored['access_token'] = $token;
                $stored['expires_at'] = $expires->toIso8601String();
                if (is_string($response->json('refresh_token')) && $response->json('refresh_token') !== '') {
                    $stored['refresh_token'] = $response->json('refresh_token');
                }
                if (is_numeric($response->json('refresh_token_expires_in'))) {
                    $stored['refresh_expires_at'] = now()->addSeconds((int) $response->json('refresh_token_expires_in'))->toIso8601String();
                }
                $connector->forceFill(['publish_credentials' => $stored, 'publish_status' => 'granted', 'publish_error' => null] + $this->expiryColumn($stored))->save();
            });
        } catch (\Throwable $e) {
            Log::warning('social.publish_refresh_failed', ['tenant' => $connector->sub_institute_id, 'connector' => $connector->id, 'exception' => get_class($e)]);
        }
    }

    private function refreshDue(DataConnector $connector): bool
    {
        $stored = (array) $connector->publish_credentials;
        if (! is_string($stored['refresh_token'] ?? null) || $stored['refresh_token'] === '') {
            return false;
        }
        $refreshEnds = $this->moment($stored['refresh_expires_at'] ?? null);
        $ends = $this->moment($connector->publish_expires_at ?? ($stored['expires_at'] ?? null));

        return ($refreshEnds === null || $refreshEnds->isFuture()) && $ends !== null && $ends->lte(now()->addDays(self::REFRESH_WITHIN_DAYS));
    }

    /**
     * A LinkedIn read sign-in that did not ask for the publish permission ends the publish token. Say so at once instead of letting a scheduled post fail.
     */
    public function afterReadSignIn(DataConnector $connector): void
    {
        $token = (string) (((array) $connector->publish_credentials)['access_token'] ?? '');
        if ($connector->publish_status !== 'granted' || $token === '') {
            return;
        }
        if ($this->linkedin->readStatus($token, (string) $connector->external_account_id) !== 401) {
            return;   // fine, or could not tell: publishing finds out and reports it
        }
        $connector->forceFill(['publish_status' => 'expired', 'publish_error' => 'Reconnecting ended the publish permission. Enable publishing again.'])->save();
    }

    /**
     * What a LinkedIn READ sign-in must ask for. Once somebody in the organisation may publish, a read-only request would end every token that carries the
     * publish permission (LinkedIn invalidates earlier tokens when a different set is granted), so the same set is asked for again.
     *
     * @return list<string>
     */
    public function linkedInReadScopes(int $tenant): array
    {
        $scopes = (array) ConnectorProviderCatalog::find('linkedin')['scopes'];

        return array_values(array_unique($this->linkedInPublishers($tenant)?->exists() ? array_merge($scopes, $this->linkedInScopes()) : $scopes));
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

    private function linkedInAuthorizationUrl(DataConnector $connector, int $userId, ?string $returnOrigin, int $tenant): string
    {
        $organization = trim((string) $connector->external_account_id);
        if ($organization === '' || ! ctype_digit($organization)) {
            throw new SocialPostRefused(422, 'not_connected', 'Enter the numeric LinkedIn organisation ID of the page on the Connectors screen first.');
        }
        $query = [
            'response_type' => 'code',
            'client_id' => $this->credentials->clientId('linkedin', $tenant),
            'redirect_uri' => $this->readiness->redirectUri('linkedin'),
            'state' => $this->rememberState($connector, $userId, $returnOrigin, 'linkedin'),
            'scope' => implode(' ', array_values(array_unique(array_merge((array) ConnectorProviderCatalog::find('linkedin')['scopes'], $this->linkedInScopes())))),
        ];

        // LinkedIn's own example writes the space between the scopes as %20.
        return 'https://www.linkedin.com/oauth/v2/authorization?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return list<string> */
    private function linkedInScopes(): array
    {
        $configured = config('signals_connectors.linkedin.publish_scopes');
        $scopes = is_array($configured) ? array_values(array_filter(array_map('trim', array_map('strval', $configured)))) : [];

        return $scopes !== [] ? $scopes : self::LINKEDIN_SCOPES;
    }

    /** The sign-in is only ever finished by the person it was started for, within ten minutes, once. */
    private function rememberState(DataConnector $connector, int $userId, ?string $returnOrigin, string $provider): string
    {
        $state = Str::random(48);
        Cache::put('signals:connector-oauth:' . hash('sha256', $state), [
            'tenant_id' => (int) $connector->sub_institute_id, 'connector_id' => (int) $connector->id, 'user_id' => $userId,
            'provider' => $provider, 'purpose' => 'publish', 'return_origin' => $returnOrigin,
        ], now()->addMinutes(10));

        return $state;
    }

    /**
     * The LinkedIn token that may post as the page. The new token first takes over reading (LinkedIn has ended the earlier ones), then the granted scope is checked:
     * it must include w_organization_social, and the person must be able to read the page they will post as.
     *
     * @return array{access_token: string, expires_at: string, scope: string, refresh_token?: string, refresh_expires_at?: string}
     */
    private function linkedInGrant(DataConnector $connector, string $code): array
    {
        $tenant = (int) $connector->sub_institute_id;
        $response = Http::asForm()->timeout(20)->post('https://www.linkedin.com/oauth/v2/accessToken', [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->readiness->redirectUri('linkedin'),
            'client_id' => $this->credentials->clientId('linkedin', $tenant), 'client_secret' => $this->credentials->clientSecret('linkedin', $tenant),
        ]);
        $token = $response->successful() ? $response->json('access_token') : null;
        if (! is_string($token) || $token === '') {
            throw new SocialPostRefused(502, 'exchange_failed', 'LinkedIn did not complete the sign-in. Please try again.');
        }
        // LinkedIn documents the scope as space separated; answers are often comma separated: both are read. No scope in the answer proves nothing, so it is a refusal.
        $granted = array_values(array_filter(preg_split('/[\s,]+/', trim((string) $response->json('scope', ''))) ?: []));
        $grant = [
            'access_token' => $token,
            'expires_at' => now()->addSeconds(is_numeric($response->json('expires_in')) ? max(60, (int) $response->json('expires_in')) : self::LINKEDIN_LIFETIME_SECONDS)->toIso8601String(),
            'scope' => implode(' ', $granted),
        ];
        if (is_string($response->json('refresh_token')) && $response->json('refresh_token') !== '') {
            $grant['refresh_token'] = $response->json('refresh_token');
            if (is_numeric($response->json('refresh_token_expires_in'))) {
                $grant['refresh_expires_at'] = now()->addSeconds((int) $response->json('refresh_token_expires_in'))->toIso8601String();
            }
        }
        // First, whatever else happens: the earlier read token may already be dead.
        $this->keepLinkedInReading($connector, $grant, $response->json('refresh_token'));

        $required = self::REQUIRED['linkedin'];
        if (! in_array($required, $granted, true)) {
            throw new SocialPostRefused(403, 'permission_refused', "LinkedIn did not grant {$required}. Reading and signal sync are not affected.");
        }
        if ($this->linkedin->readStatus($token, (string) $connector->external_account_id) === 403) {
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
                $new = $this->linkedin->readStatus($grant['access_token'], (string) $reader->external_account_id);   // 0 = no answer
                if (in_array($new, [401, 403], true)) {
                    continue;
                }
                // This connector takes the new token unless it is definitely refused. Another one does so only when the new token is
                // shown to read its Page, or its own token is shown to be dead.
                if ((int) $reader->id !== (int) $connector->id && $new !== 200 && $this->linkedin->readStatus($current, (string) $reader->external_account_id) !== 401) {
                    continue;
                }
                unset($old['refresh_token'], $old['expires_at']);
                $reader->credentials = array_intersect_key($grant, ['access_token' => 1, 'expires_at' => 1])
                    + (is_string($refreshToken) && $refreshToken !== '' ? ['refresh_token' => $refreshToken] : []) + $old;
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
        $channels = Http::withToken($token)->timeout(20)->get($this->youTubeApi('youtube/v3/channels'), ['part' => 'id', 'mine' => 'true']);
        if (! $channels->successful() || ! collect((array) $channels->json('items', []))->pluck('id')->contains((string) $connector->external_account_id)) {
            throw new SocialPostRefused(403, 'account_not_granted', 'The channel signed in is not the connected channel. Try again and choose the right one.');
        }

        return ['access_token' => $token, 'refresh_token' => $refresh, 'access_expires_at' => $this->youTubeExpiry($response->json('expires_in'))];
    }

    /** Where YouTube's data API lives (the real address unless a stand-in server is being rehearsed against). Google's sign-in addresses are never changed. */
    private function youTubeApi(string $path): string
    {
        $base = rtrim((string) config('social_publishing.youtube_api_base'), '/');

        return ($base !== '' ? $base : 'https://www.googleapis.com') . '/' . $path;
    }

    /** Deliberately not `expires_at`: that means the PERMISSION ends then, and this is only the hourly access token. */
    private function youTubeExpiry(mixed $seconds): string
    {
        return now()->addSeconds(is_numeric($seconds) ? (int) $seconds : 3600)->toIso8601String();
    }

    /** publish_expires_at needs the round-2 migration; until a host has it, publishing is still enabled and the date stays in the stored credentials. A grant with no date clears it. */
    private function expiryColumn(array $grant): array
    {
        if (! ColumnExists::has('g2g_data_connectors', 'publish_expires_at')) {
            return [];
        }

        return ['publish_expires_at' => ($ends = $this->moment($grant['expires_at'] ?? null)) ? $ends->toDateTimeString() : null];
    }

    private function moment(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse((string) $value, (string) config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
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

    /** The sign-in steps (token exchange, permission list, Page list) are Meta's login, not publishing: they keep talking to graph.facebook.com. */
    private function url(string $path): string
    {
        return 'https://graph.facebook.com/' . config('signals_connectors.meta.graph_version') . '/' . $path;
    }
}
