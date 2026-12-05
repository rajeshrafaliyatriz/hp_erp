<?php

namespace App\Domain\Signals\Connectors;

use App\Domain\Signals\Ingestion\DataConnector;
use Illuminate\Support\Facades\Http;

/**
 * Telegram Bot API. A bot only sees chats it was added to (a channel as administrator, or a group), and in groups privacy mode limits what it receives.
 * Messages are read with getUpdates (no webhook): the stored offset is committed only at the START of the next fetch, so a sync that died after
 * reading but before saving the posts reads the same updates again (posts already stored are skipped by their external id) instead of losing them.
 * Telegram keeps undelivered updates for about 24 hours.
 *
 * The bot token travels in the request URL (that is how the Bot API works), so a request failure is never reported with its URL.
 */
final class TelegramChannelConnector implements SocialDataConnectorAdapter
{
    public function key(): string
    {
        return 'telegram_channel';
    }

    public function label(): string
    {
        return 'Telegram';
    }

    public static function api(string $botToken, string $method): string
    {
        return 'https://api.telegram.org/bot' . $botToken . '/' . $method;
    }

    /** Maps a Bot API failure to the connector error categories. Never includes the token. */
    public static function assertOk(\Illuminate\Http\Client\Response $response): void
    {
        if ($response->successful() && $response->json('ok') === true) {
            return;
        }
        $status = (int) ($response->json('error_code') ?: $response->status());
        $retry = $response->json('parameters.retry_after');
        match (true) {
            $status === 429 => throw new SocialConnectorApiException(429, 'rate_limited', is_numeric($retry) ? max(1, (int) $retry) : null),
            $status === 401 => throw new SocialConnectorApiException(401, 'token_expired', null, 'Telegram rejected the bot token (it was revoked or is wrong). Reconnect with a valid token from @BotFather.'),
            $status === 403 => throw new SocialConnectorApiException(403, 'permission_required', null, 'Telegram says the bot cannot access this chat. Add the bot to the channel as an administrator (or to the group) and reconnect.'),
            $status === 409 => throw new SocialConnectorApiException(409, 'error', null, 'This bot has a webhook set (or another program is reading its updates), so G2G cannot read it with getUpdates. Remove the webhook or use a bot dedicated to G2G.'),
            default => throw new SocialConnectorApiException($status >= 500 ? $status : 400, 'error'),
        };
    }

    public function fetch(DataConnector $connector, ?callable $heartbeat = null): array
    {
        $credentials = (array) $connector->credentials;
        $botToken = trim((string) ($credentials['bot_token'] ?? ''));
        $chatId = trim((string) $connector->external_account_id);
        if ($botToken === '' || $chatId === '' || ! preg_match('/^-?\d+$/', $chatId)) {
            throw new SocialConnectorApiException(401, 'permission_required', null, 'No bot token or chat is stored for this connector. Connect it again.');
        }

        // Commit what the previous fetch read: a new fetch starting means that sync got as far as storing its posts.
        $offset = (int) ($credentials['update_offset'] ?? 0);
        if (isset($credentials['next_update_offset'])) {
            $offset = max($offset, (int) $credentials['next_update_offset']);
            $credentials['update_offset'] = $offset;
            unset($credentials['next_update_offset']);
            $connector->forceFill(['credentials' => $credentials])->save();
        }

        $monitor = ConnectorMonitoring::for($connector);
        $maxItems = $monitor->maxItems;
        $username = ltrim(trim((string) basename((string) parse_url((string) $connector->url, PHP_URL_PATH))), '@');
        $maxPages = max(1, (int) config('signals_connectors.max_fetch_pages', 10) ?: 10);
        $pages = 0;
        $next = $offset;
        $items = [];
        while (count($items) < $maxItems && $pages < $maxPages) {
            $pages++;
            $response = Http::timeout(30)->get(self::api($botToken, 'getUpdates'), array_filter([
                'offset' => $next > 0 ? $next : null,
                'limit' => 100,
                'timeout' => 0,
                'allowed_updates' => json_encode(['channel_post', 'message']),
            ], fn ($v) => $v !== null));
            $heartbeat && $heartbeat();
            self::assertOk($response);

            $updates = (array) $response->json('result', []);
            if ($updates === []) {
                break;
            }
            foreach ($updates as $update) {
                if (! is_array($update) || ! is_int($update['update_id'] ?? null)) {
                    continue;
                }
                $next = max($next, $update['update_id'] + 1);
                $isChannelPost = is_array($update['channel_post'] ?? null);
                $message = $isChannelPost ? $update['channel_post'] : ($update['message'] ?? null);
                if (! is_array($message) || (string) ($message['chat']['id'] ?? '') !== $chatId) {
                    continue;   // another chat this bot is in: never read, and never stored
                }
                $origin = $isChannelPost ? 'own_posts' : 'comments';
                if (! $monitor->allows($origin) || count($items) >= $maxItems) {
                    continue;
                }
                $messageId = $message['message_id'] ?? null;
                $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
                $url = is_int($messageId) ? self::messageUrl($chatId, $username, $messageId) : null;
                if ($text === '' || $url === null) {
                    continue;   // no text (photo without caption, service message) or no link to the message: skipped like other connectors
                }
                $date = $message['date'] ?? null;
                $items[] = new SocialConnectorContent(
                    $chatId . ':' . $messageId,
                    $url,
                    mb_substr($text, 0, 191),
                    $text,
                    is_numeric($date) ? now()->setTimestamp((int) $date)->toIso8601String() : null,
                    $origin,
                );
            }
            if (count($updates) < 100) {
                break;
            }
        }

        if ($next > $offset) {
            $credentials['next_update_offset'] = $next;
            $connector->forceFill(['credentials' => $credentials])->save();
        }

        return $items;
    }

    /** A public channel/group has t.me/{username}/{id}; a private supergroup or channel (-100...) has t.me/c/{id}/{message}; a basic group has no link. */
    public static function messageUrl(string $chatId, string $username, int $messageId): ?string
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/', $username) === 1) {
            return 'https://t.me/' . $username . '/' . $messageId;
        }
        if (str_starts_with($chatId, '-100') && ctype_digit(substr($chatId, 4)) && strlen($chatId) > 4) {
            return 'https://t.me/c/' . substr($chatId, 4) . '/' . $messageId;
        }

        return null;
    }
}
