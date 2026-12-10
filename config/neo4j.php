<?php

return [
    /*
    |--------------------------------------------------------------------------
    | G2G Neo4j Connection Configuration
    |--------------------------------------------------------------------------
    |
    | Verified environment mapping (2026-12-03):
    |   - G2G Browser : http://dev.triz.co.in:7474/browser/preview/
    |   - G2G Bolt    : bolt://dev.triz.co.in:7687 (database: neo4j)
    |   - K12 Browser : http://dev.triz.co.in:7475/browser/preview/
    |   - K12 Bolt    : bolt://dev.triz.co.in:7688 (DO NOT target from G2G)
    |
    | Never read env() directly in Neo4jService when config caching is active;
    | read from config('neo4j.*') instead. Credentials must come from .env only.
    */

    'uri' => env('NEO4J_URI', ''),

    'username' => env('NEO4J_USERNAME', ''),

    'password' => env('NEO4J_PASSWORD', ''),

    'database' => env('NEO4J_DATABASE', 'neo4j'),

    /*
    |--------------------------------------------------------------------------
    | Environment Isolation & Sync Guards
    |--------------------------------------------------------------------------
    |
    | Prevents G2G sync workers or migrations from accidentally writing to the
    | K12 Neo4j instance (bolt://dev.triz.co.in:7688). Set expected_port to
    | null only if a non-standard deployment port is intentionally configured.
    */
    'expected_port' => env('G2G_GRAPH_EXPECTED_PORT', 7687),

    'forbidden_ports' => [7688, 7475],

    'sync' => [
        'enabled' => (bool) env('G2G_GRAPH_SYNC_ENABLED', true),
        'batch_size' => (int) env('G2G_GRAPH_BATCH_SIZE', 500),
        'max_retries' => (int) env('G2G_GRAPH_MAX_RETRIES', 5),
        'trigger_disable_var' => '@g2g_graph_sync_off',
    ],
];
