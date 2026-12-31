<?php

namespace App\Domain\Social;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Support\ColumnExists;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * The only thing that sends a post. The rules it keeps:
 *  - only a post a person approved AND scheduled (or told to publish now), whose content still equals what was approved;
 *  - one worker per target (claimed under a lock on the post row);
 *  - "publish started" is written before the call that makes the post visible, and from then on the call is never repeated by itself;
 *  - the steps before that call (an Instagram container, a LinkedIn picture or video upload, a YouTube upload session) show nothing, so they may be repeated, but the id they
 *    produced is kept (container_id, upload_url) and reused: a retry never uploads twice;
 *  - waiting for a platform to finish processing is never a failure; a failure always leaves a plain word in error_code;
 *  - a permission that has ended (publish_expires_at, the stored date, a Google grant that was ended) is refused before any call, as token_expired.
 *
 * Facebook / Instagram / LinkedIn / YouTube, text / image / video:
 *  - Facebook text and photo: one visible call. Facebook video: one visible call (the upload) whose answer is the video's id; after that it is only watched until Facebook says ready.
 *  - Instagram image and Reel: container, wait for FINISHED, then the visible publish call.
 *  - LinkedIn text and link: one visible call. Picture and video: upload, wait for AVAILABLE, then the visible call.
 *  - YouTube (video only): open an upload session (nothing visible), write "publish started", send the file into it. The one thing that may be CONTINUED after an interruption,
 *    and only into the same session, which can make one video at most; after any unclear answer the session is asked what it has. A second session is never opened for an
 *    upload whose outcome is unknown.
 */
class SocialPublisher
{
    private const LIVE = ['scheduled', 'publishing'];

    /** Whether g2g_social_post_targets.error_code exists on this host (asked once): a host that has not run the round-2 migration still publishes, it just leaves the word out. */
    private ?bool $codeColumn = null;

    public function __construct(
        private readonly MetaPublisher $meta,
        private readonly LinkedInPublisher $linkedin,
        private readonly YouTubePublisher $youtube,
        private readonly SocialPublishAccess $publishAccess,
    ) {
    }

    /** @return array{published: int, recovered: int} */
    public function publishDue(): array
    {
        $recovered = $this->recoverStale();
        $published = 0;
        // Only posts with something to send now: posts waiting out a back-off must not fill the batch and hold up others.
        $due = SocialPost::whereIn('status', self::LIVE)->whereNotNull('scheduled_for')->where('scheduled_for', '<=', now())
            ->whereHas('targets', fn ($q) => $q->where('status', 'pending')
                ->where(fn ($w) => $w->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now())))
            ->orderBy('scheduled_for')->limit(25)->get()
            // A video upload can take a long time: everything else due goes first.
            ->sortBy(fn (SocialPost $p) => $p->isVideo() ? 1 : 0);
        foreach ($due as $post) {
            try {
                $published += $this->publish($post, null);
            } catch (\Throwable $e) {
                Log::error('social.publish_failed', ['tenant' => $post->sub_institute_id, 'post' => $post->id, 'exception' => get_class($e)]);
            }
        }

        return ['published' => $published, 'recovered' => $recovered];
    }

    /** @return int targets published in this call */
    public function publish(SocialPost $post, ?int $userId): int
    {
        $published = 0;
        $ids = $post->targets()->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))->pluck('id');
        foreach ($ids as $id) {
            $claim = $this->claim($post->id, (int) $id);
            if ($claim === null) {
                continue;
            }
            [$fresh, $target] = $claim;
            try {
                $published += $this->send($fresh, $target, $userId) ? 1 : 0;
            } catch (\Throwable $e) {
                Log::error('social.publish_interrupted', ['tenant' => $fresh->sub_institute_id, 'target' => $target->id, 'exception' => get_class($e)]);
                $target->refresh();
                if ($target->status === 'published' || $target->external_post_id) {
                    continue;   // the platform accepted it and we saved that; a later failure (the log line) must not undo it
                }
                if ($this->accepted($fresh, $target)) {
                    $this->awaitAccepted($fresh, $target, 'Checking the video was interrupted.', 2);   // we hold its id: watching it again is safe
                    continue;
                }
                if ($target->platform === SocialPlatforms::YOUTUBE && $target->upload_url && $target->publish_started_at) {
                    $this->resumeLater($fresh, $target, 'Publishing was interrupted.', false);   // we hold the session: the next run asks it what arrived
                    continue;
                }
                $target->publish_started_at
                    ? $this->needsCheck($fresh, $target, 'Publishing was interrupted.')
                    : $this->retryLater($fresh, $target, 'Publishing was interrupted before anything was posted.', 5);
            }
        }
        $this->refreshStatus($post->id);

        return $published;
    }

    /** @return array{0: SocialPost, 1: SocialPostTarget}|null */
    private function claim(int $postId, int $targetId): ?array
    {
        return DB::transaction(function () use ($postId, $targetId) {
            $post = SocialPost::whereKey($postId)->lockForUpdate()->first();
            if (! $post || ! in_array($post->status, self::LIVE, true) || ! $post->scheduled_for || $post->scheduled_for->isFuture()) {
                return null;
            }
            if (! $post->approved_by || ! $post->approved_hash || ! hash_equals($post->approved_hash, $post->contentHash())) {
                $post->forceFill(['status' => 'draft', 'approved_by' => null, 'approved_at' => null, 'approved_hash' => null, 'scheduled_for' => null])->save();
                $post->record('approval_invalidated', null, 'The content no longer matches what was approved. Nothing was published.');

                return null;
            }
            $claimed = SocialPostTarget::whereKey($targetId)->where('post_id', $postId)->where('status', 'pending')->update([
                'status' => 'publishing', 'claim_token' => Str::random(40), 'claimed_at' => now(), 'next_attempt_at' => null,
                'attempts' => DB::raw('attempts + 1'), 'updated_at' => now(),
            ]);
            if ($claimed !== 1) {
                return null;
            }
            $post->forceFill(['status' => 'publishing'])->save();

            return [$post, SocialPostTarget::findOrFail($targetId)];
        });
    }

    private function send(SocialPost $post, SocialPostTarget $target, ?int $userId): bool
    {
        [$connector, $token, $problem, $code, $passing] = $this->access($target);
        if ($problem !== null) {
            match (true) {
                // An upload (or an accepted video) is already under way: it must not be marked as certainly not posted.
                $target->publish_started_at !== null => $passing
                    ? $this->resumeLater($post, $target, $problem, false)
                    : $this->needsCheck($post, $target, $problem),
                $passing => $this->retryLater($post, $target, $problem, 5),
                default => $this->fail($post, $target, $problem, $code),
            };

            return false;
        }

        return match ($target->platform) {
            SocialPlatforms::YOUTUBE => $this->sendYouTube($post, $target, $connector, $token, $userId),
            SocialPlatforms::LINKEDIN => $this->sendLinkedIn($post, $target, $connector, $token, $userId),
            SocialPlatforms::INSTAGRAM => $this->sendInstagram($post, $target, $connector, $token, $userId),
            default => $post->isVideo()
                ? $this->sendFacebookVideo($post, $target, $connector, $token, $userId)
                : $this->visible($post, $target, $connector, $token, $userId, fn () => $this->meta->publishFacebook($token, $target->external_account_id, $post)),
        };
    }

    private function sendInstagram(SocialPost $post, SocialPostTarget $target, ?DataConnector $connector, string $token, ?int $userId): bool
    {
        if (! $target->container_id) {
            $made = $this->meta->createInstagramContainer($token, $target->external_account_id, $post);
            if ($made->kind !== 'ok') {
                $this->afterStepFailure($post, $target, $connector, $made);   // No post exists yet, whatever the answer was.

                return false;
            }
            $target->forceFill(['container_id' => $made->id])->save();   // from now on this container is reused, never made again
        }
        if (! $this->containerReady($post, $target, $token)) {
            return false;
        }

        return $this->visible($post, $target, $connector, $token, $userId, fn () => $this->meta->publishInstagram($token, $target->external_account_id, (string) $target->container_id));
    }

    /**
     * A Page video is accepted by ONE call (the upload: Facebook fetches the file itself) and appears when Facebook has processed it. So that call is the visible one:
     * it is made once, after "publish started" is written, and its answer (the video's id) is kept in container_id. A target that already has both is only watched.
     */
    private function sendFacebookVideo(SocialPost $post, SocialPostTarget $target, ?DataConnector $connector, string $token, ?int $userId): bool
    {
        if (! $target->publish_started_at) {
            if (! $this->begin($post, $target, $userId)) {
                return false;   // somebody else took this over
            }
            $outcome = $this->meta->publishFacebookVideo($token, $target->external_account_id, $post);
            if ($outcome->kind !== 'ok') {
                return $this->settle($post, $target, $connector, $token, $outcome);
            }
            $target->forceFill(['container_id' => $outcome->id])->save();
        } elseif (! $target->container_id) {
            $this->needsCheck($post, $target, 'The video was sent but its number was not kept.');

            return false;
        }

        return $this->facebookVideoReady($post, $target, $token);
    }

    private function sendLinkedIn(SocialPost $post, SocialPostTarget $target, ?DataConnector $connector, string $token, ?int $userId): bool
    {
        $owner = $this->linkedin->author($target->external_account_id);
        $kind = $post->mediaKind();
        if ($kind !== null) {
            if (! $target->container_id) {
                // Registering and sending the file show nothing on LinkedIn: any failure here is safe to try again.
                $made = $kind === 'video' ? $this->linkedin->uploadVideo($token, $owner, $post) : $this->linkedin->uploadImage($token, $owner, $post);
                if ($made->kind !== 'ok') {
                    $this->afterStepFailure($post, $target, $connector, $made);

                    return false;
                }
                $target->forceFill(['container_id' => $made->id])->save();   // from now on this upload is reused, never made again
            }
            if (! $this->assetReady($post, $target, $connector, $token)) {
                return false;
            }
        }

        return $this->visible($post, $target, $connector, $token, $userId,
            fn () => $this->linkedin->createPost($token, $owner, $post, $kind !== null ? (string) $target->container_id : null));
    }

    /**
     * A YouTube video: open an upload session (nothing visible yet, so any failure is safe to try again), then send the file into it.
     * An upload already under way is ASKED about first (the session says how many bytes it has) and the rest is sent into the same session; a second session is never opened for
     * an upload whose outcome is not known. "Publish started" is written before the bytes leave, and only by the worker that still holds the claim.
     */
    private function sendYouTube(SocialPost $post, SocialPostTarget $target, ?DataConnector $connector, string $token, ?int $userId): bool
    {
        $offset = 0;
        if ($target->upload_url) {
            $state = $this->youtube->status($token, $target->upload_url, $post);
            if ($state['state'] === 'done') {
                $this->videoPublished($post, $target, $token, (string) $state['id']);

                return true;
            }
            if ($state['state'] !== 'incomplete') {
                if ($target->publish_started_at) {
                    $state['state'] === 'gone'
                        ? $this->needsCheck($post, $target, 'The upload session ended before YouTube confirmed the video.')
                        : $this->resumeLater($post, $target, 'YouTube could not say how far the upload got.', false);
                } else {
                    // Not a byte was sent ("publish started" is written before the first one), so there is no video and a new session is safe.
                    $target->forceFill(['upload_url' => null])->save();
                    $this->retryLater($post, $target, 'The upload could not be continued.', 2);
                }

                return false;
            }
            $offset = $state['offset'];
        } elseif ($target->publish_started_at) {
            // Bytes may have left although no session address is on record: never open a second session for them.
            $this->needsCheck($post, $target, 'Publishing was interrupted.');

            return false;
        } else {
            $made = $this->youtube->startUpload($token, $post);
            if ($made->kind !== 'ok') {
                $this->afterStepFailure($post, $target, $connector, $made);

                return false;
            }
            $target->forceFill(['upload_url' => $made->id])->save();
        }

        // Written before the bytes leave. Only the worker that still holds the claim goes on.
        $held = SocialPostTarget::whereKey($target->id)->where('status', 'publishing')->where('claim_token', $target->claim_token)
            ->update(['publish_started_at' => $target->publish_started_at ?? now(), 'updated_at' => now()]);
        if ($held !== 1) {
            return false;
        }
        $target->refresh();
        $post->record('publish_started', $userId, $offset > 0 ? 'Upload continued.' : null, $target->id);

        $outcome = $this->youtube->upload($token, (string) $target->upload_url, $post, $offset);
        if ($outcome->kind === 'ok') {
            $this->videoPublished($post, $target, $token, (string) $outcome->id);

            return true;
        }
        if ($outcome->kind === 'refused') {
            $this->refused($post, $target, $connector, $outcome);

            return false;
        }
        // Anything else is unclear: ask the session. It can make one video at most, so asking (and continuing into it) can never post twice.
        $state = $this->youtube->status($token, (string) $target->upload_url, $post);
        match ($state['state']) {
            'done' => $this->videoPublished($post, $target, $token, (string) $state['id']),
            'incomplete' => $this->resumeLater($post, $target, $outcome->message, true),
            'gone' => $this->needsCheck($post, $target, $outcome->message),
            default => $this->resumeLater($post, $target, $outcome->message, false),
        };

        return $state['state'] === 'done';
    }

    private function videoPublished(SocialPost $post, SocialPostTarget $target, string $token, string $videoId): void
    {
        $this->published($post, $target, $videoId, $this->youtube->permalink($token, SocialPlatforms::YOUTUBE, $videoId));
        $target->forceFill(['upload_url' => null])->save();   // the session has made its video: its address is of no further use
    }

    /** A failed step before the visible call: certainly nothing is posted, so a refusal fails the target and anything else waits and tries again. */
    private function afterStepFailure(SocialPost $post, SocialPostTarget $target, ?DataConnector $connector, PublishOutcome $made): void
    {
        if ($made->kind === 'refused') {
            $this->refused($post, $target, $connector, $made);

            return;
        }
        $limited = $made->kind === 'rate_limited';
        $this->retryLater($post, $target, $made->message, $made->retryAfterMinutes ?? ($limited ? 30 : 5), $limited ? PublishOutcome::RATE_LIMITED : PublishOutcome::OTHER);
    }

    /** Writes "publish started" (once, atomically) and returns whether this worker may make the visible call. */
    private function begin(SocialPost $post, SocialPostTarget $target, ?int $userId): bool
    {
        $started = SocialPostTarget::whereKey($target->id)->where('status', 'publishing')->where('claim_token', $target->claim_token)
            ->whereNull('publish_started_at')->update(['publish_started_at' => now(), 'updated_at' => now()]);
        if ($started !== 1) {
            return false;
        }
        $target->refresh();
        $post->record('publish_started', $userId, null, $target->id);

        return true;
    }

    /** The visible call for a platform whose post is complete once it answers: guarded by "publish started", then judged by settle(). */
    private function visible(SocialPost $post, SocialPostTarget $target, ?DataConnector $connector, string $token, ?int $userId, callable $call): bool
    {
        if (! $this->begin($post, $target, $userId)) {
            return false;   // somebody else took this over
        }

        return $this->settle($post, $target, $connector, $token, $call());
    }

    private function settle(SocialPost $post, SocialPostTarget $target, ?DataConnector $connector, string $token, PublishOutcome $outcome): bool
    {
        switch ($outcome->kind) {
            case 'ok':
                $this->published($post, $target, (string) $outcome->id, $this->permalinkOf($target, $token, (string) $outcome->id));

                return true;
            case 'refused':
                $this->refused($post, $target, $connector, $outcome);

                return false;
            case 'rate_limited':
                $this->retryLater($post, $target, $outcome->message, $outcome->retryAfterMinutes ?? 30, PublishOutcome::RATE_LIMITED);

                return false;
            default:
                return $this->reconcile($post, $target, $token, $outcome->message);
        }
    }

    private function permalinkOf(SocialPostTarget $target, string $token, string $id): ?string
    {
        return match ($target->platform) {
            SocialPlatforms::LINKEDIN => $this->linkedin->permalink($id),
            SocialPlatforms::YOUTUBE => $this->youtube->permalink($token, SocialPlatforms::YOUTUBE, $id),
            default => $this->meta->permalink($token, $target->platform, $id),
        };
    }

    /** How many times one run looks at a platform that is still processing: videos take minutes, so a run looks less often and leaves the waiting to the next run. */
    private function polls(SocialPost $post): int
    {
        $polls = max(1, (int) config('social_publishing.container_polls'));

        return $post->isVideo() ? min($polls, max(1, (int) config('social_publishing.video_polls', 2))) : $polls;
    }

    private function containerReady(SocialPost $post, SocialPostTarget $target, string $token): bool
    {
        $video = $post->isVideo();
        $polls = $this->polls($post);
        for ($i = 0; $i < $polls; $i++) {
            $state = $this->meta->containerState($token, (string) $target->container_id);
            if ($state['code'] === 'FINISHED') {
                return true;
            }
            if ($state['code'] === 'PUBLISHED') {
                $target->forceFill(['publish_started_at' => $target->claimed_at])->save();
                $this->reconcile($post, $target, $token, 'Instagram says this ' . ($video ? 'video' : 'image') . ' was already published.');

                return false;
            }
            if (in_array($state['code'], ['ERROR', 'EXPIRED'], true)) {
                $target->forceFill(['container_id' => null])->save();
                $this->fail($post, $target, $this->meta->containerProblem($state['detail'], $video), PublishOutcome::MEDIA_REJECTED);

                return false;
            }
            if ($i < $polls - 1) {
                Sleep::for((int) config('social_publishing.container_poll_seconds'))->seconds();
            }
        }
        $this->retryLater($post, $target, 'Instagram is still processing the ' . ($video ? 'video' : 'image') . '.', 2, PublishOutcome::MEDIA_REJECTED);

        return false;
    }

    private function assetReady(SocialPost $post, SocialPostTarget $target, ?DataConnector $connector, string $token): bool
    {
        $video = $post->isVideo();
        $polls = $this->polls($post);
        for ($i = 0; $i < $polls; $i++) {
            $state = $this->linkedin->assetStatus($token, (string) $target->container_id);
            if ($state['problem'] !== null) {
                $this->refused($post, $target, $connector, $state['problem']);

                return false;
            }
            if ($state['status'] === 'AVAILABLE') {
                return true;
            }
            if ($state['status'] === 'PROCESSING_FAILED') {
                $target->forceFill(['container_id' => null])->save();
                $this->fail($post, $target, 'LinkedIn could not process the ' . ($video ? 'video' : 'image') . ($state['reason'] !== null ? ' (' . $state['reason'] . ')' : '') . '. '
                    . ($video ? 'Check it is an MP4 of 3 seconds to 30 minutes and up to 500 MB, then retry.' : 'Check it is a JPEG or PNG, then retry.'), PublishOutcome::MEDIA_REJECTED);

                return false;
            }
            if ($state['status'] === 'NOT_FOUND') {
                // LinkedIn does not know the upload any more: send the file again on the next run.
                $target->forceFill(['container_id' => null])->save();
                $this->retryLater($post, $target, 'LinkedIn no longer has the uploaded file; sending it again.', 1);

                return false;
            }
            if ($i < $polls - 1) {
                Sleep::for((int) config('social_publishing.container_poll_seconds'))->seconds();
            }
        }
        $this->retryLater($post, $target, 'LinkedIn is still processing the ' . ($video ? 'video' : 'image') . '.', 2, PublishOutcome::MEDIA_REJECTED);

        return false;
    }

    /** A Facebook video Facebook has accepted: ready = it is on the Page; an error = it never will be; anything else = keep waiting. */
    private function facebookVideoReady(SocialPost $post, SocialPostTarget $target, string $token): bool
    {
        $id = (string) $target->container_id;
        $polls = $this->polls($post);
        for ($i = 0; $i < $polls; $i++) {
            $state = $this->meta->videoState($token, $id);
            if ($state['status'] === 'ready') {
                $this->published($post, $target, $id, $this->meta->permalink($token, $target->platform, $id));

                return true;
            }
            if (in_array($state['status'], ['error', 'upload_failed'], true)) {
                $target->forceFill(['container_id' => null])->save();
                $this->fail($post, $target, 'Facebook could not process the video' . ($state['detail'] !== null ? ' (' . $state['detail'] . ')' : '') . '. Check it is an MP4 or MOV that plays, then retry.', PublishOutcome::MEDIA_REJECTED);

                return false;
            }
            if ($state['status'] === 'expired') {
                $target->forceFill(['container_id' => null])->save();
                $this->fail($post, $target, 'Facebook dropped the video before it was ready. Retry to send it again.', PublishOutcome::OTHER);

                return false;
            }
            if ($i < $polls - 1) {
                Sleep::for((int) config('social_publishing.container_poll_seconds'))->seconds();
            }
        }
        $this->awaitAccepted($post, $target, 'Facebook is still processing the video.', 2);

        return false;
    }

    /** A Facebook video we hold the id of, and "publish started" is written: only the watching is left. */
    private function accepted(SocialPost $post, SocialPostTarget $target): bool
    {
        return $target->platform === SocialPlatforms::FACEBOOK && $post->isVideo() && $target->container_id && $target->publish_started_at;
    }

    /** After an unclear answer: look for the post. Found = published; not found = a person decides. */
    private function reconcile(SocialPost $post, SocialPostTarget $target, string $token, ?string $why): bool
    {
        if ($target->platform === SocialPlatforms::YOUTUBE) {
            // A YouTube upload is never looked up by its words: its session is asked (sendYouTube). Anything that gets here goes to a person.
            $this->needsCheck($post, $target, $why);

            return false;
        }
        $taken = SocialPostTarget::where('external_account_id', $target->external_account_id)->whereKeyNot($target->id)
            ->whereNotNull('external_post_id')->orderByDesc('id')->limit(100)->pluck('external_post_id')->all();
        $since = $target->publish_started_at ?? $target->claimed_at ?? now();
        if ($target->platform === SocialPlatforms::LINKEDIN) {
            $found = $this->linkedin->findPost($token, $this->linkedin->author($target->external_account_id), $this->linkedin->plainText($post), $since, $taken);
        } elseif ($target->platform === SocialPlatforms::FACEBOOK && $post->isVideo()) {
            $video = $this->meta->findVideo($token, $target->external_account_id, $this->meta->caption($post, $target->platform), $since, $taken);
            if ($video !== null && $video['status'] !== 'ready') {
                // Facebook has the video but is not done with it: from here it is only watched, exactly as if the upload call had answered.
                $target->forceFill(['container_id' => $video['id']])->save();
                $this->awaitAccepted($post, $target, 'Facebook has the video and is still processing it.', 2);

                return false;
            }
            $found = $video;
        } else {
            $found = $this->meta->findPost($token, $target->platform, $target->external_account_id, $this->meta->caption($post, $target->platform), $since, $taken);
        }
        if ($found) {
            $this->published($post, $target, $found['id'], $found['permalink']);

            return true;
        }
        $this->needsCheck($post, $target, $why);

        return false;
    }

    /** Targets whose worker died. Nothing started = safe to queue again; started = look, never re-send. */
    public function recoverStale(): int
    {
        $stale = SocialPostTarget::where('status', 'publishing')
            ->where('claimed_at', '<', now()->subMinutes(max(5, (int) config('social_publishing.stale_minutes'))))->get();
        // A video upload may rightly take far longer than any other publish.
        $uploadLimit = now()->subSeconds((int) config('social_publishing.youtube_upload_timeout') + 600);
        foreach ($stale as $target) {
            if ($target->platform === SocialPlatforms::YOUTUBE && $target->publish_started_at && $target->claimed_at > $uploadLimit) {
                continue;
            }
            // A new claim token locks out the old worker, should it still be alive.
            $taken = SocialPostTarget::whereKey($target->id)->where('status', 'publishing')->where('claim_token', $target->claim_token)
                ->update(['claim_token' => Str::random(40), 'claimed_at' => now(), 'updated_at' => now()]);
            $post = SocialPost::find($target->post_id);
            if ($taken !== 1 || ! $post) {
                continue;
            }
            $target->refresh();
            try {
                if (! $target->publish_started_at) {
                    $this->retryLater($post, $target, 'Publishing was interrupted before anything was posted.', 0);
                } elseif ($this->accepted($post, $target)) {
                    // Facebook accepted the video and we hold its id: nothing can be repeated or lost, the next run only looks at it.
                    $target->forceFill(['status' => 'pending', 'next_attempt_at' => now()])->save();
                } else {
                    [, $token, $problem, , $passing] = $this->access($target);
                    if ($target->platform === SocialPlatforms::YOUTUBE) {
                        // Back to the queue with its session: the next run asks what arrived and continues. Without a session, or without the permission, a person looks.
                        $target->upload_url && ($problem === null || $passing)
                            ? $this->resumeLater($post, $target, 'Publishing was interrupted.', false)
                            : $this->needsCheck($post, $target, 'Publishing was interrupted.');
                    } else {
                        $problem === null
                            ? $this->reconcile($post, $target, $token, 'Publishing was interrupted.')
                            : $this->needsCheck($post, $target, 'Publishing was interrupted.');
                    }
                }
            } catch (\Throwable $e) {
                // For example a stored token that can no longer be decrypted: hand it to a person rather than leave it stuck.
                Log::error('social.recovery_failed', ['tenant' => $target->sub_institute_id, 'target' => $target->id, 'exception' => get_class($e)]);
                $this->needsCheck($post, $target, 'Publishing was interrupted and could not be checked.');
            }
            $this->refreshStatus($post->id);
        }

        return $stale->count();
    }

    /**
     * The same permission check a publish makes, for SocialRemote (deleting or editing what is already on the account).
     *
     * @return array{0: ?DataConnector, 1: string, 2: ?string, 3: string, 4: bool}
     */
    public function accessFor(SocialPostTarget $target): array
    {
        return $this->access($target);
    }

    /** @return array{0: ?DataConnector, 1: string, 2: ?string, 3: string, 4: bool} connector, token, problem, plain code for the problem, whether the problem may pass by itself */
    private function access(SocialPostTarget $target): array
    {
        $connector = DataConnector::where('sub_institute_id', $target->sub_institute_id)->find($target->connector_id);
        if (! $connector) {
            return [null, '', 'The connected account was removed.', PublishOutcome::NOT_ENABLED, false];
        }
        if ((string) $connector->external_account_id !== (string) $target->external_account_id) {
            return [$connector, '', 'The connector now points at a different account than the one approved.', PublishOutcome::NOT_ENABLED, false];
        }
        $this->publishAccess->refreshIfDue($connector);   // LinkedIn with a refresh token only; never throws
        // The date the permission ends: the column, and the date kept with the stored grant (a LinkedIn grant keeps both).
        $ends = $this->moment($connector->publish_expires_at);
        $kept = $this->moment(((array) $connector->publish_credentials)['expires_at'] ?? null);
        if ($connector->publish_status === 'expired' || ($ends !== null && $ends->isPast()) || ($kept !== null && $kept->isPast())) {
            if ($connector->publish_status !== 'expired') {
                $connector->forceFill(['publish_status' => 'expired', 'publish_error' => 'The publish permission ended. Renew publishing for this account on the Connectors screen.'])->save();
            }

            return [$connector, '', 'The publish permission ended. Renew publishing for this account on the Connectors screen, then retry.', PublishOutcome::TOKEN_EXPIRED, false];
        }
        $token = (string) (((array) $connector->publish_credentials)['access_token'] ?? '');
        if ($connector->connection_status === 'disconnected' || $connector->publish_status !== 'granted' || $token === ''
            || (string) $connector->publish_account_id !== (string) $target->external_account_id
            || ($connector->type === 'linkedin' && ! ctype_digit((string) $connector->external_account_id))) {
            return [$connector, '', 'Publishing is not enabled for this account. Enable it on the Connectors screen, then retry.', PublishOutcome::NOT_ENABLED, false];
        }
        if ($target->platform === SocialPlatforms::YOUTUBE) {
            // Google's access token lasts an hour: it is renewed from the refresh token, and Google ending the grant is the end of the permission.
            [$token, $problem, $passing, $code] = $this->publishAccess->youTubeToken($connector);

            return [$connector, $token, $problem, $code, $passing];
        }

        return [$connector, $token, null, PublishOutcome::OTHER, false];
    }

    private function moment(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse((string) $value, (string) config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    private function published(SocialPost $post, SocialPostTarget $target, string $externalId, ?string $permalink): void
    {
        $target->forceFill($this->withCode(['status' => 'published', 'external_post_id' => $externalId, 'permalink' => $permalink, 'published_at' => now(), 'error' => null], null))->save();
        $post->record('published', null, ($target->account_name ?: $target->platform) . ($permalink ? ' — ' . $permalink : ''), $target->id);
    }

    private function refused(SocialPost $post, SocialPostTarget $target, ?DataConnector $connector, PublishOutcome $outcome): void
    {
        if ($outcome->tokenExpired && $connector) {
            $connector->forceFill(['publish_status' => 'expired', 'publish_error' => $outcome->message])->save();
        }
        $this->fail($post, $target, $outcome->message, $outcome->code ?? ($outcome->tokenExpired ? PublishOutcome::TOKEN_EXPIRED : PublishOutcome::OTHER));
    }

    private function fail(SocialPost $post, SocialPostTarget $target, ?string $error, string $code = PublishOutcome::OTHER): void
    {
        $target->forceFill($this->withCode(['status' => 'failed', 'error' => mb_substr((string) $error, 0, 500), 'publish_started_at' => null], $code))->save();
        $post->record('failed', null, $error, $target->id);
    }

    /** Only for failures where nothing was posted. $giveUpCode is the plain word if the attempts run out. */
    private function retryLater(SocialPost $post, SocialPostTarget $target, ?string $why, int $minutes, string $giveUpCode = PublishOutcome::OTHER): void
    {
        if ($target->attempts >= $this->attemptLimit($post)) {
            $this->fail($post, $target, $why . ' Gave up after ' . $target->attempts . ' attempts.', $giveUpCode);

            return;
        }
        $target->forceFill(['status' => 'pending', 'publish_started_at' => null, 'next_attempt_at' => now()->addMinutes($minutes), 'error' => mb_substr((string) $why, 0, 500)])->save();
        $this->recordOnce($post, $target, 'retry_later', $why);
    }

    /**
     * A YouTube upload that may be continued: the session address and the "started" mark are kept, so the next run asks the session and goes on.
     * `$certain` = the session says the video is certainly not made yet; giving up then is a failure. Otherwise giving up is "a person looks", never "failed".
     */
    private function resumeLater(SocialPost $post, SocialPostTarget $target, ?string $why, bool $certain): void
    {
        if ($target->attempts >= $this->attemptLimit($post)) {
            $certain
                ? $this->fail($post, $target, $why . ' Gave up after ' . $target->attempts . ' attempts.')
                : $this->needsCheck($post, $target, $why);

            return;
        }
        $target->forceFill(['status' => 'pending', 'next_attempt_at' => now()->addMinutes(2), 'error' => mb_substr((string) $why, 0, 500)])->save();
        $this->recordOnce($post, $target, 'retry_later', $why);
    }

    /**
     * A platform accepted the video and may still show it: waiting is not failing, and giving up on waiting is "a person looks" (needs_check), never "failed".
     * "Publish started" and the video's id stay, so the next run only looks at it.
     */
    private function awaitAccepted(SocialPost $post, SocialPostTarget $target, string $why, int $minutes): void
    {
        if ($target->attempts >= $this->attemptLimit($post)) {
            $this->needsCheck($post, $target, $why . ' Gave up waiting after ' . $target->attempts . ' checks.');

            return;
        }
        $target->forceFill(['status' => 'pending', 'next_attempt_at' => now()->addMinutes($minutes), 'error' => mb_substr($why, 0, 500)])->save();
        $this->recordOnce($post, $target, 'retry_later', $why);
    }

    private function needsCheck(SocialPost $post, SocialPostTarget $target, ?string $why): void
    {
        $error = trim($why . ' It is not known whether this was posted. Check the account before doing anything else.');
        $target->forceFill($this->withCode(['status' => 'needs_check', 'error' => mb_substr($error, 0, 500)], PublishOutcome::INTERRUPTED))->save();
        $post->record('needs_check', null, $error, $target->id);
    }

    /** A video may wait for the platform many more times than a picture before it is given up. */
    private function attemptLimit(SocialPost $post): int
    {
        return max(1, (int) ($post->isVideo()
            ? config('social_publishing.video_max_attempts', config('social_publishing.max_attempts'))
            : config('social_publishing.max_attempts')));
    }

    /** The same waiting reason, twice in a row, is one line in the history, not twenty. */
    private function recordOnce(SocialPost $post, SocialPostTarget $target, string $action, ?string $detail): void
    {
        $last = DB::table('g2g_social_post_events')->where('post_id', $post->id)->where('target_id', $target->id)->orderByDesc('id')->first(['action', 'detail']);
        if ($last !== null && $last->action === $action && (string) $last->detail === mb_substr((string) $detail, 0, 1000)) {
            return;
        }
        $post->record($action, null, $detail, $target->id);
    }

    private function withCode(array $attributes, ?string $code): array
    {
        $this->codeColumn ??= ColumnExists::has('g2g_social_post_targets', 'error_code');

        return $this->codeColumn ? $attributes + ['error_code' => $code] : $attributes;
    }

    /** The post's status is a summary of its targets. */
    public function refreshStatus(int $postId): void
    {
        DB::transaction(function () use ($postId) {
            $post = SocialPost::whereKey($postId)->lockForUpdate()->first();
            if (! $post || ! $post->approved_by || ! $post->scheduled_for) {
                return;
            }
            $targets = $post->targets()->get(['id', 'status', 'publish_started_at']);
            $states = $targets->pluck('status')->all();
            if ($states === []) {
                return;
            }
            // An account whose post was deleted from the network (SocialRemote) is history: it no longer decides what the post is. A post with nothing left on any account is "removed".
            $states = array_values(array_filter($states, fn (string $s) => $s !== 'removed'));
            if ($states === []) {
                $post->forceFill(['status' => 'removed'])->save();

                return;
            }
            // A target that waits AFTER "publish started" (a Facebook video Facebook has accepted, a YouTube upload that can be continued) is part of a post that is being published:
            // the post stays "publishing", which the screens treat as locked, so nobody can edit, unschedule or send it again while the first upload is still on its way.
            $accepted = $targets->contains(fn (SocialPostTarget $t) => $t->status === 'pending' && $t->publish_started_at !== null);
            $status = match (true) {
                in_array('publishing', $states, true), $accepted => 'publishing',
                in_array('pending', $states, true) => count(array_unique($states)) === 1 ? 'scheduled' : 'publishing',
                in_array('needs_check', $states, true) => 'needs_check',
                in_array('failed', $states, true) => 'failed',
                default => 'published',
            };
            $post->forceFill(['status' => $status])->save();
        });
    }
}
