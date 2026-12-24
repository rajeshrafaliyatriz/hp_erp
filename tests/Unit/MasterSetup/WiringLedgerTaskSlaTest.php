<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Crm\Support\TicketSlaCalculator;
use App\Domain\MasterSetup\Areas\TaskPrioritySlaArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\TaskManagement\TaskOptionSetService;
use App\Services\TaskManagement\TaskSla;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Task priorities and deadlines (the twin of `WiringLedgerProbationNoticeTest`).
 *
 * Each setting names the `Class::method` that obeys it. This test takes each setting, sets it to two different values (through the area's own cleaning, so both are values a person could
 * really save), SAVES each as a department's version, and then asks the lookup for a person of that department and the named reader (`TaskSla::applyDefault`, the one both create routes
 * call) the same question twice: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a flip case whose setting no longer exists fails the same test,
 *   - a setting whose reader ignores it fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The two screens that call the reader are flipped the same way through their real routes (`TaskSlaCreateRoutesTest`), and the priority list's hours below.
 *
 * THE DATES THE FLIPS ARE WORKED ON BY HAND (Mon 4 Jan 2027, checked with a calendar function): the organisation works Monday to Friday 09:00 to 18:00, the Saturday is a half day, Sunday is off,
 * no holiday. "Made" is Kolkata's clock.
 *
 * THE SUPPORT TICKET SWITCH (`tickets_working_hours`) is read by `TicketSlaCalculator::forTicket` and is flipped through it: the ticket is made on Fri 1 Jan 2027 at 17:30 in Kolkata (12:00 UTC, which is
 * what the database holds) with an Urgent response of 4 hours. On a plain clock it is due 4 hours later, Fri 21:30 Kolkata = 16:00 UTC. In working hours, 30 minutes of Friday are left, the other 3
 * hours 30 minutes are Saturday's (the half day, 09:00 to 13:30) from 09:00: due Sat 2 Jan 12:30 Kolkata = 07:00 UTC. Only the rule for everyone is read (a ticket has no person).
 */
class WiringLedgerTaskSlaTest extends TestCase
{
    private const T = 10;

    /** Person 1 is in department 5; the version of each flip is saved for that department, so the flip goes through the Resolver and not around it. */
    private const PERSON = 1;

    private const TODAY = '2027-01-01';

    private TaskPrioritySlaArea $area;

    private PolicyStore $store;

    private TaskSla $sla;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        DB::connection()->getPdo()->sqliteCreateFunction('FIND_IN_SET', fn ($needle, $list) => $list === null ? null : (($i = array_search((string) $needle, explode(',', (string) $list), true)) === false ? 0 : $i + 1), 2);

        Schema::create('tbluser', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            // the names the Tasks report joins to show an assignee (the report flip of the words of the levels)
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
        });
        DB::table('tbluser')->insert(['id' => self::PERSON, 'sub_institute_id' => self::T, 'department_id' => 5, 'first_name' => 'Ravi', 'last_name' => 'Shah']);
        // the Tasks report (the second reader of the words of the levels): the tasks, and the custom fields table the report registry reads
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CONCAT_WS', fn (...$parts) => implode((string) array_shift($parts), array_filter($parts, fn ($p) => $p !== null && $p !== '')), -1);
        Schema::create('task', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('task_title')->nullable();
            $t->string('task_type', 50)->nullable();
            $t->unsignedBigInteger('task_allocated')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('user_preferences', function (Blueprint $t) {   // read for the row colour of each assignee
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('pref_key')->nullable();
            $t->string('device_id')->default('');
            $t->string('pref_value')->default('');
        });
        Schema::create('tblcustom_fields', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('table_name')->nullable();
            $t->integer('status')->default(1);
            $t->string('is_deleted')->default('N');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('common_to_all')->default(0);
            $t->string('field_name')->nullable();
            $t->string('field_label')->nullable();
            $t->string('column_header')->nullable();
        });
        config(['task_links.enabled' => false]);   // no task_links join: the report reads the task table alone
        $registry = new \ReflectionProperty(\App\Domain\Reports\ReportModuleRegistry::class, 'cache');
        $registry->setAccessible(true);
        $registry->setValue(null, null);   // the module definitions depend on whether linked tasks are on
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
        Schema::create('task_management_priorities', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name', 100);
            $t->unsignedInteger('sort_order')->default(50);
            $t->unsignedInteger('sla_hours')->nullable();
            $t->string('color', 30)->nullable();
            $t->boolean('active')->default(true);
        });
        Schema::create('crm_sla_policies', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('priority', 50);
            $t->decimal('response_hours', 8, 2);
            $t->unsignedBigInteger('escalate_to_user_id')->nullable();
            $t->boolean('auto_reassign_on_breach')->default(false);
            $t->unsignedBigInteger('sub_institute_id');
        });
        DB::table('crm_sla_policies')->insert(['sub_institute_id' => self::T, 'priority' => 'Urgent', 'response_hours' => 4]);

        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                return array_intersect_key([1 => ['department' => 5, 'category' => null]], array_flip($userIds));
            }
        };
        $this->area = new TaskPrioritySlaArea();
        $this->store = new PolicyStore();
        $this->sla = new TaskSla(new Resolver($this->store, $facts));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $registry = new \ReflectionProperty(\App\Domain\Reports\ReportModuleRegistry::class, 'cache');
        $registry->setAccessible(true);
        $registry->setValue(null, null);   // the definitions built with linked tasks off must not outlive this test
        parent::tearDown();
    }

    // ── the cases ─────────────────────────────────────────────────────────────

    /**
     * setting key => [reader the setting names, value A, value B, what the reader is asked given the saved policy]
     *
     * @return array<string, array{0: string, 1: mixed, 2: mixed, 3: callable(array<string, mixed>): mixed}>
     */
    private function cases(): array
    {
        $applied = TaskSla::class . '::applyDefault';

        // the due date and time of an Urgent task made on Mon 4 Jan 2027 at 07:30 (before opening), under what is saved for person 1
        $beforeOpening = fn (array $clean) => $this->made('Urgent', '2027-01-04 07:30', $clean);
        // ... made at 16:00, a quarter of an hour before nobody's closing but close enough that the night shows
        $afternoon = fn (array $clean) => $this->made('Urgent', '2027-01-04 16:00', $clean);

        $cases = [
            'work_start' => [$applied, '09:00', '10:00', $beforeOpening],
            'work_end' => [$applied, '18:00', '17:00', $afternoon],
        ];
        foreach (TaskSla::LEVELS as $key) {
            // made at 10:00 on the Monday, so the hours are told apart on the same day
            $cases['levels.' . $key . '.sla_hours'] = [$applied, 2, 6, fn (array $clean) => $this->made(ucfirst($key), '2027-01-04 10:00', $clean)];
        }

        // the support ticket switch: the due moment of one ticket, through the calculator the Tickets screens and the escalation sweep use
        $cases[TaskPrioritySlaArea::TICKETS_KEY] = [TicketSlaCalculator::class . '::forTicket', false, true, fn (array $clean) => $this->ticketDue($clean)];

        // the word of each level (the owner's answers D17 and D34): the label the priority list gives the level. It is also flipped through the Tasks report, `TaskSla::labelsFor` and the
        // reverse reader below, because the setting names those readers too.
        foreach (TaskSla::LEVELS as $key) {
            $cases['levels.' . $key . '.label'] = [TaskOptionSetService::class . '::priorities', 'P1', 'Q9', fn (array $clean) => $this->listedLabel($key, $clean)];
        }

        return $cases;
    }

    /**
     * Save the cleaned policy as the ORGANISATION's own version (the words are not per department) and ask the priority list what it calls one level.
     *
     * @param  array<string, mixed>  $clean
     */
    private function saveForEveryone(array $clean): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->delete();   // the test's own reset; the application never deletes a version
        $this->store->append(self::T, TaskSla::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::TODAY, self::TODAY, null, 1);
        app(TaskSla::class)->forget();   // one lookup per request: a test that saves again asks the policy again
        Carbon::setTestNow('2027-01-04 10:30:00');
    }

    /** @param array<string, mixed> $clean */
    private function listedLabel(string $level, array $clean): ?string
    {
        $this->saveForEveryone($clean);

        foreach ((new TaskOptionSetService())->priorities(self::T) as $priority) {
            if (strtolower($priority['name']) === $level) {
                return $priority['label'];
            }
        }

        return null;
    }

    /**
     * Save the cleaned policy as the ORGANISATION's own version (a ticket has no person, so only the rule for everyone is read) and ask the calculator, the way the Tickets screens do
     * (`policiesFor`, then `forTicket`), when the ticket of this suite is due. "Now" is Mon 4 Jan 2027, so the version (from Fri 1 Jan) is in force.
     *
     * @param  array<string, mixed>  $clean
     */
    private function ticketDue(array $clean): ?string
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->delete();   // the test's own reset; the application never deletes a version
        $this->store->append(self::T, TaskSla::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::TODAY, self::TODAY, null, 1);
        Carbon::setTestNow('2027-01-04 10:00:00');
        $this->app->instance(TaskSla::class, $this->sla);

        $ticket = (object) ['priority' => 'Urgent', 'created_at' => '2027-01-01 12:00:00', 'first_response_at' => null];   // 12:00 UTC is 17:30 on Friday in Kolkata

        return TicketSlaCalculator::forTicket($ticket, TicketSlaCalculator::policiesFor(self::T))['dueAt'];
    }

    /**
     * Save the cleaned policy as department 5's own version (replacing any earlier flip), ask the lookup for person 1, then ask the reader for a task of that priority made at that moment.
     *
     * @param  array<string, mixed>  $clean
     * @return array{0: ?string, 1: ?string}  the due date and the end time the task is given
     */
    private function made(string $priority, string $moment, array $clean): array
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->delete();   // the test's own reset; the application never deletes a version
        $this->store->append(self::T, TaskSla::AREA, Scope::DEPARTMENT, '5', Version::SET, $clean, self::TODAY, self::TODAY, null, 1);

        $this->assertSame('department', $this->sla->policyFor(self::T, self::PERSON, self::TODAY)['source'], 'the flipped version is read through the department level');

        $columns = $this->sla->applyDefault(self::T, self::PERSON, $priority, ['task_date' => null, 'time_start' => null, 'time_end' => null], CarbonImmutable::parse($moment, 'Asia/Kolkata'));

        return [$columns['task_date'], $columns['time_end']];
    }

    /**
     * The policy a flip starts from (Urgent has 4 hours, the other levels have 6, 8 and 12, nothing else), with the one setting under test set to `$value`, cleaned by the area itself so
     * only values a person could really save are ever used.
     *
     * @return array<string, mixed>
     */
    private function cleanWith(string $key, mixed $value): array
    {
        $payload = ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => ['urgent' => ['sla_hours' => 4], 'high' => ['sla_hours' => 8], 'medium' => ['sla_hours' => 12], 'low' => ['sla_hours' => 24]]];
        if ($key === 'work_start' || $key === 'work_end' || $key === TaskPrioritySlaArea::TICKETS_KEY) {
            $payload[$key] = $value;
        } else {
            [, $level, $field] = explode('.', $key);   // `levels.urgent.sla_hours` or `levels.urgent.label`
            $payload['levels'][$level][$field] = $value;
        }

        return $this->area->normalise(self::T, $payload);
    }

    // ── the tests ─────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case(): void
    {
        $declared = array_map(static fn (SettingDef $s) => $s->key, $this->area->settings());
        $cased = array_keys($this->cases());

        sort($declared);
        sort($cased);

        $this->assertSame($declared, $cased, 'a setting added to the area needs a flip case here (and a reader); a flip case for a setting that is gone must go');
    }

    public function test_each_flip_goes_through_a_reader_the_setting_names_and_that_reader_exists(): void
    {
        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting;
        }

        foreach ($this->cases() as $key => [$reader]) {
            $this->assertContains($reader, $byKey[$key]->readers, "{$key} is flipped through {$reader}, which it must name as its reader");
            [$class, $method] = explode('::', $reader);
            $this->assertTrue(method_exists($class, $method), "the reader {$reader} of {$key} exists");
        }
    }

    public function test_every_reader_a_setting_names_exists_including_the_two_screens_that_obey_it(): void
    {
        $named = [];
        foreach ($this->area->settings() as $setting) {
            $this->assertNotSame([], $setting->readers, "{$setting->key} names a reader");
            foreach ($setting->readers as $reader) {
                $this->assertTrue(TaskPrioritySlaArea::readerExists($reader), "{$reader} exists");
                $named[] = $reader;
            }
        }

        $this->assertContains('App\Http\Controllers\Api\TaskManagement\LegacyTaskController::store', $named, 'the Create Task modal\'s route is a named reader');
        $this->assertContains('App\Http\Controllers\Api\TaskManagement\MyTasksController::quickAdd', $named, 'the quick add (My Tasks and the calendar) is a named reader');
        $this->assertContains('App\Services\TaskManagement\TaskOptionSetService::priorities', $named, 'the priority list is a named reader of the hours');
    }

    /** @return array<string, array{0: string}> */
    public static function settingKeys(): array
    {
        $out = [];
        foreach ((new TaskPrioritySlaArea())->settings() as $setting) {
            $out[$setting->key] = [$setting->key];
        }

        return $out;
    }

    #[DataProvider('settingKeys')]
    public function test_flipping_a_setting_changes_what_its_reader_does(string $key): void
    {
        [, $a, $b, $observe] = $this->cases()[$key];

        $withA = $observe($this->cleanWith($key, $a));
        $withB = $observe($this->cleanWith($key, $b));

        $this->assertNotEquals($withA, $withB, "setting {$key} to " . json_encode($a) . ' or ' . json_encode($b) . ' gives the same answer: nothing reads it');
    }

    public function test_the_answers_of_the_flips_are_the_hand_worked_dates(): void
    {
        $answer = fn (string $key, mixed $value) => $this->cases()[$key][3]($this->cleanWith($key, $value));

        // made Mon 4 Jan 07:30, before opening, Urgent 4 hours: the clock starts at opening, 09:00 + 4 hours is 13:00; opening at 10:00 gives 14:00
        $this->assertSame(['2027-01-04', '13:00'], $answer('work_start', '09:00'));
        $this->assertSame(['2027-01-04', '14:00'], $answer('work_start', '10:00'));

        // made Mon 4 Jan 16:00, Urgent 4 hours: 2 hours of Monday, Tue 5 Jan 09:00 + 2 hours = 11:00; closing at 17:00 leaves 1 hour on Monday and Tue 09:00 + 3 hours = 12:00
        $this->assertSame(['2027-01-05', '11:00'], $answer('work_end', '18:00'));
        $this->assertSame(['2027-01-05', '12:00'], $answer('work_end', '17:00'));

        // made Mon 4 Jan 10:00: 2 hours is 12:00 and 6 hours is 16:00, whichever level it is
        foreach (TaskSla::LEVELS as $level) {
            $this->assertSame(['2027-01-04', '12:00'], $answer("levels.{$level}.sla_hours", 2), $level);
            $this->assertSame(['2027-01-04', '16:00'], $answer("levels.{$level}.sla_hours", 6), $level);
        }
    }

    public function test_having_hours_and_having_none_are_different_answers(): void
    {
        $observe = $this->cases()['levels.low.sla_hours'][3];

        $this->assertSame(['2027-01-04', '12:00'], $observe($this->cleanWith('levels.low.sla_hours', 2)));
        $this->assertSame([null, null], $observe($this->cleanWith('levels.low.sla_hours', null)), 'no hours: no due date is filled in');
    }

    public function test_the_same_value_gives_the_same_answer_so_a_difference_is_the_settings(): void
    {
        foreach ($this->cases() as $key => [, $a, , $observe]) {
            $this->assertEquals($observe($this->cleanWith($key, $a)), $observe($this->cleanWith($key, $a)), "{$key}: the reader is steady for one value");
        }
    }

    /** @return array<string, array{0: string}> */
    public static function levelKeys(): array
    {
        return ['urgent' => ['urgent'], 'high' => ['high'], 'medium' => ['medium'], 'low' => ['low']];
    }

    #[DataProvider('levelKeys')]
    public function test_flipping_a_levels_hours_changes_the_hours_the_priority_list_shows(string $level): void
    {
        $shown = function (int $hours) use ($level): ?int {
            DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->delete();
            $this->store->append(self::T, TaskSla::AREA, Scope::ORGANISATION, '', Version::SET, $this->cleanWith('levels.' . $level . '.sla_hours', $hours), self::TODAY, self::TODAY, null, 1);
            Carbon::setTestNow('2027-01-04 10:30:00');

            foreach ((new TaskOptionSetService())->priorities(self::T) as $priority) {
                if (strtolower($priority['name']) === $level) {
                    return $priority['sla_hours'];
                }
            }

            return -1;
        };

        $this->assertSame(3, $shown(3), 'the list shows the hours the organisation wrote');
        $this->assertSame(30, $shown(30));
    }

    // ── the words of the four levels ──────────────────────────────────────────

    #[DataProvider('levelKeys')]
    public function test_flipping_the_word_of_a_level_changes_what_a_task_report_row_prints_and_the_stored_word_never_changes(string $level): void
    {
        $stored = ucfirst($level);
        DB::table('task')->insert(['task_title' => 'A task', 'task_type' => $stored, 'task_allocated_to' => self::PERSON, 'sub_institute_id' => self::T]);
        $printed = function (?string $word) use ($level): string {
            $payload = ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => $word === null ? [] : [$level => ['label' => $word]]];
            $this->saveForEveryone($this->area->normalise(self::T, $payload));
            $rows = app(\App\Domain\Reports\ReportQueryExecutionService::class)->execute('tabular', 'task_management.tasks', ['columns' => [
                ['module' => 'task_management.tasks', 'field' => 'task_title', 'visible' => true],
                ['module' => 'task_management.tasks', 'field' => 'task_type', 'visible' => true],
            ]], self::T, true)['rows'];

            return (string) $rows[0]['task_management.tasks.task_type'];
        };

        $this->assertSame($stored, $printed(null), 'nothing renamed: the standard word, as the report always printed it');
        $this->assertSame('P1', $printed('P1'));
        $this->assertSame('Q9', $printed('Q9'), 'a different word is a different answer');
        $this->assertSame($stored, DB::table('task')->value('task_type'), 'the report prints the word and never changes what is stored');
    }

    #[DataProvider('levelKeys')]
    public function test_flipping_the_word_of_a_level_changes_what_the_reader_says_and_what_a_typed_word_means(string $level): void
    {
        $stored = ucfirst($level);
        $say = function (string $word) use ($level) {
            $this->saveForEveryone($this->area->normalise(self::T, ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => [$level => ['label' => $word]]]));
            $sla = app(TaskSla::class);

            return [$sla->labelsFor(self::T)[ucfirst($level)], $sla->labelFor(self::T, strtoupper($level)), $sla->keyForWord(self::T, ' ' . strtolower($word) . ' '), $sla->keyForWord(self::T, $level)];
        };

        $this->assertSame(['P1', 'P1', $stored, $stored], $say('P1'), 'the word, the word of a stored word in other capitals, the key a typed word means (any capitals, spaces round it), the key itself');
        $this->assertSame(['Q9', 'Q9', $stored, $stored], $say('Q9'));
        $this->assertNull(app(TaskSla::class)->keyForWord(self::T, 'P1'), 'the word that was dropped means nothing any more');
    }

    // ── the support ticket switch ─────────────────────────────────────────────

    public function test_the_ticket_flip_answers_are_the_hand_worked_moments(): void
    {
        $answer = fn (bool $on) => $this->ticketDue($this->cleanWith(TaskPrioritySlaArea::TICKETS_KEY, $on));

        $this->assertSame('2027-01-01 16:00:00', $answer(false), 'a plain clock: Fri 17:30 + 4 hours is Fri 21:30 in Kolkata, 16:00 UTC');
        $this->assertSame('2027-01-02 07:00:00', $answer(true), 'working hours: 30 minutes of Friday, then Sat 09:00 + 3 hours 30 minutes = 12:30 in Kolkata, 07:00 UTC');

        // the working day is the organisation's own, the two times tasks use: from 10:00 the half Saturday is 10:00 to 14:00, so Sat 10:00 + 3:30 = 13:30 in Kolkata, 08:00 UTC
        $opensLater = $this->area->normalise(self::T, ['work_start' => '10:00', 'work_end' => '18:00', 'tickets_working_hours' => true]);
        $this->assertSame('2027-01-02 08:00:00', $this->ticketDue($opensLater));

        // closing at 17:00 puts the ticket (made 17:30) after closing: it counts from Sat 09:00, whose half day is 09:00 to 13:00; 4 hours fill it and are due AT its close, 13:00 in Kolkata, 07:30 UTC
        $closesEarlier = $this->area->normalise(self::T, ['work_start' => '09:00', 'work_end' => '17:00', 'tickets_working_hours' => true]);
        $this->assertSame('2027-01-02 07:30:00', $this->ticketDue($closesEarlier));
    }

    public function test_only_the_rule_for_everyone_decides_a_department_or_a_persons_yes_is_never_asked_about_for_a_ticket(): void
    {
        $on = $this->cleanWith(TaskPrioritySlaArea::TICKETS_KEY, true);
        $off = $this->cleanWith(TaskPrioritySlaArea::TICKETS_KEY, false);
        $ticket = (object) ['priority' => 'Urgent', 'created_at' => '2027-01-01 12:00:00', 'first_response_at' => null];
        $due = fn () => TicketSlaCalculator::forTicket($ticket, TicketSlaCalculator::policiesFor(self::T))['dueAt'];
        Carbon::setTestNow('2027-01-04 10:00:00');
        $this->app->instance(TaskSla::class, $this->sla);
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->delete();

        $this->store->append(self::T, TaskSla::AREA, Scope::DEPARTMENT, '5', Version::SET, $on, self::TODAY, self::TODAY, null, 1);
        $this->store->append(self::T, TaskSla::AREA, Scope::EMPLOYEE, (string) self::PERSON, Version::SET, $on, self::TODAY, self::TODAY, null, 1);
        $this->assertSame('2027-01-01 16:00:00', $due(), 'the organisation has said nothing: round the clock, whatever a department or a person holds');

        $this->store->append(self::T, TaskSla::AREA, Scope::ORGANISATION, '', Version::SET, $on, self::TODAY, self::TODAY, null, 1);
        $this->assertSame('2027-01-02 07:00:00', $due(), 'the organisation says yes');

        $this->store->append(self::T, TaskSla::AREA, Scope::ORGANISATION, '', Version::SET, $off, self::TODAY, self::TODAY, null, 1);
        $this->assertSame('2027-01-01 16:00:00', $due(), 'the organisation\'s later no wins, and the yes of the department and the person is still not asked');
    }

    public function test_the_wiring_ledger_command_lists_every_reader_of_the_area_and_names_this_class_as_its_flip_test(): void
    {
        $exit = Artisan::call('master-setup:wiring', ['--csv' => true]);
        $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => str_starts_with($line, '"task.priority_sla"')));

        $pairs = 0;
        foreach ($this->area->settings() as $setting) {
            $pairs += count($setting->readers);
        }

        $this->assertIsInt($exit);
        $this->assertCount($pairs, $lines, 'one line for every setting and reader');
        foreach ($lines as $line) {
            $this->assertStringContainsString('","yes","WiringLedgerTaskSlaTest::test_flipping_a_setting_changes_what_its_reader_does with data set "', $line, 'the reader exists and the flip test is named');
        }
        $this->assertGreaterThanOrEqual(6, count(array_filter($lines, static fn (string $line): bool => str_contains($line, '"tickets_working_hours"'))), 'the ticket switch names its readers: the calculator, the sweep and the two answers');
    }
}
