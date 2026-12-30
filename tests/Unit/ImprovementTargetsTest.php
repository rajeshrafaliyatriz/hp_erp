<?php

namespace Tests\Unit;

use App\Domain\AI\Improvement\ImprovementTarget;
use App\Domain\AI\Improvement\SampleCases;
use App\Domain\AI\Improvement\Scorer;
use Tests\TestCase;

/** Every built-in G2G agent has its prompt, and every shipped sample case is well formed. */
class ImprovementTargetsTest extends TestCase
{
    public function test_targets_have_prompts_and_valid_samples(): void
    {
        $seen = 0;
        foreach ((array) config('ai.improvement.targets') as $class) {
            $target = app($class);
            $this->assertInstanceOf(ImprovementTarget::class, $target);
            $this->assertStringContainsString('JSON', $target->basePrompt());
            if ($target instanceof SampleCases) {
                $inputs = [];
                foreach ($target->sampleCases() as $case) {
                    Scorer::validate($case['checks']);
                    $inputs[] = $case['input'];
                    $seen++;
                }
                $this->assertSame($inputs, array_values(array_unique($inputs)));
            }
        }
        $this->assertSame(28, $seen);
    }
}
