<?php

namespace App\Domain\Signals\Connectors;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Ingestion\DataConnectorSync;
use App\Domain\Signals\Ingestion\IngestionService;

/**
 * Receives Meta's WhatsApp Cloud API webhook for ONE connector. Security rests on two secrets that belong to that connector and are never returned
 * by any API after the verify token is first shown: the verify token (GET handshake) and the Meta app secret (HMAC of every POST body).
 */
final class WhatsAppInbound
{
    public const MESSAGE_MIN_CHARS = 40;

    public static function webhookUrl(DataConnector $connector): string
    {
        return url('/api/signals/webhooks/whatsapp/' . (int) $connector->id);
    }

    public static function verifyTokenMatches(DataConnector $connector, string $given): bool
    {
        $stored = (string) (((array) $connector->credentials)['verify_token'] ?? '');

        return $stored !== '' && $given !== '' && hash_equals($stored, $given);
    }

    /** X-Hub-Signature-256 is "sha256=" . HMAC-SHA256(raw body, app secret). */
    public static function signatureValid(DataConnector $connector, string $rawBody, string $header): bool
    {
        $secret = (string) (((array) $connector->credentials)['app_secret'] ?? '');
        if ($secret === '' || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $secret), $header);
    }

    /**
     * Stores the inbound TEXT messages of a verified payload for this connector's phone number. Anything else (statuses, media, other numbers) is ignored.
     * The signal rules are unchanged: a message shorter than MESSAGE_MIN_CHARS is not stored (same minimum as every connector post), and one already stored
     * (same WhatsApp message id) is skipped.
     *
     * @return array{stored: int, ignored: int}
     */
    public static function ingest(DataConnector $connector, array $payload, IngestionService $ingestion): array
    {
        $phoneNumberId = trim((string) $connector->external_account_id);
        $stored = 0;
        $ignored = 0;
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                if ((string) ($value['metadata']['phone_number_id'] ?? '') !== $phoneNumberId) {
                    $ignored += count((array) ($value['messages'] ?? []));
                    continue;
                }
                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $id = is_array($message) ? ($message['id'] ?? null) : null;
                    $body = is_array($message) && ($message['type'] ?? null) === 'text' ? trim((string) ($message['text']['body'] ?? '')) : '';
                    if (! is_string($id) || $id === '' || $body === '') {
                        $ignored++;
                        continue;
                    }
                    $timestamp = $message['timestamp'] ?? null;
                    // A message has no permalink. The connector's own wa.me link plus a short message reference gives each one a distinct, valid http(s) address.
                    $base = (string) ($connector->url ?: 'https://wa.me/');
                    $item = new SocialConnectorContent(
                        $id,
                        $base . (str_contains($base, '?') ? '&' : '?') . 'm=' . substr(hash('sha256', $id), 0, 16),
                        mb_substr('WhatsApp message: ' . $body, 0, 191),
                        $body,
                        is_numeric($timestamp) ? now()->setTimestamp((int) $timestamp)->toIso8601String() : now()->toIso8601String(),
                        'comments',
                    );
                    // No sync run owns a webhook delivery (an unsaved row has no id), so the stored message is analysed by the next sync of this connector.
                    $source = $ingestion->ingestSocialContent($connector, new DataConnectorSync(), $item, $connector->created_by ? (int) $connector->created_by : null);
                    $source ? $stored++ : $ignored++;
                }
            }
        }

        return ['stored' => $stored, 'ignored' => $ignored];
    }
}
