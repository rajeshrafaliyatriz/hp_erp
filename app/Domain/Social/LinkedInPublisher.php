<?php

namespace App\Domain\Social;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * The LinkedIn calls used to publish to an organisation Page. Same contract as MetaPublisher: LinkedIn accepts no idempotency key, so a write
 * separates "certainly not posted" from "do not know". The account id is the numeric organisation id.
 */
class LinkedInPublisher
{
    private const TIMEOUT = 30;

    private const BASE = 'https://api.linkedin.com/rest/';

    /** LinkedIn builds no preview for a link sent through the API, so the link goes in the text. */
    public function caption(SocialPost $post, string $platform = 'linkedin'): string
    {
        $text = trim((string) $post->message);

        return $post->link_url ? $text . "\n\n" . $post->link_url : $text;
    }

    /**
     * Step 1 of a post with an image: nothing is visible yet, so any failure here is safe to try again.
     * `ok` carries the image urn.
     */
    public function uploadImage(string $token, string $organisationId, SocialPost $post): PublishOutcome
    {
        try {
            $started = $this->client($token)->post(self::BASE . 'images?action=initializeUpload', [
                'initializeUploadRequest' => ['owner' => $this->urn($organisationId)],
            ]);
            if (! $started->successful()) {
                return $this->failure($started);
            }
            $url = (string) $started->json('value.uploadUrl');
            $image = $started->json('value.image');
            // The token goes to this address, so it must be LinkedIn's own.
            if (! is_string($image) || $image === '' || ! preg_match('#^https://([a-z0-9-]+\.)*linkedin\.com/#i', $url)) {
                return PublishOutcome::unknown('LinkedIn did not give an address for the image.');
            }
            $bytes = Storage::disk(config('social_publishing.disk'))->get((string) $post->media_path);
            if (! is_string($bytes) || $bytes === '') {
                return PublishOutcome::refused('The stored image could not be read. Upload it again.');
            }
            $sent = Http::withToken($token)->timeout(60)->withBody($bytes, (string) $post->media_mime)->put($url);

            return $sent->successful() ? PublishOutcome::ok($image) : $this->failure($sent);
        } catch (\Throwable) {
            return PublishOutcome::unknown('The image could not be sent to LinkedIn.');
        }
    }

    /** FINISHED | IN_PROGRESS | ERROR, or null when it could not be read. */
    public function imageStatus(string $token, string $imageUrn): ?string
    {
        $status = $this->read($token, 'images/' . rawurlencode($imageUrn))['status'] ?? null;

        return match ($status) {
            'AVAILABLE' => 'FINISHED',
            'PROCESSING_FAILED' => 'ERROR',
            'PROCESSING', 'WAITING_UPLOAD' => 'IN_PROGRESS',
            default => null,
        };
    }

    /** The call that makes the post visible. */
    public function publish(string $token, string $organisationId, SocialPost $post, ?string $imageUrn): PublishOutcome
    {
        $body = [
            'author' => $this->urn($organisationId),
            'commentary' => $this->escape($this->caption($post)),
            'visibility' => 'PUBLIC',
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => false,
        ] + ($imageUrn ? ['content' => ['media' => ['id' => $imageUrn]]] : []);
        try {
            $response = $this->client($token)->post(self::BASE . 'posts', $body);
        } catch (\Throwable) {
            return PublishOutcome::unknown('The connection to LinkedIn failed before an answer arrived.');
        }
        if ($response->successful()) {
            $id = $response->header('x-restli-id');

            return $id !== '' ? PublishOutcome::ok($id) : PublishOutcome::unknown('LinkedIn answered without a post id.');
        }

        return $this->failure($response);
    }

    public function permalink(string $token, string $platform, string $postId): ?string
    {
        return preg_match('/^urn:li:(share|ugcPost):\d+$/', $postId) ? "https://www.linkedin.com/feed/update/{$postId}/" : null;
    }

    /**
     * Looks on the Page for a post with this exact text made since we started. Not finding it does NOT prove it was not posted.
     *
     * @param  list<string>  $taken  ids already recorded for other posts
     * @return array{id: string, permalink: ?string}|null
     */
    public function findPost(string $token, string $platform, string $organisationId, string $text, CarbonInterface $since, array $taken): ?array
    {
        $data = $this->read($token, 'posts', [
            'q' => 'author', 'author' => $this->urn($organisationId), 'count' => 25, 'sortBy' => 'LAST_MODIFIED',
        ], ['X-RestLi-Method' => 'FINDER'])['elements'] ?? [];
        $earliest = $since->copy()->subMinutes(2)->getTimestamp() * 1000;
        foreach ((array) $data as $item) {
            $id = $item['id'] ?? null;
            $body = $item['commentary'] ?? null;
            $time = $item['createdAt'] ?? $item['publishedAt'] ?? null;
            if (! is_string($id) || ! is_string($body) || ! is_numeric($time) || in_array($id, $taken, true)) {
                continue;
            }
            if ($this->plain($body) !== $this->plain($text) || (float) $time < $earliest) {
                continue;
            }

            return ['id' => $id, 'permalink' => $this->permalink($token, $platform, $id)];
        }

        return null;
    }

    /**
     * LinkedIn's "little text" format treats these characters as markup, and an unescaped one can cut the text short. A # that starts a word
     * is left alone so that hashtags stay hashtags.
     */
    public function escape(string $text): string
    {
        return (string) preg_replace('/[\\\\|{}@\[\]()<>*_~]|#(?![\p{L}\p{N}])/u', '\\\\$0', $text);
    }

    /** Text as a person reads it, whichever way LinkedIn gives it back. */
    private function plain(string $text): string
    {
        $text = (string) preg_replace('/\{hashtag\|\\\\?#\|([^}]*)\}/u', '#$1', $text);
        $text = (string) preg_replace('/\\\\([\\\\|{}@\[\]()<>#*_~])/', '$1', $text);

        return trim(str_replace("\r\n", "\n", $text));
    }

    private function urn(string $organisationId): string
    {
        return 'urn:li:organization:' . $organisationId;
    }

    private function client(string $token): PendingRequest
    {
        return Http::withToken($token)->timeout(self::TIMEOUT)->withHeaders([
            'Linkedin-Version' => (string) config('signals_connectors.linkedin.version'),
            'X-Restli-Protocol-Version' => '2.0.0',
        ]);
    }

    private function failure(Response $response): PublishOutcome
    {
        $status = $response->status();
        if ($status === 429) {
            return PublishOutcome::rateLimited('LinkedIn rate limit reached.');
        }
        if ($status === 401) {
            return PublishOutcome::refused('The publish permission has expired. Enable publishing again for this account.', true);
        }
        // Only these mean LinkedIn turned the request down. Anything else (a conflict, a server error) may have gone through.
        if (! in_array($status, [400, 403, 404, 422, 426], true)) {
            return PublishOutcome::unknown("LinkedIn returned an unclear answer (HTTP {$status}).");
        }
        $reason = (string) ($response->json('message') ?: 'No reason given.');
        if ($status === 403) {
            $reason .= ' Check that the person who enabled publishing is an administrator or content admin of this Page.';
        }

        return PublishOutcome::refused('LinkedIn refused the post: ' . mb_substr($reason, 0, 300));
    }

    /** A read that never throws: an empty answer means "could not tell". */
    private function read(string $token, string $path, array $query = [], array $headers = []): array
    {
        try {
            $response = $this->client($token)->withHeaders($headers)->get(self::BASE . $path, $query ?: null);
        } catch (\Throwable) {
            return [];
        }

        return $response->successful() ? (array) $response->json() : [];
    }
}
