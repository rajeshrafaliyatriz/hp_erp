<?php

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * WS-050: replay is a write-shaped endpoint even though the controller refuses
 * reactor consumers. A view-only caller must stop at the route gate; an editor
 * must reach the controller and receive its honest reactor refusal.
 */
class EventBusReplayAuthorizationTest extends TestCase
{
    use BuildsAutomationWorld;

    private const EVENT_BUS = '/platform-services/event-bus';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();

        DB::table('tblmenumaster_g2g')->insert([
            'menu_name' => 'Event Bus',
            'access_link' => self::EVENT_BUS,
            'status' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    public function test_view_only_is_stopped_but_editor_reaches_the_controller_refusal_for_a_reactor(): void
    {
        $eventId = $this->reactorEvent();
        $payload = ['event_id' => $eventId, 'consumer' => 'OnboardingLauncher'];

        $viewer = $this->person('employee', [self::EVENT_BUS => ['view']]);
        $editor = $this->person('employee', [self::EVENT_BUS => ['view', 'edit']]);

        $this->postJson('/api/platform/events/replay', $payload, $viewer['h'])
            ->assertStatus(403)
            ->assertJsonPath('message', 'Your role does not have access to this screen.');

        $this->postJson('/api/platform/events/replay', $payload, $editor['h'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Only projectors can be replayed here. A reactor has side effects — enrolling somebody, issuing a certificate, sending a notification — and replaying it would do those things again.')
            ->assertJsonPath('errors.consumer.0', 'Not a projector.');
    }

    private function reactorEvent(): int
    {
        return (int) DB::table('g2g_event')->insertGetId([
            'event_uuid' => (string) Str::uuid(),
            'type' => 'employee.hired',
            'sub_institute_id' => self::T,
            'entity_type' => 'employee',
            'entity_id' => 1,
            'actor_id' => null,
            'acting_for_id' => null,
            'payload' => json_encode(['offer_id' => 1]),
            'metadata' => null,
            'correlation_id' => null,
            'causation_id' => null,
            'idempotency_key' => 'ws050-' . uniqid(),
            'occurred_at' => now(),
            'recorded_at' => now(),
        ]);
    }
}
