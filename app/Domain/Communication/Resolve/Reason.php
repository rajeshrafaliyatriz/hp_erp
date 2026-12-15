<?php

namespace App\Domain\Communication\Resolve;

/**
 * One line of the resolver's trace: which step looked, a short code a program can match, a plain sentence a person reads, and whether the step let the message through.
 *
 * `passed` is false ONLY for a line that stopped the message (a refusal, a hold, a capture). A line that merely says "this candidate was skipped" or "this step does not
 * apply" is a passed line: the trace is the "why this account" the screen shows, and a screen that drew every skipped candidate as a red cross would read as ten faults
 * where there is none.
 *
 * Sentences never contain an address, a phone number or a key: the trace is stored with the message and outlives the recipient's details (CONTRACT.md section 3).
 */
final class Reason
{
    public function __construct(
        public readonly string $step,
        public readonly string $code,
        public readonly string $sentence,
        public readonly bool $passed,
    ) {
    }

    public static function pass(string $step, string $code, string $sentence): self
    {
        return new self($step, $code, $sentence, true);
    }

    public static function fail(string $step, string $code, string $sentence): self
    {
        return new self($step, $code, $sentence, false);
    }

    /** @return array{step: string, code: string, sentence: string, passed: bool} */
    public function toArray(): array
    {
        return ['step' => $this->step, 'code' => $this->code, 'sentence' => $this->sentence, 'passed' => $this->passed];
    }
}
