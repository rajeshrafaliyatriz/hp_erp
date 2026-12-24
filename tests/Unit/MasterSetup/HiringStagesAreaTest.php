<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\HiringStagesArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use App\Http\Controllers\Api\TalentDashboardController;
use App\Http\Controllers\talent\HiringStagesController;
use App\Http\Controllers\talent\talent_jobapplicationcontroller;
use App\Http\Controllers\talent\TalentAcquisition\CandidateDropoffController;
use App\Services\Dashboard\HrDashboardService;
use App\Services\Talent\ApplicationTrackingService;
use App\Services\Talent\HiringStages;
use Tests\TestCase;

/**
 * The area "Hiring stages": what it is, how a payload is cleaned and checked (`{labels: {stage: word}}`, nothing else, the seven words all different), how it is said in plain
 * sentences, and the preview, whose words are worked out by hand here.
 */
class HiringStagesAreaTest extends TestCase
{
    private const T = 10;

    private HiringStagesArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = new HiringStagesArea();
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
        $this->assertSame('talent.hiring_stages', $this->area->key());
        $this->assertSame('talent', $this->area->module());
        $this->assertSame('Hiring stages', $this->area->title());
        $this->assertSame('The words recruiters and reports use for each step of hiring. The steps and their order are fixed.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION], $this->area->scopes(), 'the words are not per department');
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame([], $this->area->presets());
        $this->assertSame(['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false], $this->area->pickers(self::T));
    }

    public function test_it_has_one_setting_for_each_stage_with_readers_that_exist_so_the_area_is_whole_and_shown(): void
    {
        $settings = $this->area->settings();

        $this->assertSame(
            ['labels.applied', 'labels.screened', 'labels.assessment', 'labels.interview', 'labels.offer', 'labels.hired', 'labels.rejected'],
            array_map(static fn ($s) => $s->key, $settings),
        );
        foreach ($settings as $setting) {
            $this->assertSame('text', $setting->type);
            $this->assertSame(['characters', 1, 30], [$setting->unit, $setting->min, $setting->max]);
            $this->assertSame([], $setting->options);
        }
        $this->assertSame(['Word for Applied', 'Word for Screened', 'Word for Assessment', 'Word for Interview', 'Word for Offer', 'Word for Hired', 'Word for Rejected'], array_map(static fn ($s) => $s->label, $settings));
        $this->assertSame(array_values(HiringStages::DEFAULT_LABELS), array_map(static fn ($s) => $s->default, $settings), 'the starting value equals "nothing saved"');
        $this->assertSame([
            'Someone has applied',
            'The application was looked at and is going on',
            'A test is set or taken',
            'An interview is booked or done',
            'An offer has been made',
            'The person has been hired',
            'The application was turned down',
        ], array_map(static fn ($s) => $s->help, $settings), 'what each step means is fixed and said next to its box');

        $this->assertSame([], $this->area->missingReaders(), 'every reader the settings name exists');
        $this->assertArrayHasKey('talent.hiring_stages', app(AreaRegistry::class)->visible(), 'the area is in the shipped list and shown');
        $this->assertSame('talent', app(AreaRegistry::class)->find('talent.hiring_stages')?->module());
    }

    public function test_each_setting_names_every_reader_that_shows_its_stages_word_and_no_other(): void
    {
        $words = [
            HiringStages::class . '::labels',
            HiringStages::class . '::labelOf',
            HiringStages::class . '::stages',
            HiringStagesController::class . '::index',
            talent_jobapplicationcontroller::class . '::index',
            CandidateDropoffController::class . '::getDropoff',
        ];
        $tracking = ApplicationTrackingService::class . '::timeline';
        $pipeline = TalentDashboardController::class . '::pipeline';
        $funnel = HrDashboardService::class . '::talentFunnel';

        $expected = [
            'labels.applied' => array_merge($words, [$tracking]),
            'labels.screened' => array_merge($words, [$tracking, $pipeline, $funnel]),
            'labels.assessment' => array_merge($words, [$tracking]),
            'labels.interview' => array_merge($words, [$tracking, $pipeline, $funnel]),
            'labels.offer' => array_merge($words, [$tracking, $pipeline]),
            'labels.hired' => array_merge($words, [$pipeline, $funnel]),
            'labels.rejected' => $words,
        ];

        foreach ($this->area->settings() as $setting) {
            $this->assertSame($expected[$setting->key], $setting->readers, $setting->key);
        }
    }

    // ── normalise ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_stage_with_no_word_of_its_own_keeps_its_standard_word_and_nothing_is_stored_for_it(): void
    {
        $this->assertSame(['labels' => []], $this->area->normalise(self::T, ['labels' => []]));
        $this->assertSame(['labels' => []], $this->area->normalise(self::T, []), 'a payload with no words is all standard words');
        $this->assertSame(['labels' => ['screened' => 'Reviewed']], $this->area->normalise(self::T, ['labels' => ['screened' => 'Reviewed']]));
        $this->assertSame(['labels' => []], $this->area->normalise(self::T, ['labels' => ['applied' => '', 'screened' => null, 'hired' => '   ']]), 'an empty box is no word, not a mistake');
    }

    public function test_all_seven_words_are_stored_in_the_fixed_order_whatever_order_they_come_in(): void
    {
        $clean = $this->area->normalise(self::T, ['labels' => [
            'rejected' => 'Declined', 'hired' => 'Joined', 'offer' => 'Proposal', 'interview' => 'Meeting', 'assessment' => 'Test', 'screened' => 'Reviewed', 'applied' => 'Received',
        ]]);

        $this->assertSame(['applied', 'screened', 'assessment', 'interview', 'offer', 'hired', 'rejected'], array_keys($clean['labels']));
        $this->assertSame(['Received', 'Reviewed', 'Test', 'Meeting', 'Proposal', 'Joined', 'Declined'], array_values($clean['labels']));
    }

    public function test_a_word_is_tidied_and_a_word_that_is_the_standard_one_is_still_a_word_the_organisation_chose(): void
    {
        $this->assertSame(['labels' => ['applied' => 'Under our review', 'hired' => '2024']], $this->area->normalise(self::T, ['labels' => ['applied' => "  Under   our\treview ", 'hired' => 2024]]));
        $this->assertSame(['labels' => ['screened' => 'Screened']], $this->area->normalise(self::T, ['labels' => ['screened' => 'Screened']]), 'it is saved: the candidate page then shows it');
    }

    public function test_two_stages_may_swap_their_words_because_all_seven_are_still_different(): void
    {
        $this->assertSame(['labels' => ['applied' => 'Screened', 'screened' => 'Applied']], $this->area->normalise(self::T, ['labels' => ['applied' => 'Screened', 'screened' => 'Applied']]));
    }

    public function test_the_stored_payload_survives_a_round_trip_through_json_and_can_be_saved_again_as_it_is(): void
    {
        foreach ([['screened' => 'Reviewed', 'hired' => 'Joined'], []] as $labels) {
            $clean = $this->area->normalise(self::T, ['labels' => $labels]);
            $stored = json_decode(json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), true);

            $this->assertSame($clean, $stored);
            $this->assertSame($clean, $this->area->normalise(self::T, $stored));
        }
    }

    public function test_a_word_over_30_characters_is_refused_next_to_its_box_and_30_is_fine(): void
    {
        $this->assertSame(['labels' => ['applied' => str_repeat('a', 30)]], $this->area->normalise(self::T, ['labels' => ['applied' => str_repeat('a', 30)]]));

        $fields = $this->refused(['labels' => ['applied' => str_repeat('a', 31)]]);

        $this->assertSame(['labels.applied'], array_keys($fields));
        $this->assertSame('Use at most 30 characters.', $fields['labels.applied']);
    }

    public function test_a_less_than_or_greater_than_sign_is_refused_next_to_its_box(): void
    {
        $fields = $this->refused(['labels' => ['screened' => 'A<B', 'hired' => '<b>Joined</b>', 'offer' => 'X>Y']]);

        $this->assertSame(['labels.screened', 'labels.offer', 'labels.hired'], array_keys($fields), 'in the order of the steps');
        $this->assertSame(['Do not use < or > in a word.'], array_values(array_unique($fields)));
    }

    public function test_something_that_is_not_text_is_refused_next_to_its_box(): void
    {
        $fields = $this->refused(['labels' => ['applied' => ['Applied'], 'screened' => true, 'offer' => 'Fine']]);

        $this->assertSame(['labels.applied', 'labels.screened'], array_keys($fields));
        $this->assertSame('Enter the word as text, 1 to 30 characters.', $fields['labels.applied']);
        $this->assertSame('Enter the word as text, 1 to 30 characters.', $fields['labels.screened']);
    }

    public function test_two_typed_words_that_are_alike_are_both_refused_whatever_the_capitals(): void
    {
        $fields = $this->refused(['labels' => ['applied' => 'Seen', 'screened' => 'SEEN', 'hired' => 'Joined']]);

        $this->assertSame(['labels.applied' => 'Two stages cannot have the same word.', 'labels.screened' => 'Two stages cannot have the same word.'], $fields);
    }

    public function test_a_typed_word_that_is_another_stages_standard_word_is_refused_next_to_the_box_that_was_typed_in(): void
    {
        // Screened is called "Applied" while Applied still has its standard word: the box that was typed in is the one named
        $this->assertSame(['labels.screened' => 'Two stages cannot have the same word.'], $this->refused(['labels' => ['screened' => 'Applied']]));
        $this->assertSame(['labels.applied' => 'Two stages cannot have the same word.'], $this->refused(['labels' => ['applied' => 'screened']]), 'capitals do not matter');
        $this->assertSame(['labels.hired' => 'Two stages cannot have the same word.'], $this->refused(['labels' => ['hired' => 'Offer']]));
    }

    public function test_one_wrong_box_does_not_hide_a_mistake_in_another(): void
    {
        $fields = $this->refused(['labels' => ['applied' => str_repeat('a', 31), 'screened' => 'Reviewed', 'hired' => 'reviewed', 'sneaky' => 'x'], 'bands' => 1]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['bands', 'labels.applied', 'labels.hired', 'labels.screened', 'labels.sneaky'], $named);
        $this->assertSame('Use at most 30 characters.', $fields['labels.applied']);
        $this->assertSame('Two stages cannot have the same word.', $fields['labels.screened']);
        $this->assertSame('Two stages cannot have the same word.', $fields['labels.hired']);
        $this->assertSame('This is not a step of hiring: the steps are fixed.', $fields['labels.sneaky']);
        $this->assertSame('This is not a setting of the hiring stages.', $fields['bands']);
    }

    public function test_the_words_must_be_sent_as_one_entry_for_each_step(): void
    {
        $this->assertSame(['labels' => 'Send the words as one entry for each step.'], $this->refused(['labels' => 'Hired']));
    }

    public function test_none_of_the_messages_uses_a_makers_word(): void
    {
        $all = $this->refused(['labels' => ['applied' => str_repeat('a', 31), 'screened' => 'A<B', 'assessment' => ['x'], 'interview' => 'Same', 'offer' => 'same', 'nope' => 'x'], 'extra' => 1]);
        $all += $this->refused(['labels' => 'Hired']);

        $this->assertGreaterThan(6, count($all));
        foreach ($all as $message) {
            $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|null|json/i', $message);
        }
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_is_said_in_two_plain_sentences(): void
    {
        $sentences = $this->area->sentences(self::T, ['labels' => ['screened' => 'Reviewed', 'hired' => 'Joined']]);

        $this->assertSame([
            ['key' => 'words', 'label' => 'Words for each step', 'sentence' => 'The steps of hiring are called Applied, Reviewed, Assessment, Interview, Offer, Joined and Rejected.', 'short' => 'The steps of hiring are called Applied, Reviewed, Assessment, Interview, Offer, Joined and Rejected.'],
            ['key' => 'order', 'label' => 'Steps and order', 'sentence' => 'The steps and their order are fixed.', 'short' => 'The steps and their order are fixed.'],
        ], $sentences);
        $this->assertSame('The steps of hiring are called Applied, Screened, Assessment, Interview, Offer, Hired and Rejected.', $this->area->sentences(self::T, [])[0]['sentence'], 'a payload with nothing in it is said with the standard words');
        $this->assertSame('The steps of hiring are called Applied, Screened, Assessment, Interview, Offer, Hired and Rejected.', $this->area->sentences(self::T, ['labels' => ['screened' => 'Applied']])[0]['sentence'], 'an impossible stored set is said as the standard words, which is what the modules use');
    }

    // ── the preview ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_words_the_seven_stages_in_order_and_says_where_a_shortlisted_candidate_is(): void
    {
        $preview = $this->area->preview(self::T, ['labels' => ['screened' => 'Reviewed', 'hired' => 'Joined']], ['as_of' => '2027-03-05']);

        $this->assertSame([
            'as_of' => '2027-03-05',
            'typical' => true,
            'person' => null,
            'examples' => [
                ['key' => 'applied', 'label' => 'Applied'],
                ['key' => 'screened', 'label' => 'Reviewed'],
                ['key' => 'assessment', 'label' => 'Assessment'],
                ['key' => 'interview', 'label' => 'Interview'],
                ['key' => 'offer', 'label' => 'Offer'],
                ['key' => 'hired', 'label' => 'Joined'],
                ['key' => 'rejected', 'label' => 'Rejected'],
            ],
            'sentence' => 'A candidate who is shortlisted is in Reviewed.',
        ], $preview);
    }

    public function test_the_standard_words_preview_as_the_owners_seven_and_the_shortlisted_sentence_follows_the_same_map_the_modules_use(): void
    {
        $preview = $this->area->preview(self::T, ['labels' => []], []);

        $this->assertSame(['Applied', 'Screened', 'Assessment', 'Interview', 'Offer', 'Hired', 'Rejected'], array_column($preview['examples'], 'label'));
        $this->assertSame('A candidate who is shortlisted is in Screened.', $preview['sentence']);
        $this->assertSame('screened', HiringStages::stageOf('Shortlisted'), 'the sentence is worked out with the one function every module places a status by');
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $preview['as_of'], 'today when no day is sent');
        $this->assertSame('2027-03-05', $this->area->preview(self::T, [], ['as_of' => '2027-03-05', 'user_id' => 77])['as_of'], 'nobody is named');
        $this->assertNotSame('2027-02-30', $this->area->preview(self::T, [], ['as_of' => '2027-02-30'])['as_of'], 'a day that does not exist is ignored');
    }
}
