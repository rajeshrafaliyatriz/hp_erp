<?php

namespace App\Domain\AI\Agent;

use App\Domain\GraphRag\EvidenceOrchestrator;

/** Graph RAG: evidence with its source, from the organisation's knowledge. Every product has the same service. */
final class KnowledgeToolProvider implements ToolProvider
{
    public function tools(object $scope): array
    {
        return [new Tool(
            'knowledge.search',
            'Search the organisation\'s documents and knowledge graph for evidence about a question; each item names its source. Use it for policies, documents and "why" questions.',
            ['query' => 'string, the question in plain words'],
            false,
            static function (array $args) use ($scope): array {
                return app(EvidenceOrchestrator::class)
                    ->build($scope->selectedInstituteId, $scope->userId, mb_substr((string) ($args['query'] ?? ''), 0, 500), [], $scope)
                    ->toArray();
            },
        )];
    }
}
