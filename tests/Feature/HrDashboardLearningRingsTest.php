<?php

namespace Tests\Feature;

use App\Services\Dashboard\HrDashboardService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The three rings of "Learning Progress Overview" on the HR dashboard (30 Dec 2026), and above all "Learner Coverage": a share of the WORKFORCE, so it can never be above 100%.
 *
 * It used to count every distinct enrolled user against the active employees, and dev organisation 6 showed "164%" (18 learners of 11 employees): the learners included people who have left,
 * were deactivated or deleted, and people who are not that organisation's employees at all. Now only an enrolled person who is an active employee counts.
 *
 * Organisation 1 is the one under test. Its active employees are Ann, Bob and Cat; Dan is deactivated (status 0), Eve has a termination date, Fay is deleted, and Gus is an active employee of
 * organisation 2 whose enrolment row carries organisation 1 (a stray row: he is nobody's coverage here).
 */
class HrDashboardLearningRingsTest extends TestCase
{
    private const TABLES = ['tbluser', 'lms_course_enroll', 'sub_std_map'];

    private int $ann;

    private int $bob;

    private int $cat;

    private int $dan;

    private int $eve;

    private int $fay;

    private int $gus;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('tbluser', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('status')->default(1);
            $t->date('terminated_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_course_enroll', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->string('status')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('sub_std_map', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });

        $this->ann = $this->person(1);
        $this->bob = $this->person(1);
        $this->cat = $this->person(1);
        $this->dan = $this->person(1, ['status' => 0]);
        $this->eve = $this->person(1, ['terminated_date' => '2026-10-01']);
        $this->fay = $this->person(1, ['deleted_at' => '2026-11-01 00:00:00']);
        $this->gus = $this->person(2);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    private function person(int $organisation, array $over = []): int
    {
        return (int) DB::table('tbluser')->insertGetId($over + ['sub_institute_id' => $organisation, 'status' => 1]);
    }

    private function enrol(int $user, string $status = 'in-progress', int $organisation = 1, ?string $deleted = null): void
    {
        DB::table('lms_course_enroll')->insert(['sub_institute_id' => $organisation, 'user_id' => $user, 'status' => $status, 'deleted_at' => $deleted]);
    }

    /** @return array<string, array<string, mixed>> the rings of organisation 1 by key */
    private function rings(int $organisation = 1): array
    {
        $rings = [];

        foreach (app(HrDashboardService::class)->learningProgress($organisation) as $ring) {
            $rings[$ring['key']] = $ring;
        }

        return $rings;
    }

    public function test_coverage_counts_only_the_active_employees_who_are_enrolled(): void
    {
        $this->enrol($this->ann);
        $this->enrol($this->ann, 'completed');     // the same person twice is one learner
        $this->enrol($this->bob, 'completed');
        $this->enrol($this->dan);                  // deactivated
        $this->enrol($this->eve);                  // has left
        $this->enrol($this->fay);                  // deleted
        $this->enrol($this->gus);                  // another organisation's employee on a stray row
        $this->enrol(99999);                       // nobody at all

        $coverage = $this->rings()['coverage'];

        $this->assertSame(2, $coverage['current'], 'Ann and Bob');
        $this->assertSame(3, $coverage['total'], 'Ann, Bob and Cat are the active employees');
        $this->assertSame(67, $coverage['percent']);
    }

    public function test_coverage_is_never_above_a_hundred_percent_whoever_is_enrolled(): void
    {
        foreach ([$this->ann, $this->bob, $this->cat, $this->dan, $this->eve, $this->fay, $this->gus, 99998, 99999] as $user) {
            $this->enrol($user);
        }

        $coverage = $this->rings()['coverage'];

        $this->assertSame(3, $coverage['current']);
        $this->assertSame(100, $coverage['percent'], 'everybody who is in the workforce is covered, and that is the most it can be');
        $this->assertLessThanOrEqual(100, $coverage['percent']);
    }

    public function test_nobody_enrolled_is_zero_percent_and_nobody_to_measure_against_is_not_measurable(): void
    {
        $this->assertSame(0, $this->rings()['coverage']['percent'], 'three employees, none enrolled: a measurement of 0%');

        $none = $this->rings(3);   // an organisation with no employees at all
        $this->assertNull($none['coverage']['percent'], 'a zero denominator is not 0%');
        $this->assertSame('Nothing to measure against yet.', $none['coverage']['empty_reason']);
        $this->assertSame(0, $none['coverage']['current']);
    }

    public function test_an_enrolment_that_was_deleted_is_not_coverage(): void
    {
        $this->enrol($this->ann, 'in-progress', 1, '2026-12-01 00:00:00');

        $this->assertSame(0, $this->rings()['coverage']['current']);
    }

    public function test_the_other_two_rings_are_what_they_were(): void
    {
        $this->enrol($this->ann, 'completed');
        $this->enrol($this->bob, 'in-progress');
        DB::table('sub_std_map')->insert([
            ['sub_institute_id' => 1, 'status' => 1, 'deleted_at' => null],
            ['sub_institute_id' => 1, 'status' => 0, 'deleted_at' => null],
            ['sub_institute_id' => 1, 'status' => 1, 'deleted_at' => '2026-12-01 00:00:00'],
        ]);

        $rings = $this->rings();

        $this->assertSame(['completion', 'coverage', 'catalogue'], array_keys($rings));
        $this->assertSame([1, 2, 50], [$rings['completion']['current'], $rings['completion']['total'], $rings['completion']['percent']], 'one of two enrolments is completed');
        $this->assertSame([1, 2, 50], [$rings['catalogue']['current'], $rings['catalogue']['total'], $rings['catalogue']['percent']], 'one of the two live courses is published');
    }
}
