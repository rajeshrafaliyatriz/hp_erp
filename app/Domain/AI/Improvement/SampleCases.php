<?php

namespace App\Domain\AI\Improvement;

/** A target that ships example cases, so a person can start from a draft and correct it instead of typing everything. */
interface SampleCases
{
    /** @return list<array{split:string, input:string, checks:array<int, array<string, mixed>>}> */
    public function sampleCases(): array;

    /** A hand-written step-by-step checklist to compare against the agent as built; empty when there is none. */
    public function suggestedRules(): string;
}
