<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\ProbationNoticeArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The area "Probation and notice": what it is, how a payload is cleaned and checked (`{probation_months: null|1..24, notice_days: 0..365}`, nothing else), how it is said in plain
 * sentences, and the preview, whose dates are worked out by hand here. Organisation 10 has people 1 (Ravi Shah) and 2 (Meera Joshi); person 3 belongs to organisation 11.
 */
class ProbationNoticeAreaTest extends TestCase
{
    private const T = 10;

    private ProbationNoticeArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = new ProbationNoticeArea();
    }

    private function people(): void
    {
        Schema::create('tbluser', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
        });
        DB::table('tbluser')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'first_name' => 'Ravi', 'last_name' => 'Shah'],
            ['id' => 2, 'sub_institute_id' => self::T, 'first_name' => 'Meera', 'last_name' => 'Joshi'],
            ['id' => 3, 'sub_institute_id' => 11, 'first_name' => 'Other', 'last_name' => 'Person'],
        ]);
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

    public function test_it_is_the_talent_area_probation_and_notice_for_every_level_and_has_no_on_off(): void
    {
        $this->assertSame('people.probation_notice', $this->area->key());
        $this->assertSame('talent', $this->area->module());
        $this->assertSame('Probation and notice', $this->area->title());
        $this->assertSame('How long a new joiner\'s probation lasts and how much notice someone gives when they leave.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION, Scope::DEPARTMENT, Scope::GRADE, Scope::CATEGORY, Scope::EMPLOYEE], $this->area->scopes(), 'the grade level was added on 24 Dec 2026 (the owner\'s answer): before it the list was organisation, department, category, employee');
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame([], $this->area->presets(), 'no default and no example: an organisation writes its own');
    }

    public function test_it_has_exactly_two_settings_each_with_a_reader_that_exists_so_the_area_is_whole(): void
    {
        $settings = [];
        foreach ($this->area->settings() as $setting) {
            $settings[$setting->key] = $setting;
        }

        $this->assertSame(['probation_months', 'notice_days'], array_keys($settings));
        $this->assertSame('Months of probation for a new joiner', $settings['probation_months']->label);
        $this->assertSame('Days of notice', $settings['notice_days']->label);
        $this->assertSame([1, 24, null], [$settings['probation_months']->min, $settings['probation_months']->max, $settings['probation_months']->default]);
        $this->assertSame([0, 365, 30], [$settings['notice_days']->min, $settings['notice_days']->max, $settings['notice_days']->default]);
        $this->assertSame('Leave empty if HR types the dates.', $settings['probation_months']->help);

        $this->assertSame([], $this->area->missingReaders(), 'every reader the settings name exists');
        $this->assertArrayHasKey('people.probation_notice', app(AreaRegistry::class)->visible(), 'the area is in the shipped list and shown');
        $this->assertSame('talent', app(AreaRegistry::class)->find('people.probation_notice')?->module());
    }

    // ── normalise ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_valid_payload_is_stored_as_whole_numbers(): void
    {
        $this->assertSame(['probation_months' => 6, 'notice_days' => 30], $this->area->normalise(self::T, ['probation_months' => 6, 'notice_days' => 30]));
        $this->assertSame(['probation_months' => 6, 'notice_days' => 45], $this->area->normalise(self::T, ['probation_months' => ' 6 ', 'notice_days' => '45']), 'typed-in text is read');
        $this->assertSame(['probation_months' => 24, 'notice_days' => 365], $this->area->normalise(self::T, ['probation_months' => 24.0, 'notice_days' => 365]));
        $this->assertSame(['probation_months' => 1, 'notice_days' => 0], $this->area->normalise(self::T, ['probation_months' => 1, 'notice_days' => 0]), 'no notice at all is allowed');
    }

    /** @return array<string, array{0: mixed}> */
    public static function emptyProbationBoxes(): array
    {
        return ['null' => [null], 'empty text' => [''], 'spaces' => ['   ']];
    }

    #[DataProvider('emptyProbationBoxes')]
    public function test_an_empty_probation_box_means_no_length_and_is_stored_as_null(mixed $empty): void
    {
        $this->assertSame(['probation_months' => null, 'notice_days' => 30], $this->area->normalise(self::T, ['probation_months' => $empty, 'notice_days' => 30]));
        $this->assertSame(['probation_months' => null, 'notice_days' => 30], $this->area->normalise(self::T, ['notice_days' => 30]), 'the key left out is the same');
    }

    /** @return array<string, array{0: mixed}> */
    public static function badMonths(): array
    {
        return ['zero' => [0], 'too long' => [25], 'negative' => [-3], 'a fraction' => [2.5], 'text' => ['six'], 'text fraction' => ['2.5'], 'true' => [true], 'false' => [false], 'a list' => [[6]]];
    }

    #[DataProvider('badMonths')]
    public function test_a_probation_length_that_is_not_a_whole_number_of_months_from_1_to_24_is_refused_next_to_its_box(mixed $months): void
    {
        $fields = $this->refused(['probation_months' => $months, 'notice_days' => 30]);

        $this->assertSame(['probation_months'], array_keys($fields));
        $this->assertSame('Enter a whole number of months from 1 to 24, or leave it empty if HR types the dates.', $fields['probation_months']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function badDays(): array
    {
        return ['missing' => [null], 'empty text' => [''], 'negative' => [-1], 'too long' => [366], 'a fraction' => [2.5], 'text' => ['a month'], 'true' => [true]];
    }

    #[DataProvider('badDays')]
    public function test_the_days_of_notice_must_be_a_whole_number_from_0_to_365(mixed $days): void
    {
        $fields = $this->refused(['probation_months' => 6, 'notice_days' => $days]);

        $this->assertSame(['notice_days'], array_keys($fields));
        $this->assertSame('Enter the days of notice, a whole number from 0 to 365.', $fields['notice_days']);
    }

    public function test_the_days_of_notice_cannot_be_left_out_altogether(): void
    {
        $this->assertSame(['notice_days'], array_keys($this->refused(['probation_months' => 6])));
        $this->assertSame(['notice_days'], array_keys($this->refused([])));
    }

    public function test_a_setting_that_does_not_exist_is_refused_and_every_wrong_field_is_named_at_once(): void
    {
        $fields = $this->refused(['probation_months' => 99, 'notice_days' => 999, 'bonus' => 1, 'cycle_start_month' => 4]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['bonus', 'cycle_start_month', 'notice_days', 'probation_months'], $named);
        $this->assertSame('This is not a setting of probation and notice.', $fields['bonus']);
        $this->assertSame('This is not a setting of probation and notice.', $fields['cycle_start_month']);
    }

    public function test_none_of_the_messages_uses_a_makers_word(): void
    {
        $all = $this->refused(['probation_months' => 99, 'notice_days' => 999, 'bonus' => 1]);
        foreach ($all as $message) {
            $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|null|json/i', $message);
        }
    }

    // ── words ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: ?int, 1: int, 2: string, 3: string}> */
    public static function sayings(): array
    {
        return [
            'six months, thirty days' => [6, 30, 'New joiners are on probation for 6 months.', 'Notice period: 30 days.'],
            'one month, one day' => [1, 1, 'New joiners are on probation for 1 month.', 'Notice period: 1 day.'],
            'no probation length' => [null, 30, 'No probation length is set: HR types the dates.', 'Notice period: 30 days.'],
            'no notice' => [24, 0, 'New joiners are on probation for 24 months.', 'No notice period: the last working day is the day notice is given.'],
        ];
    }

    #[DataProvider('sayings')]
    public function test_the_policy_is_said_in_two_plain_sentences(?int $months, int $days, string $probation, string $notice): void
    {
        $sentences = $this->area->sentences(self::T, ['probation_months' => $months, 'notice_days' => $days]);

        $this->assertSame(['probation', 'notice'], array_column($sentences, 'key'));
        $this->assertSame(['Probation', 'Leaving'], array_column($sentences, 'label'));
        $this->assertSame([$probation, $notice], array_column($sentences, 'sentence'));
        $this->assertSame([$probation, $notice], array_column($sentences, 'short'), 'each is one sentence, so the short form is the whole');
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_typical_joiner_joins_on_the_first_of_next_month_and_a_typical_leaver_gives_notice_today(): void
    {
        // today 20 Dec 2026: a joiner on 1 Jan 2027 with 6 months is on probation until 30 Jun 2027; notice given today with 30 days ends 19 Jan 2027
        $preview = $this->area->preview(self::T, ['probation_months' => 6, 'notice_days' => 30], ['user_id' => null, 'as_of' => '2026-12-20']);

        $this->assertSame([
            'as_of' => '2026-12-20',
            'typical' => true,
            'person' => null,
            'probation' => ['months' => 6, 'joining' => '2027-01-01', 'ends' => '2027-06-30'],
            'notice' => ['days' => 30, 'notice_date' => '2026-12-20', 'last_working_day' => '2027-01-19'],
            'lines' => [
                'probation' => 'Someone who joins on 1 Jan 2027 is on probation until 30 Jun 2027.',
                'notice' => 'Someone who gives notice on 20 Dec 2026 leaves on 19 Jan 2027.',
            ],
        ], $preview);
    }

    public function test_the_example_in_the_plain_words_of_the_brief(): void
    {
        // 1 Mar 2027 with 60 days of notice is 30 Apr 2027; the joiner is the first of the next month, 1 Apr 2027, with 3 months: 30 Jun 2027
        $preview = $this->area->preview(self::T, ['probation_months' => 3, 'notice_days' => 60], ['as_of' => '2027-03-01']);

        $this->assertSame('2027-04-01', $preview['probation']['joining']);
        $this->assertSame('2027-06-30', $preview['probation']['ends']);
        $this->assertSame('Someone who gives notice on 1 Mar 2027 leaves on 30 Apr 2027.', $preview['lines']['notice']);
        $this->assertSame('Someone who joins on 1 Apr 2027 is on probation until 30 Jun 2027.', $preview['lines']['probation']);
    }

    /** @return array<string, array{0: string, 1: string}> as_of => the first of next month */
    public static function firstsOfNextMonth(): array
    {
        return [
            'mid month' => ['2027-01-15', '2027-02-01'],
            'the last day of a month' => ['2027-01-31', '2027-02-01'],
            'the first day of a month' => ['2027-02-01', '2027-03-01'],
            'December crosses the year' => ['2027-12-31', '2028-01-01'],
            'the leap day' => ['2028-02-29', '2028-03-01'],
        ];
    }

    #[DataProvider('firstsOfNextMonth')]
    public function test_a_typical_joiner_always_joins_on_the_first_of_the_next_month(string $asOf, string $joining): void
    {
        $this->assertSame($joining, $this->area->preview(self::T, ['probation_months' => 1, 'notice_days' => 0], ['as_of' => $asOf])['probation']['joining']);
    }

    public function test_with_no_probation_length_the_preview_says_that_nothing_is_filled_in(): void
    {
        $preview = $this->area->preview(self::T, ['probation_months' => null, 'notice_days' => 30], ['as_of' => '2027-01-15']);

        $this->assertSame(['months' => null, 'joining' => '2027-02-01', 'ends' => null], $preview['probation']);
        $this->assertSame('Someone who joins on 1 Feb 2027 has no probation dates filled in: HR types them.', $preview['lines']['probation']);
    }

    public function test_with_no_notice_the_person_leaves_the_day_they_give_it(): void
    {
        $preview = $this->area->preview(self::T, ['probation_months' => 6, 'notice_days' => 0], ['as_of' => '2027-03-10']);

        $this->assertSame(['days' => 0, 'notice_date' => '2027-03-10', 'last_working_day' => '2027-03-10'], $preview['notice']);
        $this->assertSame('Someone who gives notice on 10 Mar 2027 leaves the same day.', $preview['lines']['notice']);
    }

    public function test_a_month_end_notice_is_worked_through_a_short_february(): void
    {
        // 31 Jan 2027 + 30 days: 28 more days to 28 Feb, 2 more: 2 Mar
        $this->assertSame('2027-03-02', $this->area->preview(self::T, ['probation_months' => null, 'notice_days' => 30], ['as_of' => '2027-01-31'])['notice']['last_working_day']);
        // a joiner on 1 Mar 2027 with 12 months: 28 Feb 2028 would be wrong, 2028 is a leap year: 29 Feb
        $this->assertSame('2028-02-29', $this->area->preview(self::T, ['probation_months' => 12, 'notice_days' => 1], ['as_of' => '2027-02-10'])['probation']['ends']);
    }

    public function test_a_named_person_is_named_and_a_person_of_another_organisation_is_not_found(): void
    {
        $this->people();
        $payload = ['probation_months' => 6, 'notice_days' => 30];

        $named = $this->area->preview(self::T, $payload, ['user_id' => 1, 'as_of' => '2026-12-20']);
        $this->assertFalse($named['typical']);
        $this->assertSame(['id' => 1, 'name' => 'Ravi Shah'], $named['person']);
        $this->assertSame('2027-06-30', $named['probation']['ends'], 'the same numbers as the typical person: they come from the policy being looked at');

        $foreign = $this->area->preview(self::T, $payload, ['user_id' => 3, 'as_of' => '2026-12-20']);
        $this->assertTrue($foreign['typical']);
        $this->assertNull($foreign['person'], 'another organisation\'s person is never named');
    }

    public function test_a_preview_with_no_day_uses_the_organisations_today(): void
    {
        $preview = $this->area->preview(self::T, ['probation_months' => 6, 'notice_days' => 30], []);

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $preview['as_of']);
        $this->assertSame($preview['as_of'], $preview['notice']['notice_date']);
    }

    // ── pickers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_applies_to_lists_are_the_organisations_departments_and_categories_only(): void
    {
        Schema::create('hrms_departments', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('department');
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('hrms_departments')->insert([
            ['id' => 1, 'department' => 'Sales', 'status' => 1, 'sub_institute_id' => self::T, 'deleted_at' => null],
            ['id' => 2, 'department' => 'Accounts', 'status' => 1, 'sub_institute_id' => self::T, 'deleted_at' => null],
            ['id' => 3, 'department' => 'Switched off', 'status' => 0, 'sub_institute_id' => self::T, 'deleted_at' => null],
            ['id' => 4, 'department' => 'Deleted', 'status' => 1, 'sub_institute_id' => self::T, 'deleted_at' => '2026-01-01 00:00:00'],
            ['id' => 5, 'department' => 'Another organisation', 'status' => 1, 'sub_institute_id' => 11, 'deleted_at' => null],
        ]);

        $withoutField = $this->area->pickers(self::T);
        $this->assertSame([['id' => 2, 'name' => 'Accounts'], ['id' => 1, 'name' => 'Sales']], $withoutField['departments']);
        $this->assertFalse($withoutField['category_field']);
        $this->assertSame([], $withoutField['categories']);
        $this->assertSame([], $withoutField['months'], 'the leave form\'s lists are empty, so the screen\'s one shape holds');
        $this->assertSame([], $withoutField['leave_types']);

        Schema::create('tblcustom_fields', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('table_name');
            $t->string('field_name');
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblfields_data', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('field_id');
            $t->string('display_value');
            $t->string('display_text');
        });
        DB::table('tblcustom_fields')->insert(['id' => 7, 'table_name' => 'tbluser', 'field_name' => 'employee_category', 'status' => 1, 'sub_institute_id' => self::T]);
        DB::table('tblfields_data')->insert([
            ['field_id' => 7, 'display_value' => 'permanent', 'display_text' => 'Permanent'],
            ['field_id' => 7, 'display_value' => 'contract', 'display_text' => 'Contract'],
            ['field_id' => 8, 'display_value' => 'other', 'display_text' => 'Another field\'s answer'],
        ]);

        $withField = $this->area->pickers(self::T);
        $this->assertTrue($withField['category_field']);
        $this->assertSame([['value' => 'permanent', 'label' => 'Permanent'], ['value' => 'contract', 'label' => 'Contract']], $withField['categories']);
    }
}
