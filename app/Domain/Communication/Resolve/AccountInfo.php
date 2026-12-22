<?php

namespace App\Domain\Communication\Resolve;

/**
 * One account messages can leave through, as the resolver sees it (CONTRACT.md sections 3.2 and 5). No credential is ever in here: the resolver chooses an account by
 * its key and the state it is in, and the sender looks the secrets up itself.
 *
 * `ownerKind` is `organisation`, `module` or `person`; `ownerRef` is the organisation id, the module name (`hrms`, `lms` ...) or the person's user id as text.
 * `state` is `connected`, `needs_attention`, `needs_reconnect` or `disabled`: only `connected` can send.
 */
final class AccountInfo
{
    public const CONNECTED = 'connected';

    public function __construct(
        public readonly string $key,
        public readonly string $channel,
        public readonly string $driver,
        public readonly string $ownerKind,
        public readonly string $ownerRef,
        public readonly string $label,
        public readonly string $state,
        public readonly bool $isOrganisationDefault = false,
        public readonly bool $isParentDefault = false,
        public readonly ?int $ownerUserId = null,
    ) {
    }

    public function isReady(): bool
    {
        return $this->state === self::CONNECTED;
    }
}
