<?php

namespace App\Domain\Social\Agent\Picture\Sources;

use App\Domain\Social\Agent\Picture\PictureNormalizer;
use App\Domain\Social\Agent\Picture\PicturePrompt;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Cloudflare Workers AI, FLUX.1 schnell (free 10,000 neurons a day). POST {base}/accounts/{account}/ai/run/{model}.
 * The body is ONLY {"prompt", "steps"}: a "seed" field is refused with HTTP 400 (proven in g2gv0 scripts/client-presentation/generate-tour-art.mjs).
 * The answer is JSON {"result": {"image": "<base64>"}, "success": true}.
 */
final class CloudflarePicture implements PictureSource
{
    private const ALLOWANCE_WORDS = '/daily free allocation|used up your daily|free allocation|neurons|"code"\s*:\s*4006|\b4006\b/i';

    public function name(): string
    {
        return 'cloudflare';
    }

    public function configured(): bool
    {
        return $this->account() !== '' && trim((string) config('social_agent.cf.token')) !== '' && $this->model() !== '';
    }

    public function generate(string $prompt, int $size, int $timeoutSeconds): string
    {
        if (! $this->configured()) {
            throw new SourceRejected('Cloudflare is not set up.');
        }

        $url = rtrim((string) config('social_agent.cf.base'), '/').'/accounts/'.$this->account().'/ai/run/'.$this->model();
        $minBytes = (int) config('social_agent.picture.min_bytes', 8192);

        try {
            $response = Http::withToken(trim((string) config('social_agent.cf.token')))
                ->withOptions(PictureHttp::options())
                ->timeout(max(5, $timeoutSeconds))
                ->connectTimeout(10)
                ->asJson()
                ->post($url, ['prompt' => PicturePrompt::finish($prompt), 'steps' => max(1, (int) config('social_agent.cf.steps', 6))]);
        } catch (ConnectionException|GuzzleException) {
            throw new SourceUnavailable('Cloudflare did not answer in time.');
        }

        if (PictureHttp::tooBig($response)) {
            throw new SourceUnavailable('Cloudflare sent an answer that is too big.', 'unusable');
        }

        $status = $response->status();
        $body = $response->body();
        $type = strtolower((string) $response->header('Content-Type'));

        // Some Workers AI models answer with the picture itself instead of JSON.
        if ($response->successful() && str_starts_with($type, 'image/') && PictureNormalizer::looksLikeImage($body, $minBytes)) {
            return $body;
        }

        $json = $response->json();
        $image = is_array($json) ? data_get($json, 'result.image') : null;

        if ($response->successful() && is_string($image) && $image !== '') {
            $bytes = base64_decode($image, true);
            if ($bytes !== false && PictureNormalizer::looksLikeImage($bytes, $minBytes)) {
                return $bytes;
            }
            throw new SourceUnavailable('Cloudflare did not send a picture.', 'unusable');
        }

        // Not a picture: read what Cloudflare said (never the whole body, it can be long).
        $said = is_array($json) ? json_encode($json['errors'] ?? $json) : substr($body, 0, 1000);
        $said = is_string($said) ? substr($said, 0, 1500) : '';

        if ($status === 429 || preg_match(self::ALLOWANCE_WORDS, $said) === 1) {
            throw new SourceCreditFinished('Cloudflare says the daily free allowance is used.', null, true);
        }
        if ($status === 401 || $status === 403) {
            throw new SourceRejected('Cloudflare refused the key.');
        }

        throw new SourceUnavailable('Cloudflare did not make a picture.');
    }

    /** The account id goes into the path, so only a plain id is accepted. */
    private function account(): string
    {
        $account = trim((string) config('social_agent.cf.account'));

        return preg_match('/^[A-Za-z0-9_-]{6,64}$/', $account) === 1 ? $account : '';
    }

    /** Like "@cf/black-forest-labs/flux-1-schnell": it goes into the path, so only that shape is accepted. */
    private function model(): string
    {
        $model = trim((string) config('social_agent.cf.model'));

        return preg_match('~^@?[A-Za-z0-9][A-Za-z0-9._-]*(/[A-Za-z0-9][A-Za-z0-9._-]*)*$~', $model) === 1 ? $model : '';
    }
}
