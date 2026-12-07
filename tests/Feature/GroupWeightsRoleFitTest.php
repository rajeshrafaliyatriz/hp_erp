<?php

namespace Tests\Feature;

use App\Support\Competency\GroupWeightStore;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsGroupWeightsWorld;
use Tests\TestCase;

/**
 * Weights per competency group feed an overall "Role fit %" only when an organisation switches it on (FO8, 7 Dec 2026; DEC5 = A).
 *
 * The REAL RoleFitController (only the login lookup is replaced) and the REAL weights store, taxonomy and ranking service on in-memory sqlite, with the one world of BuildsGroupWeightsWorld
 * (read its comment: six requirements in two groups and one unfiled, three people). Every expected number was worked out by hand and is written beside its test.
 *
 *   plain mean (today)   A (0.75 + 1 + 0.75 + 1 + 0.5) / 5 = 0.8     B (1 + 0.5) / 2 = 0.75     C nothing rated
 *   group means          A: Technical 0.8333, Behavioural 1.0, Not filed 0.5        B: Technical 1.0, Not filed 0.5 (Behavioural has nothing measured)
 *
 * What is pinned: OFF answers EXACTLY what the ranking always answered (a frozen literal, with weights saved and the groups there); ON gives the weighted answer, leaves a group with
 * nothing measured out and says so, never divides by zero, never reads another organisation's groups, falls back to the plain mean while the taxonomy is not there; and the preview is
 * the ranking asked about every person, SELECT only.
 */
class GroupWeightsRoleFitTest extends TestCase
{
    use BuildsGroupWeightsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGroupWeightsWorld();
    }

    /** The answer the ranking has always given for this world, written out from the hand calculation above. */
    private function todaysAnswer(): array
    {
        $need = fn (int $id, string $name, int $level) => ['competency_id' => $id, 'name' => $name, 'required_proficiency' => $level];

        return [
            'jobrole_id' => self::ROLE,
            'required'   => [
                $need(1, 'C1 Coding', 4), $need(2, 'C2 Testing', 4), $need(3, 'C3 Design', 4),
                $need(4, 'C4 Teamwork', 3), $need(5, 'C5 Writing', 2), $need(6, 'C6 Listening', 3),
            ],
            'ranked' => [
                ['user_id' => 101, 'name' => 'Asha 101', 'fit_score' => 0.8, 'measured_count' => 5, 'required_count' => 6],
                ['user_id' => 102, 'name' => 'Bela 102', 'fit_score' => 0.75, 'measured_count' => 2, 'required_count' => 6],
                ['user_id' => 103, 'name' => 'Chitra 103', 'fit_score' => null, 'measured_count' => 0, 'required_count' => 6],
            ],
        ];
    }

    // ------------------------------------------------------------------ OFF = today

    public function test_with_the_switch_off_the_answer_is_exactly_what_it_always_was(): void
    {
        $this->assertSame($this->todaysAnswer(), $this->rankRole(), 'no weights saved, the switch never touched');

        // weights ARE saved and the groups are there, but the organisation never switched it on: nothing moves
        $this->typeWeight('Technical', 50);
        $this->typeWeight('Behavioural', 30);
        $this->assertFalse(GroupWeightStore::switchOn(self::TENANT));
        $this->assertSame($this->todaysAnswer(), $this->rankRole(), 'weights saved, switch off');

        // switched on and off again: the row says off explicitly
        $this->switchOn(true);
        $this->switchOn(false);
        $this->assertSame($this->todaysAnswer(), $this->rankRole(), 'an explicit off row');
        $this->assertSame(['jobrole_id', 'required', 'ranked'], array_keys($this->rankRole()), 'no new key at all');
    }

    public function test_with_the_switch_off_and_no_taxonomy_tables_the_answer_is_still_the_old_one(): void
    {
        DB::statement('DROP TABLE competency_taxonomy_link');
        DB::statement('DROP TABLE competency_taxonomy');

        $this->assertSame($this->todaysAnswer(), $this->rankRole());
    }

    // ------------------------------------------------------------------ ON = the weighted mean

    public function test_with_the_switch_on_the_overall_fit_is_the_weighted_mean_of_the_groups(): void
    {
        $this->typeWeight('Technical', 50);
        $this->typeWeight('Behavioural', 30);   // Not filed has no number, so it takes what is left: 20
        $this->switchOn();

        $answer = $this->rankRole();
        $people = $this->byPerson($answer);

        // A: Technical 0.8333 x 50, Behavioural 1.0 x 30, Not filed 0.5 x 20 -> (41.667 + 30 + 10) / 100 = 0.8167
        $a = $people[101];
        $this->assertEqualsWithDelta(0.8167, $a['fit_score'], 0.00006);
        $this->assertSame(0.8, $a['fit_score_unweighted'], 'what the plain mean says, so the change can be seen');
        $this->assertSame(5, $a['measured_count']);
        $this->assertSame(6, $a['required_count']);
        $this->assertSame([], $a['groups_left_out']);
        $this->assertSame(['Behavioural', 'Technical', 'Not filed'], array_column($a['weights_used'], 'group'));
        $this->assertEquals([30.0, 50.0, 20.0], array_column($a['weights_used'], 'weight'), 'a whole number round-trips through JSON as an integer, so compare by value');
        $this->assertSame([1, 3, 1], array_column($a['weights_used'], 'measured'));
        $this->assertSame([$this->groupIds['Behavioural'], $this->groupIds['Technical'], null], array_column($a['weights_used'], 'group_id'));

        // B has nothing measured in Behavioural: it is LEFT OUT and the rest scaled to 100 -> (50 x 1.0 + 20 x 0.5) / 70 = 0.8571; weights 71.43 / 28.57
        $b = $people[102];
        $this->assertEqualsWithDelta(0.8571, $b['fit_score'], 0.00006);
        $this->assertSame(0.75, $b['fit_score_unweighted']);
        $this->assertSame([['group_id' => $this->groupIds['Behavioural'], 'group' => 'Behavioural']], $b['groups_left_out']);
        $this->assertSame(['Technical', 'Not filed'], array_column($b['weights_used'], 'group'));
        $this->assertSame([71.43, 28.57], array_column($b['weights_used'], 'weight'));

        // C has nothing rated: no fit (not a zero), and every group the role uses is left out
        $c = $people[103];
        $this->assertNull($c['fit_score']);
        $this->assertNull($c['fit_score_unweighted']);
        $this->assertSame([], $c['weights_used']);
        $this->assertSame(['Behavioural', 'Technical', 'Not filed'], array_column($c['groups_left_out'], 'group'));

        // the ranking follows the weighted number: B (0.8571) now ranks above A (0.8167), where the plain mean had A first
        $this->assertSame([102, 101, 103], array_column($answer['ranked'], 'user_id'));

        // every old key is still there, and the answer says what it did
        foreach ($answer['ranked'] as $row) {
            foreach (['user_id', 'name', 'fit_score', 'measured_count', 'required_count'] as $key) {
                $this->assertArrayHasKey($key, $row);
            }
        }
        $this->assertSame(['jobrole_id', 'required', 'ranked', 'role_fit_weights'], array_keys($answer));
        $this->assertEquals(
            ['on' => true, 'applied' => true, 'groups' => [
                ['group_id' => $this->groupIds['Behavioural'], 'group' => 'Behavioural', 'weight' => 30.0],
                ['group_id' => $this->groupIds['Technical'], 'group' => 'Technical', 'weight' => 50.0],
                ['group_id' => null, 'group' => 'Not filed', 'weight' => 20.0],
            ]],
            $answer['role_fit_weights']
        );
    }

    public function test_with_the_switch_on_and_no_numbers_every_group_counts_equally(): void
    {
        $this->switchOn();

        $a = $this->byPerson($this->rankRole())[101];

        // three buckets of 33.33 each: (0.8333 + 1.0 + 0.5) / 3 = 0.7778 (the plain mean is 0.8: a group counts once however many requirements it holds)
        $this->assertEqualsWithDelta(0.7778, $a['fit_score'], 0.00006);
        $this->assertSame(0.8, $a['fit_score_unweighted']);
        $this->assertSame([33.33, 33.33, 33.33], array_column($a['weights_used'], 'weight'));
    }

    public function test_a_group_that_counts_for_nothing_and_is_all_a_person_has_gives_no_fit_and_no_error(): void
    {
        // Technical 0 and Behavioural 100: typed numbers fill the total, so Not filed counts for 0 as well. B is measured only in Technical and Not filed -> nothing counts
        $this->typeWeight('Technical', 0);
        $this->typeWeight('Behavioural', 100);
        $this->switchOn();

        $answer = $this->rankRole();
        $b = $this->byPerson($answer)[102];

        $this->assertNull($b['fit_score'], 'no fit - and no division by zero');
        $this->assertSame(0.75, $b['fit_score_unweighted']);
        $this->assertEquals([0.0, 0.0], array_column($b['weights_used'], 'weight'));
        $this->assertEqualsWithDelta(1.0, $this->byPerson($answer)[101]['fit_score'] ?? 0.0, 0.00006, 'A: only Behavioural counts and it is 1.0');
    }

    // ------------------------------------------------------------------ ON but the groups cannot be read

    public function test_with_the_switch_on_and_no_taxonomy_tables_it_says_so_and_the_plain_mean_stands(): void
    {
        DB::statement('DROP TABLE competency_taxonomy_link');
        DB::statement('DROP TABLE competency_taxonomy');
        $this->switchOn();

        $answer = $this->rankRole();

        $this->assertSame($this->todaysAnswer()['ranked'], $answer['ranked'], 'the rows are the old rows, key for key');
        $this->assertSame(
            ['on' => true, 'applied' => false, 'reason' => 'The competency taxonomy is not set up on this database yet, so every requirement counts the same.'],
            $answer['role_fit_weights']
        );
    }

    public function test_with_the_switch_on_and_no_groups_yet_everything_is_one_bucket_and_the_fit_is_the_plain_mean(): void
    {
        DB::table('competency_taxonomy_link')->delete();
        DB::table('competency_taxonomy')->delete();
        $this->switchOn();

        $answer = $this->rankRole();
        $people = $this->byPerson($answer);

        $this->assertSame(0.8, $people[101]['fit_score']);
        $this->assertSame(0.75, $people[102]['fit_score']);
        $this->assertNull($people[103]['fit_score']);
        $this->assertEquals([['group_id' => null, 'group' => 'Not filed', 'weight' => 100.0]], $answer['role_fit_weights']['groups']);
    }

    // ------------------------------------------------------------------ organisations

    public function test_another_organisations_groups_and_switch_never_reach_this_one(): void
    {
        $foreign = $this->addGroup('Foreign group', self::OTHER_TENANT);
        GroupWeightStore::saveWeight(self::OTHER_TENANT, $foreign, 90, 1);
        $this->switchOn(true, self::OTHER_TENANT);

        // the other organisation is on, this one never was
        $this->assertTrue(GroupWeightStore::switchOn(self::OTHER_TENANT));
        $this->assertFalse(GroupWeightStore::switchOn(self::TENANT));
        $this->assertSame($this->todaysAnswer(), $this->rankRole(), 'this organisation: untouched');

        // and once this one is on, only its own groups are named
        $this->switchOn();
        $names = array_column($this->rankRole()['role_fit_weights']['groups'], 'group');
        $this->assertSame(['Behavioural', 'Technical', 'Not filed'], $names);
        $this->assertNotContains('Foreign group', $names);
        $this->assertSame([], GroupWeightStore::typedWeights(self::TENANT), 'the other organisation\'s weight is not this one\'s');
    }

    // ------------------------------------------------------------------ the preview

    public function test_the_preview_is_the_ranking_asked_about_every_person_and_it_only_reads(): void
    {
        $this->typeWeight('Technical', 50);
        $this->typeWeight('Behavioural', 30);
        // the switch is NOT on: the preview says what turning it on would do

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });
        $reply = $this->groupWeightsController()->preview(\Illuminate\Http\Request::create('/x', 'GET'))->getData(true);
        $numbers = $reply['data'];

        // A moves 0.8 -> 0.8167 (1.67 points), B moves 0.75 -> 0.8571 (10.71 points), C has no fit: 2 of 2 people with a fit change, by 6.19 points on average, at most 10.71
        $this->assertTrue($numbers['available']);
        $this->assertFalse($numbers['switch_on']);
        $this->assertSame(3, $numbers['people_in_scope']);
        $this->assertSame(3, $numbers['people_checked']);
        $this->assertSame(1, $numbers['roles_checked']);
        $this->assertSame(2, $numbers['people_with_fit']);
        $this->assertSame(2, $numbers['people_changed']);
        $this->assertEqualsWithDelta(6.2, $numbers['average_points'], 0.051);
        $this->assertEqualsWithDelta(10.7, $numbers['largest_points'], 0.051);
        $this->assertFalse($numbers['limited']);
        $this->assertSame(2, $numbers['groups']);

        $this->assertNotSame([], $statements);
        foreach ($statements as $sql) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $sql, 'the preview reads and nothing else');
        }
        $this->assertFalse(GroupWeightStore::switchOn(self::TENANT), 'and it never touches the switch');
    }

    public function test_the_preview_with_no_numbers_shows_what_equal_weights_do(): void
    {
        // equal weights: A 0.8 -> 0.7778 (2.22 points); B 0.75 -> 0.75 (no change); C has no fit
        $numbers = $this->groupWeightsController()->preview(\Illuminate\Http\Request::create('/x', 'GET'))->getData(true)['data'];

        $this->assertSame(2, $numbers['people_with_fit']);
        $this->assertSame(1, $numbers['people_changed']);
        $this->assertEqualsWithDelta(2.2, $numbers['average_points'], 0.051);
    }

    public function test_the_preview_says_not_available_while_the_taxonomy_is_not_there(): void
    {
        DB::statement('DROP TABLE competency_taxonomy_link');
        DB::statement('DROP TABLE competency_taxonomy');

        $numbers = $this->groupWeightsController()->preview(\Illuminate\Http\Request::create('/x', 'GET'))->getData(true)['data'];

        $this->assertFalse($numbers['available']);
        $this->assertSame(0, $numbers['people_changed']);
        $this->assertSame(0, $numbers['people_checked']);
    }

    public function test_a_preview_limit_that_is_not_a_number_is_a_422(): void
    {
        $response = $this->groupWeightsController()->preview(\Illuminate\Http\Request::create('/x', 'GET', ['limit' => 0]));

        $this->assertSame(422, $response->getStatusCode());
    }
}
