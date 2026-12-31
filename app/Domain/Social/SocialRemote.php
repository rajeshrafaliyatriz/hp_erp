<?php

namespace App\Domain\Social;

use App\Domain\Signals\Ingestion\DataConnector;
use Illuminate\Support\Facades\DB;

/**
 * Deletes, or changes the words of, a post that is already on a network (docs/agentic-crm/briefs/SOCIAL-REMOTE-CONTRACT.md). SocialPublisher is the only thing that SENDS a post;
 * this is the only thing that reaches back to one that was sent.
 *
 *  - LinkedIn and Facebook: delete, and change the words. Nothing else (a picture or a video is never swapped).
 *  - Instagram and YouTube: neither. The reason is a plain sentence the screen shows (see capability()).
 *  - Both calls are safe to repeat, so an unclear answer is "look, then try again", never a second post.
 *  - Nothing is removed from our tables: a deleted account's target becomes `removed` and the history says who did it and when.
 */
final class SocialRemote
{
    public function __construct(private readonly SocialPublisher $publisher, private readonly LinkedInPublisher $linkedin, private readonly MetaPublisher $meta)
    {
    }

    /**
     * What may be done to one account of a post. Only a target that is on its network has an answer worth showing: `why_not` is the sentence for a published target that cannot be
     * changed here (null for every other target, and for one that can).
     *
     * @return array{can_remove: bool, can_edit: bool, why_not: ?string}
     */
    public function capability(SocialPostTarget $target): array
    {
        if ($target->status !== 'published') {
            return ['can_remove' => false, 'can_edit' => false, 'why_not' => null];
        }
        $name = SocialPlatforms::label((string) $target->platform);
        $why = match (true) {
            $target->platform === SocialPlatforms::INSTAGRAM => 'Instagram does not let other apps change or delete a post. Open it in Instagram.',
            $target->platform === SocialPlatforms::YOUTUBE => 'Changing or deleting a YouTube video needs a permission this app does not ask for yet. Use YouTube Studio.',
            ! in_array($target->platform, [SocialPlatforms::LINKEDIN, SocialPlatforms::FACEBOOK], true) => 'This kind of account cannot be changed from here.',
            ! $target->external_post_id => "This post was confirmed by hand, so its number on {$name} was not saved. Open it on {$name} to change or delete it.",
            default => null,
        };

        return $why === null
            ? ['can_remove' => true, 'can_edit' => true, 'why_not' => null]
            : ['can_remove' => false, 'can_edit' => false, 'why_not' => $why];
    }

    /** Deletes the post from one account of it. The target stays in our history as `removed`. */
    public function remove(int $tenant, int $postId, int $targetId, int $userId, bool $confirmed): SocialPost
    {
        if (! $confirmed) {
            throw new SocialPostRefused(409, 'confirmation_required', 'Deleting takes the post off the account for everyone. Confirm that you want this.');
        }
        $post = $this->post($tenant, $postId);
        $target = $post->targets()->whereKey($targetId)->first() ?? throw new SocialPostRefused(404, 'not_found', 'Account not found on this post.');
        if ($target->status !== 'published') {
            throw new SocialPostRefused(409, 'wrong_status', $target->status === 'removed' ? 'This post was already deleted from the account.' : 'Only a post that is on the account can be deleted from it.');
        }
        $can = $this->capability($target);
        if (! $can['can_remove']) {
            throw new SocialPostRefused(422, $target->external_post_id ? 'not_supported' : 'no_post_id', (string) $can['why_not']);
        }
        $label = $this->label($target);
        [$connector, $token] = $this->token($target);
        $outcome = $target->platform === SocialPlatforms::LINKEDIN
            ? $this->linkedin->removePost($token, (string) $target->external_post_id)
            : $this->meta->removeObject($token, (string) $target->external_post_id);
        if ($outcome->kind !== 'ok') {
            [$status, $code, $words] = $this->explain($outcome, $connector, 'deletion');
            $post->record('remove_failed', $userId, "{$label}: {$words}", $target->id);

            throw new SocialPostRefused($status, $code, $words);
        }
        DB::transaction(function () use ($post, $target, $userId, $label) {
            SocialPostTarget::whereKey($target->id)->update(['status' => 'removed', 'error' => null, 'updated_at' => now()]);
            $post->record('removed', $userId, "Deleted from {$label}.", $target->id);
        });
        $this->publisher->refreshStatus($post->id);

        return $this->post($tenant, $postId);
    }

    /**
     * Changes the words of the post on every published account that allows it, and says what happened on each. The saved words of the post become the new words when at least one account
     * took them; the history keeps the old words and one line per account.
     *
     * @return array{post: SocialPost, results: list<array{target_id: int, platform: string, account_name: ?string, outcome: string, message: ?string}>, message: string}
     */
    public function edit(int $tenant, int $postId, string $message, int $userId): array
    {
        $message = trim(str_replace(["\r\n", "\r"], "\n", $message));
        if ($message === '') {
            throw new SocialPostRefused(422, 'invalid', 'Write the new words of the post.');
        }
        if (mb_strlen($message) > SocialPlatforms::MAX_CHARS) {
            throw new SocialPostRefused(422, 'invalid', 'The words are longer than ' . SocialPlatforms::MAX_CHARS . ' characters.');
        }
        $post = $this->post($tenant, $postId);
        $targets = $post->targets()->get();
        if ($post->status === 'publishing' || $targets->contains(fn (SocialPostTarget $t) => $t->status === 'publishing' || ($t->status === 'pending' && $t->publish_started_at !== null))) {
            throw new SocialPostRefused(409, 'wrong_status', 'The post is still being sent. Wait until it has finished, then change it.');
        }
        $published = $targets->where('status', 'published')->values();
        if ($published->filter(fn (SocialPostTarget $t) => $this->capability($t)['can_edit'])->isEmpty()) {
            throw new SocialPostRefused(422, 'not_supported', $published->map(fn (SocialPostTarget $t) => $this->capability($t)['why_not'])->filter()->first()
                ?? 'No account of this post has it on its network, so there is nothing to change there.');
        }

        // The post carries the new words in memory while they are sent, exactly as a new post would; it is saved only if an account took them.
        $before = (string) $post->message;
        $post->message = $message;
        $results = [];
        foreach ($published as $target) {
            $row = ['target_id' => (int) $target->id, 'platform' => (string) $target->platform, 'account_name' => $target->account_name];
            $can = $this->capability($target);
            if (! $can['can_edit']) {
                $results[] = $row + ['outcome' => 'skipped', 'message' => $can['why_not']];

                continue;
            }
            try {
                [$connector, $token] = $this->token($target);
                $outcome = $target->platform === SocialPlatforms::LINKEDIN
                    ? $this->linkedin->editPost($token, (string) $target->external_post_id, $post)
                    : $this->meta->editText($token, (string) $target->external_post_id, $post->isVideo() ? 'description' : 'message', $this->meta->caption($post, SocialPlatforms::FACEBOOK));
                $results[] = $outcome->kind === 'ok'
                    ? $row + ['outcome' => 'updated', 'message' => null]
                    : $row + ['outcome' => 'failed', 'message' => $this->explain($outcome, $connector, 'change')[2]];
            } catch (SocialPostRefused $e) {
                $results[] = $row + ['outcome' => 'failed', 'message' => $e->getMessage()];
            }
        }

        $updated = collect($results)->where('outcome', 'updated')->count();
        DB::transaction(function () use ($post, $message, $before, $results, $targets, $userId, $updated) {
            $fresh = SocialPost::whereKey($post->id)->lockForUpdate()->first();
            if ($updated > 0) {
                $fresh->message = $message;
                if ($fresh->approved_hash) {
                    // The approval covered the old words. The administrator who made this change vouches for the new ones, so a later retry of another account sends what is on the network now.
                    $fresh->approved_hash = $fresh->contentHash();
                }
                $fresh->save();
                $fresh->record('edited_remote', $userId, 'Was: ' . $before);
            }
            foreach ($results as $r) {
                if ($r['outcome'] === 'skipped') {
                    continue;
                }
                $label = $this->label($targets->firstWhere('id', $r['target_id']));
                $fresh->record($r['outcome'] === 'updated' ? 'remote_text_changed' : 'edit_remote_failed', $userId,
                    $r['outcome'] === 'updated' ? "Words changed on {$label}." : "{$label}: {$r['message']}", $r['target_id']);
            }
        });

        return ['post' => $this->post($tenant, $postId), 'results' => $results, 'message' => $this->summary($results)];
    }

    /** "Changed on LinkedIn and Facebook." / "Changed on LinkedIn. Not changed: Facebook." / "Nothing was changed." */
    private function summary(array $results): string
    {
        $names = fn (string $outcome) => collect($results)->where('outcome', $outcome)->map(fn (array $r) => SocialPlatforms::label($r['platform']))->unique()->values()->all();
        $done = $names('updated');
        $not = array_merge($names('failed'), $names('skipped'));
        if ($done === []) {
            return 'Nothing was changed.';
        }

        return 'Changed on ' . implode(' and ', $done) . '.' . ($not === [] ? '' : ' Not changed: ' . implode(', ', $not) . '.');
    }

    /** @return array{0: ?DataConnector, 1: string} the connector and the publish token, or a refusal that says what to renew */
    private function token(SocialPostTarget $target): array
    {
        [$connector, $token, $problem, $code] = $this->publisher->accessFor($target);
        if ($problem !== null) {
            throw new SocialPostRefused(409, $code === PublishOutcome::TOKEN_EXPIRED ? 'token_expired' : 'not_enabled', $problem);
        }

        return [$connector, $token];
    }

    /**
     * The HTTP answer, the plain code and the words for an outcome that is not "ok". A network that says the permission is dead also ends it in our records, as a publish does.
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private function explain(PublishOutcome $outcome, ?DataConnector $connector, string $doing): array
    {
        if ($outcome->kind === 'refused') {
            if ($outcome->tokenExpired && $connector) {
                $connector->forceFill(['publish_status' => 'expired', 'publish_error' => $outcome->message])->save();
            }

            return [$outcome->tokenExpired ? 409 : 422, $outcome->tokenExpired ? 'token_expired' : 'refused', (string) $outcome->message];
        }
        if ($outcome->kind === 'rate_limited') {
            return [429, 'rate_limited', trim((string) $outcome->message . ' Try again later.')];
        }

        return [502, 'unclear', trim((string) $outcome->message . " It is not known whether the {$doing} went through. Look at the account, then try again: doing it twice is safe.")];
    }

    private function label(?SocialPostTarget $target): string
    {
        if (! $target) {
            return 'the account';
        }

        return SocialPlatforms::label((string) $target->platform) . ($target->account_name ? " ({$target->account_name})" : '');
    }

    private function post(int $tenant, int $id): SocialPost
    {
        return SocialPost::where('sub_institute_id', $tenant)->find($id) ?? throw new SocialPostRefused(404, 'not_found', 'Post not found.');
    }
}
