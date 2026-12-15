<?php

namespace App\Domain\Communication\Driver;

use App\Domain\Communication\Seam\Redact;
use App\Domain\Communication\Seam\SendContext;
use App\Services\Sms\TenantSmsGateway;

/**
 * SMS through an organisation's own gateway (`sms:<organisation id>`), by the existing `TenantSmsGateway` (so the gateway's own refusal detection and the safety floor apply).
 *
 * "Accepted" is the gateway's reply: no gateway here reports delivery, so an SMS row never goes beyond `accepted`. A reply that never came (a timeout) is `unknown`: the gateway
 * may have sent the text, and sending it again could put two on somebody's phone.
 */
final class SmsDriver implements Driver
{
    public function __construct(private readonly ?TenantSmsGateway $gateway = null)
    {
    }

    public function send(DriverMessage $message): DriverResult
    {
        if (preg_match('/^sms:(\d+)$/', $message->accountKey, $found) !== 1 || ! $message->mayUseAccountOf((int) $found[1])) {
            return DriverResult::failed('That SMS gateway is not available to this organisation.');
        }

        $service = $this->gateway ?? new TenantSmsGateway();
        $gateway = $service->resolve((int) $found[1]);

        if ($gateway === null) {
            return DriverResult::failed('This organisation has no SMS gateway set up.');
        }

        // The gateways here are written for the ten-digit mobile number that people are stored with; any other number goes out with its country code.
        $number = str_starts_with($message->to, '+91') ? substr($message->to, 3) : ltrim($message->to, '+');

        [$status, $error] = SendContext::run(static fn () => $service->dispatch($gateway, $number, $message->body));

        if ($status === 'sent') {
            return DriverResult::accepted();
        }

        $error = (string) $error;

        if (str_starts_with($error, 'Held')) {
            return DriverResult::held($error);
        }

        if (preg_match('/timed? ?out|timeout|cURL error 28/i', $error) === 1) {
            return DriverResult::unknown('The SMS gateway stopped answering, so we cannot tell whether it sent the text. Check with the gateway before sending it again.');
        }

        return DriverResult::failed('The SMS gateway did not take the message: ' . (Redact::text($error, 200) ?? 'no reason was given') . '.', preg_match('/HTTP 5\d\d|could not resolve|connection/i', $error) === 1);
    }
}
