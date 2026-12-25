<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\GraphIntelligence\Evaluation;

use App\Domain\GraphIntelligence\Evaluation\QualityBaseline;
use Tests\TestCase;

/**
 * Pure unit coverage, no database, no HTTP — `QualityBaseline::compare()`'s
 * direction-aware comparison logic, and the registry's own internal
 * consistency (every metric declared with the fields `compare()`/the
 * reporting code actually reads).
 */
class QualityBaselineTest extends TestCase
{
    private QualityBaseline $baseline;

    protected function setUp(): void
    {
        parent::setUp();
        $this->baseline = new QualityBaseline();
    }

    public function test_every_registered_metric_has_the_fields_compare_depends_on(): void
    {
        foreach (QualityBaseline::METRICS as $key => $spec) {
            $this->assertArrayHasKey('area', $spec, "{$key}: missing area");
            $this->assertArrayHasKey('direction', $spec, "{$key}: missing direction");
            $this->assertContains($spec['direction'], ['up', 'down', null], "{$key}: direction must be up|down|null");
            $this->assertArrayHasKey('gate', $spec, "{$key}: missing gate");
            $this->assertArrayHasKey('tolerance', $spec, "{$key}: missing tolerance");
            $this->assertArrayHasKey('measurable_today', $spec, "{$key}: missing measurable_today");

            if ($spec['gate']) {
                $this->assertArrayHasKey('gate_value', $spec, "{$key}: gate=true requires gate_value");
            }

            if (! $spec['measurable_today']) {
                $this->assertArrayHasKey('unblock_action', $spec, "{$key}: measurable_today=false requires an unblock_action");
                $this->assertNotSame('', trim((string) $spec['unblock_action']), "{$key}: unblock_action must not be empty");
            }
        }
    }

    public function test_a_metric_absent_from_the_current_run_is_not_measurable_regardless_of_baseline(): void
    {
        $report = $this->baseline->compare([], ['dataset_version' => QualityBaseline::DATASET_VERSION, 'metrics' => ['isolation.case_pass_rate' => 1.0]]);

        $this->assertSame('not_measurable', $report['isolation.case_pass_rate']['status']);
        $this->assertNull($report['isolation.case_pass_rate']['current']);
        // The baseline value is still surfaced for context, never discarded.
        $this->assertSame(1.0, $report['isolation.case_pass_rate']['baseline']);
    }

    public function test_a_measurable_today_false_metric_carries_its_unblock_action_when_absent(): void
    {
        $report = $this->baseline->compare([], null);

        $this->assertSame('not_measurable', $report['evidence_rag.live_answer_quality']['status']);
        $this->assertNotNull($report['evidence_rag.live_answer_quality']['unblock_action']);
        $this->assertStringContainsString('ai_api_keys', $report['evidence_rag.live_answer_quality']['unblock_action']);
    }

    public function test_no_baseline_on_first_run(): void
    {
        $report = $this->baseline->compare(['isolation.case_pass_rate' => 1.0], null);

        $this->assertSame('no_baseline', $report['isolation.case_pass_rate']['status']);
        $this->assertSame(1.0, $report['isolation.case_pass_rate']['current']);
        $this->assertNull($report['isolation.case_pass_rate']['baseline']);
    }

    public function test_a_gate_metric_breaches_regardless_of_baseline_or_tolerance(): void
    {
        $report = $this->baseline->compare(['isolation.case_pass_rate' => 0.98], null);

        $this->assertSame('gate_breach', $report['isolation.case_pass_rate']['status']);
    }

    public function test_an_up_metric_improving_beyond_tolerance_is_reported_improved(): void
    {
        $baseline = ['dataset_version' => QualityBaseline::DATASET_VERSION, 'metrics' => ['context_graph.explainable_recommendation_rate' => 0.5]];
        $report = $this->baseline->compare(['context_graph.explainable_recommendation_rate' => 0.8], $baseline);

        $this->assertSame('improved', $report['context_graph.explainable_recommendation_rate']['status']);
        $this->assertSame(0.3, $report['context_graph.explainable_recommendation_rate']['delta']);
    }

    public function test_an_up_metric_dropping_beyond_tolerance_is_reported_regressed(): void
    {
        $baseline = ['dataset_version' => QualityBaseline::DATASET_VERSION, 'metrics' => ['context_graph.explainable_recommendation_rate' => 0.8]];
        $report = $this->baseline->compare(['context_graph.explainable_recommendation_rate' => 0.5], $baseline);

        $this->assertSame('regressed', $report['context_graph.explainable_recommendation_rate']['status']);
    }

    public function test_a_down_is_better_metric_rising_beyond_tolerance_is_reported_regressed(): void
    {
        $baseline = ['dataset_version' => QualityBaseline::DATASET_VERSION, 'metrics' => ['relationship.candidate_review_backlog' => 24.0]];
        $report = $this->baseline->compare(['relationship.candidate_review_backlog' => 40.0], $baseline);

        $this->assertSame('regressed', $report['relationship.candidate_review_backlog']['status']);
    }

    public function test_a_down_is_better_metric_falling_beyond_tolerance_is_reported_improved(): void
    {
        $baseline = ['dataset_version' => QualityBaseline::DATASET_VERSION, 'metrics' => ['relationship.candidate_review_backlog' => 24.0]];
        $report = $this->baseline->compare(['relationship.candidate_review_backlog' => 2.0], $baseline);

        $this->assertSame('improved', $report['relationship.candidate_review_backlog']['status']);
    }

    public function test_a_delta_within_tolerance_is_unchanged_not_a_regression(): void
    {
        $baseline = ['dataset_version' => QualityBaseline::DATASET_VERSION, 'metrics' => ['relationship.candidate_review_backlog' => 24.0]];
        $report = $this->baseline->compare(['relationship.candidate_review_backlog' => 25.0], $baseline);

        $this->assertSame('unchanged', $report['relationship.candidate_review_backlog']['status']);
    }

    public function test_a_dataset_version_mismatch_is_incomparable_not_silently_diffed(): void
    {
        $baseline = ['dataset_version' => '0.0.1', 'metrics' => ['isolation.case_pass_rate' => 1.0]];
        $report = $this->baseline->compare(['isolation.case_pass_rate' => 1.0], $baseline);

        $this->assertSame('incomparable', $report['isolation.case_pass_rate']['status']);
    }

    public function test_save_then_load_round_trips(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'quality-baseline-test-') . '.json';

        try {
            // 0.75, not 1.0 — json_encode(1.0) serialises as "1" (no
            // JSON_PRESERVE_ZERO_FRACTION), which would decode back as an
            // int and make a strict float assertion fail for a reason
            // unrelated to what this test checks (round-tripping at all).
            $this->baseline->save($path, ['isolation.case_pass_rate' => 0.75], 1);
            $loaded = $this->baseline->load($path);

            $this->assertSame(QualityBaseline::DATASET_VERSION, $loaded['dataset_version']);
            $this->assertSame(1, $loaded['tenant']);
            $this->assertSame(0.75, $loaded['metrics']['isolation.case_pass_rate']);
        } finally {
            @unlink($path);
        }
    }

    public function test_load_returns_null_for_a_missing_file(): void
    {
        $this->assertNull($this->baseline->load(sys_get_temp_dir() . '/does-not-exist-' . uniqid() . '.json'));
    }
}
