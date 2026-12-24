<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Domain\MasterSetup\PolicyException;
use App\Services\Leave\Policy\AccrualPolicy;
use App\Services\Leave\Policy\LeaveAccrual;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use App\Services\Leave\Policy\LeaveEngineWiring;
use App\Services\Leave\Policy\LeavePreview;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Leave policy area: how a policy document is cleaned and checked (`normalise` / `normaliseRules`), how it is put into words, how it becomes the engine's exact numbers, and what the
 * preview says about a person. Organisation 10 has the leave types 1 Casual Leave, 2 Earned Leave, 3 Unpaid Leave; type 4 belongs to organisation 11; 5 is switched off and 6 is deleted.
 */
class LeavePolicyAreaTest extends TestCase
{
    private const T = 10;

    private LeavePolicyArea $area;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('hrms_leave_types', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('leave_type', 30)->nullable();
            $table->integer('sort_order')->nullable();
            $table->integer('status')->default(1);
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->softDeletes();
        });
        Schema::create('tbluser', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('joined_date')->nullable();
        });
        Schema::create('hrms_emp_leaves', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('leave_type_id')->nullable();
            $table->date('from_date')->nullable();
            $table->date('to_date')->nullable();
            $table->decimal('chargeable_days', 6, 2)->nullable();
            $table->string('status')->nullable();
            $table->softDeletes();
        });

        foreach ([
            [1, 'Casual Leave', 1, 1, self::T, null],
            [2, 'Earned Leave', 2, 1, self::T, null],
            [3, 'Unpaid Leave', 3, 1, self::T, null],
            [4, 'Other Organisation Leave', 1, 1, 11, null],
            [5, 'Switched Off Leave', 5, 0, self::T, null],
            [6, 'Deleted Leave', 6, 1, self::T, '2026-01-01 00:00:00'],
        ] as [$id, $name, $sort, $status, $tenant, $deleted]) {
            DB::table('hrms_leave_types')->insert(['id' => $id, 'leave_type' => $name, 'sort_order' => $sort, 'status' => $status, 'sub_institute_id' => $tenant, 'deleted_at' => $deleted]);
        }

        $this->area = new LeavePolicyArea();
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function yearlyRules(array $over = []): array
    {
        return array_merge(['paid' => true, 'arrives' => 'yearly', 'amount' => 21, 'joiner_proration' => 'none', 'unused' => 'expire', 'runs_out' => 'block'], $over);
    }

    /** @return array<string, string> the messages by field, for rules that must be refused */
    private function errorsOf(array $rules): array
    {
        $result = $this->area->normaliseRules($rules);
        $this->assertSame([], $result['rules'], 'a refused rule set returns no rules');

        return $result['errors'];
    }

    /** @return array<string, mixed> the clean rules, for rules that must be accepted */
    private function cleanOf(array $rules): array
    {
        $result = $this->area->normaliseRules($rules);
        $this->assertSame([], $result['errors']);

        return $result['rules'];
    }

    /** @return array<string, string> */
    private function fieldsRefused(array $payload): array
    {
        try {
            $this->area->normalise(self::T, $payload);
        } catch (PolicyException $e) {
            $this->assertSame('invalid', $e->reason);
            $this->assertSame(422, $e->status);

            return $e->fields;
        }
        $this->fail('the payload was accepted: ' . json_encode($payload));
    }

    // ── normalise: the whole document ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_yearly_policy_with_typed_in_text_is_cleaned_to_exact_values(): void
    {
        $clean = $this->area->normalise(self::T, [
            'cycle_start_month' => '4',
            'leave_types' => ['1' => [
                'paid' => '1', 'arrives' => 'yearly', 'amount' => '21', 'joiner_proration' => 'by_month', 'eligibility_after_months' => '3', 'unused' => 'carry_cap', 'carry_cap' => '5.00',
                'carry_expiry_months' => '3', 'runs_out' => 'unpaid_extra', 'min_days' => '0.5', 'max_days' => '10', 'notice_days' => '2', 'half_day' => 'on', 'backdate_days' => '3',
            ]],
        ]);

        $this->assertSame(['cycle_start_month' => 4, 'leave_types' => ['1' => [
            'paid' => true, 'arrives' => 'yearly', 'amount' => 21.0, 'joiner_proration' => 'by_month', 'eligibility_after_months' => 3, 'unused' => 'carry_cap', 'carry_cap' => 5.0,
            'max_balance' => null, 'carry_expiry_months' => 3, 'runs_out' => 'unpaid_extra', 'negative_limit' => 0.0, 'min_days' => 0.5, 'max_days' => 10.0, 'notice_days' => 2,
            'half_day' => true, 'backdate_days' => 3,
        ]]], $clean);
    }

    public function test_a_monthly_policy_is_cleaned_and_the_other_leave_types_keep_their_own_rules(): void
    {
        $clean = $this->area->normalise(self::T, [
            'cycle_start_month' => 1,
            'leave_types' => [
                '2' => ['arrives' => 'monthly', 'amount' => '2.50', 'joiner_proration' => 'by_day', 'unused' => 'keep_adding', 'max_balance' => '24', 'runs_out' => 'allow_negative', 'negative_limit' => '1.5', 'half_day' => false],
                '1' => $this->yearlyRules(['amount' => 12]),
            ],
        ]);

        $this->assertSame(1, $clean['cycle_start_month']);
        $this->assertSame([1, 2], array_keys($clean['leave_types']), 'stored in leave type order (PHP turns the numeric keys into integers; the stored JSON keeps them as "1", "2")');
        $monthly = $clean['leave_types']['2'];
        $this->assertSame('monthly', $monthly['arrives']);
        $this->assertSame(2.5, $monthly['amount']);
        $this->assertSame(24.0, $monthly['max_balance']);
        $this->assertSame('allow_negative', $monthly['runs_out']);
        $this->assertSame(1.5, $monthly['negative_limit']);
        $this->assertFalse($monthly['half_day']);
        $this->assertSame(12.0, $clean['leave_types']['1']['amount']);
        $this->assertTrue($clean['leave_types']['1']['paid'], 'a leave type is paid unless it says otherwise');
    }

    public function test_the_two_presets_are_accepted_as_they_stand(): void
    {
        foreach ($this->area->presets() as $preset) {
            $this->assertSame([], $this->area->normaliseRules($preset['rules'])['errors'], $preset['key']);
            $clean = $this->area->normalise(self::T, ['cycle_start_month' => 4, 'leave_types' => ['1' => $preset['rules']]]);
            $this->assertSame($preset['rules']['arrives'], $clean['leave_types']['1']['arrives']);
        }
        $this->assertSame(['yearly', 'monthly'], array_column($this->area->presets(), 'key'));
    }

    public function test_the_document_itself_is_checked(): void
    {
        $good = ['cycle_start_month' => 4, 'leave_types' => ['1' => $this->yearlyRules()]];

        $this->assertArrayHasKey('stray', $this->fieldsRefused($good + ['stray' => 1]), 'a top-level key that is not a setting is refused');
        $this->assertArrayHasKey('cycle_start_month', $this->fieldsRefused(['leave_types' => $good['leave_types']]), 'the leave year start month is required');
        foreach ([0, 13, 'April', null, 4.5, true, ''] as $bad) {
            $this->assertArrayHasKey('cycle_start_month', $this->fieldsRefused(['cycle_start_month' => $bad] + $good), 'start month ' . json_encode($bad));
        }
        foreach ([1, 4, 12, '7'] as $ok) {
            $this->assertSame((int) $ok, $this->area->normalise(self::T, ['cycle_start_month' => $ok] + $good)['cycle_start_month']);
        }
        $this->assertArrayHasKey('leave_types', $this->fieldsRefused(['cycle_start_month' => 4]));
        $this->assertArrayHasKey('leave_types', $this->fieldsRefused(['cycle_start_month' => 4, 'leave_types' => []]));
        $this->assertArrayHasKey('leave_types', $this->fieldsRefused(['cycle_start_month' => 4, 'leave_types' => 'all']));
    }

    public function test_a_leave_type_that_is_not_this_organisations_is_refused(): void
    {
        foreach ([
            '4' => 'a leave type of another organisation',
            '999' => 'a leave type that does not exist',
            '5' => 'a leave type that is switched off',
            '6' => 'a leave type that is deleted',
            'abc' => 'a name instead of an id',
            '-1' => 'a negative id',
            '1.5' => 'a fraction',
        ] as $id => $why) {
            $fields = $this->fieldsRefused(['cycle_start_month' => 4, 'leave_types' => [(string) $id => $this->yearlyRules()]]);
            $this->assertSame(['leave_types.' . $id => 'This leave type does not exist in your organisation.'], $fields, $why);
        }
    }

    public function test_every_problem_is_reported_at_once_each_against_its_own_box(): void
    {
        $fields = $this->fieldsRefused(['cycle_start_month' => 99, 'leave_types' => [
            '1' => $this->yearlyRules(['amount' => 0]),
            '2' => $this->yearlyRules(['arrives' => 'weekly']),
            '4' => $this->yearlyRules(),
            '3' => 'not rules',
        ]]);

        $this->assertSame(['cycle_start_month', 'leave_types.1.amount', 'leave_types.2.arrives', 'leave_types.3', 'leave_types.4'], $this->sorted(array_keys($fields)));
    }

    /** @param list<string> $keys @return list<string> */
    private function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }

    // ── normaliseRules: every cross-field rule ───────────────────────────────────────────────────────────────────────────────────────

    public function test_unknown_rule_keys_are_refused(): void
    {
        $this->assertSame(['bonus_days' => 'This is not a setting of a leave type.'], $this->errorsOf($this->yearlyRules(['bonus_days' => 3])));
    }

    public function test_a_monthly_grant_has_no_share_for_the_months_left(): void
    {
        $errors = $this->errorsOf($this->yearlyRules(['arrives' => 'monthly', 'amount' => 2, 'joiner_proration' => 'by_month']));
        $this->assertSame(['joiner_proration'], array_keys($errors));

        $this->assertSame('by_day', $this->cleanOf($this->yearlyRules(['arrives' => 'monthly', 'amount' => 2, 'joiner_proration' => 'by_day']))['joiner_proration']);
        $this->assertSame('by_month', $this->cleanOf($this->yearlyRules(['joiner_proration' => 'by_month']))['joiner_proration'], 'a yearly grant may have it');
        $this->assertSame(['joiner_proration'], array_keys($this->errorsOf($this->yearlyRules(['joiner_proration' => 'by_week']))));
    }

    public function test_keeping_days_adding_up_must_say_where_it_stops(): void
    {
        $this->assertSame(['max_balance'], array_keys($this->errorsOf($this->yearlyRules(['unused' => 'keep_adding']))));
        $this->assertSame(['max_balance'], array_keys($this->errorsOf($this->yearlyRules(['unused' => 'keep_adding', 'max_balance' => 0]))));
        $this->assertSame(['max_balance'], array_keys($this->errorsOf($this->yearlyRules(['unused' => 'keep_adding', 'max_balance' => '']))));
        $this->assertSame(30.0, $this->cleanOf($this->yearlyRules(['unused' => 'keep_adding', 'max_balance' => 30]))['max_balance']);
    }

    public function test_a_carry_over_must_say_how_much(): void
    {
        $this->assertSame(['carry_cap'], array_keys($this->errorsOf($this->yearlyRules(['unused' => 'carry_cap']))));
        $this->assertSame(['carry_cap'], array_keys($this->errorsOf($this->yearlyRules(['unused' => 'carry_cap', 'carry_cap' => 0]))));
        $this->assertSame(['carry_cap'], array_keys($this->errorsOf($this->yearlyRules(['unused' => 'carry_cap', 'carry_cap' => 367]))));
        $this->assertSame(['carry_cap'], array_keys($this->errorsOf($this->yearlyRules(['unused' => 'carry_cap', 'carry_cap' => 'five']))));
        $this->assertSame(5.0, $this->cleanOf($this->yearlyRules(['unused' => 'carry_cap', 'carry_cap' => 5]))['carry_cap']);
    }

    public function test_days_that_expire_carry_nothing_and_a_carry_expiry_means_nothing(): void
    {
        $clean = $this->cleanOf($this->yearlyRules(['unused' => 'expire', 'carry_cap' => 9, 'carry_expiry_months' => 6]));

        $this->assertSame(0.0, $clean['carry_cap'], 'a leftover carry cap is cleared');
        $this->assertNull($clean['carry_expiry_months'], '"carried days expire" only means something when days are carried');
        $this->assertNull($this->cleanOf($this->yearlyRules(['unused' => 'keep_adding', 'max_balance' => 30, 'carry_expiry_months' => 6]))['carry_expiry_months']);
    }

    public function test_carried_days_may_expire_after_one_to_twelve_months(): void
    {
        foreach ([1, 12, '6'] as $months) {
            $this->assertSame((int) $months, $this->cleanOf($this->yearlyRules(['unused' => 'carry_cap', 'carry_cap' => 5, 'carry_expiry_months' => $months]))['carry_expiry_months']);
        }
        foreach ([0, 13, 2.5, 'soon'] as $months) {
            $this->assertSame(['carry_expiry_months'], array_keys($this->errorsOf($this->yearlyRules(['unused' => 'carry_cap', 'carry_cap' => 5, 'carry_expiry_months' => $months]))), json_encode($months));
        }
        $this->assertNull($this->cleanOf($this->yearlyRules(['unused' => 'carry_cap', 'carry_cap' => 5, 'carry_expiry_months' => '']))['carry_expiry_months'], 'an empty box means none');
    }

    public function test_going_below_zero_must_say_how_far(): void
    {
        $this->assertSame(['negative_limit'], array_keys($this->errorsOf($this->yearlyRules(['runs_out' => 'allow_negative']))));
        $this->assertSame(['negative_limit'], array_keys($this->errorsOf($this->yearlyRules(['runs_out' => 'allow_negative', 'negative_limit' => 0]))));
        $this->assertSame(['negative_limit'], array_keys($this->errorsOf($this->yearlyRules(['runs_out' => 'allow_negative', 'negative_limit' => 400]))));
        $this->assertSame(5.0, $this->cleanOf($this->yearlyRules(['runs_out' => 'allow_negative', 'negative_limit' => 5]))['negative_limit']);
        $this->assertSame(0.0, $this->cleanOf($this->yearlyRules(['runs_out' => 'unpaid_extra', 'negative_limit' => 5]))['negative_limit'], 'a limit that nothing reads is cleared');
        $this->assertSame(['runs_out'], array_keys($this->errorsOf($this->yearlyRules(['runs_out' => 'panic']))));
    }

    public function test_an_unpaid_leave_type_has_no_balance_to_run_out_of(): void
    {
        $clean = $this->cleanOf(['paid' => false, 'arrives' => 'yearly', 'amount' => 0, 'runs_out' => 'allow_negative', 'negative_limit' => 5]);

        $this->assertFalse($clean['paid']);
        $this->assertSame('unpaid_extra', $clean['runs_out'], 'every day is unpaid');
        $this->assertSame(0.0, $clean['negative_limit']);
        $this->assertSame(0.0, $clean['amount'], 'an unpaid leave type may give no days at all');

        $this->assertSame(['amount'], array_keys($this->errorsOf($this->yearlyRules(['amount' => 0]))), 'a paid leave type must give days');
        $this->assertSame(3.0, $this->cleanOf(['paid' => 'false', 'arrives' => 'monthly', 'amount' => 3])['amount'] ?? null, 'an unpaid leave type may also give days (all unpaid)');
    }

    public function test_the_amount_is_days_with_at_most_two_decimals_inside_its_limits(): void
    {
        $this->assertSame(21.0, $this->cleanOf($this->yearlyRules(['amount' => '21']))['amount']);
        $this->assertSame(2.5, $this->cleanOf($this->yearlyRules(['amount' => '2.50']))['amount']);
        $this->assertSame(0.01, $this->cleanOf($this->yearlyRules(['amount' => '0.01']))['amount']);
        $this->assertSame(366.0, $this->cleanOf($this->yearlyRules(['amount' => 366]))['amount']);
        $this->assertSame(31.0, $this->cleanOf($this->yearlyRules(['arrives' => 'monthly', 'amount' => 31]))['amount']);

        foreach (['2.555', '0.001', 'abc', '', null, true, -1, '1e400', 367] as $bad) {
            $this->assertSame(['amount'], array_keys($this->errorsOf($this->yearlyRules(['amount' => $bad]))), 'amount ' . json_encode($bad));
        }
        $this->assertSame(['amount'], array_keys($this->errorsOf($this->yearlyRules(['arrives' => 'monthly', 'amount' => 32]))), 'a monthly grant is at most 31 days');
        $this->assertSame(['amount'], array_keys($this->errorsOf(array_diff_key($this->yearlyRules(), ['amount' => 1]))), 'the amount is required');
    }

    public function test_the_choices_are_checked(): void
    {
        $this->assertSame(['arrives'], array_keys($this->errorsOf(array_diff_key($this->yearlyRules(), ['arrives' => 1]))));
        $this->assertSame(['arrives'], array_keys($this->errorsOf($this->yearlyRules(['arrives' => 'daily']))));
        $this->assertSame(['unused'], array_keys($this->errorsOf($this->yearlyRules(['unused' => 'burn']))));
        $this->assertSame(['arrives'], array_keys($this->errorsOf($this->yearlyRules(['arrives' => ['yearly']]))));
    }

    public function test_the_balance_ceiling(): void
    {
        $this->assertNull($this->cleanOf($this->yearlyRules())['max_balance']);
        $this->assertNull($this->cleanOf($this->yearlyRules(['max_balance' => '']))['max_balance']);
        $this->assertSame(10.0, $this->cleanOf($this->yearlyRules(['max_balance' => '10']))['max_balance']);
        $this->assertSame(1000.0, $this->cleanOf($this->yearlyRules(['max_balance' => 1000]))['max_balance']);
        foreach ([0, '0.001', '2.555', 1001, 'lots', -3] as $bad) {
            $this->assertSame(['max_balance'], array_keys($this->errorsOf($this->yearlyRules(['max_balance' => $bad]))), 'ceiling ' . json_encode($bad));
        }
    }

    public function test_the_months_of_service_before_days_start(): void
    {
        $this->assertSame(0, $this->cleanOf($this->yearlyRules())['eligibility_after_months']);
        $this->assertSame(6, $this->cleanOf($this->yearlyRules(['eligibility_after_months' => '6']))['eligibility_after_months']);
        $this->assertSame(60, $this->cleanOf($this->yearlyRules(['eligibility_after_months' => 60]))['eligibility_after_months']);
        foreach ([61, -1, 2.5, 'six', 'x'] as $bad) {
            $this->assertSame(['eligibility_after_months'], array_keys($this->errorsOf($this->yearlyRules(['eligibility_after_months' => $bad]))), json_encode($bad));
        }
    }

    public function test_the_application_rules(): void
    {
        $clean = $this->cleanOf($this->yearlyRules(['min_days' => '0.5', 'max_days' => 0.5, 'notice_days' => 365, 'backdate_days' => 365, 'half_day' => 0]));
        $this->assertSame(0.5, $clean['min_days']);
        $this->assertSame(0.5, $clean['max_days']);
        $this->assertSame(365, $clean['notice_days']);
        $this->assertSame(365, $clean['backdate_days']);
        $this->assertFalse($clean['half_day']);

        $this->assertSame(['min_days'], array_keys($this->errorsOf($this->yearlyRules(['min_days' => 0.25]))));
        $this->assertSame(['max_days'], array_keys($this->errorsOf($this->yearlyRules(['max_days' => 0]))));
        $this->assertSame(['max_days'], array_keys($this->errorsOf($this->yearlyRules(['min_days' => 5, 'max_days' => 4]))), 'the longest cannot be shorter than the shortest');
        $this->assertSame(['max_days'], array_keys($this->errorsOf($this->yearlyRules(['max_days' => 367]))));
        $this->assertSame(['notice_days'], array_keys($this->errorsOf($this->yearlyRules(['notice_days' => 366]))));
        $this->assertSame(['notice_days'], array_keys($this->errorsOf($this->yearlyRules(['notice_days' => -1]))));
        $this->assertSame(['backdate_days'], array_keys($this->errorsOf($this->yearlyRules(['backdate_days' => 366]))));
        $this->assertSame(['backdate_days'], array_keys($this->errorsOf($this->yearlyRules(['backdate_days' => 1.5]))));
        $this->assertNull($this->cleanOf($this->yearlyRules(['min_days' => '', 'max_days' => null]))['min_days']);
        $this->assertSame(5.0, $this->cleanOf($this->yearlyRules(['min_days' => 5, 'max_days' => 5]))['max_days'], 'equal is fine');
    }

    #[DataProvider('halfDayValues')]
    public function test_half_days_are_allowed_unless_clearly_switched_off(mixed $value, bool $expected): void
    {
        $this->assertSame($expected, $this->cleanOf($this->yearlyRules(['half_day' => $value]))['half_day']);
    }

    /** @return iterable<string, array{0: mixed, 1: bool}> */
    public static function halfDayValues(): iterable
    {
        yield 'true' => [true, true];
        yield 'one' => [1, true];
        yield 'digit string' => ['1', true];
        yield 'on' => ['on', true];
        yield 'false' => [false, false];
        yield 'zero' => [0, false];
        yield 'word false' => ['false', false];
        yield 'empty' => ['', false];
    }

    public function test_a_missing_half_day_setting_means_allowed(): void
    {
        $this->assertTrue($this->cleanOf($this->yearlyRules())['half_day']);
    }

    // ── words ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_two_presets_read_as_plain_sentences(): void
    {
        $presets = [];
        foreach ($this->area->presets() as $preset) {
            $presets[$preset['key']] = LeavePolicyArea::parts($this->cleanOf($preset['rules']), 4);
        }

        $this->assertSame([
            '21 days on 1 April each year.',
            'Someone who joins part-way through the year gets a share for the months left.',
            'Up to 5 unused days carry over.',
            'Days beyond the balance are unpaid.',
            'Past dates cannot be applied for.',
        ], $presets['yearly']);
        $this->assertSame([
            '2 days on the 1st of each month.',
            'In the month someone joins they get a share for the days left.',
            'Unused days keep adding up, to a maximum of 24.',
            'When the days run out, leave cannot be applied for.',
            'Past dates cannot be applied for.',
        ], $presets['monthly']);
    }

    public function test_the_sentences_name_each_leave_type_and_give_a_short_form(): void
    {
        $payload = $this->area->normalise(self::T, ['cycle_start_month' => 7, 'leave_types' => ['1' => $this->area->presets()[0]['rules'], '2' => $this->area->presets()[1]['rules']]]);

        $sentences = $this->area->sentences(self::T, $payload);

        $this->assertSame(['1', '2'], array_column($sentences, 'key'));
        $this->assertSame(['Casual Leave', 'Earned Leave'], array_column($sentences, 'label'));
        $this->assertStringStartsWith('21 days on 1 July each year. Someone who joins', $sentences[0]['sentence'], 'the leave year starts in July here');
        $this->assertSame('21 days on 1 July each year. Someone who joins part-way through the year gets a share for the months left.', $sentences[0]['short']);
        $this->assertSame('2 days on the 1st of each month. In the month someone joins they get a share for the days left.', $sentences[1]['short']);
    }

    public function test_the_rules_of_an_application_are_said_in_words_too(): void
    {
        $parts = LeavePolicyArea::parts($this->cleanOf($this->yearlyRules(['min_days' => 1, 'max_days' => 10, 'notice_days' => 3, 'half_day' => false, 'backdate_days' => 2])), 4);

        $this->assertSame('Each application between 1 and 10 days; apply at least 3 days ahead; no half days; may be applied for up to 2 days after the leave.', end($parts));
        $this->assertSame('Unpaid leave: every day taken is deducted from pay.', LeavePolicyArea::parts($this->cleanOf(['paid' => false, 'arrives' => 'yearly', 'amount' => 0]), 4)[0]);
    }

    // ── the area as a whole, and its link to the engine ─────────────────────────────────────────────────────────────────────────────

    public function test_every_reader_the_area_names_exists_and_only_the_wiring_marker_may_still_be_missing(): void
    {
        // `LeaveEngineWiring` is created LAST, by the track that patches the real apply / approve / balance code (and `LeaveEngineWiringTest` then proves every file it lists consults the
        // switch). Until it exists the area is hidden from everyone; once it exists nothing at all may be missing.
        $allowedMissing = class_exists(LeaveEngineWiring::class) ? [] : [LeaveEngineWiring::class];

        $this->assertSame([], array_values(array_diff($this->area->missingReaders(), $allowedMissing)), 'every reader the leave area names must exist');
        $this->assertTrue(class_exists(LeavePreview::class));
        $this->assertTrue(class_exists(LeaveEngineSwitch::class));
        $this->assertSame('leave.policy', $this->area->key());
        $this->assertSame(class_exists(LeaveEngineWiring::class), $this->area->missingReaders() === [], 'the area is whole exactly when the wiring marker exists');
    }

    public function test_cleaned_rules_become_the_engines_exact_numbers(): void
    {
        $rules = $this->cleanOf($this->yearlyRules(['amount' => '2.55', 'joiner_proration' => 'by_day', 'unused' => 'carry_cap', 'carry_cap' => '4.2', 'max_balance' => '30.05', 'carry_expiry_months' => 3, 'runs_out' => 'allow_negative', 'negative_limit' => '1.1', 'eligibility_after_months' => 2, 'paid' => false]));

        $policy = AccrualPolicy::fromRules($rules);

        $this->assertSame(255, $policy->amountHundredths);
        $this->assertSame(420, $policy->carryCapHundredths);
        $this->assertSame(3005, $policy->maxBalanceHundredths);
        $this->assertSame(3, $policy->carryExpiryMonths);
        $this->assertSame('unpaid_extra', $policy->runsOut, 'an unpaid leave type has no balance to run out of');
        $this->assertSame(0, $policy->negativeLimitHundredths);
        $this->assertSame(2, $policy->eligibilityAfterMonths);
        $this->assertFalse($policy->paid);
        $this->assertSame('by_day', $policy->joinerProration);
        $this->assertNull(AccrualPolicy::fromRules($this->cleanOf($this->yearlyRules()))->maxBalanceHundredths);
        $this->assertNull(AccrualPolicy::fromRules($this->cleanOf($this->yearlyRules()))->carryExpiryMonths);
    }

    public function test_the_yearly_preset_runs_through_the_engine(): void
    {
        $policy = AccrualPolicy::fromRules($this->cleanOf($this->area->presets()[0]['rules']));

        // joined two years before the leave year: 21 a year, at most 5 carry over
        $r = LeaveAccrual::compute($policy, '2024-04-01', null, [], '2026-09-15', 4);

        $this->assertSame(500, $r['carried_in']);
        $this->assertSame(2100, $r['entitlement_to_date']);
        $this->assertSame(2600, $r['balance']);
    }

    // ── the preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function previewPayload(): array
    {
        return $this->area->normalise(self::T, ['cycle_start_month' => 4, 'leave_types' => [
            '1' => $this->area->presets()[0]['rules'],
            '2' => $this->area->presets()[1]['rules'],
            '3' => ['paid' => false, 'arrives' => 'yearly', 'amount' => 0],
        ]]);
    }

    public function test_the_preview_of_a_typical_person(): void
    {
        $p = $this->area->preview(self::T, $this->previewPayload(), ['user_id' => null, 'as_of' => '2026-09-15']);

        $this->assertSame('2026-09-15', $p['as_of']);
        $this->assertSame(['start' => '2026-04-01', 'end' => '2027-03-31'], $p['leave_year']);
        $this->assertNull($p['person']);
        $this->assertTrue($p['typical']);
        $this->assertSame([1, 2, 3], array_column($p['leave_types'], 'id'));
        $this->assertSame(['Casual Leave', 'Earned Leave', 'Unpaid Leave'], array_column($p['leave_types'], 'name'));

        // The typical person joined on the first day of the leave year (1 Apr 2026): this is what turning the policy on gives someone, the new rules as if they had applied since the year began.
        // yearly, 21 a year, 5 carry over: the 21 of this year and nothing carried in
        [$yearly, $monthly, $unpaid] = $p['leave_types'];
        $this->assertSame(21.0, $yearly['entitlement_to_date']);
        $this->assertSame(0.0, $yearly['used']);
        $this->assertSame(21.0, $yearly['balance']);
        $this->assertSame(['date' => '2027-04-01', 'days' => 21.0], $yearly['next_grant']);
        $this->assertSame(['carry_days' => 5.0, 'expire_days' => 16.0], $yearly['year_end'], 'of the 21 left on the last day, 5 carry over and 16 are lost');
        $this->assertCount(12, $yearly['series']);
        $this->assertSame(['2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12', '2027-01', '2027-02', '2027-03'], array_column($yearly['series'], 'month'));
        $this->assertSame([21.0, 21.0, 21.0, 21.0, 21.0, 21.0, 21.0, 21.0, 21.0, 21.0, 21.0, 5.0], array_column($yearly['series'], 'balance'), 'the last month shows the year-end rule: only 5 carry over');

        // monthly 2 up to 24: six months of 2 by 15 Sep (Apr to Sep), then 2 more on the 1st of each month until the ceiling of 24 is reached in March
        $this->assertSame(12.0, $monthly['entitlement_to_date']);
        $this->assertSame(12.0, $monthly['balance']);
        $this->assertSame(['date' => '2026-10-01', 'days' => 2.0], $monthly['next_grant']);
        $this->assertSame(['carry_days' => 24.0, 'expire_days' => 0.0], $monthly['year_end']);
        $this->assertSame([2.0, 4.0, 6.0, 8.0, 10.0, 12.0, 14.0, 16.0, 18.0, 20.0, 22.0, 24.0], array_column($monthly['series'], 'balance'));

        // an unpaid leave type that gives no days
        $this->assertSame(0.0, $unpaid['balance']);
        $this->assertNull($unpaid['next_grant']);
        $this->assertSame(['carry_days' => 0.0, 'expire_days' => 0.0], $unpaid['year_end']);
    }

    public function test_a_wait_for_new_joiners_does_not_empty_the_typical_example(): void
    {
        $payload = $this->area->normalise(self::T, ['cycle_start_month' => 4, 'leave_types' => ['1' => $this->yearlyRules(['eligibility_after_months' => 6])]]);

        $typical = $this->area->preview(self::T, $payload, ['user_id' => null, 'as_of' => '2026-09-15']);

        $this->assertSame(21.0, $typical['leave_types'][0]['balance'], 'the typical person has already served the 6 months');

        DB::table('tbluser')->insert(['id' => 104, 'sub_institute_id' => self::T, 'first_name' => 'New', 'last_name' => 'Joiner', 'joined_date' => '2026-08-01']);
        $joiner = $this->area->preview(self::T, $payload, ['user_id' => 104, 'as_of' => '2026-09-15']);

        $this->assertSame(0.0, $joiner['leave_types'][0]['balance'], 'a real person who joined last month is still waiting');
    }

    public function test_the_preview_is_the_engines_own_answer(): void
    {
        $payload = $this->previewPayload();
        $p = (new LeavePreview())->forPerson(self::T, $payload, ['user_id' => null, 'as_of' => '2026-09-15']);

        $r = LeaveAccrual::compute(AccrualPolicy::fromRules($payload['leave_types']['1']), '2026-04-01', null, [], '2026-09-15', 4);

        $this->assertSame(round($r['entitlement_to_date'] / 100, 2), $p['leave_types'][0]['entitlement_to_date']);
        $this->assertSame(round($r['balance'] / 100, 2), $p['leave_types'][0]['balance']);
    }

    public function test_the_preview_follows_the_organisations_leave_year(): void
    {
        $payload = $this->area->normalise(self::T, ['cycle_start_month' => 1, 'leave_types' => ['1' => $this->yearlyRules()]]);

        $p = $this->area->preview(self::T, $payload, ['user_id' => null, 'as_of' => '2026-09-15']);

        $this->assertSame(['start' => '2026-01-01', 'end' => '2026-12-31'], $p['leave_year']);
        $this->assertSame(['2026-01', '2026-12'], [$p['leave_types'][0]['series'][0]['month'], $p['leave_types'][0]['series'][11]['month']]);
        $this->assertSame(21.0, $p['leave_types'][0]['balance'], 'expire mode: only this year\'s 21');
        $this->assertSame(['date' => '2027-01-01', 'days' => 21.0], $p['leave_types'][0]['next_grant']);
    }

    public function test_a_leave_type_without_a_name_in_the_table_still_previews(): void
    {
        $payload = ['cycle_start_month' => 4, 'leave_types' => ['77' => $this->cleanOf($this->yearlyRules())]];

        $p = (new LeavePreview())->forPerson(self::T, $payload, ['user_id' => null, 'as_of' => '2026-09-15']);

        $this->assertSame('Leave type 77', $p['leave_types'][0]['name']);
    }

    public function test_the_preview_of_a_named_person_uses_their_joining_date_and_their_leave(): void
    {
        DB::table('tbluser')->insert(['id' => 100, 'sub_institute_id' => self::T, 'first_name' => 'Asha', 'last_name' => 'Patel', 'joined_date' => '2025-04-01']);
        foreach ([
            // counted: approved and pending, Casual Leave (1), not deleted
            [self::T, 100, 1, '2026-06-10', '2026-06-11', 2.0, 'approved', null],
            [self::T, 100, 1, '2026-08-20', '2026-08-20', 1.5, 'pending', null],
            // not counted: rejected, the unpaid part of a split, deleted, another organisation's row, another person
            [self::T, 100, 1, '2026-05-05', '2026-05-05', 9.0, 'rejected', null],
            [self::T, 100, 1, '2026-05-06', '2026-05-06', 3.0, 'approved_lwp', null],
            [self::T, 100, 1, '2026-05-07', '2026-05-07', 4.0, 'approved', '2026-05-08 00:00:00'],
            [11, 100, 1, '2026-05-09', '2026-05-09', 6.0, 'approved', null],
            [self::T, 101, 1, '2026-05-10', '2026-05-10', 7.0, 'approved', null],
            // Earned Leave (2), no stored cost: its three calendar days
            [self::T, 100, 2, '2026-07-01', '2026-07-03', null, 'approved', null],
        ] as [$tenant, $user, $type, $from, $to, $days, $status, $deleted]) {
            DB::table('hrms_emp_leaves')->insert(['sub_institute_id' => $tenant, 'user_id' => $user, 'leave_type_id' => $type, 'from_date' => $from, 'to_date' => $to, 'chargeable_days' => $days, 'status' => $status, 'deleted_at' => $deleted]);
        }

        $p = $this->area->preview(self::T, $this->previewPayload(), ['user_id' => 100, 'as_of' => '2026-09-15']);

        $this->assertSame(['id' => 100, 'name' => 'Asha Patel', 'joined' => '2025-04-01'], $p['person']);
        $this->assertFalse($p['typical']);

        [$yearly, $monthly] = $p['leave_types'];
        $this->assertSame(21.0, $yearly['entitlement_to_date']);
        $this->assertSame(3.5, $yearly['used'], '2.0 approved + 1.5 pending; nothing from rejected, unpaid, deleted, other organisation or other person');
        $this->assertSame(22.5, $yearly['balance'], '5 carried in + 21 - 3.5');
        $this->assertSame(['carry_days' => 5.0, 'expire_days' => 17.5], $yearly['year_end']);
        $this->assertSame([26.0, 26.0, 24.0, 24.0, 22.5, 22.5, 22.5, 22.5, 22.5, 22.5, 22.5, 5.0], array_column($yearly['series'], 'balance'));

        // monthly, ceiling 24: 3 days taken on 1 July, then the 1 Aug and 1 Sep grants fill the balance back up to the ceiling (2, then only 1)
        $this->assertSame(3.0, $monthly['used']);
        $this->assertSame(3.0, $monthly['entitlement_to_date']);
        $this->assertSame(24.0, $monthly['balance']);
    }

    public function test_a_person_with_no_joining_date_is_previewed_as_the_typical_person(): void
    {
        DB::table('tbluser')->insert(['id' => 101, 'sub_institute_id' => self::T, 'first_name' => 'Ravi', 'last_name' => '', 'joined_date' => '0000-00-00']);
        DB::table('tbluser')->insert(['id' => 102, 'sub_institute_id' => self::T, 'first_name' => 'Meera', 'last_name' => 'Shah', 'joined_date' => null]);

        $typical = $this->area->preview(self::T, $this->previewPayload(), ['user_id' => null, 'as_of' => '2026-09-15']);
        foreach ([101 => 'Ravi', 102 => 'Meera Shah'] as $id => $name) {
            $p = $this->area->preview(self::T, $this->previewPayload(), ['user_id' => $id, 'as_of' => '2026-09-15']);

            $this->assertSame(['id' => $id, 'name' => $name, 'joined' => null], $p['person'], 'the joining date is shown as unknown');
            $this->assertFalse($p['typical']);
            $this->assertSame($typical['leave_types'], $p['leave_types'], 'the numbers are the typical person\'s');
        }
    }

    public function test_leave_taken_before_the_joining_date_is_charged_on_the_joining_date(): void
    {
        DB::table('tbluser')->insert(['id' => 103, 'sub_institute_id' => self::T, 'first_name' => 'Dev', 'last_name' => 'Rao', 'joined_date' => '2026-06-01']);
        DB::table('hrms_emp_leaves')->insert(['sub_institute_id' => self::T, 'user_id' => 103, 'leave_type_id' => 1, 'from_date' => '2026-05-20', 'to_date' => '2026-05-20', 'chargeable_days' => 1.0, 'status' => 'approved']);

        $p = $this->area->preview(self::T, $this->previewPayload(), ['user_id' => 103, 'as_of' => '2026-09-15']);

        $this->assertSame(1.0, $p['leave_types'][0]['used']);
    }

    public function test_a_person_of_another_organisation_is_not_found(): void
    {
        DB::table('tbluser')->insert(['id' => 200, 'sub_institute_id' => 11, 'first_name' => 'Other', 'last_name' => 'Org', 'joined_date' => '2025-04-01']);

        foreach ([200, 999] as $userId) {
            try {
                $this->area->preview(self::T, $this->previewPayload(), ['user_id' => $userId, 'as_of' => '2026-09-15']);
                $this->fail("user $userId was previewed");
            } catch (PolicyException $e) {
                $this->assertSame('not_found', $e->reason);
                $this->assertSame(404, $e->status);
            }
        }
    }

    public function test_a_preview_needs_a_real_date(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->area->preview(self::T, $this->previewPayload(), ['user_id' => null, 'as_of' => 'today']);
    }

    public function test_a_preview_of_no_leave_types_has_no_rows(): void
    {
        $p = $this->area->preview(self::T, ['cycle_start_month' => 4, 'leave_types' => []], ['user_id' => null, 'as_of' => '2026-09-15']);

        $this->assertSame([], $p['leave_types']);
        $this->assertTrue($p['typical']);
    }
}
