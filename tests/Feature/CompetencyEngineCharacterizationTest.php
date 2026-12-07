<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyGap;
use App\Services\Competency\ProficiencyService;
use App\Services\Competency\RatingWriter;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsCompetencyEngineWorld;
use Tests\TestCase;

/**
 * THE CAPABILITY ENGINE AS IT BEHAVES TODAY - pinned before anything is changed.
 *
 * Nothing under app/Services/Competency/ProficiencyService, ResolvesCompetencyGap or RatingWriter had a test (Docs/capability-intelligence/03-GAP-ANALYSIS.md GAP18).
 * Every later step that touches the engine (truthful engine FO1a-d, archive gate FO11, approval gate FO10) moves numbers for real people; these tests are what lets that
 * be a deliberate, previewed change instead of a silent one.
 *
 * Two kinds of test live here:
 *   - the engine's DESIGN, which is right and must not move: unmeasured is neither zero nor a pass, a level is a weighted mean of the MEASURED items only, a
 *     tenant never sees another tenant's rows, one writer with a stated policy;
 *   - KNOWN DEFECTS, pinned under a name that says so (`test_known_defect_...`). They describe what is wrong today so that fixing it shows up as a failing test that is
 *     then rewritten on purpose:
 *       GAP1  who rated is ignored         - a self-claim weighs the same as an assessor or a test
 *       GAP2  a missing target is a pass   - a requirement with no level is cast to 0, so everyone "meets" it
 *       GAP5  when it was rated is ignored - a five-year-old rating weighs the same as yesterday's
 *       GAP1b a person's own rating entered through the HR path is protected like an assessor's (10 such rows on tenant 6)
 *
 * The employeesBelowRequired() half of the trait uses SUBSTRING_INDEX (MariaDB only) and is not runnable on the in-memory sqlite the suite uses; it is covered by the
 * oracle script on a real database instead.
 */
class CompetencyEngineCharacterizationTest extends TestCase
{
    use BuildsCompetencyEngineWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCompetencyEngineWorld();
    }

    private function roll(): ProficiencyService
    {
        return new ProficiencyService();
    }

    private function gapEngine(): object
    {
        return new class {
            use ResolvesCompetencyGap;

            public function gap(int $tenant, int $user, int $role): array
            {
                return $this->competencyGapFor($tenant, $user, $role);
            }
        };
    }

    /** A recorder that remembers instead of writing to g2g_event. */
    private function fakeEvents(): object
    {
        return new class extends EventRecorder {
            /** @var list<array<string,mixed>> */
            public array $recorded = [];

            public function record(
                string $type,
                int $subInstituteId,
                string $entityType,
                ?int $entityId,
                ?int $actorId,
                array $payload,
                ?array $metadata = null,
                ?string $idempotencyKey = null,
                ?string $correlationId = null,
                ?string $causationId = null,
                ?int $actingForId = null,
                ?string $occurredAt = null
            ): int {
                $this->recorded[] = compact('type', 'subInstituteId', 'entityType', 'entityId', 'actorId', 'payload');

                return count($this->recorded);
            }
        };
    }

    /* ===================================================================== *
     * ProficiencyService::rollUp - the one named roll-up
     * ===================================================================== */

    public function test_unmeasured_items_are_left_out_of_the_average_and_show_up_as_coverage(): void
    {
        [$i1] = $this->competency(1, 'Back-End Design', [1, 3]);
        $this->rate(self::PERSON_A, $i1, 4);          // the heavy item (weight 3) is not rated

        $r = $this->roll()->rollUp(self::TENANT, self::PERSON_A, [1])[1];

        $this->assertEqualsWithDelta(4.0, $r['level'], 0.0001, 'the level speaks only for what was measured');
        $this->assertEqualsWithDelta(1.0, $r['measured_weight'], 0.0001);
        $this->assertEqualsWithDelta(4.0, $r['total_weight'], 0.0001);
        $this->assertEqualsWithDelta(0.25, $r['coverage'], 0.0001, 'and coverage says how little of the competency that is');
        $this->assertTrue($r['items'][0]['measured']);
        $this->assertSame(4, $r['items'][0]['rating']);
        $this->assertFalse($r['items'][1]['measured']);
        $this->assertNull($r['items'][1]['rating'], 'unmeasured is null, never 0');
    }

    public function test_a_person_nobody_has_rated_has_no_level_which_is_not_zero(): void
    {
        $this->competency(1, 'Back-End Design', [1, 3]);
        $this->competency(3, 'Testing', []);           // a competency with no KASBA items at all

        $out = $this->roll()->rollUp(self::TENANT, self::PERSON_B, [1, 3]);

        $this->assertNull($out[1]['level']);
        $this->assertSame(0.0, $out[1]['coverage']);
        $this->assertNull($out[3]['level'], 'no items means nothing to measure, not a level of 0');
        $this->assertEqualsWithDelta(0.0, $out[3]['total_weight'], 0.0001);
        $this->assertSame([], $out[3]['items']);
    }

    public function test_the_level_is_a_weighted_mean_rounded_to_two_decimals(): void
    {
        [$a, $b] = $this->competency(4, 'Cloud', [1, 2]);
        $this->rate(self::PERSON_A, $a, 4);
        $this->rate(self::PERSON_A, $b, 5);

        // (4*1 + 5*2) / 3 = 4.666...
        $this->assertSame(4.67, $this->roll()->rollUp(self::TENANT, self::PERSON_A, [4])[4]['level']);
    }

    public function test_known_defect_gap1_gap5_the_roll_up_ignores_who_rated_and_how_old_the_rating_is(): void
    {
        [$a, $b] = $this->competency(5, 'Security', [1, 1]);
        // a self-claim made today, and an assessor's judgement made five years ago: both weigh exactly the same
        $this->rate(self::PERSON_A, $a, 5, 'self', self::PERSON_A, '2026-12-01 10:00:00');
        $this->rate(self::PERSON_A, $b, 3, 'manual', 999, '2021-12-01 10:00:00');

        $this->assertEqualsWithDelta(
            4.0,
            $this->roll()->rollUp(self::TENANT, self::PERSON_A, [5])[5]['level'],
            0.0001,
            'TODAY source and age are invisible to the level (GAP1, GAP5). When FO1b/FO1c land, the level may stay the same but the STATE must change.'
        );
    }

    public function test_another_tenants_items_and_ratings_never_count(): void
    {
        [$i1] = $this->competency(1, 'Back-End Design', [1]);
        $this->rate(self::PERSON_A, $i1, 4);

        // the same person has a rating on the same item id under a different tenant, and a foreign item sits under the same competency id
        $this->rate(self::PERSON_A, $i1, 1, 'manual', 999, '2026-12-01 10:00:00', self::OTHER_TENANT);
        $foreign = DB::table('competency_kasba_item')->insertGetId([
            'sub_institute_id' => self::OTHER_TENANT, 'competency_id' => 1, 'kasba_type' => 'skill', 'item_label' => 'foreign', 'weight' => 5,
        ]);
        $this->rate(self::PERSON_A, $foreign, 1, 'manual', 999, '2026-12-01 10:00:00', self::OTHER_TENANT);

        $r = $this->roll()->rollUp(self::TENANT, self::PERSON_A, [1])[1];

        $this->assertEqualsWithDelta(4.0, $r['level'], 0.0001);
        $this->assertEqualsWithDelta(1.0, $r['total_weight'], 0.0001);
        $this->assertCount(1, $r['items']);
    }

    public function test_empty_inputs_return_empty_without_touching_the_database(): void
    {
        $this->assertSame([], $this->roll()->rollUp(self::TENANT, self::PERSON_A, []));
        $this->assertSame([], $this->roll()->rollUpMany(self::TENANT, [], [1]));
        $this->assertSame([], $this->roll()->rollUpMany(self::TENANT, [self::PERSON_A], []));
    }

    /* ===================================================================== *
     * ProficiencyService::rollUpMany - must never drift from rollUp
     * ===================================================================== */

    public function test_roll_up_many_gives_every_person_the_same_answer_as_roll_up(): void
    {
        [$a1, $a2] = $this->competency(1, 'Back-End Design', [1, 3]);
        [$c1, $c2] = $this->competency(4, 'Cloud', [1, 2]);
        $this->rate(self::PERSON_A, $a1, 4);
        $this->rate(self::PERSON_A, $c1, 2);
        $this->rate(self::PERSON_A, $c2, 5);
        $this->rate(self::PERSON_B, $a2, 5);
        // PERSON_C has nothing

        $many = $this->roll()->rollUpMany(self::TENANT, [self::PERSON_A, self::PERSON_B, self::PERSON_C], [1, 4]);

        foreach ([self::PERSON_A, self::PERSON_B, self::PERSON_C] as $person) {
            $one = $this->roll()->rollUp(self::TENANT, $person, [1, 4]);
            foreach ([1, 4] as $cid) {
                foreach (['level', 'measured_weight', 'total_weight', 'coverage'] as $field) {
                    $this->assertEquals(
                        $one[$cid][$field],
                        $many[$person][$cid][$field],
                        "person {$person}, competency {$cid}, {$field}: the two roll-ups disagree"
                    );
                }
            }
        }
    }

    public function test_roll_up_many_counts_an_item_nobody_else_rated_in_everyones_denominator(): void
    {
        [$i1, $i2] = $this->competency(1, 'Back-End Design', [1, 3]);
        $this->rate(self::PERSON_A, $i1, 4);
        $this->rate(self::PERSON_B, $i2, 5);           // an item only B rated

        $many = $this->roll()->rollUpMany(self::TENANT, [self::PERSON_A, self::PERSON_B], [1]);

        $this->assertEqualsWithDelta(4.0, $many[self::PERSON_A][1]['total_weight'], 0.0001, 'A is measured against the whole competency, not just what A was rated on');
        $this->assertEqualsWithDelta(0.25, $many[self::PERSON_A][1]['coverage'], 0.0001);
        $this->assertEqualsWithDelta(0.75, $many[self::PERSON_B][1]['coverage'], 0.0001);
    }

    /* ===================================================================== *
     * ResolvesCompetencyGap::competencyGapFor - required against measured
     * ===================================================================== */

    /** Back-End Design (needs 3), Security (4), Testing (3, optional, no items), Cloud (3). Returns the item ids by competency. */
    private function gapWorld(): array
    {
        $items = [
            1 => $this->competency(1, 'Back-End Design', [1, 3]),
            2 => $this->competency(2, 'Security', [1]),
            3 => $this->competency(3, 'Testing', []),
            5 => $this->competency(5, 'Cloud', [1, 1]),
        ];

        $this->needsLevel(1, 3);
        $this->needsLevel(2, 4);
        $this->needsLevel(3, 3, false);
        $this->needsLevel(5, 3);

        return $items;
    }

    public function test_a_gap_is_met_gap_or_unmeasured_and_never_blurred(): void
    {
        $items = $this->gapWorld();
        $this->rate(self::PERSON_A, $items[1][0], 2);
        $this->rate(self::PERSON_A, $items[1][1], 3);   // level (2*1 + 3*3) / 4 = 2.75 against 3
        $this->rate(self::PERSON_A, $items[2][0], 4);   // exactly the target
        $this->rate(self::PERSON_A, $items[5][0], 5);
        $this->rate(self::PERSON_A, $items[5][1], 2);   // mean 3.5, but one item sits below the bar
        // Testing has no items: nothing can be measured

        $gap = $this->gapEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE);
        $byId = collect($gap['competencies'])->keyBy('competency_id');

        $this->assertSame('gap', $byId[1]['state']);
        $this->assertEqualsWithDelta(2.75, $byId[1]['measured_level'], 0.0001);
        $this->assertEqualsWithDelta(0.25, $byId[1]['gap'], 0.0001, 'the shortfall is required minus measured');

        $this->assertSame('met', $byId[2]['state'], 'a level exactly on the target meets it');
        $this->assertNull($byId[2]['gap']);

        $this->assertSame('unmeasured', $byId[3]['state']);
        $this->assertNull($byId[3]['measured_level'], 'unmeasured has no level');
        $this->assertNull($byId[3]['gap'], 'and no gap: nobody has been measured behind');
        $this->assertFalse($byId[3]['is_mandatory']);

        $this->assertSame('met', $byId[5]['state']);

        $this->assertSame(['competencies_required' => 4, 'competencies_unmeasured' => 1], $gap['coverage']);
    }

    public function test_a_mandatory_item_below_the_bar_is_listed_even_when_the_average_passes(): void
    {
        $items = $this->gapWorld();
        $this->rate(self::PERSON_A, $items[1][0], 2);
        $this->rate(self::PERSON_A, $items[1][1], 3);
        $this->rate(self::PERSON_A, $items[5][0], 5);
        $this->rate(self::PERSON_A, $items[5][1], 2);

        $gap = $this->gapEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE);

        $pairs = collect($gap['mandatory_below_required'])
            ->map(fn ($m) => $m['competency_id'] . ':' . $m['kasba_item_id'] . ':' . $m['rating'] . '<' . $m['required'])
            ->sort()->values()->all();

        $this->assertSame(
            [
                '1:' . $items[1][0] . ':2<3',   // Back-End Design is a gap and its first item is the reason
                '5:' . $items[5][1] . ':2<3',   // Cloud's average is 3.5 (met), yet this item is below the bar
            ],
            $pairs
        );
    }

    public function test_unmeasured_items_and_optional_requirements_are_never_listed_as_shortfalls(): void
    {
        $this->competency(1, 'Back-End Design', [1, 1]);
        $this->competency(2, 'Security', [1]);
        $this->needsLevel(1, 3, true);
        $this->needsLevel(2, 3, false);                 // optional
        $items1 = DB::table('competency_kasba_item')->where('competency_id', 1)->pluck('id')->all();
        $items2 = DB::table('competency_kasba_item')->where('competency_id', 2)->pluck('id')->all();
        $this->rate(self::PERSON_A, $items1[0], 4);     // the other mandatory item is simply unmeasured
        $this->rate(self::PERSON_A, $items2[0], 1);     // far below, but optional

        $this->assertSame([], $this->gapEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE)['mandatory_below_required']);
    }

    public function test_known_defect_gap2_a_requirement_with_no_level_counts_as_met(): void
    {
        [$item] = $this->competency(2, 'Security', [1]);
        $this->needsLevel(2, null);                     // a role "requires" Security but nobody set a level
        $this->rate(self::PERSON_A, $item, 1);          // and the person is at the very bottom

        $row = $this->gapEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE)['competencies'][0];

        $this->assertSame(
            'met',
            $row['state'],
            'TODAY a NULL target is cast to 0.0, so anyone measured at all passes (393 of 1,107 "met" on live tenant 7 are this). FO1a turns it into "no target"; rewrite this test then, on purpose.'
        );
        $this->assertSame(0, $row['required_proficiency']);
        $this->assertNull($row['gap']);
    }

    public function test_requirements_and_ratings_of_another_tenant_are_ignored(): void
    {
        [$item] = $this->competency(2, 'Security', [1]);
        $this->needsLevel(2, 4);
        $this->rate(self::PERSON_A, $item, 2);

        // the same role id and competency id exist in another tenant with a much harder bar; and a high rating sits under that tenant too
        $this->needsLevel(2, 5, true, self::ROLE, self::OTHER_TENANT);
        $this->rate(self::PERSON_A, $item, 5, 'manual', 999, '2026-12-01 10:00:00', self::OTHER_TENANT);

        $rows = $this->gapEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE)['competencies'];

        $this->assertCount(1, $rows);
        $this->assertSame(4, $rows[0]['required_proficiency']);
        $this->assertEqualsWithDelta(2.0, $rows[0]['measured_level'], 0.0001);
        $this->assertSame('gap', $rows[0]['state']);
    }

    public function test_a_role_with_no_requirements_returns_the_empty_shape(): void
    {
        $this->assertSame(
            ['competencies' => [], 'mandatory_below_required' => [], 'coverage' => ['competencies_required' => 0, 'competencies_unmeasured' => 0]],
            $this->gapEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE)
        );
    }

    /* ===================================================================== *
     * RatingWriter - the one writer and its stated policy
     * ===================================================================== */

    private function writer(object $events): RatingWriter
    {
        return new RatingWriter($events);
    }

    private function write(RatingWriter $writer, int $user, int $item, int $rating, string $source, array $extra = []): string
    {
        return $writer->writeItem($extra + [
            'tenant' => self::TENANT, 'user_id' => $user, 'kasba_item_id' => $item, 'rating' => $rating, 'source' => $source, 'competency_id' => 1,
        ]);
    }

    private function history(int $user): \Illuminate\Support\Collection
    {
        return DB::table('competency_rating_history')->where('user_id', $user)->orderBy('id')->get();
    }

    public function test_a_first_rating_is_written_and_history_says_it_was_the_first_measurement(): void
    {
        [$item] = $this->competency(1, 'Back-End Design', [1]);

        $outcome = $this->write($this->writer($this->fakeEvents()), self::PERSON_A, $item, 3, 'manual', ['assessor_id' => 999]);

        $this->assertSame(RatingWriter::WRITTEN, $outcome);
        $row = $this->history(self::PERSON_A)->first();
        $this->assertNull($row->old_rating, 'null means "first measurement", which is not a rise from zero');
        $this->assertSame(3, (int) $row->new_rating);
        $this->assertSame('manual', $row->source);
    }

    public function test_writing_the_same_value_changes_nothing_and_adds_no_history(): void
    {
        [$item] = $this->competency(1, 'Back-End Design', [1]);
        $w = $this->writer($this->fakeEvents());
        $this->write($w, self::PERSON_A, $item, 3, 'self');

        $this->assertSame(RatingWriter::UNCHANGED, $this->write($w, self::PERSON_A, $item, 3, 'self'));
        $this->assertCount(1, $this->history(self::PERSON_A));
    }

    public function test_a_derived_source_cannot_overwrite_an_assessors_rating_unless_forced(): void
    {
        [$item] = $this->competency(1, 'Back-End Design', [1]);
        $this->rate(self::PERSON_A, $item, 4, 'manual', 999);
        $w = $this->writer($this->fakeEvents());

        $this->assertSame(RatingWriter::SKIPPED_ASSESSOR, $this->write($w, self::PERSON_A, $item, 5, 'lms_quiz'));
        $this->assertSame(4, (int) DB::table('competency_kasba_rating')->where('user_id', self::PERSON_A)->value('rating'));

        // HR re-rating their own prior judgement passes force
        $this->assertSame(RatingWriter::WRITTEN, $this->write($w, self::PERSON_A, $item, 5, 'manual', ['force' => true, 'assessor_id' => 999]));
        $this->assertSame(5, (int) DB::table('competency_kasba_rating')->where('user_id', self::PERSON_A)->value('rating'));
    }

    public function test_a_scored_assessment_may_replace_a_self_rating_with_a_higher_one(): void
    {
        [$item] = $this->competency(1, 'Back-End Design', [1]);
        $this->rate(self::PERSON_A, $item, 2, 'self', self::PERSON_A);

        $outcome = $this->write($this->writer($this->fakeEvents()), self::PERSON_A, $item, 4, 'lms_quiz');

        $this->assertSame(RatingWriter::WRITTEN, $outcome, 'a self-claim is the weakest evidence, so a test may supersede it');
    }

    public function test_a_derived_source_may_raise_but_a_drop_is_skipped_unless_allowed(): void
    {
        [$item] = $this->competency(1, 'Back-End Design', [1]);
        $this->rate(self::PERSON_A, $item, 4, 'self', self::PERSON_A);
        $w = $this->writer($this->fakeEvents());

        $this->assertSame(RatingWriter::SKIPPED_LOWER, $this->write($w, self::PERSON_A, $item, 3, 'lms_quiz'));
        $this->assertSame(RatingWriter::WRITTEN, $this->write($w, self::PERSON_A, $item, 3, 'lms_quiz', ['allow_lower' => true]));

        $last = $this->history(self::PERSON_A)->last();
        $this->assertSame(4, (int) $last->old_rating, 'every write records what it replaced, so it is reversible');
        $this->assertSame(3, (int) $last->new_rating);
    }

    public function test_known_defect_gap1b_a_rating_a_person_entered_for_themselves_through_the_hr_path_is_protected_like_an_assessors(): void
    {
        [$item] = $this->competency(1, 'Back-End Design', [1]);
        // source 'manual' (the HR panel) with assessor = the person rated: 10 such rows exist on tenant 6, live and dev
        $this->rate(self::PERSON_A, $item, 3, 'manual', self::PERSON_A);

        $outcome = $this->write($this->writer($this->fakeEvents()), self::PERSON_A, $item, 5, 'lms_quiz');

        $this->assertSame(
            RatingWriter::SKIPPED_ASSESSOR,
            $outcome,
            'TODAY only the source decides, not whether assessor_id equals user_id. FO1b treats that as a self-rating; rewrite this test then, on purpose.'
        );
    }

    public function test_withdrawing_a_rating_returns_the_item_to_unmeasured_and_emits_one_event(): void
    {
        [$item] = $this->competency(1, 'Back-End Design', [1]);
        $this->rate(self::PERSON_A, $item, 4, 'manual', 999);
        $events = $this->fakeEvents();
        $w = $this->writer($events);

        $this->assertSame(RatingWriter::CLEARED, $w->clearItem(self::TENANT, self::PERSON_A, $item, 'manual', 999));

        $this->assertSame(0, DB::table('competency_kasba_rating')->where('user_id', self::PERSON_A)->count());
        $row = $this->history(self::PERSON_A)->last();
        $this->assertSame(4, (int) $row->old_rating);
        $this->assertNull($row->new_rating, 'withdrawn is null (unmeasured), never a rating of 0');

        $this->assertCount(1, $events->recorded);
        $this->assertSame('competency.rating_changed', $events->recorded[0]['type']);
        $this->assertSame(1, $events->recorded[0]['entityId']);
        $this->assertSame([$item], $events->recorded[0]['payload']['kasba_item_ids_changed']);
        $this->assertSame('Back-End Design', $events->recorded[0]['payload']['competency_name']);

        // clearing something that is not rated is a no-op and announces nothing
        $this->assertSame(RatingWriter::UNCHANGED, $w->clearItem(self::TENANT, self::PERSON_A, $item, 'manual', 999));
        $this->assertCount(1, $events->recorded);
    }

    public function test_write_item_and_emit_announces_only_a_real_change(): void
    {
        [$item] = $this->competency(1, 'Back-End Design', [1]);
        $events = $this->fakeEvents();
        $w = $this->writer($events);

        $this->assertSame(RatingWriter::WRITTEN, $w->writeItemAndEmit([
            'tenant' => self::TENANT, 'user_id' => self::PERSON_A, 'kasba_item_id' => $item, 'rating' => 3, 'source' => 'self', 'competency_id' => 1,
        ]));
        // 7 Dec 2026 (merge with main): a real change now announces TWO things - the gap-response chain's `competency.rating_changed` and, since main's knowledge-graph sync, the graph's
        // `competency_kasba_rating.changed`. An UNCHANGED write must still announce neither (asserted below).
        $this->assertCount(2, $events->recorded);
        $this->assertSame(['competency_kasba_rating.changed', 'competency.rating_changed'], array_column($events->recorded, 'type'));

        $this->assertSame(RatingWriter::UNCHANGED, $w->writeItemAndEmit([
            'tenant' => self::TENANT, 'user_id' => self::PERSON_A, 'kasba_item_id' => $item, 'rating' => 3, 'source' => 'self', 'competency_id' => 1,
        ]));
        $this->assertCount(2, $events->recorded, 'an unchanged write must not wake the gap-response chain (nor the graph sync): still the two events of the first, real change');
    }
}
