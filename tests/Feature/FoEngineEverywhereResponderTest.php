<?php

namespace Tests\Feature;

use App\Services\Events\CapabilityGapResponder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\BuildsFoEngineEverywhereWorld;
use Tests\TestCase;

/**
 * FO1d, the gap responder: ONLY a `met` reading may close an open course request (and take the person off its waiting list).
 *
 * Today any state that is not `gap` closes it - fine while the states are met / gap / unmeasured. With an engine switch on, a requirement can also be `no_target`, `unverified` or
 * `stale`: the person has not been shown to meet the level, only not to be provably short, so closing the request would hide a real shortfall behind a reading nobody verified
 * ("re-check instead of a course"). Through the REAL responder (the one method that decides), on in-memory tables, with the one person of BuildsFoEngineEverywhereWorld.
 *
 * Person 101's requirements and what each does to a request that is open for her: C3 (a self-rated pass), C5 (an old pass), C1 (no target) and C7 (a verified pass); C6 (an old
 * shortfall) is stale only with the stale switch on.
 */
class FoEngineEverywhereResponderTest extends TestCase
{
    use BuildsFoEngineEverywhereWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEverywhereWorld();

        Schema::create('g2g_event_delivery', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('event_id');
            $t->string('consumer');
            $t->string('status')->nullable();
            $t->integer('attempts')->default(0);
            $t->text('last_error')->nullable();
            $t->dateTime('completed_at')->nullable();
        });
        Schema::create('capability_course_requests', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('status')->default('open');
            $t->integer('affected_count')->default(0);
            $t->dateTime('updated_at')->nullable();
        });
        Schema::create('capability_course_request_subjects', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('request_id');
            $t->unsignedBigInteger('user_id');
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownEverywhereWorld();
        parent::tearDown();
    }

    /** One open request for the competency with the person waiting on it; returns the request id. */
    private function openRequest(int $competencyId): int
    {
        $id = (int) DB::table('capability_course_requests')->insertGetId([
            'sub_institute_id' => self::TENANT, 'competency_id' => $competencyId, 'status' => 'open', 'affected_count' => 1,
        ]);
        DB::table('capability_course_request_subjects')->insert(['request_id' => $id, 'user_id' => self::PERSON_A]);

        return $id;
    }

    /** Tell the responder person 101's rating on this competency changed, and return [request status after, people still waiting, ledger status, ledger text]. */
    private function react(int $competencyId, int $requestId): array
    {
        DB::table('g2g_event_delivery')->insert(['event_id' => 1, 'consumer' => CapabilityGapResponder::CONSUMER, 'status' => 'pending', 'attempts' => 0]);

        $responder = (new ReflectionClass(CapabilityGapResponder::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($responder, 'handleRatingChanged');
        $method->setAccessible(true);
        $method->invoke(
            $responder,
            (object) ['id' => 1, 'type' => 'competency.rating_changed'],
            ['user_id' => self::PERSON_A, 'competency_id' => $competencyId],
            self::TENANT
        );

        $ledger = DB::table('g2g_event_delivery')->where('event_id', 1)->first();

        return [
            (string) DB::table('capability_course_requests')->where('id', $requestId)->value('status'),
            DB::table('capability_course_request_subjects')->where('request_id', $requestId)->count(),
            (string) $ledger->status,
            (string) $ledger->last_error,
        ];
    }

    public function test_with_every_switch_off_a_met_reading_closes_the_request_as_it_always_did(): void
    {
        $this->allOffExplicitly();
        $request = $this->openRequest(3);   // C3 is a self-rated pass: `met` today

        [$status, $waiting, $ledger] = $this->react(3, $request);

        $this->assertSame('superseded', $status, 'the only person waiting is no longer short, so the request is closed');
        $this->assertSame(0, $waiting);
        $this->assertSame('done', $ledger);
    }

    public function test_with_the_self_rating_switch_on_a_self_rated_pass_does_not_close_the_request(): void
    {
        $this->allOn();
        $request = $this->openRequest(3);

        [$status, $waiting, $ledger, $why] = $this->react(3, $request);

        $this->assertSame('open', $status, 'unverified is not met');
        $this->assertSame(1, $waiting, 'she stays on the waiting list');
        $this->assertSame('skipped', $ledger);
        $this->assertStringContainsString('unverified', $why);
    }

    public function test_with_the_stale_switch_on_an_old_pass_does_not_close_the_request_and_a_verified_pass_still_does(): void
    {
        $this->allOn();

        $old = $this->openRequest(5);
        [$status, $waiting] = $this->react(5, $old);
        $this->assertSame(['open', 1], [$status, $waiting], 'C5 passed once, a long time ago: stale, re-check first');

        // a verified, recent pass is the one thing that closes it (C7)
        DB::table('g2g_event_delivery')->truncate();
        $verified = $this->openRequest(7);
        [$status, $waiting, $ledger] = $this->react(7, $verified);
        $this->assertSame(['superseded', 0, 'done'], [$status, $waiting, $ledger]);
    }

    public function test_with_the_no_target_switch_on_a_requirement_with_no_level_does_not_close_the_request(): void
    {
        $this->allOn();
        $request = $this->openRequest(1);

        [$status, $waiting, $ledger, $why] = $this->react(1, $request);

        $this->assertSame(['open', 1, 'skipped'], [$status, $waiting, $ledger]);
        $this->assertStringContainsString('no_target', $why);
    }
}
