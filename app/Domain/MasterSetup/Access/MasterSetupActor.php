<?php

namespace App\Domain\MasterSetup\Access;

/**
 * Who is asking, built from the TOKEN'S OWNER and from nothing the caller typed: the organisation is the one written on the account, never a header or an input. An account with no
 * organisation (a platform owner acting "as nobody", a half-made login) has no actor at all, so it can read and change nothing here.
 */
final readonly class MasterSetupActor
{
    public function __construct(
        public int $userId,
        public int $orgId,
        public ?int $profileId,
        public ?string $roleKey,
    ) {
    }
}
