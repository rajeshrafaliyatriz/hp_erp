<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Performance\PerformanceGoalController;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A person who is not HR does not write the manager's side of their OWN goal, and does not delete it (BE-C, C4 of SELF-REVIEW-AND-AUDIT-CONTRACT, 23 Dec 2026).
 *
 * The goal routes admit every reporting manager and department head (`subject:people_managers`) and the controller asked nothing about whose goal it was, so a manager could set the
 * manager's rating and comments on their OWN goals and delete them: the goal-side twin of rating one's own review, closed for reviews on 23 Dec. Now, on a goal whose owner is the caller:
 *   - `update()` ignores `manager_rating` and `manager_comments`: 403 "You may not rate your own goal." when nothing else was sent, otherwise everything else is saved and `ignored` names them;
 *   - `destroy()` answers 403 "You may not delete your own goal.";
 *   - `store()` is unchanged (it takes no rating).
 * HR, executives and auditors (HR_ELEVATED) keep every key, and a manager acting on somebody ELSE's goal is unchanged.
 */
class OwnGoalManagerSideTest extends OwnReviewWorldTestCase
{
    private const NOT_YOURS_TO_RATE = 'You may not rate your own goal.';

    private const NOT_YOURS_TO_DELETE = 'You may not delete your own goal.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        // the controller writes a `performance_goal.changed` event on every save and removal: the real event store, so the tests can read what was and was not recorded
        (require base_path('database/migrations/2026_08_10_140000_create_g2g_event_store.php'))->up();
    }

    /** One goal of a person, with the person's own rating and the manager's rating and comment on it (no review, so nothing is held back from its owner). */
    private function goal(int $owner, array $over = []): int
    {
        return (int) DB::table('s_performance_goals')->insertGetId($over + [
            'sub_institute_id' => self::ORG, 'user_id' => $owner, 'title' => 'Ship the Q4 release', 'category' => 'kra', 'status' => 'active', 'progress' => 20, 'weightage' => 25,
            'self_rating' => 2.5, 'manager_rating' => 3.33, 'manager_comments' => 'Strong start.', 'created_by' => $this->hema, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    private function row(int $goalId): object
    {
        return DB::table('s_performance_goals')->where('id', $goalId)->first();
    }

    private function update(int $caller, int $goalId, array $params): array
    {
        return $this->asPerson($caller, PerformanceGoalController::class, 'update', 'PUT', $params, ['id' => $goalId]);
    }

    private function destroy(int $caller, int $goalId): array
    {
        return $this->asPerson($caller, PerformanceGoalController::class, 'destroy', 'DELETE', [], ['id' => $goalId]);
    }

    /** @return list<string> what the event store was told about a goal: `upsert` and `remove`, in order */
    private function eventsOf(int $goalId): array
    {
        return DB::table('g2g_event')->where('type', 'performance_goal.changed')->where('entity_id', $goalId)->orderBy('id')->pluck('payload')
            ->map(fn ($payload) => json_decode($payload, true)['action'])->all();
    }

    /** @return list<array{field: string, old: mixed, new: mixed}> the field-level changes of the activity entries of one kind, flattened */
    private function loggedChanges(string $action): array
    {
        return DB::table('s_performance_activity_log')->where('action', $action)->orderBy('id')->pluck('changes')
            ->flatMap(fn ($changes) => $changes === null ? [] : json_decode($changes, true))->all();
    }

    /** @return array<string, array{0: string}> */
    public static function peopleManagers(): array
    {
        return ['a reporting manager' => ['meera'], 'a department head' => ['dhruv']];
    }

    // ── update(): the manager's side of one's own goal ─────────────────────────────────────────────────────────────────────────────

    #[DataProvider('peopleManagers')]
    public function test_a_manager_cannot_rate_or_comment_on_their_own_goal(string $who): void
    {
        $id = $this->goal($this->{$who});
        $before = $this->row($id);

        [$status, $body] = $this->update($this->{$who}, $id, ['manager_rating' => 5, 'manager_comments' => 'Outstanding, as I said.']);

        $this->assertSame(403, $status);
        $this->assertSame(0, $body['status']);
        $this->assertSame(self::NOT_YOURS_TO_RATE, $body['message']);
        $this->assertEqualsCanonicalizing(['manager_rating', 'manager_comments'], $body['ignored'], 'the answer names what was dropped');

        $after = $this->row($id);
        $this->assertEquals($before->manager_rating, $after->manager_rating);
        $this->assertSame($before->manager_comments, $after->manager_comments);
        $this->assertEquals($before->updated_at, $after->updated_at, 'nothing was saved');
        $this->assertSame([], $this->loggedChanges('updated_goal'), 'nothing was logged');
        $this->assertSame(0, DB::table('s_performance_activity_log')->count());
        $this->assertSame([], $this->eventsOf($id), 'and no event was recorded');
    }

    #[DataProvider('peopleManagers')]
    public function test_either_half_of_the_managers_side_is_refused_on_its_own(string $who): void
    {
        $id = $this->goal($this->{$who});

        [$status, $onlyRating] = $this->update($this->{$who}, $id, ['manager_rating' => 5]);
        $this->assertSame(403, $status);
        $this->assertSame(['manager_rating'], $onlyRating['ignored']);

        [$status, $onlyComment] = $this->update($this->{$who}, $id, ['manager_comments' => 'Fine.']);
        $this->assertSame(403, $status);
        $this->assertSame(['manager_comments'], $onlyComment['ignored']);

        [$status] = $this->update($this->{$who}, $id, ['manager_rating' => null]);
        $this->assertSame(403, $status, 'emptying the manager\'s rating of their own goal is writing it too');
        $this->assertEquals(3.33, $this->row($id)->manager_rating);
    }

    #[DataProvider('peopleManagers')]
    public function test_what_else_was_sent_is_saved_and_the_managers_side_is_named_as_ignored(string $who): void
    {
        $id = $this->goal($this->{$who});

        [$status, $body] = $this->update($this->{$who}, $id, [
            'title' => 'Ship the Q4 release, v2', 'progress' => 60, 'self_rating' => 4, 'manager_rating' => 5, 'manager_comments' => 'Outstanding, as I said.',
        ]);

        $this->assertSame(200, $status);
        $this->assertSame('Goal updated', $body['message']);
        $this->assertEqualsCanonicalizing(['manager_rating', 'manager_comments'], $body['ignored']);

        $after = $this->row($id);
        $this->assertSame('Ship the Q4 release, v2', $after->title);
        $this->assertEquals(60, $after->progress);
        $this->assertEquals(4, $after->self_rating);
        $this->assertEquals(3.33, $after->manager_rating, 'the manager\'s rating is as it was');
        $this->assertSame('Strong start.', $after->manager_comments);

        $this->assertEqualsCanonicalizing(['title', 'progress', 'self_rating'], array_column($this->loggedChanges('updated_goal'), 'field'), 'the log says what was saved, not what was asked');
        $this->assertSame(['upsert'], $this->eventsOf($id));
    }

    #[DataProvider('peopleManagers')]
    public function test_the_owners_own_fields_are_saved_without_a_word_about_ignored_fields(string $who): void
    {
        $id = $this->goal($this->{$who});

        [$status, $body] = $this->update($this->{$who}, $id, ['progress' => 50, 'self_rating' => 3.5]);

        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('ignored', $body);
        $this->assertEquals(50, $this->row($id)->progress);

        [$status, $empty] = $this->update($this->{$who}, $id, []);
        $this->assertSame(200, $status, 'a save with nothing in it is as it always was');
        $this->assertArrayNotHasKey('ignored', $empty);
    }

    public function test_a_manager_still_rates_the_goal_of_somebody_else(): void
    {
        // since 23 Dec 2026 a reporting manager or a department head reaches the people of their own team only: Asha and Dhruv are in Meera's team
        DB::table('tbluser')->whereIn('id', [$this->asha, $this->dhruv])->update(['reporting_manager_id' => $this->meera]);
        $ashas = $this->goal($this->asha);
        $dhruvs = $this->goal($this->dhruv);

        [$status, $body] = $this->update($this->meera, $ashas, ['manager_rating' => 4.5, 'manager_comments' => 'Well done.']);
        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('ignored', $body);
        $this->assertEquals(4.5, $this->row($ashas)->manager_rating);
        $this->assertSame('Well done.', $this->row($ashas)->manager_comments);

        [$status] = $this->update($this->meera, $dhruvs, ['manager_rating' => 2]);
        $this->assertSame(200, $status, 'another manager\'s goal is somebody else\'s goal');
        $this->assertEquals(2, $this->row($dhruvs)->manager_rating);

        $this->assertSame(2, DB::table('s_performance_activity_log')->where('action', 'updated_goal')->count(), 'both saves were logged');
        $this->assertContains('manager_rating', array_column($this->loggedChanges('updated_goal'), 'field'), 'with the manager\'s rating in the changes');
        $this->assertSame(['upsert'], $this->eventsOf($ashas));
    }

    /** @return array<string, array{0: string}> */
    public static function peopleWhoKeepEveryKey(): array
    {
        return ['HR' => ['hema'], 'an auditor (HR_ELEVATED, though the route does not admit them)' => ['arun']];
    }

    #[DataProvider('peopleWhoKeepEveryKey')]
    public function test_hr_keeps_every_key_of_their_own_goal(string $who): void
    {
        $id = $this->goal($this->{$who});

        [$status, $body] = $this->update($this->{$who}, $id, ['manager_rating' => 4, 'manager_comments' => 'Keyed by me.']);

        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('ignored', $body);
        $this->assertEquals(4, $this->row($id)->manager_rating);
        $this->assertSame('Keyed by me.', $this->row($id)->manager_comments);

        [$status] = $this->destroy($this->{$who}, $id);
        $this->assertSame(200, $status);
        $this->assertNotNull($this->row($id)->deleted_at, 'and may remove it');
    }

    // ── destroy() ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    #[DataProvider('peopleManagers')]
    public function test_a_manager_cannot_delete_their_own_goal(string $who): void
    {
        $id = $this->goal($this->{$who});

        [$status, $body] = $this->destroy($this->{$who}, $id);

        $this->assertSame(403, $status);
        $this->assertSame(0, $body['status']);
        $this->assertSame(self::NOT_YOURS_TO_DELETE, $body['message']);
        $this->assertNull($this->row($id)->deleted_at, 'the goal is still there');
        $this->assertSame(0, DB::table('s_performance_activity_log')->where('action', 'deleted_goal')->count(), 'nothing was logged');
        $this->assertSame([], $this->eventsOf($id), 'and no removal was recorded');
    }

    public function test_a_manager_still_deletes_the_goal_of_somebody_else(): void
    {
        // since 23 Dec 2026 a reporting manager or a department head reaches the people of their own team only: Asha is in Dhruv's team
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->dhruv]);
        $id = $this->goal($this->asha);

        [$status, $body] = $this->destroy($this->dhruv, $id);

        $this->assertSame(200, $status);
        $this->assertSame('Goal deleted', $body['message']);
        $this->assertNotNull($this->row($id)->deleted_at);
        $this->assertSame(['remove'], $this->eventsOf($id));
        $this->assertSame(1, DB::table('s_performance_activity_log')->where('action', 'deleted_goal')->count());
    }

    // ── store(): unchanged ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    #[DataProvider('peopleManagers')]
    public function test_a_manager_still_creates_a_goal_for_themselves_and_it_takes_no_rating(string $who): void
    {
        [$status, $body] = $this->asPerson($this->{$who}, PerformanceGoalController::class, 'store', 'POST', [
            'title' => 'My own goal', 'user_id_target' => $this->{$who}, 'manager_rating' => 5, 'manager_comments' => 'Rated at birth.',
        ]);

        $this->assertSame(201, $status);
        $this->assertSame('Goal created', $body['message']);
        $stored = $this->row($body['data']['id']);
        $this->assertSame($this->{$who}, (int) $stored->user_id);
        $this->assertNull($stored->manager_rating, 'create takes no rating');
        $this->assertNull($stored->manager_comments);
        $this->assertSame($this->{$who}, (int) $stored->created_by);
    }

    // ── what is not touched ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_goal_of_another_organisation_is_still_not_found(): void
    {
        $foreign = $this->goal($this->olga, ['sub_institute_id' => self::OTHER_ORG]);

        [$status, $body] = $this->update($this->meera, $foreign, ['manager_rating' => 5]);
        $this->assertSame(404, $status);
        $this->assertSame('Goal not found', $body['message']);

        [$status] = $this->destroy($this->meera, $foreign);
        $this->assertSame(404, $status);
    }
}
