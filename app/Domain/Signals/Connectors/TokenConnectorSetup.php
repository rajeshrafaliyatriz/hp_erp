<?php

namespace App\Domain\Signals\Connectors;

use App\Domain\Signals\Ingestion\DataConnector;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Connects the connectors that sign in with a pasted token instead of OAuth: Telegram (Bot API token) and WhatsApp Business (Cloud API token).
 * The token is checked against the platform FIRST; nothing is stored unless the platform accepted it. Tokens go only to the encrypted `credentials`
 * column (the model's `encrypted:array` cast) and are never returned or logged. Errors are SocialConnectorApiException with a safe message.
 */
final class TokenConnectorSetup
{
    public const TYPES = ['telegram_channel', 'whatsapp_business', 'newsletter_inbound'];

    public static function handles(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>  non-secret extras for the response (WhatsApp: the webhook URL and the verify token, shown this once)
     */
    public function connect(DataConnector $connector, array $input): array
    {
        try {
            return match ($connector->type) {
                'telegram_channel' => $this->telegram($connector, $input),
                'newsletter_inbound' => $this->newsletter($connector, $input),
                default => $this->whatsapp($connector, $input),
            };
        } catch (ConnectionException) {
            // The message of a connection failure can contain the request URL (which holds the Telegram bot token): never pass it on.
            throw new SocialConnectorApiException(503, 'error', null, 'The platform could not be reached just now. Nothing was saved. Try again shortly.');
        }
    }

    /** @param array<string, mixed> $input */
    private function telegram(DataConnector $connector, array $input): array
    {
        $token = trim((string) ($input['bot_token'] ?? ''));
        if (preg_match('/^\d{6,12}:[A-Za-z0-9_-]{30,60}$/', $token) !== 1) {
            throw new SocialConnectorApiException(422, 'permission_required', null, 'That does not look like a Telegram bot token. Copy the whole token from @BotFather (it looks like 123456789:AA...).');
        }
        $chat = trim((string) ($input['chat'] ?? '')) ?: trim((string) $connector->external_account_id);
        if (preg_match('/^(@[A-Za-z][A-Za-z0-9_]{4,31}|-?\d{5,20})$/', $chat) !== 1) {
            throw new SocialConnectorApiException(422, 'permission_required', null, 'Enter the channel or group as @username or its numeric chat id.');
        }

        $me = Http::timeout(15)->get(TelegramChannelConnector::api($token, 'getMe'));
        TelegramChannelConnector::assertOk($me);
        $botId = $me->json('result.id');
        if ($me->json('result.is_bot') !== true || ! is_int($botId)) {
            throw new SocialConnectorApiException(401, 'token_expired', null, 'That token does not belong to a bot.');
        }

        $info = Http::timeout(15)->get(TelegramChannelConnector::api($token, 'getChat'), ['chat_id' => $chat]);
        if (! $info->successful() && $info->json('error_code') === 400) {
            throw new SocialConnectorApiException(400, 'permission_required', null, 'Telegram cannot find that chat for this bot. Check the @username or id, and add the bot to the channel or group.');
        }
        TelegramChannelConnector::assertOk($info);
        $chatId = $info->json('result.id');
        if (! is_int($chatId)) {
            throw new SocialConnectorApiException(400, 'error');
        }

        // A bot only receives a channel's posts when it is an administrator there, and a group's messages when it is a member.
        $member = Http::timeout(15)->get(TelegramChannelConnector::api($token, 'getChatMember'), ['chat_id' => $chatId, 'user_id' => $botId]);
        $status = $member->successful() ? (string) $member->json('result.status') : '';
        $needsAdmin = $info->json('result.type') === 'channel';
        $allowed = $needsAdmin ? ['administrator', 'creator'] : ['administrator', 'creator', 'member'];
        if (! in_array($status, $allowed, true)) {
            throw new SocialConnectorApiException(403, 'permission_required', null, $needsAdmin
                ? 'The bot must be an administrator of the channel to receive its posts. Add it as an administrator and connect again.'
                : 'The bot is not a member of this chat. Add it to the group and connect again.');
        }

        $tenantId = (int) $connector->sub_institute_id;
        if ($holder = ConnectorDuplicates::accountHolder($tenantId, 'telegram_channel', (string) $connector->product_key, (string) $chatId, (int) $connector->id)) {
            throw new SocialConnectorApiException(409, 'error', null, ConnectorDuplicates::message($holder, 'Telegram chat'));
        }
        // One bot, one connector: Telegram hands each update to ONE reader, so two connectors sharing a bot would steal each other's messages.
        foreach (DataConnector::where('sub_institute_id', $tenantId)->where('type', 'telegram_channel')->where('id', '!=', $connector->id)->get() as $other) {
            if ((int) (((array) $other->credentials)['bot_id'] ?? 0) === $botId) {
                throw new SocialConnectorApiException(409, 'error', null, "This bot is already used by the connector \"{$other->name}\". Use a separate bot for each Telegram connector.");
            }
        }

        $username = $info->json('result.username');
        $connector->forceFill([
            'external_account_id' => (string) $chatId,
            'account_name' => mb_substr((string) ($info->json('result.title') ?: $info->json('result.first_name') ?: $chat), 0, 191),
            'url' => is_string($username) && $username !== '' ? 'https://t.me/' . $username : null,
            // The offset starts from scratch: the previous token's updates are not this connection's.
            'credentials' => ['bot_token' => $token, 'bot_id' => $botId, 'bot_username' => (string) $me->json('result.username', '')],
            'connection_status' => 'connected',
            'connected_at' => now(),
            'disconnected_at' => null,
            'sync_enabled' => true,
            'last_error' => null,
        ] + $this->nextSync($connector))->save();

        return [];
    }

    /** @param array<string, mixed> $input */
    private function whatsapp(DataConnector $connector, array $input): array
    {
        $phoneNumberId = trim((string) ($input['phone_number_id'] ?? '')) ?: trim((string) $connector->external_account_id);
        $token = trim((string) ($input['access_token'] ?? ''));
        $secret = trim((string) ($input['app_secret'] ?? ''));
        if (preg_match('/^\d{5,25}$/', $phoneNumberId) !== 1) {
            throw new SocialConnectorApiException(422, 'permission_required', null, 'Enter the WhatsApp phone number id (digits only, from the Meta app: WhatsApp, API Setup).');
        }
        if (preg_match('/^\S{20,1000}$/', $token) !== 1) {
            throw new SocialConnectorApiException(422, 'permission_required', null, 'Enter the permanent access token of a system user.');
        }
        if (preg_match('/^[A-Fa-f0-9]{32}$/', $secret) !== 1) {
            throw new SocialConnectorApiException(422, 'permission_required', null, 'Enter the Meta app secret (32 letters and digits). It is used to verify that webhook calls really come from Meta.');
        }

        $version = (string) config('signals_connectors.meta.graph_version');
        $response = Http::withToken($token)->timeout(15)->get("https://graph.facebook.com/{$version}/{$phoneNumberId}", ['fields' => 'display_phone_number,verified_name']);
        app(SocialConnectorTokenManager::class)->assertResponse($response);
        if ((string) $response->json('id') !== $phoneNumberId) {
            throw new SocialConnectorApiException(403, 'permission_required', null, 'Meta did not return this phone number for that token. Check the phone number id and that the system user has access to it.');
        }

        if ($holder = ConnectorDuplicates::accountHolder((int) $connector->sub_institute_id, 'whatsapp_business', (string) $connector->product_key, $phoneNumberId, (int) $connector->id)) {
            throw new SocialConnectorApiException(409, 'error', null, ConnectorDuplicates::message($holder, 'WhatsApp number'));
        }

        // Generated here, shown once in this response (the person pastes it into the Meta webhook form) and compared with hash_equals on Meta's handshake.
        $verifyToken = 'g2g_' . bin2hex(random_bytes(20));
        $display = (string) $response->json('display_phone_number', '');
        $digits = preg_replace('/\D+/', '', $display);
        $connector->forceFill([
            'external_account_id' => $phoneNumberId,
            'account_name' => mb_substr((string) ($response->json('verified_name') ?: $display ?: 'WhatsApp ' . $phoneNumberId), 0, 191),
            'url' => $digits !== '' ? 'https://wa.me/' . $digits : null,
            'credentials' => ['access_token' => $token, 'app_secret' => $secret, 'verify_token' => $verifyToken, 'phone_number_id' => $phoneNumberId],
            'connection_status' => 'connected',
            'connected_at' => now(),
            'disconnected_at' => null,
            'sync_enabled' => true,
            'last_error' => null,
        ] + $this->nextSync($connector))->save();

        return ['webhook' => [
            'url' => WhatsAppInbound::webhookUrl($connector),
            'verify_token' => $verifyToken,
            'subscribe_field' => 'messages',
            'shown_once' => true,
            'instructions' => 'In the Meta app: WhatsApp, Configuration, Webhooks. Paste the callback URL and this verify token, verify, then subscribe to the "messages" field. The verify token is shown only now; connect again to generate a new one.',
        ]];
    }

    /**
     * Newsletter inbound has no platform to ask: connecting generates the webhook address token and the signing secret (both shown ONCE, stored encrypted).
     * Connecting again replaces both, which invalidates the previous forwarder.
     *
     * @param array<string, mixed> $input
     */
    private function newsletter(DataConnector $connector, array $input): array
    {
        $sender = strtolower(trim((string) ($input['sender'] ?? ''))) ?: strtolower(trim((string) $connector->external_account_id));
        if ($sender !== '' && preg_match('/^([a-z0-9._%+-]+@)?[a-z0-9-]+(\.[a-z0-9-]+)+$/', $sender) !== 1) {
            throw new SocialConnectorApiException(422, 'permission_required', null, 'Enter the sender as an email address or a domain (for example news@vendor.com or vendor.com), or leave it empty to accept any sender you forward.');
        }
        $token = bin2hex(random_bytes(24));
        $secret = 'g2gns_' . bin2hex(random_bytes(24));
        $connector->forceFill([
            'external_account_id' => $sender !== '' ? $sender : null,
            'account_name' => $connector->account_name ?: mb_substr((string) $connector->name, 0, 191),
            'credentials' => ['inbound_token' => $token, 'signing_secret' => $secret],
            'connection_status' => 'connected',
            'connected_at' => now(),
            'disconnected_at' => null,
            'sync_enabled' => true,
            'last_error' => null,
        ] + $this->nextSync($connector))->save();

        return ['webhook' => [
            'url' => NewsletterInbound::webhookUrl($connector, $token),
            'signing_secret' => $secret,
            'signature_header' => 'X-G2G-Signature',
            'signature_format' => 'sha256=<hex HMAC-SHA256 of the raw request body, keyed with the signing secret>',
            'body_format' => 'JSON: {"from": "...", "subject": "...", "text": "...", "html": "...", "date": "...", "message_id": "...", "web_url": "..."} (text or html is required; at most 1 MB)',
            'shown_once' => true,
            'instructions' => 'Forward the newsletters you want analysed to a mail rule, inbound-email service or small script you control, and have it POST each message as JSON to this address with the signature header. The address and signing secret are shown only now; connect again to generate new ones (the old ones stop working).',
        ]];
    }

    /** @return array{next_sync_at: mixed} */
    private function nextSync(DataConnector $connector): array
    {
        return ['next_sync_at' => $connector->schedule_enabled
            ? now((string) ($connector->schedule_timezone ?: 'UTC'))->addMinutes((int) ($connector->schedule_interval_minutes ?: 60))
            : null];
    }
}
