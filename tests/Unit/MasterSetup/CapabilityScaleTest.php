<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\Competency\AssessmentScoringService;
use App\Services\Competency\CapabilityScale;
use App\Services\Competency\EvidenceRules;
use App\Services\Competency\RatingWriter;
use App\Services\DeepSeekService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reader of Master Setup > Capability scale and scoring, with every boundary worked out by hand.
 *
 * The pure function first (`ratingFor` on today's scale 90 / 75 / 60 / 40 and on two scales of an organisation's own, one with halves), the two small checkers, then the lookup of an
 * organisation's scale through the real Resolver. The organisations: 10 (the one under test) and 11 (another one, whose scale must never be read for 10).
 */
class CapabilityScaleTest extends TestCase
{
    private const T = 10;

    /** A day long before any test run, so a version saved from it is in force whatever today is. */
    private const LONG_AGO = '2020-01-01';

    private PolicyStore $store;

    private CapabilityScale $scale;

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
        $this->scale = new CapabilityScale(new Resolver($this->store, $facts));
    }

    /** The policy table exists on every host that has Master Setup; the "no table" test is the one that does not call this. */
    private function table(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /** @param array<string, mixed> $payload */
    private function save(array $payload, string $from = self::LONG_AGO, int $tenant = self::T): void
    {
        $this->store->append($tenant, CapabilityScale::AREA, Scope::ORGANISATION, '', Version::SET, $payload, $from, min($from, self::LONG_AGO), null, 1);
    }

    // ── the pure function ────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: float, 1: int}> percent => level on today's scale: 90 / 75 / 60 / 40 */
    public static function defaultScale(): array
    {
        return [
            '100 is level 5' => [100.0, 5],
            '90 exactly is level 5' => [90.0, 5],
            '89.9 is level 4' => [89.9, 4],
            '75 exactly is level 4' => [75.0, 4],
            '74.99 is level 3' => [74.99, 3],
            '60 exactly is level 3' => [60.0, 3],
            '59.99 is level 2' => [59.99, 2],
            '40 exactly is level 2' => [40.0, 2],
            '39.9 is level 1' => [39.9, 1],
            '0 is level 1' => [0.0, 1],
            'a negative percent is still level 1' => [-5.0, 1],
        ];
    }

    #[DataProvider('defaultScale')]
    public function test_the_default_scale_puts_each_boundary_in_the_higher_level(float $percent, int $level): void
    {
        $this->assertSame($level, CapabilityScale::ratingFor($percent, CapabilityScale::DEFAULT_BANDS));
    }

    /** @return array<string, array{0: float, 1: int}> percent => level on 85 / 70 / 55 / 30 */
    public static function customScale(): array
    {
        return [
            '85 exactly is level 5' => [85.0, 5],
            '84.9 is level 4' => [84.9, 4],
            '70 exactly is level 4' => [70.0, 4],
            '69.99 is level 3' => [69.99, 3],
            '55 exactly is level 3' => [55.0, 3],
            '54.5 is level 2' => [54.5, 2],
            '30 exactly is level 2' => [30.0, 2],
            '29.9 is level 1' => [29.9, 1],
            '0 is level 1' => [0.0, 1],
            '89 would have been level 4 on the default scale, here it is level 5' => [89.0, 5],
        ];
    }

    #[DataProvider('customScale')]
    public function test_an_organisations_own_scale_moves_every_boundary(float $percent, int $level): void
    {
        $this->assertSame($level, CapabilityScale::ratingFor($percent, [5 => 85.0, 4 => 70.0, 3 => 55.0, 2 => 30.0]));
    }

    /** @return array<string, array{0: float, 1: int}> percent => level on 97.5 / 82.5 / 62.5 / 42.5 */
    public static function scaleWithHalves(): array
    {
        return [
            '97.5 exactly is level 5' => [97.5, 5],
            '97.4 is level 4' => [97.4, 4],
            '82.5 exactly is level 4' => [82.5, 4],
            '82.49 is level 3' => [82.49, 3],
            '62.5 exactly is level 3' => [62.5, 3],
            '62.4 is level 2' => [62.4, 2],
            '42.5 exactly is level 2' => [42.5, 2],
            '42.4 is level 1' => [42.4, 1],
        ];
    }

    #[DataProvider('scaleWithHalves')]
    public function test_halves_are_real_boundaries(float $percent, int $level): void
    {
        $this->assertSame($level, CapabilityScale::ratingFor($percent, [5 => 97.5, 4 => 82.5, 3 => 62.5, 2 => 42.5]));
    }

    public function test_the_order_the_bands_are_given_in_does_not_matter_and_a_floor_for_level_1_is_harmless(): void
    {
        $this->assertSame(4, CapabilityScale::ratingFor(80.0, [2 => 40.0, 5 => 90.0, 3 => 60.0, 4 => 75.0]));
        $this->assertSame(1, CapabilityScale::ratingFor(10.0, [5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0, 1 => 0.0]));
        $this->assertSame(5, CapabilityScale::ratingFor(90.0, ['5' => 90, '4' => 75, '3' => 60, '2' => 40]), 'whole numbers and text keys read the same');
    }

    public function test_the_default_scale_is_exactly_what_the_code_did_before(): void
    {
        $this->assertSame([5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0], CapabilityScale::DEFAULT_BANDS);
        $this->assertSame(2, CapabilityScale::DEFAULT_MIN_QUESTIONS);
        $this->assertSame(['bands' => [5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0], 'min_questions' => 2, 'source' => 'default'], CapabilityScale::defaults());

        // the three places that used to carry their own copy now point here, so they cannot drift
        $this->assertSame(90.0, AssessmentScoringService::RATING_BANDS[5]['min']);
        $this->assertSame(75.0, AssessmentScoringService::RATING_BANDS[4]['min']);
        $this->assertSame(60.0, AssessmentScoringService::RATING_BANDS[3]['min']);
        $this->assertSame(40.0, AssessmentScoringService::RATING_BANDS[2]['min']);
        $this->assertSame(0.0, AssessmentScoringService::RATING_BANDS[1]['min']);
        $this->assertSame(2, AssessmentScoringService::MIN_QUESTIONS_TO_PROPOSE);
        $this->assertSame(2, EvidenceRules::MIN_QUESTIONS);
    }

    public function test_the_two_old_functions_still_answer_the_old_way_with_no_organisation(): void
    {
        $scoring = new AssessmentScoringService($this->createMock(DeepSeekService::class), $this->createMock(RatingWriter::class), null, $this->scale);

        foreach (self::defaultScale() as [$percent, $level]) {
            $this->assertSame($level, $scoring->ratingFor($percent), "ratingFor({$percent}) with no organisation");
            $this->assertSame($level, EvidenceRules::scoreBand($percent), "scoreBand({$percent}) with no bands");
        }
    }

    // ── the two checkers ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: ?float}> */
    public static function percents(): array
    {
        return [
            '1 is the lowest' => [1, 1.0],
            '100 is the highest' => [100, 100.0],
            'a half' => [82.5, 82.5],
            'text' => ['82.5', 82.5],
            'text with spaces' => [' 90 ', 90.0],
            'a whole number as a float' => [75.0, 75.0],
            'zero' => [0, null],
            'half a percent is below the lowest' => [0.5, null],
            'just over 100' => [100.5, null],
            '101' => [101, null],
            'a quarter is not a step of one half' => [82.25, null],
            'a tenth is not a step of one half' => [89.9, null],
            'words' => ['ninety', null],
            'true' => [true, null],
            'null' => [null, null],
            'empty text' => ['', null],
            'a list' => [[90], null],
        ];
    }

    #[DataProvider('percents')]
    public function test_a_percent_is_a_number_from_1_to_100_in_steps_of_one_half(mixed $given, ?float $expected): void
    {
        $this->assertSame($expected, CapabilityScale::percent($given));
    }

    /** @return array<string, array{0: mixed, 1: ?int}> */
    public static function questionCounts(): array
    {
        return [
            '1' => [1, 1],
            '10' => [10, 10],
            'text' => [' 3 ', 3],
            'a whole float' => [2.0, 2],
            '0' => [0, null],
            '11' => [11, null],
            'a fraction' => [2.5, null],
            'true' => [true, null],
            'null' => [null, null],
            'empty text' => ['', null],
            'words' => ['two', null],
        ];
    }

    #[DataProvider('questionCounts')]
    public function test_the_minimum_of_questions_is_a_whole_number_from_1_to_10(mixed $given, ?int $expected): void
    {
        $this->assertSame($expected, CapabilityScale::questions($given));
    }

    public function test_bands_are_a_scale_only_when_all_four_are_valid_and_strictly_go_down(): void
    {
        $this->assertSame([5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0], CapabilityScale::cleanBands(['5' => '90', '4' => 75, '3' => 60.0, '2' => 40]));
        $this->assertNull(CapabilityScale::cleanBands([5 => 90, 4 => 90, 3 => 60, 2 => 40]), 'equal is not below');
        $this->assertNull(CapabilityScale::cleanBands([5 => 90, 4 => 95, 3 => 60, 2 => 40]), 'level 4 above level 5');
        $this->assertNull(CapabilityScale::cleanBands([5 => 90, 4 => 75, 3 => 60]), 'level 2 missing');
        $this->assertNull(CapabilityScale::cleanBands([5 => 90, 4 => 75, 3 => 60, 2 => 40, 1 => 0]), 'level 1 has no start of its own');
        $this->assertNull(CapabilityScale::cleanBands([5 => 90, 4 => 75, 3 => 60, 2 => 0]), 'level 2 at 0 would leave no level 1');
        $this->assertNull(CapabilityScale::cleanBands([5 => 101, 4 => 75, 3 => 60, 2 => 40]));
        $this->assertNull(CapabilityScale::cleanBands('90/75/60/40'));
        $this->assertNull(CapabilityScale::cleanBands(null));
    }

    // ── the lookup ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_policy_table_gets_the_defaults_and_no_error(): void
    {
        // no table() here: this is a host that has not made it
        $this->assertSame(CapabilityScale::defaults(), $this->scale->for(self::T));
        $this->assertSame(CapabilityScale::DEFAULT_BANDS, $this->scale->bands(self::T));
        $this->assertSame(2, $this->scale->minQuestions(self::T));
    }

    public function test_before_anything_is_saved_the_answer_is_todays_scale(): void
    {
        $this->table();

        $this->assertSame(['bands' => [5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0], 'min_questions' => 2, 'source' => 'default'], $this->scale->for(self::T));
    }

    public function test_no_organisation_means_the_defaults_without_asking_the_database(): void
    {
        $this->assertSame(CapabilityScale::defaults(), $this->scale->for(0));
        $this->assertSame(CapabilityScale::defaults(), $this->scale->for(-3));
    }

    public function test_the_organisations_version_applies_and_says_where_it_came_from(): void
    {
        $this->table();
        $this->save(['bands' => ['5' => 85, '4' => 70.5, '3' => 55, '2' => 30], 'min_questions' => 3]);

        $this->assertSame(['bands' => [5 => 85.0, 4 => 70.5, 3 => 55.0, 2 => 30.0], 'min_questions' => 3, 'source' => 'organisation'], $this->scale->for(self::T));
        $this->assertSame([5 => 85.0, 4 => 70.5, 3 => 55.0, 2 => 30.0], $this->scale->bands(self::T));
        $this->assertSame(3, $this->scale->minQuestions(self::T));
    }

    public function test_a_version_applies_from_its_day_and_a_later_one_replaces_it_from_its_own_day(): void
    {
        $this->table();
        $this->save(['bands' => [5 => 85, 4 => 70, 3 => 55, 2 => 30], 'min_questions' => 3], '2090-03-01');
        $this->save(['bands' => [5 => 95, 4 => 80, 3 => 65, 2 => 50], 'min_questions' => 4], '2090-06-01');

        $this->assertSame(CapabilityScale::defaults(), $this->scale->for(self::T, '2090-02-28'), 'before the first version: the defaults');
        $this->assertSame([5 => 85.0, 4 => 70.0, 3 => 55.0, 2 => 30.0], $this->scale->for(self::T, '2090-03-01')['bands']);
        $this->assertSame(3, $this->scale->for(self::T, '2090-05-31')['min_questions']);
        $this->assertSame([5 => 95.0, 4 => 80.0, 3 => 65.0, 2 => 50.0], $this->scale->for(self::T, '2090-06-01')['bands']);
        $this->assertSame(4, $this->scale->for(self::T, '2090-06-01')['min_questions']);
        $this->assertSame(CapabilityScale::defaults(), $this->scale->for(self::T), 'today is before both: the defaults still apply');
    }

    public function test_another_organisations_scale_is_never_read(): void
    {
        $this->table();
        $this->save(['bands' => [5 => 99, 4 => 80, 3 => 60, 2 => 20], 'min_questions' => 9], self::LONG_AGO, 11);
        $this->save(['bands' => [5 => 85, 4 => 70, 3 => 55, 2 => 30], 'min_questions' => 3]);

        $this->assertSame(85.0, $this->scale->for(self::T)['bands'][5]);
        $this->assertSame(99.0, $this->scale->for(11)['bands'][5]);
        $this->assertSame(CapabilityScale::defaults(), $this->scale->for(12), 'an organisation with nothing saved');
    }

    public function test_a_stored_scale_that_is_impossible_falls_back_to_the_default_for_that_part_only(): void
    {
        $this->table();
        $row = ['sub_institute_id' => self::T, 'area_key' => CapabilityScale::AREA, 'scope_type' => 'organisation', 'scope_id' => '', 'version_no' => 1,
            'effective_from' => self::LONG_AGO, 'state' => 'set', 'schema_version' => 1, 'created_at' => '2020-01-01 00:00:00'];

        // bands that do not go down are not a scale: all four fall back together, the minimum that is fine is kept
        DB::table(PolicyStore::TABLE)->insert($row + ['payload' => '{"bands":{"5":60,"4":75,"3":60,"2":40},"min_questions":4}']);
        $this->assertSame(['bands' => CapabilityScale::DEFAULT_BANDS, 'min_questions' => 4, 'source' => 'organisation'], $this->scale->for(self::T));

        // a minimum of nothing falls back to 2 and the bands that are fine are kept
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->update(['payload' => '{"bands":{"5":85,"4":70,"3":55,"2":30},"min_questions":0}']);
        $this->assertSame(['bands' => [5 => 85.0, 4 => 70.0, 3 => 55.0, 2 => 30.0], 'min_questions' => 2, 'source' => 'organisation'], $this->scale->for(self::T));

        // numbers written as text are read
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->update(['payload' => '{"bands":{"5":"85","4":"70","3":"55","2":"30"},"min_questions":"3"}']);
        $this->assertSame(['bands' => [5 => 85.0, 4 => 70.0, 3 => 55.0, 2 => 30.0], 'min_questions' => 3, 'source' => 'organisation'], $this->scale->for(self::T));

        // nothing usable at all
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->update(['payload' => '{"bands":"high","min_questions":true}']);
        $this->assertSame(['bands' => CapabilityScale::DEFAULT_BANDS, 'min_questions' => 2, 'source' => 'organisation'], $this->scale->for(self::T));
    }

    public function test_a_day_that_is_not_a_date_is_refused_by_the_lookup(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->scale->for(self::T, 'next week');
    }

    public function test_the_organisations_scale_reaches_the_two_functions_that_take_a_tenant(): void
    {
        $this->table();
        $this->save(['bands' => [5 => 85, 4 => 70, 3 => 55, 2 => 30], 'min_questions' => 3]);
        $scoring = new AssessmentScoringService($this->createMock(DeepSeekService::class), $this->createMock(RatingWriter::class), null, $this->scale);

        $this->assertSame(5, $scoring->ratingFor(88.0, self::T), '88 is level 5 on this organisation\'s scale');
        $this->assertSame(4, $scoring->ratingFor(88.0), 'and level 4 on today\'s: no organisation, no change');
        $this->assertSame(4, $scoring->ratingFor(88.0, 11), 'another organisation has nothing saved');
        $this->assertSame(5, CapabilityScale::ratingFor(88.0, $this->scale->bands(self::T)));
        $this->assertSame(5, EvidenceRules::scoreBand(88.0, $this->scale->bands(self::T)));
    }

    public function test_the_bands_a_screen_is_shown_keep_the_old_shape_and_carry_the_organisations_numbers(): void
    {
        $scoring = new AssessmentScoringService($this->createMock(DeepSeekService::class), $this->createMock(RatingWriter::class), null, $this->scale);

        // nothing saved (and no table on this host): exactly what the constant says
        $this->assertSame(AssessmentScoringService::RATING_BANDS, $scoring->publishedBands(self::T));
        // slice 2 (D33): the constant speaks the ONE default set of words (it was Expert / Advanced / Intermediate / Basic / Awareness), each followed by what the band means
        $this->assertSame([
            'Strategic Leadership - near-complete mastery',
            'Advanced Practice - solid working command',
            'Applied Expertise - dependable on routine work',
            'Working Knowledge - has the foundations',
            'Awareness - aware of it, not yet able',
        ], array_column(AssessmentScoringService::RATING_BANDS, 'label'));

        $this->table();
        $this->save(['bands' => [5 => 85, 4 => 70, 3 => 55, 2 => 30], 'min_questions' => 3]);
        $shown = $scoring->publishedBands(self::T);

        $this->assertSame([5, 4, 3, 2, 1], array_keys($shown));
        $this->assertSame([85.0, 70.0, 55.0, 30.0, 0.0], array_column($shown, 'min'));
        $this->assertSame(array_column(AssessmentScoringService::RATING_BANDS, 'label'), array_column($shown, 'label'), 'no level is reworded here, so the words are the default set whatever the numbers are');
        $this->assertSame(['min' => 85.0, 'label' => 'Strategic Leadership - near-complete mastery'], $shown[5]);
    }
}
