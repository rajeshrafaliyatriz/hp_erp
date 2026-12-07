<?php

namespace Tests\Unit;

use App\Support\Competency\RatingSubjectRule;
use PHPUnit\Framework\TestCase;

/** QF7 / DEC8 - the HR rating path refuses a rating whose subject is the caller (10 such ratings exist on tenant 6). */
class RatingSubjectRuleTest extends TestCase
{
    public function test_rating_your_own_record_through_the_hr_panel_is_refused_with_a_message_that_says_where_to_go(): void
    {
        $message = RatingSubjectRule::refusal(28, 28);

        $this->assertNotNull($message);
        $this->assertStringContainsString('My Capability', $message);
        $this->assertStringContainsString('self-rating', $message);
    }

    public function test_rating_someone_else_is_allowed(): void
    {
        $this->assertNull(RatingSubjectRule::refusal(28, 63));
        $this->assertNull(RatingSubjectRule::refusal(63, 28));
    }

    public function test_an_unknown_caller_is_never_treated_as_rating_themselves(): void
    {
        $this->assertNull(RatingSubjectRule::refusal(0, 0));
        $this->assertNull(RatingSubjectRule::refusal(-1, -1));
    }
}
