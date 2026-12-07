<?php

namespace App\Domain\Signals\Connectors;

use App\Domain\Signals\Ingestion\DataConnector;
use Illuminate\Support\Facades\Http;

final class SocialConnectorTokenManager
{
    public function accessToken(DataConnector $connector): string
    {
        $credentials = (array) $connector->credentials;
        $token = trim((string) ($credentials['access_token'] ?? ''));
        if ($token === '') {
            throw new SocialConnectorApiException(401, 'permission_required');
        }

        $expiresAt = isset($credentials['expires_at']) ? strtotime((string) $credentials['expires_at']) : null;
        if ($expiresAt !== null && $expiresAt <= time() + 60) {
            if ($connector->type !== 'youtube' || empty($credentials['refresh_token'])) {
                throw new SocialConnectorApiException(401, 'token_expired');
            }

            $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'client_id' => config('signals_connectors.google.client_id'),
                'client_secret' => config('signals_connectors.google.client_secret'),
                'refresh_token' => $credentials['refresh_token'],
                'grant_type' => 'refresh_token',
            ]);
            if (! $response->successful() || ! is_string($response->json('access_token'))) {
                throw new SocialConnectorApiException($response->status(), 'token_expired');
            }

            $token = $response->json('access_token');
            $credentials['access_token'] = $token;
            $credentials['expires_at'] = now()->addSeconds((int) $response->json('expires_in', 3600))->toIso8601String();
            $connector->forceFill(['credentials' => $credentials])->save();
        }

        return $token;
    }

<<<<<<< HEAD
=======
    /**
     * Asks the provider to revoke this connector's authorization. Best effort, and honest about the outcome:
     *  - `revoked`        the provider confirmed it;
     *  - `failed`         the provider refused or could not be reached (the caller still removes the local copy);
     *  - `not_supported`  no revocation call is made for this provider (Meta: the person removes the app in their Facebook or Instagram settings);
     *  - `not_attempted`  there was nothing stored to revoke.
     * The token is only ever sent to the provider it belongs to, and never logged.
     */
    public function revoke(DataConnector $connector): string
    {
        $credentials = (array) $connector->credentials;
        $token = trim((string) ($credentials['refresh_token'] ?? '')) ?: trim((string) ($credentials['access_token'] ?? ''));
        if ($token === '') {
            return 'not_attempted';
        }

        try {
            $response = match ($connector->type) {
                'youtube' => Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/revoke', ['token' => $token]),
                'linkedin' => Http::asForm()->timeout(10)->post('https://www.linkedin.com/oauth/v2/revoke', [
                    'client_id' => app(ConnectorCredentialResolver::class)->clientId('linkedin', (int) $connector->sub_institute_id),
                    'client_secret' => app(ConnectorCredentialResolver::class)->clientSecret('linkedin', (int) $connector->sub_institute_id),
                    'token' => $token,
                ]),
                'x_account' => $this->basicAuthRequest('x', (int) $connector->sub_institute_id)->post('https://api.x.com/2/oauth2/revoke', [
                    'token' => $token,
                    'token_type_hint' => ! empty($credentials['refresh_token']) ? 'refresh_token' : 'access_token',
                ]),
                'reddit' => $this->basicAuthRequest('reddit', (int) $connector->sub_institute_id)->post('https://www.reddit.com/api/v1/revoke_token', [
                    'token' => $token,
                    'token_type_hint' => ! empty($credentials['refresh_token']) ? 'refresh_token' : 'access_token',
                ]),
                // Pinterest documents no revoke call for these tokens; Telegram bot tokens are revoked in @BotFather; WhatsApp tokens in Meta Business settings.
                default => null,
            };
        } catch (\Throwable) {
            return 'failed';
        }

        if ($response === null) {
            return 'not_supported';
        }

        return $response->successful() ? 'revoked' : 'failed';
    }

    /**
     * Provider-specific refresh. Google issues long-lived refresh tokens; LinkedIn issues them only to
     * partner-approved apps; Meta has no refresh grant (long-lived tokens are re-authorised by the user).
     * A failed refresh is surfaced as token_expired, which stops scheduled syncs until the user reconnects,
     * so a revoked token is never retried in a loop.
     */
    private function refresh(DataConnector $connector): string
    {
        $endpoint = match ($connector->type) {
            'youtube' => ['https://oauth2.googleapis.com/token', 'google'],
            'linkedin' => ['https://www.linkedin.com/oauth/v2/accessToken', 'linkedin'],
            'x_account' => ['https://api.x.com/2/oauth2/token', 'x'],
            'reddit' => ['https://www.reddit.com/api/v1/access_token', 'reddit'],
            'pinterest' => ['https://api.pinterest.com/v5/oauth/token', 'pinterest'],
            default => null,
        };
        $reconnect = 'The access token has expired. Reconnect this account to authorise it again.';

        if ($endpoint === null) {
            throw new SocialConnectorApiException(401, 'token_expired', null, $reconnect);
        }

        return Cache::lock("signals:connector-refresh:{$connector->sub_institute_id}:{$connector->id}", 30)->block(10, function () use ($connector, $endpoint, $reconnect) {
            // Another worker may have refreshed while this one waited for the lock.
            $connector->refresh();
            $credentials = (array) $connector->credentials;
            $currentExpiry = isset($credentials['expires_at']) ? strtotime((string) $credentials['expires_at']) : false;
            if (($credentials['access_token'] ?? '') !== '' && ($currentExpiry === false || $currentExpiry > time() + self::REFRESH_MARGIN_SECONDS)) {
                return (string) $credentials['access_token'];
            }

            $refreshToken = (string) ($credentials['refresh_token'] ?? '');
            if ($refreshToken === '') {
                throw new SocialConnectorApiException(401, 'token_expired', null, $reconnect);
            }

            [$url, $configKey] = $endpoint;
            if (in_array($configKey, ['x', 'reddit', 'pinterest'], true)) {
                // These providers authenticate the application with HTTP Basic (client id : secret), never in the body.
                $response = $this->basicAuthRequest($configKey, (int) $connector->sub_institute_id)->post($url, [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $refreshToken,
                ]);
            } else {
                $response = Http::asForm()->post($url, [
                    'client_id' => app(ConnectorCredentialResolver::class)->clientId($configKey === 'google' ? 'youtube' : $configKey, (int) $connector->sub_institute_id),
                    'client_secret' => app(ConnectorCredentialResolver::class)->clientSecret($configKey === 'google' ? 'youtube' : $configKey, (int) $connector->sub_institute_id),
                    'refresh_token' => $refreshToken,
                    'grant_type' => 'refresh_token',
                ]);
            }

            if ($response->status() === 429 || $response->serverError()) {
                // Transient: let the job retry; the stored credentials stay valid.
                throw new SocialConnectorApiException($response->status(), $response->status() === 429 ? 'rate_limited' : 'error');
            }
            $newToken = $response->json('access_token');
            if (! $response->successful() || ! is_string($newToken) || $newToken === '') {
                $revoked = in_array((string) ($response->json('error') ?? ''), ['invalid_grant', 'invalid_token', 'unauthorized_client'], true);
                throw new SocialConnectorApiException(
                    401,
                    'token_expired',
                    null,
                    $revoked
                        ? 'The platform no longer accepts the saved authorization (it was revoked or expired). Reconnect this account.'
                        : $reconnect,
                );
            }

            $credentials['access_token'] = $newToken;
            $credentials['expires_at'] = now()->addSeconds((int) $response->json('expires_in', 3600))->toIso8601String();
            if (is_string($response->json('refresh_token')) && $response->json('refresh_token') !== '') {
                $credentials['refresh_token'] = $response->json('refresh_token');
            }
            $connector->forceFill(['credentials' => $credentials])->save();

            return $newToken;
        });
    }

    /** A form request authenticated as the OAuth application (HTTP Basic), with the Reddit-required User-Agent where it applies. */
    private function basicAuthRequest(string $provider, ?int $tenantId = null): \Illuminate\Http\Client\PendingRequest
    {
        $resolver = app(ConnectorCredentialResolver::class);
        $request = Http::asForm()->timeout(15)->withBasicAuth((string) $resolver->clientId($provider, $tenantId), (string) $resolver->clientSecret($provider, $tenantId));

        return $provider === 'reddit' ? $request->withUserAgent((string) config('signals_connectors.reddit.user_agent')) : $request;
    }

>>>>>>> f3f66af33c1bdccb1e787eeda19eaefac86bfc78
    public function assertResponse(\Illuminate\Http\Client\Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $providerCode = $response->json('error.code') ?? $response->json('error.errors.0.reason');
        $providerCode = (string) $providerCode;
        $rateLimited = $status === 429
            || in_array($providerCode, ['quotaExceeded', 'userRateLimitExceeded', 'dailyLimitExceeded', '4', '17', '32', '613'], true);
        $category = match (true) {
            $rateLimited => 'rate_limited',
            in_array($providerCode, ['190', '102'], true) || $status === 401 => 'token_expired',
            in_array($providerCode, ['10', '200'], true) || $status === 403 => 'permission_required',
            default => 'error',
        };
        $retryAfter = filter_var($response->header('Retry-After'), FILTER_VALIDATE_INT);

        throw new SocialConnectorApiException($status, $category, $retryAfter === false ? null : max(1, (int) $retryAfter));
    }
}
