<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Support\AiAuditLogger;
use App\Domain\AI\Support\AiModelClient;
use App\Domain\AI\Support\AiNotConfiguredException;
use App\Domain\GraphRag\EvidenceBudget;
use App\Domain\GraphRag\EvidenceBudgetEnforcer;
use App\Domain\GraphRag\EvidenceCitationBuilder;
use App\Domain\GraphRag\EvidenceOrchestrator;
use App\Domain\GraphRag\RagEvidenceItem;
use App\Domain\GraphRag\RagEvidenceResult;
use App\Domain\SharedContext\ContextAssembler;
use App\Domain\SharedContext\Rejected;
use App\Services\Ai\AiRequestScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * G2G's Evidence-backed "ask" endpoint — the Shared Evidence Contract's
 * first real caller here, mirroring Enterprise Brain's own
 * `KnowledgeAskController` and K-12's `KnowledgeRagController`. Retrieves
 * over `DocumentSearchService` (+ `GraphRagRetriever` when `job_role_id` is
 * given), wraps the result in the shared `RagEvidenceItem` contract via
 * `EvidenceOrchestrator`, calls the model through `AiModelClient`, then
 * validates its citations against what was actually retrieved
 * (`EvidenceCitationBuilder`) before answering — never the other way round.
 *
 * SHARED CONTEXT GRAPH — FAIL CLOSED, NEVER BROADENED. `ContextAssembler` is
 * always called, even with no subject named (it resolves role/roleCategory
 * from the caller's own scope in that case and never rejects a sparse
 * call). When the caller names a Person/Department subject,
 * `unauthorized`/`ambiguous_scope` return immediately — never a broader,
 * still-answerable, subject-less retrieval; only `not_found` falls through
 * to the exact same baseline retrieval that runs when no subject is named
 * at all. See `docs/context-graph/SHARED_CONTEXT_CONTRACT_V1.md`.
 */
class EvidenceRagController extends AiController
{
    private const MODULE = 'evidence_rag';

    public function __construct(
        private readonly ContextAssembler $contextAssembler,
        private readonly EvidenceOrchestrator $orchestrator,
        private readonly EvidenceCitationBuilder $citationBuilder,
        private readonly EvidenceBudgetEnforcer $budgetEnforcer,
        private readonly AiAuditLogger $auditLogger,
        private readonly AiModelClient $ai,
    ) {
    }

    public function ask(Request $request): JsonResponse
    {
        try {
            $requestStartedAt = microtime(true);

            $request->validate([
                'query' => ['required', 'string', 'max:2000'],
                'entity_type' => ['sometimes', 'string'],
                'entity_id' => ['sometimes'],
                'job_role_id' => ['sometimes', 'integer'],
                'department_id' => ['sometimes', 'integer'],
            ]);

            $query = trim((string) $request->input('query'));
            $scope = $this->scope($request);

            $assembleScope = array_filter([
                ContextAssembler::SCOPE_KEY => $scope,
                'entity_type' => $request->input('entity_type'),
                'entity_id' => $request->input('entity_id'),
            ], static fn ($v) => $v !== null);

            $context = $this->contextAssembler->assemble($assembleScope);
            $options = [];

            if ($context instanceof Rejected) {
                $failClosed = $this->failClosedResponse($context);

                if ($failClosed !== null) {
                    return $failClosed;
                }

                // Rejected::NOT_FOUND only, reaching here: the entity
                // genuinely doesn't exist — not an authorization concern.
                // $options stays [] — the same subject-less baseline that
                // runs when no subject is named at all.
            } else {
                $options = array_filter([
                    'role' => $context->role,
                    'roleCategory' => $context->roleCategory,
                    'module' => $context->module,
                ], static fn ($v) => $v !== null);
            }

            if ($request->filled('job_role_id')) {
                $options['jobroleId'] = (int) $request->input('job_role_id');
            }

            if ($request->filled('department_id')) {
                $options['departmentId'] = (int) $request->input('department_id');
            }

            $evidence = $this->orchestrator->build(
                $scope->selectedInstituteId,
                $scope->userId,
                $query,
                $options,
                $scope,
            );

            $evidence = $this->escalateBudgetIfRoundTripAtRisk($evidence, $scope, $requestStartedAt);
            $documents = $this->toPromptDocuments($evidence);

            if ($documents === []) {
                return $this->success('No evidence found for this question.', [
                    'query' => $query,
                    'documents_found' => 0,
                    'answer' => null,
                    'answer_status' => 'ok_no_evidence',
                    'sources' => [],
                    'truncated' => $evidence->truncated,
                    'truncation_reasons' => $evidence->truncationReasons,
                ]);
            }

            $messages = [
                ['role' => 'system', 'content' => $this->systemPrompt()],
                ['role' => 'user', 'content' => $this->userPrompt($query, $documents)],
            ];

            try {
                $completion = $this->ai->complete(
                    self::MODULE,
                    $messages,
                    ['max_tokens' => 700, 'temperature' => 0.2, 'json' => true],
                    $scope->selectedInstituteId,
                );
            } catch (AiNotConfiguredException $exception) {
                return $this->success('No AI provider is configured for this organisation.', [
                    'query' => $query,
                    'documents_found' => count($documents),
                    'answer' => null,
                    'answer_status' => 'ai_not_configured',
                    'truncated' => $evidence->truncated,
                    'truncation_reasons' => $evidence->truncationReasons,
                ]);
            } catch (Throwable $exception) {
                return $this->success('The model call failed.', [
                    'query' => $query,
                    'documents_found' => count($documents),
                    'answer' => null,
                    'answer_status' => 'ai_call_failed',
                    'truncated' => $evidence->truncated,
                    'truncation_reasons' => $evidence->truncationReasons,
                ]);
            }

            $decoded = $this->decodeJson($completion->text);

            if ($decoded === null || ! isset($decoded['answer'])) {
                return $this->success('The model did not return a usable answer.', [
                    'query' => $query,
                    'documents_found' => count($documents),
                    'answer' => null,
                    'answer_status' => 'ai_response_not_json',
                    'truncated' => $evidence->truncated,
                    'truncation_reasons' => $evidence->truncationReasons,
                ]);
            }

            $claimedRefs = array_values(array_filter((array) ($decoded['evidence_refs'] ?? []), 'is_string'));
            $citationResult = $this->citationBuilder->validate($claimedRefs, $evidence);

            $this->auditLogger->record(AiAuditLogger::EVIDENCE_CITED, $scope, [
                'actor_id' => $scope->userId,
                'sub_institute_id' => $scope->selectedInstituteId,
                'related_type' => 'RagEvidenceResult',
                'payload' => [
                    'trace_id' => $evidence->retrievalTraceId,
                    'claimed_refs' => $claimedRefs,
                    'cited_ids' => array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $citationResult['citations']),
                    'dropped_as_fabricated_or_ungrounded' => $citationResult['droppedAsFabricatedOrUngrounded'],
                ],
            ]);

            return $this->success('Answered from retrieved evidence.', [
                'query' => $query,
                'documents_found' => count($documents),
                'answer' => trim((string) $decoded['answer']),
                'answer_status' => 'ok',
                'sources' => $this->sources($citationResult['citations']),
                'truncated' => $evidence->truncated,
                'truncation_reasons' => $evidence->truncationReasons,
                'conflicts' => array_map(static fn ($c) => $c->toArray(), $evidence->conflicts),
                'retrieval_trace_id' => $evidence->retrievalTraceId,
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * `unauthorized`/`ambiguous_scope` → an explicit, immediate rejection —
     * never a fallback to broader retrieval. `null` return means "not one
     * of those two" (i.e. `not_found`), which the caller handles by falling
     * through instead.
     */
    private function failClosedResponse(Rejected $context): ?JsonResponse
    {
        return match ($context->reason) {
            // Matches SharedContextController::rejection()'s own minimal
            // pattern — no extra detail in `errors`, which is for validation
            // messages, not response data.
            Rejected::UNAUTHORIZED => $this->failure('You do not have access to this subject.', 403),
            Rejected::AMBIGUOUS_SCOPE => $this->failure('entity_type and entity_id must both be given, or neither.', 422),
            default => null,
        };
    }

    /**
     * Generation-phase escalation of the end-to-end wall-clock budget — see
     * Enterprise Brain's `KnowledgeAskController` for the identical pattern.
     * `EvidenceOrchestrator::build()` already enforces its own retrieval-
     * phase budgets; this catches the case where retrieval alone was fast
     * but has already used more than half the total round-trip budget.
     */
    private function escalateBudgetIfRoundTripAtRisk(RagEvidenceResult $evidence, AiRequestScope $scope, float $requestStartedAt): RagEvidenceResult
    {
        $budget = EvidenceBudget::fromConfig();
        $elapsedMs = (int) round((microtime(true) - $requestStartedAt) * 1000);

        if ($elapsedMs <= intdiv($budget->maxRoundTripWallClockMs, 2) || count($evidence->items) <= $budget->degradedItems) {
            return $evidence;
        }

        $outcome = $this->budgetEnforcer->apply(
            $evidence->items,
            $budget,
            $budget->degradedItems,
            ['generation_wall_clock_budget_at_risk'],
        );

        $survivingIds = array_flip(array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $outcome->items));

        $conflicts = array_values(array_filter(
            $evidence->conflicts,
            static function ($conflict) use ($survivingIds): bool {
                foreach ($conflict->conflictingEvidenceIds as $id) {
                    if (! isset($survivingIds[$id])) {
                        return false;
                    }
                }

                return true;
            },
        ));

        $this->auditLogger->record(AiAuditLogger::EVIDENCE_TRUNCATED, $scope, [
            'actor_id' => $scope->userId,
            'sub_institute_id' => $scope->selectedInstituteId,
            'related_type' => 'RagEvidenceResult',
            'payload' => [
                'trace_id' => $evidence->retrievalTraceId,
                'reasons' => $outcome->truncationReasons,
                'dropped_evidence_ids' => $outcome->droppedEvidenceIds,
                'original_item_count' => $outcome->originalItemCount,
                'surviving_item_count' => count($outcome->items),
                'estimated_tokens' => $outcome->estimatedTokens,
                'stage' => 'generation_escalation',
            ],
        ]);

        return new RagEvidenceResult(
            $outcome->items,
            $conflicts,
            $evidence->retrievalTraceId,
            true,
            array_values(array_unique([...$evidence->truncationReasons, ...$outcome->truncationReasons])),
        );
    }

    private function systemPrompt(): string
    {
        return 'You answer questions about this organisation using only the knowledge documents and '
            . 'competency evidence given to you below. Never invent a fact not present in the retrieved '
            . 'context. Respond with a JSON object {"answer": "...", "evidence_refs": ["..."]} where '
            . 'evidence_refs lists the exact ids (shown in brackets below) of the items you actually used '
            . 'to answer. Never invent an id. If nothing retrieved answers the question, say so plainly '
            . 'in "answer" and return an empty evidence_refs list.';
    }

    /** @param  array<int, array{id: string, content: string}>  $documents */
    private function userPrompt(string $query, array $documents): string
    {
        $lines = ['RETRIEVED CONTEXT:'];

        foreach ($documents as $document) {
            $lines[] = sprintf('[%s %s]', $document['id'], $document['content']);
        }

        $lines[] = '';
        $lines[] = 'QUESTION: ' . $query;

        return implode("\n", $lines);
    }

    /** @return array<string, mixed>|null */
    private function decodeJson(string $text): ?array
    {
        $cleaned = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text));
        $decoded = json_decode($cleaned, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array<int, array{id: string, content: string}>
     */
    private function toPromptDocuments(RagEvidenceResult $evidence): array
    {
        return array_map(static fn (RagEvidenceItem $item): array => [
            'id' => $item->evidenceId,
            'content' => $item->evidenceContent,
        ], $evidence->items);
    }

    /**
     * @param  array<int, RagEvidenceItem>  $citations
     * @return array<int, array{id: string, type: string, score: float, excerpt: string}>
     */
    private function sources(array $citations): array
    {
        return array_map(static function (RagEvidenceItem $item): array {
            $content = $item->evidenceContent;
            $excerpt = mb_strlen($content) > 160 ? mb_substr($content, 0, 160) . '…' : $content;

            return [
                'id' => $item->evidenceId,
                'type' => (string) ($item->provenanceMetadata['original_type'] ?? $item->evidenceType),
                'score' => $item->relevanceScore,
                'excerpt' => $excerpt,
            ];
        }, $citations);
    }
}
