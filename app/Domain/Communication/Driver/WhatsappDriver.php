<?php

namespace App\Domain\Communication\Driver;

use App\Domain\Communication\Seam\Redact;
use App\Domain\Communication\Seam\SendContext;
use App\Services\Whatsapp\TenantWhatsappCloud;

/**
 * WhatsApp through an organisation's own Cloud API number (`whatsapp:<organisation id>`), by the existing `TenantWhatsappCloud`.
 *
 * "Accepted" is Meta taking the request and giving a message id. Delivered and read arrive LATER, from Meta's signed webhook, and move the same ledger row by that id: this driver
 * never claims them. A reply that never came (a timeout) is `unknown`.
 */
final class WhatsappDriver implements Driver
{
    public function __construct(private readonly ?TenantWhatsappCloud $cloud = null)
    {
    }

    public function send(DriverMessage $message): DriverResult
    {
        if (preg_match('/^whatsapp:(\d+)$/', $message->accountKey, $found) !== 1 || ! $message->mayUseAccountOf((int) $found[1])) {
            return DriverResult::failed('That WhatsApp number is not available to this organisation.');
        }

        $service = $this->cloud ?? new TenantWhatsappCloud();
        $account = $service->resolve((int) $found[1]);

        if ($account === null) {
            return DriverResult::failed('This organisation has no WhatsApp number set up.');
        }

        $outcome = SendContext::run(static fn () => $service->send($account, ltrim($message->to, '+'), $message->body));

        if (($outcome['status'] ?? '') === 'sent' && ! empty($outcome['id'])) {
            return DriverResult::accepted((string) $outcome['id']);
        }

        $error = (string) ($outcome['error'] ?? '');

        if (str_starts_with($error, 'Held')) {
            return DriverResult::held($error);
        }

        if (preg_match('/timed? ?out|timeout|cURL error 28/i', $error) === 1) {
            return DriverResult::unknown('WhatsApp stopped answering, so we cannot tell whether it took the message. Check before sending it again.');
        }

        $http = (int) ($outcome['http'] ?? 0);

        return DriverResult::failed('WhatsApp did not take the message: ' . (Redact::text($error, 200) ?? 'no reason was given') . '.', $http === 429 || $http >= 500);
    }
}
