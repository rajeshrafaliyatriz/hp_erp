<?php

namespace Tests\Unit;

use App\Services\Competency\AssessmentOptionNormalizer;
use PHPUnit\Framework\TestCase;

class AssessmentOptionNormalizerTest extends TestCase
{
    public function test_legacy_option_map_becomes_a_list_and_letter_becomes_text(): void
    {
        $normalized = AssessmentOptionNormalizer::question(
            '{"A":"They test it reliably.","B":"They read about it."}',
            'A',
        );

        $this->assertSame(['They test it reliably.', 'They read about it.'], $normalized['options']);
        $this->assertSame('They test it reliably.', $normalized['correct']);
        $this->assertSame('They test it reliably.', AssessmentOptionNormalizer::answerText('A', '{"A":"They test it reliably.","B":"They read about it."}'));
    }

    public function test_current_list_and_full_text_are_preserved(): void
    {
        $normalized = AssessmentOptionNormalizer::question(
            '["Yes","No"]',
            'Yes',
        );

        $this->assertSame(['Yes', 'No'], $normalized['options']);
        $this->assertSame('Yes', $normalized['correct']);
        $this->assertSame('No', AssessmentOptionNormalizer::answerText('No', '["Yes","No"]'));
    }
}
