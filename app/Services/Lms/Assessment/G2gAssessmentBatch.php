<?php

namespace App\Services\Lms\Assessment;

use App\Domain\AI\Core\Contracts\ContentSource;
use App\Domain\AI\Core\Contracts\ContentWriter;

/** The assessment counterpart of G2gContentBatch: list pending job roles; generate draft tests only when not a dry run. */
class G2gAssessmentBatch
{
    public function __construct(private readonly ContentSource $source, private readonly ContentWriter $writer)
    {
    }

    public static function make(int $actorId = 0): self
    {
        return new self(new G2gPendingAssessmentSource(), new G2gAssessmentWriter(null, $actorId));
    }

    /** @return array<string,mixed> */
    public function run(int $tenantId, int $limit = 3, bool $dryRun = false): array
    {
        $items = $this->source->pending($tenantId, $limit);

        if ($dryRun) {
            return [
                'status' => 'dry_run',
                'would_generate_count' => count($items),
                'pending_total' => $this->source->countPending($tenantId),
                'items' => $items,
            ];
        }

        $results = [];
        $generated = 0;
        $failed = 0;
        foreach ($items as $item) {
            $res = $this->writer->process($tenantId, $item);
            $results[] = $res;
            if (($res['action'] ?? '') === 'generated_assessment') {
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
