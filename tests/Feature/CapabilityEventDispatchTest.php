<?php

namespace Tests\Feature;

use App\Services\Events\CapabilityGapResponder;
use App\Services\Events\Concerns\DrivesFromEventStore;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

final class ScopedCapabilityTestReactor
{
    use DrivesFromEventStore;

    public const CONSUMER = 'scoped_capability_test';
    public const HANDLES = ['test.capability'];

    /** @var list<int> */
    public array $seen = [];

    public function dispatch(object $event): void
    {
        $this->seen[] = (int) $event->id;
        DB::table('g2g_event_delivery')->insert([
            'event_id' => (int) $event->id,
            'consumer' => self::CONSUMER,
            'status' => 'done',
            'attempts' => 1,
        ]);
    }
}

class CapabilityEventDispatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('g2g_event', function ($t) {
            $t->bigIncrements('id');
            $t->string('event_uuid');
            $t->string('type');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type')->nullable();
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->text('payload');
            $t->text('metadata')->nullable();
            $t->string('correlation_id')->nullable();
            $t->string('causation_id')->nullable();
            $t->string('idempotency_key')->nullable();
            $t->string('occurred_at')->nullable();
            $t->string('recorded_at')->nullable();
        });
        Schema::create('g2g_event_delivery', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('event_id');
            $t->string('consumer');
            $t->string('status')->nullable();
            $t->integer('attempts')->default(0);
            $t->text('last_error')->nullable();
            $t->dateTime('completed_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('g2g_event_delivery');
        Schema::dropIfExists('g2g_event');
        Mockery::close();
        parent::tearDown();
    }

    public function test_capability_event_is_dispatched_after_commit_without_a_scheduler(): void
    {
        $responder = Mockery::mock(CapabilityGapResponder::class);
        $responder->shouldReceive('dispatch')->once()->with(Mockery::on(
            static fn (object $event): bool => (int) $event->sub_institute_id === 6
                && (string) $event->type === 'competency.rating_changed'
        ));
        $this->app->instance(CapabilityGapResponder::class, $responder);

        DB::transaction(function (): void {
            app(EventRecorder::class)->record(
                'competency.rating_changed', 6, 'competency', 444, 63,
                ['user_id' => 63, 'competency_id' => 444]
            );
        });

        $this->assertSame(1, DB::table('g2g_event')->count());
    }

    public function test_scoped_reactor_catch_up_never_reads_another_tenant(): void
    {
        $ids = [];
        foreach ([6, 7, 6] as $tenant) {
            $ids[] = DB::table('g2g_event')->insertGetId([
                'event_uuid' => (string) \Illuminate\Support\Str::uuid(),
                'type' => 'test.capability',
                'sub_institute_id' => $tenant,
                'payload' => '{}',
            ]);
        }

        $reactor = new ScopedCapabilityTestReactor();
        $reactor->scopeTo(6, [$ids[0], $ids[1], $ids[2]]);

        $this->assertSame(2, $reactor->pendingCount());
        $this->assertSame(2, $reactor->catchUp(10));
        $this->assertSame([$ids[0], $ids[2]], $reactor->seen);
        $this->assertSame(0, DB::table('g2g_event_delivery')->where('event_id', $ids[1])->count());
    }
}
