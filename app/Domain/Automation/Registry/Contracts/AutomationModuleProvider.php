<?php

namespace App\Domain\Automation\Registry\Contracts;

use App\Domain\Automation\Registry\ActionDef;
use App\Domain\Automation\Registry\TriggerDef;

/**
 * How a module joins the workflow engine: ONE class, listed in config/automation.php, and the engine is never edited for it.
 *
 * A provider says which events of its module can start a workflow (triggers) and which things a workflow may do in its module (actions). It does not run
 * anything on a timer, does not own a table, and does not decide who may use it: the engine owns time, runs, retries, history and authority, so a second
 * module cannot grow a second engine.
 *
 * An action's runner is called with an idempotency key and must be safe to call again with the same one (a retry, a re-queued run, a crashed worker): it
 * either does the thing once or finds that it was already done. It must never send e-mail, SMS or any message outside the product; "tell someone" is the
 * core `notify` step, which writes an in-app notice only.
 */
interface AutomationModuleProvider
{
    /** The module key this provider belongs to: competency, crm, hrms, lms, organization, talent, task or platform. */
    public function module(): string;

    /** @return list<TriggerDef> */
    public function triggers(): array;

    /** @return list<ActionDef> */
    public function actions(): array;
}
