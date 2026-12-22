<?php

namespace App\Services\Lms\Content;

use App\Domain\AI\Core\Contracts\ContentSource;
use App\Domain\AI\Core\Contracts\ContentWriter;

/**
 * The G2G counterpart of K-12's batch loop: take the pending items from the product's source and hand each to its
 * writer. `dryRun` lists what WOULD be generated and calls neither the AI nor the database writer.
 */
class G2gContentBatch
{
    public function __construct(
        private readonly ContentSource $source,
        private readonly ContentWriter $writer,
    ) {
    }

    public static function make(): self
    {
        $pack = new G2gProductPack();

        return new self($pack->contentSource(), $pack->contentWriter());
    }

    /** @return array<string,mixed> */
    public function run(int $tenantId, int $limit = 5, bool $dryRun = false): array
    {
        $items = $this->source->pending($tenantId, $limit);

        if ($dryRun) {
            return [
                'status' => 'dry_run',
                'would_generate_count' => count($items),
                'pending_total' => $this->source->countPending($tenantId),
                'items' => array_map(static fn (array $i) => [
                    'competency_id' => $i['competency_id'] ?? null,
                    'competency_name' => $i['competency_name'] ?? null,
                    'department_name' => $i['department_name'] ?? null,
                    'jobrole_names' => $i['jobrole_names'] ?? [],
                ], $items),
            ];
        }

        $results = [];
        $generated = 0;
        $failed = 0;
        foreach ($items as $item) {
            $res = $this->writer->process($tenantId, $item);
            $results[] = $res;
            if (($res['action'] ?? '') === 'generated_content') {
                $generated++;
            } elseif (($res['status'] ?? '') === 'failed') {
                $failed++;
            }
        }

        return [
            'status' => 'completed',
            'processed_count' => count($items),
            'generated_count' => $generated,
            'failed_count' => $failed,
            'remaining_pending_estimate' => max(0, $this->source->countPending($tenantId)),
            'items' => $results,
        ];
    }
}
