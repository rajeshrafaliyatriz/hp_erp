<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\EngineSettingsController;
use App\Services\Competency\EngineSwitches;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * The three switches and the controller that reads and writes them (FO1a-c, 5 Dec 2026) - "type it, save it, read it back", through the REAL controller and the REAL reader.
 *
 *   defaults        every switch OFF when nothing was ever saved - also when the settings table does not exist
 *   post then read  PUT stores exactly what was sent (and only that); GET and the engine itself read it back
 *   validation      a bad value is a 422 and nothing is written; only the three keys exist; an empty save is refused
 *   organisations   one organisation's switches never reach another's
 *   audit           a change is logged with old and new; a save that changes nothing is not
 *
 * The route lines and the gate are the lead's (HANDOFF REQUESTS); this test calls the controller directly, as RoleNeedsEndpointTest does.
 */
class EngineSettingsTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEngineSwitchWorld();
        $this->buildPeopleTables();
        Schema::create('s_competency_activity_log', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name')->nullable();
            $t->string('action');
            $t->text('description')->nullable();
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name')->nullable();
            $t->text('changes')->nullable();
            $t->timestamps();
        });
        $this->person(28, null, self::TENANT, 1, 'Scholar');
    }

    /** @return array{0:int, 1:array<string,mixed>} the HTTP status and the decoded body */
    private function ask(string $action, array $body = [], int $tenant = self::TENANT): array
    {
        $controller = new class($tenant) extends EngineSettingsController {
            public function __construct(private int $tenantOfCaller)
            {
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenantOfCaller, 'user_id' => 28];
            }
        };

        $request = $action === 'update' ? Request::create('/api/competency/engine-settings', 'PUT', $body) : Request::create('/api/competency/engine-settings', 'GET');
        $response = $controller->{$action}($request);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    private function stored(int $tenant = self::TENANT): array
    {
        return DB::table('s_competency_settings')->where('sub_institute_id', $tenant)->where('scope', 'engine')->orderBy('key')->pluck('value', 'key')->all();
    }

    private const OFF = ['no_target_is_not_met' => false, 'self_rating_is_unverified' => false, 'stale_after_days' => 0];

    public function test_every_switch_is_off_until_somebody_turns_it_on_and_reading_writes_nothing(): void
    {
        [$status, $body] = $this->ask('show');

        $this->assertSame(200, $status);
        $this->assertSame(self::OFF, $body['data']['settings']);
        $this->assertSame(self::OFF, $body['data']['defaults']);
        $this->assertSame(['no_target_is_not_met', 'self_rating_is_unverified', 'stale_after_days'], array_keys($body['data']['labels']));
        $this->assertSame([], $this->stored(), 'a read stores nothing');
        $this->assertSame(self::OFF, app(EngineSwitches::class)->for(self::TENANT));
    }

    public function test_a_database_without_the_settings_table_reads_as_all_off_and_does_not_fail(): void
    {
        Schema::drop('s_competency_settings');

        [$status, $body] = $this->ask('show');
        $this->assertSame(200, $status);
        $this->assertSame(self::OFF, $body['data']['settings']);
        $this->assertSame(self::OFF, app(EngineSwitches::class)->for(self::TENANT));
    }

    public function test_save_it_then_read_it_back_through_the_controller_and_through_the_engine(): void
    {
        [$status, $body] = $this->ask('update', ['no_target_is_not_met' => true, 'stale_after_days' => 180]);

        $this->assertSame(200, $status);
        $this->assertSame(['no_target_is_not_met' => true, 'self_rating_is_unverified' => false, 'stale_after_days' => 180], $body['data']['settings']);
        $this->assertSame(['no_target_is_not_met' => '1', 'stale_after_days' => '180'], $this->stored(), 'exactly the two keys that were sent, nothing else');

        [, $read] = $this->ask('show');
        $this->assertSame($body['data']['settings'], $read['data']['settings'], 'what was saved is what is read');

        // a second save of ONE key leaves the others alone
        [, $second] = $this->ask('update', ['no_target_is_not_met' => false]);
        $this->assertSame(['no_target_is_not_met' => false, 'self_rating_is_unverified' => false, 'stale_after_days' => 180], $second['data']['settings']);
        $this->assertSame(['no_target_is_not_met' => '0', 'stale_after_days' => '180'], $this->stored());
        $this->assertSame(2, DB::table('s_competency_settings')->count(), 'saving again updates the row, it never adds a second one');

        // the engine reads what the controller wrote: a requirement with no level stops counting as met
        [$item] = $this->competency(2, 'Negotiation', [1]);
        $this->needsLevel(2, null);
        $this->rate(self::PERSON_A, $item, 1);
        $this->ask('update', ['no_target_is_not_met' => true]);
        $row = $this->realEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE)['competencies'][0];
        $this->assertSame('no_target', $row['state']);
    }

    #[DataProvider('badSaves')]
    public function test_a_bad_save_is_refused_and_writes_nothing(array $body): void
    {
        [$status, $answer] = $this->ask('update', $body);

        $this->assertSame(422, $status, json_encode($body));
        $this->assertSame(0, $answer['status']);
        $this->assertSame([], $this->stored());
        $this->assertSame(0, DB::table('s_competency_activity_log')->count());
    }

    public static function badSaves(): array
    {
        return [
            'negative days' => [['stale_after_days' => -1]],
            'days that are not a number' => [['stale_after_days' => 'abc']],
            'more than ten years' => [['stale_after_days' => 3651]],
            'a switch that is not yes or no' => [['no_target_is_not_met' => 'maybe']],
            'nothing at all' => [[]],
            'only a key that is not a switch' => [['bogus' => true]],
        ];
    }

    public function test_a_key_that_is_not_one_of_the_three_is_never_stored(): void
    {
        [$status] = $this->ask('update', ['self_rating_is_unverified' => true, 'bogus' => true, 'scope' => 'weighting']);

        $this->assertSame(200, $status);
        $this->assertSame(['self_rating_is_unverified' => '1'], $this->stored());
        $this->assertSame(1, DB::table('s_competency_settings')->count());
    }

    public function test_one_organisations_switches_never_reach_another(): void
    {
        $this->ask('update', ['no_target_is_not_met' => true, 'self_rating_is_unverified' => true, 'stale_after_days' => 90], self::TENANT);

        [, $other] = $this->ask('show', [], self::OTHER_TENANT);
        $this->assertSame(self::OFF, $other['data']['settings']);
        $this->assertSame([], $this->stored(self::OTHER_TENANT));
        $this->assertSame(self::OFF, app(EngineSwitches::class)->for(self::OTHER_TENANT));

        $this->ask('update', ['stale_after_days' => 30], self::OTHER_TENANT);
        $this->assertSame(['no_target_is_not_met' => '1', 'self_rating_is_unverified' => '1', 'stale_after_days' => '90'], $this->stored(self::TENANT));
        $this->assertSame(['stale_after_days' => '30'], $this->stored(self::OTHER_TENANT));
    }

    public function test_a_change_is_logged_with_old_and_new_and_a_save_that_changes_nothing_is_not(): void
    {
        $this->ask('update', ['stale_after_days' => 180]);
        $this->ask('update', ['stale_after_days' => 180]);       // the same value again
        $this->ask('update', ['stale_after_days' => 90]);

        $log = DB::table('s_competency_activity_log')->orderBy('id')->get();
        $this->assertCount(2, $log, 'one row per real change');
        $this->assertSame('updated_engine_settings', $log[0]->action);
        $this->assertSame((int) self::TENANT, (int) $log[0]->sub_institute_id);
        $this->assertSame(28, (int) $log[0]->user_id);
        $first = json_decode((string) $log[0]->changes, true);
        $this->assertSame(['field' => 'stale_after_days', 'label' => EngineSwitches::LABELS['stale_after_days'], 'old' => 'Never', 'new' => '180 days'], $first[0]);
        $second = json_decode((string) $log[1]->changes, true);
        $this->assertSame(['old' => '180 days', 'new' => '90 days'], ['old' => $second[0]['old'], 'new' => $second[0]['new']]);
    }
}
