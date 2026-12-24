<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * No test inherits another test's time limit.
     *
     * Two production paths call `set_time_limit(300)` (Signals: `AiFilePreview`, `AiSignalConnectorController`). In a web request that is right. In ONE PHPUnit process it starts a
     * 300-second countdown that nothing resets, so every test after the first one that reaches it runs inside that countdown, and a suite that takes longer is killed with
     * "Maximum execution time of 300 seconds exceeded". That is how the GitHub `Backend` run died at about 45% of its tests on every branch (21 Dec 2026). Resetting the limit before each
     * test keeps the limit a property of the one test that sets it. A genuinely hung test is still stopped by the CI job's own timeout.
     */
    protected function setUp(): void
    {
        parent::setUp();

        @set_time_limit(0);
    }
}
