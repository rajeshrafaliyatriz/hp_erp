<?php

namespace App\Domain\Social\Agent\Picture\Sources;

use App\Domain\Social\Agent\Picture\PictureNormalizer;
use App\Domain\Social\Agent\Picture\PicturePrompt;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Pollinations: a free picture service that needs no key. GET {base}/prompt/{prompt}?width=..&height=..&nologo=true&model=flux.
 * It is the last AI source because it has no promise of service: anything that is not a real picture simply hands over to the next source.
 */
final class PollinationsPicture implements PictureSource
{
    public function name(): string
    {
        return 'pollinations';
    }

    public function configured(): bool
    {
        return (bool) config('social_agent.pollinations.enabled', true) && trim((string) config('social_agent.pollinations.base')) !== '';
    }

    public function generate(string $prompt, int $size, int $timeoutSeconds): string
    {
        $url = rtrim((string) config('social_agent.pollinations.base'), '/').'/prompt/'.rawurlencode(PicturePrompt::finish($prompt))
            .'?width='.$size.'&height='.$size.'&nologo=true&model=flux';

        try {
            $response = Http::withHeaders(['Accept' => 'image/*'])
                ->withOptions(PictureHttp::options())
                ->timeout(max(5, $timeoutSeconds))
                ->connectTimeout(10)
                ->get($url);
        } catch (ConnectionException|GuzzleException) {
            throw new SourceUnavailable('Pollinations did not answer in time.');
        }

        if (! $response->successful()) {
            throw new SourceUnavailable('Pollinations had an error.');
        }
        if (PictureHttp::tooBig($response)) {
            throw new SourceUnavailable('Pollinations sent an answer that is too big.', 'unusable');
        }

        $body = $response->body();
        if (! PictureNormalizer::looksLikeImage($body, (int) config('social_agent.picture.min_bytes', 8192))) {
            throw new SourceUnavailable('Pollinations did not send a picture.', 'unusable');
        }

        return $body;
    }
}
