<?php

namespace Tests\Feature\ShiftSchedule;

use App\Http\Controllers\HRMS\EmployeeDirectoryController;
use App\Services\Attendance\ShiftSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * THE WEEKLY OFF OF EACH ROW OF THE EMPLOYEE DIRECTORY (S2, the owner's yes, 30 Dec 2026: "the directory should be connected to the employee"): `EmployeeDirectoryController::weeklyOffOf` asks the
 * one working-days service payroll, the Attendance grid and the department attendance report ask, once for the whole page, and gives each person the weekdays their OWN week marks as off, in week order.
 *
 *   a Monday-to-Friday person      ["Sat", "Sun"]
 *   a Monday-to-Saturday person    ["Sun"]
 *   a person with no schedule      ["Sun"] and `default` true: Sunday is counted for them, the way payroll has always counted it
 *   another organisation's person  absent from the answer
 * Frozen clock: Tuesday 2026-12-22 (BuildsShiftWorld); the week looked at is 22 to 28 December, so every weekday is seen once.
 */
final class DirectoryWeeklyOffTest extends TestCase
{
    use BuildsShiftWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildShiftWorld();
        Schema::table('tbluser', function ($t) {
            $t->date('terminated_date')->nullable();
        });
        Schema::create('hrms_holidays', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('holiday_name')->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->string('department')->nullable();
            $t->string('day_type')->default('full');
            $t->timestamp('deleted_at')->nullable();
            $t->timestamps();
        });
        ShiftSchema::flush();
    }

    protected function tearDown(): void
    {
        $this->tearDownShiftWorld();
        parent::tearDown();
    }

    /** @param list<int> $ids @return array<int, array{days: list<string>, default: bool}> */
    private function weeklyOff(array $ids, int $tenant = self::A): array
    {
        $method = new ReflectionMethod(EmployeeDirectoryController::class, 'weeklyOffOf');
        $method->setAccessible(true);

        return $method->invoke(app(EmployeeDirectoryController::class), array_map(fn ($id) => (object) ['id' => $id], $ids), $tenant, '2026-12-22');
    }

    public function test_each_person_gets_the_weekdays_their_own_week_marks_as_off_in_week_order(): void
    {
        $five = $this->staff(self::A, $this->monToFri());
        $six = $this->staff(self::A, $this->monToSatHalf());
        $none = $this->staff(self::A, null);

        $answer = $this->weeklyOff([$five, $six, $none]);

        $this->assertSame(['days' => ['Sat', 'Sun'], 'default' => false], $answer[$five], 'a five-day week: Saturday and Sunday');
        $this->assertSame(['days' => ['Sun'], 'default' => false], $answer[$six], 'a six-day week: Sunday');
        $this->assertSame(['days' => ['Sun'], 'default' => true], $answer[$none], 'no schedule: Sunday, and the row says it is the default');
    }

    public function test_a_week_with_a_day_off_in_the_middle_is_listed_in_week_order(): void
    {
        // works Monday, Tuesday, Thursday, Friday and Saturday: Wednesday and Sunday are off
        $odd = $this->staff(self::A, ['monday' => ['09:00', '18:00'], 'tuesday' => ['09:00', '18:00'], 'thursday' => ['09:00', '18:00'], 'friday' => ['09:00', '18:00'], 'saturday' => ['09:00', '14:00']]);

        $this->assertSame(['days' => ['Wed', 'Sun'], 'default' => false], $this->weeklyOff([$odd])[$odd]);
    }

    public function test_a_holiday_does_not_hide_the_weekly_off_of_the_week(): void
    {
        $five = $this->staff(self::A, $this->monToFri());
        DB::table('hrms_holidays')->insert(['sub_institute_id' => self::A, 'holiday_name' => 'Saturday holiday', 'from_date' => '2026-12-26', 'to_date' => '2026-12-26', 'department' => '', 'day_type' => 'full', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(['Sat', 'Sun'], $this->weeklyOff([$five])[$five]['days'], 'the person\'s week is what it is, whatever the calendar holds');
    }

    public function test_another_organisations_person_is_not_in_the_answer_and_an_empty_page_asks_nothing(): void
    {
        $mine = $this->staff(self::A, $this->monToFri());
        $theirs = $this->staff(self::B, $this->monToFri());

        $answer = $this->weeklyOff([$mine, $theirs]);

        $this->assertArrayHasKey($mine, $answer);
        $this->assertArrayNotHasKey($theirs, $answer);
        $this->assertSame([], $this->weeklyOff([]));
    }

    public function test_a_page_costs_a_handful_of_queries_whatever_its_size(): void
    {
        $few = [];
        for ($i = 0; $i < 3; $i++) {
            $few[] = $this->staff(self::A, $this->monToFri());
        }
        $many = $few;
        for ($i = 0; $i < 30; $i++) {
            $many[] = $this->staff(self::A, $i % 2 ? $this->monToFri() : $this->monToSatHalf());
        }

        $count = function (array $ids) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->weeklyOff($ids);

            return count(DB::getQueryLog());
        };
        $count($few);   // the first call warms the schema answers

        $this->assertSame($count($few), $count($many), 'the number of statements does not grow with the number of people');
    }
}
