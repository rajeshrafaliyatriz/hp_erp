<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\ProbationNoticeArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\People\ProbationNoticePolicy;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Probation and notice (the twin of `WiringLedgerTest`, which is the Leave policy's).
 *
 * Each setting names the `Class::method` that obeys it. This test takes each setting, sets it to two different values (through the area's own cleaning, so both are values a person
 * could really save), SAVES each as a department's version, asks the lookup for a person of that department and then the named reader the same question twice: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a flip case whose setting no longer exists fails the same test,
 *   - a setting whose reader ignores it fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The two modules that call these readers (the onboarding journey, the exit case's notice default) are flipped the same way through the journey and through the route, in
 * `OnboardingProbationDefaultTest` and `NoticeDefaultEndpointTest`.
 */
class WiringLedgerProbationNoticeTest extends TestCase
{
    private const T = 10;

    /** Person 1 is in department 5; the version of each flip is saved for that department, so the flip goes through the Resolver and not around it. */
    private const PERSON = 1;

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

        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                return array_intersect_key([1 => ['department' => 5, 'category' => null]], array_flip($userIds));
            }
        };
        $this->area = new ProbationNoticeArea();
        $this->store = new PolicyStore();
        $this->policy = new ProbationNoticePolicy(new Resolver($this->store, $facts));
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
     * Save the cleaned policy as department 5's own version (replacing any earlier flip), then ask the lookup for person 1.
     *
     * @param  array<string, mixed>  $clean
     * @return array{probation_months: ?int, notice_days: int, source: string}
     */
    private function saved(array $clean): array
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->delete();   // the test's own reset; the application never deletes a version
        $this->store->append(self::T, ProbationNoticePolicy::AREA, Scope::DEPARTMENT, '5', Version::SET, $clean, self::TODAY, self::TODAY, null, 1);

        $answer = $this->policy->forPerson(self::T, self::PERSON, self::TODAY);
        $this->assertSame('department', $answer['source'], 'the flipped version is read through the department level');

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

    public function test_every_reader_a_setting_names_exists_including_the_two_modules_that_obey_it(): void
    {
        $named = [];
        foreach ($this->area->settings() as $setting) {
            $this->assertNotSame([], $setting->readers, "{$setting->key} names a reader");
            foreach ($setting->readers as $reader) {
                $this->assertTrue(ProbationNoticeArea::readerExists($reader), "{$reader} exists");
                $named[] = $reader;
            }
        }

        $this->assertContains('App\Services\Talent\OnboardingJourneyFactory::withProbationDefault', $named, 'the onboarding journey is a named reader of the probation length');
        $this->assertContains('App\Http\Controllers\Api\Offboarding\NoticeDefaultController::show', $named, 'the exit case\'s notice default is a named reader of the notice period');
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
    public function test_flipping_a_setting_changes_what_its_reader_does(string $key): void
    {
        [, $a, $b, $observe] = $this->cases()[$key];

        $withA = $observe($this->cleanWith($key, $a));
        $withB = $observe($this->cleanWith($key, $b));

        $this->assertNotEquals($withA, $withB, "setting {$key} to " . json_encode($a) . ' or ' . json_encode($b) . ' gives the same answer: nothing reads it');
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

    public function test_having_a_probation_length_and_having_none_are_different_answers(): void
    {
        [, , , $observe] = $this->cases()['probation_months'];

        $this->assertSame('2027-06-30', $observe($this->cleanWith('probation_months', 6)));
        $this->assertNull($observe($this->cleanWith('probation_months', null)), 'no length: no end date');
    }

    public function test_the_same_value_gives_the_same_answer_so_a_difference_is_the_settings(): void
    {
        foreach ($this->cases() as $key => [, $a, , $observe]) {
            $this->assertEquals($observe($this->cleanWith($key, $a)), $observe($this->cleanWith($key, $a)), "{$key}: the reader is steady for one value");
        }
    }
}
