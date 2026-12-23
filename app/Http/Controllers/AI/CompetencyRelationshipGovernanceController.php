<?php

namespace App\Http\Controllers\AI;

use App\Domain\KnowledgeGraph\Analytics\CompetencyRelationshipCandidateWriter;
use App\Domain\KnowledgeGraph\Analytics\CompetencyRelationshipGovernanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Self-Evolving KG phase 2 (G2G) — the human review surface for candidates
 * `g2g:discover-competency-relationships` persists as PENDING_APPROVAL.
 *
 * Actor/tenant identity resolution mirrors `GraphHealthController` exactly
 * (see that class's own docblock for why `$request->user()` would silently
 * be wrong in this route group) — `$this->scope($request)->userId`/
 * `selectedInstituteId`, never request input.
 *
 * Write actions (approve/reject/rollback) are deliberately NOT behind the
 * `knowledge-graph,view` right every read in this group shares — same
 * reasoning as GraphHealthController's own write actions, via a new,
 * dedicated access_link (see the written-but-not-yet-run migration
 * `2026_12_22_000001_add_knowledge_graph_competency_relationships_menu_entries.php`).
 */
class CompetencyRelationshipGovernanceController extends AiController
{
    public function __construct(
        private readonly CompetencyRelationshipCandidateWriter $writer,
        private readonly CompetencyRelationshipGovernanceService $governance,
    ) {
    }

    /** @return array{ok: true, tenant: int}|array{ok: false, response: JsonResponse} */
    private function requireTenant(Request $request): array
    {
        $scope = $this->scope($request);
        $tenantId = $scope->isPlatformOwner ? $request->integer('tenant_id') : $scope->selectedInstituteId;

        if ($tenantId === null || $tenantId <= 0) {
            return ['ok' => false, 'response' => $this->failure('A tenant_id is required for this action.', 422)];
        }

        return ['ok' => true, 'tenant' => $tenantId];
    }

    private function actor(Request $request): int
    {
        return (int) $this->scope($request)->userId;
    }

    /** GET /knowledge-graph/competency-relationships?status=&tenant_id= */
    public function index(Request $request): JsonResponse
    {
        $tenant = $this->requireTenant($request);
        if (! $tenant['ok']) {
            return $tenant['response'];
        }

        $query = DB::table('g2g_competency_relationship_candidates')->where('sub_institute_id', $tenant['tenant']);
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return $this->success('Competency relationship candidates.', [
            'candidates' => $query->orderByDesc('created_at')->limit(200)->get(),
        ]);
    }

    /** GET /knowledge-graph/competency-relationships/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $tenant = $this->requireTenant($request);
        if (! $tenant['ok']) {
            return $tenant['response'];
        }

        $row = $this->writer->findForTenant($tenant['tenant'], $id);
        if ($row === null) {
            return $this->failure('Competency relationship candidate not found.', 404);
        }

        return $this->success('Competency relationship candidate.', ['candidate' => $row]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $tenant = $this->requireTenant($request);
        if (! $tenant['ok']) {
            return $tenant['response'];
        }

        try {
            $result = $this->governance->approve($tenant['tenant'], $id, $this->actor($request), (string) $request->input('reason', ''));

            return $this->success('Candidate approved.', $result);
        } catch (RuntimeException $e) {
            return $this->failure($e->getMessage(), 404);
        } catch (InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), 422);
        }
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $tenant = $this->requireTenant($request);
        if (! $tenant['ok']) {
            return $tenant['response'];
        }

        try {
            $result = $this->governance->reject($tenant['tenant'], $id, $this->actor($request), (string) $request->input('reason', ''));

            return $this->success('Candidate rejected.', $result);
        } catch (RuntimeException $e) {
            return $this->failure($e->getMessage(), 404);
        } catch (InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), 422);
        }
    }

    public function rollback(Request $request, int $id): JsonResponse
    {
        $tenant = $this->requireTenant($request);
        if (! $tenant['ok']) {
            return $tenant['response'];
        }

        try {
            $result = $this->governance->rollback($tenant['tenant'], $id, $this->actor($request), (string) $request->input('reason', ''));

            return $this->success('Candidate rolled back.', $result);
        } catch (RuntimeException $e) {
            return $this->failure($e->getMessage(), 404);
        } catch (InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), 422);
        }
    }
}
