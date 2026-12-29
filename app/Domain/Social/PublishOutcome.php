<?php

namespace App\Domain\Social;

/**
 * The answer to one call that changes something on a platform (Meta, LinkedIn or YouTube).
 *  ok           done; `id` is the new object.
 *  refused      certainly not done; a person has to fix something.
 *  rate_limited certainly not done; try again later (`retryAfterMinutes` when the platform's own rule says how long).
 *  unknown      it may or may not have happened. NEVER repeat the call on this answer.
 *
 * `code` is the plain word the screens act on (g2g_social_post_targets.error_code). It is only ever one of the constants below.
 */
final class PublishOutcome
{
    /** The publish permission ended or was taken away: an administrator renews it on the Connectors screen. */
    public const TOKEN_EXPIRED = 'token_expired';

    /** The app, or the person who enabled publishing, may not post to this account. */
    public const PERMISSION = 'permission';

    /** Publishing was never switched on for this account, or the connector changed since the post was approved. */
    public const NOT_ENABLED = 'not_enabled';

    /** The platform refused, or could not process, the image or the video. */
    public const MEDIA_REJECTED = 'media_rejected';

    /** The platform refused the words: policy, a duplicate, too long. */
    public const CONTENT_REJECTED = 'content_rejected';

    /** The platform's limit was reached and the attempts ran out. */
    public const RATE_LIMITED = 'rate_limited';

    /** The outcome is not known: a person looks at the account. */
    public const INTERRUPTED = 'interrupted';

    public const OTHER = 'other';

    private function __construct(
        public readonly string $kind,
        public readonly ?string $id = null,
        public readonly ?string $message = null,
        public readonly bool $tokenExpired = false,
        public readonly ?string $code = null,
        public readonly ?int $retryAfterMinutes = null,
    ) {
    }

    public static function ok(string $id): self
    {
        return new self('ok', $id);
    }

    public static function refused(string $message, bool $tokenExpired = false, ?string $code = null): self
    {
        return new self('refused', null, $message, $tokenExpired, $code ?? ($tokenExpired ? self::TOKEN_EXPIRED : self::OTHER));
    }

    public static function rateLimited(?string $message = null, ?int $retryAfterMinutes = null): self
    {
        return new self('rate_limited', null, $message ?? 'Meta rate limit reached.', false, self::RATE_LIMITED, $retryAfterMinutes);
    }

    public static function unknown(string $message = 'Meta did not give a clear answer.'): self
    {
        return new self('unknown', null, $message, false, self::INTERRUPTED);
    }
}
