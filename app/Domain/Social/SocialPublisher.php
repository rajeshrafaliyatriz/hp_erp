<?php

namespace App\Domain\Social;

use App\Domain\Signals\Ingestion\DataConnector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * The only thing that sends a post. The rules it keeps:
 *  - only a post a person approved AND scheduled (or told to publish now), whose content still equals what was approved;
 *  - one worker per target (claimed under a lock on the post row);
 *  - "publish started" is written before the call that makes the post visible, and from then on the call is never repeated by itself.
 *    A YouTube upload is the one thing that can be continued: only into the same upload session, which can make one video at most.
 */
class SocialPublisher
{
    private const LIVE = ['scheduled', 'publishing'];

    public function __construct(
        private readonly MetaPublisher $meta,
        private readonly LinkedInPublisher $linkedin,
        private readonly YouTubePublisher $youtube,
        private readonly SocialPublishAccess $grants,
    ) {
    }

    public function platform(string $platform): MetaPublisher|LinkedInPublisher|YouTubePublisher
    {
        return match ($platform) {
            'linkedin' => $this->linkedin,
            'youtube' => $this->youtube,
            default => $this->meta,
        };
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
            ->sortBy(fn (SocialPost $p) => str_starts_with((string) $p->media_mime, 'video/') ? 1 : 0);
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
        [$connector, $token, $problem, $passing] = $this->access($target);
        if ($problem !== null) {
            match (true) {
                // An upload is already under way: it must not be marked as certainly not posted.
                $target->publish_started_at !== null => $passing
                    ? $this->resumeLater($post, $target, $problem, false)
                    : $this->needsCheck($post, $target, $problem),
                $passing => $this->retryLater($post, $target, $problem, 5),
                default => $this->fail($post, $target, $problem),
            };

            return false;
        }
        if ($target->platform === 'youtube') {
            return $this->sendVideo($post, $target, $connector, $token, $userId);
        }
        $instagram = $target->platform === 'instagram_business';
        $linkedin = $target->platform === 'linkedin';

        // LinkedIn: the image is uploaded first. It is visible to nobody until the post that uses it is created.
        if ($linkedin && $post->media_url) {
            if (! $target->container_id) {
                $made = $this->linkedin->uploadImage($token, $target->external_account_id, $post);
                if ($made->kind !== 'ok') {
                    $made->kind === 'refused' ? $this->refused($post, $target, $connector, $made) : $this->retryLater($post, $target, $made->message, 5);

                    return false;
                }
                $target->forceFill(['container_id' => $made->id])->save();
            }
            if (! $this->containerReady($post, $target, $token)) {
                return false;
            }
        }

        if ($instagram) {
            if (! $target->container_id) {
                $made = $this->meta->createInstagramContainer($token, $target->external_account_id, $post);
                if ($made->kind !== 'ok') {
                    // No post exists yet, whatever the answer was.
                    $made->kind === 'refused' ? $this->refused($post, $target, $connector, $made) : $this->retryLater($post, $target, $made->message, 5);

                    return false;
                }
                $target->forceFill(['container_id' => $made->id])->save();
            }
            if (! $this->containerReady($post, $target, $token)) {
                return false;
            }
        }

        $started = SocialPostTarget::whereKey($target->id)->where('status', 'publishing')->where('claim_token', $target->claim_token)
            ->whereNull('publish_started_at')->update(['publish_started_at' => now(), 'updated_at' => now()]);
        if ($started !== 1) {
            return false;   // somebody else took this over
        }
        $target->refresh();
        $post->record('publish_started', $userId, null, $target->id);

        $outcome = match (true) {
            $linkedin => $this->linkedin->publish($token, $target->external_account_id, $post, $target->container_id),
            $instagram => $this->meta->publishInstagram($token, $target->external_account_id, $target->container_id),
            default => $this->meta->publishFacebook($token, $target->external_account_id, $post),
        };

        switch ($outcome->kind) {
            case 'ok':
                $this->published($post, $target, $outcome->id, $this->platform($target->platform)->permalink($token, $target->platform, $outcome->id));

                return true;
            case 'refused':
                $this->refused($post, $target, $connector, $outcome);

                return false;
            case 'rate_limited':
                $this->retryLater($post, $target, $outcome->message, 30);

                return false;
            default:
                return $this->reconcile($post, $target, $token, $outcome->message);
        }
    }

    /** Open a session (nothing visible), then send the file into it. An upload already under way is asked about first, never started over. */
    private function sendVideo(SocialPost $post, SocialPostTarget $target, DataConnector $connector, string $token, ?int $userId): bool
    {
        $offset = 0;
        if ($target->upload_url) {
            $state = $this->youtube->status($token, $target->upload_url, $post);
            if ($state['state'] === 'done') {
                $this->videoPublished($post, $target, $token, $state['id']);

                return true;
            }
            if ($state['state'] !== 'incomplete') {
                if ($target->publish_started_at) {
                    $state['state'] === 'gone'
                        ? $this->needsCheck($post, $target, 'The upload session ended before YouTube confirmed the video.')
                        : $this->resumeLater($post, $target, 'YouTube could not say how far the upload got.', false);
                } else {
                    // Not a byte was sent, so there is no video and a new session is safe.
                    $target->forceFill(['upload_url' => null])->save();
                    $this->retryLater($post, $target, 'The upload could not be continued.', 2);
                }

                return false;
            }
            $offset = $state['offset'];
        } elseif ($target->publish_started_at) {
            $this->needsCheck($post, $target, 'Publishing was interrupted.');

            return false;
        } else {
            $made = $this->youtube->startUpload($token, $post);
            if ($made->kind !== 'ok') {
                $made->kind === 'refused'
                    ? $this->refused($post, $target, $connector, $made)
                    : $this->retryLater($post, $target, $made->message, $made->kind === 'rate_limited' ? 60 : 5);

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

        $outcome = $this->youtube->upload($token, $target->upload_url, $post, $offset);
        if ($outcome->kind === 'ok') {
            $this->videoPublished($post, $target, $token, $outcome->id);

            return true;
        }
        if ($outcome->kind === 'refused') {
            $this->refused($post, $target, $connector, $outcome);

            return false;
        }
        $state = $this->youtube->status($token, $target->upload_url, $post);
        match ($state['state']) {
            'done' => $this->videoPublished($post, $target, $token, $state['id']),
            'incomplete' => $this->resumeLater($post, $target, $outcome->message, true),
            'gone' => $this->needsCheck($post, $target, $outcome->message),
            default => $this->resumeLater($post, $target, $outcome->message, false),
        };

        return $state['state'] === 'done';
    }

    private function videoPublished(SocialPost $post, SocialPostTarget $target, string $token, string $videoId): void
    {
        $this->published($post, $target, $videoId, $this->youtube->permalink($token, 'youtube', $videoId));
    }

    /** Keeps the session and the "started" mark, so the next run asks and continues. `$certain` = there is certainly no video yet. */
    private function resumeLater(SocialPost $post, SocialPostTarget $target, ?string $why, bool $certain): void
    {
        if ($target->attempts >= (int) config('social_publishing.max_attempts')) {
            $certain
                ? $this->fail($post, $target, $why . ' Gave up after ' . $target->attempts . ' attempts.')
                : $this->needsCheck($post, $target, $why);

            return;
        }
        $target->forceFill(['status' => 'pending', 'next_attempt_at' => now()->addMinutes(2), 'error' => mb_substr((string) $why, 0, 500)])->save();
        $post->record('retry_later', null, $why, $target->id);
    }

    private function containerReady(SocialPost $post, SocialPostTarget $target, string $token): bool
    {
        $polls = max(1, (int) config('social_publishing.container_polls'));
        $linkedin = $target->platform === 'linkedin';
        $name = $linkedin ? 'LinkedIn' : 'Instagram';
        for ($i = 0; $i < $polls; $i++) {
            $status = $linkedin
                ? $this->linkedin->imageStatus($token, $target->container_id)
                : $this->meta->containerStatus($token, $target->container_id);
            if ($status === 'FINISHED') {
                return true;
            }
            if ($status === 'PUBLISHED') {
                $target->forceFill(['publish_started_at' => $target->claimed_at])->save();
                $this->reconcile($post, $target, $token, 'Instagram says this image was already published.');

                return false;
            }
            if (in_array($status, ['ERROR', 'EXPIRED'], true)) {
                $target->forceFill(['container_id' => null])->save();
                $this->fail($post, $target, $linkedin
                    ? 'LinkedIn could not process the image. Try a smaller JPEG or PNG, then retry.'
                    : 'Instagram could not process the image. Check it is a JPEG with a supported shape, then retry.');

                return false;
            }
            if ($i < $polls - 1) {
                Sleep::for((int) config('social_publishing.container_poll_seconds'))->seconds();
            }
        }
        $this->retryLater($post, $target, $name . ' is still processing the image.', 2);

        return false;
    }

    /** After an unclear answer: look for the post. Found = published; not found = a person decides. */
    private function reconcile(SocialPost $post, SocialPostTarget $target, string $token, ?string $why): bool
    {
        $taken = SocialPostTarget::where('external_account_id', $target->external_account_id)->whereKeyNot($target->id)
            ->whereNotNull('external_post_id')->orderByDesc('id')->limit(100)->pluck('external_post_id')->all();
        $api = $this->platform($target->platform);
        $found = $api->findPost($token, $target->platform, $target->external_account_id, $api->caption($post, $target->platform),
            $target->publish_started_at ?? $target->claimed_at ?? now(), $taken);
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
        $videoLimit = now()->subSeconds((int) config('social_publishing.youtube_upload_timeout') + 600);
        foreach ($stale as $target) {
            if ($target->platform === 'youtube' && $target->publish_started_at && $target->claimed_at > $videoLimit) {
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
                } else {
                    [, $token, $problem, $passing] = $this->access($target);
                    if ($target->platform === 'youtube' && $target->upload_url && ($problem === null || $passing)) {
                        // Back to the queue with its session: the next run asks what arrived and continues.
                        $this->resumeLater($post, $target, 'Publishing was interrupted.', false);
                    } elseif ($problem === null && $target->platform !== 'youtube') {
                        $this->reconcile($post, $target, $token, 'Publishing was interrupted.');
                    } else {
                        $this->needsCheck($post, $target, 'Publishing was interrupted.');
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

    /** @return array{0: ?DataConnector, 1: string, 2: ?string, 3: bool} connector, token, problem, whether the problem may pass by itself */
    private function access(SocialPostTarget $target): array
    {
        $connector = DataConnector::where('sub_institute_id', $target->sub_institute_id)->find($target->connector_id);
        if (! $connector) {
            return [null, '', 'The connected account was removed.', false];
        }
        if ((string) $connector->external_account_id !== (string) $target->external_account_id) {
            return [$connector, '', 'The connector now points at a different account than the one approved.', false];
        }
        $token = (string) (((array) $connector->publish_credentials)['access_token'] ?? '');
        if ($connector->connection_status === 'disconnected' || $connector->publish_status !== 'granted' || $token === ''
            || (string) $connector->publish_account_id !== (string) $target->external_account_id) {
            return [$connector, '', 'Publishing is not enabled for this account. Enable it on the Connectors screen, then retry.', false];
        }

        $expires = ((array) $connector->publish_credentials)['expires_at'] ?? null;
        if ($expires && strtotime((string) $expires) <= time()) {
            return [$connector, '', 'The publish permission has expired. Choose “Renew publishing” on the Connectors screen, then retry.', false];
        }
        if ($target->platform === 'youtube') {
            [$token, $problem, $passing] = $this->grants->youTubeToken($connector);

            return [$connector, $token, $problem, $passing];
        }

        return [$connector, $token, null, false];
    }

    private function published(SocialPost $post, SocialPostTarget $target, string $externalId, ?string $permalink): void
    {
        $target->forceFill(['status' => 'published', 'external_post_id' => $externalId, 'permalink' => $permalink, 'published_at' => now(), 'error' => null])->save();
        $post->record('published', null, ($target->account_name ?: $target->platform) . ($permalink ? ' — ' . $permalink : ''), $target->id);
    }

    private function refused(SocialPost $post, SocialPostTarget $target, ?DataConnector $connector, PublishOutcome $outcome): void
    {
        if ($outcome->tokenExpired && $connector) {
            $connector->forceFill(['publish_status' => 'expired', 'publish_error' => $outcome->message])->save();
        }
        $this->fail($post, $target, $outcome->message);
    }

    private function fail(SocialPost $post, SocialPostTarget $target, ?string $error): void
    {
        $target->forceFill(['status' => 'failed', 'error' => mb_substr((string) $error, 0, 500), 'publish_started_at' => null])->save();
        $post->record('failed', null, $error, $target->id);
    }

    /** Only for failures where nothing was posted. */
    private function retryLater(SocialPost $post, SocialPostTarget $target, ?string $why, int $minutes): void
    {
        if ($target->attempts >= (int) config('social_publishing.max_attempts')) {
            $this->fail($post, $target, $why . ' Gave up after ' . $target->attempts . ' attempts.');

            return;
        }
        $target->forceFill(['status' => 'pending', 'publish_started_at' => null, 'next_attempt_at' => now()->addMinutes($minutes), 'error' => mb_substr((string) $why, 0, 500)])->save();
        $post->record('retry_later', null, $why, $target->id);
    }

    private function needsCheck(SocialPost $post, SocialPostTarget $target, ?string $why): void
    {
        $error = trim($why . ' It is not known whether this was posted. Check the account before doing anything else.');
        $target->forceFill(['status' => 'needs_check', 'error' => mb_substr($error, 0, 500)])->save();
        $post->record('needs_check', null, $error, $target->id);
    }

    /** The post's status is a summary of its targets. */
    public function refreshStatus(int $postId): void
    {
        DB::transaction(function () use ($postId) {
            $post = SocialPost::whereKey($postId)->lockForUpdate()->first();
            if (! $post || ! $post->approved_by || ! $post->scheduled_for) {
                return;
            }
            $states = $post->targets()->pluck('status')->all();
            if ($states === []) {
                return;
            }
            $status = match (true) {
                in_array('publishing', $states, true) => 'publishing',
                in_array('pending', $states, true) => count(array_unique($states)) === 1
                    && ! $post->targets()->whereNotNull('publish_started_at')->exists() ? 'scheduled' : 'publishing',
                in_array('needs_check', $states, true) => 'needs_check',
                in_array('failed', $states, true) => 'failed',
                default => 'published',
            };
            $post->forceFill(['status' => $status])->save();
        });
    }
}
