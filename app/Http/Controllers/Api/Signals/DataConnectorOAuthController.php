<?php

namespace App\Http\Controllers\Api\Signals;

use App\Domain\Signals\Connectors\ConnectorCredentialResolver;
use App\Domain\Signals\Connectors\ConnectorProviderCatalog;
use App\Domain\Signals\Connectors\ConnectorProviderReadiness;
use App\Domain\Signals\Connectors\SocialConnectorApiException;
use App\Domain\Signals\Ingestion\DataConnector;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DataConnectorOAuthController extends Controller
{
    use ResolvesApiIdentity;

    /** The website the person started from, once their sign-in state is known (see callback); null means the configured address is used. */
    private ?string $returnOrigin = null;

    public function start(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        if (! \Illuminate\Support\Facades\Schema::hasTable('g2g_data_connectors')) {
            return response()->json([
                'status' => 0,
                'message' => 'Data connector database tables are not migrated yet.',
            ], 503);
        }

        $connector = DataConnector::where('sub_institute_id', $identity['sub_institute_id'])->find($id);
        if (! $connector) {
            return response()->json(['status' => 0, 'message' => 'Connector not found.'], 404);
        }
        if (! ConnectorProviderCatalog::isAvailable((string) $connector->type)) {
            return response()->json(['status' => 0, 'code' => 'connector_unavailable', 'message' => ConnectorProviderCatalog::unavailableReason((string) $connector->type)], 422);
        }
        $provider = ConnectorProviderCatalog::oauthProvider((string) $connector->type);
        if ($provider === null) {
            return response()->json(['status' => 0, 'message' => 'This connector does not use OAuth.'], 422);
        }

        $readiness = app(ConnectorProviderReadiness::class)->check((string) $connector->type, (int) $connector->sub_institute_id);
        if (! $readiness['ready']) {
            return response()->json([
                'status' => 0,
                'code' => 'provider_not_configured',
                'message' => $readiness['message'],
                'missing_config' => $readiness['missing_config'],
                'connection_status' => 'not_configured',
            ], 503);
        }
        $clientId = app(ConnectorCredentialResolver::class)->clientId($provider, (int) $connector->sub_institute_id);

        $state = Str::random(48);
        // X requires PKCE (S256). The verifier stays in this server-side cache entry and is never sent to the browser; only its SHA-256 challenge is.
        $codeVerifier = $provider === 'x' ? rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=') : null;
        $linkedInScopes = $provider === 'linkedin'
            ? app(\App\Domain\Social\SocialPublishAccess::class)->linkedInReadScopes((int) $connector->sub_institute_id)
            : [];
        Cache::put('signals:connector-oauth:' . hash('sha256', $state), [
            'tenant_id' => (int) $connector->sub_institute_id,
            'connector_id' => (int) $connector->id,
            'user_id' => (int) $identity['user_id'],
            'provider' => $provider,
            'return_origin' => $this->requestOrigin($request),
        ] + ($codeVerifier === null ? [] : ['code_verifier' => $codeVerifier]), now()->addMinutes(10));

        $query = [
            'client_id' => $clientId,
            'redirect_uri' => $this->redirectUri($provider),
            'response_type' => 'code',
            'state' => $state,
        ];
        $url = match ($provider) {
            'youtube' => 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($query + [
                'scope' => implode(' ', ConnectorProviderCatalog::find('youtube')['scopes']),
                'access_type' => 'offline',
                'prompt' => 'consent',
                'include_granted_scopes' => 'true',
            ]),
            'linkedin' => 'https://www.linkedin.com/oauth/v2/authorization?' . http_build_query($query + [
                'scope' => implode(' ', $linkedInScopes),
            ]),
            'x' => 'https://x.com/i/oauth2/authorize?' . http_build_query($query + [
                'scope' => implode(' ', ConnectorProviderCatalog::find('x_account')['scopes']),
                'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', (string) $codeVerifier, true)), '+/', '-_'), '='),
                'code_challenge_method' => 'S256',
            ]),
            'reddit' => 'https://www.reddit.com/api/v1/authorize?' . http_build_query($query + [
                'duration' => 'permanent',
                'scope' => implode(' ', ConnectorProviderCatalog::find('reddit')['scopes']),
            ]),
            'pinterest' => 'https://www.pinterest.com/oauth/?' . http_build_query($query + [
                'scope' => implode(',', ConnectorProviderCatalog::find('pinterest')['scopes']),
            ]),
            default => 'https://www.facebook.com/' . config('signals_connectors.meta.graph_version') . '/dialog/oauth?' . http_build_query(
                $query + $this->metaLoginParameters((string) $connector->type, (int) $connector->sub_institute_id)
            ),
        };

        return response()->json(['status' => 1, 'data' => ['authorization_url' => $url]]);
    }

    /**
     * What the Meta login link asks for. An app that only offers "Facebook Login for Business" has no free-form permission list: the permissions
     * live in a saved Configuration, and the link carries its id (config_id). With no configuration id set, the classic permission list is sent
     * exactly as before.
     *
     * @return array<string, string>
     */
    private function metaLoginParameters(string $connectorType, int $tenantId): array
    {
        $configId = (string) app(ConnectorCredentialResolver::class)->loginConfigId('meta', $tenantId, $connectorType);
        if ($configId !== '') {
            return ['config_id' => $configId, 'override_default_response_type' => 'true'];
        }

        return ['scope' => implode(',', ConnectorProviderCatalog::find($connectorType)['scopes'] ?? [])];
    }

    /** Starts the sign-in that asks for the permission to publish (administrators; see SocialPublishAccess). */
    public function startPublishing(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('g2g_social_posts')) {
            return response()->json(['status' => 0, 'message' => 'Social publishing database tables are not migrated yet.'], 503);
        }
        $connector = DataConnector::where('sub_institute_id', $identity['sub_institute_id'])
            ->whereIn('type', \App\Domain\Social\SocialPublishAccess::TYPES)->find($id);
        if (! $connector) {
            return response()->json(['status' => 0, 'message' => 'Connector not found.'], 404);
        }
        $url = app(\App\Domain\Social\SocialPublishAccess::class)->authorizationUrl($connector, (int) $identity['user_id'], $this->requestOrigin($request));

        return response()->json(['status' => 1, 'data' => ['authorization_url' => $url]]);
    }

    public function callback(Request $request, string $provider)
    {
        $state = trim((string) $request->query('state'));
        $context = $state === '' ? null : Cache::pull('signals:connector-oauth:' . hash('sha256', $state));
        if (! is_array($context) || ($context['provider'] ?? null) !== $provider) {
            // Unknown, expired (10 min) or already-used state: never trust the request.
            return $this->returnToFrontend('error', null, 'invalid_state');
        }
        $this->returnOrigin = is_string($context['return_origin'] ?? null) ? $context['return_origin'] : null;

        if (! \Illuminate\Support\Facades\Schema::hasTable('g2g_data_connectors')) {
            return $this->returnToFrontend('error', (int) ($context['connector_id'] ?? 0), 'not_migrated');
        }

        $connector = DataConnector::where('sub_institute_id', $context['tenant_id'])
            ->whereKey($context['connector_id'])
            ->first();
        if (! $connector) {
            return $this->returnToFrontend('error', (int) $context['connector_id'], 'connector_missing');
        }
        // The separate publish permission: handled entirely on its own, so nothing below can touch the read token or the connection status.
        if (($context['purpose'] ?? null) === 'publish') {
            $access = app(\App\Domain\Social\SocialPublishAccess::class);
            if ($request->filled('error') || ! $request->filled('code')) {
                $access->declined($connector);
                $granted = false;
            } else {
                $granted = $access->complete($connector, (string) $request->query('code'), (int) $context['user_id']);
            }

            return $this->returnToFrontend($granted ? 'publish_success' : 'publish_error', (int) $connector->id);
        }
        if ($provider === 'linkedin' && str_contains((string) $request->query('error'), 'scope')) {
            app(\App\Domain\Social\SocialPublishAccess::class)->linkedInScopeRefused((int) $connector->sub_institute_id);
        }
        if ($request->filled('error')) {
            // The user declined or the provider refused. An existing working connection is left untouched.
            $cancelled = in_array((string) $request->query('error'), ['access_denied', 'user_cancelled_login', 'user_cancelled_authorize'], true);
            if ($connector->connection_status !== 'connected') {
                $connector->forceFill(['last_error' => $cancelled
                    ? 'Authorization was cancelled before it finished. Click Connect to try again.'
                    : 'The platform refused the authorization request. Check the app permissions and try again.'])->save();
            }

            return $this->returnToFrontend('error', (int) $connector->id, $cancelled ? 'cancelled' : 'provider_denied');
        }
        if (! $request->filled('code')) {
            return $this->returnToFrontend('error', (int) $connector->id, 'missing_code');
        }

        try {
            switch ($provider) {
                case 'youtube':
                    $this->completeYouTube($connector, (string) $request->query('code'));
                    break;
                case 'linkedin':
                    $this->completeLinkedIn($connector, (string) $request->query('code'));
                    break;
                case 'meta':
                    $this->completeMeta($connector, (string) $request->query('code'));
                    break;
                case 'x':
                    $this->completeX($connector, (string) $request->query('code'), (string) ($context['code_verifier'] ?? ''));
                    break;
                case 'reddit':
                    $this->completeReddit($connector, (string) $request->query('code'));
                    break;
                case 'pinterest':
                    $this->completePinterest($connector, (string) $request->query('code'));
                    break;
                default:
                    throw new \InvalidArgumentException('Unsupported OAuth provider.');
            }
        } catch (SocialConnectorApiException $e) {
            $connector->forceFill([
                'connection_status' => $e->connectionStatus,
                'last_error' => $e->getMessage(),
            ])->save();
            Log::warning('signals.connector_oauth_failed', ['tenant' => $connector->sub_institute_id, 'connector' => $connector->id, 'status' => $e->httpStatus]);

            return $this->returnToFrontend('error', (int) $connector->id, $e->connectionStatus);
        } catch (\Throwable $e) {
            $connector->forceFill([
                'connection_status' => 'error',
                'last_error' => 'The platform authorization could not be completed. Please retry.',
            ])->save();
            Log::warning('signals.connector_oauth_failed', ['tenant' => $connector->sub_institute_id, 'connector' => $connector->id, 'exception' => get_class($e), 'reason' => $e instanceof \Illuminate\Http\Client\ConnectionException ? \Illuminate\Support\Str::limit((string) preg_replace('/\?\S*/', '?…', $e->getMessage()), 200) : null]);

            return $this->returnToFrontend('error', (int) $connector->id, 'exchange_failed');
        }

        if ($provider === 'linkedin') {
            app(\App\Domain\Social\SocialPublishAccess::class)->afterReadSignIn($connector->refresh());
        }

        // Meta/LinkedIn still need an account choice; only report a finished connection when it really is one.
        $connector->refresh();
        if ($connector->connection_status !== 'connected') {
            $needsAccount = ! empty(((array) $connector->credentials)['available_accounts'])
                || ($connector->type === 'linkedin' && trim((string) $connector->external_account_id) === '');
            if ($needsAccount) {
                return $this->returnToFrontend('pending', (int) $connector->id, 'account_selection_required');
            }

            return $this->returnToFrontend('error', (int) $connector->id, (string) $connector->connection_status);
        }

        return $this->returnToFrontend('success', (int) $connector->id);
    }

    public function selectAccount(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        if (! \Illuminate\Support\Facades\Schema::hasTable('g2g_data_connectors')) {
            return response()->json([
                'status' => 0,
                'message' => 'Data connector database tables are not migrated yet.',
            ], 503);
        }

        $connector = DataConnector::where('sub_institute_id', $identity['sub_institute_id'])->find($id);
        if (! $connector || ! in_array($connector->type, ['facebook_page', 'instagram_business'], true)) {
            return response()->json(['status' => 0, 'message' => 'Connector not found.'], 404);
        }

        $accountId = trim((string) $request->input('account_id'));
        $credentials = (array) $connector->credentials;
        $accounts = (array) ($credentials['available_accounts'] ?? []);
        $selected = collect($accounts)->first(function ($account) use ($accountId, $connector) {
            $candidate = $connector->type === 'facebook_page' ? ($account['page_id'] ?? null) : ($account['instagram_id'] ?? null);

            return is_string($candidate) && hash_equals($candidate, $accountId);
        });
        if (! is_array($selected)) {
            return response()->json(['status' => 422, 'message' => 'Choose an account granted to this application.'], 422);
        }

        $selectedId = $connector->type === 'facebook_page' ? (string) $selected['page_id'] : (string) $selected['instagram_id'];
        if ($holder = \App\Domain\Signals\Connectors\ConnectorDuplicates::accountHolder((int) $connector->sub_institute_id, (string) $connector->type, (string) $connector->product_key, $selectedId, (int) $connector->id)) {
            return response()->json(['status' => 0, 'code' => 'duplicate_connector', 'message' => \App\Domain\Signals\Connectors\ConnectorDuplicates::message($holder, $connector->type === 'facebook_page' ? 'Facebook Page' : 'Instagram account'), 'existing_connector_id' => (int) $holder->id], 409);
        }
        $selectedName = $connector->type === 'facebook_page' ? (string) $selected['page_name'] : (string) ($selected['instagram_name'] ?: $selected['page_name']);
        $credentials['access_token'] = $selected['page_access_token'];
        $credentials['expires_at'] = $selected['expires_at'] ?? null;
        unset($credentials['available_accounts']);

        $connector->forceFill([
            'external_account_id' => $selectedId,
            'account_name' => $selectedName,
            'url' => $connector->type === 'facebook_page'
                ? 'https://www.facebook.com/' . rawurlencode($selectedId)
                : 'https://www.instagram.com/' . rawurlencode(ltrim((string) ($selected['instagram_username'] ?? ''), '@')) . '/',
            'credentials' => $credentials,
            'connection_status' => 'connected',
            'connected_at' => now(),
            'disconnected_at' => null,
            'sync_enabled' => true,
            'next_sync_at' => $connector->schedule_enabled
                ? now((string) ($connector->schedule_timezone ?: 'UTC'))->addMinutes((int) ($connector->schedule_interval_minutes ?: 60))
                : null,
            'last_error' => null,
        ])->save();

        return response()->json(['status' => 1, 'data' => ['id' => (int) $connector->id, 'connection_status' => $connector->connection_status, 'account_name' => $connector->account_name]]);
    }

    /** This organisation's credentials for a provider (its saved ones, else the server environment). */
    private function credential(DataConnector $connector, string $provider, string $field): ?string
    {
        return $field === 'client_id'
            ? app(ConnectorCredentialResolver::class)->clientId($provider, (int) $connector->sub_institute_id)
            : app(ConnectorCredentialResolver::class)->clientSecret($provider, (int) $connector->sub_institute_id);
    }

    private function completeYouTube(DataConnector $connector, string $code): void
    {
        $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => $this->credential($connector, 'youtube', 'client_id'),
            'client_secret' => $this->credential($connector, 'youtube', 'client_secret'),
            'redirect_uri' => $this->redirectUri('youtube'),
            'grant_type' => 'authorization_code',
        ]);
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw $this->exchangeFailure($response);
        }
        $this->assertScopesGranted((string) $response->json('scope', ''), ConnectorProviderCatalog::find('youtube')['scopes']);
        $credentials = $this->tokenCredentials($response);
        $channels = Http::withToken($credentials['access_token'])->get('https://www.googleapis.com/youtube/v3/channels', [
            'part' => 'snippet',
            'mine' => 'true',
        ]);
        if (! $channels->successful() || ! is_string($channels->json('items.0.id'))) {
            throw new SocialConnectorApiException($channels->status(), $channels->status() === 403 ? 'permission_required' : 'error');
        }
        $channelId = $channels->json('items.0.id');
        $channelName = (string) $channels->json('items.0.snippet.title', 'YouTube channel');
        if ($holder = \App\Domain\Signals\Connectors\ConnectorDuplicates::accountHolder((int) $connector->sub_institute_id, 'youtube', (string) $connector->product_key, (string) $channelId, (int) $connector->id)) {
            // Nothing from this sign-in is stored: the existing connector keeps the channel.
            throw new SocialConnectorApiException(409, 'error', null, \App\Domain\Signals\Connectors\ConnectorDuplicates::message($holder, 'YouTube channel'));
        }
        $connector->forceFill([
            'external_account_id' => $channelId,
            'account_name' => $channelName,
            'url' => 'https://www.youtube.com/channel/' . rawurlencode($channelId),
            'credentials' => $credentials,
            'connection_status' => 'connected',
            'connected_at' => now(),
            'disconnected_at' => null,
            'sync_enabled' => true,
            'next_sync_at' => $connector->schedule_enabled
                ? now((string) ($connector->schedule_timezone ?: 'UTC'))->addMinutes((int) ($connector->schedule_interval_minutes ?: 60))
                : null,
            'last_error' => null,
        ])->save();
    }

    private function completeLinkedIn(DataConnector $connector, string $code): void
    {
        $response = Http::asForm()->post('https://www.linkedin.com/oauth/v2/accessToken', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $this->credential($connector, 'linkedin', 'client_id'),
            'client_secret' => $this->credential($connector, 'linkedin', 'client_secret'),
            'redirect_uri' => $this->redirectUri('linkedin'),
        ]);
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw $this->exchangeFailure($response);
        }

        $organizationId = trim((string) $connector->external_account_id);
        $hasOrganization = $organizationId !== '' && ctype_digit($organizationId);
        $credentials = $this->tokenCredentials($response);
        $status = $hasOrganization ? 'connected' : 'permission_required';
        $error = $hasOrganization ? null : 'Enter the numeric LinkedIn organization ID for the account you administer.';
        if ($hasOrganization) {
            // "Find posts by author" is a finder: LinkedIn's own sample sends q=author and X-RestLi-Method: FINDER. Without them the
            // call is not a finder at all and LinkedIn refuses it even for a valid token (which left the connector in "error").
            $probe = Http::withToken((string) $credentials['access_token'])
                ->withHeaders([
                    'Linkedin-Version' => (string) config('signals_connectors.linkedin.version'),
                    'X-Restli-Protocol-Version' => '2.0.0',
                    'X-RestLi-Method' => 'FINDER',
                ])
                ->get('https://api.linkedin.com/rest/posts', [
                    'author' => 'urn:li:organization:' . $organizationId,
                    'q' => 'author',
                    'count' => 1,
                ]);
            if (! $probe->successful()) {
                $providerCode = (string) ($probe->json('error.code') ?? '');
                $status = match (true) {
                    $probe->status() === 401 => 'token_expired',
                    $probe->status() === 403 || in_array($providerCode, ['10', '200'], true) => 'permission_required',
                    $probe->status() === 429 => 'rate_limited',
                    default => 'error',
                };
                $error = (new SocialConnectorApiException($probe->status(), $status))->getMessage();
                if ($status === 'error') {
                    // The generic text hides what LinkedIn said; keep the status and LinkedIn's own words (no token, no URL) where an administrator can read them.
                    $said = trim((string) ($probe->json('message') ?? ''));
                    $error = 'LinkedIn answered HTTP ' . $probe->status() . ' when the page was checked' . ($said !== '' ? ': ' . \Illuminate\Support\Str::limit($said, 140, '…') : '.');
                    Log::warning('signals.linkedin_probe_failed', ['tenant' => $connector->sub_institute_id, 'connector' => $connector->id, 'http' => $probe->status(), 'service_error' => $probe->json('serviceErrorCode')]);
                }
            }
        }
        $connector->forceFill([
            'credentials' => $credentials,
            'url' => $hasOrganization ? 'https://www.linkedin.com/company/' . rawurlencode($organizationId) : $connector->url,
            'account_name' => $hasOrganization ? ($connector->account_name ?: 'LinkedIn organization ' . $organizationId) : $connector->account_name,
            'connection_status' => $status,
            'connected_at' => now(),
            'disconnected_at' => null,
            'sync_enabled' => true,
            'next_sync_at' => $connector->schedule_enabled && $status === 'connected'
                ? now((string) ($connector->schedule_timezone ?: 'UTC'))->addMinutes((int) ($connector->schedule_interval_minutes ?: 60))
                : null,
            'last_error' => $error,
        ])->save();
    }

    /** X: OAuth 2.0 authorization code + PKCE; the confidential client authenticates with HTTP Basic. */
    private function completeX(DataConnector $connector, string $code, string $codeVerifier): void
    {
        if ($codeVerifier === '') {
            throw new SocialConnectorApiException(400, 'error', null, 'The sign-in could not be verified (PKCE verifier missing). Click Connect to try again.');
        }
        $response = Http::asForm()->timeout(20)
            ->withBasicAuth((string) $this->credential($connector, 'x', 'client_id'), (string) $this->credential($connector, 'x', 'client_secret'))
            ->post('https://api.x.com/2/oauth2/token', [
                'code' => $code,
                'grant_type' => 'authorization_code',
                'redirect_uri' => $this->redirectUri('x'),
                'code_verifier' => $codeVerifier,
            ]);
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw $this->exchangeFailure($response);
        }
        $this->assertScopesGranted((string) $response->json('scope', ''), ConnectorProviderCatalog::find('x_account')['scopes']);
        $credentials = $this->tokenCredentials($response);
        $me = Http::withToken($credentials['access_token'])->timeout(20)->get('https://api.x.com/2/users/me', ['user.fields' => 'username,name']);
        app(\App\Domain\Signals\Connectors\SocialConnectorTokenManager::class)->assertResponse($me);
        $userId = $me->json('data.id');
        $username = (string) $me->json('data.username', '');
        if (! is_string($userId) || ! ctype_digit($userId)) {
            throw new SocialConnectorApiException($me->status(), 'error');
        }
        if ($holder = \App\Domain\Signals\Connectors\ConnectorDuplicates::accountHolder((int) $connector->sub_institute_id, 'x_account', (string) $connector->product_key, $userId, (int) $connector->id)) {
            throw new SocialConnectorApiException(409, 'error', null, \App\Domain\Signals\Connectors\ConnectorDuplicates::message($holder, 'X account'));
        }
        $this->saveConnected($connector, $credentials, $userId, $username !== '' ? '@' . $username : (string) $me->json('data.name', 'X account'),
            $username !== '' ? 'https://x.com/' . rawurlencode($username) : null);
    }

    /** Reddit: authorization code with duration=permanent (a refresh token); Basic client auth and a descriptive User-Agent on every call. */
    private function completeReddit(DataConnector $connector, string $code): void
    {
        $userAgent = (string) config('signals_connectors.reddit.user_agent');
        $response = Http::asForm()->timeout(20)->withUserAgent($userAgent)
            ->withBasicAuth((string) $this->credential($connector, 'reddit', 'client_id'), (string) $this->credential($connector, 'reddit', 'client_secret'))
            ->post('https://www.reddit.com/api/v1/access_token', [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $this->redirectUri('reddit'),
            ]);
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw $this->exchangeFailure($response);
        }
        $this->assertScopesGranted((string) $response->json('scope', ''), ConnectorProviderCatalog::find('reddit')['scopes']);
        $credentials = $this->tokenCredentials($response);
        if (empty($credentials['refresh_token'])) {
            throw new SocialConnectorApiException(403, 'permission_required', null, 'Reddit did not issue a long-lived authorization (no refresh token). Connect again and allow access.');
        }
        $me = Http::withToken($credentials['access_token'])->withUserAgent($userAgent)->timeout(20)->get('https://oauth.reddit.com/api/v1/me', ['raw_json' => 1]);
        app(\App\Domain\Signals\Connectors\SocialConnectorTokenManager::class)->assertResponse($me);
        $name = $me->json('name');
        if (! is_string($name) || preg_match('/^[A-Za-z0-9_-]{3,20}$/', $name) !== 1) {
            throw new SocialConnectorApiException($me->status(), 'error');
        }
        // The configured subreddit (set on the connector) is read; without one the account's own submissions are (its own space is "u_name").
        $target = trim((string) $connector->external_account_id) ?: 'u_' . $name;
        if ($holder = \App\Domain\Signals\Connectors\ConnectorDuplicates::accountHolder((int) $connector->sub_institute_id, 'reddit', (string) $connector->product_key, $target, (int) $connector->id)) {
            throw new SocialConnectorApiException(409, 'error', null, \App\Domain\Signals\Connectors\ConnectorDuplicates::message($holder, 'Reddit source'));
        }
        $this->saveConnected($connector, $credentials, $target, $name,
            str_starts_with($target, 'u_') ? 'https://www.reddit.com/user/' . rawurlencode($name) . '/' : 'https://www.reddit.com/r/' . rawurlencode($target) . '/');
    }

    /** Pinterest: authorization code; the application authenticates with HTTP Basic. */
    private function completePinterest(DataConnector $connector, string $code): void
    {
        $response = Http::asForm()->timeout(20)
            ->withBasicAuth((string) $this->credential($connector, 'pinterest', 'client_id'), (string) $this->credential($connector, 'pinterest', 'client_secret'))
            ->post('https://api.pinterest.com/v5/oauth/token', [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $this->redirectUri('pinterest'),
            ]);
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw $this->exchangeFailure($response);
        }
        $this->assertScopesGranted((string) $response->json('scope', ''), ConnectorProviderCatalog::find('pinterest')['scopes']);
        $credentials = $this->tokenCredentials($response);
        $account = Http::withToken($credentials['access_token'])->timeout(20)->get('https://api.pinterest.com/v5/user_account');
        app(\App\Domain\Signals\Connectors\SocialConnectorTokenManager::class)->assertResponse($account);
        $username = $account->json('username');
        if (! is_string($username) || preg_match('/^[A-Za-z0-9_.-]{1,60}$/', $username) !== 1) {
            throw new SocialConnectorApiException($account->status(), 'error');
        }
        if ($holder = \App\Domain\Signals\Connectors\ConnectorDuplicates::accountHolder((int) $connector->sub_institute_id, 'pinterest', (string) $connector->product_key, $username, (int) $connector->id)) {
            throw new SocialConnectorApiException(409, 'error', null, \App\Domain\Signals\Connectors\ConnectorDuplicates::message($holder, 'Pinterest account'));
        }
        $this->saveConnected($connector, $credentials, $username, $username, 'https://www.pinterest.com/' . rawurlencode($username) . '/');
    }

    /** Stores a finished sign-in exactly as the YouTube one does (the token, the account, connected, and the first scheduled sync). */
    private function saveConnected(DataConnector $connector, array $credentials, string $accountId, string $accountName, ?string $url): void
    {
        $connector->forceFill([
            'external_account_id' => $accountId,
            'account_name' => $accountName,
            'url' => $url ?? $connector->url,
            'credentials' => $credentials,
            'connection_status' => 'connected',
            'connected_at' => now(),
            'disconnected_at' => null,
            'sync_enabled' => true,
            'next_sync_at' => $connector->schedule_enabled
                ? now((string) ($connector->schedule_timezone ?: 'UTC'))->addMinutes((int) ($connector->schedule_interval_minutes ?: 60))
                : null,
            'last_error' => null,
        ])->save();
    }

    private function completeMeta(DataConnector $connector, string $code): void
    {
        $tokenResponse = Http::get('https://graph.facebook.com/' . config('signals_connectors.meta.graph_version') . '/oauth/access_token', [
            'client_id' => $this->credential($connector, 'meta', 'client_id'),
            'client_secret' => $this->credential($connector, 'meta', 'client_secret'),
            'redirect_uri' => $this->redirectUri('meta'),
            'code' => $code,
        ]);
        $shortLivedToken = $tokenResponse->json('access_token');
        if (! $tokenResponse->successful() || ! is_string($shortLivedToken)) {
            throw $this->exchangeFailure($tokenResponse);
        }

        $longLived = Http::get('https://graph.facebook.com/' . config('signals_connectors.meta.graph_version') . '/oauth/access_token', [
            'grant_type' => 'fb_exchange_token',
            'client_id' => $this->credential($connector, 'meta', 'client_id'),
            'client_secret' => $this->credential($connector, 'meta', 'client_secret'),
            'fb_exchange_token' => $shortLivedToken,
        ]);
        if (! $longLived->successful() || ! is_string($longLived->json('access_token'))) {
            throw $this->exchangeFailure($longLived);
        }

        $userToken = $longLived->json('access_token');
        $this->assertMetaPermissionsGranted($userToken, (string) $connector->type);
        $available = [];
        $after = null;
        $seenCursors = [];
        do {
            $query = [
                'fields' => 'id,name,access_token,instagram_business_account{id,username}',
                'limit' => 100,
            ];
            if ($after !== null) {
                $query['after'] = $after;
            }
            $pages = Http::withToken($userToken)->get('https://graph.facebook.com/' . config('signals_connectors.meta.graph_version') . '/me/accounts', $query);
            if (! $pages->successful()) {
                throw new SocialConnectorApiException($pages->status(), $pages->status() === 403 ? 'permission_required' : 'error');
            }
            foreach ((array) $pages->json('data', []) as $page) {
                if (! is_string($page['id'] ?? null) || ! is_string($page['access_token'] ?? null)) {
                    continue;
                }
                $instagram = (array) ($page['instagram_business_account'] ?? []);
                $available[] = [
                    'page_id' => $page['id'],
                    'page_name' => (string) ($page['name'] ?? 'Facebook Page'),
                    'page_access_token' => $page['access_token'],
                    'instagram_id' => is_string($instagram['id'] ?? null) ? $instagram['id'] : null,
                    'instagram_name' => is_string($instagram['username'] ?? null) ? $instagram['username'] : null,
                    'instagram_username' => is_string($instagram['username'] ?? null) ? $instagram['username'] : null,
                ];
            }
            $nextCursor = $pages->json('paging.cursors.after');
            $after = is_string($nextCursor) && $nextCursor !== '' && ! isset($seenCursors[$nextCursor]) ? $nextCursor : null;
            if ($after !== null) {
                $seenCursors[$after] = true;
            }
        } while ($after !== null);
        if ($available === []) {
            // "Facebook Login for Business" with a Page reached through a Business portfolio: the simple Page list can come back empty even
            // though the person chose the Page. The token itself records which Pages were chosen, so ask for each directly.
            $available = $this->metaAccountsFromChosenTargets($connector, $userToken);
        }
        $matching = $connector->type === 'instagram_business'
            ? collect($available)->contains(fn (array $page) => is_string($page['instagram_id']))
            : $available !== [];
        if (! $matching) {
            // Counts only: how many Pages Meta returned and how many of them carry an Instagram professional account.
            Log::warning('signals.meta_no_matching_account', [
                'connector_type' => (string) $connector->type,
                'pages_returned' => count($available),
                'pages_with_instagram' => count(array_filter($available, fn (array $page) => is_string($page['instagram_id']))),
            ]);

            throw new SocialConnectorApiException(403, 'permission_required');
        }

        $connector->forceFill([
            'credentials' => ['available_accounts' => $available],
            'connection_status' => 'permission_required',
            'connected_at' => now(),
            'disconnected_at' => null,
            'last_error' => 'Choose a Page or linked Instagram professional account to finish setup.',
        ])->save();
    }

    /**
     * The Pages (with their linked Instagram professional account) that the person chose on Meta's consent screen, read from the user token's
     * granular scopes. Best effort: any failure returns an empty list and the caller reports the usual "permission required".
     *
     * @return array<int, array<string, mixed>>
     */
    private function metaAccountsFromChosenTargets(DataConnector $connector, string $userToken): array
    {
        $base = 'https://graph.facebook.com/' . config('signals_connectors.meta.graph_version') . '/';
        $appToken = $this->credential($connector, 'meta', 'client_id') . '|' . $this->credential($connector, 'meta', 'client_secret');
        try {
            // The app token travels in the Authorization header, never in the URL.
            $debug = Http::withToken($appToken)->get($base . 'debug_token', ['input_token' => $userToken]);
        } catch (\Throwable) {
            return [];
        }
        if (! $debug->successful()) {
            return [];
        }

        $targets = [];
        foreach ((array) $debug->json('data.granular_scopes', []) as $scope) {
            if (is_array($scope) && in_array($scope['scope'] ?? '', ['pages_show_list', 'pages_read_engagement'], true)) {
                foreach ((array) ($scope['target_ids'] ?? []) as $id) {
                    if ((is_string($id) || is_int($id)) && preg_match('/^\d{5,30}$/', (string) $id)) {
                        $targets[(string) $id] = true;
                    }
                }
            }
        }

        $available = [];
        foreach (array_slice(array_keys($targets), 0, 50) as $pageId) {
            try {
                $page = Http::withToken($userToken)->get($base . $pageId, ['fields' => 'id,name,access_token,instagram_business_account{id,username}']);
            } catch (\Throwable) {
                continue;
            }
            if (! $page->successful() || ! is_string($page->json('access_token')) || ! is_string($page->json('id'))) {
                continue;
            }
            $instagram = (array) $page->json('instagram_business_account', []);
            $username = is_string($instagram['username'] ?? null) ? $instagram['username'] : null;
            $available[] = [
                'page_id' => (string) $page->json('id'),
                'page_name' => (string) ($page->json('name') ?: 'Facebook Page'),
                'page_access_token' => (string) $page->json('access_token'),
                'instagram_id' => is_string($instagram['id'] ?? null) ? $instagram['id'] : null,
                'instagram_name' => $username,
                'instagram_username' => $username,
            ];
        }

        return $available;
    }

    private function tokenCredentials(\Illuminate\Http\Client\Response $response): array
    {
        $credentials = ['access_token' => $response->json('access_token')];
        if (is_string($response->json('refresh_token'))) {
            $credentials['refresh_token'] = $response->json('refresh_token');
        }
        if (is_numeric($response->json('expires_in'))) {
            $credentials['expires_at'] = now()->addSeconds((int) $response->json('expires_in'))->toIso8601String();
        }

        return $credentials;
    }

    private function redirectUri(string $provider): string
    {
        return app(ConnectorProviderReadiness::class)->redirectUri($provider);
    }

    /** Turns a failed token exchange into an actionable, secret-free error. */
    private function exchangeFailure(\Illuminate\Http\Client\Response $response): SocialConnectorApiException
    {
        $error = $response->json('error');
        $code = is_array($error) ? (string) ($error['code'] ?? '') : (string) $error;
        $text = strtolower(is_array($error) ? (string) ($error['message'] ?? '') : (string) ($response->json('error_description') ?? ''));

        if (str_contains($code . ' ' . $text, 'redirect_uri')) {
            return new SocialConnectorApiException($response->status(), 'error', null, 'The redirect URI does not match the one registered with the provider. An administrator must register the redirect URI shown in Provider Setup.');
        }
        if (in_array($code, ['invalid_client', 'invalid_client_id', 'unauthorized_client', '101', '190'], true)) {
            return new SocialConnectorApiException($response->status(), 'error', null, "The provider rejected this application's credentials. An administrator must check the client ID and secret.");
        }
        if ($code === 'invalid_grant' || str_contains($text, 'authorization code') || str_contains($text, 'code has been used') || str_contains($text, 'expired')) {
            return new SocialConnectorApiException($response->status(), 'error', null, 'The authorization code expired or was already used. Click Connect to try again.');
        }
        if ($response->status() === 429) {
            return new SocialConnectorApiException(429, 'rate_limited');
        }
        if ($response->serverError()) {
            return new SocialConnectorApiException($response->status(), 'error', null, 'The provider is temporarily unavailable. Try again shortly.');
        }

        return new SocialConnectorApiException($response->status(), 'permission_required', null, 'The provider did not grant access. Check that the app is approved for the requested permissions.');
    }

    /** @param list<string> $required */
    private function assertScopesGranted(string $grantedScopes, array $required): void
    {
        if (trim($grantedScopes) === '') {
            return; // Provider did not echo scopes; the first API call will surface any gap.
        }
        $granted = preg_split('/[\s,]+/', $grantedScopes) ?: [];
        $missing = array_values(array_diff($required, $granted));
        if ($missing !== []) {
            throw new SocialConnectorApiException(403, 'permission_required', null, 'A required permission was not granted during authorization (' . implode(', ', $missing) . '). Connect again and allow every requested permission.');
        }
    }

    private function assertMetaPermissionsGranted(string $userToken, string $type): void
    {
        $response = Http::withToken($userToken)->get('https://graph.facebook.com/' . config('signals_connectors.meta.graph_version') . '/me/permissions');
        if (! $response->successful()) {
            return; // Not fatal: account discovery below fails with a precise error if access is missing.
        }
        $granted = collect((array) $response->json('data', []))
            ->filter(fn ($row) => is_array($row) && ($row['status'] ?? null) === 'granted')
            ->pluck('permission')->all();
        // Permission names only (never a token): shows on the next failed attempt which permission Meta withheld.
        Log::info('signals.meta_permissions_granted', ['connector_type' => $type, 'granted' => array_values($granted), 'required' => ConnectorProviderCatalog::find($type)['scopes'] ?? []]);
        $this->assertScopesGranted(implode(',', $granted), ConnectorProviderCatalog::find($type)['scopes'] ?? []);
    }

    /**
     * The website this request came from, but only when it is one of the frontends this API already trusts (the CORS allow-list). It lets the
     * sign-in return to the site the person is really using, so no return address has to be set on the server. Anything else gives null.
     */
    private function requestOrigin(Request $request): ?string
    {
        $candidate = (string) ($request->headers->get('Origin') ?: $request->headers->get('Referer'));
        $parts = parse_url($candidate);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || ! in_array($parts['scheme'], ['http', 'https'], true)) {
            return null;
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (in_array($origin, (array) config('cors.allowed_origins', []), true)) {
            return $origin;
        }
        foreach ((array) config('cors.allowed_origins_patterns', []) as $pattern) {
            if (is_string($pattern) && @preg_match($pattern, $origin) === 1) {
                return $origin;
            }
        }

        return null;
    }

    private function returnToFrontend(string $result, ?int $connectorId, ?string $reason = null)
    {
        $url = (string) config('signals_connectors.frontend_return_url');
        // An address set on purpose (SIGNALS_CONNECTORS_FRONTEND_URL) wins. Otherwise the site the person started from is used, keeping the
        // configured page path, so a live site is never sent to the localhost default.
        if ($this->returnOrigin !== null && ! config('signals_connectors.frontend_return_is_explicit')) {
            $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/ingestion');
            $url = $this->returnOrigin . $path;
        }
        $separator = str_contains($url, '?') ? '&' : '?';

        return redirect()->to($url . $separator . http_build_query(array_filter([
            'connector_oauth' => $result,
            'connector_id' => $connectorId,
            'reason' => $reason,
        ], fn ($value) => $value !== null)));
    }
}
