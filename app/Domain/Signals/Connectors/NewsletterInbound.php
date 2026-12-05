<?php

namespace App\Domain\Signals\Connectors;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Ingestion\DataConnectorSync;
use App\Domain\Signals\Ingestion\IngestionService;

/**
 * Newsletter inbound: emails the organisation chooses to forward to G2G, received as a signed JSON POST from a mail rule, an inbound-email service, or a small
 * forwarder the organisation controls. G2G never logs into a mailbox and never reads one it was not sent.
 *
 * Security, per connector (all stored encrypted in `credentials`, never returned after they are first shown):
 *  - an unguessable path token in the webhook address (it binds the call to ONE connector and so to one organisation);
 *  - a signing secret: every body must carry X-G2G-Signature = "sha256=" . HMAC-SHA256(raw body, signing secret);
 *  - a body size cap, an optional sender filter (the connector's account field: an address or a domain), and plain-text conversion of any HTML.
 *
 * The message is stored exactly like a social post (IngestionService::ingestSocialContent) and analysed by the next sync of the connector.
 */
final class NewsletterInbound
{
    public const MAX_BODY_BYTES = 1048576;

    public static function webhookUrl(DataConnector $connector, string $token): string
    {
        return url('/api/signals/webhooks/newsletter/' . (int) $connector->id . '/' . $token);
    }

    public static function tokenMatches(DataConnector $connector, string $given): bool
    {
        $stored = (string) (((array) $connector->credentials)['inbound_token'] ?? '');

        return $stored !== '' && $given !== '' && hash_equals($stored, $given);
    }

    public static function signatureValid(DataConnector $connector, string $rawBody, string $header): bool
    {
        $secret = (string) (((array) $connector->credentials)['signing_secret'] ?? '');
        if ($secret === '' || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $secret), $header);
    }

    /** True when no filter is set, or the sender is that address / is on that domain (a subdomain counts). */
    public static function senderAllowed(DataConnector $connector, string $from): bool
    {
        $filter = strtolower(trim((string) $connector->external_account_id));
        if ($filter === '') {
            return true;
        }
        $address = strtolower(preg_match('/<([^>]+)>/', $from, $m) ? $m[1] : trim($from));
        if (! str_contains($address, '@')) {
            return false;
        }
        if (str_contains($filter, '@')) {
            return $address === $filter;
        }
        $domain = substr($address, strrpos($address, '@') + 1);

        return $domain === $filter || str_ends_with($domain, '.' . $filter);
    }

    /**
     * @param  array<string, mixed>  $payload  {message_id?, from, subject, text?, html?, date?, web_url?}
     * @return 'stored'|'ignored'
     */
    public static function ingest(DataConnector $connector, array $payload, IngestionService $ingestion): string
    {
        $from = trim((string) ($payload['from'] ?? ''));
        $subject = trim(ConnectorText::fromHtml((string) ($payload['subject'] ?? ''), 300));
        $text = trim((string) ($payload['text'] ?? ''));
        if (mb_strlen($text) < 40 && isset($payload['html']) && is_string($payload['html'])) {
            $text = ConnectorText::fromHtml($payload['html']);
        } else {
            $text = ConnectorText::fromHtml($text);   // a plain-text part is still stripped of any markup it carries
        }
        // The same minimum as every connector post, measured on the message body itself (the From / Subject lines added below must not make a stub qualify).
        if ($from === '' || $subject === '' || mb_strlen($text) < WhatsAppInbound::MESSAGE_MIN_CHARS || ! self::senderAllowed($connector, $from)) {
            return 'ignored';
        }

        $date = ConnectorText::isoDate($payload['date'] ?? null) ?? now()->toIso8601String();
        $messageId = trim((string) ($payload['message_id'] ?? ''));
        $id = $messageId !== '' ? 'm:' . hash('sha256', $messageId) : 'd:' . hash('sha256', $from . "\n" . $subject . "\n" . $date . "\n" . $text);
        $webUrl = trim((string) ($payload['web_url'] ?? ''));
        $base = filter_var($webUrl, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $webUrl) ? $webUrl : (string) ($connector->url ?: url('/'));
        $item = new SocialConnectorContent(
            $id,
            $base . (str_contains($base, '?') ? '&' : '?') . 'm=' . substr(hash('sha256', $id), 0, 16),
            mb_substr($subject, 0, 191),
            'From: ' . mb_substr($from, 0, 200) . "\nSubject: " . $subject . "\n\n" . $text,
            $date,
            'discovery',
        );
        // No sync owns a webhook delivery: the stored message is analysed by the next sync of this connector.
        $source = $ingestion->ingestSocialContent($connector, new DataConnectorSync(), $item, $connector->created_by ? (int) $connector->created_by : null);

        return $source ? 'stored' : 'ignored';
    }
}
