<?php

namespace Tests\Feature\Performance;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Services\Performance\CycleLock;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsPerformanceRatingWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * A CLOSED REVIEW CYCLE REFUSES CONTENT WRITES, AND CAN BE REOPENED (25 Dec 2026, T3b of the Talent UI rework; the owner chose "enforce it on the server").
 *
 * The Performance screen said a closed cycle was "closed to further changes", but only `launch` ever refused one. Now every write into a cycle's reviews, goals, appraisals, pay revisions,
 * bonus awards, calibration sessions, notes and attachments is refused with HTTP 422 `{status:0, message:"This review cycle is closed. Reopen it to make changes."}` while the cycle is closed, and
 * `POST /api/performance/cycles/{id}/reopen` (HR and administrators) is the way back.
 *
 * Real tokens, real middleware, real controllers, the real migration of the Performance tables, in-memory sqlite (the world of RatingScaleRoutesTest). Each write is tried on a cycle with one row
 * of every kind in it: refused while closed (and nothing at all written, the activity log included), accepted after the cycle is reopened.
 */
class CycleLockRoutesTest extends TestCase
{
    use BuildsPerformanceRatingWorld;
    use CreatesEventStore;

    private const SENTENCE = 'This review cycle is closed. Reopen it to make changes.';

    /** The tables a refused write must leave exactly as they were. */
    private const TABLES = [
        's_performance_cycles', 's_performance_reviews', 's_performance_goals', 's_performance_appraisals', 's_performance_compensation_revisions', 's_performance_bonus_awards',
        's_performance_calibration_sessions', 's_performance_notes', 's_performance_attachments', 's_performance_activity_log',
    ];

    /**
     * The write routes of the module that are NOT locked by a closed cycle, and why. Every other POST, PUT and DELETE under /api/performance is a case of writes() below
     * (the route table is checked against both lists, so a write route added tomorrow fails here until somebody says what a closed cycle does about it).
     */
    private const NOT_LOCKED = [
        'POST api/performance/cycles'              => 'a new cycle is not a write into a closed one',
        'POST api/performance/cycles/{id}/launch'  => 'the cycle\'s own route: it already refuses a closed cycle in its own words',
        'POST api/performance/cycles/{id}/close'   => 'the cycle\'s own route',
        'POST api/performance/cycles/{id}/reopen'  => 'the way back',
        'DELETE api/performance/cycles/{id}'       => 'the cycle\'s own route: refused while any review exists, whatever its state',
        'POST api/performance/saved-views'         => 'a person\'s filter preset, not about a cycle',
        'PUT api/performance/saved-views/{id}'     => 'a person\'s filter preset, not about a cycle',
        'DELETE api/performance/saved-views/{id}'  => 'a person\'s filter preset, not about a cycle',
    ];

    private int $worlds = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPerformanceRatingWorld();
        $this->createEventStoreTable();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformanceRatingWorld();
        parent::tearDown();
    }

    // ── the world: one cycle with one row of every kind in it ───────────────────────────────────────────────────────────────────

    /**
     * A cycle in a state, with its calibration session, a review of the employee (at the self-review stage, with a saved rating, attached to the session), and one goal, appraisal, pay revision,
     * bonus, note and attachment of that review.
     *
     * @return array<string, int>
     */
    private function world(string $status = 'closed'): array
    {
        $at = '2026-12-01 10:00:00';
        $org = self::PERF_ORG;
        $cycle = $this->perfCycle(5, 'Lock ' . $status . ' ' . ++$this->worlds);
        DB::table('s_performance_cycles')->where('id', $cycle)->update(['status' => $status, 'closed_at' => $status === 'closed' ? '2026-12-20 10:00:00' : null]);

        $session = (int) DB::table('s_performance_calibration_sessions')->insertGetId([
            'sub_institute_id' => $org, 'cycle_id' => $cycle, 'name' => 'Calibration ' . $this->worlds, 'status' => 'scheduled', 'participant_count' => 1, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $review = $this->perfReview($cycle, 'self_review', ['status' => 'pending', 'self_rating' => 3.5, 'self_comments' => 'My year.', 'calibration_session_id' => $session]);
        $row = ['sub_institute_id' => $org, 'cycle_id' => $cycle, 'review_id' => $review, 'user_id' => $this->perfEmployee, 'department_id' => 11, 'created_at' => $at, 'updated_at' => $at];

        $goal = (int) DB::table('s_performance_goals')->insertGetId($row + ['title' => 'Ship it', 'category' => 'kra', 'weightage' => 20, 'progress' => 0, 'status' => 'draft']);
        $appraisal = (int) DB::table('s_performance_appraisals')->insertGetId($row + ['status' => 'draft']);
        $compensation = (int) DB::table('s_performance_compensation_revisions')->insertGetId($row + ['appraisal_id' => $appraisal, 'currency' => 'INR', 'current_ctc' => 1000, 'proposed_ctc' => 1100, 'revision_type' => 'merit', 'status' => 'draft']);
        $bonus = (int) DB::table('s_performance_bonus_awards')->insertGetId($row + ['appraisal_id' => $appraisal, 'bonus_type' => 'performance', 'currency' => 'INR', 'amount' => 500, 'status' => 'draft']);
        $note = (int) DB::table('s_performance_notes')->insertGetId([
            'sub_institute_id' => $org, 'review_id' => $review, 'cycle_id' => $cycle, 'user_id' => $this->perfEmployee, 'note_type' => 'comment', 'visibility' => 'all', 'body' => 'A note',
            'author_id' => $this->perfManager, 'author_name' => 'Meera Test', 'created_by' => $this->perfManager, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $attachment = (int) DB::table('s_performance_attachments')->insertGetId([
            'sub_institute_id' => $org, 'review_id' => $review, 'cycle_id' => $cycle, 'user_id' => $this->perfEmployee, 'title' => 'Plan', 'file_name' => 'plan.pdf',
            'file_path' => 'performance_attachments/6/perf_plan.pdf', 'document_type' => 'other', 'uploaded_by' => $this->perfManager, 'created_by' => $this->perfManager, 'created_at' => $at, 'updated_at' => $at,
        ]);

        return compact('cycle', 'session', 'review', 'goal', 'appraisal', 'compensation', 'bonus', 'note', 'attachment');
    }

    /**
     * One write on a world, by name: [HTTP method, path, body, who calls, the status of a write that is accepted, the route of the module it goes through].
     *
     * @param  array<string, int>  $w
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: int, 4: int, 5: string}
     */
    private function write(string $key, array $w): array
    {
        $hr = $this->perfHr;
        $emp = $this->perfEmployee;
        $r = $w['review'];
        $cycleId = $w['cycle'];

        return match ($key) {
            // reviews
            'review.update'       => ['PUT', "/reviews/{$r}", ['manager_rating' => 3], $hr, 200, 'PUT api/performance/reviews/{id}'],
            'review.advance'      => ['POST', "/reviews/{$r}/advance", [], $hr, 200, 'POST api/performance/reviews/{id}/advance'],
            'review.send'         => ['POST', "/reviews/{$r}/send-to-manager", [], $emp, 200, 'POST api/performance/reviews/{id}/send-to-manager'],
            'review.reminder'     => ['POST', "/reviews/{$r}/reminder", [], $hr, 200, 'POST api/performance/reviews/{id}/reminder'],
            'review.bulk'         => ['POST', '/reviews/bulk', ['ids' => [$r], 'action' => 'remind'], $hr, 200, 'POST api/performance/reviews/bulk'],
            'review.destroy'      => ['DELETE', "/reviews/{$r}", [], $hr, 200, 'DELETE api/performance/reviews/{id}'],
            // notes and attachments
            'note.store'          => ['POST', "/reviews/{$r}/notes", ['body' => 'Another note'], $hr, 201, 'POST api/performance/reviews/{reviewId}/notes'],
            'note.update'         => ['PUT', "/notes/{$w['note']}", ['body' => 'Edited'], $hr, 200, 'PUT api/performance/notes/{id}'],
            'note.destroy'        => ['DELETE', "/notes/{$w['note']}", [], $hr, 200, 'DELETE api/performance/notes/{id}'],
            'attachment.store'    => ['POST', "/reviews/{$r}/attachments", ['file_name' => 'new.pdf', 'file_path' => 'performance_attachments/6/perf_new.pdf'], $hr, 201, 'POST api/performance/reviews/{reviewId}/attachments'],
            'attachment.destroy'  => ['DELETE', "/attachments/{$w['attachment']}", [], $hr, 200, 'DELETE api/performance/attachments/{id}'],
            // goals (a goal is stored with its cycle AND its review: either one closed refuses it)
            'goal.store'          => ['POST', '/goals', ['title' => 'New goal', 'user_id_target' => $emp, 'cycle_id' => $cycleId], $hr, 201, 'POST api/performance/goals'],
            'goal.store.by_review' => ['POST', '/goals', ['title' => 'New goal', 'user_id_target' => $emp, 'review_id' => $r], $hr, 201, 'POST api/performance/goals'],
            'goal.update'         => ['PUT', "/goals/{$w['goal']}", ['title' => 'Edited goal'], $hr, 200, 'PUT api/performance/goals/{id}'],
            'goal.destroy'        => ['DELETE', "/goals/{$w['goal']}", [], $hr, 200, 'DELETE api/performance/goals/{id}'],
            // appraisals (the manager is the appraisee of the new one: the employee already has one in the cycle)
            'appraisal.store'     => ['POST', '/appraisals', ['user_id_target' => $this->perfManager, 'cycle_id' => $cycleId], $hr, 201, 'POST api/performance/appraisals'],
            'appraisal.update'    => ['PUT', "/appraisals/{$w['appraisal']}", ['remarks' => 'Edited'], $hr, 200, 'PUT api/performance/appraisals/{id}'],
            'appraisal.decision'  => ['PUT', "/appraisals/{$w['appraisal']}/decision", ['action' => 'submit'], $hr, 200, 'PUT api/performance/appraisals/{id}/decision'],
            'appraisal.bulk'      => ['POST', '/appraisals/bulk', ['ids' => [$w['appraisal']], 'action' => 'submit'], $hr, 200, 'POST api/performance/appraisals/bulk'],
            'appraisal.destroy'   => ['DELETE', "/appraisals/{$w['appraisal']}", [], $hr, 200, 'DELETE api/performance/appraisals/{id}'],
            // pay revisions (a revision is stored with its cycle, its review AND its appraisal)
            'compensation.store'  => ['POST', '/compensation', ['user_id_target' => $emp, 'cycle_id' => $cycleId, 'current_ctc' => 1000, 'proposed_ctc' => 1200], $hr, 201, 'POST api/performance/compensation'],
            'compensation.store.by_appraisal' => ['POST', '/compensation', ['user_id_target' => $emp, 'appraisal_id' => $w['appraisal'], 'current_ctc' => 1000, 'proposed_ctc' => 1200], $hr, 201, 'POST api/performance/compensation'],
            'compensation.update' => ['PUT', "/compensation/{$w['compensation']}", ['remarks' => 'Edited'], $hr, 200, 'PUT api/performance/compensation/{id}'],
            'compensation.decision' => ['PUT', "/compensation/{$w['compensation']}/decision", ['action' => 'submit'], $hr, 200, 'PUT api/performance/compensation/{id}/decision'],
            'compensation.bulk'   => ['POST', '/compensation/bulk', ['ids' => [$w['compensation']], 'action' => 'submit'], $hr, 200, 'POST api/performance/compensation/bulk'],
            'compensation.destroy' => ['DELETE', "/compensation/{$w['compensation']}", [], $hr, 200, 'DELETE api/performance/compensation/{id}'],
            // bonus awards
            'bonus.store'         => ['POST', '/bonus', ['user_id_target' => $emp, 'cycle_id' => $cycleId, 'amount' => 100], $hr, 201, 'POST api/performance/bonus'],
            'bonus.store.by_appraisal' => ['POST', '/bonus', ['user_id_target' => $emp, 'appraisal_id' => $w['appraisal'], 'amount' => 100], $hr, 201, 'POST api/performance/bonus'],
            'bonus.update'        => ['PUT', "/bonus/{$w['bonus']}", ['remarks' => 'Edited'], $hr, 200, 'PUT api/performance/bonus/{id}'],
            'bonus.decision'      => ['PUT', "/bonus/{$w['bonus']}/decision", ['action' => 'submit'], $hr, 200, 'PUT api/performance/bonus/{id}/decision'],
            'bonus.bulk'          => ['POST', '/bonus/bulk', ['ids' => [$w['bonus']], 'action' => 'submit'], $hr, 200, 'POST api/performance/bonus/bulk'],
            'bonus.destroy'       => ['DELETE', "/bonus/{$w['bonus']}", [], $hr, 200, 'DELETE api/performance/bonus/{id}'],
            // calibration sessions (by the session's cycle)
            'calibration.store'   => ['POST', '/calibration-sessions', ['name' => 'Second session', 'cycle_id' => $cycleId, 'attach_reviews' => false], $hr, 201, 'POST api/performance/calibration-sessions'],
            'calibration.update'  => ['PUT', "/calibration-sessions/{$w['session']}", ['name' => 'Renamed'], $hr, 200, 'PUT api/performance/calibration-sessions/{id}'],
            'calibration.calibrate' => ['PUT', "/calibration-sessions/{$w['session']}/calibrate", ['review_id' => $r, 'rating' => 4], $hr, 200, 'PUT api/performance/calibration-sessions/{id}/calibrate'],
            'calibration.lock'    => ['POST', "/calibration-sessions/{$w['session']}/lock", ['force' => 1], $hr, 200, 'POST api/performance/calibration-sessions/{id}/lock'],
            'calibration.destroy' => ['DELETE', "/calibration-sessions/{$w['session']}", [], $hr, 200, 'DELETE api/performance/calibration-sessions/{id}'],
            // the cycle's own edit: refused while closed (its name, dates and scale are part of what was closed), and never a way to reopen
            'cycle.update'        => ['PUT', "/cycles/{$cycleId}", ['name' => 'Renamed cycle'], $hr, 200, 'PUT api/performance/cycles/{id}'],
        };
    }

    /** @return array<string, array{0: string}> */
    public static function writes(): array
    {
        $keys = [
            'review.update', 'review.advance', 'review.send', 'review.reminder', 'review.bulk', 'review.destroy',
            'note.store', 'note.update', 'note.destroy', 'attachment.store', 'attachment.destroy',
            'goal.store', 'goal.store.by_review', 'goal.update', 'goal.destroy',
            'appraisal.store', 'appraisal.update', 'appraisal.decision', 'appraisal.bulk', 'appraisal.destroy',
            'compensation.store', 'compensation.store.by_appraisal', 'compensation.update', 'compensation.decision', 'compensation.bulk', 'compensation.destroy',
            'bonus.store', 'bonus.store.by_appraisal', 'bonus.update', 'bonus.decision', 'bonus.bulk', 'bonus.destroy',
            'calibration.store', 'calibration.update', 'calibration.calibrate', 'calibration.lock', 'calibration.destroy',
            'cycle.update',
        ];

        return array_combine($keys, array_map(static fn (string $key): array => [$key], $keys));
    }

    /** Everything the refused write must not touch, as the plain arrays of the rows (removed rows included). @return array<string, array<int, array<string, mixed>>> */
    private function snapshot(): array
    {
        $all = [];
        foreach (self::TABLES as $table) {
            $all[$table] = DB::table($table)->orderBy('id')->get()->map(static fn ($row): array => (array) $row)->all();
        }

        return $all;
    }

    private function setStatus(array $w, string $status): void
    {
        DB::table('s_performance_cycles')->where('id', $w['cycle'])->update(['status' => $status, 'closed_at' => $status === 'closed' ? '2026-12-20 10:00:00' : null]);
    }

    // ── a closed cycle refuses every content write ──────────────────────────────────────────────────────────────────────────────

    #[DataProvider('writes')]
    public function test_a_closed_cycle_refuses_the_write_and_writes_nothing_and_reopening_lets_it_through(string $key): void
    {
        $w = $this->world('closed');
        [$method, $path, $body, $caller, $accepted] = $this->write($key, $w);

        $before = $this->snapshot();
        $refused = $this->perf($method, $path, $caller, $body);

        $refused->assertStatus(422);
        $this->assertSame(0, $refused->json('status'));
        $this->assertSame(self::SENTENCE, $refused->json('message'), 'the sentence the screen shows, as it shows every other 422');
        $this->assertEquals($before, $this->snapshot(), 'nothing was written: no row, no change, no line in the activity feed');

        // the way back, and the very same write goes through
        $this->perf('POST', '/cycles/' . $w['cycle'] . '/reopen', $this->perfHr)->assertOk();
        $this->perf($method, $path, $caller, $body)->assertStatus($accepted);
    }

    /** @return array<string, array{0: string}> */
    public static function openStates(): array
    {
        return ['draft' => ['draft'], 'active' => ['active'], 'calibration' => ['calibration']];
    }

    #[DataProvider('openStates')]
    public function test_a_cycle_that_is_not_closed_takes_every_write_as_before(string $status): void
    {
        foreach (array_keys(self::writes()) as $key) {
            $w = $this->world($status);
            [$method, $path, $body, $caller, $accepted] = $this->write($key, $w);

            $this->assertSame($accepted, $this->perf($method, $path, $caller, $body)->getStatusCode(), $key . ' on a ' . $status . ' cycle');
        }
    }

    public function test_the_route_table_and_the_cases_above_say_the_same_thing(): void
    {
        $found = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (!str_starts_with($route->uri(), 'api/performance')) {
                continue;
            }
            foreach (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) as $method) {
                $found[] = $method . ' ' . $route->uri();
            }
        }

        $w = $this->world('closed');
        $locked = [];
        foreach (array_keys(self::writes()) as $key) {
            $locked[] = $this->write($key, $w)[5];
        }
        $said = array_values(array_unique(array_merge($locked, array_keys(self::NOT_LOCKED))));

        sort($found);
        sort($said);

        $this->assertSame([], array_values(array_diff($found, $said)), 'a write route nobody said anything about: does a closed cycle lock it? add a case to writes(), or a line to NOT_LOCKED with the reason');
        $this->assertSame([], array_values(array_diff($said, $found)), 'a case or a line for a route that does not exist');
    }

    // ── the way a write names its cycle ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_write_that_names_only_the_review_or_the_appraisal_is_in_their_cycle(): void
    {
        $w = $this->world('closed');

        // a goal that names only its review, a pay revision and a bonus that name only the appraisal: the cycle comes from the one they are about
        foreach (['goal.store.by_review', 'compensation.store.by_appraisal', 'bonus.store.by_appraisal'] as $key) {
            [$method, $path, $body, $caller] = $this->write($key, $w);
            $this->perf($method, $path, $caller, $body)->assertStatus(422)->assertJsonPath('message', self::SENTENCE);
        }
    }

    public function test_a_row_stored_with_no_cycle_at_all_is_in_no_closed_cycle(): void
    {
        // the writes that cannot know a cycle: a row with no cycle, no review and no appraisal belongs to none, so another cycle being closed does not touch it
        $w = $this->world('closed');
        $loose = (int) DB::table('s_performance_bonus_awards')->insertGetId([
            'sub_institute_id' => self::PERF_ORG, 'user_id' => $this->perfEmployee, 'bonus_type' => 'spot', 'currency' => 'INR', 'amount' => 50, 'status' => 'draft', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);

        $this->perf('PUT', '/bonus/' . $loose, $this->perfHr, ['remarks' => 'Still editable'])->assertOk();
        $this->perf('POST', '/bonus', $this->perfHr, ['user_id_target' => $this->perfEmployee, 'amount' => 10])->assertStatus(201);
        $this->perf('PUT', '/bonus/' . $w['bonus'], $this->perfHr, ['remarks' => 'In the closed cycle'])->assertStatus(422);
    }

    public function test_the_cycles_own_edit_is_refused_while_closed_and_is_no_way_back(): void
    {
        $w = $this->world('closed');

        $this->perf('PUT', '/cycles/' . $w['cycle'], $this->perfHr, ['status' => 'active'])->assertStatus(422)->assertJsonPath('message', self::SENTENCE);
        $this->assertSame('closed', DB::table('s_performance_cycles')->where('id', $w['cycle'])->value('status'), 'a PUT is not a reopen: the reopen route is the one door back, with its own line in the trail');

        $this->perf('POST', '/cycles/' . $w['cycle'] . '/reopen', $this->perfHr)->assertOk();
        $this->perf('PUT', '/cycles/' . $w['cycle'], $this->perfHr, ['name' => 'Renamed again'])->assertOk()->assertJsonPath('data.name', 'Renamed again');
    }

    public function test_launching_a_closed_cycle_is_still_refused_in_its_own_words(): void
    {
        $w = $this->world('closed');

        $this->perf('POST', '/cycles/' . $w['cycle'] . '/launch', $this->perfHr)->assertStatus(422)->assertJsonPath('message', 'This cycle is closed and cannot be launched');
    }

    // ── reads are never locked ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_everything_can_still_be_read_on_a_closed_cycle(): void
    {
        $w = $this->world('closed');
        $c = $w['cycle'];

        foreach ([
            '/cycles', "/cycles/{$c}", '/reviews?cycle_id=' . $c, '/reviews/board?cycle_id=' . $c, "/reviews/{$w['review']}", "/reviews/{$w['review']}/notes", "/reviews/{$w['review']}/attachments",
            '/goals?cycle_id=' . $c, '/appraisals?cycle_id=' . $c, '/compensation?cycle_id=' . $c, '/bonus?cycle_id=' . $c, '/calibration-sessions?cycle_id=' . $c,
            "/calibration-sessions/{$w['session']}/grid", '/activity', '/activity/filters', '/filters', '/saved-views',
        ] as $path) {
            $this->perf('GET', $path, $this->perfHr)->assertOk();
        }

        $this->assertSame(1, $this->perf('GET', '/reviews?cycle_id=' . $c, $this->perfHr)->json('pagination.total'), 'and what is read is what is there');
        $this->assertSame('closed', $this->perf('GET', "/cycles/{$c}", $this->perfHr)->json('data.status'));
    }

    // ── a bulk is all or nothing ───────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string, 4: string, 5: string, 6: mixed}> table, bulk path, extra body, key of the row, column, then the value it holds after a bulk */
    public static function bulks(): array
    {
        return [
            'reviews'      => ['s_performance_reviews', '/reviews/bulk', ['action' => 'remind'], 'review', 'last_reminder_at', 'not null', null],
            'appraisals'   => ['s_performance_appraisals', '/appraisals/bulk', ['action' => 'submit'], 'appraisal', 'status', 'pending_approval', 'draft'],
            'compensation' => ['s_performance_compensation_revisions', '/compensation/bulk', ['action' => 'submit'], 'compensation', 'status', 'pending_approval', 'draft'],
            'bonus'        => ['s_performance_bonus_awards', '/bonus/bulk', ['action' => 'submit'], 'bonus', 'status', 'pending_approval', 'draft'],
        ];
    }

    #[DataProvider('bulks')]
    public function test_a_selection_with_one_row_in_a_closed_cycle_changes_nothing_at_all(string $table, string $path, array $body, string $rowKey, string $column, string $after, mixed $untouched): void
    {
        $open = $this->world('active');
        $closed = $this->world('closed');
        $value = static fn (int $id): mixed => DB::table($table)->where('id', $id)->value($column);

        // both together: the whole request is refused, the row of the open cycle included
        $both = $this->perf('POST', $path, $this->perfHr, $body + ['ids' => [$open[$rowKey], $closed[$rowKey]]]);
        $both->assertStatus(422)->assertJsonPath('message', self::SENTENCE);
        $this->assertSame($untouched, $value($open[$rowKey]), 'the row of the OPEN cycle was not touched either');
        $this->assertSame($untouched, $value($closed[$rowKey]));

        // the open one alone goes through, and the closed one is still as it was
        $this->perf('POST', $path, $this->perfHr, $body + ['ids' => [$open[$rowKey]]])->assertOk();
        $changed = $value($open[$rowKey]);
        $after === 'not null' ? $this->assertNotNull($changed) : $this->assertSame($after, $changed);
        $this->assertSame($untouched, $value($closed[$rowKey]));
    }

    public function test_a_calibration_grid_with_one_review_in_a_closed_cycle_is_refused_whole(): void
    {
        // a session of an OPEN cycle that holds a review of a closed one (data from before the lock): the grid is all or none, so nothing is calibrated
        $open = $this->world('active');
        $closed = $this->world('closed');
        DB::table('s_performance_reviews')->where('id', $closed['review'])->update(['calibration_session_id' => $open['session']]);
        $grid = ['ratings' => [['review_id' => $open['review'], 'rating' => 4], ['review_id' => $closed['review'], 'rating' => 4]]];

        $this->perf('PUT', '/calibration-sessions/' . $open['session'] . '/calibrate', $this->perfHr, $grid)->assertStatus(422)->assertJsonPath('message', self::SENTENCE);
        $this->assertNull(DB::table('s_performance_reviews')->where('id', $open['review'])->value('calibrated_rating'), 'the review of the open cycle was not calibrated either');
        $this->assertNull(DB::table('s_performance_reviews')->where('id', $closed['review'])->value('calibrated_rating'));

        $this->perf('PUT', '/calibration-sessions/' . $open['session'] . '/calibrate', $this->perfHr, ['ratings' => [$grid['ratings'][0]]])->assertOk();
        $this->assertEquals(4, DB::table('s_performance_reviews')->where('id', $open['review'])->value('calibrated_rating'));
    }

    public function test_another_organisations_closed_cycle_never_locks_a_selection(): void
    {
        $open = $this->world('active');
        $olga = $this->perfPerson('Olga', 17, self::PERF_OTHER_ORG);
        $theirCycle = $this->perfCycle(5, 'Theirs', self::PERF_OTHER_ORG);
        DB::table('s_performance_cycles')->where('id', $theirCycle)->update(['status' => 'closed']);
        $theirReview = $this->perfReview($theirCycle, 'self_review', ['sub_institute_id' => self::PERF_OTHER_ORG, 'user_id' => $olga, 'manager_id' => null]);

        $bulk = $this->perf('POST', '/reviews/bulk', $this->perfHr, ['ids' => [$open['review'], $theirReview], 'action' => 'remind']);

        $bulk->assertOk()->assertJsonPath('data.affected', 1);
        $this->assertNull(DB::table('s_performance_reviews')->where('id', $theirReview)->value('last_reminder_at'), 'their review is not ours to touch, and their closed cycle did not stop ours');
    }

    // ── reopen ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_reopening_a_closed_cycle_makes_it_active_and_records_it_the_way_close_does(): void
    {
        $w = $this->world('closed');
        $before = DB::table('s_performance_activity_log')->count();

        $response = $this->perf('POST', '/cycles/' . $w['cycle'] . '/reopen', $this->perfHr);

        $response->assertOk()->assertExactJson(['status' => 1, 'message' => 'Cycle reopened.', 'data' => ['id' => $w['cycle'], 'status' => 'active']]);

        $cycle = DB::table('s_performance_cycles')->where('id', $w['cycle'])->first();
        $this->assertSame('active', $cycle->status);
        $this->assertNull($cycle->closed_at, 'an open cycle has no closing time');
        $this->assertSame($this->perfHr, (int) $cycle->updated_by);

        $this->assertSame($before + 1, DB::table('s_performance_activity_log')->count(), 'exactly one line in the trail');
        $line = DB::table('s_performance_activity_log')->orderByDesc('id')->first();
        $this->assertSame('reopened_cycle', $line->action);
        $this->assertSame('cycle', $line->subject_type);
        $this->assertSame($w['cycle'], (int) $line->subject_id);
        $this->assertSame($w['cycle'], (int) $line->cycle_id);
        $this->assertSame($this->perfHr, (int) $line->user_id);
        $this->assertSame([['field' => 'status', 'label' => 'Status', 'old' => 'closed', 'new' => 'active']], json_decode($line->changes, true), 'the same change record close writes, the other way round');
    }

    public function test_only_a_closed_cycle_can_be_reopened(): void
    {
        foreach (['draft', 'active', 'calibration'] as $status) {
            $w = $this->world($status);
            $lines = DB::table('s_performance_activity_log')->count();

            $this->perf('POST', '/cycles/' . $w['cycle'] . '/reopen', $this->perfHr)->assertStatus(422)->assertExactJson(['status' => 0, 'message' => 'Only a closed cycle can be reopened.']);

            $this->assertSame($status, DB::table('s_performance_cycles')->where('id', $w['cycle'])->value('status'), $status . ' is left as it was');
            $this->assertSame($lines, DB::table('s_performance_activity_log')->count(), 'and nothing is recorded');
        }
    }

    public function test_a_cycle_of_another_organisation_or_that_does_not_exist_is_a_404(): void
    {
        $theirs = $this->perfCycle(5, 'Theirs', self::PERF_OTHER_ORG);
        DB::table('s_performance_cycles')->where('id', $theirs)->update(['status' => 'closed']);

        $this->perf('POST', '/cycles/' . $theirs . '/reopen', $this->perfHr)->assertStatus(404)->assertJsonPath('message', 'Cycle not found');
        $this->perf('POST', '/cycles/987654/reopen', $this->perfHr)->assertStatus(404)->assertJsonPath('message', 'Cycle not found');
        $this->assertSame('closed', DB::table('s_performance_cycles')->where('id', $theirs)->value('status'), 'their cycle is as it was');
    }

    public function test_reopening_is_for_hr_and_administrators_only(): void
    {
        $w = $this->world('closed');
        $lines = DB::table('s_performance_activity_log')->count();

        foreach ([$this->perfManager, $this->perfEmployee] as $caller) {   // a reporting manager and an employee
            $this->perf('POST', '/cycles/' . $w['cycle'] . '/reopen', $caller)->assertStatus(403);
        }

        $this->assertSame('closed', DB::table('s_performance_cycles')->where('id', $w['cycle'])->value('status'), 'still closed');
        $this->assertSame($lines, DB::table('s_performance_activity_log')->count());
        $this->assertContains('profile:admin,hr', app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/api/performance/cycles/1/reopen', 'POST'))->gatherMiddleware(), 'the same gate as close');
    }

    public function test_close_then_reopen_then_close_again_works_end_to_end(): void
    {
        $w = $this->world('active');
        $closeAnyway = ['force' => 1];

        $this->perf('POST', '/cycles/' . $w['cycle'] . '/close', $this->perfHr, $closeAnyway)->assertOk();
        $this->assertSame('closed', DB::table('s_performance_cycles')->where('id', $w['cycle'])->value('status'));
        $this->assertNotNull(DB::table('s_performance_cycles')->where('id', $w['cycle'])->value('closed_at'));

        $this->perf('PUT', '/reviews/' . $w['review'], $this->perfHr, ['manager_rating' => 4])->assertStatus(422)->assertJsonPath('message', self::SENTENCE);
        $this->perf('POST', '/cycles/' . $w['cycle'] . '/reopen', $this->perfHr)->assertOk();
        $this->perf('PUT', '/reviews/' . $w['review'], $this->perfHr, ['manager_rating' => 4])->assertOk();

        $this->perf('POST', '/cycles/' . $w['cycle'] . '/close', $this->perfHr, $closeAnyway)->assertOk();
        $this->perf('PUT', '/reviews/' . $w['review'], $this->perfHr, ['manager_rating' => 2])->assertStatus(422);
        $this->assertEquals(4, DB::table('s_performance_reviews')->where('id', $w['review'])->value('manager_rating'), 'the second close locked it again at the rating of the open stretch');
    }

    public function test_the_audit_log_has_its_own_type_for_it_as_it_has_for_close(): void
    {
        $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/api/performance/cycles/5/reopen', 'POST'));
        $declared = RouteDeclarations::find('POST', $route->uri(), $route->getActionName());

        $this->assertNotNull($declared, 'a declared route writes its own event instead of the generic line');
        $this->assertSame('performance.cycle_reopened', $declared['type']);
        $this->assertSame('s_performance_cycles', $declared['table']);
        $this->assertSame([], RouteDeclarations::problems('POST api/performance/cycles/{id}/reopen', $declared));

        $definition = AuditCatalogue::definition('performance.cycle_reopened');
        $this->assertNotNull($definition);
        $this->assertSame('performance', $definition['module']);
        $this->assertStringContainsString('reopened', $definition['summary']);
        $this->assertSame(['status', 'closed_at'], array_keys($definition['fields']));
        $this->assertSame(
            RouteDeclarations::find('POST', 'api/performance/cycles/{id}/close', 'App\\Http\\Controllers\\Api\\Performance\\PerformanceCycleController@close')['table'],
            $declared['table'],
            'declared on the same table as close'
        );
    }

    public function test_the_sentence_is_the_contract(): void
    {
        $this->assertSame(self::SENTENCE, CycleLock::MESSAGE);
    }
}
