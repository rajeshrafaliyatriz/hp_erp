<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\HiringStagesArea;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Http\Controllers\Api\TalentDashboardController;
use App\Http\Controllers\talent\HiringStagesController;
use App\Http\Controllers\talent\talent_jobapplicationcontroller;
use App\Http\Controllers\talent\TalentAcquisition\CandidateDropoffController;
use App\Services\Competency\CommandCenterService;
use App\Services\Dashboard\DashboardActivityFeed;
use App\Services\Dashboard\HrDashboardService;
use App\Services\Dashboard\WorkforceMetricsService;
use App\Services\Talent\ApplicationTrackingService;
use App\Services\Talent\HiringStages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Support\BuildsHiringStagesWorld;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Hiring stages (the twin of `WiringLedgerCapabilityScaleTest`).
 *
 * Each setting is the word of one stage and names the `Class::method` list that shows it. This test takes each setting, sets it to two different words (through the area's own cleaning, so
 * both are words a person could really save), SAVES each as the organisation's version, and asks EVERY reader the setting names what that stage is called: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a reader a setting names that this test does not flip (and one it flips that the setting does not name) fails `test_each_setting_is_flipped_through_exactly_the_readers_it_names`,
 *   - a reader that ignores its setting fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The readers are the real ones, in the world they run in (in-memory sqlite, real tokens, the real routes and their middleware): the lookup, the board's endpoint, the application list the
 * board draws its columns from, the drop-off analytics, the candidate's own timeline, the Talent dashboard's pipeline and the HR dashboard's funnel. The Talent dashboard's `index` builds six
 * sections out of tables this world does not need, so its hiring pipeline is observed through `pipeline`, the method it calls for it (`test_the_talent_dashboard_builds_its_pipeline_with_pipeline`
 * pins that).
 */
class WiringLedgerHiringStagesTest extends TestCase
{
    use BuildsHiringStagesWorld;

    private HiringStagesArea $area;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHiringStagesWorld();

        $this->area = new HiringStagesArea();
        $this->token = $this->hsToken($this->hsPerson('Hema', 19));
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    // ── saving a version ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Save one stage's word as the organisation's own version (replacing any earlier flip), then check the lookup sees it. */
    private function saved(string $stage, string $word): void
    {
        $this->hsSave([$stage => $word]);

        $this->assertSame('organisation', app(HiringStages::class)->for(self::HS_T)['source'], 'the flipped version is read through the organisation level');
    }

    // ── the readers, each asked what a stage is called ────────────────────────────────────────────────────────────────────────────

    private function viaLabels(string $stage): string
    {
        return app(HiringStages::class)->labels(self::HS_T)[$stage];
    }

    private function viaLabelOf(string $stage): string
    {
        return app(HiringStages::class)->labelOf(self::HS_T, $stage);
    }

    private function viaStages(string $stage): string
    {
        return array_values(array_filter(app(HiringStages::class)->stages(self::HS_T), static fn (array $s): bool => $s['key'] === $stage))[0]['label'];
    }

    /** @return array<string, mixed> the decoded answer of a request carrying the recruiter's token, through the real route and its middleware */
    private function routeAnswer(string $method, string $uri): array
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])->json($method, $uri);
        $response->assertOk();

        return $response->json();
    }

    /** The board's endpoint (`GET /api/talent/hiring-stages`). */
    private function viaEndpoint(string $stage): string
    {
        $stages = $this->routeAnswer('GET', '/api/talent/hiring-stages')['data']['stages'];

        return array_values(array_filter($stages, static fn (array $s): bool => $s['key'] === $stage))[0]['label'];
    }

    /** The application list the board draws its columns from (`GET /api/job-applications`): `options.stages`. */
    private function viaApplicationList(string $stage): string
    {
        $answer = $this->routeAnswer('GET', '/api/job-applications?' . http_build_query(['type' => 'API', 'token' => $this->token, 'sub_institute_id' => self::HS_T]));

        return array_values(array_filter($answer['options']['stages'], static fn (array $s): bool => $s['key'] === $stage))[0]['label'];
    }

    /** The drop-off analytics (`POST /api/talent-acquisition/dropoff`): the seven buckets are in the fixed order, each under its stage's word. */
    private function viaDropoff(string $stage): string
    {
        return $this->routeAnswer('POST', '/api/talent-acquisition/dropoff')['data'][array_search($stage, HiringStages::STAGES, true)]['stage'];
    }

    /** The candidate's own timeline: five coarser stages, of which the organisation's word replaces only the ones it has named. */
    private function viaTracking(string $stage): string
    {
        $timeline = app(ApplicationTrackingService::class)->timeline('Pending Review', self::HS_T);

        return $timeline['stages'][array_search($stage, array_values(ApplicationTrackingService::STAGE_KEYS), true)]['name'];
    }

    /** The Talent dashboard's hiring pipeline: the step that counts a stage, by its own key. */
    private function viaPipeline(string $stage): string
    {
        $controller = new TalentDashboardController();
        $pipeline = (new ReflectionMethod($controller, 'pipeline'))->invoke($controller, Request::create('/api/talent/dashboard', 'GET'), self::HS_T);
        $key = ['screened' => 'screening', 'interview' => 'interview', 'offer' => 'offer', 'hired' => 'hired'][$stage];

        return array_values(array_filter($pipeline['stages'], static fn (array $s): bool => $s['key'] === $key))[0]['label'];
    }

    /** The HR dashboard's funnel: the step that counts a stage, by its own key. */
    private function viaFunnel(string $stage): string
    {
        $workforce = $this->createMock(WorkforceMetricsService::class);
        $service = new HrDashboardService($workforce, $this->createMock(DashboardActivityFeed::class), $this->createMock(CommandCenterService::class));
        $key = ['screened' => 'screening', 'interview' => 'interview', 'hired' => 'hired'][$stage];

        return array_values(array_filter($service->talentFunnel(self::HS_T), static fn (array $s): bool => $s['key'] === $key))[0]['name'];
    }

    // ── the cases ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * setting key => word A, word B (both different from every standard word, so a reader that ignores the setting and says the standard word cannot pass) and every reader the setting names
     * with what it is asked, given the stage
     *
     * @return array<string, array{a: string, b: string, readers: array<string, callable(): mixed>}>
     */
    private function cases(): array
    {
        $words = [
            'applied' => ['Received', 'New'], 'screened' => ['Reviewed', 'Checked'], 'assessment' => ['Test', 'Evaluation'], 'interview' => ['Meeting', 'Talk'],
            'offer' => ['Proposal', 'Package'], 'hired' => ['Joined', 'Onboard'], 'rejected' => ['Declined', 'Closed'],
        ];

        $cases = [];
        foreach (HiringStages::STAGES as $stage) {
            $readers = [
                HiringStages::class . '::labels' => fn () => $this->viaLabels($stage),
                HiringStages::class . '::labelOf' => fn () => $this->viaLabelOf($stage),
                HiringStages::class . '::stages' => fn () => $this->viaStages($stage),
                HiringStagesController::class . '::index' => fn () => $this->viaEndpoint($stage),
                talent_jobapplicationcontroller::class . '::index' => fn () => $this->viaApplicationList($stage),
                CandidateDropoffController::class . '::getDropoff' => fn () => $this->viaDropoff($stage),
            ];
            // the candidate's page has five stages (no Hired, no Rejected); the Talent dashboard's pipeline names four steps and the HR dashboard's funnel three
            if (in_array($stage, ['applied', 'screened', 'assessment', 'interview', 'offer'], true)) {
                $readers[ApplicationTrackingService::class . '::timeline'] = fn () => $this->viaTracking($stage);
            }
            if (in_array($stage, ['screened', 'interview', 'offer', 'hired'], true)) {
                $readers[TalentDashboardController::class . '::pipeline'] = fn () => $this->viaPipeline($stage);
            }
            if (in_array($stage, ['screened', 'interview', 'hired'], true)) {
                $readers[HrDashboardService::class . '::talentFunnel'] = fn () => $this->viaFunnel($stage);
            }

            $cases['labels.' . $stage] = ['a' => $words[$stage][0], 'b' => $words[$stage][1], 'readers' => $readers];
        }

        return $cases;
    }

    // ── the tests ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case(): void
    {
        $declared = array_map(static fn (SettingDef $s) => $s->key, $this->area->settings());
        $cased = array_keys($this->cases());

        sort($declared);
        sort($cased);

        $this->assertSame($declared, $cased, 'a setting added to the area needs a flip case here (and a reader); a flip case for a setting that is gone must go');
        $this->assertSame(['labels.applied', 'labels.assessment', 'labels.hired', 'labels.interview', 'labels.offer', 'labels.rejected', 'labels.screened'], $declared);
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
                $this->assertTrue(HiringStagesArea::readerExists($reader), "{$reader} exists");
            }
        }
        $this->assertSame([], $this->area->missingReaders());
    }

    /** @return array<string, array{0: string}> */
    public static function settingKeys(): array
    {
        $out = [];
        foreach ((new HiringStagesArea())->settings() as $setting) {
            $out[$setting->key] = [$setting->key];
        }

        return $out;
    }

    #[DataProvider('settingKeys')]
    public function test_flipping_a_setting_changes_what_its_reader_does(string $key): void
    {
        $case = $this->cases()[$key];
        $stage = substr($key, strlen('labels.'));

        foreach ($case['readers'] as $reader => $observe) {
            $this->saved($stage, $case['a']);
            $withA = $observe();
            $this->saved($stage, $case['b']);
            $withB = $observe();

            $this->assertNotEquals($withA, $withB, "setting {$key} to {$case['a']} or {$case['b']} gives the same answer from {$reader}: nothing reads it");
        }
    }

    public function test_the_same_value_gives_the_same_answer_so_a_difference_is_the_settings(): void
    {
        foreach ($this->cases() as $key => $case) {
            $stage = substr($key, strlen('labels.'));
            foreach ($case['readers'] as $reader => $observe) {
                $this->saved($stage, $case['a']);
                $first = $observe();
                $this->saved($stage, $case['a']);

                $this->assertEquals($first, $observe(), "{$key} through {$reader}: the reader is steady for one value");
            }
        }
    }

    public function test_the_answers_of_the_flips_are_the_words_that_were_saved(): void
    {
        foreach ($this->cases() as $key => $case) {
            $stage = substr($key, strlen('labels.'));
            foreach (['a', 'b'] as $which) {
                $this->saved($stage, $case[$which]);
                foreach ($case['readers'] as $reader => $observe) {
                    $this->assertSame($case[$which], $observe(), "{$key} = {$case[$which]} through {$reader}");
                }
            }
        }
    }

    public function test_one_stage_renamed_leaves_every_other_stage_with_its_word_in_every_reader(): void
    {
        $this->saved('screened', 'Reviewed');

        $this->assertSame(['Applied', 'Reviewed', 'Assessment', 'Interview', 'Offer', 'Hired', 'Rejected'], array_map(fn (string $s) => $this->viaDropoff($s), HiringStages::STAGES));
        $this->assertSame(['Applied', 'Reviewed', 'Assessment', 'Interview', 'Offer', 'Hired', 'Rejected'], array_map(fn (string $s) => $this->viaApplicationList($s), HiringStages::STAGES));
        $this->assertSame(['Applied', 'Reviewed', 'Assessment', 'Interview', 'Offer'], array_map(fn (string $s) => $this->viaTracking($s), ['applied', 'screened', 'assessment', 'interview', 'offer']));
        $this->assertSame(['Reviewed', 'Interview', 'Offer', 'Hired'], array_map(fn (string $s) => $this->viaPipeline($s), ['screened', 'interview', 'offer', 'hired']));
        $this->assertSame(['Reviewed', 'Interview', 'Hired'], array_map(fn (string $s) => $this->viaFunnel($s), ['screened', 'interview', 'hired']));
    }

    public function test_nothing_saved_the_recruiter_surfaces_say_the_owners_seven_words_and_the_candidate_page_says_what_it_said_before(): void
    {
        $this->assertSame('default', app(HiringStages::class)->for(self::HS_T)['source']);

        $seven = ['Applied', 'Screened', 'Assessment', 'Interview', 'Offer', 'Hired', 'Rejected'];
        $this->assertSame($seven, array_map(fn (string $s) => $this->viaLabels($s), HiringStages::STAGES));
        $this->assertSame($seven, array_map(fn (string $s) => $this->viaEndpoint($s), HiringStages::STAGES));
        $this->assertSame($seven, array_map(fn (string $s) => $this->viaApplicationList($s), HiringStages::STAGES));
        $this->assertSame($seven, array_map(fn (string $s) => $this->viaDropoff($s), HiringStages::STAGES));
        $this->assertSame(['Screened', 'Interview', 'Offer', 'Hired'], array_map(fn (string $s) => $this->viaPipeline($s), ['screened', 'interview', 'offer', 'hired']));
        $this->assertSame(['Screened', 'Interview', 'Hired'], array_map(fn (string $s) => $this->viaFunnel($s), ['screened', 'interview', 'hired']));

        // the candidate's own five words, exactly as before this area existed (Screening, not Screened)
        $this->assertSame(['Applied', 'Screening', 'Assessment', 'Interview', 'Offer'], array_map(fn (string $s) => $this->viaTracking($s), ['applied', 'screened', 'assessment', 'interview', 'offer']));
        $this->assertSame(ApplicationTrackingService::STAGES, array_map(fn (string $s) => $this->viaTracking($s), ['applied', 'screened', 'assessment', 'interview', 'offer']));
    }

    public function test_the_wiring_ledger_command_lists_every_reader_of_the_area_and_names_this_class_as_its_flip_test(): void
    {
        $exit = Artisan::call('master-setup:wiring', ['--csv' => true]);
        $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => str_starts_with($line, '"talent.hiring_stages"')));

        $pairs = 0;
        foreach ($this->area->settings() as $setting) {
            $pairs += count($setting->readers);
        }

        $this->assertIsInt($exit);
        $this->assertSame(54, $pairs, 'seven settings: 7 + 9 + 7 + 9 + 8 + 8 + 6 readers');
        $this->assertCount($pairs, $lines, 'one line for every setting and reader');
        foreach ($lines as $line) {
            $this->assertStringContainsString('","yes","WiringLedgerHiringStagesTest::test_flipping_a_setting_changes_what_its_reader_does with data set "', $line, 'the reader exists and the flip test is named');
        }
    }

    public function test_the_talent_dashboard_builds_its_pipeline_with_pipeline(): void
    {
        $source = file_get_contents((new \ReflectionClass(TalentDashboardController::class))->getFileName());

        $this->assertStringContainsString("'pipeline'            => \$this->pipeline(\$request, \$sid),", $source, 'index hands the request and the organisation to pipeline, which is what the flips above observe');
    }
}
