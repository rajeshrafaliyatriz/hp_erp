<?php

namespace App\Domain\Social;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * The Graph API calls used to publish. Meta accepts no idempotency key, so every write returns a PublishOutcome that separates
 * "certainly not posted" from "do not know", and the find* methods look for a post that may already exist.
 *
 * Videos: an Instagram video is a Reel (a container with media_type=REELS, then the same publish call as an image). A Facebook Page video is ONE call
 * (/{page}/videos with a file_url Facebook fetches itself) whose answer is only "accepted": the video appears when Facebook has processed it, which videoState() reports.
 */
class MetaPublisher
{
    private const TIMEOUT = 30;

    /** Facebook fetches the video itself before it answers the upload call, so that one call is given longer. */
    private const VIDEO_TIMEOUT = 120;

    /** Throttling: 4 app, 9 account, 17 user, 32 page, 341 application limit, 613 custom limit. */
    private const RATE_CODES = [4, 9, 17, 32, 341, 613];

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
            return $this->write($token, $pageId . '/photos', ['url' => $post->media_url, 'caption' => $text], 'post_id', self::TIMEOUT, true);
        }

        return $this->write($token, $pageId . '/feed', array_filter(['message' => $text, 'link' => $post->link_url]));
    }

    /**
     * A Page video. This is the call that can make the post appear, so it is only ever made after "publish started" is written and never again on an unclear answer.
     * It answers with the video's id; whether Facebook has finished with it is read with videoState().
     */
    public function publishFacebookVideo(string $token, string $pageId, SocialPost $post): PublishOutcome
    {
        return $this->write($token, $pageId . '/videos', [
            'file_url' => $post->media_url, 'description' => $this->caption($post, 'facebook_page'), 'published' => 'true',
        ], 'id', self::VIDEO_TIMEOUT, true);
    }

    /**
     * What Facebook says about a video it accepted: the overall state (processing | ready | error | expired | upload_failed ...) and, when it failed, the reason it gave.
     * An unreadable answer is [null, null], which means "still waiting", never "failed".
     *
     * @return array{status: ?string, detail: ?string}
     */
    public function videoState(string $token, string $videoId): array
    {
        $status = $this->read($token, $videoId, ['fields' => 'status'])['status'] ?? null;
        if (! is_array($status)) {
            return ['status' => null, 'detail' => null];
        }
        $detail = null;
        foreach (['processing_phase', 'publishing_phase', 'uploading_phase'] as $phase) {
            $message = $status[$phase]['error']['message'] ?? ($status[$phase]['errors'][0]['message'] ?? null);
            if (is_string($message) && trim($message) !== '') {
                $detail = mb_substr(trim($message), 0, 300);
                break;
            }
        }

        return ['status' => is_string($status['video_status'] ?? null) ? $status['video_status'] : null, 'detail' => $detail];
    }

    /**
     * Step 1 of Instagram: nothing is visible yet, so any failure here is safe to try again.
     * A video is a Reel. share_to_feed puts it in the profile grid as well as the Reels tab.
     */
    public function createInstagramContainer(string $token, string $accountId, SocialPost $post): PublishOutcome
    {
        $caption = $this->caption($post, 'instagram_business');
        $body = $post->mediaKind() === 'video'
            ? ['media_type' => 'REELS', 'video_url' => $post->media_url, 'caption' => $caption, 'share_to_feed' => 'true']
            : ['image_url' => $post->media_url, 'caption' => $caption];

        return $this->write($token, $accountId . '/media', $body, 'id', self::TIMEOUT, true);
    }

    /** FINISHED | IN_PROGRESS | PUBLISHED | ERROR | EXPIRED, or null when it could not be read. */
    public function containerStatus(string $token, string $containerId): ?string
    {
        $status = $this->read($token, $containerId, ['fields' => 'status_code'])['status_code'] ?? null;

        return is_string($status) ? $status : null;
    }

    /**
     * The same, with Instagram's own words for an ERROR (an error subcode such as 2207026).
     *
     * @return array{code: ?string, detail: ?string}
     */
    public function containerState(string $token, string $containerId): array
    {
        $data = $this->read($token, $containerId, ['fields' => 'status_code,status']);

        return [
            'code' => is_string($data['status_code'] ?? null) ? $data['status_code'] : null,
            'detail' => is_string($data['status'] ?? null) ? mb_substr($data['status'], 0, 300) : null,
        ];
    }

    /** What to tell a person when Instagram could not process the container, from the subcode Instagram gave (see Meta's Instagram error codes). */
    public function containerProblem(?string $detail, bool $video): string
    {
        $subcode = preg_match('/\b(2207\d{3})\b/', (string) $detail, $found) === 1 ? $found[1] : null;
        $reason = match ($subcode) {
            '2207026' => 'Instagram does not accept this video format. Save it as an MP4 or MOV file.',
            '2207052' => 'Instagram could not download the file from our server.',
            '2207003', '2207053', '2207001', '2207032' => 'Instagram had trouble receiving the file.',
            '2207004' => 'The image is over 8 MB.',
            '2207005' => 'Instagram does not accept this image format. Use a JPEG.',
            '2207009' => 'The picture is too wide or too tall for Instagram.',
            '2207010' => 'The caption is too long for Instagram.',
            default => null,
        };
        $advice = $video
            ? 'Check it is an MP4 or MOV of 3 seconds to 15 minutes and up to 300 MB, then retry.'
            : 'Check it is a JPEG with a supported shape, then retry.';

        return 'Instagram could not process the ' . ($video ? 'video' : 'image') . '. ' . ($reason !== null ? $reason . ' ' : '') . $advice;
    }

    /** Step 2 of Instagram: this is the call that makes the post visible. */
    public function publishInstagram(string $token, string $accountId, string $containerId): PublishOutcome
    {
        return $this->write($token, $accountId . '/media_publish', ['creation_id' => $containerId], 'id', self::TIMEOUT, true);
    }

    /**
     * Takes a Page post (or a Page video) off Facebook. Deleting twice is safe: an object that is already gone (code 100, subcode 33) counts as done.
     * Meta's own page says the Graph API delete is for "select developers": when Meta refuses, its words come back in the outcome.
     */
    public function removeObject(string $token, string $objectId): PublishOutcome
    {
        return $this->change($token, 'delete', $objectId, []);
    }

    /** Changes the words of a live Page post (`message`) or Page video (`description`). */
    public function editText(string $token, string $objectId, string $field, string $text): PublishOutcome
    {
        return $this->change($token, 'post', $objectId, [$field => $text]);
    }

    /** The post's own address. For a Facebook video pass the video's id: its link may come back as a path, which is completed here. */
    public function permalink(string $token, string $platform, string $postId): ?string
    {
        $field = $platform === 'facebook_page' ? 'permalink_url' : 'permalink';

        return $this->absolute($this->read($token, $postId, ['fields' => $field])[$field] ?? null);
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

            return ['id' => $id, 'permalink' => $this->absolute($link)];
        }

        return null;
    }

    /**
     * After an unclear answer to the video call: look among the Page's videos for one with this exact text made since we started.
     * Not finding it does NOT prove it was not posted. `status` is Facebook's state for it (ready | processing ...), null when not given.
     *
     * @param  list<string>  $taken  ids already recorded for other posts
     * @return array{id: string, permalink: ?string, status: ?string}|null
     */
    public function findVideo(string $token, string $pageId, string $text, CarbonInterface $since, array $taken): ?array
    {
        $data = $this->read($token, $pageId . '/videos', ['fields' => 'id,description,created_time,permalink_url,status', 'limit' => 25])['data'] ?? [];
        $earliest = $since->copy()->subMinutes(2);
        foreach ((array) $data as $item) {
            $id = $item['id'] ?? null;
            $body = $item['description'] ?? null;
            $time = $item['created_time'] ?? null;
            if (! is_string($id) || ! is_string($body) || ! is_string($time) || in_array($id, $taken, true)) {
                continue;
            }
            if ($this->normalise($body) !== $this->normalise($text) || Carbon::parse($time)->lt($earliest)) {
                continue;
            }
            $state = is_array($item['status'] ?? null) && is_string($item['status']['video_status'] ?? null) ? $item['status']['video_status'] : null;

            return ['id' => $id, 'permalink' => $this->absolute($item['permalink_url'] ?? null), 'status' => $state];
        }

        return null;
    }

    private function normalise(string $text): string
    {
        return trim(str_replace("\r\n", "\n", $text));
    }

    /** Facebook answers a video's link as a path ("/page/videos/id/"); anything that is not an https address in the end is dropped, never guessed. */
    private function absolute(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            $url = 'https://www.facebook.com' . $url;
        }

        return str_starts_with($url, 'https://') ? $url : null;
    }

    private function write(string $token, string $path, array $body, string $idField = 'id', int $timeout = self::TIMEOUT, bool $media = false): PublishOutcome
    {
        try {
            $response = Http::withToken($token)->asForm()->timeout($timeout)->post($this->url($path), $body);
        } catch (\Throwable) {
            return PublishOutcome::unknown('The connection to Meta failed before an answer arrived.');
        }
        if ($response->successful()) {
            $id = $response->json($idField) ?? $response->json('id');

            return is_string($id) && $id !== '' ? PublishOutcome::ok($id) : PublishOutcome::unknown('Meta answered without a post id.');
        }

        return $this->failure($response, $media);
    }

    /** One edit or delete of an object that is already live. Both are safe to repeat, so an unclear answer is only "try again", never a second post. */
    private function change(string $token, string $method, string $objectId, array $body): PublishOutcome
    {
        try {
            $request = Http::withToken($token)->timeout(self::TIMEOUT);
            $response = $method === 'delete' ? $request->delete($this->url($objectId)) : $request->asForm()->post($this->url($objectId), $body);
        } catch (\Throwable) {
            return PublishOutcome::unknown('The connection to Meta failed before an answer arrived.');
        }
        if ($response->successful()) {
            return $response->json('success') === false ? PublishOutcome::refused('Meta did not make the change.') : PublishOutcome::ok($objectId);
        }
        // Code 100 / subcode 33: the object does not exist (any more). For a delete that is the wanted end state.
        if ($method === 'delete' && (int) $response->json('error.code', 0) === 100 && (int) $response->json('error.error_subcode', 0) === 33) {
            return PublishOutcome::ok($objectId);
        }

        return $this->failure($response, false, 'Meta refused the change: ');
    }

    private function failure(Response $response, bool $media, string $refusal = 'Meta refused the post: '): PublishOutcome
    {
        $status = $response->status();
        $code = (int) $response->json('error.code', 0);
        $subcode = (int) $response->json('error.error_subcode', 0);
        if ($status === 429 || in_array($code, self::RATE_CODES, true)) {
            // Instagram's daily publishing limit (subcode 2207042) is "try again tomorrow": an hour between looks, not half an hour.
            return PublishOutcome::rateLimited('Meta rate limit reached.', $subcode === 2207042 ? 60 : null);
        }
        // Only a code known to mean "refused" counts as not posted. Everything else (1, 2, negative and unfamiliar codes) may have gone through.
        if ($status >= 500 || $response->json('error.is_transient') === true || ! $this->isDefiniteRefusal($code)) {
            return PublishOutcome::unknown("Meta returned a temporary error (HTTP {$status}).");
        }
        $reason = (string) ($response->json('error.error_user_msg') ?: $response->json('error.message') ?: 'No reason given.');
        if (in_array($code, [190, 102], true)) {
            return PublishOutcome::refused('The publish permission has expired. Enable publishing again for this account.', true);
        }

        return PublishOutcome::refused($refusal . mb_substr($reason, 0, 300), false, $this->refusalCode($code, $subcode, $media));
    }

    /** Bad parameter, expired or missing permission, policy block, duplicate, a rejected image or video, or a video Facebook could not fetch. */
    private function isDefiniteRefusal(int $code): bool
    {
        return in_array($code, [10, 100, 102, 190, 324, 352, 368, 382, 389, 506, 6000, 6001, 9004, 36000, 36001, 36003, 36004], true) || ($code >= 200 && $code <= 299);
    }

    /** The plain word for a refusal (see PublishOutcome). A code 100 is about the file when the post has one, about the words when it does not. */
    private function refusalCode(int $code, int $subcode, bool $media): string
    {
        return match (true) {
            in_array($code, [190, 102], true) => PublishOutcome::TOKEN_EXPIRED,
            $code === 10, $code >= 200 && $code <= 299 => PublishOutcome::PERMISSION,
            in_array($code, [368, 506, 36004], true), $subcode === 2207040 => PublishOutcome::CONTENT_REJECTED,
            in_array($code, [324, 352, 382, 389, 6000, 6001, 9004, 36000, 36001, 36003], true) => PublishOutcome::MEDIA_REJECTED,
            $code === 100 => $media ? PublishOutcome::MEDIA_REJECTED : PublishOutcome::CONTENT_REJECTED,
            default => PublishOutcome::OTHER,
        };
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
        $base = rtrim((string) config('social_publishing.meta_graph_base'), '/');

        return ($base !== '' ? $base : 'https://graph.facebook.com') . '/' . config('signals_connectors.meta.graph_version') . '/' . $path;
    }
}
