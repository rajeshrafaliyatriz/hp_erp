<?php

namespace App\Domain\Social;

use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Video upload with YouTube's resumable protocol. One session makes at most one video, so the only safe things after an unclear answer are to
 * ASK that session what it has, and to send the rest INTO it. A second session is never started for an upload whose outcome is not known.
 */
class YouTubePublisher
{
    /** Where the upload session is opened: Google's own address unless a stand-in server is being rehearsed against (social_publishing.youtube_upload_base). */
    private function startUrl(): string
    {
        $base = rtrim((string) config('social_publishing.youtube_upload_base'), '/');

        return ($base !== '' ? $base : 'https://www.googleapis.com') . '/upload/youtube/v3/videos?uploadType=resumable&part=snippet%2Cstatus';
    }

    /** The description exactly as it is sent. */
    public function caption(SocialPost $post, string $platform = 'youtube'): string
    {
        $text = trim((string) $post->message);

        return $post->link_url ? $text . "\n\n" . $post->link_url : $text;
    }

    /** Opens the upload session. No video exists yet, so any failure here is safe to try again. `ok` carries the session address. */
    public function startUpload(string $token, SocialPost $post): PublishOutcome
    {
        $size = $this->size($post);
        if ($size === 0) {
            // Storage may be down for a moment and no video exists yet, so this is tried again (and given up after the usual attempts), not failed at once.
            return PublishOutcome::unknown('The stored video could not be read.');
        }
        try {
            $response = Http::withToken($token)->timeout(30)->withOptions(['allow_redirects' => false])
                ->withHeaders(['X-Upload-Content-Length' => (string) $size, 'X-Upload-Content-Type' => (string) $post->media_mime])
                ->withBody((string) json_encode([
                    'snippet' => ['title' => (string) $post->title, 'description' => $this->caption($post)],
                    'status' => ['privacyStatus' => 'public', 'selfDeclaredMadeForKids' => (bool) $post->made_for_kids],
                ]), 'application/json; charset=UTF-8')
                ->post($this->startUrl());
        } catch (\Throwable) {
            return PublishOutcome::unknown('YouTube could not be reached.');
        }
        if (! $response->successful()) {
            return $this->failure($response);
        }
        $url = (string) $response->header('Location');

        // The token and the video go to this address, so it must be Google's own.
        return $this->googleUrl($url) ? PublishOutcome::ok($url) : PublishOutcome::unknown('YouTube did not give an address for the video.');
    }

    /** Sends the file from `$offset` on, as a stream. `ok` carries the video id. */
    public function upload(string $token, string $sessionUrl, SocialPost $post, int $offset): PublishOutcome
    {
        $size = $this->size($post);
        $stream = null;
        try {
            $stream = Storage::disk(config('social_publishing.disk'))->readStream((string) $post->media_path);
            if (! is_resource($stream) || $size === 0 || $offset >= $size) {
                return PublishOutcome::unknown('The stored video could not be read.');
            }
            $body = Utils::streamFor($stream);
            if ($offset > 0) {
                $body = $this->from($body, $offset);
            }
            $headers = ['Content-Length' => (string) ($size - $offset)]
                + ($offset > 0 ? ['Content-Range' => "bytes {$offset}-" . ($size - 1) . "/{$size}"] : []);
            $response = Http::withToken($token)->timeout($this->timeout())->withOptions(['allow_redirects' => false])
                ->withHeaders($headers)->withBody($body, (string) $post->media_mime)->put($sessionUrl);
        } catch (\Throwable) {
            return PublishOutcome::unknown('The connection to YouTube broke during the upload.');
        }
        if (in_array($response->status(), [200, 201], true)) {
            return $this->videoId($response);
        }
        // Only these say the upload itself was turned down.
        if (in_array($response->status(), [400, 401, 403], true)) {
            return $this->failure($response);
        }

        return PublishOutcome::unknown("YouTube returned an unclear answer (HTTP {$response->status()}).");
    }

    /**
     * Asks the session what happened to the upload. Changes nothing.
     *
     * @return array{state: 'done'|'incomplete'|'gone'|'unclear', id: ?string, offset: int}  gone = the session no longer exists
     */
    public function status(string $token, string $sessionUrl, SocialPost $post): array
    {
        $answer = fn (string $state, ?string $id = null, int $offset = 0) => ['state' => $state, 'id' => $id, 'offset' => $offset];
        $size = $this->size($post);
        if ($size === 0 || ! $this->googleUrl($sessionUrl)) {
            return $answer('unclear');
        }
        try {
            $response = Http::withToken($token)->timeout(30)->withOptions(['allow_redirects' => false])
                ->withHeaders(['Content-Length' => '0', 'Content-Range' => "bytes */{$size}"])->send('PUT', $sessionUrl);
        } catch (\Throwable) {
            return $answer('unclear');
        }
        if (in_array($response->status(), [200, 201], true)) {
            $made = $this->videoId($response);

            return $made->kind === 'ok' ? $answer('done', $made->id) : $answer('unclear');
        }
        if ($response->status() === 308) {
            $range = (string) $response->header('Range');

            return $answer('incomplete', null, preg_match('/^bytes=0-(\d+)$/', $range, $m) ? (int) $m[1] + 1 : 0);
        }

        return $answer($response->status() === 404 ? 'gone' : 'unclear');
    }

    public function permalink(string $token, string $platform, string $videoId): ?string
    {
        return preg_match('/^[A-Za-z0-9_-]{5,64}$/', $videoId) ? 'https://www.youtube.com/watch?v=' . $videoId : null;
    }

    private function videoId(Response $response): PublishOutcome
    {
        $id = $response->json('id');

        return is_string($id) && $id !== '' ? PublishOutcome::ok($id) : PublishOutcome::unknown('YouTube answered without a video id.');
    }

    private function from(\Psr\Http\Message\StreamInterface $body, int $offset): \Psr\Http\Message\StreamInterface
    {
        if ($body->isSeekable()) {
            return new LimitStream($body, -1, $offset);
        }
        // A remote disk cannot seek: read past what YouTube already has, a megabyte at a time.
        for ($left = $offset; $left > 0; $left -= strlen($chunk)) {
            $chunk = $body->read(min(1048576, $left));
            if ($chunk === '') {
                throw new \RuntimeException('The stored video is shorter than expected.');
            }
        }

        return $body;
    }

    private function size(SocialPost $post): int
    {
        try {
            return (int) Storage::disk(config('social_publishing.disk'))->size((string) $post->media_path);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function timeout(): int
    {
        return max(60, (int) config('social_publishing.youtube_upload_timeout'));
    }

    /** The token and the video go to this address, so it must be Google's own (or, when a stand-in server is rehearsed against, the configured one). */
    private function googleUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $configured = strtolower((string) parse_url((string) config('social_publishing.youtube_upload_base'), PHP_URL_HOST));

        return preg_match('#^https://([a-z0-9-]+\.)*googleapis\.com/#i', $url) === 1 || ($configured !== '' && $host === $configured);
    }

    /** What an answer that is not a success means, as a PublishOutcome with the plain word the screens act on. */
    private function failure(Response $response): PublishOutcome
    {
        $status = $response->status();
        $why = (string) $response->json('error.errors.0.reason');
        if ($status === 429 || in_array($why, ['quotaExceeded', 'rateLimitExceeded', 'userRateLimitExceeded', 'uploadLimitExceeded'], true)) {
            // YouTube's quota is per day: an hour between looks, not a few minutes.
            return PublishOutcome::rateLimited('YouTube upload limit reached.', 60);
        }
        if ($status === 401) {
            return PublishOutcome::refused('The publish permission has expired. Enable publishing again for this account.', true);
        }
        if (! in_array($status, [400, 403], true)) {
            return PublishOutcome::unknown("YouTube returned an unclear answer (HTTP {$status}).");
        }
        $code = match (true) {
            in_array($why, ['invalidTitle', 'invalidDescription', 'invalidTags', 'invalidVideoMetadata', 'invalidCategoryId', 'invalidPublishAt', 'invalidRecordingDetails', 'defaultLanguageNotSet'], true) => PublishOutcome::CONTENT_REJECTED,
            $status === 403 => PublishOutcome::PERMISSION,
            in_array($why, ['mediaBodyRequired', 'invalidFilename', 'uploadNotFinished'], true) => PublishOutcome::MEDIA_REJECTED,
            default => PublishOutcome::OTHER,
        };

        return PublishOutcome::refused('YouTube refused the video: ' . mb_substr((string) ($response->json('error.message') ?: 'No reason given.'), 0, 300), false, $code);
    }
}
