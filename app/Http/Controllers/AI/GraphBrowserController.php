<?php

namespace App\Http\Controllers\AI;

use App\Domain\KnowledgeGraph\GraphModuleBrowser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Knowledge Graph browsing API — backs both the Centralized Explorer
 * (`/ai/knowledge-graph`) and the Decentralized Module Graphs
 * (`/platform-services/decentralized-knowledge-graph`). One engine
 * (`GraphModuleBrowser`), two screens, per the architecture doc's own
 * diagram.
 *
 * Every route here is read-only. Tenant scope is always resolved from
 * `scope($request)`, never from request input — a platform owner gets `null`
 * (see everything, the same "explicit upstream admin choice" semantics
 * `GraphModuleBrowser` itself documents), everyone else gets their own
 * `selectedInstituteId` and nothing else.
 */
class GraphBrowserController extends AiController
{
    public function __construct(private readonly GraphModuleBrowser $browser)
    {
    }

    private function tenantId(Request $request): ?int
    {
        $scope = $this->scope($request);

        return $scope->isPlatformOwner ? null : $scope->selectedInstituteId;
    }

    public function health(Request $request): JsonResponse
    {
        try {
            $inventory = $this->browser->liveLabelInventory($this->tenantId($request));
            $unknown = array_values(array_filter($inventory, fn (array $row) => ! $row['known']));

            $deadLetterTotal = 0;
            $oldestPendingSeconds = null;

            foreach (\App\Services\Graph\GraphSchema::families() as $family) {
                $health = $this->browser->syncHealthForFamily($family);
                foreach ($health['tables'] as $table) {
                    $deadLetterTotal += $table['dead_letter'];
                }
            }

            $oldestPending = \Illuminate\Support\Facades\DB::table('g2g_graph_outbox')
                ->where('status', 'pending')
                ->min('created_at');

            if ($oldestPending !== null) {
                $oldestPendingSeconds = now()->diffInSeconds(\Illuminate\Support\Carbon::parse($oldestPending));
            }

            return $this->success('Knowledge graph health.', [
                'needs_attention' => $deadLetterTotal > 0 || $unknown !== [] || ($oldestPendingSeconds !== null && $oldestPendingSeconds > 3600),
                'dead_letter_count' => $deadLetterTotal,
                'oldest_pending_seconds' => $oldestPendingSeconds,
                'missing_labels' => array_column($unknown, 'label'),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function inventory(Request $request): JsonResponse
    {
        try {
            return $this->success('Live label inventory.', [
                'inventory' => $this->browser->liveLabelInventory($this->tenantId($request)),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function modules(Request $request): JsonResponse
    {
        try {
            return $this->success('Knowledge graph modules.', [
                'modules' => $this->browser->modules(),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function submodules(Request $request, string $family): JsonResponse
    {
        try {
            return $this->success('Knowledge graph submodules.', [
                'family' => $family,
                'submodules' => $this->browser->submodules($family, $this->tenantId($request)),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function familyGraph(Request $request, string $family): JsonResponse
    {
        try {
            $sampleSize = max(1, min((int) $request->input('sample_size', 12), 30));
            $limit = max(1, min((int) $request->input('limit', 300), 500));

            return $this->success(
                'Knowledge graph family subgraph.',
                $this->browser->graphForFamily($family, $this->tenantId($request), $sampleSize, $limit)
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function syncHealth(Request $request, string $family): JsonResponse
    {
        try {
            return $this->success('Family sync health.', $this->browser->syncHealthForFamily($family));
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function graph(Request $request, string $label): JsonResponse
    {
        try {
            $sampleSize = max(1, min((int) $request->input('sample_size', 20), 50));
            $limit = max(1, min((int) $request->input('limit', 250), 500));

            return $this->success(
                'Label subgraph.',
                $this->browser->graph($label, $this->tenantId($request), $sampleSize, $limit)
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function search(Request $request): JsonResponse
    {
        try {
            $term = (string) $request->input('q', '');
            $labels = (array) $request->input('labels', []);
            $limit = max(1, min((int) $request->input('limit', 30), 100));

            return $this->success(
                'Search results.',
                $this->browser->search($term, $this->tenantId($request), $limit, $labels)
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function path(Request $request): JsonResponse
    {
        try {
            $fromLabel = (string) $request->input('from_label', '');
            $fromUid = (string) $request->input('from_uid', '');
            $toLabel = (string) $request->input('to_label', '');
            $toUid = (string) $request->input('to_uid', '');
            $maxDepth = max(1, min((int) $request->input('max_depth', 6), 6));
            $relationshipTypes = (array) $request->input('relationship_types', []);

            if ($fromLabel === '' || $fromUid === '' || $toLabel === '' || $toUid === '') {
                return $this->failure('from_label, from_uid, to_label and to_uid are all required.', 422);
            }

            return $this->success(
                'Path result.',
                $this->browser->findPath($fromLabel, $fromUid, $toLabel, $toUid, $this->tenantId($request), $maxDepth, $relationshipTypes)
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function nodeDetail(Request $request, string $label, string $uid): JsonResponse
    {
        try {
            $relationshipLimit = max(1, min((int) $request->input('relationship_limit', 50), 100));
            $skip = max(0, (int) $request->input('skip', 0));
            $relation = $request->filled('relation') ? (string) $request->input('relation') : null;
            $direction = $request->filled('direction') ? (string) $request->input('direction') : null;

            return $this->success(
                'Node detail.',
                $this->browser->nodeDetail($label, $uid, $this->tenantId($request), $relationshipLimit, $skip, $relation, $direction)
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
