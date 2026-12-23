<?php

namespace App\Console\Commands;

use App\Services\Integrations\EbEnrichmentIngestClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Self-Evolving KG phase 2 (G2G) — pushes already-persisted
 * g2g_competency_relationship_candidates rows into EB's centralized
 * relationship-recommendations store, via
 * EbEnrichmentIngestClient::ingestRelationship() — the same shared
 * endpoint K-12's own `kg:push-pal-relationships-to-eb` pushes to
 * (`source_product` distinguishes the two there).
 *
 *   php artisan g2g:push-competency-relationships-to-eb --dry-run
 *   php artisan g2g:push-competency-relationships-to-eb --tenant=41 --limit=50
 */
class PushCompetencyRelationshipsToEbCommand extends Command
{
    protected $signature = 'g2g:push-competency-relationships-to-eb
        {--tenant= : restrict to one sub_institute_id and use it as every row\'s EB tenantId}
        {--batch=500 : rows per chunk}
        {--limit=0 : stop after N rows (0 = all)}
        {--dry-run : map and print payloads, call EB for nothing}';

    protected $description = 'Push g2g_competency_relationship_candidates rows into EB\'s centralized relationship-recommendations store';

    public function handle(EbEnrichmentIngestClient $client): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $tenantOption = $this->option('tenant') !== null && $this->option('tenant') !== ''
            ? (string) $this->option('tenant')
            : null;
        $batch = max(1, (int) $this->option('batch'));
        $limit = (int) $this->option('limit');

        if (! $dryRun && ! $client->isConfigured()) {
            $this->error('EbEnrichmentIngestClient is not configured (cross_product.jwt_secret / cross_product.eb_base_url).');
            $this->line('Set CROSS_PRODUCT_JWT_SECRET and HPBRAIN_API_URL, or re-run with --dry-run.');

            return self::FAILURE;
        }

        $query = DB::table('g2g_competency_relationship_candidates')->orderBy('id');
        if ($tenantOption !== null) {
            $query->where('sub_institute_id', $tenantOption);
        }

        $total = (clone $query)->count();
        $this->info('g2g:push-competency-relationships-to-eb'.($dryRun ? ' (DRY RUN)' : ''));
        $this->line('  scope: '.($tenantOption !== null ? "tenant {$tenantOption}" : 'all tenants')." — {$total} row(s) in scope");

        $counts = ['seen' => 0, 'processed' => 0, 'deduped' => 0, 'failed' => 0];
        $stop = false;

        $query->chunkById($batch, function ($rows) use (&$counts, &$stop, $client, $dryRun, $limit) {
            foreach ($rows as $row) {
                if ($limit > 0 && $counts['seen'] >= $limit) {
                    $stop = true;

                    return false;
                }

                $counts['seen']++;
                $tenantId = (string) $row->sub_institute_id;
                [$dedupKey, $relationship] = $this->mapRow($row);

                if ($dryRun) {
                    $this->line(sprintf('  [dry-run] tenant=%s dedup_key=%s relationship=%s', $tenantId, $dedupKey, json_encode($relationship, JSON_UNESCAPED_SLASHES)));
                    $counts['processed']++;

                    continue;
                }

                try {
                    $result = $client->ingestRelationship($tenantId, $dedupKey, $relationship);
                } catch (Throwable $e) {
                    $counts['failed']++;
                    $this->warn("  candidate#{$row->id}: unexpected failure — {$e->getMessage()}");

                    continue;
                }

                if (! $result['ok']) {
                    $counts['failed']++;
                    $this->warn("  candidate#{$row->id}: {$result['error']}");

                    continue;
                }

                $status = (string) ($result['data']['status'] ?? 'processed');
                $status === 'deduped' ? $counts['deduped']++ : $counts['processed']++;
            }

            return ! $stop;
        }, 'id');

        $this->line(str_repeat('-', 60));
        $this->table(['seen', 'processed', 'deduped', 'failed'], [[$counts['seen'], $counts['processed'], $counts['deduped'], $counts['failed']]]);

        if ($dryRun) {
            $this->comment('Dry run — nothing was sent to EB. Re-run without --dry-run to ingest for real.');
        }

        return $counts['failed'] > 0 && ! $dryRun ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{0:string,1:array<string,mixed>} [dedupKey, relationship] */
    private function mapRow(object $row): array
    {
        $evidence = ! empty($row->evidence) ? (json_decode((string) $row->evidence, true) ?: []) : [];

        $relationship = [
            'relationship_id' => 'g2g_competency_relationship_candidates:'.$row->id,
            'source_label' => (string) $row->source_label,
            'source_id' => (string) $row->source_uid,
            'target_label' => (string) $row->target_label,
            'target_id' => (string) $row->target_uid,
            'type' => (string) $row->relationship_type,
            'confidence' => $row->confidence !== null ? (float) $row->confidence : null,
            'discovery_method' => (string) $row->discovery_method,
            'evidence' => $evidence,
            'review_status' => strtolower((string) $row->status) === 'approved' ? 'approved' : 'draft',
            'tagged_by' => 'ai',
            'scope' => ['tenant_id' => (string) $row->sub_institute_id],
        ];

        $dedupKey = sprintf('g2g_competency_relationship_candidates:%d:%s', $row->id, (string) ($row->updated_at ?? ''));

        return [$dedupKey, $relationship];
    }
}
