<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Cross-Product Service JWT (G2G -> Enterprise Brain)
    |--------------------------------------------------------------------------
    |
    | Mirrors g2gv0's lib/brain/cross-product-jwt.ts exactly: same hand-rolled
    | HS256 shape, same claims, same lifetime. `jwt_secret` MUST be
    | byte-identical to:
    |   - g2gv0's own .env.local `HPBRAIN_CROSS_PRODUCT_JWT_SECRET`
    |   - hpbrain_backend's own `CROSS_PRODUCT_JWT_SECRETS` value
    | A different value signs tokens Enterprise Brain will reject.
    |
    | See App\Support\CrossProductJwt (the signer) and
    | App\Services\Integrations\EbEnrichmentIngestClient (the only caller today).
    */
    'jwt_secret' => env('CROSS_PRODUCT_JWT_SECRET', ''),

    'jwt_ttl_seconds' => 60,

    /*
    |--------------------------------------------------------------------------
    | Enterprise Brain (hpbrain_backend) base URL
    |--------------------------------------------------------------------------
    |
    | Same env var name g2gv0 already uses for the same purpose
    | (process.env.HPBRAIN_API_URL in lib/brain/graphEnrichmentClient.ts),
    | so the two repos' .env files read as a matched pair.
    */
    'eb_base_url' => rtrim((string) env('HPBRAIN_API_URL', 'http://localhost:8000'), '/'),
];
