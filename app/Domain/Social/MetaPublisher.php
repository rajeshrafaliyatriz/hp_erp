<?php

namespace App\Domain\Social;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * The Graph API calls used to publish. Meta accepts no idempotency key, so every write returns a PublishOutcome that separates
 * "certainly not posted" from "do not know", and the find* methods look for a post that may already exist.
 */
class MetaPublisher
{
    private const TIMEOUT = 30;

    /** The text exactly as it is sent, so that it can be matched when looking for the post again. */
    public function caption(SocialPost $post, string $platform): string
    {
        $text = trim((string) $post->message);
        // A Page photo has no link field; Instagram captions never have one. The link goes in the text.
        if ($post->link_url && ($platform === 'instagram_business' || $post->media_url)) {
            $text .= "\n\n" . $post->link_url;
        }

        return $text;
    }

    public function publishFacebook(string $token, string $pageId, SocialPost $post): PublishOutcome
    {
        $text = $this->caption($post, 'facebook_page');
        if ($post->media_url) {
            return $this->write($token, $pageId . '/photos', ['url' => $post->media_url, 'caption' => $text], 'post_id');
        }

        return $this->write($token, $pageId . '/feed', array_filter(['message' => $text, 'link' => $post->link_url]));
    }

    /** Step 1 of Instagram: nothing is visible yet, so any failure here is safe to try again. */
    public function createInstagramContainer(string $token, string $accountId, SocialPost $post): PublishOutcome
    {
        return $this->write($token, $accountId . '/media', ['image_url' => $post->media_url, 'caption' => $this->caption($post, 'instagram_business')]);
    }

    /** FINISHED | IN_PROGRESS | PUBLISHED | ERROR | EXPIRED, or null when it could not be read. */
    public function containerStatus(string $token, string $containerId): ?string
    {
        $status = $this->read($token, $containerId, ['fields' => 'status_code'])['status_code'] ?? null;

        return is_string($status) ? $status : null;
    }

    /** Step 2 of Instagram: this is the call that makes the post visible. */
    public function publishInstagram(string $token, string $accountId, string $containerId): PublishOutcome
    {
        return $this->write($token, $accountId . '/media_publish', ['creation_id' => $containerId]);
    }

    public function permalink(string $token, string $platform, string $postId): ?string
    {
        $field = $platform === 'facebook_page' ? 'permalink_url' : 'permalink';
        $url = $this->read($token, $postId, ['fields' => $field])[$field] ?? null;

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }

    /**
     * Looks on the account for a post with this exact text made since we started. Not finding it does NOT prove it was not posted.
     *
     * @param  list<string>  $taken  ids already recorded for other posts
     * @return array{id: string, permalink: ?string}|null
     */
    public function findPost(string $token, string $platform, string $accountId, string $text, CarbonInterface $since, array $taken): ?array
    {
        $facebook = $platform === 'facebook_page';
        $data = $this->read($token, $accountId . ($facebook ? '/feed' : '/media'), [
            'fields' => $facebook ? 'id,message,created_time,permalink_url,from{id}' : 'id,caption,timestamp,permalink',
            'limit' => 25,
        ])['data'] ?? [];
        $earliest = $since->copy()->subMinutes(2);
        foreach ((array) $data as $item) {
            $id = $item['id'] ?? null;
            $body = $item[$facebook ? 'message' : 'caption'] ?? null;
            $time = $item[$facebook ? 'created_time' : 'timestamp'] ?? null;
            if (! is_string($id) || ! is_string($body) || ! is_string($time) || in_array($id, $taken, true)) {
                continue;
            }
            if ($facebook && (string) ($item['from']['id'] ?? '') !== $accountId) {
                continue;
            }
            if ($this->normalise($body) !== $this->normalise($text) || Carbon::parse($time)->lt($earliest)) {
                continue;
            }
            $link = $item[$facebook ? 'permalink_url' : 'permalink'] ?? null;

            return ['id' => $id, 'permalink' => is_string($link) ? $link : null];
        }

        return null;
    }

    private function normalise(string $text): string
    {
        return trim(str_replace("\r\n", "\n", $text));
    }

    private function write(string $token, string $path, array $body, string $idField = 'id'): PublishOutcome
    {
        try {
            $response = Http::withToken($token)->asForm()->timeout(self::TIMEOUT)->post($this->url($path), $body);
        } catch (\Throwable) {
            return PublishOutcome::unknown('The connection to Meta failed before an answer arrived.');
        }
        if ($response->successful()) {
            $id = $response->json($idField) ?? $response->json('id');

            return is_string($id) && $id !== '' ? PublishOutcome::ok($id) : PublishOutcome::unknown('Meta answered without a post id.');
        }

        return $this->failure($response);
    }

    private function failure(Response $response): PublishOutcome
    {
        $status = $response->status();
        $code = (int) $response->json('error.code', 0);
        if ($status === 429 || in_array($code, [4, 9, 17, 32, 613], true)) {
            return PublishOutcome::rateLimited();
        }
        // Only a code known to mean "refused" counts as not posted. Everything else (1, 2, negative and unfamiliar codes) may have gone through.
        if ($status >= 500 || $response->json('error.is_transient') === true || ! $this->isDefiniteRefusal($code)) {
            return PublishOutcome::unknown("Meta returned a temporary error (HTTP {$status}).");
        }
        $reason = (string) ($response->json('error.error_user_msg') ?: $response->json('error.message') ?: 'No reason given.');
        if (in_array($code, [190, 102], true)) {
            return PublishOutcome::refused('The publish permission has expired. Enable publishing again for this account.', true);
        }

        return PublishOutcome::refused('Meta refused the post: ' . mb_substr($reason, 0, 300));
    }

    /** Bad parameter, expired or missing permission, policy block, duplicate, or a rejected image. */
    private function isDefiniteRefusal(int $code): bool
    {
        return in_array($code, [10, 100, 102, 190, 324, 368, 506, 9004, 36000, 36001, 36003], true) || ($code >= 200 && $code <= 299);
    }

    /** A read that never throws: an empty answer means "could not tell". */
    private function read(string $token, string $path, array $query): array
    {
        try {
            $response = Http::withToken($token)->timeout(self::TIMEOUT)->get($this->url($path), $query);
        } catch (\Throwable) {
            return [];
        }

        return $response->successful() ? (array) $response->json() : [];
    }

    private function url(string $path): string
    {
        return 'https://graph.facebook.com/' . config('signals_connectors.meta.graph_version') . '/' . $path;
    }
}
