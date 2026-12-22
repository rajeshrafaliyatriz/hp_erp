<?php

namespace App\Domain\Communication\Seam;

/**
 * "This send is being made by Communicator" (CONTRACT.md sections 7 and 8).
 *
 * The seam under the existing senders (MailSeam, GatewayGuard) writes a ledger row for every mail, SMS and WhatsApp message that passes. A message made by Communicator already HAS
 * its row (opened first, with its own idempotency key, so a repeat is harmless), so a second legacy row would count the same message twice. Inside run() the seam stands back from
 * RECORDING, and only from recording: it still decides, so the safety floor and a sandbox organisation hold the message even if something upstream got it wrong. That is the point of
 * having the floor in two places.
 *
 * A depth counter, not a flag, so a send made inside a send (a driver that calls another) cannot switch the seam back on early.
 */
final class SendContext
{
    private static int $depth = 0;

    public static function active(): bool
    {
        return self::$depth > 0;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $send
     * @return T
     */
    public static function run(callable $send): mixed
    {
        self::$depth++;

        try {
            return $send();
        } finally {
            self::$depth--;
        }
    }

    /** For tests. */
    public static function reset(): void
    {
        self::$depth = 0;
    }
}
