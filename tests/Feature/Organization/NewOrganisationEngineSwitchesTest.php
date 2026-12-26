<?php

namespace Tests\Feature\Organization;

use App\Console\Commands\CapabilityEngineRolloutCommand;
use App\Services\Competency\EngineSwitches;
use App\Services\Organization\TenantProvisioner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A new organisation runs the capability engine the way the owner decided on 7 Dec 2026 (item E1): the three switches on, 180 days. Organisations 1 to 20 got that from
 * `capability:engine-rollout`; one created afterwards ran on the code defaults (all off) and so reported a different truth from the other eighteen.
 *
 * Every test reads the rows back through the engine's OWN reader (EngineSwitches::for), because that, and not a row count, is what decides what a person sees.
 */
class NewOrganisationEngineSwitchesTest extends TestCase
{
    private const NEW = 9601;

    private const OTHER = 9602;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create(EngineSwitches::STORE, function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('scope', 50);
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->string('key', 100);
            $t->text('value')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['sub_institute_id', 'scope', 'scope_id', 'key'], 's_competency_settings_unique');
        });
    }

    private function provisioner(): TenantProvisioner
    {
        return app(TenantProvisioner::class);
    }

    public function test_a_new_organisation_reads_the_three_switches_as_on_through_the_engines_own_reader(): void
    {
        $written = $this->provisioner()->seedEngineSwitches(self::NEW, 7);

        $expected = ['no_target_is_not_met' => true, 'self_rating_is_unverified' => true, 'stale_after_days' => 180];
        $this->assertSame($expected, $written);
        $this->assertSame($expected, (new EngineSwitches())->for(self::NEW));

        $rows = DB::table(EngineSwitches::STORE)->where('sub_institute_id', self::NEW)->orderBy('key')->get();
        $this->assertSame(['no_target_is_not_met', 'self_rating_is_unverified', 'stale_after_days'], $rows->pluck('key')->all());
        $this->assertSame(['1', '1', '180'], $rows->pluck('value')->all());
        $this->assertSame(['engine'], $rows->pluck('scope')->unique()->values()->all());
        $this->assertSame([null], $rows->pluck('scope_id')->unique()->values()->all(), 'the engine reads rows with no scope_id');
        $this->assertSame([7], $rows->pluck('created_by')->unique()->map(fn ($v) => (int) $v)->values()->all(), 'who created the organisation is recorded');
    }

    public function test_only_the_new_organisation_is_touched(): void
    {
        $this->provisioner()->seedEngineSwitches(self::NEW);

        $this->assertSame(0, DB::table(EngineSwitches::STORE)->where('sub_institute_id', self::OTHER)->count());
        $this->assertSame(
            ['no_target_is_not_met' => false, 'self_rating_is_unverified' => false, 'stale_after_days' => 0],
            (new EngineSwitches())->for(self::OTHER),
            'an organisation nobody seeded still reads the code defaults'
        );
    }

    public function test_running_it_twice_changes_nothing_and_never_overwrites_a_choice_made_since(): void
    {
        $this->provisioner()->seedEngineSwitches(self::NEW);
        $this->provisioner()->seedEngineSwitches(self::NEW);
        $this->assertSame(3, DB::table(EngineSwitches::STORE)->where('sub_institute_id', self::NEW)->count());

        // The organisation's administrator turns a switch off on the Weighting and Configuration screen; nothing at creation time runs again, and the row is theirs.
        (new EngineSwitches())->save(self::NEW, [EngineSwitches::STALE_DAYS => 90], 3);
        $this->assertSame(90, (new EngineSwitches())->for(self::NEW)['stale_after_days']);
        $this->assertSame(3, DB::table(EngineSwitches::STORE)->where('sub_institute_id', self::NEW)->count());
    }

    public function test_it_is_the_same_target_the_rollout_command_sets_so_the_two_cannot_drift(): void
    {
        $this->assertSame(CapabilityEngineRolloutCommand::target(180), EngineSwitches::normalise(TenantProvisioner::ENGINE_AT_CREATION));
    }

    public function test_a_database_without_the_settings_store_creates_the_organisation_and_leaves_the_engine_on_its_defaults(): void
    {
        Schema::drop(EngineSwitches::STORE);

        $this->assertSame([], $this->provisioner()->seedEngineSwitches(self::NEW));
        $this->assertSame(
            ['no_target_is_not_met' => false, 'self_rating_is_unverified' => false, 'stale_after_days' => 0],
            (new EngineSwitches())->for(self::NEW)
        );
    }
}
