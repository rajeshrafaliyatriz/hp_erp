<?php

namespace Tests\Feature\Mobility;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Performance\TeamScopeWorldTestCase;

/**
 * Mobility and Performance AFTER the grade system was taken out (S1, 30 Dec 2026, "grade ne kadhi j nakh ... ek bhi jagya e process cycle feature break na thvo joi e"): the screens that used to carry
 * a grade still work, and an OLD screen that still sends one is simply not listened to.
 *
 * Real requests over the real route table with real tokens, in the in-memory world of the team rule, whose tables come from the real migrations (the drop migration included, so the columns are
 * really gone: a write that still named one would fail here the way it would on a host that dropped it). What is proved:
 *   - a promotion is recorded WITHOUT a grade (it used to need a proposed grade), and completing it writes the designation on the person's FIRST LIVE `org_designation` row, or one new row when
 *     the person has none, with no `level` anywhere;
 *   - an internal job is created and edited without a grade (the NOT NULL grade column that forced one is gone), and the job board has no grade filter or grade list left;
 *   - an appraisal is created without a grade;
 *   - a grade an old screen still posts changes nothing and breaks nothing.
 */
class MobilityWithoutGradeTest extends TeamScopeWorldTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // the world's list table keeps the designation only; the real one also has the branch, its stamps and soft deletes (and no `level` any more)
        Schema::table('org_designation', function ($t) {
            $t->string('branch')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        // `jobrole_id` on an appraisal (a later migration) is MySQL-only DDL, so it is added by hand (as the review's is); the filters endpoint builds a name with CONCAT(), which sqlite has not
        Schema::table('s_performance_appraisals', function ($t) {
            $t->unsignedBigInteger('jobrole_id')->nullable();
        });
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map('strval', $parts)));
    }

    /** @param array<string, mixed> $over */
    private function recordPromotion(int $person, array $over = []): int
    {
        $response = $this->api($this->hema, 'POST', '/mobility/promotions', $over + [
            'user_id' => $person, 'current_designation' => 'Accountant', 'proposed_designation' => 'Senior Accountant', 'effective_date' => '2027-01-15', 'remarks' => 'Earned it',
        ]);
        $this->assertSame(201, $response->getStatusCode(), $response->getContent());

        return (int) $response->json('data.id');
    }

    private function complete(int $promotion): void
    {
        $response = $this->api($this->hema, 'PUT', '/mobility/promotions/' . $promotion, ['status' => 'Completed']);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    }

    /** @return list<object> every row of the person, deleted ones included, oldest first */
    private function designationRows(int $person): array
    {
        return DB::table('org_designation')->where('user_id', $person)->orderBy('id')->get()->all();
    }

    // ── the columns are really gone in this world ───────────────────────────────────────────────────────────────────────────────

    public function test_the_world_has_none_of_the_grade_columns(): void
    {
        foreach ([
            's_mobility_jobs' => ['grade'], 's_mobility_promotions' => ['current_grade', 'proposed_grade'],
            's_performance_appraisals' => ['current_grade', 'proposed_grade'], 'org_designation' => ['level'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertFalse(Schema::hasColumn($table, $column), "{$table}.{$column}");
            }
        }
    }

    // ── a promotion ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_promotion_is_recorded_without_any_grade_and_answers_without_one(): void
    {
        $id = $this->recordPromotion($this->asha);

        $row = (array) DB::table('s_mobility_promotions')->where('id', $id)->first();
        $this->assertSame(['Accountant', 'Senior Accountant', 'Pending'], [$row['current_designation'], $row['proposed_designation'], $row['status']]);

        $answer = $this->api($this->hema, 'GET', '/mobility/promotions')->json('data');
        $this->assertCount(1, $answer);
        foreach (['current_grade', 'proposed_grade'] as $key) {
            $this->assertArrayNotHasKey($key, $answer[0], $key);
        }
    }

    public function test_a_grade_an_old_screen_still_posts_is_not_listened_to(): void
    {
        $id = $this->recordPromotion($this->asha, ['current_grade' => 'G1', 'proposed_grade' => 'G2']);

        $this->assertSame(1, DB::table('s_mobility_promotions')->where('id', $id)->count(), 'the promotion is recorded, the grades are not an error');
        $this->assertArrayNotHasKey('proposed_grade', (array) DB::table('s_mobility_promotions')->where('id', $id)->first());
    }

    public function test_completing_a_promotion_gives_a_person_with_no_row_one_row_and_no_level(): void
    {
        $this->assertSame([], $this->designationRows($this->asha));

        $this->complete($this->recordPromotion($this->asha));

        $rows = $this->designationRows($this->asha);
        $this->assertCount(1, $rows);
        $this->assertSame(['Senior Accountant', 'Main', self::ORG], [$rows[0]->designation, $rows[0]->branch, (int) $rows[0]->sub_institute_id]);
        $this->assertNull($rows[0]->deleted_at);
        $this->assertObjectNotHasProperty('level', $rows[0]);
    }

    public function test_completing_a_promotion_tells_the_rest_of_the_system_and_the_event_carries_no_grade(): void
    {
        $this->complete($this->recordPromotion($this->asha));

        $event = DB::table('g2g_event')->where('type', 'employee.role_assigned')->where('entity_id', $this->asha)->first();
        $this->assertNotNull($event, 'the learning that follows a new role still hears about it');

        $payload = json_decode((string) $event->payload, true);
        $this->assertSame('mobility.promotion', $payload['source']);
        $this->assertSame('Senior Accountant', $payload['proposed_designation']);
        $this->assertArrayNotHasKey('proposed_grade', $payload);
    }

    public function test_completing_a_promotion_writes_the_first_live_row_and_leaves_the_others_alone(): void
    {
        // a deleted row first, then two live ones: the row every screen reads is the first LIVE one
        foreach ([['Old', '2026-01-01 00:00:00'], ['First live', null], ['Second live', null]] as [$designation, $deleted]) {
            DB::table('org_designation')->insert(['sub_institute_id' => self::ORG, 'user_id' => $this->ravi, 'designation' => $designation, 'branch' => 'Main', 'deleted_at' => $deleted]);
        }

        $this->complete($this->recordPromotion($this->ravi));

        $this->assertSame(['Old', 'Senior Accountant', 'Second live'], array_map(fn ($row) => $row->designation, $this->designationRows($this->ravi)));
    }

    public function test_a_person_whose_only_row_is_deleted_gets_a_new_live_row_and_the_deleted_one_stays(): void
    {
        DB::table('org_designation')->insert(['sub_institute_id' => self::ORG, 'user_id' => $this->nila, 'designation' => 'Old', 'branch' => 'Main', 'deleted_at' => '2026-01-01 00:00:00']);

        $this->complete($this->recordPromotion($this->nila));

        $rows = $this->designationRows($this->nila);
        $this->assertSame(['Old', 'Senior Accountant'], array_map(fn ($row) => $row->designation, $rows));
        $this->assertNotNull($rows[0]->deleted_at);
        $this->assertNull($rows[1]->deleted_at);
    }

    public function test_completing_one_promotion_changes_nobody_elses_row(): void
    {
        DB::table('org_designation')->insert(['sub_institute_id' => self::ORG, 'user_id' => $this->ravi, 'designation' => 'Clerk', 'branch' => 'Main']);

        $this->complete($this->recordPromotion($this->asha));

        $this->assertSame(['Clerk'], array_map(fn ($row) => $row->designation, $this->designationRows($this->ravi)));
    }

    // ── an internal job ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_job_is_created_and_edited_without_a_grade(): void
    {
        $created = $this->api($this->hema, 'POST', '/mobility/jobs', ['title' => 'Finance Analyst']);
        $this->assertSame(201, $created->getStatusCode(), $created->getContent());
        $id = (int) $created->json('data.id');
        $this->assertArrayNotHasKey('grade', $created->json('data'));
        $this->assertSame('', DB::table('s_mobility_jobs')->where('id', $id)->value('location'), 'the one NOT NULL column that is left is still filled for a save with none');

        $edited = $this->api($this->hema, 'PUT', '/mobility/jobs/' . $id, ['location' => 'Surat', 'vacancies' => 2]);
        $this->assertSame(200, $edited->getStatusCode(), $edited->getContent());
        $this->assertSame(['Surat', 2], [DB::table('s_mobility_jobs')->where('id', $id)->value('location'), (int) DB::table('s_mobility_jobs')->where('id', $id)->value('vacancies')]);
    }

    public function test_a_grade_an_old_screen_still_posts_on_a_job_is_not_listened_to(): void
    {
        $created = $this->api($this->hema, 'POST', '/mobility/jobs', ['title' => 'Typed grade job', 'grade' => 'ZZ-9', 'location' => 'Surat']);
        $this->assertSame(201, $created->getStatusCode(), $created->getContent());
        $id = (int) $created->json('data.id');

        $edited = $this->api($this->hema, 'PUT', '/mobility/jobs/' . $id, ['grade' => 'Q7', 'title' => 'Renamed']);
        $this->assertSame(200, $edited->getStatusCode(), $edited->getContent());
        $this->assertSame('Renamed', DB::table('s_mobility_jobs')->where('id', $id)->value('title'));
        $this->assertArrayNotHasKey('grade', (array) DB::table('s_mobility_jobs')->where('id', $id)->first());
    }

    public function test_the_job_board_has_no_grade_filter_and_the_filters_answer_has_no_grade_list(): void
    {
        $first = (int) $this->api($this->hema, 'POST', '/mobility/jobs', ['title' => 'One', 'location' => 'Surat'])->json('data.id');
        $second = (int) $this->api($this->hema, 'POST', '/mobility/jobs', ['title' => 'Two', 'location' => 'Surat'])->json('data.id');

        // an old screen that still filters by grade gets the whole board, not an error and not an empty one
        $board = $this->api($this->hema, 'GET', '/mobility/jobs?grade=G7');
        $this->assertSame(200, $board->getStatusCode(), $board->getContent());
        $this->assertEqualsCanonicalizing([$first, $second], array_map('intval', array_column($board->json('data'), 'id')));

        $filters = $this->api($this->hema, 'GET', '/mobility/filters');
        $this->assertSame(200, $filters->getStatusCode(), $filters->getContent());
        $this->assertSame([['value' => 'Surat', 'label' => 'Surat']], $filters->json('data.locations'));
        foreach (['grades', 'grade_ladder'] as $key) {
            $this->assertArrayNotHasKey($key, $filters->json('data'), $key);
        }
    }

    // ── an appraisal ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_appraisal_is_created_without_a_grade_and_a_posted_one_is_not_listened_to(): void
    {
        $plain = $this->api($this->hema, 'POST', '/performance/appraisals', ['user_id_target' => $this->asha, 'recommendation' => 'promote', 'current_designation' => 'Analyst', 'proposed_designation' => 'Senior Analyst']);
        $this->assertSame(201, $plain->getStatusCode(), $plain->getContent());

        $old = $this->api($this->hema, 'POST', '/performance/appraisals', ['user_id_target' => $this->ravi, 'recommendation' => 'retain', 'current_grade' => 'G3', 'proposed_grade' => 'G4']);
        $this->assertSame(201, $old->getStatusCode(), $old->getContent());

        foreach ([$plain, $old] as $response) {
            foreach (['current_grade', 'proposed_grade'] as $key) {
                $this->assertArrayNotHasKey($key, $response->json('data'), $key);
            }
        }
        $stored = (array) DB::table('s_performance_appraisals')->where('id', (int) $plain->json('data.id'))->first();
        $this->assertSame(['Analyst', 'Senior Analyst'], [$stored['current_designation'], $stored['proposed_designation']]);
    }
}
