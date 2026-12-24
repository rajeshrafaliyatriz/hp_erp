<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\CapabilityScaleArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use App\Services\Competency\CapabilityScale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The area "Capability scale and scoring": what it is, how a payload is cleaned and checked (`{bands: {5, 4, 3, 2}, min_questions: 1..10}`, nothing else), how it is said in plain
 * sentences, and the preview, whose levels are worked out by hand here.
 */
class CapabilityScaleAreaTest extends TestCase
{
    private const T = 10;

    private CapabilityScaleArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = new CapabilityScaleArea();
    }

    /** @return array<string, mixed> today's scale, as a person would save it */
    private function ok(array $over = []): array
    {
        return array_replace(['bands' => ['5' => 90, '4' => 75, '3' => 60, '2' => 40], 'min_questions' => 2], $over);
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

    public function test_it_is_the_competency_area_for_the_whole_organisation_and_has_no_on_off(): void
    {
        $this->assertSame('capability.scale', $this->area->key());
        $this->assertSame('competency', $this->area->module());
        $this->assertSame('Capability scale and scoring', $this->area->title());
        $this->assertSame('How a test score becomes a level from 1 to 5.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION], $this->area->scopes(), 'a score band is not per department');
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame([], $this->area->presets());
        $this->assertSame(['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false], $this->area->pickers(self::T));
    }

    public function test_it_has_five_settings_each_with_readers_that_exist_so_the_area_is_whole(): void
    {
        $settings = [];
        foreach ($this->area->settings() as $setting) {
            $settings[$setting->key] = $setting;
        }

        $this->assertSame(['bands.5', 'bands.4', 'bands.3', 'bands.2', 'min_questions'], array_keys($settings));
        $this->assertSame('Level 5 starts at', $settings['bands.5']->label);
        $this->assertSame([90.0, 75.0, 60.0, 40.0], [$settings['bands.5']->default, $settings['bands.4']->default, $settings['bands.3']->default, $settings['bands.2']->default]);
        $this->assertSame(['percent', 1, 100], [$settings['bands.3']->unit, $settings['bands.3']->min, $settings['bands.3']->max]);
        $this->assertSame('Scored questions needed before a level is proposed', $settings['min_questions']->label);
        $this->assertSame([2, 1, 10], [$settings['min_questions']->default, $settings['min_questions']->min, $settings['min_questions']->max]);

        foreach ($settings as $key => $setting) {
            $this->assertNotSame([], $setting->readers, "{$key} names a reader");
        }
        $this->assertSame([], $this->area->missingReaders(), 'every reader the settings name exists');
        $this->assertArrayHasKey('capability.scale', app(AreaRegistry::class)->visible(), 'the area is in the shipped list and shown');
        $this->assertSame('competency', app(AreaRegistry::class)->find('capability.scale')?->module());
    }

    // ── normalise ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_valid_payload_is_stored_as_floats_for_the_percents_and_a_whole_number_for_the_questions(): void
    {
        $this->assertSame(['bands' => [5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0], 'min_questions' => 2], $this->area->normalise(self::T, $this->ok()));
        $this->assertSame(
            ['bands' => [5 => 97.5, 4 => 82.5, 3 => 60.0, 2 => 1.0], 'min_questions' => 10],
            $this->area->normalise(self::T, $this->ok(['bands' => [5 => ' 97.5 ', 4 => '82.5', 3 => 60.0, 2 => 1], 'min_questions' => '10'])),
            'typed-in text is read, halves are fine, the lowest start is 1',
        );
        $this->assertSame(['bands' => [5 => 100.0, 4 => 99.5, 3 => 99.0, 2 => 98.5], 'min_questions' => 1], $this->area->normalise(self::T, $this->ok(['bands' => [5 => 100, 4 => 99.5, 3 => 99, 2 => 98.5], 'min_questions' => 1])));
    }

    public function test_the_stored_payload_survives_a_round_trip_through_json(): void
    {
        $clean = $this->area->normalise(self::T, $this->ok(['bands' => [5 => 85, 4 => 70.5, 3 => 55, 2 => 30]]));
        $stored = json_decode(json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), true);

        $this->assertSame($clean, $stored, 'the keys come back as the levels they were');
        $this->assertSame($clean, $this->area->normalise(self::T, $stored), 'and what was stored can be saved again as it is');
    }

    /** @return array<string, array{0: mixed}> */
    public static function badPercents(): array
    {
        return ['zero' => [0], 'half a percent' => [0.5], 'over 100' => [100.5], '101' => [101], 'negative' => [-5], 'a quarter' => [82.25], 'text' => ['high'], 'true' => [true], 'empty' => [''], 'null' => [null], 'a list' => [[90]]];
    }

    #[DataProvider('badPercents')]
    public function test_a_start_that_is_not_a_number_from_1_to_100_in_halves_is_refused_next_to_its_box(mixed $bad): void
    {
        $fields = $this->refused($this->ok(['bands' => ['5' => $bad, '4' => 75, '3' => 60, '2' => 40]]));

        $this->assertSame(['bands.5'], array_keys($fields));
        $this->assertSame('Enter the percent where Level 5 starts, a number from 1 to 100 (halves are fine, like 82.5).', $fields['bands.5']);
    }

    public function test_each_level_must_start_below_the_one_above_it(): void
    {
        $this->assertSame(['bands.4' => 'Level 4 must start below Level 5 (90%).'], $this->refused($this->ok(['bands' => [5 => 90, 4 => 90, 3 => 60, 2 => 40]])), 'equal is not below');
        $this->assertSame(['bands.4' => 'Level 4 must start below Level 5 (90%).'], $this->refused($this->ok(['bands' => [5 => 90, 4 => 95, 3 => 60, 2 => 40]])));
        $this->assertSame(['bands.2' => 'Level 2 must start below Level 3 (60%).'], $this->refused($this->ok(['bands' => [5 => 90, 4 => 75, 3 => 60, 2 => 70]])));
        $this->assertSame(['bands.3' => 'Level 3 must start below Level 4 (75%).'], $this->refused($this->ok(['bands' => [5 => 90, 4 => 75, 3 => 80, 2 => 40]])), 'the one that goes wrong is named, not the ones around it');
    }

    public function test_the_order_is_a_rule_about_the_levels_not_about_the_order_the_boxes_were_sent_in(): void
    {
        $this->assertSame(
            ['bands' => [5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0], 'min_questions' => 2],
            $this->area->normalise(self::T, $this->ok(['bands' => [2 => 40, 3 => 60, 4 => 75, 5 => 90]])),
        );
    }

    public function test_every_mistake_is_named_at_once_and_one_wrong_box_does_not_hide_a_second_below_it(): void
    {
        $fields = $this->refused(['bands' => [5 => 90, 4 => 0, 3 => 95, 2 => 40], 'min_questions' => 11, 'bonus' => 1]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['bands.3', 'bands.4', 'bonus', 'min_questions'], $named);
        $this->assertSame('Level 3 must start below Level 5 (90%).', $fields['bands.3'], 'compared with the nearest level above it that was filled in properly');
        $this->assertSame('This is not a setting of the capability scale.', $fields['bonus']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function badQuestionCounts(): array
    {
        return ['missing' => [null], 'empty text' => [''], 'zero' => [0], 'eleven' => [11], 'negative' => [-1], 'a fraction' => [2.5], 'text' => ['two'], 'true' => [true]];
    }

    #[DataProvider('badQuestionCounts')]
    public function test_the_minimum_must_be_a_whole_number_of_questions_from_1_to_10(mixed $bad): void
    {
        $fields = $this->refused($this->ok(['min_questions' => $bad]));

        $this->assertSame(['min_questions'], array_keys($fields));
        $this->assertSame('Enter the number of scored questions, a whole number from 1 to 10.', $fields['min_questions']);
    }

    public function test_the_minimum_cannot_be_left_out_altogether(): void
    {
        $this->assertSame(['min_questions'], array_keys($this->refused(['bands' => $this->ok()['bands']])));
    }

    public function test_all_four_starts_are_needed_and_no_other_level_or_setting_is_accepted(): void
    {
        $this->assertSame(['bands.5', 'bands.4', 'bands.3', 'bands.2'], array_keys($this->refused(['min_questions' => 2])), 'no bands at all: every box is asked for');
        $this->assertSame(['bands.2'], array_keys($this->refused($this->ok(['bands' => [5 => 90, 4 => 75, 3 => 60]]))), 'level 2 missing');

        $fields = $this->refused($this->ok(['bands' => [5 => 90, 4 => 75, 3 => 60, 2 => 40, 1 => 0, 6 => 99]]));
        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['bands.1', 'bands.6'], $named, 'the scale is five levels: level 1 has no start and there is no level 6');
        $this->assertSame('Only Levels 2 to 5 start at a percent: Level 1 is everything below Level 2.', $fields['bands.1']);
    }

    public function test_a_setting_that_does_not_exist_is_refused(): void
    {
        $fields = $this->refused($this->ok() + ['levels' => 7, 'probation_months' => 6]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['levels', 'probation_months'], $named);
        $this->assertSame('This is not a setting of the capability scale.', $fields['levels']);
    }

    public function test_none_of_the_messages_uses_a_makers_word(): void
    {
        $all = $this->refused(['bands' => [5 => 90, 4 => 0, 3 => 95, 2 => 40, 1 => 5], 'min_questions' => 99, 'bonus' => 1]);
        foreach ($all as $message) {
            $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|null|json/i', $message);
        }
    }

    // ── words ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_scale_is_said_in_plain_sentences(): void
    {
        $sentences = $this->area->sentences(self::T, ['bands' => [5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0], 'min_questions' => 2]);

        $this->assertSame(['bands', 'minimum'], array_column($sentences, 'key'));
        $this->assertSame(['Score to level', 'Questions needed'], array_column($sentences, 'label'));
        // slice 2 (D33): each level is named, with the default set of words until the organisation rewords one (the sentence used to end at "is level 5.")
        $this->assertSame(
            'A score of 90% or more is level 5 (Strategic Leadership). A score of 75% or more is level 4 (Advanced Practice). A score of 60% or more is level 3 (Applied Expertise). A score of 40% or more is level 2 (Working Knowledge). A score below 40% is level 1 (Awareness).',
            $sentences[0]['sentence'],
        );
        $this->assertSame('A score of 90% or more is level 5 (Strategic Leadership). A score of 75% or more is level 4 (Advanced Practice).', $sentences[0]['short'], 'the list row shows the first two');
        $this->assertSame('A level is proposed only when at least 2 scored questions were marked.', $sentences[1]['sentence']);
        $this->assertSame($sentences[1]['sentence'], $sentences[1]['short']);
    }

    public function test_halves_and_one_question_are_said_properly(): void
    {
        $sentences = $this->area->sentences(self::T, ['bands' => [5 => 97.5, 4 => 82.5, 3 => 60.0, 2 => 1.0], 'min_questions' => 1]);

        $this->assertStringContainsString('A score of 97.5% or more is level 5 (Strategic Leadership). A score of 82.5% or more is level 4 (Advanced Practice).', $sentences[0]['sentence']);
        $this->assertStringContainsString('A score below 1% is level 1 (Awareness).', $sentences[0]['sentence']);
        $this->assertSame('A level is proposed only when at least 1 scored question was marked.', $sentences[1]['sentence']);
    }

    /** The table the Levels screen keeps the words in (the real columns, no foreign keys). */
    private function levelsTable(): void
    {
        Schema::create('s_proficiency_levels', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('proficiency_level')->nullable();
            $t->text('description')->nullable();
            $t->string('proficiency_type')->nullable();
            $t->text('type_description')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
    }

    private function word(int $tenant, int $level, ?string $word, array $over = []): void
    {
        DB::table('s_proficiency_levels')->insert($over + ['skill_id' => null, 'proficiency_level' => 'Level ' . $level, 'proficiency_type' => (string) $level, 'type_description' => $word, 'sub_institute_id' => $tenant]);
    }

    public function test_each_level_is_named_with_the_organisations_own_word_for_it_and_never_with_another_organisations(): void
    {
        $this->levelsTable();
        $this->word(self::T, 5, 'Principal');
        $this->word(self::T, 4, '  Senior ');
        $this->word(self::T, 1, 'Novice');
        $this->word(self::T, 3, 'Gone', ['deleted_at' => '2026-12-01 00:00:00']);
        $this->word(self::T, 2, '   ');
        $this->word(11, 5, 'Grand Master');
        $payload = ['bands' => [5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0], 'min_questions' => 2];

        $mine = $this->area->sentences(self::T, $payload);

        $this->assertSame(
            'A score of 90% or more is level 5 (Principal). A score of 75% or more is level 4 (Senior). A score of 60% or more is level 3 (Applied Expertise). A score of 40% or more is level 2 (Working Knowledge). A score below 40% is level 1 (Novice).',
            $mine[0]['sentence'],
            'reworded: its own word; a removed row and a blank word: the default word of that level',
        );
        $this->assertSame('A score of 90% or more is level 5 (Principal). A score of 75% or more is level 4 (Senior).', $mine[0]['short']);
        $this->assertStringContainsString('level 5 (Grand Master)', $this->area->sentences(11, $payload)[0]['sentence'], 'the other organisation reads its own');
        $this->assertStringNotContainsString('Principal', $this->area->sentences(11, $payload)[0]['sentence']);
        $this->assertStringContainsString('level 5 (Strategic Leadership)', $this->area->sentences(12, $payload)[0]['sentence'], 'an organisation with no row of its own');
    }

    public function test_the_second_sentence_and_the_preview_do_not_change_when_a_level_is_reworded(): void
    {
        $this->levelsTable();
        $this->word(self::T, 5, 'Principal');
        $payload = ['bands' => [5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0], 'min_questions' => 2];

        $this->assertSame('A level is proposed only when at least 2 scored questions were marked.', $this->area->sentences(self::T, $payload)[1]['sentence']);
        $this->assertSame($this->area->preview(11, $payload, ['as_of' => '2026-12-20']), $this->area->preview(self::T, $payload, ['as_of' => '2026-12-20']), 'the worked examples are numbers and levels: a word is not part of them');
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_of_todays_scale_is_worked_out_by_the_function_the_modules_use(): void
    {
        $preview = $this->area->preview(self::T, ['bands' => [5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0], 'min_questions' => 2], ['user_id' => null, 'as_of' => '2026-12-20']);

        $this->assertSame([
            'as_of' => '2026-12-20',
            'typical' => true,
            'person' => null,
            'bands' => [
                ['level' => 5, 'from' => 90.0, 'to' => 100.0],
                ['level' => 4, 'from' => 75.0, 'to' => 90.0],
                ['level' => 3, 'from' => 60.0, 'to' => 75.0],
                ['level' => 2, 'from' => 40.0, 'to' => 60.0],
                ['level' => 1, 'from' => 0.0, 'to' => 40.0],
            ],
            'examples' => [
                ['percent' => 95, 'level' => 5],
                ['percent' => 80, 'level' => 4],
                ['percent' => 65, 'level' => 3],
                ['percent' => 45, 'level' => 2],
                ['percent' => 20, 'level' => 1],
            ],
            'min_questions' => 2,
        ], $preview);
    }

    public function test_the_examples_move_with_the_scale_being_looked_at(): void
    {
        // 95 is below level 5's start of 97.5, 80 reaches 75 (level 4), 65 reaches 60 only as level 3, 45 is below level 2's start of 50, 20 is level 1
        $preview = $this->area->preview(self::T, ['bands' => [5 => 97.5, 4 => 75.0, 3 => 60.0, 2 => 50.0], 'min_questions' => 4], ['as_of' => '2027-03-01']);

        $this->assertSame([4, 4, 3, 1, 1], array_column($preview['examples'], 'level'));
        $this->assertSame([95, 80, 65, 45, 20], array_column($preview['examples'], 'percent'));
        $this->assertSame(['from' => 97.5, 'to' => 100.0], ['from' => $preview['bands'][0]['from'], 'to' => $preview['bands'][0]['to']]);
        $this->assertSame(['level' => 1, 'from' => 0.0, 'to' => 50.0], $preview['bands'][4]);
        $this->assertSame(4, $preview['min_questions']);
    }

    public function test_a_named_person_changes_nothing_because_the_scale_is_the_organisations(): void
    {
        $payload = ['bands' => [5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0], 'min_questions' => 2];

        $named = $this->area->preview(self::T, $payload, ['user_id' => 1, 'as_of' => '2026-12-20']);

        $this->assertTrue($named['typical']);
        $this->assertNull($named['person']);
        $this->assertSame($this->area->preview(self::T, $payload, ['as_of' => '2026-12-20']), $named);
    }

    public function test_a_preview_with_no_day_uses_the_organisations_today(): void
    {
        $preview = $this->area->preview(self::T, ['bands' => CapabilityScale::DEFAULT_BANDS, 'min_questions' => 2], []);

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $preview['as_of']);
    }
}
