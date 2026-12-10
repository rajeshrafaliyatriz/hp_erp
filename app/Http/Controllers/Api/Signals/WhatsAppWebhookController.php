<?php

namespace App\Http\Controllers\Api\Signals;

use App\Domain\Signals\Connectors\WhatsAppInbound;
use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Ingestion\IngestionService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Meta's WhatsApp Cloud API webhook, one address per connector (/api/signals/webhooks/whatsapp/{connector id}). PUBLIC and session-less: it is
 * authenticated only by the secrets stored on that connector (the verify token for Meta's GET handshake, the HMAC signature of every POST body made with
 * the Meta app secret). An unknown connector, a disconnected one, a wrong token and a bad signature all answer the same 403, so nothing is revealed.
 * The tenant is the connector's own; nothing in the request can choose another.
 */
class WhatsAppWebhookController extends Controller
{
    private const MAX_BODY_BYTES = 1048576;

    /** Meta's subscription handshake. PHP turns "hub.mode" into "hub_mode", so both spellings are read. */
    public function verify(Request $request, int $id): Response
    {
        $connector = $this->connector($id);
        $mode = (string) ($request->query('hub_mode') ?? $request->query('hub.mode') ?? '');
        $token = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token') ?? '');
        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge') ?? '');

        if (! $connector || $mode !== 'subscribe' || ! WhatsAppInbound::verifyTokenMatches($connector, $token) || preg_match('/^[A-Za-z0-9._~-]{1,200}$/', $challenge) !== 1) {
            return response('Forbidden', 403)->header('Content-Type', 'text/plain');
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request, int $id, IngestionService $ingestion): Response
    {
        $connector = $this->connector($id);
        $body = (string) $request->getContent();
        if (! $connector || strlen($body) > self::MAX_BODY_BYTES
            || ! WhatsAppInbound::signatureValid($connector, $body, (string) $request->header('X-Hub-Signature-256', ''))) {
            return response('Forbidden', 403)->header('Content-Type', 'text/plain');
        }
        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            return response('OK', 200)->header('Content-Type', 'text/plain');   // signed but not ours to read: acknowledge so Meta does not retry
        }

        try {
            $result = WhatsAppInbound::ingest($connector, $payload, $ingestion);
        } catch (\Throwable $e) {
            Log::warning('signals.whatsapp_webhook_failed', ['tenant' => $connector->sub_institute_id, 'connector' => $connector->id, 'exception' => get_class($e)]);

            return response('Error', 500)->header('Content-Type', 'text/plain');   // Meta retries a non-200 later
        }
        Log::info('signals.whatsapp_webhook', ['tenant' => $connector->sub_institute_id, 'connector' => $connector->id] + $result);

        return response('OK', 200)->header('Content-Type', 'text/plain');
    }

    private function connector(int $id): ?DataConnector
    {
        $connector = DataConnector::where('type', 'whatsapp_business')->find($id);

        return $connector && $connector->connection_status === 'connected' && $connector->sync_enabled ? $connector : null;
    }
}
