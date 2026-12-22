<?php

namespace App\Support;

use RuntimeException;

/**
 * Mints the short-lived service JWT hpbrain_backend's Enterprise Brain accepts in place of
 * one of its own users' tokens — the PHP sibling of g2gv0's lib/brain/cross-product-jwt.ts.
 *
 * Hand-rolled HS256: this repo has no JWT package installed (JWT_SECRET/JWT_ALGO in .env
 * belong to a different, unrelated auth mechanism), and the g2gv0 file this mirrors is
 * itself a deliberate hand-roll via `node:crypto` rather than reusing jose's higher-level
 * helpers. Same claims, same 60s lifetime, same shared secret — so a token minted here and
 * one minted by the TypeScript signer are indistinguishable to Enterprise Brain.
 *
 * SERVER-SIDE / CLI ONLY. The secret (`cross_product.jwt_secret`, env CROSS_PRODUCT_JWT_SECRET)
 * must be byte-identical to g2gv0's HPBRAIN_CROSS_PRODUCT_JWT_SECRET and to hpbrain_backend's
 * own CROSS_PRODUCT_JWT_SECRETS value — a different value signs tokens EB will reject.
 */
final class CrossProductJwt
{
    private const ALG = 'HS256';

    private const ISS = 'G2G';

    /**
     * @throws RuntimeException when the shared secret is not configured
     */
    public static function mint(string $tenantId, string $onBehalfOf = 'system:ingest-command'): string
    {
        $secret = (string) config('cross_product.jwt_secret', '');

        if ($secret === '') {
            throw new RuntimeException(
                'CROSS_PRODUCT_JWT_SECRET is not set. Copy it character-for-character from '
                . "g2gv0's own .env.local HPBRAIN_CROSS_PRODUCT_JWT_SECRET value into this "
                . "repo's .env — a different value signs tokens Enterprise Brain will reject."
            );
        }

        $now = time();
        $ttl = (int) config('cross_product.jwt_ttl_seconds', 60);

        $header = ['alg' => self::ALG, 'typ' => 'JWT'];
        $payload = [
            'is_service' => true,
            'iss' => self::ISS,
            'tenant_id' => $tenantId,
            'on_behalf_of' => $onBehalfOf,
            'iat' => $now,
            'exp' => $now + $ttl,
        ];

        $segments = [
            self::base64UrlEncode((string) json_encode($header, JSON_UNESCAPED_SLASHES)),
            self::base64UrlEncode((string) json_encode($payload, JSON_UNESCAPED_SLASHES)),
        ];

        $signature = hash_hmac('sha256', implode('.', $segments), $secret, true);
        $segments[] = self::base64UrlEncode($signature);

        return implode('.', $segments);
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
