<?php

namespace App\Http\Controllers\Api\Signals;

use App\Domain\Signals\Connectors\NewsletterInbound;
use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Ingestion\IngestionService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Inbound newsletter email, one address per connector (/api/signals/webhooks/newsletter/{connector id}/{token}). PUBLIC and session-less: authenticated only by the
 * connector's own secrets (the unguessable token in the address and the HMAC signature of the body). An unknown connector, a disconnected one, a wrong token, a bad
 * signature and an oversized body all answer the same 403, so nothing is revealed. The organisation is the connector's own; nothing in the request can choose another.
 */
class NewsletterWebhookController extends Controller
{
    public function receive(Request $request, int $id, string $token, IngestionService $ingestion): Response
    {
        $connector = DataConnector::where('type', 'newsletter_inbound')->find($id);
        $body = (string) $request->getContent();
        if (! $connector || $connector->connection_status !== 'connected' || ! $connector->sync_enabled
            || strlen($body) > NewsletterInbound::MAX_BODY_BYTES
            || ! NewsletterInbound::tokenMatches($connector, $token)
            || ! NewsletterInbound::signatureValid($connector, $body, (string) $request->header('X-G2G-Signature', ''))) {
            return response('Forbidden', 403)->header('Content-Type', 'text/plain');
        }
        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            return response('Unprocessable', 422)->header('Content-Type', 'text/plain');
        }

        try {
            $result = NewsletterInbound::ingest($connector, $payload, $ingestion);
        } catch (\Throwable $e) {
            Log::warning('signals.newsletter_webhook_failed', ['tenant' => $connector->sub_institute_id, 'connector' => $connector->id, 'exception' => get_class($e)]);

            return response('Error', 500)->header('Content-Type', 'text/plain');   // the sender may retry
        }
        Log::info('signals.newsletter_webhook', ['tenant' => $connector->sub_institute_id, 'connector' => $connector->id, 'result' => $result]);

        return response($result === 'stored' ? 'OK' : 'Ignored', 200)->header('Content-Type', 'text/plain');
    }
}
