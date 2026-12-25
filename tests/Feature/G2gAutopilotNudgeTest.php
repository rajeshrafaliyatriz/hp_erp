<?php

namespace Tests\Feature;

use App\Services\Lms\Builder\G2gAutopilotNudge;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A switched-on autopilot starts by itself: no scheduler, no terminal. A fake spawner stands in for the background process. */
class G2gAutopilotNudgeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        Storage::fake('local');
        Cache::flush();
        Schema::create('hrms_departments', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('department');
            $t->softDeletes();
        });
    }

    /** Writes the settings an administrator's "switch on" would have saved (the screen's status() needs the whole schema; this test does not). */
    private function switchOn(array $extra = []): string
    {
        $path = 'ai/g2g_competency_autopilot/1.json';
        Storage::disk('local')->put($path, json_encode(['enabled' => true, 'run_as' => ['user_id' => 5, 'role' => 'administrator', 'profile_id' => 3, 'is_admin' => true]] + $extra));

        return $path;
    }

    public function test_a_switched_on_autopilot_that_has_never_checked_is_started_once(): void
    {
        $this->switchOn();
        $calls = [];
        $nudge = new G2gAutopilotNudge(function (int $inst, string $source) use (&$calls) { $calls[] = "$source/$inst"; });

        $this->assertSame(['competency/1'], $nudge->run());
        $this->assertSame(['competency/1'], $calls);
        $this->assertSame([], $nudge->run(), 'the look itself is rate limited');
        Cache::forget('course_autopilot_nudge');
        $this->assertSame([], $nudge->run(), 'a cycle for the same organisation is never started twice within 4.5 minutes');
    }

    public function test_nothing_is_started_when_it_is_off_recently_checked_or_already_running(): void
    {
        $nudge = new G2gAutopilotNudge(function () { $this->fail('must not start'); });
        $this->assertSame([], $nudge->run(), 'off');

        $path = $this->switchOn();
        $s = json_decode(Storage::disk('local')->get($path), true);

        $s['last_run'] = ['at' => now()->subSeconds(60)->toIso8601String()];
        Storage::disk('local')->put($path, json_encode($s));
        Cache::flush();
        $this->assertSame([], $nudge->run(), 'checked a minute ago');

        $s['last_run'] = ['at' => now()->subMinutes(30)->toIso8601String()];
        $s['running'] = ['competency' => 'X', 'started_at' => now()->subMinute()->toIso8601String()];
        Storage::disk('local')->put($path, json_encode($s));
        Cache::flush();
        $this->assertSame([], $nudge->run(), 'a cycle is already running');
    }

    public function test_it_starts_again_after_five_minutes_without_a_check(): void
    {
        $path = $this->switchOn();
        $s = json_decode(Storage::disk('local')->get($path), true);
        $s['last_run'] = ['at' => now()->subMinutes(6)->toIso8601String()];
        Storage::disk('local')->put($path, json_encode($s));
        $n = 0;

        $this->assertSame(['competency/1'], (new G2gAutopilotNudge(function () use (&$n) { $n++; }))->run());
        $this->assertSame(1, $n);
    }
}
