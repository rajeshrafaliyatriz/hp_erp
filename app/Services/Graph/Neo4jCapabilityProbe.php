<?php

namespace App\Services\Graph;

use App\Services\Neo4jService;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Epic 5 — a small, cached capability probe for this Neo4j instance.
 *
 * `hasGds()` exists to gate a FUTURE Louvain/community-detection capability
 * safely — it is not built here. Whether this instance's Neo4j actually has
 * the Graph Data Science plugin installed is unverified, so the probe is the
 * deliverable, not the algorithm.
 *
 * Semantic-similarity discovery (`Competency`/`KasbaItem` have text
 * descriptions, but no embedding pipeline exists in this repo today) is
 * refused honestly rather than faked — see `semanticSimilarity()`.
 */
class Neo4jCapabilityProbe
{
    private const CACHE_KEY = 'g2g:neo4j:capability:has_gds';

    private const CACHE_TTL_MINUTES = 5;

    public function __construct(private readonly Neo4jService $neo4j)
    {
    }

    /** Whether this Neo4j instance has the GDS plugin available, cached briefly so every caller doesn't re-probe it. */
    public function hasGds(): bool
    {
        return (bool) Cache::remember(self::CACHE_KEY, now()->addMinutes(self::CACHE_TTL_MINUTES), function (): bool {
            try {
                $result = $this->neo4j->run('CALL gds.version() YIELD gdsVersion RETURN gdsVersion');

                foreach ($result ?? [] as $row) {
                    return true;
                }

                return false;
            } catch (Throwable) {
                return false;
            }
        });
    }

    /**
     * Gate for a future Louvain/community-detection card. Out of scope here
     * on purpose — this reports whether it COULD be attempted, not whether
     * it has been.
     *
     * @return array{available: bool, reason: ?string}
     */
    public function communityDetection(): array
    {
        $available = $this->hasGds();

        return [
            'available' => $available,
            'reason' => $available ? null : 'gds_plugin_not_detected',
        ];
    }

    /**
     * `Competency`/`KasbaItem` carry free-text descriptions, but nothing in
     * this repo embeds them — there is no vector store, no embedding
     * provider call, and no column to hold one. Returning a fabricated
     * similarity score here would be worse than refusing: it would look
     * like a real signal.
     *
     * @return array{available: bool, reason: string}
     */
    public function semanticSimilarity(): array
    {
        return ['available' => false, 'reason' => 'no_embedding_source'];
    }
}
