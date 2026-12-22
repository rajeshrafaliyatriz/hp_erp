<?php

namespace App\Domain\Communication\Core;

use InvalidArgumentException;

/**
 * The life of one message, and the only place that says which state may follow which (Docs/platform-services/communication/CONTRACT.md section 4).
 *
 * A message may only move to a state of HIGHER rank. That one rule is what makes out-of-order provider callbacks harmless: a "delivered" that arrives after a
 * "read" is simply refused, and a duplicated callback is refused too (same state), so the ledger never walks backwards and never counts twice.
 *
 * The exceptions are written down here, not scattered:
 *   sending -> waiting   a retry after an error the provider said was temporary, by the dispatcher, and only while attempts remain;
 *   unknown -> anything the provider can say later (the provider answers late, by itself or through its signed webhook);
 *   -> not_sent          only from waiting or sending: a message that never left;
 *   a person's Retry     is NOT a move: it is a new attempt on a message that never reached the provider (see retryable()).
 *
 * `unknown` is the honest state for "we handed it over and then lost the answer" (a timeout, a crash): sending it again could mean a person gets it twice, so
 * it is never retried blindly and a person is offered a check instead.
 */
final class MessageState
{
    public const WAITING = 'waiting';

    public const SENDING = 'sending';

    public const ACCEPTED = 'accepted';

    public const DELIVERED = 'delivered';

    public const READ = 'read';

    public const FAILED = 'failed';

    public const BOUNCED = 'bounced';

    public const NOT_SENT = 'not_sent';

    public const UNKNOWN = 'unknown';

    /** @var list<string> */
    public const ALL = [
        self::WAITING, self::SENDING, self::ACCEPTED, self::DELIVERED, self::READ,
        self::FAILED, self::BOUNCED, self::NOT_SENT, self::UNKNOWN,
    ];

    /** How many times the dispatcher takes one message before it gives up (the first try plus three retries). */
    public const MAX_ATTEMPTS = 4;

    private const RANK = [
        self::WAITING => 10,
        self::SENDING => 20,
        self::UNKNOWN => 25,
        self::ACCEPTED => 30,
        self::DELIVERED => 40,
        self::READ => 50,
        self::FAILED => 90,
        self::BOUNCED => 90,
        self::NOT_SENT => 95,
    ];

    public static function rank(string $state): int
    {
        if (! isset(self::RANK[$state])) {
            throw new InvalidArgumentException("Unknown message state: {$state}");
        }

        return self::RANK[$state];
    }

    /** Nothing leaves these. A person's Retry starts a new attempt instead (retryable()). */
    public static function isTerminal(string $state): bool
    {
        self::rank($state);

        return in_array($state, [self::FAILED, self::BOUNCED, self::NOT_SENT], true);
    }

    /**
     * May a message in `$from` move to `$to`, done by `$by` (seam, dispatcher, provider, webhook, reaper, person)?
     * `$attempt` is how many times the dispatcher has already taken it.
     */
    public static function canMove(string $from, string $to, string $by, int $attempt = 0): bool
    {
        self::rank($from);
        self::rank($to);

        if ($from === $to || self::isTerminal($from)) {
            return false;
        }

        // A retry after a temporary error: the dispatcher only, and only while attempts remain.
        if ($from === self::SENDING && $to === self::WAITING) {
            return $by === 'dispatcher' && $attempt < self::MAX_ATTEMPTS;
        }

        // "Not sent" means it never left, so it can only be said of a message that had not been handed over.
        if ($to === self::NOT_SENT) {
            return in_array($from, [self::WAITING, self::SENDING], true);
        }

        // The provider answers late: an unknown outcome may still become any outcome the provider reports.
        if ($from === self::UNKNOWN) {
            return in_array($to, [self::ACCEPTED, self::DELIVERED, self::READ, self::FAILED, self::BOUNCED], true)
                && in_array($by, ['provider', 'webhook'], true);
        }

        return self::rank($to) > self::rank($from);
    }

    /**
     * May a person press Retry? Only for a message that was refused or failed BEFORE the provider took it. Never for `unknown`
     * (it may already be on its way) and never for anything the provider accepted.
     */
    public static function retryable(string $state, bool $reachedProvider): bool
    {
        self::rank($state);

        return ! $reachedProvider && in_array($state, [self::FAILED, self::NOT_SENT], true);
    }

    /** True when the right action is "check with the provider", not "send again". */
    public static function needsCheck(string $state): bool
    {
        self::rank($state);

        return $state === self::UNKNOWN;
    }
}
