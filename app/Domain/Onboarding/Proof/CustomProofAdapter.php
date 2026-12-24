<?php

namespace App\Domain\Onboarding\Proof;

use InvalidArgumentException;

/**
 * `Proof::custom(MyProof::class)`: hands the question to a class of its own. The class must exist and implement `CustomProof`; it is refused here, at the moment the
 * catalogue is built, so a typo fails the first test that loads the catalogue instead of a person's first screen.
 */
final class CustomProofAdapter extends Proof implements BatchProof
{
    private ?CustomProof $instance = null;

    /** @param class-string<CustomProof> $class */
    public function __construct(private readonly string $class)
    {
        if (! class_exists($class) || ! is_subclass_of($class, CustomProof::class)) {
            throw new InvalidArgumentException("A custom proof must be a class that implements " . CustomProof::class . ", got '{$class}'.");
        }
    }

    public function type(): string
    {
        return 'custom';
    }

    /** The class behind it, for the integrity test and the verify command. */
    public function customClass(): string
    {
        return $this->class;
    }

    public function perUser(): bool
    {
        return $this->proof()->perUser();
    }

    public function describe(): array
    {
        return $this->proof()->describe();
    }

    public function evaluate(ProofContext $context): ProofResult
    {
        return $context->tenant <= 0 ? new ProofResult(false) : $this->proof()->evaluate($context);
    }

    /** One query for many people when the class itself can (`BatchProof`), else one person at a time. @return array<int, ProofResult> */
    public function evaluateMany(int $tenant, array $userIds): array
    {
        $proof = $this->proof();

        if ($proof instanceof BatchProof) {
            return $tenant <= 0 ? array_fill_keys($userIds, new ProofResult(false)) : $proof->evaluateMany($tenant, $userIds);
        }

        $out = [];
        foreach (array_values(array_unique(array_map('intval', $userIds))) as $id) {
            $out[$id] = $this->evaluate(new ProofContext($tenant, $id));
        }

        return $out;
    }

    private function proof(): CustomProof
    {
        return $this->instance ??= new ($this->class)();
    }
}
