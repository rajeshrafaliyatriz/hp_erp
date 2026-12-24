<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\TalentDashboardController;
use App\Services\Talent\OffboardingCaseFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsMyTalentWorld;
use Tests\TestCase;

/**
 * What the Talent dashboard counts and announces about exits (23 Dec 2026, cold review of the Employee screens).
 *
 * An Employee's own resignation is withdrawn by marking the case 'cancelled' (the row is kept), and the HR Offboarding centre already treats that as over: it is in nobody's list or
 * totals. The dashboard did not: its "Clearances Pending" tile counted the eight default clearance tasks of EVERY case that had a checklist, withdrawn and closed ones included, and its
 * activity feed announced a withdrawn resignation as "<name> submitted voluntary". Resigning and withdrawing in a loop added eight to the tile each time and a line to the feed.
 *
 * `pendingClearances()` feeds both the tile (kpis) and the action items, so it is tested once, directly. `activity()` is private too and is called the way the dashboard calls it.
 */
class TalentDashboardOffboardingTest extends TestCase
{
    use BuildsMyTalentWorld;

    private int $asha;

    private int $ravi;

    private int $meera;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();
        $this->buildFeedTables();

        $this->asha = $this->mtUser(['first_name' => 'Asha', 'last_name' => 'Patel', 'department_id' => 11]);
        $this->ravi = $this->mtUser(['first_name' => 'Ravi', 'last_name' => 'Shah', 'department_id' => 11]);
        $this->meera = $this->mtUser(['first_name' => 'Meera', 'last_name' => 'Joshi', 'department_id' => 12]);
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        parent::tearDown();
    }

    /** The other tables the feed reads, with the columns it reads (the real ones are MariaDB-only or belong to other modules); CONCAT_WS is MariaDB's, which sqlite 3.39 does not have. */
    private function buildFeedTables(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT_WS', fn (...$parts) => implode((string) array_shift($parts), array_filter($parts, fn ($p) => $p !== null && $p !== '')), -1);

        Schema::create('talent_job_postings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title')->nullable();
            $t->timestamp('deleted_at')->nullable();   // the feed no longer announces what a deleted requisition took with it (BE-4, CR1-2)
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->id();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_offers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('application_id')->nullable();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('position')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('s_performance_activity_log', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->text('description')->nullable();
            $t->string('action')->nullable();
            $t->string('actor_name')->nullable();
            $t->string('subject_name')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('s_mobility_transfers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('status')->nullable();
            $t->string('to_department')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_mobility_promotions', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('status')->nullable();
            $t->string('proposed_designation')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    /** An exit case with the eight default clearance tasks (all pending), written the way the HR centre writes one unless the test says otherwise. @param array<string, mixed> $over */
    private function exitCase(int $employeeId, array $over = [], int $tenant = self::ORG): int
    {
        return $this->mtCase($employeeId, $over + ['clearance_tasks' => json_encode(OffboardingCaseFactory::DEFAULT_CLEARANCE_TASKS)], $tenant);
    }

    private function pendingClearances(int $tenant = self::ORG): int
    {
        $controller = app(TalentDashboardController::class);
        $method = new \ReflectionMethod($controller, 'pendingClearances');
        $method->setAccessible(true);

        return $method->invoke($controller, $tenant);
    }

    /** @return list<array<string, mixed>> the activity feed, as the dashboard builds it */
    private function feed(bool $namesVisible = true, int $limit = 10, int $tenant = self::ORG): array
    {
        $controller = app(TalentDashboardController::class);
        $method = new \ReflectionMethod($controller, 'activity');
        $method->setAccessible(true);

        return $method->invoke($controller, $tenant, $limit, $namesVisible);
    }

    /** @return list<string> the lines of the feed that announce an exit */
    private function exitLines(array $feed): array
    {
        return array_values(array_map(fn (array $row) => $row['text'], array_filter($feed, fn (array $row) => $row['type'] === 'offboarding')));
    }

    /* ------------------------------------------------------------------ *
     * The "Clearances Pending" tile
     * ------------------------------------------------------------------ */

    public function test_a_withdrawn_resignation_leaves_nothing_pending(): void
    {
        $this->exitCase($this->asha, ['exit_type' => 'resignation', 'status' => 'cancelled']);

        $this->assertSame(0, $this->pendingClearances(), 'a withdrawn resignation is over; its eight default tasks are nobody\'s to clear');
    }

    public function test_a_closed_exit_leaves_nothing_pending_in_either_spelling(): void
    {
        $this->exitCase($this->asha, ['status' => 'Closed']);
        $this->exitCase($this->ravi, ['status' => 'closed']);

        $this->assertSame(0, $this->pendingClearances(), 'the centre writes \'Closed\', the model \'closed\'; both are finished');
    }

    public function test_exits_still_in_flight_are_counted_in_both_vocabularies(): void
    {
        $this->exitCase($this->asha, ['exit_type' => 'resignation', 'status' => 'initiated']);
        $this->exitCase($this->ravi, ['status' => 'Notice Period']);
        $this->exitCase($this->meera, ['status' => 'Clearance']);

        $this->assertSame(24, $this->pendingClearances(), 'three open exits, eight tasks each');
    }

    public function test_only_the_tasks_still_pending_are_counted(): void
    {
        $this->exitCase($this->asha, ['clearance_tasks' => json_encode([
            ['id' => 'c1', 'department' => 'IT', 'item' => 'Laptop Return', 'status' => 'Pending'],
            ['id' => 'c2', 'department' => 'IT', 'item' => 'Access Revocation', 'status' => 'Cleared'],
            ['id' => 'c3', 'department' => 'HR', 'item' => 'NDA Signoff', 'status' => 'N/A'],
        ])]);

        $this->assertSame(1, $this->pendingClearances(), '\'Cleared\' is done and \'N/A\' is a decision, not an outstanding item');
    }

    public function test_a_withdrawn_or_closed_case_among_live_ones_takes_only_its_own_tasks_out(): void
    {
        $this->exitCase($this->asha, ['exit_type' => 'resignation', 'status' => 'cancelled']);
        $this->exitCase($this->ravi, ['status' => 'Closed']);
        $this->exitCase($this->meera, ['status' => 'Notice Period']);

        $this->assertSame(8, $this->pendingClearances());
    }

    public function test_other_organisations_deleted_cases_and_cases_without_a_checklist_are_not_counted(): void
    {
        $theirs = $this->mtUser(['first_name' => 'Omar', 'last_name' => 'Khan'], self::OTHER_ORG);
        $this->exitCase($theirs, ['status' => 'Notice Period'], self::OTHER_ORG);
        $this->exitCase($this->asha, ['status' => 'Notice Period', 'deleted_at' => self::NOW]);
        $this->mtCase($this->ravi, ['status' => 'Notice Period']);

        $this->assertSame(0, $this->pendingClearances(), 'not ours, deleted, and no checklist');
        $this->assertSame(8, $this->pendingClearances(self::OTHER_ORG), 'the other organisation still sees its own');
    }

    public function test_resigning_and_withdrawing_in_a_loop_cannot_inflate_the_tile(): void
    {
        for ($cycle = 0; $cycle < 25; $cycle++) {
            [$resigned] = $this->mtCall('resign', $this->asha, 'POST', ['last_working_day' => '2027-01-31', 'exit_reason' => 'Better Opportunity']);
            [$withdrawn] = $this->mtCall('withdraw', $this->asha, 'POST');
            $this->assertSame([201, 200], [$resigned, $withdrawn], "cycle $cycle");
        }

        $this->assertSame(25, DB::table('talent_offboarding_cases')->where('employee_id', $this->asha)->count(), 'every withdrawn resignation stays on file');
        $this->assertSame(0, $this->pendingClearances());

        // and a person who resigns for real after all that adds exactly their own eight
        $this->mtCall('resign', $this->asha, 'POST', ['last_working_day' => '2027-01-31', 'exit_reason' => 'Relocation']);
        $this->assertSame(8, $this->pendingClearances());
    }

    /* ------------------------------------------------------------------ *
     * The activity feed
     * ------------------------------------------------------------------ */

    public function test_the_feed_does_not_announce_a_withdrawn_resignation(): void
    {
        $this->exitCase($this->asha, ['exit_type' => 'resignation', 'status' => 'cancelled', 'created_at' => '2026-12-20 09:00:00']);
        $this->exitCase($this->ravi, ['status' => 'Notice Period', 'created_at' => '2026-12-19 09:00:00']);

        $this->assertSame(['Ravi Shah submitted voluntary'], $this->exitLines($this->feed()));
    }

    public function test_the_feed_does_not_announce_a_closed_exit(): void
    {
        $this->exitCase($this->asha, ['status' => 'Closed', 'created_at' => '2026-12-20 09:00:00']);
        $this->exitCase($this->ravi, ['status' => 'closed', 'created_at' => '2026-12-19 09:00:00']);
        $this->exitCase($this->meera, ['status' => 'Clearance', 'exit_type' => 'involuntary', 'created_at' => '2026-12-18 09:00:00']);

        $this->assertSame(['Meera Joshi submitted involuntary'], $this->exitLines($this->feed()));
    }

    public function test_withdrawn_resignations_do_not_use_up_the_places_of_the_feed(): void
    {
        foreach (['2026-12-20', '2026-12-19', '2026-12-18'] as $day) {
            $this->exitCase($this->asha, ['exit_type' => 'resignation', 'status' => 'cancelled', 'created_at' => $day . ' 09:00:00']);
        }
        $this->exitCase($this->ravi, ['status' => 'Notice Period', 'created_at' => '2026-12-10 09:00:00']);
        $this->exitCase($this->meera, ['status' => 'Notice Period', 'created_at' => '2026-12-09 09:00:00']);

        $this->assertSame(
            ['Ravi Shah submitted voluntary', 'Meera Joshi submitted voluntary'],
            $this->exitLines($this->feed(true, 2)),
            'the three newest rows are withdrawn ones: the two places go to the live exits behind them'
        );
    }

    public function test_the_feed_still_hides_the_name_from_a_caller_who_may_not_see_it(): void
    {
        $this->exitCase($this->ravi, ['status' => 'Notice Period']);

        $this->assertSame(['An employee submitted voluntary'], $this->exitLines($this->feed(false)));
    }

    public function test_the_feed_of_one_organisation_holds_nothing_of_another(): void
    {
        $theirs = $this->mtUser(['first_name' => 'Omar', 'last_name' => 'Khan'], self::OTHER_ORG);
        $this->exitCase($theirs, ['status' => 'Notice Period'], self::OTHER_ORG);

        $this->assertSame([], $this->exitLines($this->feed()));
        $this->assertSame(['Omar Khan submitted voluntary'], $this->exitLines($this->feed(true, 10, self::OTHER_ORG)));
    }
}
