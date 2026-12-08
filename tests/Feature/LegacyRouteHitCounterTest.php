<?php

namespace Tests\Feature;

use App\Http\Middleware\LegacyRouteHitCounter;
use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * L1, track L1-B: the 30-day HIT COUNTER on the four legacy routes (7 Dec 2026): `/gemini/save-jd`, `/table_data`, `/get-kaba`, `/skill-matrix/store-bulk`. The owner has to know whether anything outside this
 * repository still calls them before one of them is ever closed; nothing records that today (no request log table exists, and the web server's log is not reachable from the code).
 *
 * The middleware writes ONE line per request to its own log channel: the route's short name, the organisation id and the status code. NOTHING ELSE: no query string, no body, no token, no person, no
 * address. The organisation is the TOKEN's (or the web session's), never a value the caller typed; an anonymous call says "anonymous". It sits BEFORE the route's own gate, so a refused call is counted
 * too, and a failure to write the line can never change the response.
 */
class LegacyRouteHitCounterTest extends TestCase
{
    private string $logFile;

    private string $plainToken = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->logFile = sys_get_temp_dir() . '/legacy-hits-' . bin2hex(random_bytes(4)) . '.log';
        config(['logging.channels.legacy_route_hits' => ['driver' => 'single', 'path' => $this->logFile, 'level' => 'debug']]);

        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        DB::table('tbluser')->insert(['id' => 5001, 'user_name' => 'secret.person', 'first_name' => 'Secretina', 'sub_institute_id' => 6, 'user_profile_id' => 1]);
        $this->plainToken = tbluserModel::findOrFail(5001)->createToken('test')->plainTextToken;

        Route::post('/test/legacy-hit/open', fn () => response()->json(['ok' => true]))->middleware(LegacyRouteHitCounter::class . ':save-jd');
        Route::get('/test/legacy-hit/gated', fn () => response()->json(['ok' => true]))->middleware([LegacyRouteHitCounter::class . ':get-kaba', 'api.token']);
        Route::get('/test/legacy-hit/missing', fn () => response()->json(['gone' => true], 404))->middleware(LegacyRouteHitCounter::class . ':table_data');
    }

    protected function tearDown(): void
    {
        @unlink($this->logFile);
        parent::tearDown();
    }

    private function lines(): array
    {
        return is_file($this->logFile) ? array_values(array_filter(array_map('trim', file($this->logFile) ?: []))) : [];
    }

    public function test_a_signed_in_call_is_counted_with_the_route_the_organisation_of_the_token_and_the_status_and_nothing_else(): void
    {
        $this->postJson('/test/legacy-hit/open?table=s_users_skills&filters[sub_institute_id]=99', ['secret' => 'PAYLOAD-SENTINEL', 'email' => 'someone@example.com', 'sub_institute_id' => 99], ['Authorization' => 'Bearer ' . $this->plainToken, 'Referer' => 'https://partner.example/app'])
            ->assertOk();

        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertMatchesRegularExpression('/legacy_route_hit route=save-jd org=6 status=200( \[\] \[\])?$/', $lines[0]);
        foreach (['PAYLOAD-SENTINEL', 'someone@example.com', 's_users_skills', $this->plainToken, 'secret.person', 'Secretina', '5001', 'partner.example', '99'] as $leak) {
            $this->assertStringNotContainsString($leak, (string) file_get_contents($this->logFile), "the log must not hold: {$leak}");
        }
    }

    public function test_an_anonymous_call_is_counted_as_anonymous_and_a_forged_organisation_is_never_believed(): void
    {
        $this->postJson('/test/legacy-hit/open', ['sub_institute_id' => 7], ['Authorization' => 'Bearer not-a-real-token'])->assertOk();
        $this->postJson('/test/legacy-hit/open?sub_institute_id=7')->assertOk();

        $lines = $this->lines();
        $this->assertCount(2, $lines);
        foreach ($lines as $line) {
            $this->assertMatchesRegularExpression('/route=save-jd org=anonymous status=200( \[\] \[\])?$/', $line);
        }
    }

    public function test_a_refused_call_is_counted_with_its_status_because_the_counter_comes_first(): void
    {
        $this->getJson('/test/legacy-hit/gated')->assertStatus(401);
        $this->getJson('/test/legacy-hit/gated', ['Authorization' => 'Bearer ' . $this->plainToken])->assertOk();
        $this->getJson('/test/legacy-hit/missing')->assertStatus(404);

        $lines = $this->lines();
        $this->assertCount(3, $lines);
        $this->assertMatchesRegularExpression('/route=get-kaba org=anonymous status=401( \[\] \[\])?$/', $lines[0]);
        $this->assertMatchesRegularExpression('/route=get-kaba org=6 status=200( \[\] \[\])?$/', $lines[1]);
        $this->assertMatchesRegularExpression('/route=table_data org=anonymous status=404( \[\] \[\])?$/', $lines[2]);
    }

    public function test_a_log_that_cannot_be_written_never_changes_the_response(): void
    {
        mkdir($this->logFile . '.dir');
        config(['logging.channels.legacy_route_hits' => ['driver' => 'single', 'path' => $this->logFile . '.dir', 'level' => 'debug']]);

        try {
            $this->postJson('/test/legacy-hit/open')->assertOk()->assertJson(['ok' => true]);
        } finally {
            @rmdir($this->logFile . '.dir');
        }
    }
}
