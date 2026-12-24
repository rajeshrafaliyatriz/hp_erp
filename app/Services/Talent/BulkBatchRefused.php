<?php

namespace App\Services\Talent;

use RuntimeException;

/**
 * A bulk e-mail batch that cannot be started or carried on, with the plain sentence for the person and the HTTP status the controller answers with: 409 (it is still being sent, it
 * was used for another message, another request took it over) or 503 (its progress could not be saved, so nothing was sent). Nothing has been sent by the request that gets one of
 * these, except one that was taken over part-way through (the recipients before that point were sent; see BulkEmailBatch::save for what its record says).
 */
final class BulkBatchRefused extends RuntimeException
{
    public const RUNNING = 'This batch is still being sent. Please wait for it to finish, then check what was sent.';

    public const CHANGED = 'This batch reference was already used for a different message or a different list of candidates. Please close this window and start again.';

    public const TAKEN_OVER = 'Another request took over this batch, so this one stopped. Please check what was sent.';

    public const NOT_SAVED = 'The progress of this batch could not be saved, so nothing was sent. Please try again in a moment.';

    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    public static function running(): self
    {
        return new self(self::RUNNING, 409);
    }

    public static function changed(): self
    {
        return new self(self::CHANGED, 409);
    }

    public static function takenOver(): self
    {
        return new self(self::TAKEN_OVER, 409);
    }

    public static function notSaved(): self
    {
        return new self(self::NOT_SAVED, 503);
    }
}
