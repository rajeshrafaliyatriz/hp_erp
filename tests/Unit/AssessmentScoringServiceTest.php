<?php

namespace Tests\Unit;

use App\Services\Competency\AssessmentScoringService;
use App\Services\Competency\RatingWriter;
use App\Services\DeepSeekService;
use PHPUnit\Framework\TestCase;

class AssessmentScoringServiceTest extends TestCase
{
    public function test_multiple_choice_accepts_legacy_letter_and_current_text_answers(): void
    {
        $service = new AssessmentScoringService(
            $this->createMock(DeepSeekService::class),
            $this->createMock(RatingWriter::class),
        );
        $question = (object) [
            'format' => 'mcq',
            'options' => '{"A":"Correct text","B":"Wrong text"}',
            'correct_option' => 'A',
            'max_score' => '2.00',
        ];

        $this->assertSame(2.0, $service->scoreMultipleChoice($question, 'A'));
        $this->assertSame(2.0, $service->scoreMultipleChoice($question, 'Correct text'));
        $this->assertSame(0.0, $service->scoreMultipleChoice($question, 'B'));
    }
}
