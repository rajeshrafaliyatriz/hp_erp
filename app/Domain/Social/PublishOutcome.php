<?php

namespace App\Domain\Social;

/**
 * The answer to one call that changes something on a platform.
 *  ok           done; `id` is the new object.
 *  refused      certainly not done; a person has to fix something.
 *  rate_limited certainly not done; try again later.
 *  unknown      it may or may not have happened. NEVER repeat the call on this answer.
 */
final class PublishOutcome
{
    private function __construct(
        public readonly string $kind,
        public readonly ?string $id = null,
        public readonly ?string $message = null,
        public readonly bool $tokenExpired = false,
    ) {
    }

    public static function ok(string $id): self
    {
        return new self('ok', $id);
    }

    public static function refused(string $message, bool $tokenExpired = false): self
    {
        return new self('refused', null, $message, $tokenExpired);
    }

    public static function rateLimited(string $message = 'Meta rate limit reached.'): self
    {
        return new self('rate_limited', null, $message);
    }

    public static function unknown(string $message = 'Meta did not give a clear answer.'): self
    {
        return new self('unknown', null, $message);
    }
}
