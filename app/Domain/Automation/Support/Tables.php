<?php

namespace App\Domain\Automation\Support;

/** The engine's table names, so a rename is one edit and a typo is a compile-time constant, not a runtime "table not found". */
final class Tables
{
    public const AUTOMATION = 'g2g_automation';

    public const VERSION = 'g2g_automation_version';

    public const SCHEDULE = 'g2g_automation_schedule';

    public const RUN = 'g2g_automation_run';

    public const STEP = 'g2g_automation_run_step';

    public const HEARTBEAT = 'g2g_automation_heartbeat';

    /** The event store's delivery ledger the intake shares with every other consumer. */
    public const DELIVERY = 'g2g_event_delivery';
}
