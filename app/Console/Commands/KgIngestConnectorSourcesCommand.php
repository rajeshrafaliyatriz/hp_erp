<?php

namespace App\Console\Commands;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Ingestion\IngestionSource;
use App\Services\Integrations\EbEnrichmentIngestClient;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Phase 2 (G2G side) of the Shared Graph Intelligence gap-closure plan: pushes G2G's real
 * connector-sourced document data into the centralized Knowledge Graph Enrichment Engine
 * in hpbrain_backend (Enterprise Brain), via EbEnrichmentIngestClient.
 *
 * Source: g2g_ingestion_sources rows with status='ready' — the Signals module's ingestion
 * table (file uploads, fetched URLs, and connector-synced blog/newsletter/social content).
 * Chunked by id, following DocumentsPurgeTrash/PurgeIdmsTrash's own chunkById(...) convention
 * in this repo. A per-row failure is logged and counted, never aborts the batch.
 *
 * --tenant filters to one sub_institute_id; omitted, every tenant is processed, and each
 * row is sent to Enterprise Brain under its OWN sub_institute_id (EB's endpoint is already
 * per-tenant: /api/v1/graph/{tenantId}/ingest/document).
 */
class KgIngestConnectorSourcesCommand extends Command
{
    protected $signature = 'kg:ingest-connector-sources
                            {--tenant= : Only this sub_institute_id (default: every tenant, each row under its own)}
                            {--batch=500 : chunkById page size}
                            {--limit=0 : Stop after this many rows total (0 = no limit)}
                            {--dry-run : Print the mapped Enterprise Brain payloads; make no HTTP calls}';

    protected $description = 'Ingest ready g2g_ingestion_sources rows into the Enterprise Brain Knowledge Graph Enrichment Engine';

    public function handle(EbEnrichmentIngestClient $client): int
    {
        $tenant = $this->option('tenant');
        $batchSize = max(1, (int) $this->option('batch'));
        $limit = max(0, (int) $this->option('limit'));
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! $client->isConfigured()) {
            $this->error('CROSS_PRODUCT_JWT_SECRET and/or HPBRAIN_API_URL are not configured; refusing to run for real. Use --dry-run, or configure them first.');

            return self::FAILURE;
        }

        /** @var Collection<int, string> $connectorNames */
        $connectorNames = DataConnector::query()->pluck('name', 'id');

        $query = IngestionSource::query()->where('status', 'ready');
        if ($tenant !== null && $tenant !== '') {
            $query->where('sub_institute_id', (int) $tenant);
        }

        $processed = 0;
        $succeeded = 0;
        $failed = 0;
        $stop = false;

        $query->chunkById($batchSize, function (Collection $rows) use (
            $client, $connectorNames, $dryRun, $limit, &$processed, &$succeeded, &$failed, &$stop
        ) {
            foreach ($rows as $row) {
                if ($limit > 0 && $processed >= $limit) {
                    $stop = true;

                    return false;
                }

                $processed++;
                $tenantId = (string) $row->sub_institute_id;
                $document = $this->mapDocument($row, $connectorNames);
                $dedupKey = $this->dedupKey($row);

                if ($dryRun) {
                    $this->line((string) json_encode([
                        'tenant_id' => $tenantId,
                        'dedup_key' => $dedupKey,
                        'document' => $document,
                    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                    continue;
                }

                $result = $client->ingestDocument($tenantId, $dedupKey, $document);

                if ($result['ok']) {
                    $succeeded++;
                } else {
                    $failed++;
                    Log::warning('kg.ingest_connector_sources.row_failed', [
                        'ingestion_source_id' => $row->id,
                        'sub_institute_id' => $row->sub_institute_id,
                        'result' => $result,
                    ]);
                    $this->warn("Row {$row->id}: " . ($result['error'] ?? ('http_' . $result['status'])));
                }
            }

            return ! $stop;
        }, 'id');

        $this->info(($dryRun ? 'Dry run: ' : '') . "processed={$processed} succeeded={$succeeded} failed={$failed}");

        return self::SUCCESS;
    }

    /**
     * Maps one g2g_ingestion_sources row to the pinned EB `document` shape.
     *
     * Column choices (verified against the live migrations, not guessed):
     *  - title: `page_title` when set (the page's/post's own title — set for 'url' and
     *    connector-synced rows), else `name` (always populated: the uploaded filename for
     *    'file' rows, or the same title/host/connector-name fallback IngestionService
     *    already computed into `name` for 'url' and social rows).
     *  - content: `segments` is `[{ref,text}]` JSON (hidden on the model for serialization
     *    only — direct attribute access is unaffected, no makeVisible() needed); its `text`
     *    values joined, the same pattern OpportunityResearcher::class already uses elsewhere
     *    in this codebase.
     *  - document_type: fixed "KnowledgeAsset". CONFIRMED LIVE BUG, fixed here
     *    (2026-12-25): this used to send `source_platform`/`type` ('blog_feed',
     *    'file', 'url', ...) straight through as `document_type` — EB's
     *    DocumentExtractor::extract() reads that field as the literal
     *    GraphVocabulary::LABEL_FAMILY entity LABEL, not a description. None of
     *    those strings are a real label, so EnrichmentValidator::validateEntity()
     *    rejected every row with "Unknown label" (confirmed: a live tenant-6
     *    ingestion landed in hpbrain_kg_enrichment_ingestion_log with
     *    entities_created=0, rejected_count=1 before this fix; the same row
     *    after this fix: entities_created=1, rejected_count=0). `KnowledgeAsset`
     *    is the one currently-valid label this content qualifies as — same
     *    discipline kg:ingest-content-master (next_lms_erp) and
     *    kg:ingest-hr-activity's fixed "Person" already use. The real
     *    platform/type is not lost: it is folded into `tags`, which
     *    DocumentExtractor does carry into the entity's attributes.
     *  - author: no column captures this directly. When the row came through a connector
     *    (`connector_id` set), the connector's own `name` is used as the closest
     *    author-equivalent (e.g. "Acme Blog Feed"); otherwise left null rather than invented.
     *  - tags: empty for a non-connector row; a connector-synced row carries its real
     *    `source_platform`/`type` here instead of as the (invalid) label above.
     *  - mentions: no column backs this; sent as an empty array per the pinned contract.
     *  - summary: `extracted_summary` when an analysis has already produced one, else null.
     *
     * @param  Collection<int, string>  $connectorNames
     * @return array<string, mixed>
     */
    private function mapDocument(IngestionSource $row, Collection $connectorNames): array
    {
        $title = $row->page_title ?: $row->name;
        $author = $row->connector_id ? $connectorNames->get((int) $row->connector_id) : null;
        $sourceLabel = $row->source_platform ?: $row->type;

        return [
            'document_id' => (string) $row->id,
            'title' => $title,
            'content' => $this->segmentsText($row->segments),
            'document_type' => 'KnowledgeAsset',
            'summary' => $row->extracted_summary ?: null,
            'tags' => $sourceLabel ? [$sourceLabel] : [],
            'author' => $author,
            'mentions' => [],
        ];
    }

    private function segmentsText(?string $segmentsJson): string
    {
        if ($segmentsJson === null || $segmentsJson === '') {
            return '';
        }

        $segments = json_decode($segmentsJson, true);
        if (! is_array($segments)) {
            return '';
        }

        return trim(implode("\n", array_column($segments, 'text')));
    }

    /**
     * `id` is already unique per row and rows are never updated in place after creation, so
     * `id` alone would dedup correctly — but EB's contract wants a value that changes if the
     * row's content ever does, so `retrieved_at` (set for 'url' and connector-synced rows) is
     * included, falling back to `updated_at` (always present, including for 'file' rows,
     * which never set retrieved_at at all).
     */
    private function dedupKey(IngestionSource $row): string
    {
        $timestamp = $row->retrieved_at ?: $row->updated_at;
        $stamp = $timestamp ? $timestamp->toIso8601String() : 'unknown';

        return "g2g_ingestion_source:{$row->id}:{$stamp}";
    }
}
