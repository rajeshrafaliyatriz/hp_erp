<?php

namespace App\Services\Graph;

use InvalidArgumentException;
use RuntimeException;

/**
 * G2G (`hp_erp`) and K12/LMS+PAL run two completely separate Neo4j instances
 * on the same host (`dev.triz.co.in`): G2G on Bolt port 7687, K12 on 7688
 * (Browser 7475). They share nothing — writing G2G data to 7688, or reading
 * K12 data back into a G2G response, would silently corrupt or leak across
 * two different products.
 *
 * `config/neo4j.php` already declared `forbidden_ports`/`expected_port` as
 * the intended guard against a misconfigured `.env` doing exactly that, but
 * nothing read those keys — `Neo4jService` built its client straight from
 * `env()` with no check at all. This is that check, extracted as a pure,
 * unit-testable function so it can be asserted without a live connection,
 * called from `Neo4jService`'s constructor so every caller (existing and
 * future) is protected the moment this ships.
 */
class Neo4jTargetGuard
{
    /**
     * @param  int[]  $forbiddenPorts
     *
     * @throws RuntimeException if the URI's port is forbidden or doesn't match the expected port.
     */
    public static function assertAllowed(string $uri, ?int $expectedPort, array $forbiddenPorts): void
    {
        $port = self::portOf($uri);

        if ($port === null) {
            throw new RuntimeException("Neo4jTargetGuard: could not parse a port out of NEO4J_URI ({$uri}).");
        }

        if (in_array($port, $forbiddenPorts, true)) {
            throw new RuntimeException(
                "Neo4jTargetGuard: refusing to connect to port {$port} — this is a forbidden port ".
                '(the K12/LMS+PAL Neo4j instance, not G2G\'s). Check NEO4J_URI in .env.'
            );
        }

        if ($expectedPort !== null && $port !== $expectedPort) {
            throw new RuntimeException(
                "Neo4jTargetGuard: NEO4J_URI points at port {$port}, but G2G_GRAPH_EXPECTED_PORT ".
                "is {$expectedPort}. Refusing to connect to an unexpected Neo4j instance."
            );
        }
    }

    private static function portOf(string $uri): ?int
    {
        if ($uri === '') {
            throw new InvalidArgumentException('Neo4jTargetGuard: NEO4J_URI is empty.');
        }

        $port = parse_url($uri, PHP_URL_PORT);

        return is_int($port) ? $port : null;
    }
}
