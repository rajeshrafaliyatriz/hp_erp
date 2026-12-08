<?php

namespace App\Services\Competency;

/**
 * A refusal found INSIDE the promote transaction (the approval gate, a role that vanished): it unwinds everything written so far, then RoleSkillPromoter answers with it. Never leaves the service.
 */
final class PromoteRefusal extends \RuntimeException
{
    /**
     * @param  array<string, mixed>  $body
     */
    public function __construct(public readonly int $status, public readonly array $body)
    {
        parent::__construct((string) ($body['message'] ?? 'Refused.'));
    }
}
