<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\Areas\ProbationNoticeArea;
use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\People\DesignationGrades;
use App\Services\People\ProbationNoticePolicy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the new LEVEL of the area Probation and notice: the grade (the twin of `WiringLedgerProbationNoticeTest`, which flips the department level).
 *
 * Here nothing is faked: the lookup is the real one (the real source of a person's grade: the `level` of their `org_designation` row, read as a code of the organisation's saved grade list).
 * Each setting is set to two different values (cleaned by the area itself), each SAVED as the version of grade G2, and the reader the setting names is asked the same question twice for
 * person 1, a G2 person: the answers must differ, and the answer must say it came from `grade`. Person 2 is a G3 person and person 3 has no grade; neither is ever touched by G2's rule.
 */
class WiringLedgerProbationNoticeGradeTest extends TestCase
{
    private const T = 10;

    private const GRADE_CODE = 'g2';

    private const PERSON = 1;

    private const OTHER_GRADE_PERSON = 2;

    private const NO_GRADE_PERSON = 3;

    private const TODAY = '2027-04-01';

    private const JOINING = '2027-01-01';

    private const NOTICE_DATE = '2027-03-01';

    private ProbationNoticeArea $area;

    private PolicyStore $store;

    private ProbationNoticePolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        Schema::create('tbluser', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
        });
        Schema::create('org_designation', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('level')->default('');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamp('deleted_at')->nullable();
        });
        foreach ([self::PERSON, self::OTHER_GRADE_PERSON, self::NO_GRADE_PERSON] as $id) {
            DB::table('tbluser')->insert(['id' => $id, 'sub_institute_id' => self::T, 'department_id' => null]);
        }
        DB::table('org_designation')->insert([
            ['user_id' => self::PERSON, 'level' => 'G2', 'sub_institute_id' => self::T],
            ['user_id' => self::OTHER_GRADE_PERSON, 'level' => 'G3', 'sub_institute_id' => self::T],
        ]);

        $this->area = new ProbationNoticeArea();
        $this->store = new PolicyStore();

        $list = (new DesignationGradesArea())->normalise(self::T, ['grades' => [['grade' => 'G1'], ['grade' => 'G2'], ['grade' => 'G3']]]);
        $this->store->append(self::T, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $list, '2020-01-01', '2020-01-01', null, 1);

        $this->policy = new ProbationNoticePolicy(new Resolver($this->store, new DbSubjectFacts()));
    }

    // ── the cases ─────────────────────────────────────────────────────────────

    /**
     * setting key => [reader the setting names, value A, value B, what the reader is asked given the saved policy]
     *
     * @return array<string, array{0: string, 1: mixed, 2: mixed, 3: callable(array<string, mixed>): mixed}>
     */
    private function cases(): array
    {
        // the last day of the probation of someone who joins on 1 Jan 2027, under what is saved for person 1
        $probation = fn (array $clean) => ProbationNoticePolicy::probationEnd(self::JOINING, $this->saved($clean)['probation_months']);
        // the last working day of someone who gives notice on 1 Mar 2027, under what is saved for person 1
        $notice = fn (array $clean) => ProbationNoticePolicy::lastWorkingDay(self::NOTICE_DATE, $this->saved($clean)['notice_days']);

        return [
            'probation_months' => [ProbationNoticePolicy::class . '::probationEnd', 6, 3, $probation],
            'notice_days' => [ProbationNoticePolicy::class . '::lastWorkingDay', 30, 45, $notice],
        ];
    }

    /**
     * Save the cleaned policy as grade G2's own version (replacing any earlier flip), then ask the lookup for person 1.
     *
     * @param  array<string, mixed>  $clean
     * @return array{probation_months: ?int, notice_days: int, source: string}
     */
    private function saved(array $clean): array
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->where('scope_type', Scope::GRADE)->delete();   // the test's own reset; the application never deletes a version
        $this->store->append(self::T, ProbationNoticePolicy::AREA, Scope::GRADE, self::GRADE_CODE, Version::SET, $clean, self::TODAY, self::TODAY, null, 1);

        $answer = $this->policy->forPerson(self::T, self::PERSON, self::TODAY);
        $this->assertSame('grade', $answer['source'], 'the flipped version is read through the grade level');

        return $answer;
    }

    /**
     * The policy a flip starts from, with the one setting under test set to `$value`, cleaned by the area itself so only values a person could really save are ever used.
     *
     * @return array<string, mixed>
     */
    private function cleanWith(string $key, mixed $value): array
    {
        $payload = ['probation_months' => 6, 'notice_days' => 30];
        $payload[$key] = $value;

        return $this->area->normalise(self::T, $payload);
    }

    // ── the tests ─────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case_at_the_grade_level(): void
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

    /** @return array<string, array{0: string}> */
    public static function settingKeys(): array
    {
        $out = [];
        foreach ((new ProbationNoticeArea())->settings() as $setting) {
            $out[$setting->key] = [$setting->key];
        }

        return $out;
    }

    #[DataProvider('settingKeys')]
    public function test_flipping_a_setting_of_a_grade_changes_what_its_reader_does(string $key): void
    {
        [, $a, $b, $observe] = $this->cases()[$key];

        $withA = $observe($this->cleanWith($key, $a));
        $withB = $observe($this->cleanWith($key, $b));

        $this->assertNotEquals($withA, $withB, "setting {$key} of a grade to " . json_encode($a) . ' or ' . json_encode($b) . ' gives the same answer: nothing reads it');
    }

    public function test_the_answers_of_the_two_flips_are_the_hand_worked_dates(): void
    {
        [, $a, $b, $observe] = $this->cases()['probation_months'];
        $this->assertSame('2027-06-30', $observe($this->cleanWith('probation_months', $a)), '1 Jan + 6 months less a day');
        $this->assertSame('2027-03-31', $observe($this->cleanWith('probation_months', $b)), '1 Jan + 3 months less a day');

        [, $a, $b, $observe] = $this->cases()['notice_days'];
        $this->assertSame('2027-03-31', $observe($this->cleanWith('notice_days', $a)), '1 Mar + 30 days');
        $this->assertSame('2027-04-15', $observe($this->cleanWith('notice_days', $b)), '1 Mar + 45 days');
    }

    public function test_a_grades_version_reaches_only_the_people_of_that_grade(): void
    {
        $this->saved($this->cleanWith('probation_months', 3));

        $sameGrade = $this->policy->forPerson(self::T, self::PERSON, self::TODAY);
        $otherGrade = $this->policy->forPerson(self::T, self::OTHER_GRADE_PERSON, self::TODAY);
        $noGrade = $this->policy->forPerson(self::T, self::NO_GRADE_PERSON, self::TODAY);

        $this->assertSame(['probation_months' => 3, 'notice_days' => 30, 'source' => 'grade'], $sameGrade);
        $this->assertSame(ProbationNoticePolicy::defaults(), $otherGrade, 'a G3 person is not touched by a rule for G2');
        $this->assertSame(ProbationNoticePolicy::defaults(), $noGrade, 'a person with no grade is not touched by a rule for G2');
        $this->assertSame(ProbationNoticePolicy::defaults(), $this->policy->forPerson(self::T, null, self::TODAY), 'a candidate with no person yet is read at the organisation level only');
    }

    public function test_a_grade_rule_falls_back_to_the_organisation_for_everybody_else(): void
    {
        $everyone = $this->area->normalise(self::T, ['probation_months' => 12, 'notice_days' => 60]);
        $this->store->append(self::T, ProbationNoticePolicy::AREA, Scope::ORGANISATION, '', Version::SET, $everyone, self::TODAY, self::TODAY, null, 1);
        $this->saved($this->cleanWith('probation_months', 3));

        $this->assertSame(['probation_months' => 3, 'notice_days' => 30, 'source' => 'grade'], $this->policy->forPerson(self::T, self::PERSON, self::TODAY), 'the grade rule supplies the policy whole');
        $this->assertSame(['probation_months' => 12, 'notice_days' => 60, 'source' => 'organisation'], $this->policy->forPerson(self::T, self::OTHER_GRADE_PERSON, self::TODAY));
        $this->assertSame(['probation_months' => 12, 'notice_days' => 60, 'source' => 'organisation'], $this->policy->forPerson(self::T, self::NO_GRADE_PERSON, self::TODAY));
    }
}
