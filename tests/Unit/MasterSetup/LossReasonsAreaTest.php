<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Crm\Sales\OpportunityLinkBackfill;
use App\Domain\Crm\Sales\OpportunityRules;
use App\Domain\MasterSetup\Areas\LossReasonsArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\Api\Crm\CrmOpportunityController;
use App\Services\Crm\LossReasons;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The area "Loss reasons": what it is, how a payload is cleaned and checked (`{reasons: [{code?, label}], required}`, the server makes the codes, nothing else is accepted), how it is said
 * in plain sentences, the one example it offers, and the preview. The organisations: 10 (the one under test) and 11 (another one, whose codes are never 10's).
 */
class LossReasonsAreaTest extends TestCase
{
    private const T = 10;

    private const T2 = 11;

    private const LONG_AGO = '2020-01-01';

    private LossReasonsArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = new LossReasonsArea();
    }

    private function table(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /** Put a version in the history exactly as the area stores it (so its codes become the organisation's). @param array<string, mixed> $payload */
    private function history(array $payload, int $tenant = self::T, string $from = self::LONG_AGO): void
    {
        (new PolicyStore())->append($tenant, LossReasons::AREA, Scope::ORGANISATION, '', Version::SET, $payload, $from, self::LONG_AGO, null, 1);
    }

    /** @return array<string, mixed> a list a person could save: three reasons typed in, the server makes the codes */
    private function ok(array $over = []): array
    {
        return array_replace(['reasons' => [['label' => 'Price too high'], ['label' => 'No budget'], ['label' => 'Went with a rival']], 'required' => false], $over);
    }

    /** @return list<array{code: string, label: string}> */
    private function reasonsOf(array $payload, int $tenant = self::T): array
    {
        return $this->area->normalise($tenant, $payload)['reasons'];
    }

    /** @return array<string, string> the messages by field, for a payload that must be refused */
    private function refused(array $payload, int $tenant = self::T): array
    {
        try {
            $this->area->normalise($tenant, $payload);
        } catch (PolicyException $e) {
            $this->assertSame('invalid', $e->reason);
            $this->assertSame(422, $e->status);
            $this->assertSame('Some of these settings need attention.', $e->getMessage());

            return $e->fields;
        }
        $this->fail('the payload was accepted: ' . json_encode($payload));
    }

    // ── what the area is ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_is_the_crm_area_for_the_whole_organisation_and_has_no_on_off(): void
    {
        $this->assertSame('crm.loss_reasons', $this->area->key());
        $this->assertSame(LossReasons::AREA, LossReasonsArea::KEY);
        $this->assertSame('crm', $this->area->module());
        $this->assertSame('Loss reasons', $this->area->title());
        $this->assertSame('Why a deal can be lost, and whether a reason must be given.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION], $this->area->scopes(), 'the reasons are not per department');
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame(['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false], $this->area->pickers(self::T));
    }

    public function test_it_has_two_settings_each_with_readers_that_exist_so_the_area_is_whole(): void
    {
        $settings = [];
        foreach ($this->area->settings() as $setting) {
            $settings[$setting->key] = $setting;
        }

        $this->assertSame(['reasons', 'required'], array_keys($settings));
        $this->assertSame(['Reasons a deal can be lost', 'A reason is required before a deal can be marked Lost'], array_map(fn ($s) => $s->label, array_values($settings)));
        $this->assertSame(['label_list', 'flag'], array_map(fn ($s) => $s->type, array_values($settings)));
        $this->assertSame(['characters', 1, 60], [$settings['reasons']->unit, $settings['reasons']->min, $settings['reasons']->max], 'each reason is 1 to 60 characters');
        $this->assertSame(LossReasons::standard(), $settings['reasons']->default, 'nothing saved means the standard seven: that is the starting value, not an example');
        $this->assertFalse($settings['required']->default);
        foreach ($settings as $key => $setting) {
            $this->assertNotSame([], $setting->readers, "{$key} names a reader");
        }

        $this->assertSame([], $this->area->missingReaders(), 'every reader the settings name exists');
        $this->assertArrayHasKey('crm.loss_reasons', app(AreaRegistry::class)->visible(), 'the area is in the shipped list and shown');
        $this->assertSame('crm', app(AreaRegistry::class)->find('crm.loss_reasons')?->module());
    }

    public function test_the_starting_values_follow_the_config_of_the_moment(): void
    {
        config(['crm_sales.loss_reasons' => ['price' => 'Too dear'], 'crm_sales.loss_reason_required' => true]);
        $settings = [];
        foreach ($this->area->settings() as $setting) {
            $settings[$setting->key] = $setting;
        }

        $this->assertSame([['code' => 'price', 'label' => 'Too dear']], $settings['reasons']->default);
        $this->assertTrue($settings['required']->default);
    }

    public function test_each_setting_names_every_place_that_obeys_it(): void
    {
        $reader = LossReasons::class;
        $rules = OpportunityRules::class;
        $crm = CrmOpportunityController::class;
        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting->readers;
        }

        $this->assertEqualsCanonicalizing([
            $reader . '::reasons', $reader . '::labelOf', $rules . '::lossReasons', $rules . '::lossReasonCodes', $rules . '::lossReason',
            $crm . '::pipeline', $crm . '::store', $crm . '::update', $crm . '::changeStage', $crm . '::index', $crm . '::show', OpportunityLinkBackfill::class . '::plan',
        ], $byKey['reasons']);
        $this->assertEqualsCanonicalizing([$reader . '::required', $rules . '::lossReasonRequired', $crm . '::store', $crm . '::update', $crm . '::changeStage'], $byKey['required']);
    }

    // ── the one example ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_offers_one_example_the_standard_seven_with_the_switch_off_and_it_is_not_a_default(): void
    {
        $presets = $this->area->presets();

        $this->assertCount(1, $presets);
        $this->assertSame(['key', 'label', 'hint', 'rules'], array_keys($presets[0]));
        $this->assertSame('standard', $presets[0]['key']);
        $this->assertSame('Standard reasons', $presets[0]['label']);
        $this->assertSame('Example: the 7 reasons the system offers today, from Price too high to Other. Choosing one from the list is not required.', $presets[0]['hint']);
        $this->assertSame(['reasons' => LossReasons::standard(), 'required' => false], $presets[0]['rules']);
        $this->assertSame(['price', 'no_budget', 'no_decision', 'competitor', 'timing', 'no_response', 'other'], array_column($presets[0]['rules']['reasons'], 'code'));
        $this->assertSame($presets[0]['rules'], $this->area->normalise(self::T, $presets[0]['rules']), 'the example is something a person can save as it is, with its own codes');
    }

    public function test_the_example_is_the_config_of_the_moment_and_there_is_none_when_the_config_has_no_reasons(): void
    {
        config(['crm_sales.loss_reasons' => ['price' => 'Too dear']]);
        $this->assertSame('Example: the 1 reason the system offers today: Too dear. Choosing one from the list is not required.', $this->area->presets()[0]['hint']);

        config(['crm_sales.loss_reasons' => []]);
        $this->assertSame([], $this->area->presets(), 'nothing to offer');
    }

    // ── normalise: the list ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_new_rows_are_stored_in_order_with_the_codes_the_server_makes_and_every_key(): void
    {
        $this->assertSame(
            ['reasons' => [['code' => 'price_too_high', 'label' => 'Price too high'], ['code' => 'no_budget', 'label' => 'No budget'], ['code' => 'went_with_a_rival', 'label' => 'Went with a rival']], 'required' => false],
            $this->area->normalise(self::T, $this->ok()),
        );
    }

    public function test_a_row_that_comes_with_a_code_keeps_it_whatever_its_words_are_now(): void
    {
        $payload = ['reasons' => [['code' => 'price', 'label' => 'Too expensive for us'], ['code' => 'no_budget', 'label' => 'No money'], ['label' => 'New one']], 'required' => true];

        $this->assertSame(
            ['reasons' => [['code' => 'price', 'label' => 'Too expensive for us'], ['code' => 'no_budget', 'label' => 'No money'], ['code' => 'new_one', 'label' => 'New one']], 'required' => true],
            $this->area->normalise(self::T, $payload),
            'a reworded reason keeps the code a deal was saved with',
        );
    }

    public function test_the_order_of_the_rows_is_the_order_stored(): void
    {
        $this->assertSame(['other', 'price', 'timing'], array_column($this->reasonsOf(['reasons' => [['code' => 'other', 'label' => 'Other'], ['code' => 'price', 'label' => 'Price too high'], ['code' => 'timing', 'label' => 'Timing was wrong']]]), 'code'));
    }

    public function test_the_words_are_tidied(): void
    {
        $this->assertSame([['code' => 'price_too_high', 'label' => 'Price too high']], $this->reasonsOf(['reasons' => [['label' => "   Price \t too\nhigh  "]]]));
        $this->assertSame([['code' => 'reason', 'label' => 'કિંમત વધારે']], $this->reasonsOf(['reasons' => [['label' => 'કિંમત  વધારે']]]), 'any script is fine as words; the code falls back to "reason"');
    }

    public function test_one_reason_and_twenty_are_fine_and_so_are_sixty_characters(): void
    {
        $this->assertCount(1, $this->reasonsOf(['reasons' => [['label' => 'Only one']]]));

        $twenty = array_map(fn (int $n) => ['label' => 'Reason number ' . $n], range(1, 20));
        $codes = array_column($this->reasonsOf(['reasons' => $twenty]), 'code');
        $this->assertCount(20, $codes);
        $this->assertCount(20, array_unique($codes));

        $sixty = str_repeat('a', 59) . 'b';
        $this->assertSame($sixty, $this->reasonsOf(['reasons' => [['label' => $sixty]]])[0]['label']);
        $this->assertSame(30, strlen($this->reasonsOf(['reasons' => [['label' => $sixty]]])[0]['code']), 'the code is cut at 30');
    }

    public function test_an_empty_or_missing_list_is_stored_as_an_empty_list_which_is_the_standard_seven(): void
    {
        $this->assertSame(['reasons' => [], 'required' => false], $this->area->normalise(self::T, []), 'every key is stored even when none was sent');
        $this->assertSame(['reasons' => [], 'required' => true], $this->area->normalise(self::T, ['required' => true]), 'only the switch');
        $this->assertSame(['reasons' => [], 'required' => false], $this->area->normalise(self::T, ['reasons' => [], 'required' => false]));
        $this->assertSame(['reasons' => [], 'required' => false], $this->area->normalise(self::T, ['reasons' => null, 'required' => null]));
        $this->assertSame(['reasons' => [], 'required' => false], $this->area->normalise(self::T, ['reasons' => '', 'required' => '']));
    }

    public function test_a_clash_gets_a_numeric_suffix_whichever_row_has_the_slug_first(): void
    {
        $this->assertSame(['price', 'price_2', 'price_3'], array_column($this->reasonsOf(['reasons' => [['label' => 'Price'], ['label' => 'PRICE!'], ['label' => 'price?']]]), 'code'));
        $this->assertSame(['price_2', 'price'], array_column($this->reasonsOf(['reasons' => [['label' => 'Price!'], ['code' => 'price', 'label' => 'Cost']]]), 'code'), 'a code a later row already has is taken: the new row gives way');
    }

    public function test_accents_are_folded_in_a_code_and_kept_in_the_words(): void
    {
        $this->assertSame([['code' => 'cafe_resume', 'label' => 'Café résumé']], $this->reasonsOf(['reasons' => [['label' => 'Café résumé']]]));
    }

    public function test_a_code_over_thirty_characters_is_cut_and_a_clash_after_the_cut_still_gets_its_suffix(): void
    {
        $first = 'A very long reason label that goes on and on';
        $second = 'A very long reason label that goes on and on forever';

        $codes = array_column($this->reasonsOf(['reasons' => [['label' => $first], ['label' => $second]]]), 'code');

        $this->assertSame(['a_very_long_reason_label_that', 'a_very_long_reason_label_tha_2'], $codes);
        $this->assertLessThanOrEqual(30, max(array_map('strlen', $codes)));
    }

    public function test_words_that_are_only_digits_get_a_code_that_is_not_a_bare_number(): void
    {
        $this->assertSame([['code' => 'reason_2024', 'label' => '2024']], $this->reasonsOf(['reasons' => [['label' => '2024']]]));
    }

    public function test_words_with_no_letter_and_no_digit_are_refused_because_nothing_can_name_them(): void
    {
        $this->assertSame(['reasons.1.label' => 'Use at least one letter or number in this reason.'], $this->refused(['reasons' => [['label' => 'Fine'], ['label' => '???']]]));
        $this->assertSame(['reasons.0.label' => 'Use at least one letter or number in this reason.'], $this->refused(['reasons' => [['label' => '-- ... --']]]));
    }

    // ── normalise: what is refused ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_empty_words_are_refused_next_to_their_own_row(): void
    {
        $this->assertSame(['reasons.1.label' => 'Write the reason, or remove this row.'], $this->refused(['reasons' => [['label' => 'Fine'], ['label' => '']]]));
        $this->assertSame(['reasons.0.label' => 'Write the reason, or remove this row.'], $this->refused(['reasons' => [['label' => '    ']]]));
        $this->assertSame(['reasons.0.label' => 'Write the reason, or remove this row.'], $this->refused(['reasons' => [['code' => 'price']]]), 'a row with no words at all');
        $this->assertSame(['reasons.0.label' => 'Write the reason, or remove this row.'], $this->refused(['reasons' => [[]]]));
    }

    public function test_words_that_are_not_text_are_refused(): void
    {
        foreach ([['x'], true, new \stdClass()] as $bad) {
            $this->assertSame(['reasons.0.label' => 'Write the reason as text, 1 to 60 characters.'], $this->refused(['reasons' => [['label' => $bad]]]));
        }
        $this->assertSame(['reasons.0.label' => 'Write the reason as text, 1 to 60 characters.'], $this->refused(['reasons' => ['Price too high']]), 'a row that is only text is not a row');
        $this->assertSame(['reasons.1.label' => 'Write the reason as text, 1 to 60 characters.'], $this->refused(['reasons' => [['label' => 'Fine'], 7]]));
    }

    public function test_sixty_one_characters_are_refused(): void
    {
        $this->assertSame(['reasons.0.label' => 'Use at most 60 characters.'], $this->refused(['reasons' => [['label' => str_repeat('a', 61)]]]));
        $this->assertSame(['reasons.0.label' => 'Use at most 60 characters.'], $this->refused(['reasons' => [['label' => str_repeat('કિ', 31)]]]), 'characters, not bytes');
        $this->assertSame(['reasons.0.label' => 'Use at most 60 characters.'], $this->refused(['reasons' => [['label' => '  ' . str_repeat('a', 61) . '  ']]]), 'counted after tidying');
    }

    public function test_a_bracket_or_a_control_character_is_refused(): void
    {
        foreach (['Price <b>', 'Price > budget', '<script>', "Price\x07high"] as $bad) {
            $this->assertSame(['reasons.0.label' => 'Do not use < or > in a reason.'], $this->refused(['reasons' => [['label' => $bad]]]), $bad);
        }
    }

    public function test_the_same_words_twice_are_refused_on_the_later_row_and_capitals_do_not_count(): void
    {
        $this->assertSame(['reasons.2.label' => 'Two reasons cannot have the same words.'], $this->refused(['reasons' => [['label' => 'Price'], ['label' => 'No budget'], ['label' => 'PRICE']]]));
        $this->assertSame(['reasons.1.label' => 'Two reasons cannot have the same words.'], $this->refused(['reasons' => [['label' => 'Price too high'], ['label' => '  price   too HIGH ']]]), 'tidied first, then compared');
        $this->assertSame(['reasons.1.label' => 'Two reasons cannot have the same words.', 'reasons.2.label' => 'Two reasons cannot have the same words.'], $this->refused(['reasons' => [['label' => 'A'], ['label' => 'a'], ['label' => 'A ']]]));
    }

    public function test_words_that_only_differ_by_an_accent_are_different_words_with_different_codes(): void
    {
        $this->assertSame(['cafe', 'cafe_2'], array_column($this->reasonsOf(['reasons' => [['label' => 'Cafe'], ['label' => 'Café']]]), 'code'));
    }

    public function test_more_than_twenty_rows_are_refused_at_the_list_and_the_first_twenty_are_still_checked(): void
    {
        $rows = array_map(fn (int $n) => ['label' => 'Reason number ' . $n], range(1, 21));
        $rows[3] = ['label' => ''];

        $this->assertSame(['reasons' => 'A deal can be lost for at most 20 reasons.', 'reasons.3.label' => 'Write the reason, or remove this row.'], $this->refused(['reasons' => $rows]));
    }

    public function test_reasons_that_are_not_a_list_are_refused(): void
    {
        $this->assertSame(['reasons' => 'Send the reasons as a list, one entry for each reason.'], $this->refused(['reasons' => ['a' => ['label' => 'Price']]]));
        $this->assertSame(['reasons' => 'Send the reasons as a list, one entry for each reason.'], $this->refused(['reasons' => 'price']));
        $this->assertSame(['reasons' => 'Send the reasons as a list, one entry for each reason.'], $this->refused(['reasons' => 5]));
    }

    public function test_a_setting_that_does_not_exist_and_a_part_of_a_row_that_does_not_exist_are_refused(): void
    {
        $fields = $this->refused($this->ok() + ['levels' => 7, 'send_on_sunday' => true]);
        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['levels', 'send_on_sunday'], $named);
        $this->assertSame('This is not a setting of the loss reasons.', $fields['levels']);

        $this->assertSame(['reasons.0.colour' => 'This is not part of a reason.'], $this->refused(['reasons' => [['label' => 'Price', 'colour' => 'red']]]));
    }

    public function test_the_switch_is_yes_or_no(): void
    {
        foreach ([true, 1, '1', 'true', 'yes'] as $yes) {
            $this->assertTrue($this->area->normalise(self::T, $this->ok(['required' => $yes]))['required'], json_encode($yes));
        }
        foreach ([false, 0, '0', 'false', 'no'] as $no) {
            $this->assertFalse($this->area->normalise(self::T, $this->ok(['required' => $no]))['required'], json_encode($no));
        }
        foreach (['maybe', 2, [true], 1.5] as $bad) {
            $this->assertSame(['required' => 'Choose yes or no.'], $this->refused($this->ok(['required' => $bad])), json_encode($bad));
        }
    }

    public function test_every_mistake_is_named_at_once_and_none_hides_another(): void
    {
        $fields = $this->refused([
            'reasons' => [['label' => ''], ['label' => 'Fine'], ['label' => 'Fine'], ['label' => 'a<b'], ['label' => str_repeat('z', 61)], ['code' => 'invented', 'label' => 'Invented'], ['label' => '???']],
            'required' => 'perhaps',
            'bonus' => 1,
        ]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['bonus', 'reasons.0.label', 'reasons.2.label', 'reasons.3.label', 'reasons.4.label', 'reasons.5.label', 'reasons.6.label', 'required'], $named);
        $this->assertSame('Two reasons cannot have the same words.', $fields['reasons.2.label']);
        $this->assertSame('This reason is no longer available. Remove it and add it again.', $fields['reasons.5.label']);
    }

    public function test_one_row_has_one_message_and_the_first_problem_wins(): void
    {
        $this->assertSame(['reasons.0.label' => 'Do not use < or > in a reason.'], $this->refused(['reasons' => [['code' => 'invented', 'label' => 'a<b']]]), 'the words are wrong before the code is');
    }

    public function test_none_of_the_messages_uses_a_makers_word(): void
    {
        $all = $this->refused(['reasons' => [['label' => ''], ['label' => 'Fine'], ['label' => 'Fine'], ['label' => 'a<b'], ['label' => str_repeat('z', 61)], ['code' => 'invented', 'label' => 'Invented'], ['label' => '???'], 7], 'required' => 'perhaps', 'bonus' => 1])
            + $this->refused(['reasons' => ['a' => 1]])
            + $this->refused(['reasons' => array_map(fn (int $n) => ['label' => 'Reason ' . $n], range(1, 21))])
            + $this->refused(['reasons' => [['label' => 'Fine', 'colour' => 'red']]])
            + $this->refused(['reasons' => [['label' => ['x']]]]);
        foreach ($all as $message) {
            $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|\bnull\b|json|\bid\b|tenant|migration/i', $message);
        }
    }

    // ── normalise: the codes an organisation may keep ────────────────────────────────────────────────────────────────────────────

    public function test_a_code_the_server_never_gave_is_refused_and_so_is_one_that_is_not_text(): void
    {
        $this->assertSame(['reasons.0.label' => 'This reason is no longer available. Remove it and add it again.'], $this->refused(['reasons' => [['code' => 'invented', 'label' => 'Invented']]]));
        $this->assertSame(['reasons.0.label' => 'This reason is no longer available. Remove it and add it again.'], $this->refused(['reasons' => [['code' => 7, 'label' => 'Seven']]]));
        $this->assertSame(['reasons.0.label' => 'This reason is no longer available. Remove it and add it again.'], $this->refused(['reasons' => [['code' => ['price'], 'label' => 'Price']]]));
        $this->assertSame(['reasons.0.label' => 'This reason is no longer available. Remove it and add it again.'], $this->refused(['reasons' => [['code' => 'PRICE', 'label' => 'Price']]]), 'a code is exact');
        $this->assertSame(['reasons.0.label' => 'This reason is no longer available. Remove it and add it again.'], $this->refused(['reasons' => [['code' => ' price ', 'label' => 'Price']]]));
    }

    public function test_a_code_an_empty_string_or_null_is_no_code_and_the_server_makes_one(): void
    {
        $this->assertSame([['code' => 'price', 'label' => 'Price'], ['code' => 'cost', 'label' => 'Cost']], $this->reasonsOf(['reasons' => [['code' => '', 'label' => 'Price'], ['code' => null, 'label' => 'Cost']]]));
    }

    public function test_the_standard_seven_codes_are_always_accepted_even_with_no_policy_table(): void
    {
        foreach (['price', 'no_budget', 'no_decision', 'competitor', 'timing', 'no_response', 'other'] as $code) {
            $this->assertSame([['code' => $code, 'label' => 'Reworded']], $this->reasonsOf(['reasons' => [['code' => $code, 'label' => 'Reworded']]]), $code);
        }
    }

    public function test_the_standard_codes_are_the_config_of_the_moment(): void
    {
        config(['crm_sales.loss_reasons' => ['price' => 'Too dear', 'cheap' => 'Cheaper elsewhere']]);

        $this->assertSame([['code' => 'cheap', 'label' => 'A rival is cheaper']], $this->reasonsOf(['reasons' => [['code' => 'cheap', 'label' => 'A rival is cheaper']]]));
        $this->assertSame(['reasons.0.label' => 'This reason is no longer available. Remove it and add it again.'], $this->refused(['reasons' => [['code' => 'timing', 'label' => 'Timing']]]), 'not standard now, and never saved by this organisation');
    }

    public function test_a_code_this_organisation_saved_before_is_accepted_again_even_when_it_is_no_longer_in_force(): void
    {
        $this->table();
        $this->history(['reasons' => [['code' => 'budget_cut', 'label' => 'Budget cut'], ['code' => 'price', 'label' => 'Price']], 'required' => false]);
        $this->history(['reasons' => [['code' => 'price', 'label' => 'Price']], 'required' => false]);

        $this->assertSame(
            [['code' => 'budget_cut', 'label' => 'The budget was cut'], ['code' => 'price', 'label' => 'Price']],
            $this->reasonsOf(['reasons' => [['code' => 'budget_cut', 'label' => 'The budget was cut'], ['code' => 'price', 'label' => 'Price']]]),
            '"Use this again" brings back a version that held it',
        );
    }

    public function test_a_code_in_a_version_that_is_scheduled_for_later_is_accepted_too(): void
    {
        $this->table();
        $this->history(['reasons' => [['code' => 'next_year', 'label' => 'Next year']], 'required' => false], self::T, '2099-01-01');

        $this->assertSame([['code' => 'next_year', 'label' => 'Next year']], $this->reasonsOf(['reasons' => [['code' => 'next_year', 'label' => 'Next year']]]));
    }

    public function test_another_organisations_codes_are_not_this_ones(): void
    {
        $this->table();
        $this->history(['reasons' => [['code' => 'theirs', 'label' => 'Theirs']], 'required' => false], self::T2);

        $this->assertSame(['reasons.0.label' => 'This reason is no longer available. Remove it and add it again.'], $this->refused(['reasons' => [['code' => 'theirs', 'label' => 'Theirs']]], self::T));
        $this->assertSame([['code' => 'theirs', 'label' => 'Theirs']], $this->reasonsOf(['reasons' => [['code' => 'theirs', 'label' => 'Theirs']]], self::T2));
    }

    public function test_the_same_code_on_two_rows_is_refused_on_the_later_one(): void
    {
        $this->assertSame(['reasons.1.label' => 'This reason is in the list twice.'], $this->refused(['reasons' => [['code' => 'price', 'label' => 'Price'], ['code' => 'price', 'label' => 'Cost']]]));
    }

    public function test_a_save_that_is_saved_again_is_the_same_save(): void
    {
        $this->table();
        $once = $this->area->normalise(self::T, $this->ok());
        $this->assertSame(
            ['reasons.0.label' => 'This reason is no longer available. Remove it and add it again.', 'reasons.2.label' => 'This reason is no longer available. Remove it and add it again.'],
            $this->refused($once),
            'the codes were only made, nobody has them yet (`no_budget` is one of the standard seven, so it is the one that passes): a client cannot bring a code the server has not given',
        );

        $this->history($once);   // saved: now the organisation has them
        $this->assertSame($once, $this->area->normalise(self::T, $once), 'what was stored can be saved again as it is, with its own codes');

        $stored = json_decode(json_encode($once, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), true);
        $this->assertSame($once, $stored);
        $this->assertSame($once, $this->area->normalise(self::T, $stored));
    }

    public function test_codes_stay_when_words_are_changed_and_a_removed_reason_is_simply_gone_from_the_list(): void
    {
        $this->table();
        $first = $this->area->normalise(self::T, $this->ok());
        $this->history($first);

        $reworded = $first['reasons'];
        $reworded[0]['label'] = 'Too expensive';
        unset($reworded[1]);
        $second = $this->area->normalise(self::T, ['reasons' => array_values($reworded), 'required' => true]);

        $this->assertSame(['price_too_high', 'went_with_a_rival'], array_column($second['reasons'], 'code'), 'the code of a reworded reason did not move');
        $this->assertSame(['Too expensive', 'Went with a rival'], array_column($second['reasons'], 'label'));
        $this->history($second);

        // "No budget" was removed; typing it again later is a new row with a slug of its own, which happens to be the old code: the deals that held it read as it again
        $third = $this->area->normalise(self::T, ['reasons' => array_merge($second['reasons'], [['label' => 'No budget']]), 'required' => false]);
        $this->assertSame(['price_too_high', 'went_with_a_rival', 'no_budget'], array_column($third['reasons'], 'code'));
    }

    // ── words ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_list_and_the_switch_are_said_in_two_plain_sentences(): void
    {
        $sentences = $this->area->sentences(self::T, $this->area->normalise(self::T, $this->ok(['required' => true])));

        $this->assertSame(['reasons', 'required'], array_column($sentences, 'key'));
        $this->assertSame(['Reasons', 'Reason required'], array_column($sentences, 'label'));
        $this->assertSame('A lost deal gets one of 3 reasons.', $sentences[0]['sentence']);
        $this->assertSame('A reason is required before a deal can be marked Lost.', $sentences[1]['sentence']);
        foreach ($sentences as $sentence) {
            $this->assertSame($sentence['sentence'], $sentence['short']);
        }
    }

    public function test_a_switch_that_is_off_says_a_written_reason_is_still_enough_because_that_is_what_the_pipeline_does(): void
    {
        $sentences = $this->area->sentences(self::T, $this->area->normalise(self::T, $this->ok()));

        $this->assertSame('A reason from the list is not required. A written reason is enough.', $sentences[1]['sentence']);
    }

    public function test_one_reason_and_no_reason_are_said_in_the_singular_and_as_nothing(): void
    {
        $this->assertSame('A lost deal gets one reason.', $this->area->sentences(self::T, ['reasons' => [['code' => 'a', 'label' => 'A']], 'required' => false])[0]['sentence']);

        config(['crm_sales.loss_reasons' => []]);
        $this->assertSame('There are no reasons to choose from.', $this->area->sentences(self::T, ['reasons' => [], 'required' => false])[0]['sentence']);
    }

    public function test_an_empty_list_is_said_as_the_standard_seven(): void
    {
        $this->assertSame('A lost deal gets one of 7 reasons.', $this->area->sentences(self::T, ['reasons' => [], 'required' => false])[0]['sentence']);
        $this->assertSame('A lost deal gets one of 7 reasons.', $this->area->sentences(self::T, [])[0]['sentence']);
    }

    public function test_a_payload_that_is_not_a_policy_is_said_as_the_defaults_so_a_screen_can_always_be_drawn(): void
    {
        $sentences = $this->area->sentences(self::T, ['reasons' => [['label' => 'No code']], 'required' => true, 'bonus' => 1]);

        $this->assertSame('A lost deal gets one of 7 reasons.', $sentences[0]['sentence']);
        $this->assertSame('A reason from the list is not required. A written reason is enough.', $sentences[1]['sentence']);
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_is_what_the_reader_would_give_with_the_codes_the_server_makes(): void
    {
        $clean = $this->area->normalise(self::T, $this->ok(['required' => true]));
        $preview = $this->area->preview(self::T, $clean, ['user_id' => null, 'as_of' => '2026-12-23']);

        $this->assertSame([
            'as_of' => '2026-12-23',
            'typical' => true,
            'person' => null,
            'reasons' => [['code' => 'price_too_high', 'label' => 'Price too high'], ['code' => 'no_budget', 'label' => 'No budget'], ['code' => 'went_with_a_rival', 'label' => 'Went with a rival']],
            'required' => true,
        ], $preview);
        $this->assertSame(LossReasons::resolved($clean)['reasons'], $preview['reasons'], 'the very answer the pipeline is given');
    }

    public function test_an_empty_list_is_previewed_as_the_standard_seven(): void
    {
        $preview = $this->area->preview(self::T, ['reasons' => [], 'required' => false], ['as_of' => '2026-12-23']);

        $this->assertSame(LossReasons::standard(), $preview['reasons']);
        $this->assertFalse($preview['required']);
    }

    public function test_a_named_person_changes_nothing_because_the_reasons_are_the_organisations(): void
    {
        $clean = $this->area->normalise(self::T, $this->ok());
        $named = $this->area->preview(self::T, $clean, ['user_id' => 1, 'as_of' => '2026-12-23']);

        $this->assertTrue($named['typical']);
        $this->assertNull($named['person']);
        $this->assertSame($this->area->preview(self::T, $clean, ['as_of' => '2026-12-23']), $named);
    }

    public function test_a_preview_with_no_day_uses_the_organisations_today(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $this->area->preview(self::T, [], [])['as_of']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $this->area->preview(self::T, [], ['as_of' => '23/12/2026'])['as_of'], 'a day that is not a day is today');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function payloadsWithNothingUsable(): array
    {
        return ['empty' => [[]], 'an extra key' => [['bonus' => 1]], 'a reason without a code' => [['reasons' => [['label' => 'X']], 'required' => true]]];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('payloadsWithNothingUsable')]
    public function test_a_payload_with_nothing_usable_is_previewed_as_the_defaults(array $payload): void
    {
        $preview = $this->area->preview(self::T, $payload, ['as_of' => '2026-12-23']);

        $this->assertSame(LossReasons::standard(), $preview['reasons']);
        $this->assertFalse($preview['required']);
    }
}
