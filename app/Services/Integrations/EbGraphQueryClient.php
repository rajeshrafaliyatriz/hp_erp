<?php

namespace App\Services\Integrations;

use App\Support\CrossProductJwt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * G2G -> Enterprise Brain (hpbrain_backend) entity resolution call, the
 * `entity.resolve` leg of the Universal Graph Intelligence API's shared
 * five-capability contract (graph.search, graph.traverse, entity.resolve,
 * evidence.retrieve, recommend). G2G has no entity-resolution engine of its
 * own — Enterprise Brain's cross-product identity resolver is the real one,
 * same as the 4 Enterprise Brain cross-reference labels `GraphSchema`
 * already defers to.
 *
 * Deliberately the same shape as `EbEnrichmentIngestClient` (read first, copied
 * directly): `isConfigured()` up front, `CrossProductJwt::mint($tenantId)`
 * (iss='G2G') for the bearer token, the same `Http::withToken()->acceptJson()
 * ->timeout()->post()` call, and it never reports `ok=true` unless Enterprise
 * Brain actually answered with a 2xx. A `source` field is added beside that
 * existing shape — `GraphIntelligenceService` surfaces it in every
 * `entity.resolve` response's `explanation`, and a second caller may one day
 * exist for a different EB graph-intelligence endpoint sharing this field.
 *
 * POST {eb_base_url}/api/v1/graph-intelligence/{tenantId}/entities/resolve
 * Authorization: Bearer <CrossProductJwt::mint($tenantId)>
 * Body: {label, candidate: {name, external_id?, domain_context?, attributes?}}
 *
 * If Enterprise Brain's endpoint is not live yet (a parallel task builds it —
 * see the feature's cross-product plan), this client still implements the
 * agreed contract exactly; callers see an honest `ok:false` with a safe error
 * code rather than a thrown exception either way.
 */
class EbGraphQueryClient
{
    private const TIMEOUT_SECONDS = 15;

    public function isConfigured(): bool
    {
        return (string) config('cross_product.jwt_secret', '') !== ''
            && (string) config('cross_product.eb_base_url', '') !== '';
    }

    /**
     * @param  array<string, mixed>  $candidate  {name, external_id?, domain_context?, attributes?}
     * @return array{ok: bool, source: string, status: int, data?: array<mixed>, error?: string}
     */
    public function resolveEntity(string $tenantId, string $label, array $candidate): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'source' => 'enterprise_brain', 'status' => 0, 'error' => 'not_configured'];
        }

        $baseUrl = rtrim((string) config('cross_product.eb_base_url'), '/');
        $url = $baseUrl . '/api/v1/graph-intelligence/' . rawurlencode($tenantId) . '/entities/resolve';

        try {
            $token = CrossProductJwt::mint($tenantId);
        } catch (Throwable $e) {
            Log::warning('kg.eb_graph_query.jwt_mint_failed', [
                'tenant_id' => $tenantId,
                'label' => $label,
                'exception' => $e->getMessage(),
            ]);

            return ['ok' => false, 'source' => 'enterprise_brain', 'status' => 0, 'error' => 'jwt_mint_failed'];
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->post($url, [
                    'label' => $label,
                    'candidate' => $candidate,
                ]);
        } catch (Throwable $e) {
            Log::warning('kg.eb_graph_query.request_failed', [
                'tenant_id' => $tenantId,
                'label' => $label,
                'exception' => $e->getMessage(),
            ]);

            return ['ok' => false, 'source' => 'enterprise_brain', 'status' => 0, 'error' => 'request_failed'];
        }

        if ($response->successful()) {
            return [
                'ok' => true,
                'source' => 'enterprise_brain',
                'status' => $response->status(),
                'data' => (array) $response->json(),
            ];
        }

        Log::warning('kg.eb_graph_query.non_success', [
            'tenant_id' => $tenantId,
            'label' => $label,
            'status' => $response->status(),
            'body' => $response->body(),
        ]);

        return [
            'ok' => false,
            'source' => 'enterprise_brain',
            'status' => $response->status(),
            'error' => (string) ($response->json('error') ?? ('http_' . $response->status())),
            'data' => (array) $response->json(),
        ];
    }
}
