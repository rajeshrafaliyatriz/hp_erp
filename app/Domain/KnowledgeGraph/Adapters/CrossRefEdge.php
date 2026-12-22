<?php

namespace App\Domain\KnowledgeGraph\Adapters;

/**
 * One relationship a `CrossRefRecord` carries to another node — which may
 * itself be another EB cross-reference node (`toProduct: 'enterprise_brain'`)
 * or a pre-existing G2G node this record anchors to (`toProduct: 'g2g'`,
 * e.g. `EbSignal -[ABOUT]-> Person`). `toProduct` picks which uid prefix
 * `G2gGraphProjector` builds the target uid with — it must never guess.
 */
final class CrossRefEdge
{
    /**
     * @param  array<string, mixed>  $properties
     */
    public function __construct(
        public readonly string $type,
        public readonly string $toLabel,
        public readonly string $toPk,
        public readonly string $toProduct,
        public readonly array $properties = [],
    ) {
    }
}
