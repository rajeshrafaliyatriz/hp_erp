<?php

namespace Tests\Feature\Performance;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Http\Controllers\Api\Performance\PerformanceReviewController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "Send to my manager" (23 Dec 2026, the owner's "yes"): the person a review is about moves their OWN review from the self-review stage to the manager's.
 *
 * Until now only HR or a manager could do it (`advance`, route gate `profile:admin,hr,manager`), so an Employee who had written their self-review could not hand it over: it waited for
 * somebody else to press a button. The new route has no profile gate on purpose; the method itself answers 403 to everybody but the person the review is about. What it does on success is
 * EXACTLY the step `advance()` takes from the self-review stage (they share one private method), with one difference: it never takes a rating from the request.
 */
class SendSelfReviewToManagerTest extends OwnReviewWorldTestCase
{
    /** A review at the self-review stage the way the product has it: nothing of the manager's side yet. */
    private function selfReview(int $person, array $over = []): int
    {
        return $this->review($person, 'self_review', $over + [
            'status' => 'pending', 'self_rating' => 3.5, 'self_comments' => 'My own words about my year.',
            'manager_rating' => null, 'calibrated_rating' => null, 'overall_rating' => null, 'overall_rating_label' => null,
            'potential_rating' => null, 'potential_rating_label' => null, 'manager_comments' => null,
        ]);
    }

    private function send(int $caller, int $reviewId): array
    {
        return $this->asPerson($caller, PerformanceReviewController::class, 'sendToManager', 'POST', [], ['id' => $reviewId]);
    }

    private function row(int $reviewId): object
    {
        return DB::table('s_performance_reviews')->where('id', $reviewId)->first();
    }

    private function activityLines(int $reviewId): int
    {
        return DB::table('s_performance_activity_log')->where('review_id', $reviewId)->count();
    }

    // ── the success path ────────────────────────────────────────────────────────

    public function test_the_person_sends_their_saved_self_review_to_their_manager(): void
    {
        $id = $this->selfReview($this->asha);

        [$status, $json] = $this->send($this->asha, $id);

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['status']);
        $this->assertSame('Your self-review has been sent to your manager.', $json['message']);
        $this->assertArrayNotHasKey('already_sent', $json);
        $this->assertSame('manager_review', $json['data']['stage']);
        $this->assertFalse($json['data']['can_self_review'], 'the person cannot write it any more');
        $this->assertSame(5, $json['data']['rating_scale']);

        $after = $this->row($id);
        $this->assertSame('manager_review', $after->stage);
        $this->assertSame('in_progress', $after->status);
        $this->assertNotNull($after->self_submitted_at, 'the self-review is stamped as submitted');
        $this->assertEquals(3.5, $after->self_rating, 'what the person saved is untouched');
        $this->assertSame('My own words about my year.', $after->self_comments);
        $this->assertSame($this->asha, (int) $after->updated_by);
        $this->assertEquals(3.5, $after->overall_rating, 'until a manager rates, the rating shown in the table is the self rating (what advance() has always done)');
        $this->assertNotNull($after->overall_rating_label);
        $this->assertSame(1, $this->activityLines($id), 'one line in the activity feed');
        $this->assertSame('sent their self-review to their manager', DB::table('s_performance_activity_log')->where('review_id', $id)->value('description'), 'in its own words, read after the name of the person');
        $this->assertSame($this->asha, (int) DB::table('s_performance_activity_log')->where('review_id', $id)->value('user_id'), 'the actor is the person');
    }

    public function test_a_rating_alone_is_enough_and_so_are_comments_alone(): void
    {
        $ratingOnly = $this->selfReview($this->asha, ['self_comments' => null]);
        $commentsOnly = $this->selfReview($this->ravi, ['self_rating' => null, 'self_comments' => 'Only words.']);

        $this->assertSame(200, $this->send($this->asha, $ratingOnly)[0]);
        $this->assertSame(200, $this->send($this->ravi, $commentsOnly)[0]);
        $this->assertSame('manager_review', $this->row($ratingOnly)->stage);
        $this->assertSame('manager_review', $this->row($commentsOnly)->stage);
    }

    public function test_it_does_exactly_what_advance_does_from_the_self_review_stage(): void
    {
        $viaSend = $this->selfReview($this->asha);
        $viaAdvance = $this->selfReview($this->ravi, ['self_rating' => 3.5, 'self_comments' => 'My own words about my year.']);

        $this->send($this->asha, $viaSend);
        [$status] = $this->asPerson($this->hema, PerformanceReviewController::class, 'advance', 'POST', [], ['id' => $viaAdvance]);
        $this->assertSame(200, $status);

        $a = (array) $this->row($viaSend);
        $b = (array) $this->row($viaAdvance);
        foreach (['stage', 'status', 'self_rating', 'self_comments', 'overall_rating', 'overall_rating_label', 'manager_rating', 'calibrated_rating', 'potential_rating', 'is_draft'] as $column) {
            $this->assertEquals($b[$column], $a[$column], "{$column} is the same whichever way the review was moved on");
        }
        $this->assertNotNull($a['self_submitted_at']);
        $this->assertNotNull($b['self_submitted_at']);
    }

    public function test_the_answer_still_holds_back_what_is_held_back_from_the_person(): void
    {
        // the manager's side filled in with the distinctive values of the world, at the self-review stage: sending must not reveal any of it
        $id = $this->review($this->asha, 'self_review', ['status' => 'pending', 'self_rating' => 3.5, 'self_comments' => 'My own words.']);

        [$status, $json] = $this->send($this->asha, $id);

        $this->assertSame(200, $status);
        $this->assertNothingHeldBackIn($json, 'the answer of "send to my manager"');
    }

    // ── pressing it again ───────────────────────────────────────────────────────

    public function test_pressing_it_again_changes_nothing_and_says_so(): void
    {
        $id = $this->selfReview($this->asha);
        $this->send($this->asha, $id);
        $stamped = $this->row($id)->self_submitted_at;
        $lines = $this->activityLines($id);

        [$status, $json] = $this->send($this->asha, $id);

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['status']);
        $this->assertTrue($json['already_sent']);
        $this->assertSame('Your self-review had already been sent to your manager.', $json['message']);
        $this->assertSame('manager_review', $json['data']['stage']);
        $this->assertSame($stamped, $this->row($id)->self_submitted_at, 'the first time stays the time');
        $this->assertSame($lines, $this->activityLines($id), 'no second line in the feed');
    }

    public function test_a_review_that_is_already_further_on_answers_the_same_and_writes_nothing(): void
    {
        $id = $this->review($this->asha, 'calibration');
        $before = (array) $this->row($id);
        $lines = $this->activityLines($id);

        [$status, $json] = $this->send($this->asha, $id);

        $this->assertSame(200, $status);
        $this->assertTrue($json['already_sent']);
        $this->assertEquals($before, (array) $this->row($id), 'not one column changed');
        $this->assertSame($lines, $this->activityLines($id));
    }

    // ── what is refused ─────────────────────────────────────────────────────────

    public function test_nothing_saved_is_refused_in_plain_words_and_nothing_moves(): void
    {
        foreach ([[null, null], [null, ''], [null, "  \n "]] as $i => [$rating, $comments]) {
            $id = $this->selfReview($i === 0 ? $this->asha : ($i === 1 ? $this->ravi : $this->person('Tara', 17)), ['self_rating' => $rating, 'self_comments' => $comments]);
            $owner = (int) $this->row($id)->user_id;

            [$status, $json] = $this->send($owner, $id);

            $this->assertSame(422, $status, "case {$i}");
            $this->assertSame('Write your rating or your comments first, then send them to your manager.', $json['message']);
            $this->assertSame('self_review', $this->row($id)->stage);
            $this->assertNull($this->row($id)->self_submitted_at);
        }
    }

    public function test_nobody_but_the_person_the_review_is_about_may_send_it(): void
    {
        $id = $this->selfReview($this->asha);

        foreach (['another Employee' => $this->ravi, 'the manager named on it' => $this->meera, 'a department head' => $this->dhruv, 'HR' => $this->hema, 'an auditor' => $this->arun] as $who => $caller) {
            [$status, $json] = $this->send($caller, $id);

            $this->assertSame(403, $status, $who);
            $this->assertSame('Only the person a review is about can send it to their manager.', $json['message'], $who);
        }

        $this->assertSame('self_review', $this->row($id)->stage, 'nothing moved');
        $this->assertNull($this->row($id)->self_submitted_at);
        $this->assertSame(0, $this->activityLines($id));
    }

    public function test_a_review_of_another_organisation_or_that_does_not_exist_is_not_found(): void
    {
        $id = $this->selfReview($this->asha);

        $this->assertSame(404, $this->send($this->olga, $id)[0], 'a person of another organisation');
        $this->assertSame(404, $this->send($this->asha, 999999)[0], 'no such review');
        $this->assertSame('self_review', $this->row($id)->stage);
    }

    public function test_it_ignores_anything_the_request_says_about_who_or_what(): void
    {
        $id = $this->selfReview($this->asha);

        // a rating, a stage and somebody else's id in the request must change nothing: the method takes none of them
        [$status] = $this->asPerson($this->asha, PerformanceReviewController::class, 'sendToManager', 'POST', ['rating' => 5, 'stage' => 'completed', 'user_id' => $this->ravi, 'self_rating' => 1], ['id' => $id]);

        $this->assertSame(200, $status);
        $after = $this->row($id);
        $this->assertSame('manager_review', $after->stage, 'one step, never a jump to another stage');
        $this->assertEquals(3.5, $after->self_rating, 'the request cannot type the rating');
        $this->assertSame($this->asha, (int) $after->user_id);
    }

    // ── the route, and what it says in the Audit log ────────────────────────────

    public function test_the_route_exists_and_is_open_to_a_signed_in_person_not_gated_by_a_profile(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/api/performance/reviews/5/send-to-manager', 'POST'));

        $this->assertSame('api/performance/reviews/{id}/send-to-manager', $route->uri());
        $this->assertSame(PerformanceReviewController::class . '@sendToManager', $route->getActionName());
        foreach ($route->gatherMiddleware() as $middleware) {
            $this->assertStringStartsNotWith('profile:', (string) $middleware, 'a profile gate would shut the person out');
            $this->assertStringStartsNotWith('subject:', (string) $middleware, 'a subject gate would shut the person out');
        }
        $this->assertNotContains('GET', $route->methods());
    }

    public function test_without_a_token_it_is_a_401(): void
    {
        $id = $this->selfReview($this->asha);

        $request = Request::create('/api/performance/reviews/' . $id . '/send-to-manager', 'POST');
        $request->headers->set('Accept', 'application/json');
        $response = app()->call([app(PerformanceReviewController::class), 'sendToManager'], ['request' => $request, 'id' => $id]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('self_review', $this->row($id)->stage);
    }

    public function test_it_has_its_own_typed_event_in_the_audit_log(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/api/performance/reviews/5/send-to-manager', 'POST'));
        $declared = RouteDeclarations::find('POST', $route->uri(), $route->getActionName());

        $this->assertNotNull($declared, 'a declared route writes its own event instead of the generic line');
        $this->assertSame('performance.self_review_sent', $declared['type']);
        $this->assertSame([], RouteDeclarations::problems('POST api/performance/reviews/{id}/send-to-manager', $declared));

        $definition = AuditCatalogue::definition('performance.self_review_sent');
        $this->assertNotNull($definition);
        $this->assertSame('performance', $definition['module']);
        $this->assertContains($definition['tier'], ['security', 'business', 'activity']);
        $this->assertStringContainsString('{actor}', $definition['summary']);
        $this->assertStringContainsString('self-review', $definition['summary']);
        $this->assertArrayHasKey('stage', $definition['fields']);
    }
}
