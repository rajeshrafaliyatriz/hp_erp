<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\RatingScaleArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use App\Services\Performance\RatingScale;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The area "Performance rating scale": what it is, how a payload is cleaned and checked (`{default_points: 3..10}`, nothing else), how it is said in plain sentences, and the preview,
 * whose words are worked out by hand here.
 */
class RatingScaleAreaTest extends TestCase
{
    private const T = 10;

    private RatingScaleArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = new RatingScaleArea();
    }

    /** @return array<string, string> the messages by field, for a payload that must be refused */
    private function refused(array $payload): array
    {
        try {
            $this->area->normalise(self::T, $payload);
        } catch (PolicyException $e) {
            $this->assertSame('invalid', $e->reason);
            $this->assertSame(422, $e->status);
            $this->assertSame('Some of these settings need attention.', $e->getMessage());

            return $e->fields;
        }
        $this->fail('the payload was accepted: ' . json_encode($payload));
    }

    // ── what the area is ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_is_the_talent_area_for_the_whole_organisation_and_has_no_on_off(): void
    {
        $this->assertSame('performance.rating_scale', $this->area->key());
        $this->assertSame('talent', $this->area->module());
        $this->assertSame('Performance rating scale', $this->area->title());
        $this->assertSame('How many points a new review cycle is rated on.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION], $this->area->scopes(), 'the default is not per department');
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame([], $this->area->presets());
        $this->assertSame(['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false], $this->area->pickers(self::T));
    }

    public function test_it_has_one_setting_with_readers_that_exist_so_the_area_is_whole_and_shown(): void
    {
        $settings = $this->area->settings();

        $this->assertCount(1, $settings);
        $setting = $settings[0];
        $this->assertSame('default_points', $setting->key);
        $this->assertSame('Points on a new review cycle\'s rating scale', $setting->label);
        $this->assertSame('whole', $setting->type);
        $this->assertSame(['points', 3, 10, 5], [$setting->unit, $setting->min, $setting->max, $setting->default]);
        $this->assertSame([
            'App\Services\Performance\RatingScale::defaultPoints',
            'App\Http\Controllers\Api\Performance\PerformanceCycleController::store',
            'App\Http\Controllers\Api\Performance\PerformanceOverviewController::filters',
        ], $setting->readers);
        $this->assertSame([], $this->area->missingReaders(), 'every reader the setting names exists');
        $this->assertArrayHasKey('performance.rating_scale', app(AreaRegistry::class)->visible(), 'the area is in the shipped list and shown');
        $this->assertSame('talent', app(AreaRegistry::class)->find('performance.rating_scale')?->module());
    }

    // ── normalise ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_valid_payload_is_stored_as_a_whole_number(): void
    {
        $this->assertSame(['default_points' => 5], $this->area->normalise(self::T, ['default_points' => 5]));
        $this->assertSame(['default_points' => 3], $this->area->normalise(self::T, ['default_points' => 3]));
        $this->assertSame(['default_points' => 10], $this->area->normalise(self::T, ['default_points' => 10]));
        $this->assertSame(['default_points' => 7], $this->area->normalise(self::T, ['default_points' => ' 7 ']), 'typed-in text is read');
        $this->assertSame(['default_points' => 8], $this->area->normalise(self::T, ['default_points' => 8.0]));
    }

    public function test_the_stored_payload_survives_a_round_trip_through_json(): void
    {
        $clean = $this->area->normalise(self::T, ['default_points' => '9']);
        $stored = json_decode(json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), true);

        $this->assertSame($clean, $stored);
        $this->assertSame($clean, $this->area->normalise(self::T, $stored), 'and what was stored can be saved again as it is');
    }

    /** @return array<string, array{0: mixed}> */
    public static function badPoints(): array
    {
        return ['two' => [2], 'eleven' => [11], 'zero' => [0], 'negative' => [-5], 'a fraction' => [7.5], 'text' => ['seven'], 'true' => [true], 'empty' => [''], 'null' => [null], 'a list' => [[7]]];
    }

    #[DataProvider('badPoints')]
    public function test_points_that_are_not_a_whole_number_from_3_to_10_are_refused_next_to_their_box(mixed $bad): void
    {
        $fields = $this->refused(['default_points' => $bad]);

        $this->assertSame(['default_points'], array_keys($fields));
        $this->assertSame('Enter the points of the rating scale, a whole number from 3 to 10.', $fields['default_points']);
    }

    public function test_the_box_cannot_be_left_out_altogether(): void
    {
        $this->assertSame(['default_points'], array_keys($this->refused([])));
    }

    public function test_a_setting_that_does_not_exist_is_refused_and_every_mistake_is_named_at_once(): void
    {
        $fields = $this->refused(['default_points' => 99, 'levels' => 7, 'bands' => [5 => 90]]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['bands', 'default_points', 'levels'], $named);
        $this->assertSame('This is not a setting of the performance rating scale.', $fields['levels']);
    }

    public function test_none_of_the_messages_uses_a_makers_word(): void
    {
        $all = $this->refused(['default_points' => 99, 'bonus' => 1]);
        foreach ($all as $message) {
            $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|null|json/i', $message);
        }
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_is_said_in_two_plain_sentences(): void
    {
        $sentences = $this->area->sentences(self::T, ['default_points' => 7]);

        $this->assertSame([
            ['key' => 'default', 'label' => 'New review cycles', 'sentence' => 'A new review cycle is rated on 7 points.', 'short' => 'A new review cycle is rated on 7 points.'],
            ['key' => 'own', 'label' => 'Each cycle', 'sentence' => 'Each cycle can still choose its own.', 'short' => 'Each cycle can still choose its own.'],
        ], $sentences);
        $this->assertSame('A new review cycle is rated on 5 points.', $this->area->sentences(self::T, [])[0]['sentence'], 'a payload with nothing in it is said as today\'s five points');
    }

    // ── the preview ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * points => the middle rating and the top rating with their words, by hand (the middle is half the points rounded up; the words are the end-preserving line
     * `1 + round((point - 1) * 4 / (points - 1))` on 3, 4, 7 and 10: 2 of 3 is word 3, 2 of 4 is word 2, 4 of 7 is word 3, 5 of 10 is word 3; today's on 5).
     *
     * @return array<string, array{0: int, 1: list<array{rating: int, label: string}>}>
     */
    public static function previews(): array
    {
        return [
            '5 points' => [5, [['rating' => 3, 'label' => '3 - Meets'], ['rating' => 5, 'label' => '5 - Outstanding']]],
            '7 points' => [7, [['rating' => 4, 'label' => '4 - Meets'], ['rating' => 7, 'label' => '7 - Outstanding']]],
            '10 points' => [10, [['rating' => 5, 'label' => '5 - Meets'], ['rating' => 10, 'label' => '10 - Outstanding']]],
            '4 points' => [4, [['rating' => 2, 'label' => '2 - Needs Improvement'], ['rating' => 4, 'label' => '4 - Outstanding']]],
            '3 points' => [3, [['rating' => 2, 'label' => '2 - Meets'], ['rating' => 3, 'label' => '3 - Outstanding']]],
        ];
    }

    /** @param list<array{rating: int, label: string}> $examples */
    #[DataProvider('previews')]
    public function test_the_preview_words_the_middle_and_top_rating_of_the_scale(int $points, array $examples): void
    {
        $preview = $this->area->preview(self::T, ['default_points' => $points], ['as_of' => '2027-03-05']);

        $this->assertSame(['as_of' => '2027-03-05', 'typical' => true, 'person' => null, 'points' => $points, 'examples' => $examples], $preview);
    }

    public function test_the_preview_uses_the_same_function_the_modules_use_and_today_when_no_day_is_sent(): void
    {
        foreach (range(3, 10) as $points) {
            $preview = $this->area->preview(self::T, ['default_points' => $points], []);

            $this->assertSame(RatingScale::labelFor((float) $points, $points), $preview['examples'][1]['label']);
            $this->assertSame(RatingScale::labelFor((float) (int) ceil($points / 2), $points), $preview['examples'][0]['label']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $preview['as_of']);
        }
        $this->assertSame('2027-03-05', $this->area->preview(self::T, ['default_points' => 5], ['as_of' => '2027-03-05', 'user_id' => 77])['as_of']);
        $this->assertNotSame('2027-02-30', $this->area->preview(self::T, ['default_points' => 5], ['as_of' => '2027-02-30'])['as_of'], 'a day that does not exist is ignored');
    }
}
