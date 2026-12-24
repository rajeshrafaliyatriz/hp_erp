<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Crm\Support\TicketSlaCalculator;
use App\Domain\Crm\Support\TicketSlaClock;
use App\Domain\MasterSetup\Areas\TaskPrioritySlaArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use App\Services\TaskManagement\TaskSla;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The area "Task priorities and deadlines": what it is, how a payload is cleaned and checked
 * (`{work_start, work_end, levels: {urgent|high|medium|low: {sla_hours}}}`, nothing else), how it is said in plain sentences, and the preview, whose dates are worked out by hand here.
 *
 * THE CALENDAR OF THE PREVIEW CASES. Organisation 10 works Monday to Friday and the Saturday as a half day (09:00 to 13:30), Sunday is off; department 5 has a holiday on Tue 5 Jan 2027 and
 * the whole organisation on Fri 8 Jan. Weekdays checked with a calendar function: Mon 4 Jan, Tue 5, Wed 6, Fri 8, Sat 9, Sun 10, Mon 11, Tue 12 January 2027. Person 1 (Ravi Shah) is in
 * department 5, person 2 (Meera Joshi) in none; person 3 belongs to organisation 11.
 */
class TaskPrioritySlaAreaTest extends TestCase
{
    private const T = 10;

    private TaskPrioritySlaArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = new TaskPrioritySlaArea();
    }

    private function world(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('FIND_IN_SET', fn ($needle, $list) => $list === null ? null : (($i = array_search((string) $needle, explode(',', (string) $list), true)) === false ? 0 : $i + 1), 2);

        Schema::create('tbluser', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
        });
        DB::table('tbluser')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'first_name' => 'Ravi', 'last_name' => 'Shah', 'department_id' => 5],
            ['id' => 2, 'sub_institute_id' => self::T, 'first_name' => 'Meera', 'last_name' => 'Joshi', 'department_id' => null],
            ['id' => 3, 'sub_institute_id' => 11, 'first_name' => 'Other', 'last_name' => 'Person', 'department_id' => 5],
        ]);
        Schema::create('hrms_weekdays', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('day', 50)->nullable();
            $t->string('day_type', 50)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_holidays', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('holiday_name', 191)->nullable();
            $t->string('department', 191)->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $day) {
            DB::table('hrms_weekdays')->insert(['sub_institute_id' => self::T, 'day' => $day, 'day_type' => 'full']);
        }
        DB::table('hrms_weekdays')->insert([['sub_institute_id' => self::T, 'day' => 'Saturday', 'day_type' => 'half'], ['sub_institute_id' => self::T, 'day' => 'Sunday', 'day_type' => 'weekend']]);
        DB::table('hrms_holidays')->insert([
            ['sub_institute_id' => self::T, 'holiday_name' => 'Sales day', 'department' => '5', 'from_date' => '2027-01-05', 'to_date' => '2027-01-05'],
            ['sub_institute_id' => self::T, 'holiday_name' => 'Everyone', 'department' => '', 'from_date' => '2027-01-08', 'to_date' => '2027-01-08'],
        ]);
    }

    /**
     * @param  array<string, ?int>  $hours  level => working hours
     * @return array<string, mixed>
     */
    private function payload(array $hours, string $start = '09:00', string $end = '18:00'): array
    {
        $levels = [];
        foreach ($hours as $level => $n) {
            $levels[$level] = ['sla_hours' => $n];
        }

        return ['work_start' => $start, 'work_end' => $end, 'levels' => $levels];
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

    public function test_it_is_the_task_area_for_every_level_and_has_no_on_off(): void
    {
        $this->assertSame('task.priority_sla', $this->area->key());
        $this->assertSame('task', $this->area->module());
        $this->assertSame('Task priorities and deadlines', $this->area->title());
        $this->assertSame('How fast each priority is meant to be done, counted in working hours.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION, Scope::DEPARTMENT, Scope::CATEGORY, Scope::EMPLOYEE], $this->area->scopes());
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame([], $this->area->presets(), 'no example and no default: an organisation writes its own');
    }

    public function test_it_has_its_settings_each_with_a_reader_that_exists_so_the_area_is_whole(): void
    {
        $settings = [];
        foreach ($this->area->settings() as $setting) {
            $settings[$setting->key] = $setting;
            $this->assertNotSame([], $setting->readers, $setting->key . ' names a reader');
        }

        // CHANGED ON PURPOSE (Track 20, the words of the four levels; this was the seven settings): the six of the first slice, in the order they always had, the support ticket switch,
        // and the four words of the levels after them
        $this->assertSame(
            ['work_start', 'work_end', 'levels.urgent.sla_hours', 'levels.high.sla_hours', 'levels.medium.sla_hours', 'levels.low.sla_hours', 'tickets_working_hours', 'levels.urgent.label', 'levels.high.label', 'levels.medium.label', 'levels.low.label'],
            array_keys($settings),
        );
        $this->assertSame(['Opening time', 'Closing time'], [$settings['work_start']->label, $settings['work_end']->label]);
        $this->assertSame(['09:00', '18:00'], [$settings['work_start']->default, $settings['work_end']->default]);
        $this->assertSame('Working hours to finish an Urgent task', $settings['levels.urgent.sla_hours']->label);
        $this->assertSame('Working hours to finish a High task', $settings['levels.high.sla_hours']->label);
        $this->assertSame('Working hours to finish a Medium task', $settings['levels.medium.sla_hours']->label);
        $this->assertSame('Working hours to finish a Low task', $settings['levels.low.sla_hours']->label);
        $this->assertSame([1, 720, null], [$settings['levels.urgent.sla_hours']->min, $settings['levels.urgent.sla_hours']->max, $settings['levels.urgent.sla_hours']->default], 'no hours until the organisation writes them');
        $this->assertSame('Leave empty for no automatic due time.', $settings['levels.low.sla_hours']->help);

        $tickets = $settings['tickets_working_hours'];
        $this->assertSame(['Count support ticket response time in working hours only', 'flag', false, null], [$tickets->label, $tickets->type, $tickets->default, $tickets->unit], 'off until the organisation says yes');
        $this->assertSame('Weekly offs and holidays are skipped, as for tasks. It covers the reply time and the finish time.', $tickets->help);
        foreach (['App\Domain\Crm\Support\TicketSlaCalculator::forTicket', 'App\Domain\Crm\Support\TicketSlaEscalator::escalateOverdue', 'App\Services\TaskManagement\TaskSla::ticketClockFor'] as $reader) {
            $this->assertContains($reader, $tickets->readers, 'the ticket switch names ' . $reader);
        }

        $this->assertSame([], $this->area->missingReaders(), 'every reader the settings name exists');
    }

    public function test_every_level_names_the_two_task_screens_that_make_a_task_as_readers(): void
    {
        $named = [];
        foreach ($this->area->settings() as $setting) {
            foreach ($setting->readers as $reader) {
                $named[$reader] = ($named[$reader] ?? 0) + 1;
            }
        }

        $this->assertSame(6, $named['App\Http\Controllers\Api\TaskManagement\LegacyTaskController::store'], 'the Create Task modal\'s route reads every setting');
        $this->assertSame(6, $named['App\Http\Controllers\Api\TaskManagement\MyTasksController::quickAdd'], 'the quick add of My Tasks and the calendar reads every setting');
        $this->assertSame(6, $named['App\Services\TaskManagement\TaskSla::applyDefault']);
        // CHANGED ON PURPOSE (Track 20): these two also show the words of the four levels (`label`), so each is named by the four word settings as well (was 6 and 4)
        $this->assertSame(10, $named['App\Http\Controllers\Api\TaskManagement\SlaDefaultController::show'], 'the read the Create Task modal pre-fills the due date from: six settings of the clock and the four words');
        $this->assertSame(8, $named['App\Services\TaskManagement\TaskOptionSetService::priorities'], 'the priority lists show the hours of each level and its word');
    }

    public function test_the_area_is_in_the_shipped_list_and_shown(): void
    {
        $this->assertContains(TaskPrioritySlaArea::class, config('master_setup.areas'), 'config/master_setup.php lists the class');
        $this->assertArrayHasKey('task.priority_sla', app(AreaRegistry::class)->visible());
        $this->assertSame('task', app(AreaRegistry::class)->find('task.priority_sla')?->module());
    }

    // ── normalise ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_valid_payload_is_stored_with_all_four_levels_in_the_order_urgent_high_medium_low(): void
    {
        $clean = $this->area->normalise(self::T, ['work_start' => '10:00', 'work_end' => '19:00', 'levels' => ['low' => ['sla_hours' => 72], 'urgent' => ['sla_hours' => 4], 'medium' => ['sla_hours' => 24]]]);

        $this->assertSame(
            ['work_start' => '10:00', 'work_end' => '19:00', 'levels' => ['urgent' => ['sla_hours' => 4], 'high' => ['sla_hours' => null], 'medium' => ['sla_hours' => 24], 'low' => ['sla_hours' => 72]]],
            $clean,
            'a level left out has no clock; the order is the fixed one whatever order it came in',
        );
        $this->assertSame('{"work_start":"10:00","work_end":"19:00","levels":{"urgent":{"sla_hours":4},"high":{"sla_hours":null},"medium":{"sla_hours":24},"low":{"sla_hours":72}}}', json_encode($clean));
    }

    public function test_typed_in_text_is_read_and_the_ends_of_the_ranges_are_allowed(): void
    {
        $clean = $this->area->normalise(self::T, ['work_start' => ' 06:00 ', 'work_end' => '22:00', 'levels' => ['urgent' => ['sla_hours' => ' 1 '], 'high' => ['sla_hours' => '720'], 'medium' => ['sla_hours' => 24.0], 'low' => ['sla_hours' => 720]]]);

        $this->assertSame(['06:00', '22:00'], [$clean['work_start'], $clean['work_end']], 'exactly 16 hours is allowed');
        $this->assertSame([1, 720, 24, 720], array_column($clean['levels'], 'sla_hours'));
        $this->assertSame('09:00', $this->area->normalise(self::T, ['work_start' => '09:00', 'work_end' => '10:00'])['work_start']);
        $this->assertSame('10:00', $this->area->normalise(self::T, ['work_start' => '09:00', 'work_end' => '10:00'])['work_end'], 'exactly 1 hour is allowed');
    }

    /** @return array<string, array{0: mixed}> */
    public static function emptyBoxes(): array
    {
        return ['null' => [null], 'empty text' => [''], 'spaces' => ['   ']];
    }

    #[DataProvider('emptyBoxes')]
    public function test_an_empty_hours_box_means_no_automatic_due_time_and_is_stored_as_null(mixed $empty): void
    {
        $clean = $this->area->normalise(self::T, ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => ['urgent' => ['sla_hours' => $empty]]]);

        $this->assertSame(['urgent' => null, 'high' => null, 'medium' => null, 'low' => null], array_map(fn ($l) => $l['sla_hours'], $clean['levels']));
        $this->assertSame(
            ['urgent' => null, 'high' => null, 'medium' => null, 'low' => null],
            array_map(fn ($l) => $l['sla_hours'], $this->area->normalise(self::T, ['work_start' => '09:00', 'work_end' => '18:00'])['levels']),
            'no levels at all is the same: nothing is filled in',
        );
    }

    /** @return array<string, array{0: mixed}> */
    public static function badHours(): array
    {
        return ['zero' => [0], 'too long' => [721], 'negative' => [-3], 'a fraction' => [2.5], 'text' => ['four'], 'text fraction' => ['2.5'], 'true' => [true], 'false' => [false], 'a list' => [[4]]];
    }

    #[DataProvider('badHours')]
    public function test_hours_that_are_not_a_whole_number_from_1_to_720_are_refused_next_to_their_own_box(mixed $hours): void
    {
        $fields = $this->refused(['work_start' => '09:00', 'work_end' => '18:00', 'levels' => ['urgent' => ['sla_hours' => 4], 'high' => ['sla_hours' => $hours]]]);

        $this->assertSame(['levels.high.sla_hours'], array_keys($fields));
        $this->assertSame('Enter a whole number of working hours from 1 to 720, or leave it empty for no automatic due time.', $fields['levels.high.sla_hours']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function badOpeningTimes(): array
    {
        return ['missing' => [null], 'empty' => [''], 'no zero' => ['9:00'], 'seconds' => ['09:00:00'], 'minute 60' => ['09:60'], 'hour 24' => ['24:00'], 'words' => ['nine'], 'a number' => [900], 'a list' => [['09:00']]];
    }

    #[DataProvider('badOpeningTimes')]
    public function test_an_opening_time_that_is_not_hours_and_minutes_is_refused_next_to_its_box(mixed $start): void
    {
        $fields = $this->refused(['work_start' => $start, 'work_end' => '18:00']);

        $this->assertSame(['work_start'], array_keys($fields));
        $this->assertSame('Enter the opening time as hours and minutes, like 09:00.', $fields['work_start']);
    }

    public function test_a_closing_time_that_is_not_hours_and_minutes_is_refused_next_to_its_box(): void
    {
        $fields = $this->refused(['work_start' => '09:00', 'work_end' => '6pm']);

        $this->assertSame(['work_end'], array_keys($fields));
        $this->assertSame('Enter the closing time as hours and minutes, like 18:00.', $fields['work_end']);
        $this->assertSame(['work_start', 'work_end'], array_keys($this->refused([])), 'both times must be given');
    }

    public function test_the_working_day_is_at_least_one_hour_and_at_most_sixteen_and_the_message_sits_next_to_the_closing_time(): void
    {
        foreach ([['09:00', '09:59'], ['09:00', '09:00'], ['18:00', '09:00']] as [$start, $end]) {
            $fields = $this->refused(['work_start' => $start, 'work_end' => $end]);
            $this->assertSame(['work_end'], array_keys($fields), "$start to $end");
            $this->assertSame('The closing time must be at least 1 hour after the opening time.', $fields['work_end']);
        }

        $fields = $this->refused(['work_start' => '06:00', 'work_end' => '22:01']);
        $this->assertSame(['work_end'], array_keys($fields));
        $this->assertSame('A working day can be at most 16 hours long: the closing time must be no more than 16 hours after the opening time.', $fields['work_end']);
    }

    public function test_a_setting_that_does_not_exist_is_refused_wherever_it_sits_and_every_wrong_field_is_named_at_once(): void
    {
        $fields = $this->refused([
            'work_start' => '99:00', 'work_end' => '18:00', 'bonus' => 1,
            'levels' => ['urgent' => ['sla_hours' => 0, 'colour' => 'red'], 'critical' => ['sla_hours' => 2], 'high' => 'soon'],
        ]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['bonus', 'levels.critical', 'levels.high', 'levels.urgent.colour', 'levels.urgent.sla_hours', 'work_start'], $named);
        $this->assertSame('This is not a setting of task priorities and deadlines.', $fields['bonus']);
        $this->assertSame('This is not a setting of task priorities and deadlines.', $fields['levels.critical'], 'a level that is not one of the four');
        $this->assertSame('This is not a setting of task priorities and deadlines.', $fields['levels.urgent.colour']);
        $this->assertSame('Give the working hours for this priority.', $fields['levels.high']);
    }

    public function test_levels_that_are_not_a_list_of_levels_are_refused(): void
    {
        $fields = $this->refused(['work_start' => '09:00', 'work_end' => '18:00', 'levels' => 'urgent: 4']);

        $this->assertSame(['levels'], array_keys($fields));
        $this->assertSame('Give the working hours for Urgent, High, Medium and Low.', $fields['levels']);
    }

    // ── the support ticket switch: normalise ─────────────────────────────────────────────────────────────────────────────────────

    public function test_the_ticket_switch_is_stored_only_when_it_is_yes_so_a_no_is_exactly_the_rule_there_always_was(): void
    {
        $base = $this->payload(['urgent' => 4, 'high' => 8]);

        $yes = $this->area->normalise(self::T, $base + ['tickets_working_hours' => true]);
        $this->assertSame(['work_start', 'work_end', 'levels', 'tickets_working_hours'], array_keys($yes), 'the switch comes after the levels');
        $this->assertTrue($yes['tickets_working_hours']);
        $this->assertSame('{"work_start":"09:00","work_end":"18:00","levels":{"urgent":{"sla_hours":4},"high":{"sla_hours":8},"medium":{"sla_hours":null},"low":{"sla_hours":null}},"tickets_working_hours":true}', json_encode($yes));

        $left = $this->area->normalise(self::T, $base);
        $no = $this->area->normalise(self::T, $base + ['tickets_working_hours' => false]);
        $this->assertSame($left, $no, 'a no and a switch that was never there are the same rule');
        $this->assertSame(['work_start', 'work_end', 'levels'], array_keys($no));
        $this->assertSame('{"work_start":"09:00","work_end":"18:00","levels":{"urgent":{"sla_hours":4},"high":{"sla_hours":8},"medium":{"sla_hours":null},"low":{"sla_hours":null}}}', json_encode($no), 'byte for byte what was stored before the switch existed');
    }

    /** @return array<string, array{0: mixed}> */
    public static function notYesOrNo(): array
    {
        return ['the word yes' => ['yes'], 'the word true' => ['true'], 'the text 1' => ['1'], 'the number 1' => [1], 'the number 0' => [0], 'nothing' => [null], 'empty text' => [''], 'a list' => [[true]]];
    }

    #[DataProvider('notYesOrNo')]
    public function test_a_switch_that_is_not_a_real_yes_or_no_is_refused_next_to_the_switch(mixed $given): void
    {
        $fields = $this->refused($this->payload(['urgent' => 4]) + ['tickets_working_hours' => $given]);

        $this->assertSame(['tickets_working_hours'], array_keys($fields));
        $this->assertSame('Choose yes or no.', $fields['tickets_working_hours']);
        $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|null|json|array|key\b/i', $fields['tickets_working_hours']);
    }

    public function test_the_switch_is_named_with_the_other_wrong_fields_at_once(): void
    {
        $fields = $this->refused(['work_start' => '9am', 'work_end' => '18:00', 'tickets_working_hours' => 'yes', 'bonus' => 1]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['bonus', 'tickets_working_hours', 'work_start'], $named);
    }

    public function test_none_of_the_messages_uses_a_makers_word(): void
    {
        $all = $this->refused(['work_start' => '9', 'work_end' => '6', 'bonus' => 1, 'levels' => ['urgent' => ['sla_hours' => 999, 'x' => 1], 'critical' => 1, 'high' => 'soon']]);
        $all += $this->refused(['work_start' => '06:00', 'work_end' => '22:30']);
        $all += $this->refused(['work_start' => '09:00', 'work_end' => '09:10', 'levels' => 'x']);

        foreach ($all as $message) {
            $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|null|json|array|key\b/i', $message, $message);
        }
    }

    // ── words ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_policy_is_said_in_plain_sentences_one_for_the_working_day_and_one_for_each_level(): void
    {
        $sentences = $this->area->sentences(self::T, $this->area->normalise(self::T, $this->payload(['urgent' => 4, 'high' => 1, 'medium' => 48, 'low' => null])));

        // the sentence about support tickets comes last, so each of the others keeps its place
        $this->assertSame(['work', 'urgent', 'high', 'medium', 'low', 'tickets'], array_column($sentences, 'key'));
        $this->assertSame(['Working hours', 'Urgent', 'High', 'Medium', 'Low', 'Support tickets'], array_column($sentences, 'label'));
        $this->assertSame([
            'Working hours are 09:00 to 18:00.',
            'An Urgent task is due 4 working hours after it is made.',
            'A High task is due 1 working hour after it is made.',
            'A Medium task is due 48 working hours after it is made.',
            'A Low task gets no automatic due time.',
            'Support tickets are timed round the clock.',
        ], array_column($sentences, 'sentence'));
        $this->assertSame(array_column($sentences, 'sentence'), array_column($sentences, 'short'), 'each is one sentence, so the short form is the whole');
    }

    public function test_an_old_or_half_written_payload_is_said_with_the_defaults_for_what_is_missing(): void
    {
        $sentences = $this->area->sentences(self::T, ['work_start' => '07:30']);

        $this->assertSame('Working hours are 07:30 to 18:00.', $sentences[0]['sentence']);
        $this->assertSame('A Low task gets no automatic due time.', $sentences[4]['sentence']);
        $this->assertSame('Working hours are 09:00 to 18:00.', $this->area->sentences(self::T, [])[0]['sentence']);
    }

    public function test_the_ticket_sentence_says_working_hours_or_the_round_the_clock_there_always_was(): void
    {
        $off = $this->area->sentences(self::T, $this->area->normalise(self::T, $this->payload(['urgent' => 4])));
        $on = $this->area->sentences(self::T, $this->area->normalise(self::T, $this->payload(['urgent' => 4]) + ['tickets_working_hours' => true]));

        $this->assertSame(['key' => 'tickets', 'label' => 'Support tickets', 'sentence' => 'Support tickets are timed round the clock.', 'short' => 'Support tickets are timed round the clock.'], $off[5]);
        $this->assertSame(['key' => 'tickets', 'label' => 'Support tickets', 'sentence' => 'Support tickets are timed in working hours.', 'short' => 'Support tickets are timed in working hours.'], $on[5]);
        $this->assertSame(array_slice($off, 0, 5), array_slice($on, 0, 5), 'the five sentences before it do not depend on it');

        $this->assertSame('Support tickets are timed round the clock.', $this->area->sentences(self::T, [])[5]['sentence'], 'a rule saved before the switch existed says round the clock');
        $this->assertSame('Support tickets are timed round the clock.', $this->area->sentences(self::T, ['tickets_working_hours' => 'yes'])[5]['sentence'], 'only a real yes counts, as for the reader');
        $this->assertSame('Support tickets are timed in working hours.', $this->area->sentences(self::T, ['tickets_working_hours' => true])[5]['sentence']);
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_example_of_the_brief_an_urgent_task_made_on_a_monday_afternoon(): void
    {
        $this->world();
        $preview = $this->area->preview(self::T, $this->payload(['urgent' => 4, 'high' => 8, 'medium' => null, 'low' => null]), ['user_id' => null, 'as_of' => '2027-01-04']);

        // as_of Mon 4 Jan, a working day: the task is made 2 hours before closing, 16:00 (the dates they are due on are worked out in the cases below)
        $this->assertSame('2027-01-04', $preview['as_of']);
        $this->assertTrue($preview['typical']);
        $this->assertNull($preview['person']);
        $this->assertSame(['start' => '09:00', 'end' => '18:00'], $preview['work']);
        $this->assertSame(['urgent', 'high'], array_column($preview['examples'], 'level'), 'only the levels that have hours get an example');
        $this->assertSame('2027-01-04 16:00', $preview['examples'][0]['made']);
        $this->assertSame(['Urgent', 4], [$preview['examples'][0]['name'], $preview['examples'][0]['sla_hours']]);
    }

    public function test_a_typical_task_has_no_department_so_every_holiday_of_the_organisation_counts_as_in_leave(): void
    {
        $this->world();
        $preview = $this->area->preview(self::T, $this->payload(['urgent' => 4]), ['as_of' => '2027-01-04']);

        // Mon 4 Jan 16:00 + 4 hours: Monday 2 hours; Tue 5 Jan is a holiday of department 5, which a person with no department meets too; Wed 6 Jan 09:00 + 2 hours
        $this->assertSame('2027-01-06 11:00', $preview['examples'][0]['due']);
        $this->assertSame('An Urgent task made on Mon 4 Jan at 4:00 PM is due on Wed 6 Jan at 11:00 AM.', $preview['lines']['urgent']);
    }

    public function test_a_named_person_is_worked_out_on_their_own_departments_calendar(): void
    {
        $this->world();
        $payload = $this->payload(['urgent' => 4, 'high' => 8, 'medium' => null, 'low' => null]);

        // person 2 is in no department: the same as the typical task above. Person 1 is in department 5, whose holiday is Tue 5 Jan: Mon 2 hours, Wed 6 Jan 09:00 + 2 hours
        $ravi = $this->area->preview(self::T, $payload, ['user_id' => 1, 'as_of' => '2027-01-04']);
        $this->assertFalse($ravi['typical']);
        $this->assertSame(['id' => 1, 'name' => 'Ravi Shah'], $ravi['person']);
        $this->assertSame('2027-01-06 11:00', $ravi['examples'][0]['due']);
        $this->assertSame('An Urgent task made on Mon 4 Jan at 4:00 PM is due on Wed 6 Jan at 11:00 AM.', $ravi['lines']['urgent']);
        // High 8 hours for department 5: Monday 2 hours, Wed 6 Jan 6 more hours: 09:00 + 6 hours = 15:00
        $this->assertSame('A High task made on Mon 4 Jan at 4:00 PM is due on Wed 6 Jan at 3:00 PM.', $ravi['lines']['high']);

        $meera = $this->area->preview(self::T, $payload, ['user_id' => 2, 'as_of' => '2027-01-04']);
        $this->assertSame(['id' => 2, 'name' => 'Meera Joshi'], $meera['person']);
    }

    public function test_the_brief_example_exactly_when_the_calendar_has_no_holiday_in_the_way(): void
    {
        $this->world();
        DB::table('hrms_holidays')->delete();

        $preview = $this->area->preview(self::T, $this->payload(['urgent' => 4, 'low' => null]), ['as_of' => '2027-01-04']);

        // Mon 4 Jan 16:00 + 4 hours: Monday 2 hours, Tue 5 Jan 09:00 + 2 hours
        $this->assertSame('An Urgent task made on Mon 4 Jan at 4:00 PM is due on Tue 5 Jan at 11:00 AM.', $preview['lines']['urgent']);
        $this->assertSame(['level' => 'urgent', 'name' => 'Urgent', 'sla_hours' => 4, 'made' => '2027-01-04 16:00', 'due' => '2027-01-05 11:00'], $preview['examples'][0]);
        $this->assertSame('Working hours are 09:00 to 18:00.', $preview['lines']['work']);
        $this->assertSame('A Low task gets no automatic due time.', $preview['lines']['low']);
        $this->assertSame(['work', 'urgent', 'high', 'medium', 'low', 'tickets'], array_keys($preview['lines']), 'one sentence for the working day, one for each level and one for support tickets');
    }

    public function test_the_example_is_made_on_the_first_working_day_on_or_after_the_day_asked_for(): void
    {
        $this->world();
        DB::table('hrms_holidays')->delete();
        $payload = $this->payload(['urgent' => 4]);

        // Sat 9 Jan: a half day, 09:00 to 13:30; made 2 hours before its close, 11:30: 2 hours of Saturday, Sunday off, Mon 11 Jan 09:00 + 2 hours
        $saturday = $this->area->preview(self::T, $payload, ['as_of' => '2027-01-09']);
        $this->assertSame(['2027-01-09 11:30', '2027-01-11 11:00'], [$saturday['examples'][0]['made'], $saturday['examples'][0]['due']]);
        $this->assertSame('An Urgent task made on Sat 9 Jan at 11:30 AM is due on Mon 11 Jan at 11:00 AM.', $saturday['lines']['urgent']);

        // Sun 10 Jan is off: the first working day is Mon 11 Jan, made 16:00, due Tue 12 Jan 11:00
        $sunday = $this->area->preview(self::T, $payload, ['as_of' => '2027-01-10']);
        $this->assertSame(['2027-01-11 16:00', '2027-01-12 11:00'], [$sunday['examples'][0]['made'], $sunday['examples'][0]['due']]);
        $this->assertSame('2027-01-10', $sunday['as_of'], 'the day asked for is kept as it is');
    }

    public function test_a_holiday_for_everyone_is_stepped_over_when_finding_the_day_the_example_is_made(): void
    {
        $this->world();

        // Fri 8 Jan is a holiday for the whole organisation: the first working day on or after it is Sat 9 Jan (the half day)
        $preview = $this->area->preview(self::T, $this->payload(['urgent' => 4]), ['as_of' => '2027-01-08']);
        $this->assertSame('2027-01-09 11:30', $preview['examples'][0]['made']);
    }

    public function test_other_working_hours_move_the_example(): void
    {
        $this->world();
        DB::table('hrms_holidays')->delete();

        // 10:00 to 16:00: made at 14:00 on Mon 4 Jan, 4 hours: 2 hours of Monday, Tue 5 Jan 10:00 + 2 hours
        $preview = $this->area->preview(self::T, $this->payload(['urgent' => 4], '10:00', '16:00'), ['as_of' => '2027-01-04']);
        $this->assertSame('An Urgent task made on Mon 4 Jan at 2:00 PM is due on Tue 5 Jan at 12:00 PM.', $preview['lines']['urgent']);
        $this->assertSame(['start' => '10:00', 'end' => '16:00'], $preview['work']);
    }

    public function test_with_no_hours_at_all_there_is_no_example_and_every_level_says_so(): void
    {
        $this->world();
        $preview = $this->area->preview(self::T, $this->payload([]), ['as_of' => '2027-01-04']);

        $this->assertSame([], $preview['examples']);
        $this->assertSame('An Urgent task gets no automatic due time.', $preview['lines']['urgent']);
        $this->assertSame('A High task gets no automatic due time.', $preview['lines']['high']);
    }

    public function test_a_calendar_with_no_working_day_says_so_instead_of_inventing_an_example(): void
    {
        $this->world();
        DB::table('hrms_weekdays')->update(['day_type' => 'weekend']);

        $preview = $this->area->preview(self::T, $this->payload(['urgent' => 4]), ['as_of' => '2027-01-04']);
        $this->assertSame([], $preview['examples']);
        $this->assertSame('No example can be shown for an Urgent task: the calendar has no working day in the next year.', $preview['lines']['urgent']);
    }

    public function test_a_person_of_another_organisation_is_never_named(): void
    {
        $this->world();
        $foreign = $this->area->preview(self::T, $this->payload(['urgent' => 4]), ['user_id' => 3, 'as_of' => '2027-01-04']);

        $this->assertTrue($foreign['typical']);
        $this->assertNull($foreign['person']);
    }

    public function test_a_preview_with_no_day_or_a_bad_one_uses_the_organisations_today(): void
    {
        $this->world();

        foreach ([[], ['as_of' => 'tomorrow'], ['as_of' => '2027-02-30']] as $subject) {
            $preview = $this->area->preview(self::T, $this->payload(['urgent' => 4]), $subject);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $preview['as_of']);
            $this->assertNotSame('2027-02-30', $preview['as_of']);
        }
    }

    // ── preview: the support ticket example ──────────────────────────────────────────────────────────────────────────────────────

    public function test_the_ticket_example_is_worked_out_in_working_hours_when_the_switch_is_yes_and_on_the_plain_clock_when_it_is_no(): void
    {
        $this->world();
        DB::table('hrms_holidays')->delete();
        $payload = $this->payload(['urgent' => 4]);

        // made Mon 4 Jan 16:00 (2 hours before closing, as the task examples are) with an example response of 4 hours: 2 hours of Monday, Tue 5 Jan 09:00 + 2 hours
        $yes = $this->area->preview(self::T, $payload + ['tickets_working_hours' => true], ['as_of' => '2027-01-04']);
        $this->assertSame(['working_hours' => true, 'response_hours' => 4.0, 'made' => '2027-01-04 16:00', 'due' => '2027-01-05 11:00'], $yes['ticket']);
        $this->assertSame('A support ticket with a 4-hour response made on Mon 4 Jan at 4:00 PM is due on Tue 5 Jan at 11:00 AM.', $yes['lines']['tickets']);

        // the same moment on a plain clock: 16:00 + 4 hours is 20:00 that evening
        $no = $this->area->preview(self::T, $payload, ['as_of' => '2027-01-04']);
        $this->assertSame(['working_hours' => false, 'response_hours' => 4.0, 'made' => '2027-01-04 16:00', 'due' => '2027-01-04 20:00'], $no['ticket']);
        $this->assertSame('A support ticket with a 4-hour response made on Mon 4 Jan at 4:00 PM is due on Mon 4 Jan at 8:00 PM.', $no['lines']['tickets']);
    }

    public function test_the_ticket_example_on_a_friday_evening_skips_the_weekly_offs(): void
    {
        $this->world();
        DB::table('hrms_holidays')->delete();
        DB::table('hrms_weekdays')->where('day', 'Saturday')->update(['day_type' => 'weekend']);

        // Fri 8 Jan 16:00 + 4 hours: 2 hours of Friday, Saturday and Sunday are off, Mon 11 Jan 09:00 + 2 hours
        $preview = $this->area->preview(self::T, $this->payload(['urgent' => 4]) + ['tickets_working_hours' => true], ['as_of' => '2027-01-08']);
        $this->assertSame('A support ticket with a 4-hour response made on Fri 8 Jan at 4:00 PM is due on Mon 11 Jan at 11:00 AM.', $preview['lines']['tickets']);
        $this->assertSame(['2027-01-08 16:00', '2027-01-11 11:00'], [$preview['ticket']['made'], $preview['ticket']['due']]);

        $plain = $this->area->preview(self::T, $this->payload(['urgent' => 4]), ['as_of' => '2027-01-08']);
        $this->assertSame('2027-01-08 20:00', $plain['ticket']['due'], 'on a plain clock the same ticket is due that evening');
    }

    public function test_a_ticket_has_no_department_so_the_example_uses_the_calendar_of_the_organisation_and_not_the_persons(): void
    {
        $this->world();
        DB::table('tbluser')->insert(['id' => 4, 'sub_institute_id' => self::T, 'first_name' => 'Kiran', 'last_name' => 'Patel', 'department_id' => 9]);
        $payload = $this->payload(['urgent' => 4]) + ['tickets_working_hours' => true];

        // Tue 5 Jan is the holiday of department 5. Kiran is in department 9, who works it: his Urgent task is made on Tue 5 Jan 16:00, 2 hours of Tuesday and Wed 6 Jan 09:00 + 2 hours = 11:00.
        // A ticket belongs to nobody's department, so every holiday of the organisation counts: it is made on the first working day, Wed 6 Jan 16:00, and due Thu 7 Jan 09:00 + 2 hours = 11:00.
        $preview = $this->area->preview(self::T, $payload, ['user_id' => 4, 'as_of' => '2027-01-05']);

        $this->assertSame(['2027-01-05 16:00', '2027-01-06 11:00'], [$preview['examples'][0]['made'], $preview['examples'][0]['due']]);
        $this->assertSame(['2027-01-06 16:00', '2027-01-07 11:00'], [$preview['ticket']['made'], $preview['ticket']['due']]);
        $this->assertSame('A support ticket with a 4-hour response made on Wed 6 Jan at 4:00 PM is due on Thu 7 Jan at 11:00 AM.', $preview['lines']['tickets']);
    }

    public function test_the_ticket_example_is_there_even_when_no_priority_has_hours(): void
    {
        $this->world();
        DB::table('hrms_holidays')->delete();

        $preview = $this->area->preview(self::T, $this->payload([]) + ['tickets_working_hours' => true], ['as_of' => '2027-01-04']);

        $this->assertSame([], $preview['examples']);
        $this->assertSame('2027-01-05 11:00', $preview['ticket']['due']);
    }

    public function test_with_no_working_day_at_all_a_yes_says_so_instead_of_inventing_an_example_and_a_no_keeps_its_plain_sentence(): void
    {
        $this->world();
        DB::table('hrms_weekdays')->update(['day_type' => 'weekend']);

        $yes = $this->area->preview(self::T, $this->payload(['urgent' => 4]) + ['tickets_working_hours' => true], ['as_of' => '2027-01-04']);
        $this->assertNull($yes['ticket']);
        $this->assertSame('No example can be shown for a support ticket: the calendar has no working day in the next year.', $yes['lines']['tickets']);

        $no = $this->area->preview(self::T, $this->payload(['urgent' => 4]), ['as_of' => '2027-01-04']);
        $this->assertNull($no['ticket']);
        $this->assertSame('Support tickets are timed round the clock.', $no['lines']['tickets']);
    }

    public function test_the_ticket_example_is_worked_out_by_the_same_calculator_the_tickets_use(): void
    {
        $this->world();
        DB::table('hrms_holidays')->delete();

        $preview = $this->area->preview(self::T, $this->payload(['urgent' => 4]) + ['tickets_working_hours' => true], ['as_of' => '2027-01-04']);

        // the preview's example, asked of the calculator directly with a clock of the same choice: the same moment
        $clock = TicketSlaClock::given(self::T, true, '09:00', '18:00', app(TaskSla::class)->calendar(self::T, null));
        $due = TicketSlaCalculator::dueAtFor(Carbon::parse('2027-01-04 16:00', 'Asia/Kolkata'), 4.0, $clock);

        $this->assertSame($preview['ticket']['due'], $due->format('Y-m-d H:i'));
    }

    // ── the words of the four levels (Track 20: the owner's answers D17 and D34) ─────────────────────────────────────────────────────

    /** @return array<string, mixed> a clean payload with the given words ("level" => "word") and no hours */
    private function worded(array $words): array
    {
        $levels = [];
        foreach ($words as $level => $word) {
            $levels[$level] = ['label' => $word];
        }

        return ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => $levels];
    }

    public function test_a_level_may_be_given_a_word_which_is_tidied_and_stored_after_the_hours(): void
    {
        $clean = $this->area->normalise(self::T, ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => ['urgent' => ['sla_hours' => 4, 'label' => "  P \t 1  "], 'low' => ['label' => 'Whenever']]]);

        $this->assertSame(['sla_hours' => 4, 'label' => 'P 1'], $clean['levels']['urgent'], 'outer spaces gone, a run of spaces one space, the word after the hours');
        $this->assertSame(['sla_hours' => null, 'label' => 'Whenever'], $clean['levels']['low']);
        $this->assertSame(['sla_hours' => null], $clean['levels']['high'], 'a level with no word has none stored');
        $this->assertSame('{"work_start":"09:00","work_end":"18:00","levels":{"urgent":{"sla_hours":4,"label":"P 1"},"high":{"sla_hours":null},"medium":{"sla_hours":null},"low":{"sla_hours":null,"label":"Whenever"}}}', json_encode($clean));
    }

    /** @return array<string, array{0: mixed}> */
    public static function noWord(): array
    {
        return ['null' => [null], 'empty text' => [''], 'spaces' => ['   '], 'the standard word itself' => ['Urgent'], 'the standard word with spaces' => ['  Urgent ']];
    }

    #[DataProvider('noWord')]
    public function test_an_empty_box_and_the_standard_word_are_no_word_and_nothing_is_stored(mixed $given): void
    {
        $payload = $this->payload(['urgent' => 4]);
        $payload['levels']['urgent']['label'] = $given;
        $with = $this->area->normalise(self::T, $payload);

        $this->assertSame($this->area->normalise(self::T, $this->payload(['urgent' => 4])), $with, 'exactly the payload a version saved before words existed holds');
        $this->assertArrayNotHasKey('label', $with['levels']['urgent']);
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function badWords(): array
    {
        $none = 'Enter the word as text, 1 to 30 characters.';

        return [
            '31 characters' => [str_repeat('a', 31), 'Use at most 30 characters.'],
            'a less-than sign' => ['P<1', 'Do not use < or > in a word.'],
            'a greater-than sign' => ['P>1', 'Do not use < or > in a word.'],
            'a control character' => ["P\x071", 'Do not use < or > in a word.'],
            'a list' => [['P1'], $none],
            'true' => [true, $none],
            'bytes that are not text' => ["P\xC3\x281", $none],
        ];
    }

    #[DataProvider('badWords')]
    public function test_a_word_that_cannot_be_saved_is_refused_next_to_its_own_box(mixed $given, string $sentence): void
    {
        $fields = $this->refused($this->worded(['urgent' => $given, 'high' => 'P2']));

        $this->assertSame(['levels.urgent.label'], array_keys($fields), 'only the wrong box is named');
        $this->assertSame($sentence, $fields['levels.urgent.label']);
        $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|null|json|array|key\b/i', $fields['levels.urgent.label']);
    }

    public function test_thirty_characters_are_allowed_and_a_number_is_read_as_its_digits(): void
    {
        $clean = $this->area->normalise(self::T, $this->worded(['urgent' => str_repeat('é', 30), 'high' => 7]));

        $this->assertSame([str_repeat('é', 30), '7'], [$clean['levels']['urgent']['label'], $clean['levels']['high']['label']], '30 characters, not 30 bytes');
    }

    public function test_the_four_words_must_differ_and_may_not_be_the_standard_word_of_another_level(): void
    {
        // two levels, one word, capitals not counting: both boxes say so
        $fields = $this->refused($this->worded(['urgent' => 'p1', 'high' => 'P1', 'low' => 'P3']));
        $this->assertSame(['levels.urgent.label' => 'Two priorities cannot have the same word.', 'levels.high.label' => 'Two priorities cannot have the same word.'], $fields);

        // renaming Urgent to "High" is refused, and stays refused when High itself is renamed (the stored word of the High level is "High")
        $this->assertSame(['levels.urgent.label' => 'High is the standard word of another priority. Choose a different word.'], $this->refused($this->worded(['urgent' => 'High'])));
        $this->assertSame(['levels.urgent.label' => 'High is the standard word of another priority. Choose a different word.'], $this->refused($this->worded(['urgent' => 'high', 'high' => 'P2'])), 'capitals do not count, and a level that is renamed away does not free its standard word');

        // a word that is only the level's own standard word in other capitals is a word of its own, and so is a swap of nothing else
        $this->assertSame('URGENT', $this->area->normalise(self::T, $this->worded(['urgent' => 'URGENT']))['levels']['urgent']['label']);
    }

    public function test_a_word_may_not_be_the_name_of_a_priority_the_organisation_made_itself_switched_on_or_off_and_another_organisations_do_not_count(): void
    {
        $this->assertSame('P1', $this->area->normalise(self::T, $this->worded(['urgent' => 'P1']))['levels']['urgent']['label'], 'a host without the priorities table has none: nothing to clash with');

        Schema::create('task_management_priorities', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->boolean('active')->default(true);
        });
        DB::table('task_management_priorities')->insert([
            ['sub_institute_id' => self::T, 'name' => 'Critical', 'active' => 1],
            ['sub_institute_id' => self::T, 'name' => 'Retired', 'active' => 0],
            ['sub_institute_id' => 11, 'name' => 'Theirs', 'active' => 1],
        ]);

        $fields = $this->refused($this->worded(['urgent' => 'critical', 'high' => ' Retired ', 'low' => 'Theirs']));
        $this->assertSame(['levels.urgent.label', 'levels.high.label'], array_keys($fields));
        $this->assertSame('A priority of your own is already called this. Choose a different word.', $fields['levels.urgent.label']);
        $this->assertSame('A priority of your own is already called this. Choose a different word.', $fields['levels.high.label'], 'a switched-off priority is still named on the tasks that carry it');
        $this->assertSame('Theirs', $this->area->normalise(self::T, $this->worded(['low' => 'Theirs']))['levels']['low']['label'], 'another organisation\'s priority is nothing here');
    }

    public function test_a_word_is_refused_even_when_the_hours_are_wrong_and_every_wrong_box_is_named_at_once(): void
    {
        $fields = $this->refused(['work_start' => '9am', 'work_end' => '18:00', 'levels' => ['urgent' => ['sla_hours' => 0, 'label' => 'P<1'], 'high' => ['label' => 'Low']]]);

        $named = array_keys($fields);
        sort($named);
        $this->assertSame(['levels.high.label', 'levels.urgent.label', 'levels.urgent.sla_hours', 'work_start'], $named);
    }

    public function test_the_words_belong_to_the_whole_organisation_and_are_refused_for_a_department_a_category_or_a_person(): void
    {
        $clean = $this->area->normalise(self::T, $this->worded(['urgent' => 'P1', 'low' => 'P4']));

        $this->area->beforeSave(self::T, Scope::ORGANISATION, '', $clean, '2027-01-04');
        $this->addToAssertionCount(1);   // the organisation's own rule is allowed

        foreach ([[Scope::DEPARTMENT, '5'], [Scope::CATEGORY, 'Teaching'], [Scope::EMPLOYEE, '1']] as [$scope, $id]) {
            try {
                $this->area->beforeSave(self::T, $scope, $id, $clean, '2027-01-04');
                $this->fail("a word was accepted for {$scope}");
            } catch (PolicyException $e) {
                $this->assertSame(422, $e->status);
                $this->assertSame(['levels.urgent.label', 'levels.low.label'], array_keys($e->fields), $scope . ': each renamed level is named next to its own box');
                $this->assertSame('The words for priorities are the same for the whole organisation. Set them in the rule for everyone, not for one department, category or person.', $e->fields['levels.urgent.label']);
            }
        }

        // a rule for a department that renames nothing is as it always was, and the ticket switch is named in the same refusal as a word
        $this->area->beforeSave(self::T, Scope::DEPARTMENT, '5', $this->area->normalise(self::T, $this->payload(['urgent' => 4])), '2027-01-04');
        try {
            $this->area->beforeSave(self::T, Scope::DEPARTMENT, '5', $this->area->normalise(self::T, $this->worded(['urgent' => 'P1']) + ['tickets_working_hours' => true]), '2027-01-04');
            $this->fail('the switch and the word were accepted');
        } catch (PolicyException $e) {
            $this->assertSame(['tickets_working_hours', 'levels.urgent.label'], array_keys($e->fields));
        }
    }

    public function test_each_level_is_said_with_its_own_word_and_an_article_picked_from_it(): void
    {
        $payload = $this->area->normalise(self::T, ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => [
            'urgent' => ['sla_hours' => 4, 'label' => 'P1'], 'high' => ['sla_hours' => 1, 'label' => 'S2'], 'medium' => ['label' => 'Express'],
        ]]);
        $sentences = $this->area->sentences(self::T, $payload);

        $this->assertSame(['work', 'urgent', 'high', 'medium', 'low', 'tickets'], array_column($sentences, 'key'), 'the words add no sentence and change no place');
        $this->assertSame(['Working hours', 'P1', 'S2', 'Express', 'Low', 'Support tickets'], array_column($sentences, 'label'));
        $this->assertSame([
            'Working hours are 09:00 to 18:00.',
            'A P1 task is due 4 working hours after it is made.',
            'An S2 task is due 1 working hour after it is made.',
            'An Express task gets no automatic due time.',
            'A Low task gets no automatic due time.',
            'Support tickets are timed round the clock.',
        ], array_column($sentences, 'sentence'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function articles(): array
    {
        $an = ['S1', 'F1', 'M1', 'L1', 'N1', 'R1', 'X1', 'A1', 'E1', 'H1', 'I1', 'O1', 's7', 'F12'];
        $a = ['P1', 'B2', 'C3', 'D4', 'G5', 'J6', 'K7', 'Q8', 'T9', 'U1', 'V2', 'W3', 'Y4', 'Z5'];
        $out = [];
        foreach ($an as $word) {
            $out[$word . ' is said with an'] = [$word, 'An'];
        }
        foreach ($a as $word) {
            $out[$word . ' is said with a'] = [$word, 'A'];
        }

        // an ordinary word is read by its first letter; a word that merely starts like a code (a letter and letters) is an ordinary word
        return $out + ['Urgently' => ['Urgently', 'An'], 'Express' => ['Express', 'An'], 'Critical' => ['Critical', 'A'], 'Rush' => ['Rush', 'A'], 'Top1' => ['Top1', 'A'], 'Ok' => ['Ok', 'An']];
    }

    #[DataProvider('articles')]
    public function test_the_article_is_picked_from_the_word_as_it_is_spoken(string $word, string $article): void
    {
        $sentences = $this->area->sentences(self::T, $this->area->normalise(self::T, $this->worded(['medium' => $word])));

        $this->assertSame($article . ' ' . $word . ' task gets no automatic due time.', array_column($sentences, 'sentence', 'key')['medium']);
    }

    public function test_the_preview_prints_the_words_and_says_once_that_reports_use_them_too(): void
    {
        $this->world();
        DB::table('hrms_holidays')->delete();
        $payload = $this->area->normalise(self::T, ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => ['urgent' => ['sla_hours' => 4, 'label' => 'P1'], 'low' => ['label' => 'S9']]]);

        $preview = $this->area->preview(self::T, $payload, ['as_of' => '2027-01-04']);

        $this->assertSame(['P1'], array_column($preview['examples'], 'name'));
        $this->assertSame('A P1 task made on Mon 4 Jan at 4:00 PM is due on Tue 5 Jan at 11:00 AM.', $preview['lines']['urgent']);
        $this->assertSame('An S9 task gets no automatic due time.', $preview['lines']['low']);
        $this->assertSame('A High task gets no automatic due time.', $preview['lines']['high'], 'a level with no word keeps its standard word');
        $this->assertSame(['work', 'urgent', 'high', 'medium', 'low', 'tickets', 'words'], array_keys($preview['lines']));
        $this->assertSame('Reports, exports and answers use these words too. The stored word is not changed.', $preview['lines']['words']);

        // nothing renamed: not a word more, and the example keeps its standard name
        $plain = $this->area->preview(self::T, $this->payload(['urgent' => 4]), ['as_of' => '2027-01-04']);
        $this->assertArrayNotHasKey('words', $plain['lines']);
        $this->assertSame('Urgent', $plain['examples'][0]['name']);
    }

    public function test_a_stored_word_that_was_edited_by_hand_into_nonsense_is_not_trusted_and_the_standard_words_are_said(): void
    {
        $bad = [
            'too long' => ['urgent' => str_repeat('x', 31)],
            'a less-than sign' => ['urgent' => 'P<1'],
            'another levels standard word' => ['urgent' => 'High', 'high' => 'P2'],
            'one word twice' => ['urgent' => 'P1', 'high' => 'p1'],
        ];

        foreach ($bad as $why => $words) {
            $payload = ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => []];
            foreach ($words as $level => $word) {
                $payload['levels'][$level] = ['sla_hours' => null, 'label' => $word];
            }

            $this->assertSame([], TaskSla::cleanLabels($payload), $why . ': none of it is used');
            $this->assertSame('An Urgent task gets no automatic due time.', $this->area->sentences(self::T, $payload)[1]['sentence'], $why);
        }

        $this->assertSame(['Urgent' => 'P1'], TaskSla::cleanLabels(['levels' => ['urgent' => ['label' => ' P1 '], 'high' => ['label' => 'High'], 'low' => 'x']]), 'a word that is the level\'s own, and a level that is no list, are nothing');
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
            ['id' => 5, 'department' => 'Another organisation', 'status' => 1, 'sub_institute_id' => 11, 'deleted_at' => null],
        ]);

        $lists = $this->area->pickers(self::T);
        $this->assertSame([['id' => 2, 'name' => 'Accounts'], ['id' => 1, 'name' => 'Sales']], $lists['departments']);
        $this->assertFalse($lists['category_field']);
        $this->assertSame([], $lists['categories']);
        $this->assertSame([], $lists['months'], 'the leave form\'s lists are empty, so the screen\'s one shape holds');
        $this->assertSame([], $lists['leave_types']);
    }
}
