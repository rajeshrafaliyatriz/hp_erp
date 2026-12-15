<?php

namespace App\Domain\Communication\Driver;

/**
 * One way of sending (CONTRACT.md section 3). A driver makes ONE attempt through the sender that already exists for its channel and reports what the provider said, in the words of
 * DriverResult. It writes nothing to the ledger (Communicator and the dispatcher do), never throws for a provider problem, and never reaches a provider through any path but the
 * existing sender: the floor and the sandbox rule live under those senders, so they apply to every driver without a driver having to remember them.
 */
interface Driver
{
    public function send(DriverMessage $message): DriverResult;
}
