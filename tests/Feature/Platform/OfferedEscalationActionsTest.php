<?php

namespace Tests\Feature\Platform;

use App\Services\Platform\PlatformRegistry;
use Tests\TestCase;

/**
 * What the Approvals screen OFFERS for "when the time is up" (the owner left the decision on automatic approvals to the engineer, 15 Dec 2026: "nothing half-done").
 *
 * A choice that is then refused on save is a control that does not work. While the switch behind the automatic approve and reject is off (it always is, unless an operator
 * deliberately sets `G2G_PLATFORM_AUTO_DECIDE`), the screen does not offer them. The FULL list stays what validation compares against, so a chain that already carries one still
 * loads and the refusal sentence on saving one (pinned by Ws022Ws023DeadOptionsTest) is the same.
 */
class OfferedEscalationActionsTest extends TestCase
{
    /** @return list<string> the keys the registry payload offers */
    private function offered(): array
    {
        return array_column((new PlatformRegistry())->payload()['escalation_actions'], 'key');
    }

    public function test_with_the_switch_off_the_screen_offers_only_what_works(): void
    {
        config(['platform_services.auto_decisions_enabled' => false]);

        $this->assertSame(['none', 'remind', 'escalate'], $this->offered());
    }

    public function test_when_an_operator_deliberately_turns_the_switch_on_the_automatic_ones_appear_again(): void
    {
        config(['platform_services.auto_decisions_enabled' => true]);

        $this->assertSame(['none', 'remind', 'escalate', 'auto_approve', 'auto_reject'], $this->offered());
    }

    public function test_validation_still_knows_the_automatic_ones_so_the_refusal_sentence_does_not_change(): void
    {
        config(['platform_services.auto_decisions_enabled' => false]);
        $registry = new PlatformRegistry();

        $this->assertTrue($registry->hasEscalationAction('auto_approve'));
        $this->assertTrue($registry->hasEscalationAction('auto_reject'));
        $this->assertArrayHasKey('auto_approve', $registry->escalationActions(), 'the full list is untouched');
        $this->assertArrayNotHasKey('auto_approve', $registry->offeredEscalationActions());
    }
}
