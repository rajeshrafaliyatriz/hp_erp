<?php

namespace App\Domain\Communication\Driver;

/**
 * What a driver can honestly say after one attempt (CONTRACT.md section 4): the provider TOOK it, it did not, we cannot tell, or the safety floor held it at the last moment.
 *
 *  - accepted  the provider's own word that it took the message (a mail server's 250, a gateway's reply, Meta's message id). Never "delivered".
 *  - failed    the provider did not take it. `retryable` says whether trying again can help (a connection that dropped, a 5xx from the gateway) or not (a bad login, a refused number).
 *  - unknown   the request was made and the answer was lost (a timeout). Sending again could put the message in front of a person twice, so it is NEVER retried blindly.
 *  - held      nothing was sent: the floor or a sandbox organisation stopped it between the decision and the send.
 */
final class DriverResult
{
    public const ACCEPTED = 'accepted';

    public const FAILED = 'failed';

    public const UNKNOWN = 'unknown';

    public const HELD = 'held';

    private function __construct(
        public readonly string $outcome,
        public readonly ?string $providerMessageId,
        public readonly string $sentence,
        public readonly bool $retryable,
    ) {
    }

    public static function accepted(?string $providerMessageId = null): self
    {
        return new self(self::ACCEPTED, $providerMessageId, 'The provider accepted it.', false);
    }

    public static function failed(string $sentence, bool $retryable = false): self
    {
        return new self(self::FAILED, null, $sentence, $retryable);
    }

    public static function unknown(string $sentence): self
    {
        return new self(self::UNKNOWN, null, $sentence, false);
    }

    public static function held(string $sentence): self
    {
        return new self(self::HELD, null, $sentence, false);
    }
}
