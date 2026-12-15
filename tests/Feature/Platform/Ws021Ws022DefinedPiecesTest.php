<?php

namespace Tests\Feature\Platform;

use App\Services\Events\EventCatalogue;
use App\Services\Platform\ApprovalEngine;
use Tests\TestCase;

/**
 * Two small things the WS-021 and WS-022 fixes rely on, which were first only named in a report and are now DEFINED, so they must stay defined (15 Dec 2026):
 *
 *   - `platform_services.auto_decisions_enabled` was read by the engine and by the save refusal, and defined nowhere: the answer was "off" by accident. It is now a real key,
 *     off unless an operator turns it on in the environment file (G2G_PLATFORM_AUTO_DECIDE).
 *   - the audit event `platform.approval.chain_voided` was recorded by the engine but listed nowhere in `EventCatalogue`, so no consumer would ever see it. It is now listed, for the
 *     audit log only (a projector, never a reactor: it must not trigger anything).
 *
 * No database is needed: both are plain reads of configuration and of a constant.
 */
class Ws021Ws022DefinedPiecesTest extends TestCase
{
    public function test_the_automatic_decision_switch_is_a_defined_key_and_is_off_by_default(): void
    {
        $this->assertArrayHasKey(
            'auto_decisions_enabled',
            config('platform_services'),
            'the key must be defined in config/platform_services.php, not left to an undefined default'
        );
        $this->assertFalse(ApprovalEngine::autoDecisionsEnabled(), 'automatic approval and rejection stay off until an operator switches them on');
    }

    public function test_the_switch_follows_the_configuration_when_an_operator_turns_it_on(): void
    {
        config(['platform_services.auto_decisions_enabled' => true]);
        $this->assertTrue(ApprovalEngine::autoDecisionsEnabled());

        config(['platform_services.auto_decisions_enabled' => false]);
        $this->assertFalse(ApprovalEngine::autoDecisionsEnabled());
    }

    public function test_the_voided_chain_event_is_catalogued_for_the_audit_log_only(): void
    {
        $this->assertArrayHasKey('platform.approval.chain_voided', EventCatalogue::SHIPPED);
        $this->assertSame(
            ['AuditLogProjector' => EventCatalogue::PROJECTOR],
            EventCatalogue::SHIPPED['platform.approval.chain_voided'],
            'a projector into the audit log and nothing else: this event must not start anything'
        );
        $this->assertSame([], EventCatalogue::assertInvariants(), 'the catalogue as a whole must still be coherent');
    }
}
