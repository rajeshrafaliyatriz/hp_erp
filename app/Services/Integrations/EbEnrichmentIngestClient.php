<?php

namespace App\Services\Integrations;

use App\Support\CrossProductJwt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * G2G -> Enterprise Brain (hpbrain_backend) Knowledge Graph Enrichment Engine ingest call.
 *
 * `app/Services/Platform/Integrations/*IntegrationTester` is this repo's only existing
 * outbound-HTTP-client convention, but it is a different shape: a tenant-supplied endpoint,
 * exercised once as a connection *test* (IntegrationTester::test(array $config): array).
 * This is a recurring data push to one fixed, operator-configured endpoint, so it is not
 * built against that interface — but it keeps the same discipline: isConfigured() up front,
 * a uniform {ok, status, data|error} return, and it never reports ok=true unless Enterprise
 * Brain actually answered with a 2xx.
 *
 * POST {eb_base_url}/api/v1/graph/{tenantId}/ingest/document
 * Authorization: Bearer <CrossProductJwt::mint($tenantId)>
 * Body: {source_product: "G2G", dedup_key, document: {...}}
 *
 * POST {eb_base_url}/api/v1/graph/{tenantId}/ingest/activity
 * Authorization: Bearer <CrossProductJwt::mint($tenantId)>
 * Body: {source_product: "G2G", dedup_key, activity: {...}}
 */
class EbEnrichmentIngestClient
{
    private const TIMEOUT_SECONDS = 15;

    public function isConfigured(): bool
    {
        return (string) config('cross_product.jwt_secret', '') !== ''
            && (string) config('cross_product.eb_base_url', '') !== '';
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array{ok: bool, status: int, data?: array<mixed>, error?: string}
     */
    public function ingestDocument(string $tenantId, string $dedupKey, array $document): array
    {
        return $this->post($tenantId, $dedupKey, 'ingest/document', 'document', $document);
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return array{ok: bool, status: int, data?: array<mixed>, error?: string}
     */
    public function ingestActivity(string $tenantId, string $dedupKey, array $activity): array
    {
        return $this->post($tenantId, $dedupKey, 'ingest/activity', 'activity', $activity);
    }

    /**
     * Self-Evolving KG phase 2 — pushes an approved/pending
     * g2g_competency_relationship_candidates row to EB's centralized
     * relationship-recommendations store (POST .../ingest/relationship),
     * same shared endpoint K-12's own EbEnrichmentIngestClient pushes to.
     *
     * @param  array<string, mixed>  $relationship
     * @return array{ok: bool, status: int, data?: array<mixed>, error?: string}
     */
    public function ingestRelationship(string $tenantId, string $dedupKey, array $relationship): array
    {
        return $this->post($tenantId, $dedupKey, 'ingest/relationship', 'relationship', $relationship);
    }

    /**
     * Shared POST plumbing for both ingest endpoints: same JWT minting, same
     * uniform {ok, status, data|error} return, same never-reports-ok-unless-2xx
     * discipline. $bodyKey is "document" or "activity" — the only thing that
     * differs in the request shape between the two endpoints.
     *
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, status: int, data?: array<mixed>, error?: string}
     */
    private function post(string $tenantId, string $dedupKey, string $path, string $bodyKey, array $payload): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'error' => 'not_configured'];
        }

        $baseUrl = rtrim((string) config('cross_product.eb_base_url'), '/');
        $url = $baseUrl . '/api/v1/graph/' . rawurlencode($tenantId) . '/' . $path;

        try {
            $token = CrossProductJwt::mint($tenantId);
        } catch (Throwable $e) {
            Log::warning('kg.eb_enrichment_ingest.jwt_mint_failed', [
                'tenant_id' => $tenantId,
                'path' => $path,
                'exception' => $e->getMessage(),
            ]);

            return ['ok' => false, 'status' => 0, 'error' => 'jwt_mint_failed'];
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->post($url, [
                    'source_product' => 'G2G',
                    'dedup_key' => $dedupKey,
                    $bodyKey => $payload,
                ]);
        } catch (Throwable $e) {
            Log::warning('kg.eb_enrichment_ingest.request_failed', [
                'tenant_id' => $tenantId,
                'dedup_key' => $dedupKey,
                'path' => $path,
                'exception' => $e->getMessage(),
            ]);

            return ['ok' => false, 'status' => 0, 'error' => 'request_failed: ' . $e->getMessage()];
        }

        if ($response->successful()) {
            return ['ok' => true, 'status' => $response->status(), 'data' => (array) $response->json()];
        }

        Log::warning('kg.eb_enrichment_ingest.non_success', [
            'tenant_id' => $tenantId,
            'dedup_key' => $dedupKey,
            'path' => $path,
            'status' => $response->status(),
            'body' => $response->body(),
        ]);

        return [
            'ok' => false,
            'status' => $response->status(),
            'error' => (string) ($response->json('error') ?? ('http_' . $response->status())),
            'data' => (array) $response->json(),
        ];
    }
}
