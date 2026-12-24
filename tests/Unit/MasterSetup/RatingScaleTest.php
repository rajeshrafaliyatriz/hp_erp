<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\Performance\RatingScale;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reader of Master Setup > Performance rating scale, with every boundary worked out by hand.
 *
 * The pure function first (`labelFor` on the default 5 points, which must say exactly what the code said before this area existed, and on 3, 4, 7 and 10 points, which round a rating to a
 * whole point and map it to the five words by `1 + round((point - 1) * 4 / (points - 1))`, a half rounding up, so point 1 is always the lowest word and the top point the highest), the
 * ranges and thresholds the team comparison counts with, the two small checkers, then the lookup of an organisation's default through the real Resolver. The organisations: 10 (the one
 * under test) and 11 (another one, whose default must never be read for 10).
 */
class RatingScaleTest extends TestCase
{
    private const T = 10;

    /** A day long before any test run, so a version saved from it is in force whatever today is. */
    private const LONG_AGO = '2020-01-01';

    private PolicyStore $store;

    private RatingScale $scale;

    protected function setUp(): void
    {
        parent::setUp();

        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                return [];
            }
        };
        $this->store = new PolicyStore();
        $this->scale = new RatingScale(new Resolver($this->store, $facts));
    }

    /** The policy table exists on every host that has Master Setup; the "no table" test is the one that does not call this. */
    private function table(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /** @param array<string, mixed> $payload */
    private function save(array $payload, string $from = self::LONG_AGO, int $tenant = self::T): void
    {
        $this->store->append($tenant, RatingScale::AREA, Scope::ORGANISATION, '', Version::SET, $payload, $from, min($from, self::LONG_AGO), null, 1);
    }

    // ── the words, by hand ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * points, rating, the label. The rating is rounded to a whole point (a half rounds up) and held to 1 to the points; on 5 points that point is the word, on any other scale the
     * word is `1 + round((point - 1) * 4 / (points - 1))`, a half rounding up (the tables of whole points below are worked out by hand). The number shown is the rating as given.
     *
     * @return array<string, array{0: int, 1: float, 2: string}>
     */
    public static function labels(): array
    {
        $rows = [
            // 5 points: today's words, every half
            [5, 0.0, '0 - Below Expectations'], [5, 0.4, '0.4 - Below Expectations'], [5, 0.5, '0.5 - Below Expectations'], [5, 1.0, '1 - Below Expectations'], [5, 1.4, '1.4 - Below Expectations'],
            [5, 1.5, '1.5 - Needs Improvement'], [5, 2.0, '2 - Needs Improvement'], [5, 2.4, '2.4 - Needs Improvement'], [5, 2.5, '2.5 - Meets'], [5, 3.0, '3 - Meets'],
            [5, 3.4, '3.4 - Meets'], [5, 3.5, '3.5 - Exceeds'], [5, 4.0, '4 - Exceeds'], [5, 4.4, '4.4 - Exceeds'], [5, 4.5, '4.5 - Outstanding'], [5, 5.0, '5 - Outstanding'],
            [5, 7.0, '7 - Outstanding'],   // a rating above the scale (older cycles could be given one) is still called the top word

            // 3 points: whole points 1, 2, 3 are the words 1, 3, 5 (Below Expectations, Meets, Outstanding); 1.5 rounds up to 2 and 2.5 to 3
            [3, 0.0, '0 - Below Expectations'], [3, 0.4, '0.4 - Below Expectations'], [3, 0.5, '0.5 - Below Expectations'], [3, 1.0, '1 - Below Expectations'], [3, 1.4, '1.4 - Below Expectations'],
            [3, 1.5, '1.5 - Meets'], [3, 2.0, '2 - Meets'], [3, 2.4, '2.4 - Meets'], [3, 2.5, '2.5 - Outstanding'], [3, 3.0, '3 - Outstanding'],
            [3, 7.0, '7 - Outstanding'],   // above the scale: held to the top point

            // 4 points: whole points 1 to 4 are the words 1, 2, 4, 5
            [4, 0.0, '0 - Below Expectations'], [4, 1.0, '1 - Below Expectations'], [4, 1.4, '1.4 - Below Expectations'], [4, 1.5, '1.5 - Needs Improvement'], [4, 2.0, '2 - Needs Improvement'],
            [4, 2.4, '2.4 - Needs Improvement'], [4, 2.5, '2.5 - Exceeds'], [4, 3.0, '3 - Exceeds'], [4, 3.4, '3.4 - Exceeds'], [4, 3.5, '3.5 - Outstanding'], [4, 4.0, '4 - Outstanding'],

            // 7 points: whole points 1 to 7 are the words 1, 2, 2, 3, 4, 4, 5
            [7, 0.0, '0 - Below Expectations'], [7, 1.0, '1 - Below Expectations'], [7, 1.5, '1.5 - Needs Improvement'], [7, 2.0, '2 - Needs Improvement'], [7, 3.0, '3 - Needs Improvement'],
            [7, 3.4, '3.4 - Needs Improvement'], [7, 3.5, '3.5 - Meets'], [7, 4.0, '4 - Meets'], [7, 4.4, '4.4 - Meets'], [7, 4.5, '4.5 - Exceeds'], [7, 5.0, '5 - Exceeds'], [7, 6.0, '6 - Exceeds'],
            [7, 6.4, '6.4 - Exceeds'], [7, 6.5, '6.5 - Outstanding'], [7, 7.0, '7 - Outstanding'],

            // 10 points: whole points 1 to 10 are the words 1, 1, 2, 2, 3, 3, 4, 4, 5, 5
            [10, 0.0, '0 - Below Expectations'], [10, 1.0, '1 - Below Expectations'], [10, 2.0, '2 - Below Expectations'], [10, 2.4, '2.4 - Below Expectations'], [10, 2.5, '2.5 - Needs Improvement'],
            [10, 3.0, '3 - Needs Improvement'], [10, 4.0, '4 - Needs Improvement'], [10, 4.5, '4.5 - Meets'], [10, 5.0, '5 - Meets'], [10, 6.0, '6 - Meets'], [10, 6.5, '6.5 - Exceeds'], [10, 7.0, '7 - Exceeds'],
            [10, 8.0, '8 - Exceeds'], [10, 8.5, '8.5 - Outstanding'], [10, 9.0, '9 - Outstanding'], [10, 10.0, '10 - Outstanding'],
        ];

        $out = [];
        foreach ($rows as [$points, $rating, $label]) {
            $out[$points . ' points: ' . $rating] = [$points, $rating, $label];
        }

        return $out;
    }

    #[DataProvider('labels')]
    public function test_a_rating_is_worded_by_hand_on_its_own_scale(int $points, float $rating, string $label): void
    {
        $this->assertSame($label, RatingScale::labelFor($rating, $points));
    }

    /**
     * points => the word (1 Below Expectations to 5 Outstanding) of whole points 1 to `points`, worked out by hand as `1 + round((point - 1) * 4 / (points - 1))`, a half rounding up.
     * Three points: (0, 2, 4) / 2 = 0, 2, 4. Nine points: (0 to 8) * 4 / 8 = 0, 0.5, 1, 1.5 ... 4, so 0.5 and 1.5 and 2.5 and 3.5 round up.
     *
     * @return array<string, array{0: int, 1: list<int>}>
     */
    public static function wholePoints(): array
    {
        return [
            '3 points' => [3, [1, 3, 5]],
            '4 points' => [4, [1, 2, 4, 5]],
            '5 points' => [5, [1, 2, 3, 4, 5]],
            '6 points' => [6, [1, 2, 3, 3, 4, 5]],
            '7 points' => [7, [1, 2, 2, 3, 4, 4, 5]],
            '8 points' => [8, [1, 2, 2, 3, 3, 4, 4, 5]],
            '9 points' => [9, [1, 2, 2, 3, 3, 4, 4, 5, 5]],
            '10 points' => [10, [1, 1, 2, 2, 3, 3, 4, 4, 5, 5]],
        ];
    }

    /** @param list<int> $words */
    #[DataProvider('wholePoints')]
    public function test_every_whole_point_of_every_scale_is_the_word_worked_out_by_hand(int $points, array $words): void
    {
        $this->assertCount($points, $words);
        foreach ($words as $index => $word) {
            $point = $index + 1;
            $this->assertSame($word, RatingScale::bandFor((float) $point, $points), $points . ' points, point ' . $point);
            $this->assertSame(RatingScale::WORDS[$word], explode(' - ', (string) RatingScale::labelFor((float) $point, $points))[1]);
        }
        $this->assertSame(1, $words[0], 'point 1 is always Below Expectations');
        $this->assertSame(5, $words[$points - 1], 'the top point is always Outstanding');
    }

    /** @param list<int> $words */
    #[DataProvider('wholePoints')]
    public function test_the_hand_worked_words_agree_with_the_straight_line_worked_out_a_second_way(int $points, array $words): void
    {
        for ($point = 1; $point <= $points; $point++) {
            $line = 1 + (int) round(($point - 1) * 4 / ($points - 1), 0, PHP_ROUND_HALF_UP);
            $this->assertSame($line, $words[$point - 1], $points . ' points, point ' . $point);
        }
    }

    public function test_on_five_points_a_whole_point_is_its_own_word(): void
    {
        foreach ([1, 2, 3, 4, 5] as $point) {
            $this->assertSame($point, RatingScale::bandFor((float) $point, 5));
        }
    }

    public function test_a_rating_is_rounded_to_a_whole_point_first_with_a_half_rounding_up(): void
    {
        // 10 points: 2.4 is point 2 (word 1) and 2.5 is point 3 (word 2); 4.4 is point 4 (word 2) and 4.5 is point 5 (word 3)
        $this->assertSame([1, 2, 2, 3], [RatingScale::bandFor(2.4, 10), RatingScale::bandFor(2.5, 10), RatingScale::bandFor(4.4, 10), RatingScale::bandFor(4.5, 10)]);
        // 3 points: 1.49 is point 1 and 1.5 is point 2; 0 and 0.49 are held up to point 1, 5 is held down to point 3
        $this->assertSame([1, 1, 1, 3, 5], [RatingScale::bandFor(0.0, 3), RatingScale::bandFor(0.49, 3), RatingScale::bandFor(1.49, 3), RatingScale::bandFor(1.5, 3), RatingScale::bandFor(5.0, 3)]);
    }

    /**
     * points, band => the ratings of that band as [from, to) by hand, from the whole points of the table above: a band's first point minus a half up to its last point plus a half, no limit
     * below for the lowest point and none above for the top point, null when no point is called that word.
     *
     * @return array<string, array{0: int, 1: int, 2: ?array{0: ?float, 1: ?float}}>
     */
    public static function ranges(): array
    {
        return [
            // 10 points: words 1, 1, 2, 2, 3, 3, 4, 4, 5, 5
            '10 points, band 1' => [10, 1, [null, 2.5]], '10 points, band 2' => [10, 2, [2.5, 4.5]], '10 points, band 3' => [10, 3, [4.5, 6.5]],
            '10 points, band 4' => [10, 4, [6.5, 8.5]], '10 points, band 5' => [10, 5, [8.5, null]],
            // 3 points: words 1, 3, 5: nobody is Needs Improvement or Exceeds
            '3 points, band 1' => [3, 1, [null, 1.5]], '3 points, band 2' => [3, 2, null], '3 points, band 3' => [3, 3, [1.5, 2.5]],
            '3 points, band 4' => [3, 4, null], '3 points, band 5' => [3, 5, [2.5, null]],
            // 4 points: words 1, 2, 4, 5
            '4 points, band 1' => [4, 1, [null, 1.5]], '4 points, band 2' => [4, 2, [1.5, 2.5]], '4 points, band 3' => [4, 3, null],
            '4 points, band 4' => [4, 4, [2.5, 3.5]], '4 points, band 5' => [4, 5, [3.5, null]],
            // 7 points: words 1, 2, 2, 3, 4, 4, 5
            '7 points, band 1' => [7, 1, [null, 1.5]], '7 points, band 2' => [7, 2, [1.5, 3.5]], '7 points, band 3' => [7, 3, [3.5, 4.5]],
            '7 points, band 4' => [7, 4, [4.5, 6.5]], '7 points, band 5' => [7, 5, [6.5, null]],
        ];
    }

    /** @param ?array{0: ?float, 1: ?float} $range */
    #[DataProvider('ranges')]
    public function test_the_ratings_of_a_band_are_worked_out_by_hand(int $points, int $band, ?array $range): void
    {
        $this->assertSame($range, RatingScale::ratingRange($band, $points));
    }

    public function test_a_count_by_band_and_the_label_of_each_rating_can_never_disagree(): void
    {
        foreach (range(3, 10) as $points) {
            for ($hundredths = 0; $hundredths <= ($points + 1) * 100; $hundredths++) {
                $rating = $hundredths / 100;
                $inBands = [];
                foreach ([1, 2, 3, 4, 5] as $band) {
                    $range = RatingScale::ratingRange($band, $points);
                    if ($range !== null && ($range[0] === null || $rating >= $range[0]) && ($range[1] === null || $rating < $range[1])) {
                        $inBands[] = $band;
                    }
                }

                $this->assertSame([RatingScale::bandFor($rating, $points)], $inBands, $points . ' points, rating ' . $rating . ' is in exactly the band its label names');
            }
        }
    }

    public function test_the_team_comparison_thresholds_are_the_old_ones_on_five_points_and_move_along_the_same_line(): void
    {
        $this->assertSame([4, 2.5], [RatingScale::topFrom(5), RatingScale::lowBelow(5)], 'the 4 and the 2.5 the team comparison always used');
        // 1 + 3 * 9 / 4 and 1 + 1.5 * 9 / 4 on ten points; 1 + 3 * 2 / 4 and 1 + 1.5 * 2 / 4 on three
        $this->assertSame([7.75, 4.375], [RatingScale::topFrom(10), RatingScale::lowBelow(10)]);
        $this->assertSame([2.5, 1.75], [RatingScale::topFrom(3), RatingScale::lowBelow(3)]);
        $this->assertSame([5.5, 3.25], [RatingScale::topFrom(7), RatingScale::lowBelow(7)]);
    }

    public function test_no_rating_has_no_label_on_any_scale(): void
    {
        foreach (range(3, 10) as $points) {
            $this->assertNull(RatingScale::labelFor(null, $points));
        }
        $this->assertNull(RatingScale::labelFor(null));
    }

    public function test_the_scale_defaults_to_five_points(): void
    {
        $this->assertSame(RatingScale::labelFor(3.5, 5), RatingScale::labelFor(3.5));
        $this->assertSame('4 - Exceeds', RatingScale::labelFor(4.0));
    }

    /** Today's `ratingLabel`, word for word, as the oracle the default 5 points must keep agreeing with. */
    private static function theLabelThisScreenAlwaysShowed(?float $rating): ?string
    {
        if ($rating === null) {
            return null;
        }

        $rounded = (int) round($rating);
        $bands = [5 => 'Outstanding', 4 => 'Exceeds', 3 => 'Meets', 2 => 'Needs Improvement', 1 => 'Below Expectations'];
        $rounded = max(1, min(5, $rounded));
        $display = floor($rating) == $rating ? (string) (int) $rating : number_format($rating, 1);

        return $display . ' - ' . $bands[$rounded];
    }

    public function test_on_the_default_five_points_every_rating_from_0_to_10_is_worded_exactly_as_before(): void
    {
        $checked = 0;
        for ($hundredths = 0; $hundredths <= 1000; $hundredths += 5) {
            $rating = $hundredths / 100;
            $this->assertSame(self::theLabelThisScreenAlwaysShowed($rating), RatingScale::labelFor($rating, 5), 'rating ' . $rating);
            $checked++;
        }
        $this->assertSame(201, $checked);
    }

    public function test_a_higher_rating_is_never_a_lower_word_and_the_ends_of_every_scale_are_the_ends_of_the_words(): void
    {
        foreach (range(3, 10) as $points) {
            $previous = 0;
            for ($tenths = 0; $tenths <= $points * 10; $tenths++) {
                $band = RatingScale::bandFor($tenths / 10, $points);
                $this->assertGreaterThanOrEqual($previous, $band, $points . ' points, rating ' . $tenths / 10);
                $previous = $band;
            }
            $this->assertSame(1, RatingScale::bandFor(0.0, $points), $points . ' points: 0 is the lowest word');
            $this->assertSame(5, RatingScale::bandFor((float) $points, $points), $points . ' points: the top of the scale is the top word');
            $this->assertSame($points . ' - Outstanding', RatingScale::labelFor((float) $points, $points));
            $this->assertSame('0 - Below Expectations', RatingScale::labelFor(0.0, $points));
        }
        $this->assertSame([5 => 'Outstanding', 4 => 'Exceeds', 3 => 'Meets', 2 => 'Needs Improvement', 1 => 'Below Expectations'], RatingScale::WORDS);
    }

    public function test_the_band_of_a_rating_on_the_default_scale_is_not_held_to_one_to_five_and_on_any_other_scale_it_is(): void
    {
        // today's count of a rating band: the rating rounded, outside 1 to 5 it belongs to no band
        $this->assertSame(0, RatingScale::bandOf(0.0, 5));
        $this->assertSame(7, RatingScale::bandOf(7.0, 5));
        $this->assertSame(1, RatingScale::bandFor(0.0, 5));
        $this->assertSame(5, RatingScale::bandFor(7.0, 5));

        $this->assertSame(1, RatingScale::bandOf(0.0, 10));
        $this->assertSame(5, RatingScale::bandOf(12.0, 10));
    }

    public function test_the_refusal_is_a_plain_sentence(): void
    {
        $this->assertSame('A rating on this cycle is from 0 to 7.', RatingScale::refusal(7));
        $this->assertSame('A rating on this cycle is from 0 to 10.', RatingScale::refusal(10));
    }

    // ── the checkers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: ?int}> */
    public static function points(): array
    {
        return [
            '3' => [3, 3], '10' => [10, 10], '7' => [7, 7], 'text' => ['7', 7], 'spaced text' => [' 8 ', 8], 'a whole float' => [6.0, 6], 'whole text with a point' => ['9.0', 9],
            'two' => [2, null], 'eleven' => [11, null], 'zero' => [0, null], 'negative' => [-5, null], 'a fraction' => [7.5, null], 'fraction text' => ['7.5', null], 'word' => ['seven', null],
            'true' => [true, null], 'empty' => ['', null], 'null' => [null, null], 'a list' => [[7], null],
        ];
    }

    #[DataProvider('points')]
    public function test_points_are_a_whole_number_from_3_to_10(mixed $given, ?int $expected): void
    {
        $this->assertSame($expected, RatingScale::points($given));
    }

    public function test_a_cycle_whose_stored_number_is_not_a_scale_is_rated_on_five_points(): void
    {
        $this->assertSame(7, RatingScale::scaleOf(7));
        $this->assertSame(10, RatingScale::scaleOf('10'));
        foreach ([null, 0, 1, 2, 11, 255, 'x', ''] as $stored) {
            $this->assertSame(5, RatingScale::scaleOf($stored), 'stored ' . var_export($stored, true));
        }
    }

    // ── the lookup ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_policy_table_gets_the_default_and_no_error(): void
    {
        // no table() here: this is a host that has not made it
        $this->assertSame(RatingScale::defaults(), $this->scale->for(self::T));
        $this->assertSame(5, $this->scale->defaultPoints(self::T));
    }

    public function test_before_anything_is_saved_the_answer_is_five_points(): void
    {
        $this->table();

        $this->assertSame(['points' => 5, 'source' => 'default'], $this->scale->for(self::T));
    }

    public function test_no_organisation_means_the_default_without_asking_the_database(): void
    {
        $this->assertSame(RatingScale::defaults(), $this->scale->for(0));
        $this->assertSame(RatingScale::defaults(), $this->scale->for(-3));
    }

    public function test_the_organisations_version_applies_and_says_where_it_came_from(): void
    {
        $this->table();
        $this->save(['default_points' => 7]);

        $this->assertSame(['points' => 7, 'source' => 'organisation'], $this->scale->for(self::T));
        $this->assertSame(7, $this->scale->defaultPoints(self::T));
    }

    public function test_a_version_applies_from_its_day_and_a_later_one_replaces_it_from_its_own_day(): void
    {
        $this->table();
        $this->save(['default_points' => 7], '2090-03-01');
        $this->save(['default_points' => 10], '2090-06-01');

        $this->assertSame(RatingScale::defaults(), $this->scale->for(self::T, '2090-02-28'), 'before the first version: the default');
        $this->assertSame(7, $this->scale->for(self::T, '2090-03-01')['points']);
        $this->assertSame(7, $this->scale->for(self::T, '2090-05-31')['points']);
        $this->assertSame(10, $this->scale->for(self::T, '2090-06-01')['points']);
        $this->assertSame(RatingScale::defaults(), $this->scale->for(self::T), 'today is before both: the default still applies');
    }

    public function test_another_organisations_default_is_never_read(): void
    {
        $this->table();
        $this->save(['default_points' => 10], self::LONG_AGO, 11);
        $this->save(['default_points' => 7]);

        $this->assertSame(7, $this->scale->defaultPoints(self::T));
        $this->assertSame(10, $this->scale->defaultPoints(11));
        $this->assertSame(5, $this->scale->defaultPoints(12), 'an organisation with nothing saved');
    }

    public function test_a_stored_default_that_is_impossible_falls_back_to_five_points(): void
    {
        $this->table();
        $row = ['sub_institute_id' => self::T, 'area_key' => RatingScale::AREA, 'scope_type' => 'organisation', 'scope_id' => '', 'version_no' => 1,
            'effective_from' => self::LONG_AGO, 'state' => 'set', 'schema_version' => 1, 'created_at' => '2020-01-01 00:00:00'];

        DB::table(PolicyStore::TABLE)->insert($row + ['payload' => '{"default_points":2}']);
        $this->assertSame(['points' => 5, 'source' => 'organisation'], $this->scale->for(self::T), 'two points is not a scale');

        foreach (['{"default_points":11}', '{"default_points":"high"}', '{"default_points":true}', '{"default_points":null}', '{"other":7}', '{}'] as $payload) {
            DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->update(['payload' => $payload]);
            $this->assertSame(5, $this->scale->defaultPoints(self::T), $payload);
        }

        // numbers written as text are read
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->update(['payload' => '{"default_points":"8"}']);
        $this->assertSame(8, $this->scale->defaultPoints(self::T));
    }

    public function test_a_day_that_is_not_a_date_is_refused_by_the_lookup(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->scale->for(self::T, 'next week');
    }
}
