<?php

namespace Tests\Feature;

use App\Console\Commands\CapabilityEngineRolloutCommand;
use App\Services\Competency\EnginePreview;
use App\Services\Competency\EngineSwitches;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * E1, the engine for every organisation in waves (7 Dec 2026): `capability:engine-rollout`. The command reads the engine's OWN preview; here the preview is a fixed table of four organisations,
 * one per wave, so the test proves what the command does with the numbers, and the real preview is proved by its own tests.
 *
 *   wave 0  organisation 1: nothing to measure        wave 1  organisation 2: rows, none change
 *   wave 2  organisation 3: a few rows change          wave 3  organisation 4: many rows change (never without --include-large)
 */
class CapabilityEngineRolloutTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEngineSwitchWorld();
        Schema::create('school_setup', function ($t) {
            $t->bigIncrements('id');
        });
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
        foreach ([1, 2, 3, 4] as $id) {
            DB::table('school_setup')->insert(['id' => $id]);
        }

        $table = [1 => [0, 0, 0, 0], 2 => [10, 0, 5, 5], 3 => [20, 2, 4, 3], 4 => [100, 80, 9, 0]];   // rows, changed, meeting every requirement today, after
        $this->app->instance(EnginePreview::class, new class($table) {
            public function __construct(private array $table)
            {
            }

            public function forTenant(int $tenant, int $days = 180): array
            {
                [$rows, $changed, $now, $after] = $this->table[$tenant];

                return [
                    'facts' => ['people_active' => 5],
                    'scenarios' => [
                        'today' => ['counts' => ['met' => $rows, 'gap' => 0], 'changed' => ['rows' => 0], 'dashboard' => ['meeting_all' => $now]],
                        'all' => ['counts' => ['met' => $rows, 'gap' => 0], 'changed' => ['rows' => $changed], 'dashboard' => ['meeting_all' => $after]],
                    ],
                ];
            }
        });

        $this->imageDir = sys_get_temp_dir() . '/engine-rollout-test-' . bin2hex(random_bytes(4));
    }

    private function rollout(array $args = [])
    {
        return $this->artisan('capability:engine-rollout', array_merge(['--image-dir' => $this->imageDir], $args));
    }

    private function on(int $tenant): bool
    {
        return app(EngineSwitches::class)->for($tenant) === CapabilityEngineRolloutCommand::target(180);
    }

    private function summaryFile(): string
    {
        $files = glob($this->imageDir . '/engine-rollout-*-summary.json') ?: [];
        $this->assertNotEmpty($files, 'a summary was written');

        return $files[0];
    }

    public function test_an_organisation_belongs_to_the_wave_its_numbers_say(): void
    {
        $this->assertSame(0, CapabilityEngineRolloutCommand::waveFor(0, 0, 50));
        $this->assertSame(1, CapabilityEngineRolloutCommand::waveFor(10, 0, 50));
        $this->assertSame(2, CapabilityEngineRolloutCommand::waveFor(10, 50, 50), 'exactly the limit is still wave 2');
        $this->assertSame(3, CapabilityEngineRolloutCommand::waveFor(10, 51, 50));
    }

    public function test_a_dry_run_shows_every_organisation_and_its_wave_and_writes_nothing(): void
    {
        $this->rollout()
            ->expectsOutputToContain('DRY RUN (nothing is written)')
            ->expectsOutputToContain('Nothing was written')
            ->assertExitCode(0);

        $this->assertSame(0, DB::table('s_competency_settings')->count());
        $this->assertSame(0, DB::table('s_competency_activity_log')->count());
        $this->assertDirectoryDoesNotExist($this->imageDir, 'a dry run saves no file');
    }

    public function test_apply_turns_on_only_the_chosen_wave_and_reads_back(): void
    {
        $this->rollout(['--wave' => 1, '--apply' => true])->expectsOutputToContain('Selected: 2.')->assertExitCode(0);

        $this->assertTrue($this->on(2));
        foreach ([1, 3, 4] as $other) {
            $this->assertSame(EngineSwitches::DEFAULTS, app(EngineSwitches::class)->for($other), "organisation {$other} is untouched");
        }
        $this->assertSame(1, DB::table('s_competency_activity_log')->where('sub_institute_id', 2)->where('action', 'updated_engine_settings')->count(), 'one audit row for the change');
        $this->assertSame(0, DB::table('s_competency_activity_log')->whereIn('sub_institute_id', [1, 3, 4])->count());
        $this->assertNotEmpty(glob($this->imageDir . '/engine-rollout-*-before.json'), 'the before-image was saved first');
    }

    public function test_a_large_change_is_never_applied_without_the_explicit_flag(): void
    {
        $this->rollout(['--wave' => 3, '--apply' => true])->expectsOutputToContain('Held back, wave 3')->assertExitCode(0);
        $this->assertSame(EngineSwitches::DEFAULTS, app(EngineSwitches::class)->for(4));

        $this->rollout(['--wave' => 3, '--apply' => true, '--include-large' => true])->assertExitCode(0);
        $this->assertTrue($this->on(4));
    }

    public function test_a_second_apply_changes_nothing_for_an_organisation_that_is_already_on(): void
    {
        $this->rollout(['--wave' => 2, '--apply' => true])->assertExitCode(0);
        $audit = DB::table('s_competency_activity_log')->count();

        $this->rollout(['--wave' => 2, '--apply' => true])->expectsOutputToContain('Nothing selected.')->assertExitCode(0);

        $this->assertTrue($this->on(3));
        $this->assertSame($audit, DB::table('s_competency_activity_log')->count(), 'no new audit row');
    }

    public function test_apply_needs_to_be_told_what_to_turn_on(): void
    {
        $this->rollout(['--apply' => true])->assertExitCode(2);
        $this->assertSame(0, DB::table('s_competency_settings')->count());
    }

    public function test_rollback_puts_the_switches_back_and_leaves_alone_what_a_person_changed_since(): void
    {
        $this->rollout(['--tenant' => '2,3', '--apply' => true])->assertExitCode(0);
        $this->assertTrue($this->on(2));
        $this->assertTrue($this->on(3));
        // a person turns the stale switch off for organisation 3 after the run
        app(EngineSwitches::class)->save(3, [EngineSwitches::STALE_DAYS => 0], 28);

        $summary = $this->summaryFile();
        $this->artisan('capability:engine-rollout', ['--rollback' => $summary])->expectsOutputToContain('Nothing was written')->assertExitCode(0);
        $this->assertTrue($this->on(2), 'a dry run of the rollback changes nothing');

        $this->artisan('capability:engine-rollout', ['--rollback' => $summary, '--apply' => true])->assertExitCode(0);

        $this->assertSame(EngineSwitches::DEFAULTS, app(EngineSwitches::class)->for(2), 'organisation 2 is as it was');
        $this->assertSame(0, app(EngineSwitches::class)->for(3)[EngineSwitches::STALE_DAYS], 'organisation 3 keeps the person\'s later change');
        $this->assertTrue(app(EngineSwitches::class)->for(3)[EngineSwitches::NO_TARGET], 'and is not rolled back at all');
        $this->assertSame(1, DB::table('s_competency_activity_log')->where('action', 'rolled_back_engine_rollout')->count());
    }
}
