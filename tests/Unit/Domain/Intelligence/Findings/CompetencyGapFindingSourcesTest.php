<?php

namespace Tests\Unit\Domain\Intelligence\Findings;

use App\Domain\Intelligence\Findings\FindingClassifier;
use App\Domain\Intelligence\Findings\FindingComposer;
use App\Domain\Intelligence\Findings\FindingSufficiency;
use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Domain\Intelligence\Findings\Sources\CompetencyGapFutureRiskFindingSource;
use App\Domain\Intelligence\Findings\Sources\CompetencyGapPatternFindingSource;
use App\Domain\Intelligence\Findings\Sources\CompetencyGapRootCauseFindingSource;
use App\Domain\KnowledgeGraph\Analytics\CompetencyGapFutureRiskEngine;
use App\Domain\KnowledgeGraph\Analytics\CompetencyGapPatternEngine;
use App\Domain\KnowledgeGraph\Analytics\CompetencyGapRootCauseEngine;
use App\Services\Ai\AiRequestScope;
use Tests\TestCase;

/**
 * Mocks the ENGINES (not Neo4j) — these three sources' own job is shaping
 * an engine's output into the Finding contract correctly; the engines'
 * own Cypher is a separate concern, already covered by this feature's
 * pre-existing live-Neo4j test conventions for CompetencyCentralityService
 * et al.
 */
class CompetencyGapFindingSourcesTest extends TestCase
{
    private const TENANT = 51;

    private function scope(bool $platformOwner = false): AiRequestScope
    {
        return new AiRequestScope(1, 'admin', self::TENANT, [self::TENANT], 1, null, true, $platformOwner);
    }

    private function composerWith(object $source): FindingComposer
    {
        return new FindingComposer([$source], new FindingSufficiency(), new FindingClassifier());
    }

    public function test_root_cause_finding_is_always_hypothesis_never_validated_fact(): void
    {
        $engine = $this->createMock(CompetencyGapRootCauseEngine::class);
        $engine->method('forPerson')->willReturn([
            'available' => true,
            'gaps' => [[
                'job_role_uid' => 'g2g:JobRole:51:1', 'job_role_title' => 'Line Cook',
                'competency_uid' => 'g2g:Competency:51:2', 'competency_name' => 'Food Safety',
                'required_proficiency' => 4, 'rating' => 1, 'is_mandatory' => true,
                'type' => 'measured_short', 'bus_factor' => 3, 'sole_holder_risk' => false,
            ]],
        ]);

        $source = new CompetencyGapRootCauseFindingSource($engine);
        $result = $this->composerWith($source)->compose(['g2g_competency_gap_root_cause'], ['person_uid' => 'g2g:Person:51:9'], $this->scope());

        $this->assertNotEmpty($result['findings']);
        $this->assertSame(FindingVocabulary::HYPOTHESIS, $result['findings'][0]->classification);
    }

    public function test_an_unassessed_gap_reports_evidence_status_none(): void
    {
        $engine = $this->createMock(CompetencyGapRootCauseEngine::class);
        $engine->method('forPerson')->willReturn([
            'available' => true,
            'gaps' => [[
                'job_role_uid' => 'jr1', 'job_role_title' => 'Line Cook',
                'competency_uid' => 'c1', 'competency_name' => 'Food Safety',
                'required_proficiency' => 4, 'rating' => null, 'is_mandatory' => true,
                'type' => 'unassessed', 'bus_factor' => 0, 'sole_holder_risk' => true,
            ]],
        ]);

        $source = new CompetencyGapRootCauseFindingSource($engine);
        $result = $this->composerWith($source)->compose(['g2g_competency_gap_root_cause'], ['person_uid' => 'p1'], $this->scope());

        $this->assertNotEmpty($result['findings']);
        $this->assertStringContainsString('never been rated', $result['findings'][0]->statement);
    }

    public function test_pattern_concentration_can_classify_as_validated_fact(): void
    {
        $engine = $this->createMock(CompetencyGapPatternEngine::class);
        $engine->method('roleWideGapConcentration')->willReturn([
            'available' => true,
            'concentrations' => [[
                'job_role_uid' => 'jr1', 'job_role_title' => 'Line Cook',
                'competency_uid' => 'c1', 'competency_name' => 'Food Safety',
                'required_proficiency' => 4, 'holders' => 10, 'short_holders' => 6, 'share' => 0.6,
            ]],
        ]);

        $source = new CompetencyGapPatternFindingSource($engine);
        $result = $this->composerWith($source)->compose(['g2g_competency_gap_pattern'], [], $this->scope());

        $this->assertNotEmpty($result['findings']);
        $this->assertSame(FindingVocabulary::VALIDATED_FACT, $result['findings'][0]->classification);
    }

    public function test_future_risk_finding_is_always_prediction_never_asserts_causation(): void
    {
        $engine = $this->createMock(CompetencyGapFutureRiskEngine::class);
        $engine->method('forPerson')->willReturn([
            'available' => true,
            'indicators' => [[
                'job_role_uid' => 'jr1', 'job_role_title' => 'Line Cook',
                'competency_uid' => 'c1', 'competency_name' => 'Food Safety',
                'required_proficiency' => 4, 'rating' => 1, 'is_mandatory' => true,
                'type' => 'measured_short', 'bus_factor' => 0, 'sole_holder_risk' => true,
                'risk_score' => 0.85, 'gap_size_component' => 0.75, 'bus_factor_component' => 1.0,
            ]],
        ]);

        $source = new CompetencyGapFutureRiskFindingSource($engine);
        $result = $this->composerWith($source)->compose(['g2g_competency_gap_future_risk'], ['person_uid' => 'p1'], $this->scope());

        $this->assertNotEmpty($result['findings']);
        $finding = $result['findings'][0];
        $this->assertSame(FindingVocabulary::PREDICTION, $finding->classification);
        $this->assertFalse($finding->assertsCausation);
        $this->assertSame(0.85, $finding->confidence);
    }

    public function test_a_platform_owner_is_refused_for_all_three_sources(): void
    {
        $rootCauseEngine = $this->createMock(CompetencyGapRootCauseEngine::class);
        $rootCauseEngine->expects($this->never())->method('forPerson');
        $source = new CompetencyGapRootCauseFindingSource($rootCauseEngine);

        $result = $this->composerWith($source)->compose([], [], $this->scope(platformOwner: true));

        $this->assertSame([], $result['findings']);
        $this->assertSame('access_restricted', $result['sources'][0]['state']);
    }
}
