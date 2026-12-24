<?php

namespace App\Domain\Onboarding\Proof;

/**
 * What a proof found: done or not, a plain sentence about it ("3 departments"), and the numbers behind it when there are any (`have` of `need`).
 */
final readonly class ProofResult
{
    public function __construct(
        public bool $done,
        public ?string $detail = null,
        public ?int $have = null,
        public ?int $need = null,
    ) {
    }

    public static function notDone(?string $detail = null, ?int $have = null, ?int $need = null): self
    {
        return new self(false, $detail, $have, $need);
    }

    /**
     * "3 departments" / "1 department": the count and its noun, in plain words.
     *
     * AT ZERO IT SAYS NOTHING: no sentence and no numbers. "Found 0 of 1" tells a person nothing (the 1 is a threshold, not something they can count), and the step's own
     * "Done when ..." line already says what is needed. Between nothing and enough (0 < have < need) it keeps the sentence and the numbers ("1 person", 1 of 2).
     */
    public static function counted(int $have, int $need, string $singular, ?string $plural = null): self
    {
        if ($have <= 0) {
            return new self(false);
        }

        $noun = $have === 1 ? $singular : ($plural ?? $singular . 's');

        return new self($have >= $need, "{$have} {$noun}", $have, $need);
    }

    /**
     * A count with no noun to name it: the numbers alone (`have` of `need`), and, as for `counted()`, nothing at all at zero.
     */
    public static function numbers(int $have, int $need): self
    {
        return $have <= 0 ? new self(false) : new self($have >= $need, null, $have, $need);
    }
}
