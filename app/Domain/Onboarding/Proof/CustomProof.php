<?php

namespace App\Domain\Onboarding\Proof;

/**
 * A proof too odd for the stock ones (a count of distinct role keys, a readiness gate, ratings that are usable). The class is named in the catalogue as
 * `Proof::custom(MyProof::class)` and is built with no constructor arguments.
 *
 * The same rules bind it as bind every proof: filter by the organisation on every query, honour soft deletes, leave group delegates out of any count of people,
 * and read only the asking person's own rows when `perUser()` is true. `describe()` lists every table and every column it reads, so the integrity test and
 * `onboarding:verify-catalogue` can check them against a database.
 */
interface CustomProof
{
    public function evaluate(ProofContext $context): ProofResult;

    /** @return array<string, list<string>> table => every column the proof reads */
    public function describe(): array;

    /** True when the answer depends on the asking person (their own rows). An organisation step may never use such a proof. */
    public function perUser(): bool;
}
