<?php

namespace App\Domain\Signals\Connectors;

/**
 * Single source of truth for every data connector type: display metadata, how it authenticates,
 * which OAuth application it uses, the scopes it asks for and the deployment config it needs.
 *
 * Application-level credentials (client id / secret) are configured ONCE per deployment in
 * config/signals_connectors.php. Connector instances never carry their own developer credentials.
 */
final class ConnectorProviderCatalog
{
    public const AUTH_PUBLIC_URL = 'public_url';
    public const AUTH_OAUTH = 'oauth';
    /** The person pastes a token the platform issued (Telegram bot token, WhatsApp Cloud API token); there is no OAuth sign-in. */
    public const AUTH_TOKEN = 'token';
    /** The platform offers no permitted way to read it; listed so people can see why, never creatable. */
    public const AUTH_UNAVAILABLE = 'unavailable';

    /**
     * @return array<string, array{
     *   key: string, label: string, auth: string, oauth_provider: ?string, scopes: list<string>,
     *   config_keys: array<string, string>, account_type: ?string, requirements: list<string>, approval?: string,
     *   available?: bool, unavailable_reason?: string
     * }>
     */
    public static function all(): array
    {
        return [
            'public_web_page' => [
                'key' => 'public_web_page',
                'label' => 'Public website or article',
                'auth' => self::AUTH_PUBLIC_URL,
                'oauth_provider' => null,
                'scopes' => [],
                'config_keys' => [],
                'account_type' => null,
                'requirements' => [],
            ],
            'youtube' => [
                'key' => 'youtube',
                'label' => 'YouTube',
                'auth' => self::AUTH_OAUTH,
                'oauth_provider' => 'youtube',
                'scopes' => ['https://www.googleapis.com/auth/youtube.readonly'],
                'config_keys' => [
                    'signals_connectors.google.client_id' => 'YOUTUBE_OAUTH_CLIENT_ID',
                    'signals_connectors.google.client_secret' => 'YOUTUBE_OAUTH_CLIENT_SECRET',
                ],
                'account_type' => 'channel',
                'requirements' => ['YouTube Data API v3 enabled in a Google Cloud project', 'OAuth scope youtube.readonly'],
                'approval' => 'Google may require OAuth consent-screen verification before accounts outside your own organisation or test users can authorise. Check the sensitivity of the scope in the Cloud Console consent screen; this was not confirmed from the documentation.',
            ],
            'linkedin' => [
                'key' => 'linkedin',
                'label' => 'LinkedIn',
                'auth' => self::AUTH_OAUTH,
                'oauth_provider' => 'linkedin',
                'scopes' => ['r_organization_social'],
                'config_keys' => [
                    'signals_connectors.linkedin.client_id' => 'LINKEDIN_CLIENT_ID',
                    'signals_connectors.linkedin.client_secret' => 'LINKEDIN_CLIENT_SECRET',
                ],
                'account_type' => 'organization',
                'requirements' => ['Approved LinkedIn Community Management API access', 'Organization-level r_organization_social permission', 'Organization numeric ID'],
                'approval' => 'Developer approval required. Every LinkedIn app starts on the Development tier of the Community Management API, which is limited (500 API calls per app and 100 per member per 24 hours); the Standard tier needs a case-by-case review by LinkedIn with no fixed timeline. The member must also hold an administrator role on the organisation page. This app does not list organisations (that needs rw_organization_admin): enter the numeric ID of the organisation.',
            ],
            'facebook_page' => [
                'key' => 'facebook_page',
                'label' => 'Facebook Page',
                'auth' => self::AUTH_OAUTH,
                'oauth_provider' => 'meta',
                'scopes' => ['pages_show_list', 'pages_read_engagement'],
                'config_keys' => self::metaKeys(),
                'account_type' => 'page',
                'requirements' => ['Meta app with pages_show_list and pages_read_engagement permissions', 'Admin/editor access to the Facebook Page'],
                'approval' => 'Standard Access works only for people who have a role on the Meta app (admin, developer, tester). Anyone else needs Advanced Access, which requires Business Verification and may need App Review.',
            ],
            'instagram_business' => [
                'key' => 'instagram_business',
                'label' => 'Instagram',
                'auth' => self::AUTH_OAUTH,
                'oauth_provider' => 'meta',
                'scopes' => ['instagram_basic', 'pages_show_list', 'pages_read_engagement'],
                'config_keys' => self::metaKeys(),
                'account_type' => 'instagram_account',
                'requirements' => ['Instagram professional account linked to an accessible Facebook Page', 'instagram_basic, pages_show_list and pages_read_engagement permissions'],
                'approval' => 'Only Instagram Business or Creator accounts work; personal accounts cannot be read through this API. Same Meta access levels as Facebook: Standard Access for app-role users, Advanced Access (Business Verification, possibly App Review) for everyone else.',
            ],
            'x_account' => [
                'key' => 'x_account',
                'label' => 'X (Twitter)',
                'auth' => self::AUTH_OAUTH,
                'oauth_provider' => 'x',
                'scopes' => ['tweet.read', 'users.read', 'offline.access'],
                'config_keys' => [
                    'signals_connectors.x.client_id' => 'X_CLIENT_ID',
                    'signals_connectors.x.client_secret' => 'X_CLIENT_SECRET',
                ],
                'account_type' => 'account',
                'requirements' => ['An X developer app with OAuth 2.0 enabled (type: confidential client / Web App)', 'The callback URL shown in Provider Setup registered in the app', 'Scopes tweet.read, users.read and offline.access'],
                'approval' => 'X API read access requires a paid developer tier; check the current plan and its monthly read limits in the X developer portal. The connector reads the posts (and mentions) of the account that signs in.',
            ],
            'reddit' => [
                'key' => 'reddit',
                'label' => 'Reddit',
                'auth' => self::AUTH_OAUTH,
                'oauth_provider' => 'reddit',
                'scopes' => ['identity', 'read', 'history'],
                'config_keys' => [
                    'signals_connectors.reddit.client_id' => 'REDDIT_CLIENT_ID',
                    'signals_connectors.reddit.client_secret' => 'REDDIT_CLIENT_SECRET',
                ],
                'account_type' => 'account',
                'requirements' => ['A Reddit app (type: web app) registered at reddit.com/prefs/apps', 'The redirect URI shown in Provider Setup registered in the app', 'Optionally the name of one subreddit to read; leave it empty to read the signed-in account\'s own submissions'],
                'approval' => 'Reddit API use needs a registered app and compliance with Reddit\'s Data API terms; commercial use needs Reddit\'s permission. Confirm your use is permitted before connecting.',
            ],
            'pinterest' => [
                'key' => 'pinterest',
                'label' => 'Pinterest',
                'auth' => self::AUTH_OAUTH,
                'oauth_provider' => 'pinterest',
                'scopes' => ['boards:read', 'pins:read', 'user_accounts:read'],
                'config_keys' => [
                    'signals_connectors.pinterest.client_id' => 'PINTEREST_CLIENT_ID',
                    'signals_connectors.pinterest.client_secret' => 'PINTEREST_CLIENT_SECRET',
                ],
                'account_type' => 'account',
                'requirements' => ['A Pinterest developer app', 'The redirect URI shown in Provider Setup registered in the app', 'Scopes boards:read, pins:read and user_accounts:read'],
                'approval' => 'Pinterest API access starts in Trial and needs app review for Standard access. Until Standard access is granted the API may only work for limited use; check your app\'s access level in the Pinterest developer portal.',
            ],
            'telegram_channel' => [
                'key' => 'telegram_channel',
                'label' => 'Telegram',
                'auth' => self::AUTH_TOKEN,
                'oauth_provider' => null,
                'scopes' => [],
                'config_keys' => [],
                'account_type' => 'channel',
                'requirements' => ['A bot created with @BotFather and its Bot API token', 'The bot added to the channel (as administrator) or group, and the channel @username or numeric chat id', 'No webhook set on the bot (messages are read with getUpdates)'],
                'approval' => 'No platform approval is needed. A bot only sees chats it was added to; in groups, privacy mode limits it to commands and mentions unless privacy mode is turned off in @BotFather or the bot is a group administrator. Telegram keeps undelivered updates for about 24 hours, so sync at least daily.',
            ],
            'whatsapp_business' => [
                'key' => 'whatsapp_business',
                'label' => 'WhatsApp Business',
                'auth' => self::AUTH_TOKEN,
                'oauth_provider' => null,
                'scopes' => [],
                'config_keys' => [],
                'account_type' => 'phone_number',
                'requirements' => ['WhatsApp Business Platform (Cloud API) phone number id', 'A permanent system-user access token', 'The Meta app secret (to verify webhook signatures)', 'The webhook URL and verify token shown after connecting, registered in the Meta app (WhatsApp, Configuration, Webhooks, field messages)'],
                'approval' => 'This reads INCOMING messages (customer replies) only; it does not send anything. WhatsApp has no read-messages API: messages reach G2G only through Meta\'s webhook, so only messages received after the webhook is registered are seen. Each connector needs a Meta app whose webhook points at its own URL.',
            ],
            'blog_feed' => [
                'key' => 'blog_feed',
                'label' => 'Blog (RSS / Atom feed)',
                'auth' => self::AUTH_PUBLIC_URL,
                'oauth_provider' => null,
                'scopes' => [],
                'config_keys' => [],
                'account_type' => null,
                'requirements' => ['The address of a blog or of its public RSS, Atom or JSON Feed', 'The site must allow automated reading of the feed (robots.txt)'],
                'approval' => 'No platform approval is needed. Only what the feed itself publishes (title, link, date and the summary or text the blog chose to include) is read; article pages are never opened, so members-only or paywalled articles contribute only their public excerpt. A blog without a feed cannot be connected: use "Public website or article" for a single page.',
            ],
            'newsletter_inbound' => [
                'key' => 'newsletter_inbound',
                'label' => 'Newsletter (forwarded email)',
                'auth' => self::AUTH_TOKEN,
                'oauth_provider' => null,
                'scopes' => [],
                'config_keys' => [],
                'account_type' => 'sender',
                'requirements' => ['A mail rule, inbound-email service or small script you control that forwards the newsletters you subscribe to', 'It must POST each message as JSON to the webhook address shown after connecting, signed with the signing secret (header X-G2G-Signature)', 'Optionally the sender address or domain to accept'],
                'approval' => 'G2G does not log into any mailbox. Only emails you forward to the webhook are stored, so nothing arrives until that forwarding is set up on your side. The address and signing secret are shown once when connecting.',
            ],
            'google_business_profile' => [
                'key' => 'google_business_profile',
                'label' => 'Google Business Profile',
                'auth' => self::AUTH_UNAVAILABLE,
                'oauth_provider' => null,
                'scopes' => [],
                'config_keys' => [],
                'account_type' => null,
                'requirements' => [],
                'available' => false,
                'unavailable_reason' => 'Google Business Profile reviews and posts can be read only through the Business Profile APIs, which Google gives to approved applications after a request and review (the business.manage scope is restricted). G2G does not have that approval, so this cannot be connected yet. Meanwhile you can analyse an exported review document, or a public page, with "Public website or article".',
            ],
            'quora' => [
                'key' => 'quora',
                'label' => 'Quora',
                'auth' => self::AUTH_UNAVAILABLE,
                'oauth_provider' => null,
                'scopes' => [],
                'config_keys' => [],
                'account_type' => null,
                'requirements' => [],
                'available' => false,
                'unavailable_reason' => 'Quora has no public API and its terms forbid scraping, so it cannot be connected. Use "Public website or article" (Page or document) to analyse a specific Quora page or an exported document instead.',
            ],
        ];
    }

    /** @return array{key: string, label: string, auth: string, oauth_provider: ?string, scopes: list<string>, config_keys: array<string, string>, account_type: ?string, requirements: list<string>}|null */
    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /** False only for a type that exists in the list but may never be created, connected or synced (Quora). */
    public static function isAvailable(string $type): bool
    {
        $definition = self::find($type);

        return $definition !== null && ($definition['available'] ?? true) !== false;
    }

    public static function unavailableReason(string $type): ?string
    {
        return self::find($type)['unavailable_reason'] ?? null;
    }

    /** OAuth provider (youtube|linkedin|meta|x|reddit|pinterest) used by a connector type, or null for non-OAuth connectors. */
    public static function oauthProvider(string $type): ?string
    {
        return self::find($type)['oauth_provider'] ?? null;
    }

    /** Scope string for an OAuth provider; connector types sharing a provider (Meta) get the union. */
    public static function scopesForProvider(string $provider): array
    {
        $scopes = [];
        foreach (self::all() as $definition) {
            if ($definition['oauth_provider'] === $provider) {
                $scopes = array_merge($scopes, $definition['scopes']);
            }
        }

        return array_values(array_unique($scopes));
    }

    /** @return array<string, string> */
    private static function metaKeys(): array
    {
        return [
            'signals_connectors.meta.app_id' => 'META_APP_ID',
            'signals_connectors.meta.app_secret' => 'META_APP_SECRET',
        ];
    }
}
