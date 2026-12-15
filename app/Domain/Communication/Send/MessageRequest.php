<?php

namespace App\Domain\Communication\Send;

/**
 * One request to send one kind of message to one or more people (CONTRACT.md section 8).
 *
 * `callerKey` is the caller's own name for THIS send and is what makes it exactly-once: the same callerKey, channel and recipient always meet the same row, so a double click, a retry or
 * a re-queued workflow step cannot send twice. Pick one that is stable for the real-world fact ("review-reminder:2026-12:person-17"), not one made from the clock.
 * `module` is the MESSAGE module (hrms, talent, lms, competency, task, crm, organization). `inline` true sends now when nothing says to wait; false leaves it for the delivery clock.
 */
final class MessageRequest
{
    /**
     * @param  list<Recipient>  $recipients
     * @param  array<string, mixed>  $variables
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly string $typeKey,
        public readonly string $module,
        public readonly array $recipients,
        public readonly array $variables,
        public readonly string $callerKey,
        public readonly ?int $actorUserId = null,
        public readonly ?string $requestedAccountKey = null,
        public readonly bool $inline = true,
        public readonly string $locale = 'en',
    ) {
    }
}
