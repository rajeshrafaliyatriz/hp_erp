<?php

namespace App\Domain\Communication\Seam;

use App\Domain\Communication\Core\Allowlist;
use App\Domain\Communication\Core\Phone;
use App\Domain\Communication\Store\Ledger;
use App\Domain\Communication\Store\Settings;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The same seam as MailSeam, for the two gateways that are called directly rather than through Laravel's Mailer: `TenantSmsGateway::dispatch` and
 * `TenantWhatsappCloud::send` (CONTRACT.md section 7). One call before the send decides and records; one call after records what the provider said.
 *
 * Same order of work as the mail seam: DECIDE first (enforcing floor or sandbox organisation and a recipient not on the allowlist = held), then record, and a failure
 * to record can never change the decision. If this class itself fails while the floor is enforcing it answers "held" (fail closed).
 *
 * "accepted" is the gateway's own word that it took the request: no SMS gateway here reports delivery, and Meta's delivered/read arrive later through the signed
 * webhook, which moves the same row by its message id. Nothing here claims more.
 */
final class GatewayGuard
{
    public function __construct(private readonly Ledger $ledger = new Ledger())
    {
    }

    /** @return array{held: bool, sentence: string, row: ?int} */
    public function before(string $channel, int $tenantId, string $to, string $accountKey): array
    {
        try {
            return $this->decide($channel, $tenantId, $to, $accountKey);
        } catch (Throwable $e) {
            Log::warning('communication.gateway.guard_failed', ['error' => class_basename($e)]);

            try {
                $closed = Settings::floor()['state'] === 'enforce';
            } catch (Throwable) {
                $closed = false;
            }

            return ['held' => $closed, 'sentence' => $closed ? 'Held by the safety floor: it could not be checked.' : '', 'row' => null];
        }
    }

    public function after(?int $row, int $tenantId, string $accountKey, bool $accepted, ?string $providerMessageId, ?string $error): void
    {
        if (SendContext::active()) {
            return;   // Communicator records the outcome and the account's health itself
        }

        try {
            if (! Ledger::ready()) {
                return;
            }

            if ($row !== null) {
                if ($accepted) {
                    $this->ledger->move($row, 'accepted', 'seam', ['provider_message_id' => $providerMessageId === null ? null : mb_substr($providerMessageId, 0, 191), 'sent_at' => Ledger::nowUtc()], null, 'The provider accepted it.');
                } else {
                    $this->ledger->move($row, 'failed', 'seam', ['reason_code' => 'provider_rejected', 'reason' => Redact::text($error ?? 'The provider did not accept it.')], null, Redact::text($error, 500));
                }
            }

            $this->ledger->health($tenantId, $accountKey, $accepted, $accepted ? null : Redact::text($error));
        } catch (Throwable $e) {
            Log::warning('communication.gateway.record_failed', ['error' => class_basename($e)]);
        }
    }

    /** @return array{held: bool, sentence: string, row: ?int} */
    private function decide(string $channel, int $tenantId, string $to, string $accountKey): array
    {
        $floor = Settings::floor();
        $mode = $tenantId > 0 ? Settings::mode($tenantId) : 'observe';
        $allow = Settings::allowlist();
        $allowed = Allowlist::allows($channel, $to, $allow['emails'], $allow['phones']);

        $hold = null;
        if (! $allowed) {
            if ($mode === 'sandbox') {
                $hold = 'sandbox_not_allowlisted';
            } elseif ($floor['state'] === 'enforce') {
                $hold = 'floor_held';
            }
        }
        $wouldHold = ! $allowed && $hold === null && $floor['state'] === 'shadow';

        $reason = match (true) {
            $hold === 'sandbox_not_allowlisted' => 'Held: this organisation is in sandbox mode and this recipient is not on the test list.',
            $hold === 'floor_held' => 'Held by the safety floor: this server only sends to the test recipients.',
            $wouldHold => 'The safety floor is only watching on this server: it would have held this message.',
            default => null,
        };

        // A message made by Communicator already has its own ledger row: the decision above still stands (the floor is a second line of defence), but no second legacy row is written.
        if (SendContext::active()) {
            return ['held' => $hold !== null, 'sentence' => (string) $reason, 'row' => null];
        }

        $row = null;

        try {
            if (Ledger::ready()) {
                $held = $hold !== null;
                $opened = $this->ledger->open([
                    'sub_institute_id' => $tenantId,
                    'idempotency_key' => sha1('legacy|' . Str::uuid()),
                    'source' => 'legacy',
                    'type_key' => 'legacy.' . $channel,
                    'channel' => $channel,
                    'account_key' => $accountKey,
                    'to_address' => mb_substr(Phone::normalise($to) ?? $to, 0, 191),
                    'state' => $held ? 'not_sent' : 'sending',
                    'reason_code' => $held ? $hold : ($wouldHold ? 'floor_shadow' : null),
                    'reason' => $reason,
                    'why' => json_encode(['floor' => $floor['state'], 'mode' => $mode]),
                    'attempt' => $held ? 0 : 1,
                ]);
                $this->ledger->event($opened['id'], $tenantId, ($held ? 'not_sent' : 'sending') . ':seam', $held ? 'not_sent' : 'sending', 'seam', $reason);
                $row = $held ? null : $opened['id'];
            }
        } catch (Throwable $e) {
            Log::warning('communication.gateway.record_failed', ['error' => class_basename($e)]);
        }

        return ['held' => $hold !== null, 'sentence' => (string) $reason, 'row' => $row];
    }
}
