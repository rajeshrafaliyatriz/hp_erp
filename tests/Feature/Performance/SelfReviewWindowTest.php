<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Performance\PerformanceReviewController;
use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The self-review window (BE-C, C1 and C3 of SELF-REVIEW-AND-AUDIT-CONTRACT, 23 Dec 2026).
 *
 * C1: a person who is not HR_ELEVATED writes `self_rating`, `self_comments` and `is_draft` of their OWN review only while its stage is `self_review`. From `manager_review` on (and when it is
 * completed) the review is their manager's: nothing on it is theirs to write, and the answer says so in a plain sentence instead of the old "you may not change these fields". HR, executives and
 * auditors keep every key at every stage (they key paper forms); the manager named on a review and the people managers who are not the subject are unchanged; and the person can still OPEN
 * their own review at every stage (the sidebar), because opening it is not writing it.
 *
 * C3: `self_comments` has a limit of 5,000 characters, refused in a plain sentence.
 */
class SelfReviewWindowTest extends OwnReviewWorldTestCase
{
    private const CLOSED = 'Your self-review is closed: your manager has your review now.';

    private const TOO_LONG = 'Your comments can have at most 5,000 characters.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function row(int $reviewId): object
    {
        return DB::table('s_performance_reviews')->where('id', $reviewId)->first();
    }

    private function update(int $caller, int $reviewId, array $params): array
    {
        return $this->asPerson($caller, PerformanceReviewController::class, 'update', 'PUT', $params, ['id' => $reviewId]);
    }

    /** @return array<string, array{0: string}> every stage after the self-review, the completed one included */
    public static function stagesAfterTheSelfReview(): array
    {
        return [
            'manager_review' => ['manager_review'],
            'calibration'    => ['calibration'],
            'final_review'   => ['final_review'],
            'completed'      => ['completed'],
        ];
    }

    // ── C1: the person the review is about ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_person_writes_their_self_review_while_the_review_is_at_the_self_review_stage(): void
    {
        $id = $this->review($this->asha, 'self_review');

        [$status, $body] = $this->update($this->asha, $id, ['self_rating' => 4.5, 'self_comments' => 'My year in short.', 'is_draft' => 0]);

        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('ignored', $body, 'nothing they sent was dropped');
        $after = $this->row($id);
        $this->assertEquals(4.5, $after->self_rating);
        $this->assertSame('My year in short.', $after->self_comments);
        $this->assertEquals(0, $after->is_draft, 'submitting the draft is part of the self-review');
    }

    #[DataProvider('stagesAfterTheSelfReview')]
    public function test_after_the_self_review_stage_the_person_writes_nothing_of_their_own_review(string $stage): void
    {
        $id = $this->review($this->asha, $stage, ['self_comments' => 'Written in time.']);
        $before = $this->row($id);

        [$status, $body] = $this->update($this->asha, $id, ['self_rating' => 5, 'self_comments' => 'I changed my mind.', 'is_draft' => 0]);

        $this->assertSame(403, $status, 'the review is closed for them at stage ' . $stage);
        $this->assertSame(0, $body['status']);
        $this->assertSame(self::CLOSED, $body['message']);
        $this->assertEqualsCanonicalizing(['self_rating', 'self_comments', 'is_draft'], $body['ignored'], 'the answer names what they sent');

        $after = $this->row($id);
        foreach (['self_rating', 'self_comments', 'is_draft', 'updated_by', 'updated_at'] as $column) {
            $this->assertEquals($before->{$column}, $after->{$column}, $column . ' is as it was');
        }
        $this->assertSame(0, DB::table('s_performance_activity_log')->count(), 'nothing changed, so nothing was logged');
    }

    public function test_the_refusal_names_exactly_what_was_sent(): void
    {
        $id = $this->review($this->asha, 'manager_review');

        [, $onlyComments] = $this->update($this->asha, $id, ['self_comments' => 'One more thing.']);
        $this->assertSame(self::CLOSED, $onlyComments['message']);
        $this->assertSame(['self_comments'], $onlyComments['ignored']);

        [, $mixed] = $this->update($this->asha, $id, ['self_rating' => 1, 'manager_rating' => 1]);
        $this->assertEqualsCanonicalizing(['self_rating', 'manager_rating'], $mixed['ignored'], 'a field that was never theirs is named too');
        $this->assertEquals(3.77, $this->row($id)->manager_rating, 'and nothing was written');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function peopleManagersAfterTheSelfReview(): array
    {
        return [
            'a reporting manager, manager review'   => ['meera', 'manager_review'],
            'a reporting manager, completed'        => ['meera', 'completed'],
            'a department head, calibration'        => ['dhruv', 'calibration'],
            'a department head, completed'          => ['dhruv', 'completed'],
        ];
    }

    #[DataProvider('peopleManagersAfterTheSelfReview')]
    public function test_a_people_manager_is_closed_out_of_their_own_review_too_even_for_the_draft_flag(string $who, string $stage): void
    {
        // the role of a manager gave `is_draft` of every review to them, their own included: it must not outlive the self-review stage
        $id = $this->review($this->{$who}, $stage, ['manager_id' => $this->hema]);

        [$status, $body] = $this->update($this->{$who}, $id, ['is_draft' => 0]);

        $this->assertSame(403, $status);
        $this->assertSame(self::CLOSED, $body['message']);
        $this->assertSame(['is_draft'], $body['ignored']);
        $this->assertEquals(1, $this->row($id)->is_draft, 'still a draft');

        [$status, $body] = $this->update($this->{$who}, $id, ['self_rating' => 4, 'manager_rating' => 1]);
        $this->assertSame(403, $status);
        $this->assertEqualsCanonicalizing(['self_rating', 'manager_rating'], $body['ignored']);
    }

    public function test_a_people_manager_still_writes_their_own_words_while_their_review_is_at_the_self_review_stage(): void
    {
        $id = $this->review($this->meera, 'self_review', ['manager_id' => $this->hema]);

        [$status, $body] = $this->update($this->meera, $id, ['self_rating' => 4, 'self_comments' => 'Mine.', 'is_draft' => 0, 'manager_rating' => 1]);

        $this->assertSame(200, $status);
        $this->assertSame(['manager_rating'], $body['ignored'], 'the manager\'s side was never theirs (cold review, 23 Dec)');
        $after = $this->row($id);
        $this->assertEquals(4, $after->self_rating);
        $this->assertSame('Mine.', $after->self_comments);
        $this->assertEquals(3.77, $after->manager_rating);
    }

    // ── C1: the people who keep the keys ───────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string}> */
    public static function keysOfHrOnTheirOwnReview(): array
    {
        return [
            'HR, manager review'      => ['hema', 'manager_review'],
            'HR, completed'           => ['hema', 'completed'],
            'an auditor, calibration' => ['arun', 'calibration'],
            'an auditor, completed'   => ['arun', 'completed'],
        ];
    }

    #[DataProvider('keysOfHrOnTheirOwnReview')]
    public function test_hr_keeps_every_key_of_their_own_review_at_every_stage(string $who, string $stage): void
    {
        $id = $this->review($this->{$who}, $stage, ['manager_id' => $this->meera]);

        [$status, $body] = $this->update($this->{$who}, $id, ['self_rating' => 2.5, 'self_comments' => 'Keyed by me.', 'is_draft' => 0]);

        $this->assertSame(200, $status, 'HR_ELEVATED keeps the keys');
        $this->assertArrayNotHasKey('ignored', $body);
        $after = $this->row($id);
        $this->assertEquals(2.5, $after->self_rating);
        $this->assertSame('Keyed by me.', $after->self_comments);
    }

    #[DataProvider('stagesAfterTheSelfReview')]
    public function test_hr_still_keys_somebody_elses_self_review_from_a_paper_form_at_every_stage(string $stage): void
    {
        $id = $this->review($this->asha, $stage);

        [$status, $body] = $this->update($this->hema, $id, ['self_rating' => 2.5, 'self_comments' => 'From the paper form.']);

        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('ignored', $body);
        $this->assertEquals(2.5, $this->row($id)->self_rating);
        $this->assertSame('From the paper form.', $this->row($id)->self_comments);
    }

    #[DataProvider('stagesAfterTheSelfReview')]
    public function test_the_manager_named_on_the_review_is_unchanged_at_every_stage(string $stage): void
    {
        $id = $this->review($this->asha, $stage);

        [$status, $body] = $this->update($this->meera, $id, ['manager_rating' => 2.5, 'manager_comments' => 'Steady.', 'potential_rating' => 3, 'overall_rating' => 3, 'status' => 'in_progress', 'is_draft' => 0, 'self_rating' => 1]);

        $this->assertSame(200, $status);
        $this->assertSame(['self_rating'], $body['ignored'], 'the manager never wrote the person\'s own rating, and still does not');
        $after = $this->row($id);
        $this->assertEquals(2.5, $after->manager_rating);
        $this->assertSame('Steady.', $after->manager_comments);
        $this->assertEquals(3.0, $after->self_rating, 'her own rating is as she left it');
    }

    public function test_a_department_head_who_is_not_the_subject_is_unchanged(): void
    {
        $id = $this->review($this->asha, 'calibration');
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->dhruv]);   // Asha is in Dhruv's team (23 Dec 2026)

        [$status] = $this->update($this->dhruv, $id, ['potential_rating' => 2.0, 'is_draft' => 0]);

        $this->assertSame(200, $status);
        $this->assertEquals(2.0, $this->row($id)->potential_rating);
    }

    public function test_a_colleague_named_as_the_manager_on_an_employee_profile_is_unchanged(): void
    {
        $id = $this->review($this->asha, 'calibration', ['manager_id' => $this->ravi]);

        [$status] = $this->update($this->ravi, $id, ['manager_rating' => 2.0]);

        $this->assertSame(200, $status);
        $this->assertEquals(2.0, $this->row($id)->manager_rating);
    }

    public function test_a_colleague_is_still_refused_in_the_old_words_not_told_the_review_is_closed(): void
    {
        $id = $this->review($this->asha, 'calibration');

        [$status, $body] = $this->update($this->ravi, $id, ['self_rating' => 1]);

        $this->assertSame(403, $status);
        $this->assertSame('You may not change this review.', $body['message'], 'the closed sentence is for the person the review is about, nobody else');
        $this->assertEquals(3.0, $this->row($id)->self_rating);
    }

    // ── C1: opening the review is not writing it ───────────────────────────────────────────────────────────────────────────────────

    #[DataProvider('stagesAfterTheSelfReview')]
    public function test_the_person_still_opens_their_own_review_after_the_window_closes(string $stage): void
    {
        $id = $this->review($this->asha, $stage);

        [$status, $body] = $this->asPerson($this->asha, PerformanceReviewController::class, 'show', 'GET', [], ['id' => $id]);

        $this->assertSame(200, $status, 'the sidebar of her own review at stage ' . $stage);
        $this->assertSame($id, $body['data']['id']);
        $this->assertEquals(3.0, $body['data']['self_rating'], 'her own rating is hers to read');
    }

    public function test_a_colleague_still_cannot_open_the_review(): void
    {
        $id = $this->review($this->asha, 'manager_review');

        [$status, $body] = $this->asPerson($this->ravi, PerformanceReviewController::class, 'show', 'GET', [], ['id' => $id]);

        $this->assertSame(403, $status);
        $this->assertSame('You may only view your own review.', $body['message']);
    }

    // ── C3: the length of the self-comments ────────────────────────────────────────────────────────────────────────────────────────

    public function test_self_comments_may_have_five_thousand_characters_and_no_more(): void
    {
        $id = $this->review($this->asha, 'self_review');

        [$status] = $this->update($this->asha, $id, ['self_comments' => str_repeat('a', 5000)]);
        $this->assertSame(200, $status, '5,000 characters are allowed');
        $this->assertSame(5000, mb_strlen($this->row($id)->self_comments));

        try {
            $this->update($this->asha, $id, ['self_comments' => str_repeat('b', 5001)]);
            $this->fail('5,001 characters must be refused');
        } catch (ValidationException $refused) {
            $this->assertSame(['self_comments' => [self::TOO_LONG]], $refused->errors());
        }
        $this->assertSame(str_repeat('a', 5000), $this->row($id)->self_comments, 'what was saved is untouched');
    }

    public function test_the_limit_counts_characters_not_bytes(): void
    {
        $id = $this->review($this->asha, 'self_review');

        [$status] = $this->update($this->asha, $id, ['self_comments' => str_repeat('é', 5000)]);

        $this->assertSame(200, $status, '5,000 letters of two bytes each are 5,000 characters');
        $this->assertSame(5000, mb_strlen($this->row($id)->self_comments));
    }

    public function test_hr_keying_a_paper_form_has_the_same_limit(): void
    {
        $id = $this->review($this->asha, 'calibration');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(self::TOO_LONG);

        $this->update($this->hema, $id, ['self_comments' => str_repeat('c', 5001)]);
    }

    // ── the answers as the screen reads them, through the real route ───────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $body */
    private function throughTheRoute(int $caller, int $reviewId, array $body): \Illuminate\Testing\TestResponse
    {
        $token = tbluserModel::findOrFail($caller)->createToken('test')->plainTextToken;

        return $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'])->json('PUT', '/api/performance/reviews/' . $reviewId, $body);
    }

    public function test_the_real_route_answers_the_closed_review_with_a_403_and_the_sentence(): void
    {
        $id = $this->review($this->asha, 'manager_review');

        $this->throughTheRoute($this->asha, $id, ['self_rating' => 4, 'self_comments' => 'Late.'])
            ->assertStatus(403)
            ->assertExactJson(['status' => 0, 'message' => self::CLOSED, 'ignored' => ['self_rating', 'self_comments']]);

        $this->assertEquals(3.0, $this->row($id)->self_rating);
    }

    public function test_the_real_route_answers_comments_that_are_too_long_with_a_422_and_the_sentence(): void
    {
        $id = $this->review($this->asha, 'self_review');

        $this->throughTheRoute($this->asha, $id, ['self_comments' => str_repeat('x', 5001)])
            ->assertStatus(422)
            ->assertJsonPath('errors.self_comments', [self::TOO_LONG]);
    }

    public function test_the_real_route_saves_the_self_review_at_the_self_review_stage(): void
    {
        $id = $this->review($this->asha, 'self_review');

        $this->throughTheRoute($this->asha, $id, ['self_rating' => 4, 'self_comments' => 'Done.'])
            ->assertOk()
            ->assertJsonPath('message', 'Review updated');

        $this->assertEquals(4, $this->row($id)->self_rating);
    }
}
