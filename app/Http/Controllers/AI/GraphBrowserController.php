<?php

namespace App\Http\Controllers\AI;

use App\Domain\KnowledgeGraph\GraphModuleBrowser;
use App\Http\Middleware\RequirePlatformRight;
use App\Services\Graph\GraphSchema;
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
 *
 * ── THE SECOND, ENTERPRISE BRAIN GATE ───────────────────────────────────
 *
 * Every action here sits behind the one general `knowledge-graph,view`
 * right (`routes/ai.php`). `GraphSchema::crossReferenceLabels()` added 4
 * labels sourced from `hpbrain_*`, which is sensitive, cross-product data —
 * per the decision that it should be independently grantable/revocable, a
 * SECOND right (`/ai/knowledge-graph/enterprise-brain`) additionally gates
 * it. That can't be expressed as route middleware alone: `label`/`labels`/
 * `from_label`/`to_label` are request-supplied values, not a route segment
 * the family-scoped `/modules/{family}/...` routes have — a caller could
 * otherwise reach an `EbSignal` node through `/search`, `/labels/{label}/graph`
 * or `/path` just as easily as through the family-scoped ones. So every
 * action that can resolve to a cross-reference label checks
 * `isAuthorizedForEnterpriseBrain()` itself, via `RequirePlatformRight`
 * called directly rather than duplicated — same precedence rules, same
 * identity resolution, zero copy-pasted logic.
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

    private function isAuthorizedForEnterpriseBrain(Request $request): bool
    {
        $response = app(RequirePlatformRight::class)->handle(
            $request,
            fn () => response()->noContent(),
            '/ai/knowledge-graph/enterprise-brain',
            'view'
        );

        return $response->getStatusCode() !== 403;
    }

    /** @param list<string> $labels */
    private function touchesEnterpriseBrain(array $labels): bool
    {
        foreach ($labels as $label) {
            if (GraphSchema::isCrossReferenceLabel($label)) {
                return true;
            }
        }

        return false;
    }

    private function denyEnterpriseBrain(): JsonResponse
    {
        return $this->failure('Your role does not have access to Enterprise Brain cross-reference data.', 403);
    }

    /**
     * A graph outage is a service error, not an empty result.
     *
     * `GraphModuleBrowser`'s catch sites (search()/findPath()/findPathSameNode()/
     * nodeDetail()/runGraphQuery()) used to return `$exception->getMessage()` —
     * the driver's raw message, which can name the Bolt URI and the credential
     * that failed — straight into the array this method wraps as a 200 success.
     * They now log it (`GraphModuleBrowser::graphFailure()`) and mark the array
     * `'unavailable' => true` instead. Overriding `success()` here, rather than
     * patching every call site individually, is the same fix K-12's own copy of
     * this controller already ships (confirmed by reading it) — it catches every
     * browser method uniformly, including nodeDetail()/graph()/graphForLabels(),
     * not just search()/path().
     */
    protected function success(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        if (is_array($data) && ! empty($data['unavailable'])) {
            return $this->failure('The knowledge graph is temporarily unavailable. Please try again shortly.', 502);
        }

        return parent::success($message, $data, $status);
    }

    public function health(Request $request): JsonResponse
    {
        try {
            $inventoryResult = $this->browser->liveLabelInventory($this->tenantId($request));

            if (! empty($inventoryResult['unavailable'])) {
                return $this->success('Knowledge graph health.', $inventoryResult);
            }

            $inventory = $inventoryResult['inventory'];

            if (! $this->isAuthorizedForEnterpriseBrain($request)) {
                $inventory = array_values(array_filter($inventory, fn (array $row) => ! GraphSchema::isCrossReferenceLabel($row['label'])));
            }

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
            $inventoryResult = $this->browser->liveLabelInventory($this->tenantId($request));

            if (! empty($inventoryResult['unavailable'])) {
                return $this->success('Live label inventory.', $inventoryResult);
            }

            $inventory = $inventoryResult['inventory'];

            if (! $this->isAuthorizedForEnterpriseBrain($request)) {
                $inventory = array_values(array_filter($inventory, fn (array $row) => ! GraphSchema::isCrossReferenceLabel($row['label'])));
            }

            return $this->success('Live label inventory.', ['inventory' => $inventory, 'unavailable' => false]);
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
            if ($family === GraphSchema::FAMILY_ENTERPRISE_BRAIN && ! $this->isAuthorizedForEnterpriseBrain($request)) {
                return $this->denyEnterpriseBrain();
            }

            $result = $this->browser->submodules($family, $this->tenantId($request));

            if (! empty($result['unavailable'])) {
                return $this->success('Knowledge graph submodules.', $result);
            }

            return $this->success('Knowledge graph submodules.', [
                'family' => $family,
                'submodules' => $result['submodules'],
                'unavailable' => false,
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function familyGraph(Request $request, string $family): JsonResponse
    {
        try {
            if ($family === GraphSchema::FAMILY_ENTERPRISE_BRAIN && ! $this->isAuthorizedForEnterpriseBrain($request)) {
                return $this->denyEnterpriseBrain();
            }

            $sampleSize = max(1, min((int) $request->input('sample_size', 12), 30));
            $limit = max(1, min((int) $request->input('limit', 300), 500));
            $perNodeLimit = max(1, min((int) $request->input('per_node_limit', 10), 50));

            return $this->success(
                'Knowledge graph family subgraph.',
                $this->browser->graphForFamily($family, $this->tenantId($request), $sampleSize, $limit, $perNodeLimit)
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * A connected sample across an explicit set of labels at once — the
     * engine behind the Decentralized Module Graphs' per-module label
     * restriction (e.g. `lms` = [Course, Training], the other half of the
     * `competency` family `competency` itself claims). `GraphModuleBrowser`
     * already implements this (`graphForLabels()`, used internally by
     * `graphForFamily()`); this route is the first direct caller of it.
     */
    public function labelsGraph(Request $request): JsonResponse
    {
        try {
            $labels = array_values(array_filter((array) $request->input('labels', []), fn ($label) => is_string($label) && $label !== ''));
            $sampleSize = max(1, min((int) $request->input('sample_size', 12), 30));
            $limit = max(1, min((int) $request->input('limit', 300), 500));
            $perNodeLimit = max(1, min((int) $request->input('per_node_limit', 10), 50));

            if ($labels === []) {
                return $this->failure('At least one label is required.', 422);
            }

            if ($this->touchesEnterpriseBrain($labels) && ! $this->isAuthorizedForEnterpriseBrain($request)) {
                return $this->denyEnterpriseBrain();
            }

            return $this->success(
                'Knowledge graph labels subgraph.',
                $this->browser->graphForLabels($labels, $this->tenantId($request), $sampleSize, $limit, $perNodeLimit)
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function syncHealth(Request $request, string $family): JsonResponse
    {
        try {
            if ($family === GraphSchema::FAMILY_ENTERPRISE_BRAIN && ! $this->isAuthorizedForEnterpriseBrain($request)) {
                return $this->denyEnterpriseBrain();
            }

            return $this->success('Family sync health.', $this->browser->syncHealthForFamily($family));
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function graph(Request $request, string $label): JsonResponse
    {
        try {
            if ($this->touchesEnterpriseBrain([$label]) && ! $this->isAuthorizedForEnterpriseBrain($request)) {
                return $this->denyEnterpriseBrain();
            }

            $sampleSize = max(1, min((int) $request->input('sample_size', 20), 50));
            $limit = max(1, min((int) $request->input('limit', 250), 500));
            $perNodeLimit = max(1, min((int) $request->input('per_node_limit', 10), 50));

            return $this->success(
                'Label subgraph.',
                $this->browser->graph($label, $this->tenantId($request), $sampleSize, $limit, $perNodeLimit)
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function search(Request $request): JsonResponse
    {
        try {
            $term = (string) $request->input('q', '');
            $labels = array_values(array_filter((array) $request->input('labels', []), fn ($label) => is_string($label) && $label !== ''));
            $limit = max(1, min((int) $request->input('limit', 30), 100));

            if ($labels !== [] && $this->touchesEnterpriseBrain($labels) && ! $this->isAuthorizedForEnterpriseBrain($request)) {
                return $this->denyEnterpriseBrain();
            }

            // With no explicit $labels, GraphModuleBrowser::search() decides
            // whether "every label" includes the Enterprise Brain ones from
            // this flag — an authorized caller's blanket search naturally
            // includes them; an unauthorized one's silently doesn't, rather
            // than either leaking EB data or hard-denying a request that
            // never asked for it specifically.
            return $this->success(
                'Search results.',
                $this->browser->search($term, $this->tenantId($request), $limit, $labels, $this->isAuthorizedForEnterpriseBrain($request))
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

            if ($this->touchesEnterpriseBrain([$fromLabel, $toLabel]) && ! $this->isAuthorizedForEnterpriseBrain($request)) {
                return $this->denyEnterpriseBrain();
            }

            return $this->success(
                'Path result.',
                $this->browser->findPath($fromLabel, $fromUid, $toLabel, $toUid, $this->tenantId($request), $maxDepth, $relationshipTypes)
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * `/path`'s templated sibling: validates the resolved path is a legal
     * organization-to-role-to-capability chain (`GraphPathTemplates`), not
     * merely a path between two known labels. Never touches Enterprise
     * Brain labels (they're not part of that chain), so it carries no
     * cross-reference gate of its own — included only for parity with
     * `path()`'s own request validation.
     */
    public function templatedPath(Request $request): JsonResponse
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
                'Templated path result.',
                $this->browser->findTemplatedPath($fromLabel, $fromUid, $toLabel, $toUid, $this->tenantId($request), $maxDepth, $relationshipTypes)
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function nodeDetail(Request $request, string $label, string $uid): JsonResponse
    {
        try {
            if ($this->touchesEnterpriseBrain([$label]) && ! $this->isAuthorizedForEnterpriseBrain($request)) {
                return $this->denyEnterpriseBrain();
            }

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
