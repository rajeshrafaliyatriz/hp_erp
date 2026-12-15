<?php

namespace App\Domain\Communication\Driver;

/**
 * One message, ready to hand to a driver: the account the resolver chose, who it is for (the address as the channel needs it: an e-mail address, or an E.164 number), and the
 * words, already rendered. `module` is the MAILBOX module (ModuleMap), used only so a mailer is stamped the way MailSender stamps it. `tenantId` is the organisation the message
 * belongs to: a driver must refuse an account that belongs to neither that organisation nor its group.
 */
final class DriverMessage
{
    public function __construct(
        public readonly int $tenantId,
        public readonly string $accountKey,
        public readonly string $channel,
        public readonly string $to,
        public readonly ?string $toName,
        public readonly ?string $subject,
        public readonly string $body,
        public readonly string $module = 'default',
        public readonly ?int $parentTenantId = null,
    ) {
    }

    /** May this message use an account that belongs to organisation `$owner`? Its own organisation, or its group when the group's account was offered. */
    public function mayUseAccountOf(int $owner): bool
    {
        return $owner === $this->tenantId || ($this->parentTenantId !== null && $owner === $this->parentTenantId);
    }
}
