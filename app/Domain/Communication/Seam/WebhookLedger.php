<?php

namespace App\Domain\Communication\Seam;

use App\Domain\Communication\Store\Ledger;
use App\Services\Whatsapp\TenantWhatsappCloud;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Meta's later word about a WhatsApp message (CONTRACT.md section 9, last paragraph). The send call only tells us Meta TOOK the message; whether it reached the phone and was opened
 * arrives afterwards in a signed status report, which `WhatsappWebhook` has already verified (signature, and that the phone number belongs to this organisation) before it calls this.
 *
 * The report moves the ledger row that carries that message id, and only FORWARD: `delivered` then `read`, or `failed`. Meta retries reports for days and sends them out of order and
 * twice, so every rule that makes that harmless is the ledger's, not this class's: the state machine refuses a move to a state of the same or a lower rank, and the event key
 * `<message id>:<status>` is UNIQUE per message, so a repeated report writes nothing. The channel and the organisation are part of the lookup, so a report can never touch another
 * organisation's message or an e-mail that happens to share an id.
 *
 * It never throws and never changes what the webhook answers Meta: a failure here is logged and the webhook carries on exactly as it did before this class existed.
 */
final class WebhookLedger
{
    /**
     * @param  array<string, mixed>  $status  one Meta status object (`id`, `status`, `timestamp`, `errors`)
     * @return int how many ledger rows moved (0 or 1)
     */
    public static function apply(int $tenant, array $status, ?Ledger $ledger = null): int
    {
        try {
            $messageId = (string) ($status['id'] ?? '');
            $state = strtolower((string) ($status['status'] ?? ''));

            // `sent` only repeats what the send call already told us
            if ($messageId === '' || ! in_array($state, ['delivered', 'read', 'failed'], true) || ! Ledger::ready()) {
                return 0;
            }

            $row = DB::table(Ledger::MESSAGE)
                ->where('sub_institute_id', $tenant)->where('channel', 'whatsapp')->where('provider_message_id', $messageId)
                ->first(['id', 'delivered_at']);

            if ($row === null) {
                return 0;
            }

            $at = isset($status['timestamp']) && ctype_digit((string) $status['timestamp']) ? gmdate('Y-m-d H:i:s', (int) $status['timestamp']) : Ledger::nowUtc();
            $detail = null;
            $patch = [];

            if ($state === 'delivered') {
                $patch = ['delivered_at' => $at];
            } elseif ($state === 'read') {
                // a "read" may arrive without its "delivered": a read message was, by definition, delivered
                $patch = ['read_at' => $at] + ($row->delivered_at === null ? ['delivered_at' => $at] : []);
            } else {
                $first = (array) ($status['errors'][0] ?? []);
                $detail = Redact::text(TenantWhatsappCloud::explain($first['code'] ?? null, (string) ($first['message'] ?? $first['title'] ?? 'Meta reported the message as failed.')), 400);
                $patch = ['reason_code' => 'provider_failed', 'reason' => $detail];
            }

            return ($ledger ?? new Ledger())->move((int) $row->id, $state, 'webhook', $patch, $messageId . ':' . $state, $detail) ? 1 : 0;
        } catch (Throwable $e) {
            Log::warning('communication.webhook.ledger_failed', ['error' => class_basename($e)]);

            return 0;
        }
    }
}
