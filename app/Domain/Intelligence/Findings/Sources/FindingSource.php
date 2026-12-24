<?php

namespace App\Domain\Intelligence\Findings\Sources;

use App\Services\Ai\AiRequestScope;

/**
 * G2G's own FindingSource contract — same shape as K-12's: a source never
 * decides its own classification or sufficiency, it only assembles the raw
 * draft material. A source that cannot reach its own data returns
 * `available: false` with a fixed reason; it never throws to the composer
 * and never fabricates a draft.
 */
interface FindingSource
{
    public function key(): string;

    /**
     * @param  array<string, mixed>  $filters
     * @return array{available: bool, reason: ?string, drafts: array<int, array<string, mixed>>}
     */
    public function fetch(array $filters, AiRequestScope $scope): array;
}
