<?php

namespace App\Domain\Social;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * The LinkedIn calls used to publish as a company page (Posts, Images and Videos APIs, rest/ path, LinkedIn-Version header).
 *
 * Like MetaPublisher, every call that changes something returns a PublishOutcome. Only createPost() makes anything visible; the upload steps (initialise, send the file,
 * finalise) show nothing on LinkedIn, so an unclear answer there is simply tried again by the caller. LinkedIn accepts no idempotency key for a post, so findPost() looks for
 * the post after an unclear answer.
 */
class LinkedInPublisher
{
    private const TIMEOUT = 30;

    /** One part of a video is at most about 4 MB, but a slow link needs time. */
    private const PART_TIMEOUT = 120;

    /**
     * The words as LinkedIn's "little" text wants them: each of | { } @ [ ] ( ) < > # \ * _ ~ gets a backslash, otherwise LinkedIn reads it as a mention, a hashtag or a
     * format and the post is cut short or garbled. All other characters (accents, emoji, line breaks) travel as they are.
     * One exception, so that typed hashtags stay hashtags (ported from the first LinkedIn release): a # at the start or after a space, followed by a letter or digit, is left as
     * it is, the form LinkedIn documents ("Follow best practices #coding"). Every other # (C#, page#top, a lone #) is plain text and is escaped.
     */
    public static function escape(string $text): string
    {
        $escaped = (string) preg_replace('/[|{}@\[\]()<>#\\\\*_~]/', '\\\\$0', $text);

        return (string) preg_replace('/(?<![^\s])\\\\#(?=[A-Za-z0-9\x80-\xFF])/', '#', $escaped);
    }

    /**
     * The words back out of what LinkedIn returns for a post: a typed #tag comes back as {hashtag|\#|tag}, and every reserved character carries its backslash.
     * Used only to recognise our own post again.
     */
    public static function plain(string $little): string
    {
        $text = (string) preg_replace('/\{hashtag\|\\\\?[#＃]\|((?:\\\\.|[^}\\\\])*)\}/u', '#$1', $little);

        return (string) preg_replace('/\\\\([|{}@\[\]()<>#\\\\*_~])/', '$1', $text);
    }

    /** The text as it is sent: the words (and, when a file is attached, the link at the end), escaped. */
    public function commentary(SocialPost $post): string
    {
        return self::escape($this->plainText($post));
    }

    /** The same words before escaping. */
    public function plainText(SocialPost $post): string
    {
        return SocialPlatforms::text($post, SocialPlatforms::LINKEDIN);
    }

    public function author(string $organizationId): string
    {
        return 'urn:li:organization:' . $organizationId;
    }

    /** The address a member opens to see the post, or null for an id that is not a post id. */
    public function permalink(string $postUrn): ?string
    {
        return preg_match('/^urn:li:(share|ugcPost):[A-Za-z0-9_-]+$/', $postUrn) === 1 ? 'https://www.linkedin.com/feed/update/' . $postUrn . '/' : null;
    }

    /**
     * Step 1 for a picture: register it, then send the file. Nothing is visible, so the caller may repeat it. ok(id) is the image's URN.
     * A picture is small (the module's own limit is a few MB), so it is read whole.
     */
    public function uploadImage(string $token, string $owner, SocialPost $post): PublishOutcome
    {
        try {
            $bytes = Storage::disk((string) config('social_publishing.disk'))->get((string) $post->media_path);
        } catch (\Throwable) {
            $bytes = null;
        }
        if (! is_string($bytes) || $bytes === '') {
            // Storage may be down for a moment: nothing was posted, so this is tried again (and given up after the usual attempts), not failed at once.
            return PublishOutcome::unknown('The image file could not be read from storage.');
        }
        $init = $this->send(fn () => $this->api($token)->timeout(self::TIMEOUT)
            ->post($this->url('images?action=initializeUpload'), ['initializeUploadRequest' => ['owner' => $owner]]), 'upload');
        if ($init instanceof PublishOutcome) {
            return $init;
        }
        $uploadUrl = $init->json('value.uploadUrl');
        $urn = $init->json('value.image');
        // The token goes to this address (a picture upload carries it), so it must be LinkedIn's own, or the stand-in server being rehearsed against (ported from the first release).
        if (! is_string($uploadUrl) || $uploadUrl === '' || ! $this->ownAddress($uploadUrl) || ! is_string($urn) || ! str_starts_with($urn, 'urn:li:image:')) {
            return PublishOutcome::unknown('LinkedIn did not give an address to send the image to.');
        }
        // The picture upload (unlike the video upload) is made with the token, so a 401 or 403 here IS about the person's permission.
        $sent = $this->send(fn () => Http::withToken($token)->withBody($bytes, (string) ($post->media_mime ?: 'image/jpeg'))->timeout(self::PART_TIMEOUT)->put($uploadUrl), 'upload');
        if ($sent instanceof PublishOutcome) {
            return $sent;
        }

        return PublishOutcome::ok($urn);
    }

    /**
     * Step 1 for a video: register it, send it part by part as LinkedIn's instructions say (never the whole file in memory), then finalise with the parts' ETags.
     * Nothing is visible and the caller may repeat all of it. ok(id) is the video's URN, and the video is only usable once assetStatus() says AVAILABLE.
     */
    public function uploadVideo(string $token, string $owner, SocialPost $post): PublishOutcome
    {
        $disk = Storage::disk((string) config('social_publishing.disk'));
        try {
            $size = (int) $disk->size((string) $post->media_path);
            $stream = $disk->readStream((string) $post->media_path);
        } catch (\Throwable) {
            $size = 0;
            $stream = null;
        }
        if (! is_resource($stream) || $size <= 0) {
            return PublishOutcome::unknown('The video file could not be read from storage.');   // tried again, as for a picture
        }
        try {
            $init = $this->send(fn () => $this->api($token)->timeout(self::TIMEOUT)->post($this->url('videos?action=initializeUpload'), [
                'initializeUploadRequest' => ['owner' => $owner, 'fileSizeBytes' => $size, 'uploadCaptions' => false, 'uploadThumbnail' => false],
            ]), 'upload');
            if ($init instanceof PublishOutcome) {
                return $init;
            }
            $urn = $init->json('value.video');
            $parts = $init->json('value.uploadInstructions');
            if (! is_string($urn) || ! str_starts_with($urn, 'urn:li:video:') || ! is_array($parts) || $parts === []) {
                return PublishOutcome::unknown('LinkedIn did not give instructions for sending the video.');
            }

            $etags = [];
            $sent = 0;
            foreach ($parts as $part) {
                $first = $part['firstByte'] ?? null;
                $last = $part['lastByte'] ?? null;
                $address = $part['uploadUrl'] ?? null;
                if (! is_int($first) || ! is_int($last) || ! is_string($address) || $address === '' || $first !== $sent || $last < $first) {
                    return PublishOutcome::unknown('LinkedIn gave instructions for the video that could not be followed.');
                }
                $length = $last - $first + 1;
                $chunk = $this->readExactly($stream, $length);
                if (strlen($chunk) !== $length) {
                    return PublishOutcome::refused('The video file is shorter than it was when it was saved. Upload it again.');
                }
                // The video upload must NOT carry the token (the picture upload must).
                $put = $this->send(fn () => Http::withBody($chunk, 'application/octet-stream')->timeout(self::PART_TIMEOUT)->put($address), 'part');
                $chunk = '';
                if ($put instanceof PublishOutcome) {
                    return $put;
                }
                $etag = trim($put->header('ETag'), " \t\"");
                if ($etag === '') {
                    return PublishOutcome::unknown('LinkedIn did not confirm a part of the video.');
                }
                $etags[] = $etag;
                $sent += $length;
            }
            if ($sent !== $size) {
                return PublishOutcome::unknown('LinkedIn gave instructions that do not cover the whole video.');
            }

            $done = $this->send(fn () => $this->api($token)->timeout(self::TIMEOUT)->post($this->url('videos?action=finalizeUpload'), [
                'finalizeUploadRequest' => ['video' => $urn, 'uploadToken' => (string) $init->json('value.uploadToken', ''), 'uploadedPartIds' => $etags],
            ]), 'upload');
            if ($done instanceof PublishOutcome) {
                return $done;
            }

            return PublishOutcome::ok($urn);
        } finally {
            fclose($stream);
        }
    }

    /**
     * What LinkedIn says about an uploaded picture or video: AVAILABLE | PROCESSING | WAITING_UPLOAD | PROCESSING_FAILED, NOT_FOUND for an asset it does not know,
     * or null when it could not be read (which means "still waiting", never "failed"). `problem` is set when the token or the permission was refused.
     *
     * @return array{status: ?string, reason: ?string, problem: ?PublishOutcome}
     */
    public function assetStatus(string $token, string $urn): array
    {
        $path = (str_starts_with($urn, 'urn:li:video:') ? 'videos/' : 'images/') . rawurlencode($urn);
        try {
            $response = $this->api($token)->timeout(self::TIMEOUT)->get($this->url($path));
        } catch (\Throwable) {
            return ['status' => null, 'reason' => null, 'problem' => null];
        }
        if ($response->status() === 404) {
            return ['status' => 'NOT_FOUND', 'reason' => null, 'problem' => null];
        }
        if (in_array($response->status(), [401, 403], true)) {
            return ['status' => null, 'reason' => null, 'problem' => $this->failure($response, 'upload')];
        }
        if (! $response->successful()) {
            return ['status' => null, 'reason' => null, 'problem' => null];
        }
        $status = $response->json('status');
        $reason = $response->json('processingFailureReason');

        return ['status' => is_string($status) ? $status : null, 'reason' => is_string($reason) && trim($reason) !== '' ? mb_substr(trim($reason), 0, 300) : null, 'problem' => null];
    }

    /**
     * Step 2: THE call that makes the post visible. Only ever made after "publish started" is written and never repeated on an unclear answer.
     * A picture or video post carries the asset's URN; a text post with a link becomes a link card; anything else is text. ok(id) is the post's URN.
     */
    public function createPost(string $token, string $owner, SocialPost $post, ?string $assetUrn): PublishOutcome
    {
        $body = [
            'author' => $owner,
            'commentary' => $this->commentary($post),
            'visibility' => 'PUBLIC',
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => false,
        ];
        if ($assetUrn !== null) {
            $body['content'] = ['media' => ['id' => $assetUrn]];
        } elseif ($post->link_url) {
            // LinkedIn does not read the address for us: a link card needs a title, so the address's own host name is used.
            $body['content'] = ['article' => ['source' => (string) $post->link_url, 'title' => $this->linkTitle((string) $post->link_url)]];
        }

        $response = $this->send(fn () => $this->api($token)->timeout(self::TIMEOUT)->post($this->url('posts'), $body), 'post');
        if ($response instanceof PublishOutcome) {
            return $response;
        }
        $id = trim($response->header('x-restli-id'));

        return $id !== '' ? PublishOutcome::ok($id) : PublishOutcome::unknown('LinkedIn answered without a post id.');
    }

    /**
     * Looks at the page's latest posts for one with these exact words made since we started. Not finding it does NOT prove it was not posted.
     *
     * @param  list<string>  $taken  ids already recorded for other posts
     * @return array{id: string, permalink: ?string}|null
     */
    public function findPost(string $token, string $owner, string $text, CarbonInterface $since, array $taken): ?array
    {
        try {
            $response = $this->api($token)->withHeaders(['X-RestLi-Method' => 'FINDER'])->timeout(self::TIMEOUT)
                ->get($this->url('posts'), ['author' => $owner, 'q' => 'author', 'count' => 10, 'sortBy' => 'CREATED']);
        } catch (\Throwable) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }
        $earliest = ($since->copy()->subMinutes(2)->getTimestamp()) * 1000;
        foreach ((array) $response->json('elements', []) as $item) {
            $id = $item['id'] ?? null;
            $body = $item['commentary'] ?? null;
            $created = $item['publishedAt'] ?? ($item['createdAt'] ?? null);
            if (! is_string($id) || ! is_string($body) || ! is_numeric($created) || in_array($id, $taken, true)) {
                continue;
            }
            if (($item['author'] ?? $owner) !== $owner || (isset($item['lifecycleState']) && $item['lifecycleState'] !== 'PUBLISHED')) {
                continue;
            }
            if ((int) $created < $earliest || $this->normalise(self::plain($body)) !== $this->normalise($text)) {
                continue;
            }

            return ['id' => $id, 'permalink' => $this->permalink($id)];
        }

        return null;
    }

    /**
     * The HTTP status of reading one post of this page with this token, 0 when there was no answer: 200 = this token reads the page, 401 = the token is dead,
     * 403 = this person does not manage the page. Used by the sign-in flows only; it changes nothing.
     */
    public function readStatus(string $token, string $organizationId): int
    {
        try {
            return $this->api($token)->withHeaders(['X-RestLi-Method' => 'FINDER'])->timeout(self::TIMEOUT)
                ->get($this->url('posts'), ['author' => $this->author($organizationId), 'q' => 'author', 'count' => 1])->status();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Takes a post of the page off LinkedIn. Deleting twice is safe: LinkedIn answers 204 for a post that is already gone, and a 404 is read the same way.
     * An answer that is neither (a timeout, a 5xx) is `unknown`, and the caller may simply try again.
     */
    public function removePost(string $token, string $postUrn): PublishOutcome
    {
        if ($this->permalink($postUrn) === null) {
            return PublishOutcome::refused('The saved LinkedIn post number is not one this system can delete. Delete the post on LinkedIn itself.');
        }
        try {
            $response = $this->api($token)->withHeaders(['X-RestLi-Method' => 'DELETE'])->timeout(self::TIMEOUT)->delete($this->url('posts/' . rawurlencode($postUrn)));
        } catch (\Throwable) {
            return PublishOutcome::unknown('The connection to LinkedIn failed before an answer arrived.');
        }

        return $response->successful() || $response->status() === 404 ? PublishOutcome::ok($postUrn) : $this->failure($response, 'post');
    }

    /**
     * Changes the words of a post that is already on the page. Only the words: LinkedIn lets the commentary of a post be updated, never its picture or video.
     * The text is built exactly as it is when a post is made (the post carries the new words, not yet saved), so the escaping and the link rule are the same.
     */
    public function editPost(string $token, string $postUrn, SocialPost $post): PublishOutcome
    {
        if ($this->permalink($postUrn) === null) {
            return PublishOutcome::refused('The saved LinkedIn post number is not one this system can edit. Edit the post on LinkedIn itself.');
        }
        $response = $this->send(fn () => $this->api($token)->withHeaders(['X-RestLi-Method' => 'PARTIAL_UPDATE'])->timeout(self::TIMEOUT)
            ->post($this->url('posts/' . rawurlencode($postUrn)), ['patch' => ['$set' => ['commentary' => $this->commentary($post)]]]), 'post');

        return $response instanceof PublishOutcome ? $response : PublishOutcome::ok($postUrn);
    }

    /** An address the token may be sent to: LinkedIn's own, or the configured stand-in server (a rehearsal), never anything else. */
    private function ownAddress(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $configured = strtolower((string) parse_url((string) config('social_publishing.linkedin_api_base'), PHP_URL_HOST));

        return preg_match('#^https://([a-z0-9-]+\.)*linkedin\.com/#i', $url) === 1 || ($configured !== '' && $host === $configured);
    }

    private function normalise(string $text): string
    {
        return trim(str_replace("\r\n", "\n", $text));
    }

    private function linkTitle(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host) ?: '';

        return $host !== '' ? mb_substr($host, 0, 200) : 'Link';
    }

    /** Reads exactly $length bytes from a stream that may hand them over in pieces. A shorter answer means the file ended. */
    private function readExactly($stream, int $length): string
    {
        $data = '';
        while (strlen($data) < $length && ! feof($stream)) {
            $piece = fread($stream, $length - strlen($data));
            if ($piece === false || $piece === '') {
                break;
            }
            $data .= $piece;
        }

        return $data;
    }

    private function api(string $token): PendingRequest
    {
        return Http::withToken($token)->acceptJson()->withHeaders([
            'Linkedin-Version' => (string) config('signals_connectors.linkedin.version'),
            'X-Restli-Protocol-Version' => '2.0.0',
        ]);
    }

    /**
     * Makes one call. A successful answer comes back as the Response; anything else as the PublishOutcome it means.
     *
     * @param  callable(): Response  $call
     */
    private function send(callable $call, string $context): Response|PublishOutcome
    {
        try {
            $response = $call();
        } catch (\Throwable) {
            return PublishOutcome::unknown('The connection to LinkedIn failed before an answer arrived.');
        }

        return $response->successful() ? $response : $this->failure($response, $context);
    }

    /**
     * What a failed answer means. $context: 'post' = the call that makes the post visible; 'upload' = registering or finalising a file, or reading its status
     * (nothing visible); 'part' = sending the file itself to the address LinkedIn gave (an expired address answers 401, which is NOT the person's permission).
     */
    private function failure(Response $response, string $context): PublishOutcome
    {
        $status = $response->status();
        if ($status === 429) {
            // LinkedIn's limits are per day and reset at midnight UTC: an hour between looks, not a few minutes.
            return PublishOutcome::rateLimited('LinkedIn rate limit reached.', 60);
        }
        if ($status >= 500 || in_array($status, [408, 409], true) || $status < 400) {
            return PublishOutcome::unknown("LinkedIn returned a temporary answer (HTTP {$status}).");
        }
        $reason = trim((string) preg_replace('/[\x00-\x1F]+/', ' ', (string) $response->json('message', '')));
        if ($context === 'part') {
            // The address may have expired or the file was not what LinkedIn expects: only a plain "not acceptable" is final, the rest starts the upload again.
            return in_array($status, [400, 413, 415, 422], true)
                ? PublishOutcome::refused('LinkedIn did not accept the file' . ($reason !== '' ? ': ' . mb_substr($reason, 0, 200) : '.'), false, PublishOutcome::MEDIA_REJECTED)
                : PublishOutcome::unknown("LinkedIn did not take a part of the file (HTTP {$status}).");
        }
        if ($status === 401) {
            return PublishOutcome::refused('LinkedIn no longer accepts the saved publish permission (it ended or was removed). Renew publishing for this account.', true);
        }
        if ($status === 403) {
            return PublishOutcome::refused('LinkedIn does not let this connection post as the page. The person who enabled publishing must be an administrator or content admin of the LinkedIn page.', false, PublishOutcome::PERMISSION);
        }
        if ($status === 426) {
            return PublishOutcome::refused('LinkedIn no longer accepts the API version this system sends. An administrator must update the LinkedIn version setting.', false, PublishOutcome::OTHER);
        }
        $lower = strtolower($reason);
        $code = match (true) {
            str_contains($lower, 'duplicate') || str_contains($lower, 'commentary') || str_contains($lower, 'too long') => PublishOutcome::CONTENT_REJECTED,
            ($context === 'upload' && in_array($status, [400, 413, 415, 422], true)) || preg_match('/image|video|media|asset|file/', $lower) === 1 => PublishOutcome::MEDIA_REJECTED,
            default => PublishOutcome::OTHER,
        };

        return PublishOutcome::refused('LinkedIn refused it' . ($reason !== '' ? ': ' . mb_substr($reason, 0, 300) : ' (HTTP ' . $status . ').'), false, $code);
    }

    private function url(string $path): string
    {
        $base = rtrim((string) config('social_publishing.linkedin_api_base'), '/');

        return ($base !== '' ? $base : 'https://api.linkedin.com') . '/rest/' . $path;
    }
}
