<?php

namespace Cr1Probes;

use App\Http\Controllers\Api\Performance\PerformanceReviewController;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Talent\ClosureBe2SelfReviewNoticeTest;

/**
 * CR1-8: BE-2 closed "the manager is told when a self-review reaches them" for TWO doors (the person's own "Send to my manager" and `advance`).
 * There is a third: POST api/performance/reviews/bulk, action `advance`, which HR uses to move a whole cycle. It writes the stage straight onto the rows
 * (PerformanceReviewController.php, `bulk()`), calls neither moveReviewTo nor the new event, and so tells nobody.
 *
 * Re-uses BE-2's own world (setUp of the parent class). Run only this test:
 *   php vendor/phpunit/phpunit/phpunit -c phpunit.xml <this file> --no-coverage --filter test_cr1
 */
class Cr1SelfReviewBulkTest extends ClosureBe2SelfReviewNoticeTest
{
    private function parentPrivate(string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod(ClosureBe2SelfReviewNoticeTest::class, $method);
        $m->setAccessible(true);

        return $m->invoke($this, ...$args);
    }

    public function test_cr1_hr_moving_the_whole_cycle_with_the_bulk_action_tells_no_manager(): void
    {
        $id = $this->parentPrivate('selfReview', $this->asha);

        [$status, $body] = $this->asPerson($this->hema, PerformanceReviewController::class, 'bulk', 'POST', ['ids' => [$id], 'action' => 'advance']);

        $stage = DB::table('s_performance_reviews')->where('id', $id)->value('stage');
        $passedOn = DB::table('g2g_event')->where('type', 'performance.self_review_passed_on')->count();
        $sent = DB::table('g2g_event')->where('type', 'performance.self_review_sent')->count();
        fwrite(STDERR, "\n[CR1-8] bulk advance answered HTTP $status; the review is now at stage '$stage'; self_review_passed_on events: $passedOn; self_review_sent events: $sent; notices in any inbox: "
            . DB::table('g2g_notification')->count() . "\n");

        $this->assertSame(200, $status);
        $this->assertSame('manager_review', $stage, 'the bulk action put the self-review in front of the manager');
        $this->assertSame(1, $passedOn, 'the manager must be told, as on the single advance');
    }
}
