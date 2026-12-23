<?php

namespace Tests\Feature\Performance;

use App\Models\Performance\PerformanceReview;
use App\Services\Competency\ProficiencyService;
use App\Services\Dashboard\MeDashboardService;

/**
 * The "My performance" card of the employee's home page (MeDashboardService::performance), 23 Dec 2026.
 *
 * The cold review made the Performance module hold back, on every path, what is still being decided about a person (the manager's rating, the overall rating and its words) until the review is
 * completed. BE-A's report found the same facts leaving by a path nobody had listed: this card, on the first screen an employee opens, sent `overall`, `label` and `manager` of the person's latest
 * review at every stage. The person's OWN rating stays theirs.
 */
class MeDashboardOwnReviewHeldBackTest extends OwnReviewWorldTestCase
{
    private function card(int $userId): array
    {
        return (new MeDashboardService(app(ProficiencyService::class)))->performance(self::ORG, $userId);
    }

    public function test_an_unfinished_review_gives_the_card_none_of_what_is_still_being_decided_about_the_person(): void
    {
        $this->review($this->asha, 'calibration');

        $card = $this->card($this->asha);

        $this->assertSame('calibration', $card['review']['stage'], 'the stage is still told: it is where the review stands');
        $this->assertNull($card['review']['overall']);
        $this->assertNull($card['review']['label']);
        $this->assertNull($card['review']['manager']);
        $this->assertSame(3.0, $card['review']['self'], 'their own rating is theirs');
        $this->assertNothingHeldBackIn($card, 'the employee home card');
    }

    public function test_every_stage_before_completed_holds_it_back(): void
    {
        foreach (PerformanceReview::STAGES as $stage) {
            if ($stage === 'completed') {
                continue;
            }

            $this->review($this->asha, $stage);
            $card = $this->card($this->asha);

            $this->assertSame($stage, $card['review']['stage']);
            $this->assertNull($card['review']['overall'], "overall at the stage {$stage}");
            $this->assertNull($card['review']['label'], "label at the stage {$stage}");
            $this->assertNull($card['review']['manager'], "manager rating at the stage {$stage}");
        }
    }

    public function test_a_completed_review_shows_what_was_decided(): void
    {
        $this->review($this->asha, 'completed');

        $card = $this->card($this->asha);

        $this->assertSame(4.37, $card['review']['overall']);
        $this->assertSame('Exceeds Hidden', $card['review']['label']);
        $this->assertSame(3.77, $card['review']['manager']);
        $this->assertSame(3.0, $card['review']['self']);
    }

    public function test_it_is_the_latest_review_that_counts_so_a_new_cycle_holds_back_again(): void
    {
        $this->review($this->asha, 'completed');
        $this->review($this->asha, 'manager_review');

        $card = $this->card($this->asha);

        $this->assertSame('manager_review', $card['review']['stage']);
        $this->assertNull($card['review']['overall'], 'last year\'s rating is not this card\'s answer while this year\'s is being decided');
    }

    public function test_no_review_at_all_is_unchanged(): void
    {
        $card = $this->card($this->ravi);

        $this->assertNull($card['review']);
        $this->assertSame(0, $card['goals']);
        $this->assertNotNull($card['empty_reason']);
    }
}
