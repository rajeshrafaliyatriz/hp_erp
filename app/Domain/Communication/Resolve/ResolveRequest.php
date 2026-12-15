<?php

namespace App\Domain\Communication\Resolve;

/**
 * One question for the resolver: may THIS message go to THIS recipient on THIS channel, and through which account?
 *
 * `recipientAddress` is what the channel needs (an e-mail address, a phone number as written); `recipientUserId` is set when the recipient is a person with an account
 * (in-app notices need one, and a person's own switches are only read for one). `actorUserId` is the person who asked for the send, null for a send the system started.
 *
 * `consentOk` is the answer the glue already got from ConsentGate (true when the recipient is not a CRM person or consent is on file), so the resolver stays free of the
 * database. `compliance` says what the template has ready: `['dlt' => bool|null, 'whatsapp_approved' => bool|null]`; null means the question does not apply to the channel.
 */
final class ResolveRequest
{
    /** @param  array{dlt?: bool|null, whatsapp_approved?: bool|null}  $compliance */
    public function __construct(
        public readonly string $typeKey,
        public readonly string $channel,
        public readonly string $recipientAddress,
        public readonly ?int $recipientUserId,
        public readonly ?int $actorUserId,
        public readonly string $module,
        public readonly ?string $requestedAccountKey,
        public readonly bool $consentOk = true,
        public readonly array $compliance = [],
    ) {
    }
}
