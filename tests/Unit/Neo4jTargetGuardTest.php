<?php

namespace Tests\Unit;

use App\Services\Graph\Neo4jTargetGuard;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/**
 * `config/neo4j.php` declared `forbidden_ports` (the K12/LMS+PAL instance,
 * 7688/7475) and `expected_port` (G2G's own, 7687) as the intended guard
 * against a misconfigured `.env` pointing G2G's sync/read code at the wrong
 * Neo4j instance — but nothing read those keys; `Neo4jService` built its
 * client straight from `env()` with no check. This pins the extracted guard
 * function so it keeps doing what the config file's comments always claimed
 * it did, independent of a live connection.
 */
class Neo4jTargetGuardTest extends TestCase
{
    public function test_allows_the_expected_g2g_port(): void
    {
        Neo4jTargetGuard::assertAllowed('bolt://dev.triz.co.in:7687', 7687, [7688, 7475]);
        $this->addToAssertionCount(1); // no exception thrown
    }

    public function test_refuses_the_k12_bolt_port(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/forbidden port/');

        Neo4jTargetGuard::assertAllowed('bolt://dev.triz.co.in:7688', 7687, [7688, 7475]);
    }

    public function test_refuses_the_k12_browser_port(): void
    {
        $this->expectException(RuntimeException::class);

        Neo4jTargetGuard::assertAllowed('bolt://dev.triz.co.in:7475', 7687, [7688, 7475]);
    }

    public function test_refuses_a_port_that_is_not_forbidden_but_also_not_the_expected_one(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/unexpected Neo4j instance/');

        Neo4jTargetGuard::assertAllowed('bolt://dev.triz.co.in:9999', 7687, [7688, 7475]);
    }

    public function test_skips_the_expected_port_check_when_none_is_configured(): void
    {
        Neo4jTargetGuard::assertAllowed('bolt://dev.triz.co.in:9999', null, [7688, 7475]);
        $this->addToAssertionCount(1);
    }

    public function test_refuses_an_empty_uri(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Neo4jTargetGuard::assertAllowed('', 7687, [7688, 7475]);
    }

    public function test_refuses_a_uri_with_no_parsable_port(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/could not parse a port/');

        Neo4jTargetGuard::assertAllowed('bolt://dev.triz.co.in', 7687, [7688, 7475]);
    }
}
