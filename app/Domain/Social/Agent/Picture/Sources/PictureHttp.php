<?php

namespace App\Domain\Social\Agent\Picture\Sources;

use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * What every picture request carries. An answer may not send us somewhere else (no redirects: a hostile or hijacked service could point us at an
 * address inside the network), and no answer may be bigger than MAX_BYTES (a broken or hostile service cannot fill the server's memory).
 */
final class PictureHttp
{
    /** A real 1080 px picture is a few hundred KB; 20 MB is already far too much. */
    public const MAX_BYTES = 20971520;

    /**
     * Guzzle options for Http::withOptions(). on_headers stops a transfer whose Content-Length is already too big; progress stops one that grows
     * past the cap without announcing its size.
     *
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        return [
            'allow_redirects' => false,
            'on_headers' => static function (ResponseInterface $response): void {
                if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                    throw new RuntimeException('The answer is too big.');
                }
            },
            'progress' => static function ($downloadTotal, $downloaded): void {
                if ((int) $downloaded > self::MAX_BYTES || (int) $downloadTotal > self::MAX_BYTES) {
                    throw new RuntimeException('The answer is too big.');
                }
            },
        ];
    }

    /** True when the answer says it is bigger than the cap, or already is. Checked after the fact too, for a transport that ignores the callbacks above. */
    public static function tooBig(Response $response): bool
    {
        return (int) $response->header('Content-Length') > self::MAX_BYTES || strlen($response->body()) > self::MAX_BYTES;
    }
}
