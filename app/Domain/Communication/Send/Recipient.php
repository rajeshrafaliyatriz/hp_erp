<?php

namespace App\Domain\Communication\Send;

/**
 * Who a message is for: a person with an account (`userId`: their e-mail, mobile number and name are read from their record, in the message's own organisation only), or an address
 * or number given directly (`email`, `phone`). Values given directly win over the record. A person of ANOTHER organisation has no contact details here, so nothing reaches them.
 */
final class Recipient
{
    public function __construct(
        public readonly ?int $userId = null,
        public readonly ?string $email = null,
        public readonly ?string $phone = null,
        public readonly ?string $name = null,
    ) {
    }
}
