<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\EngineSettingsController;
use App\Services\Competency\EnginePreview;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * GET /competency/engine-settings/preview (FO1d): what each switch WOULD change for the caller's own organisation, for the panel that sits beside the switches.
 *
 * Through the REAL controller method (the caller chosen by the test, the way the module's other controller tests do) on in-memory tables. It must answer exactly what
 * `capability:engine-preview` prints (EnginePreview::forTenant), for the caller's organisation and no other, accept only a sensible window, and WRITE NOTHING - not a switch, not a
 * log row. The route gate (`subject:record_readers`) is not registered here: it is the lead's, and is named in the track's HANDOFF.
 */
class EngineSettingsPreviewEndpointTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private int $caller = 101;

    private int $tenant = self::TENANT;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEngineSwitchWorld();
        $this->buildPeopleTables();
        Carbon::setTestNow('2026-12-05 12:00:00');

        // organisation 6101: one person with a self-rated pass; the other organisation has a lot more going on and none of it may reach 6101's answer
        $this->role(900, 'Engineer');
        [$c1] = $this->competency(1, 'Back-End Design', [1]);
        $this->needsLevel(1, 3, true, 900);
        $this->person(101, 900);
        $this->rate(101, $c1, 4, 'self', 101, '2026-12-02 10:00:00');

        $this->role(950, 'Other engineer', self::OTHER_TENANT);
        [$o1] = $this->competency(11, 'Other competency', [1], self::OTHER_TENANT);
        $this->needsLevel(11, null, true, 950, self::OTHER_TENANT);
        $this->person(201, 950, self::OTHER_TENANT);
        $this->person(202, 950, self::OTHER_TENANT);
        $this->rate(201, $o1, 5, 'self', 201, '2020-01-01 10:00:00', self::OTHER_TENANT);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function callerId(): int
    {
        return $this->caller;
    }

    public function tenantId(): int
    {
        return $this->tenant;
    }

    private function previewAnswer(array $query = []): \Illuminate\Http\JsonResponse
    {
        $controller = new class($this) extends EngineSettingsController {
            public function __construct(private $test)
            {
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return $controller->preview(Request::create('/competency/engine-settings/preview', 'GET', $query));
    }

    public function test_it_answers_what_the_preview_command_prints_for_the_callers_own_organisation(): void
    {
        $response = $this->previewAnswer();
        $data = $response->getData(true)['data'];

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::TENANT, $data['tenant']);
        $this->assertSame(180, $data['stale_days'], 'the owner\'s number when none is asked for');
        $this->assertEquals(app(EnginePreview::class)->forTenant(self::TENANT, 180), $data);

        // organisation 6101 only: one person, one requirement row, a self-rated pass that the self-rating switch would turn unverified
        $this->assertSame(1, $data['facts']['requirement_rows']);
        $this->assertSame(['rows' => 1, 'people' => 1, 'competencies' => 1], $data['scenarios']['self_rating_is_unverified']['changed']);
        $this->assertSame(['rows' => 0, 'people' => 0, 'competencies' => 0], $data['scenarios']['today']['changed']);
    }

    public function test_another_organisation_is_never_reached(): void
    {
        $this->tenant = self::OTHER_TENANT;
        $this->caller = 201;

        $data = $this->previewAnswer()->getData(true)['data'];

        $this->assertSame(self::OTHER_TENANT, $data['tenant']);
        $this->assertSame(2, $data['facts']['people_active']);
        $this->assertSame(2, $data['facts']['requirement_rows'], 'people 201 and 202 hold the role, one requirement each; person 101 of organisation 6101 is not in it');
    }

    public function test_the_window_is_taken_from_the_query_and_a_silly_one_is_refused(): void
    {
        $this->assertSame(90, $this->previewAnswer(['stale_days' => '90'])->getData(true)['data']['stale_days']);
        $this->assertSame(180, $this->previewAnswer(['stale_days' => ''])->getData(true)['data']['stale_days']);

        foreach (['0', '-5', '3651', 'abc', '1.5'] as $bad) {
            $response = $this->previewAnswer(['stale_days' => $bad]);
            $this->assertSame(422, $response->getStatusCode(), "stale_days=$bad");
            $this->assertSame(0, $response->getData(true)['status']);
        }
    }

    public function test_reading_the_preview_writes_nothing(): void
    {
        $before = [DB::table('s_competency_settings')->count(), DB::table('competency_kasba_rating')->count(), DB::table('jobrole_competency_map')->count()];

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->previewAnswer(['stale_days' => '90']);
        $this->previewAnswer();

        $this->assertSame($before, [DB::table('s_competency_settings')->count(), DB::table('competency_kasba_rating')->count(), DB::table('jobrole_competency_map')->count()]);
        $this->assertNotEmpty($queries);
        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $sql, 'every statement the preview sends is a SELECT');
        }
        $this->assertSame(0, DB::table('s_competency_settings')->count(), 'nothing is switched on by looking');
    }
}
