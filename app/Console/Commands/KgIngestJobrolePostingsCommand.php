<?php

namespace App\Console\Commands;

use App\Services\Integrations\EbEnrichmentIngestClient;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Phase 2 (G2G side) of the Shared Graph Intelligence gap-closure plan: pushes G2G's
 * tenant job-role postings into the Enterprise Brain Knowledge Graph as `Role` documents,
 * via EbEnrichmentIngestClient::ingestDocument() (/ingest/document, not /ingest/activity —
 * a posting is a document, not an event).
 *
 * Source: `s_user_jobrole` — the TENANT-SCOPED bridge table (confirmed live:
 * sub_institute_id is 0 of 5,110 null). Deliberately NOT the global catalogue tables
 * (`s_jobrole` / `s_jobrole_skills` / `s_jobrole_task`) directly: those have no tenant
 * column at all, so pushing them would have no tenant to push them AS.
 *
 * `s_user_jobrole.catalogue_jobrole_id` links back to `s_jobrole.id` when the tenant's
 * role was adopted from the shared catalogue (confirmed live: 4,580 of 5,110 resolve;
 * the other 530 are tenant-authored roles with no catalogue counterpart, per
 * 2026_09_19_190000_link_tenant_jobroles_to_catalogue.php's own docblock — NULL there is
 * correct, not missing data). When it resolves, the catalogue's own description plus a
 * few representative skills/tasks (joined on the catalogue's natural key) are folded in.
 *
 * Chunked by id (chunkById, following this repo's DocumentsPurgeTrash/
 * PurgeIdmsTrash/KgIngestConnectorSourcesCommand convention). A per-row failure is
 * logged and counted, never aborts the batch.
 */
class KgIngestJobrolePostingsCommand extends Command
{
    protected $signature = 'kg:ingest-jobrole-postings
                            {--tenant= : Only this sub_institute_id (default: every tenant, each row under its own)}
                            {--batch=500 : chunkById page size}
                            {--limit=0 : Stop after this many rows total (0 = no limit)}
                            {--dry-run : Print the mapped Enterprise Brain payloads; make no HTTP calls}';

    protected $description = 'Ingest s_user_jobrole rows (tenant job postings) into the Enterprise Brain Knowledge Graph as Role documents';

    /**
     * Catalogue enrichment, memoised per s_jobrole.id for the life of the command run —
     * the same catalogue role is adopted by many tenants, so without this a long run would
     * re-query the same handful of catalogue rows over and over.
     *
     * @var array<int, array{description: ?string, skills: array<int, string>, tasks: array<int, string>}>
     */
    private array $catalogueCache = [];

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

        $query = DB::table('s_user_jobrole')->whereNull('deleted_at');
        if ($tenant !== null && $tenant !== '') {
            $query->where('sub_institute_id', (int) $tenant);
        }

        $processed = 0;
        $succeeded = 0;
        $failed = 0;
        $stop = false;

        $query->orderBy('id')->chunkById($batchSize, function (Collection $rows) use (
            $client, $dryRun, $limit, &$processed, &$succeeded, &$failed, &$stop
        ) {
            foreach ($rows as $row) {
                if ($limit > 0 && $processed >= $limit) {
                    $stop = true;

                    return false;
                }

                $processed++;
                $tenantId = (string) $row->sub_institute_id;
                $document = $this->mapDocument($row);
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
                    Log::warning('kg.ingest_jobrole_postings.row_failed', [
                        's_user_jobrole_id' => $row->id,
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
     * Maps one s_user_jobrole row to the pinned EB `document` shape.
     *
     * Column choices (verified against `SHOW COLUMNS FROM s_user_jobrole` on the live
     * host, not guessed — the table has no job_title/title/role_name column at all; the
     * posting's own name lives in `jobrole`, the same column name the catalogue table
     * uses):
     *  - title: `jobrole`.
     *  - document_type: fixed "Role" — a real GraphVocabulary::LABEL_FAMILY-adjacent
     *    document_type EB recognises for job-role postings specifically, per the
     *    integration contract (the generic KnowledgeAsset fallback is for everything else).
     *  - content: `responsibilities` / `benefits` / `company_information`, whichever are
     *    actually populated, joined; on this host today all three are NULL on every one
     *    of the 5,110 rows (job_level is the only one of the "richer" fields with any data
     *    at all — 70 rows), so for most rows this starts as "". When catalogue_jobrole_id
     *    resolves, the catalogue's own `description` plus a few representative skills/
     *    tasks are appended, which is often the only real content a row gets.
     *  - tags: `keyword_tags` parsed as JSON array if it decodes to one, else split on
     *    commas — in practice NULL on every row today, so tags is usually just whatever
     *    catalogue skill names get folded in.
     *  - summary: `job_level` / `location` / `salary_range` folded into one short string,
     *    omitted (null) when none of the three are populated.
     *
     * @return array<string, mixed>
     */
    private function mapDocument(object $row): array
    {
        $tags = $this->parseKeywordTags($row->keyword_tags ?? null);
        $contentParts = array_values(array_filter([
            $this->trimOrNull($row->responsibilities ?? null),
            $this->trimOrNull($row->benefits ?? null),
            $this->trimOrNull($row->company_information ?? null),
        ]));

        $catalogueJobroleId = $row->catalogue_jobrole_id ?? null;
        if ($catalogueJobroleId !== null) {
            $enrichment = $this->catalogueEnrichment((int) $catalogueJobroleId);

            if ($enrichment['description'] !== null) {
                $contentParts[] = 'Catalogue role description: ' . $enrichment['description'];
            }
            if ($enrichment['skills'] !== []) {
                $contentParts[] = 'Key skills: ' . implode(', ', $enrichment['skills']);
                $tags = array_values(array_unique(array_merge($tags, $enrichment['skills'])));
            }
            if ($enrichment['tasks'] !== []) {
                $contentParts[] = 'Key tasks: ' . implode(', ', $enrichment['tasks']);
            }
        }

        return [
            'document_id' => (string) $row->id,
            'title' => (string) $row->jobrole,
            'content' => implode("\n\n", $contentParts),
            'document_type' => 'Role',
            'summary' => $this->buildSummary($row),
            'tags' => $tags,
            'author' => null,
            'mentions' => [],
        ];
    }

    /**
     * `s_jobrole` has no synthetic id-only key worth relying on for skills/tasks — its own
     * natural key (confirmed live columns) is (sector, track, jobrole), which
     * `s_jobrole_skills` and `s_jobrole_task` both carry too. Capped at 5 of each: "a few
     * representative skills/tasks is enough" per the integration contract, not a full dump.
     *
     * @return array{description: ?string, skills: array<int, string>, tasks: array<int, string>}
     */
    private function catalogueEnrichment(int $catalogueJobroleId): array
    {
        if (array_key_exists($catalogueJobroleId, $this->catalogueCache)) {
            return $this->catalogueCache[$catalogueJobroleId];
        }

        $catalogue = DB::table('s_jobrole')->where('id', $catalogueJobroleId)->first();

        if ($catalogue === null) {
            return $this->catalogueCache[$catalogueJobroleId] = [
                'description' => null,
                'skills' => [],
                'tasks' => [],
            ];
        }

        $skills = DB::table('s_jobrole_skills')
            ->where('sector', $catalogue->sector)
            ->where('track', $catalogue->track)
            ->where('jobrole', $catalogue->jobrole)
            ->orderBy('id')
            ->limit(5)
            ->pluck('skill')
            ->filter(fn ($skill) => $skill !== null && $skill !== '')
            ->values()
            ->all();

        $tasks = DB::table('s_jobrole_task')
            ->where('sector', $catalogue->sector)
            ->where('track', $catalogue->track)
            ->where('jobrole', $catalogue->jobrole)
            ->orderBy('id')
            ->limit(5)
            ->pluck('task')
            ->filter(fn ($task) => $task !== null && $task !== '')
            ->values()
            ->all();

        return $this->catalogueCache[$catalogueJobroleId] = [
            'description' => $this->trimOrNull($catalogue->description ?? null),
            'skills' => $skills,
            'tasks' => $tasks,
        ];
    }

    private function buildSummary(object $row): ?string
    {
        $parts = array_values(array_filter([
            $this->trimOrNull($row->job_level ?? null) !== null ? 'Level: ' . trim((string) $row->job_level) : null,
            $this->trimOrNull($row->location ?? null) !== null ? 'Location: ' . trim((string) $row->location) : null,
            $this->trimOrNull($row->salary_range ?? null) !== null ? 'Salary: ' . trim((string) $row->salary_range) : null,
        ]));

        return $parts === [] ? null : implode(' | ', $parts);
    }

    /**
     * `keyword_tags` is a mediumtext column with no enforced format. Tries JSON first
     * (an array of strings); falls back to a comma-delimited list, which is the more
     * likely hand-entered shape. Either way, blank entries are dropped.
     *
     * @return array<int, string>
     */
    private function parseKeywordTags(?string $raw): array
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return array_values(array_filter(array_map(
                fn ($tag) => trim((string) $tag),
                $decoded
            ), fn ($tag) => $tag !== ''));
        }

        return array_values(array_filter(array_map('trim', explode(',', $raw)), fn ($tag) => $tag !== ''));
    }

    private function trimOrNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function dedupKey(object $row): string
    {
        return "s_user_jobrole:{$row->id}";
    }
}
