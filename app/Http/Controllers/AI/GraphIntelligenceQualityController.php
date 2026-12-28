<?php

namespace App\Http\Controllers\AI;

use App\Domain\GraphIntelligence\Evaluation\QualityBaseline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Engine 8 ("Graph Intelligence Evaluation and Controlled Self-Improvement") — read-only dashboard.
 *
 * `IntelligenceEvaluateCommand` must only ever run as a dedicated Artisan process — it dispatches real
 * HTTP requests through this app's own kernel, which would run inline on whatever request triggered it
 * (G2G's queue is `sync`) if called from the web. So this controller never invokes it; it only reads the
 * committed `docs/intelligence-api/quality-baseline.json`, the same file `QUALITY_REPORT.md` is generated
 * from by `php artisan intelligence:evaluate --update-baseline`. A metric absent from that file is
 * reported here exactly as `QualityBaseline::compare()` already treats it elsewhere: not measurable yet,
 * never a fabricated 0 or 100.
 */
class GraphIntelligenceQualityController extends AiController
{
    private const BASELINE_PATH = 'docs/intelligence-api/quality-baseline.json';

    /** `GET /knowledge-graph/quality/dashboard` */
    public function dashboard(Request $request): JsonResponse
    {
        $baseline = (new QualityBaseline())->load(base_path(self::BASELINE_PATH));
        $baselineMetrics = is_array($baseline['metrics'] ?? null) ? $baseline['metrics'] : [];

        $metrics = [];
        foreach (QualityBaseline::METRICS as $key => $spec) {
            $value = is_numeric($baselineMetrics[$key] ?? null) ? (float) $baselineMetrics[$key] : null;

            $metrics[] = [
                'key' => $key,
                'area' => $spec['area'],
                'value' => $value,
                'measurable_today' => $spec['measurable_today'],
                'direction' => $spec['direction'],
                'is_gate' => $spec['gate'],
                'gate_breached' => $spec['gate'] && $value !== null && abs($value - ($spec['gate_value'] ?? 0.0)) > 1e-9,
                'unblock_action' => $spec['unblock_action'] ?? null,
            ];
        }

        return $this->success('Graph intelligence quality dashboard.', [
            'available' => $baseline !== null,
            'dataset_version' => $baseline['dataset_version'] ?? QualityBaseline::DATASET_VERSION,
            'generated_at' => $baseline['generated_at'] ?? null,
            'tenant' => $baseline['tenant'] ?? null,
            'metrics' => $metrics,
            'regenerate_command' => 'php artisan intelligence:evaluate --tenant=<id> --update-baseline',
        ]);
    }
}
