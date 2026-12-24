<?php

namespace Tests\Unit\MasterSetup;

use App\Console\Commands\ScanCertificationExpiry;
use App\Domain\MasterSetup\Areas\CredentialRemindersArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\Api\Competency\CertificationController;
use App\Http\Controllers\Api\Competency\MyCertificationsController;
use App\Http\Controllers\Api\LmsLearningController;
use App\Services\Competency\CommandCenterService;
use App\Services\Competency\CredentialWindows;
use App\Services\Competency\ProficiencyService;
use App\Services\Dashboard\DashboardActivityFeed;
use App\Services\Dashboard\HrDashboardService;
use App\Services\Dashboard\MeDashboardService;
use App\Services\Dashboard\WorkforceMetricsService;
use App\Support\Competency\CertificationCompliance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Credential reminders (the twin of `WiringLedgerCapabilityScaleTest`).
 *
 * Each setting names the `Class::method` list that obeys it. This test takes each setting, sets it to two different values (through the area's own cleaning, so both are values a person
 * could really save), SAVES each as the organisation's version, and asks EVERY reader the setting names the same question twice: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a reader a setting names that this test does not flip (and one it flips that the setting does not name) fails `test_each_setting_is_flipped_through_exactly_the_readers_it_names`,
 *   - a reader that ignores its setting fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The readers are the real ones, in the world they run in (in-memory sqlite): the lookup and the compliance ladder, the register's list, tiles, filters, Compliance tab and second tab, the
 * person's own page, the capability dashboard's work queue, the HR dashboard's Action Center, the home widget, the learning certificate list, and the real `certifications:scan-expiry`.
 * Every one is asked about ONE credential: with 60 days left for "expiring soon" and with 10 days left for the reminders.
 *
 * The organisation under test is T. Where a reader is private (the dashboards) it is reached by reflection: the method the setting names is the one that is called.
 */
class WiringLedgerCredentialRemindersTest extends TestCase
{
    /** The organisation under test: a sentinel; every table below is this test's own in-memory one. */
    public const T = 7701;

    private const HOLDER = 63;

    /** A day long before any test run, so the saved version is in force whatever today is. */
    private const LONG_AGO = '2020-01-01';

    private CredentialRemindersArea $area;

    private PolicyStore $store;

    private CredentialWindows $windows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        $this->area = new CredentialRemindersArea();
        $this->store = new PolicyStore();
        // the very object the readers get from the container: forgetting its answers is what a new request would do
        $this->windows = app(CredentialWindows::class);
    }

    /** The register, the learning list, the people and the dashboards' tables, one superset of the columns the readers touch; and the event store the sweep writes to. */
    private function buildWorld(): void
    {
        Schema::create('s_competency_certifications', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('name');
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('requirement_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('issuing_body')->nullable();
            $t->string('certification_type')->nullable();
            $t->string('credential_id')->nullable();
            $t->string('status', 30)->default('valid');
            $t->string('verification_status', 30)->nullable();
            $t->date('issued_date')->nullable();
            $t->date('expiry_date')->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('verified_by')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_certification_requirements', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name')->nullable();
            $t->string('jobrole')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->boolean('is_mandatory')->default(false);
            $t->string('status', 30)->default('active');
            $t->unsignedInteger('renewal_reminder_days')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_evidence', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('certification_id')->nullable();
            $t->string('title')->nullable();
            $t->string('evidence_type')->nullable();
            $t->string('file_name')->nullable();
            $t->string('file_path')->nullable();
            $t->string('link')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_assessments', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('status')->nullable();
            $t->string('review_status')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_development_plans', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('status')->nullable();
            $t->string('approval_status')->nullable();
            $t->unsignedBigInteger('approver_id')->nullable();
            $t->date('due_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('allocated_standards')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('tbluser')->insert(['id' => self::HOLDER, 'sub_institute_id' => self::T, 'first_name' => 'Asha', 'last_name' => 'Rao', 'employee_no' => 'E63']);

        Schema::create('lms_certificates', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('course_id')->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('certificate_number')->nullable();
            $t->string('course_title')->nullable();
            $t->string('name')->nullable();
            $t->text('description')->nullable();
            $t->text('tags')->nullable();
            $t->string('verification_code')->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('supersedes')->nullable();
            $t->unsignedBigInteger('superseded_by')->nullable();
            $t->timestamp('reissued_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('sub_std_map', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('display_image')->nullable();
            $t->string('subject_category')->nullable();
        });
        Schema::create('s_users_skills', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('title')->nullable();
        });
        // MariaDB's CONCAT_WS, which the learning list's query uses and this sqlite does not have
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT_WS', fn (...$parts) => implode((string) array_shift($parts), array_filter($parts, fn ($p) => $p !== null)), -1);

        // the event store the sweep writes to (the same shape CertificationReminderWindowsTest uses)
        Schema::create('g2g_event', function ($t) {
            $t->bigIncrements('id');
            $t->string('event_uuid');
            $t->string('type');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type');
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->text('payload');
            $t->text('metadata')->nullable();
            $t->string('correlation_id')->nullable();
            $t->string('causation_id')->nullable();
            $t->string('idempotency_key')->nullable();
            $t->string('occurred_at');
            $t->string('recorded_at');
            $t->unique(['sub_institute_id', 'idempotency_key'], 'uq_event_idem');
        });
    }

    // ── the world and a version ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** The one credential every reader is asked about: valid, held by 63, lapsing in `$daysLeft` days (credential 1, and the learning certificate 1 with the same date). */
    private function lapsingIn(int $daysLeft): void
    {
        foreach (['s_competency_certifications', 'lms_certificates', 'g2g_event'] as $table) {
            DB::table($table)->delete();
        }
        $expiry = now()->addDays($daysLeft);

        DB::table('s_competency_certifications')->insert([
            'id' => 1, 'sub_institute_id' => self::T, 'user_id' => self::HOLDER, 'name' => 'Safety first', 'status' => 'valid', 'verification_status' => 'verified',
            'issued_date' => '2025-01-01', 'expiry_date' => $expiry->toDateString(), 'created_at' => '2025-01-01 10:00:00',
        ]);
        DB::table('lms_certificates')->insert([
            'id' => 1, 'sub_institute_id' => self::T, 'user_id' => self::HOLDER, 'certificate_number' => 'C-1', 'course_title' => 'Safety course', 'status' => 'issued',
            'issued_at' => '2025-01-01 10:00:00', 'expires_at' => $expiry->copy()->endOfDay()->toDateTimeString(),
        ]);
    }

    /**
     * Save the cleaned windows as the organisation's own version (replacing any earlier flip), then check the lookup sees it.
     *
     * @param  array<string, mixed>  $clean
     */
    private function saved(array $clean): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->delete();   // the test's own reset; the application never deletes a version
        $this->store->append(self::T, CredentialWindows::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::LONG_AGO, self::LONG_AGO, null, 1);
        $this->windows->forget();   // what a new request would do

        $this->assertSame('organisation', $this->windows->for(self::T)['source'], 'the flipped version is read through the organisation level');
    }

    /**
     * The windows a flip starts from, with the one setting under test set to `$value`, cleaned by the area itself so only values a person could really save are ever used. The other
     * setting is chosen so both flipped values fit it (the first reminder cannot be more days than the window).
     *
     * @return array<string, mixed>
     */
    private function cleanWith(string $key, mixed $value): array
    {
        $payload = $key === 'expiring_days'
            ? ['expiring_days' => $value, 'reminder_days' => [30, 14]]
            : ['expiring_days' => 90, 'reminder_days' => $value];

        return $this->area->normalise(self::T, $payload);
    }

    // ── the readers, each asked its own question ──────────────────────────────────────────────────────────────────────────────────

    private function register(): CertificationController
    {
        return new class extends CertificationController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => WiringLedgerCredentialRemindersTest::T, 'user_id' => 28];
            }
        };
    }

    /** The person's own page, asked as the holder. */
    private function myPage(): MyCertificationsController
    {
        return new class extends MyCertificationsController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => WiringLedgerCredentialRemindersTest::T, 'user_id' => 63];
            }
        };
    }

    /** The learning list, asked as an administrator of T (the token and the profile are the one thing taken out: they are what the other tests of this controller prove). */
    private function learning(): LmsLearningController
    {
        return new class extends LmsLearningController {
            protected function guardLmsToken(Request $request)
            {
                return null;
            }

            protected function guardLmsProfile(Request $request, array $allowed, string $message)
            {
                return null;
            }

            protected function lmsTenantId(Request $request): ?int
            {
                return WiringLedgerCredentialRemindersTest::T;
            }

            protected function contextUserId(Request $request): ?int
            {
                return 63;
            }
        };
    }

    private function viaExpiringDays(int $daysLeft): int
    {
        return $this->windows->expiringDays(self::T);
    }

    private function viaWarningDays(int $daysLeft): int
    {
        return $this->windows->warningDays(self::T);
    }

    private function viaCompliance(int $daysLeft): int
    {
        return CertificationCompliance::expiringDays(self::T);
    }

    /** What the ladder says about a credential with `$daysLeft` days left: the whole answer (key and the words with the window in them). */
    private function viaState(int $daysLeft): array
    {
        return CertificationCompliance::state((object) ['status' => 'valid', 'expiry_date' => now()->addDays($daysLeft)->toDateString()], self::T);
    }

    /** @return array<string, mixed> */
    private function viaIndex(int $daysLeft): array
    {
        $this->lapsingIn($daysLeft);
        $row = $this->register()->index(Request::create('/competency/certifications', 'GET'))->getData(true)['data'][0];

        return [$row['compliance_key'], $row['compliance_reason']];
    }

    /** @return array<string, mixed> */
    private function viaMetrics(int $daysLeft): array
    {
        $this->lapsingIn($daysLeft);
        $data = $this->register()->metrics(Request::create('/competency/certifications/metrics', 'GET'))->getData(true)['data'];

        return [$data['expiring_soon'], $data['expiring_window_days']];
    }

    private function viaFilters(int $daysLeft): string
    {
        $this->lapsingIn($daysLeft);
        $windows = $this->register()->filters(Request::create('/competency/certifications/filters', 'GET'))->getData(true)['data']['expiry_windows'];

        return $windows[0]['label'];
    }

    /** @return array<string, mixed> */
    private function viaComplianceTab(int $daysLeft): array
    {
        $this->lapsingIn($daysLeft);
        $data = $this->register()->compliance(Request::create('/competency/certifications/1/compliance', 'GET'), 1)->getData(true)['data'];

        return [$data['compliance_key'], $data['window_days'], $data['holder']['expiring']];
    }

    /** @return array<string, mixed> */
    private function viaCourseCertificates(int $daysLeft): array
    {
        $this->lapsingIn($daysLeft);
        $answer = $this->register()->courseCertificates(Request::create('/competency/certifications/course-certificates', 'GET'))->getData(true);

        return [$answer['meta']['warning_days'], $answer['data'][0]['expiry_state']];
    }

    /** @return array<string, mixed> */
    private function viaMyPage(int $daysLeft): array
    {
        $this->lapsingIn($daysLeft);
        $answer = $this->myPage()->index(Request::create('/competency/my-certifications', 'GET'))->getData(true);

        return [$answer['summary']['expiring'], $answer['meta']['window_days'], $answer['data'][0]['compliance_key']];
    }

    /** @return array<string, mixed> the capability dashboard's "expiring" queue: its words and its count */
    private function viaWorkQueue(int $daysLeft): array
    {
        $this->lapsingIn($daysLeft);
        $service = new class(app(WorkforceMetricsService::class), app(ProficiencyService::class)) extends CommandCenterService {
            public function tableExists(string $table): bool
            {
                return false;   // information_schema is MariaDB's; the queue that asks is about course requests, not credentials
            }
        };
        $queues = (new ReflectionMethod($service, 'workQueues'))->invoke($service, self::T, null, null, null);
        $queue = array_values(array_filter($queues, static fn (array $q): bool => $q['key'] === 'expiring_certifications'))[0];

        return [$queue['label'], $queue['count']];
    }

    private function viaActionCenter(int $daysLeft): int
    {
        $this->lapsingIn($daysLeft);
        $workforce = $this->createMock(WorkforceMetricsService::class);
        $workforce->method('blockedTasks')->willReturn(0);
        $service = new HrDashboardService($workforce, $this->createMock(DashboardActivityFeed::class), $this->createMock(CommandCenterService::class));

        $rows = (new ReflectionMethod($service, 'actionCenter'))->invoke($service, self::T, '2026-2027', ['breakdown' => []]);

        return array_values(array_filter($rows, static fn (array $r): bool => $r['key'] === 'expiring_certifications'))[0]['count'];
    }

    private function viaHomeWidget(int $daysLeft): int
    {
        $this->lapsingIn($daysLeft);

        return app(MeDashboardService::class)->certifications(self::T, self::HOLDER)['expiring_90d'];
    }

    /** @return array<string, mixed> */
    private function viaLearningList(int $daysLeft): array
    {
        $this->lapsingIn($daysLeft);
        $answer = $this->learning()->certificates(Request::create('/api/lms/learning/certificates', 'GET', ['scope' => 'all']))->getData(true);

        return [$answer['meta']['warning_days'], $answer['data'][0]['expiry_state']];
    }

    /** @return list<int> */
    private function viaReminderDays(int $daysLeft): array
    {
        return $this->windows->reminderDays(self::T);
    }

    private function viaReminderFor(int $daysLeft): ?int
    {
        return CredentialWindows::reminderFor($daysLeft, $this->windows->reminderDays(self::T));
    }

    /** The real sweep, for the one credential: the events it recorded (their keys carry the window). */
    private function viaSweep(int $daysLeft): string
    {
        $this->lapsingIn($daysLeft);
        Artisan::call('certifications:scan-expiry', ['--tenant' => self::T, '--no-expired' => true]);

        $keys = DB::table('g2g_event')->pluck('idempotency_key')->all();
        sort($keys);

        return implode(',', $keys);
    }

    // ── the cases ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * setting key => value A, value B, the days left the readers are asked about (between the two) and every reader the setting names with what it is asked, given those days
     *
     * @return array<string, array{a: mixed, b: mixed, probe: int, readers: array<string, callable(int): mixed>}>
     */
    private function cases(): array
    {
        $register = CertificationController::class;

        return [
            // 60 days left is expiring soon when the window is 90 and fine when it is 45
            'expiring_days' => ['a' => 90, 'b' => 45, 'probe' => 60, 'readers' => [
                CredentialWindows::class . '::expiringDays' => fn (int $d) => $this->viaExpiringDays($d),
                CredentialWindows::class . '::warningDays' => fn (int $d) => $this->viaWarningDays($d),
                CertificationCompliance::class . '::expiringDays' => fn (int $d) => $this->viaCompliance($d),
                CertificationCompliance::class . '::state' => fn (int $d) => $this->viaState($d),
                $register . '::index' => fn (int $d) => $this->viaIndex($d),
                $register . '::metrics' => fn (int $d) => $this->viaMetrics($d),
                $register . '::filters' => fn (int $d) => $this->viaFilters($d),
                $register . '::compliance' => fn (int $d) => $this->viaComplianceTab($d),
                $register . '::courseCertificates' => fn (int $d) => $this->viaCourseCertificates($d),
                MyCertificationsController::class . '::index' => fn (int $d) => $this->viaMyPage($d),
                CommandCenterService::class . '::workQueues' => fn (int $d) => $this->viaWorkQueue($d),
                HrDashboardService::class . '::actionCenter' => fn (int $d) => $this->viaActionCenter($d),
                MeDashboardService::class . '::certifications' => fn (int $d) => $this->viaHomeWidget($d),
                LmsLearningController::class . '::certificates' => fn (int $d) => $this->viaLearningList($d),
            ]],
            // 10 days left is in the 30-day reminder on 90 / 60 / 30 and in the 14-day one on 60 / 14
            'reminder_days' => ['a' => [90, 60, 30], 'b' => [60, 14], 'probe' => 10, 'readers' => [
                CredentialWindows::class . '::reminderDays' => fn (int $d) => $this->viaReminderDays($d),
                CredentialWindows::class . '::reminderFor' => fn (int $d) => $this->viaReminderFor($d),
                ScanCertificationExpiry::class . '::handle' => fn (int $d) => $this->viaSweep($d),
            ]],
        ];
    }

    // ── the tests ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case(): void
    {
        $declared = array_map(static fn (SettingDef $s) => $s->key, $this->area->settings());
        $cased = array_keys($this->cases());

        sort($declared);
        sort($cased);

        $this->assertSame($declared, $cased, 'a setting added to the area needs a flip case here (and a reader); a flip case for a setting that is gone must go');
        $this->assertSame(['expiring_days', 'reminder_days'], $declared);
    }

    public function test_each_setting_is_flipped_through_exactly_the_readers_it_names(): void
    {
        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting;
        }

        foreach ($this->cases() as $key => $case) {
            $named = $byKey[$key]->readers;
            $flipped = array_keys($case['readers']);
            sort($named);
            sort($flipped);

            $this->assertSame($named, $flipped, "{$key}: every reader it names is flipped here, and nothing is flipped that it does not name");
        }
    }

    public function test_every_reader_a_setting_names_exists(): void
    {
        foreach ($this->area->settings() as $setting) {
            $this->assertNotSame([], $setting->readers, "{$setting->key} names a reader");
            foreach ($setting->readers as $reader) {
                $this->assertTrue(CredentialRemindersArea::readerExists($reader), "{$reader} exists");
            }
        }
        $this->assertSame([], $this->area->missingReaders());
    }

    /** @return array<string, array{0: string}> */
    public static function settingKeys(): array
    {
        $out = [];
        foreach ((new CredentialRemindersArea())->settings() as $setting) {
            $out[$setting->key] = [$setting->key];
        }

        return $out;
    }

    #[DataProvider('settingKeys')]
    public function test_flipping_a_setting_changes_what_its_reader_does(string $key): void
    {
        $case = $this->cases()[$key];

        foreach ($case['readers'] as $reader => $observe) {
            $this->saved($this->cleanWith($key, $case['a']));
            $withA = $observe($case['probe']);
            $this->saved($this->cleanWith($key, $case['b']));
            $withB = $observe($case['probe']);

            $this->assertNotEquals($withA, $withB, "setting {$key} to " . json_encode($case['a']) . ' or ' . json_encode($case['b']) . " gives the same answer from {$reader}: nothing reads it");
        }
    }

    public function test_the_same_value_gives_the_same_answer_so_a_difference_is_the_settings(): void
    {
        foreach ($this->cases() as $key => $case) {
            foreach ($case['readers'] as $reader => $observe) {
                $this->saved($this->cleanWith($key, $case['a']));
                $first = $observe($case['probe']);
                $this->saved($this->cleanWith($key, $case['a']));

                $this->assertEquals($first, $observe($case['probe']), "{$key} through {$reader}: the reader is steady for one value");
            }
        }
    }

    public function test_the_answers_of_the_window_flips_are_the_hand_worked_ones(): void
    {
        // 60 days left: expiring soon when the window is 90, fine when it is 45
        $this->saved($this->cleanWith('expiring_days', 90));
        $this->assertSame(['expiring', 'Expires within 90 days'], $this->viaIndex(60));
        $this->assertSame([1, 90], $this->viaMetrics(60));
        $this->assertSame('Expiring soon (next 90 days)', $this->viaFilters(60));
        $this->assertSame('expiring', $this->viaComplianceTab(60)[0]);
        $this->assertSame([90, 'expiring'], $this->viaCourseCertificates(60));
        $this->assertSame([1, 90, 'expiring'], $this->viaMyPage(60));
        $this->assertSame(['Expiring Certifications (90 Days)', 1], $this->viaWorkQueue(60));
        $this->assertSame(1, $this->viaActionCenter(60));
        $this->assertSame(1, $this->viaHomeWidget(60));
        $this->assertSame([90, 'expiring'], $this->viaLearningList(60));

        $this->saved($this->cleanWith('expiring_days', 45));
        $this->assertSame(['compliant', 'Credential is valid'], $this->viaIndex(60));
        $this->assertSame([0, 45], $this->viaMetrics(60));
        $this->assertSame('Expiring soon (next 45 days)', $this->viaFilters(60));
        $this->assertSame('compliant', $this->viaComplianceTab(60)[0]);
        $this->assertSame([45, 'active'], $this->viaCourseCertificates(60));
        $this->assertSame([0, 45, 'compliant'], $this->viaMyPage(60));
        $this->assertSame(['Expiring Certifications (45 Days)', 0], $this->viaWorkQueue(60));
        $this->assertSame(0, $this->viaActionCenter(60));
        $this->assertSame(0, $this->viaHomeWidget(60));
        $this->assertSame([45, 'active'], $this->viaLearningList(60));

        // and the edge itself: a credential exactly 45 days from lapsing is on the window, 46 is not
        $this->assertSame('expiring', $this->viaState(45)['key']);
        $this->assertSame('compliant', $this->viaState(46)['key']);
    }

    public function test_the_answers_of_the_reminder_flips_are_the_hand_worked_ones(): void
    {
        $this->saved($this->cleanWith('reminder_days', [90, 60, 30]));
        $this->assertSame([90, 60, 30], $this->viaReminderDays(10));
        $this->assertSame(30, $this->viaReminderFor(10));
        $this->assertSame('certification.expiring:' . self::T . ':1:30', $this->viaSweep(10));
        $this->assertSame('certification.expiring:' . self::T . ':1:60', $this->viaSweep(45));

        $this->saved($this->cleanWith('reminder_days', [60, 14]));
        $this->assertSame(14, $this->viaReminderFor(10));
        $this->assertSame('certification.expiring:' . self::T . ':1:14', $this->viaSweep(10), 'a 14-day reminder, and no 30 or 90');
        $this->assertSame('', $this->viaSweep(70), 'there is no 90-day reminder here: 70 days left has crossed none');
    }

    public function test_nothing_saved_the_readers_say_exactly_what_they_said_before_this_area_existed(): void
    {
        // no version at all: the lookup says the defaults, and every published number is today's
        $this->assertSame('default', $this->windows->for(self::T)['source']);

        $this->assertSame(90, $this->viaExpiringDays(60));
        $this->assertSame(['expiring', 'Expires within 90 days'], $this->viaIndex(60));
        $this->assertSame([1, 90], $this->viaMetrics(60));
        $this->assertSame('Expiring soon (next 90 days)', $this->viaFilters(60));
        $this->assertSame(['Expiring Certifications (90 Days)', 1], $this->viaWorkQueue(60));
        $this->assertSame([1, 90, 'expiring'], $this->viaMyPage(60));
        $this->assertSame(1, $this->viaActionCenter(60));
        $this->assertSame(1, $this->viaHomeWidget(60));

        // the learning list keeps the installation's own setting
        $this->assertSame(90, $this->viaWarningDays(60));
        config(['lms.certificate_warning_days' => 120]);
        $this->assertSame([120, 'expiring'], $this->viaLearningList(100), 'an operations override of the installation is still honoured');
        $this->assertSame([120, 'expiring'], $this->viaCourseCertificates(100));

        // the sweep: 90 / 60 / 30
        $this->assertSame([90, 60, 30], $this->viaReminderDays(10));
        $this->assertSame('certification.expiring:' . self::T . ':1:90', $this->viaSweep(80));
        $this->assertSame('certification.expiring:' . self::T . ':1:30', $this->viaSweep(10));
        $this->assertSame('', $this->viaSweep(91));

        // the ladder with and without an organisation says the same thing
        $row = (object) ['status' => 'valid', 'expiry_date' => now()->addDays(75)->toDateString()];
        $this->assertSame(CertificationCompliance::state($row), CertificationCompliance::state($row, self::T));
        $this->assertSame(CertificationCompliance::state($row), CertificationCompliance::state($row, 0), 'a caller with no organisation gets the default');
    }

    public function test_the_wiring_ledger_command_lists_every_reader_of_the_area_and_names_this_class_as_its_flip_test(): void
    {
        $exit = Artisan::call('master-setup:wiring', ['--csv' => true]);
        $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => str_starts_with($line, '"capability.credential_reminders"')));

        $pairs = 0;
        foreach ($this->area->settings() as $setting) {
            $pairs += count($setting->readers);
        }

        $this->assertIsInt($exit);
        $this->assertCount($pairs, $lines, 'one line for every setting and reader');
        foreach ($lines as $line) {
            $this->assertStringContainsString('","yes","WiringLedgerCredentialRemindersTest::test_flipping_a_setting_changes_what_its_reader_does with data set "', $line, 'the reader exists and the flip test is named');
        }
    }
}
