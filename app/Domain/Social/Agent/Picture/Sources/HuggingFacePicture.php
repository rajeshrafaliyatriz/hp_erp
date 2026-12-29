<?php

namespace App\Domain\Social\Agent\Picture\Sources;

use App\Domain\Social\Agent\Picture\PictureNormalizer;
use App\Domain\Social\Agent\Picture\PicturePrompt;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Hugging Face Inference (free monthly credit). POST {base}/{model} with {"inputs": prompt, "parameters": {"num_inference_steps": 4}}; the answer is the image itself.
 * Models are tried in config order: a model that was removed from the endpoint (404/410) hands over to the next one.
 */
final class HuggingFacePicture implements PictureSource
{
    private const CREDIT_WORDS = '/monthly included credits|exceeded your monthly|pre-?paid credits|purchase more credits|credit balance|out of credits|credits? (?:are|is|have been) (?:used|exhausted|finished)/i';

    public function name(): string
    {
        return 'huggingface';
    }

    public function configured(): bool
    {
        return trim((string) config('social_agent.hf.token')) !== '' && $this->models() !== [];
    }

    public function generate(string $prompt, int $size, int $timeoutSeconds): string
    {
        $token = trim((string) config('social_agent.hf.token'));
        if ($token === '') {
            throw new SourceRejected('Hugging Face has no key.');
        }

        $base = rtrim((string) config('social_agent.hf.base'), '/');
        $steps = max(1, (int) config('social_agent.hf.steps', 4));
        $prompt = PicturePrompt::finish($prompt);
        $minBytes = (int) config('social_agent.picture.min_bytes', 8192);

        foreach ($this->models() as $model) {
            try {
                $response = Http::withToken($token)
                    ->withHeaders(['Accept' => 'image/png, image/jpeg, image/webp'])
                    ->withOptions(PictureHttp::options())
                    ->timeout(max(5, $timeoutSeconds))
                    ->connectTimeout(10)
                    ->asJson()
                    ->post($base.'/'.$model, ['inputs' => $prompt, 'parameters' => ['num_inference_steps' => $steps]]);
            } catch (ConnectionException|GuzzleException) {
                throw new SourceUnavailable('Hugging Face did not answer in time.');
            }

            if (PictureHttp::tooBig($response)) {
                throw new SourceUnavailable('Hugging Face sent an answer that is too big.', 'unusable');
            }

            $status = $response->status();
            $body = $response->body();

            if ($response->successful()) {
                if (PictureNormalizer::looksLikeImage($body, $minBytes)) {
                    return $body;
                }
                if (preg_match(self::CREDIT_WORDS, substr($body, 0, 2000)) === 1) {
                    throw new SourceCreditFinished('Hugging Face says the monthly credit is used.');
                }
                throw new SourceUnavailable('Hugging Face did not send a picture.', 'unusable');
            }

            // The error body is read first: a "credits used" sentence wins over the status number.
            if ($status === 402 || preg_match(self::CREDIT_WORDS, substr($body, 0, 2000)) === 1) {
                throw new SourceCreditFinished('Hugging Face says the monthly credit is used.');
            }
            if ($status === 401 || $status === 403) {
                throw new SourceRejected('Hugging Face refused the key.');
            }
            if ($status === 429) {
                throw new SourceCreditFinished('Hugging Face asks to slow down.', (int) config('social_agent.picture.rate_park_minutes', 5), false, 'busy');
            }
            if ($status >= 500) {
                throw new SourceUnavailable('Hugging Face had an error.');
            }
            // 404 / 410 (model removed) and any other refusal of this one model: try the next model.
        }

        throw new SourceUnavailable('No Hugging Face model could make a picture.');
    }

    /** @return list<string> model ids that look like "owner/name" (anything else in the config is ignored) */
    private function models(): array
    {
        $models = [];
        foreach ((array) config('social_agent.hf.models', []) as $model) {
            $model = trim((string) $model);
            if ($model !== '' && preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]*(/[A-Za-z0-9][A-Za-z0-9._-]*)?$~', $model) === 1) {
                $models[] = $model;
            }
        }

        return $models;
    }
}
