<?php

namespace App\Domain\Social;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Support\ColumnExists;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The one place a post is written, submitted, planned and released (approve + schedule or publish in one locked step).
 *
 * It was extracted, unchanged, from SocialPostController (29 Dec 2026) so the social agent writes posts through exactly the same checks as a person does: same refusals
 * (SocialPostRefused), same history rows, same locking. Everything here takes an EXPLICIT organisation and user id: nothing reads a request or a token. The controller keeps
 * what belongs to a request (who is calling, the form's validation, the file upload) and delegates the rest to this class.
 *
 * `$userId` is null when no person acted (the agent wrote or submitted the post); the history row then has no user.
 */
final class SocialPostWriter
{
    /** A post that can still be planned, that is, one nobody has scheduled yet. */
    public const PLANNABLE = ['draft', 'pending_approval', 'approved'];

    public function __construct(private readonly SocialPublisher $publisher)
    {
    }

    /**
     * A new draft with its accounts. `$fields`: message (required), link_url, title, made_for_kids, connector_ids, planned_for, media (the array SocialMediaStore::store returned),
     * agent_run_id. A post made for an agent run has no author (created_by NULL) and its history starts with `agent_created` (detail = the run id); every other post starts with `created`.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<DataConnector>|null  $connectors  already resolved (the controller resolves them before it stores a file); null = resolved here from connector_ids
     */
    public function createDraft(int $tenant, ?int $userId, array $fields, ?array $connectors = null): SocialPost
    {
        $connectors ??= $this->connectors($tenant, (array) ($fields['connector_ids'] ?? []));
        $planned = $this->instant($fields['planned_for'] ?? null);
        $media = (array) ($fields['media'] ?? []);
        $runId = isset($fields['agent_run_id']) && (int) $fields['agent_run_id'] > 0 ? (int) $fields['agent_run_id'] : null;
        $extra = [];
        if ($runId !== null) {
            if (! ColumnExists::has('g2g_social_posts', 'agent_run_id')) {
                throw new SocialPostRefused(503, 'not_migrated', 'The social agent columns are not migrated yet.');
            }
            $extra['agent_run_id'] = $runId;
        }

        return DB::transaction(function () use ($tenant, $userId, $fields, $connectors, $media, $planned, $runId, $extra) {
            $post = SocialPost::create($media + $this->videoFields($fields) + [
                'sub_institute_id' => $tenant, 'message' => $fields['message'], 'link_url' => $fields['link_url'] ?? null, 'planned_for' => $planned,
                'status' => 'draft', 'created_by' => $runId !== null ? null : $userId,
            ] + $extra);
            $this->setTargets($post, $connectors);
            // The person who accepted the agent's post (for a daily agent: the person who set it up) is recorded, so the second-approver rule counts the post as theirs.
            $runId !== null ? $post->record('agent_created', $userId, (string) $runId) : $post->record('created', $userId);

            return $post;
        });
    }

    /** Draft to "waiting for approval". Needs at least one account and a post every chosen platform accepts. */
    public function submit(SocialPost $post, ?int $userId): SocialPost
    {
        return $this->locked((int) $post->sub_institute_id, (int) $post->id, function (SocialPost $post) use ($userId) {
            $this->expect($post, ['draft'], 'Only a draft can be submitted for approval.');
            $platforms = $post->targets()->pluck('platform')->all();
            if ($platforms === []) {
                throw new SocialPostRefused(422, 'no_account', 'Choose at least one account.');
            }
            $this->assertPlatformRules($post, $platforms);
            $post->forceFill(['status' => 'pending_approval', 'submitted_by' => $userId, 'submitted_at' => now(), 'decision_note' => null])->save();
            $post->record('submitted', $userId);
        });
    }

    /** Moves the date its author wants a post out on; it does not touch approval and never schedules anything. */
    public function plan(SocialPost $post, ?Carbon $planned, ?int $userId = null): SocialPost
    {
        return $this->locked((int) $post->sub_institute_id, (int) $post->id, function (SocialPost $post) use ($planned, $userId) {
            $this->expect($post, self::PLANNABLE, 'A scheduled post is moved with its schedule.');
            $this->editable($post);
            if ($this->sameInstant($post->planned_for, $planned)) {
                return;
            }
            $post->forceFill(['planned_for' => $planned])->save();
            $post->record('planned', $userId, $planned?->toIso8601String() ?? 'cleared');
        });
    }

    /**
     * An administrator's one step: submit + approve + schedule (or publish now) for a post that is a draft, waiting, approved or scheduled. It takes exactly the steps the separate
     * calls take, checks the same things and writes the same history; it only saves the person the clicks.
     *
     * @param  string|Carbon  $when  'now' or a time in the future
     * @param  string  $seen  the content hash the approver was shown ('' for a draft released by the person who made it, or by the agent's own approval)
     * @param  bool  $strict  the hash is required even for a draft
     * @param  string  $approvedNote  what the history says about the approval (a daily agent says whose agent it is)
     */
    public function release(SocialPost $post, int $userId, string|Carbon $when, string $seen = '', bool $strict = false, string $approvedNote = 'Approved while scheduling.'): SocialPost
    {
        $at = $when === 'now' ? null : $this->futureTime($when);
        $post = $this->locked((int) $post->sub_institute_id, (int) $post->id, function (SocialPost $post) use ($userId, $at, $seen, $strict, $approvedNote) {
            $this->expect($post, [...self::PLANNABLE, 'scheduled'], 'This post cannot be scheduled any more.');
            $this->editable($post);
            $platforms = $post->targets()->pluck('platform')->all();
            if ($platforms === []) {
                throw new SocialPostRefused(422, 'no_account', 'Choose at least one account.');
            }
            $this->assertPlatformRules($post, $platforms);
            $this->assertAccountsReady($post);
            if (in_array($post->status, ['draft', 'pending_approval'], true)) {
                $this->assertNotOwnPost($post, $userId);
                // Approving what somebody else wrote needs proof that it was read: the hash of the content the approver was shown (a draft written and released by the same person needs none).
                $this->assertSeen($post, $seen, $post->status === 'pending_approval' || $strict);
                if ($post->status === 'draft') {
                    $post->forceFill(['status' => 'pending_approval', 'submitted_by' => $userId, 'submitted_at' => now(), 'decision_note' => null])->save();
                    $post->record('submitted', $userId);
                }
                $post->forceFill(['status' => 'approved', 'approved_by' => $userId, 'approved_at' => now(), 'approved_hash' => $post->contentHash()])->save();
                $post->record('approved', $userId, $approvedNote);
            } else {
                $this->assertStillApproved($post);
            }
            $post->forceFill(['status' => 'scheduled', 'scheduled_for' => $at ?? now()])->save();
            $at ? $post->record('scheduled', $userId, $at->toIso8601String()) : $post->record('publish_now', $userId);
        });

        return $at ? $post : $this->sendNow($post, $userId);
    }

    /**
     * Sends a post that is scheduled for this moment. A video can take minutes to send (a LinkedIn video goes up in as many as fifty parts), which must not hold a web request open
     * past a gateway's time limit. It is already scheduled for this moment, so the server's clock (every minute) sends it. Images and text go out inside the call.
     */
    public function sendNow(SocialPost $post, ?int $userId): SocialPost
    {
        if ($post->mediaKind() !== 'video') {
            ignore_user_abort(true);   // closing the browser must not cut a publish in half
            $this->publisher->publish($post, $userId);
        }

        return $post->fresh();
    }

    // ── helpers (also used by the controller, which keeps one copy of each rule) ──

    /** Runs a change while holding the post row, so it cannot race the publisher or a second click. */
    public function locked(int $tenant, int $id, callable $change): SocialPost
    {
        return DB::transaction(function () use ($tenant, $id, $change) {
            $post = SocialPost::where('sub_institute_id', $tenant)->lockForUpdate()->find($id)
                ?? throw new SocialPostRefused(404, 'not_found', 'Post not found.');
            $change($post);

            return $post;
        });
    }

    public function expect(SocialPost $post, array $statuses, string $message): void
    {
        if (! in_array($post->status, $statuses, true)) {
            throw new SocialPostRefused(409, 'wrong_status', $message);
        }
    }

    public function editable(SocialPost $post): void
    {
        // A waiting target that has started is a half-sent upload: changing the post would send the video a second time.
        if ($post->status === 'publishing' || $post->targets()->where(fn ($q) => $q->whereIn('status', ['publishing', 'published', 'needs_check'])
            ->orWhereNotNull('publish_started_at'))->exists()) {
            throw new SocialPostRefused(409, 'locked', 'A post that is being published, or has reached an account, cannot be changed or deleted.');
        }
    }

    public function assertStillApproved(SocialPost $post): void
    {
        if (! $post->approved_hash || ! hash_equals($post->approved_hash, $post->contentHash())) {
            throw new SocialPostRefused(409, 'content_changed', 'The content differs from what was approved. Submit it for approval again.');
        }
    }

    /** When a second approver is required, nobody approves what they wrote or edited themselves. */
    public function assertNotOwnPost(SocialPost $post, int $userId): void
    {
        $authored = DB::table('g2g_social_post_events')->where('post_id', $post->id)->whereIn('action', ['created', 'edited', 'submitted', 'agent_created'])
            ->where('user_id', $userId)->exists();
        if (config('social_publishing.require_second_approver') && ($authored || $userId === (int) $post->created_by)) {
            throw new SocialPostRefused(403, 'second_approver_required', 'A different administrator must approve a post you wrote.');
        }
    }

    /** Everything a chosen platform would refuse about this post, said before anything is sent. */
    public function assertPlatformRules(SocialPost $post, array $platforms): void
    {
        $violations = SocialPlatforms::violations($post, $platforms);
        if ($violations !== []) {
            throw new SocialPostRefused(422, $violations[0]['code'], $violations[0]['message'], ['violations' => $violations]);
        }
    }

    /** Every chosen account (or just the one) must be able to publish right now. */
    public function assertAccountsReady(SocialPost $post, ?SocialPostTarget $only = null): void
    {
        $targets = $only ? collect([$only]) : $post->targets()->get();
        $connectors = DataConnector::where('sub_institute_id', $post->sub_institute_id)->whereIn('id', $targets->pluck('connector_id'))->get()->keyBy('id');
        $notReady = $targets->filter(function (SocialPostTarget $t) use ($connectors) {
            $c = $connectors->get($t->connector_id);

            return ! $c || ! $this->ready($c) || (string) $c->external_account_id !== (string) $t->external_account_id;
        });
        if ($notReady->isNotEmpty()) {
            throw new SocialPostRefused(422, 'account_not_ready', 'Publishing is not switched on, or has ended, for: '
                . $notReady->map(fn (SocialPostTarget $t) => SocialPlatforms::label((string) $t->platform) . ' ' . ($t->account_name ?: ''))->map('trim')->implode(', ')
                . '. An administrator turns it on (or renews it) on the Connectors screen, then try again.', ['accounts' => $notReady->pluck('connector_id')->values()->all()]);
        }
    }

    public function assertSeen(SocialPost $post, string $seen, bool $required): void
    {
        if ($seen === '') {
            if ($required) {
                throw new SocialPostRefused(422, 'hash_required', 'Open the post and read it before you approve it.');
            }

            return;
        }
        if (! hash_equals($post->contentHash(), $seen)) {
            throw new SocialPostRefused(409, 'content_changed', 'This post changed since you opened it. Read it again before approving.');
        }
    }

    public function noApproval(): array
    {
        return ['submitted_by' => null, 'submitted_at' => null, 'approved_by' => null, 'approved_at' => null, 'approved_hash' => null, 'scheduled_for' => null];
    }

    /** @return list<DataConnector> one per real account */
    public function connectors(int $tenant, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $found = DataConnector::where('sub_institute_id', $tenant)->whereIn('type', SocialPublishAccess::TYPES)->whereIn('id', $ids)->orderBy('id')->get();
        if ($found->count() !== count($ids) || $found->contains(fn (DataConnector $c) => ! $c->external_account_id)) {
            throw new SocialPostRefused(422, 'bad_account', 'Choose connected Facebook Page, Instagram, LinkedIn or YouTube accounts.');
        }

        return $found->unique(fn (DataConnector $c) => $c->type . ':' . $c->external_account_id)->values()->all();
    }

    public function setTargets(SocialPost $post, array $connectors): void
    {
        // Targets are all pending or failed here (see editable), so replacing them loses nothing that reached a platform.
        $post->targets()->delete();
        foreach ($connectors as $c) {
            SocialPostTarget::create([
                'sub_institute_id' => $post->sub_institute_id, 'post_id' => $post->id, 'connector_id' => $c->id, 'platform' => $c->type,
                'external_account_id' => $c->external_account_id, 'account_name' => $c->account_name ?: $c->name, 'status' => 'pending',
            ]);
        }
    }

    /** A time the person gave, as an instant in the application's zone; null when it is empty or not a time. */
    public function instant(mixed $value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->setTimezone(config('app.timezone'));
        }
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return Carbon::parse($value, config('app.timezone'))->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    public function futureTime(mixed $value): Carbon
    {
        $at = $this->instant($value);
        if ($at === null || $at->lte(now())) {
            throw new SocialPostRefused(422, 'bad_time', 'Choose a time in the future.');
        }

        return $at;
    }

    public function sameInstant(mixed $a, ?Carbon $b): bool
    {
        $a = $this->instant($a);

        return ($a === null && $b === null) || ($a !== null && $b !== null && $a->equalTo($b));
    }

    /** YouTube's two extra fields. A host that has not run the YouTube migration has no such columns: a post that does not use them is saved as before, one that does is refused clearly. */
    public function videoFields(array $data): array
    {
        $title = (string) ($data['title'] ?? '');
        $kids = (bool) ($data['made_for_kids'] ?? false);
        if (! ColumnExists::has('g2g_social_posts', 'title')) {
            if ($title !== '' || $kids) {
                throw new SocialPostRefused(503, 'not_migrated', 'The YouTube columns are not migrated yet.');
            }

            return [];
        }

        return ['title' => $title !== '' ? $title : null, 'made_for_kids' => $kids];
    }

    /** Whether this account can publish right now: granted, connected, for the account it reads, and not past its end date. */
    public function ready(DataConnector $c): bool
    {
        $expires = $this->instant($c->publish_expires_at);

        return $c->publish_status === 'granted' && $c->connection_status !== 'disconnected' && $c->external_account_id
            && (string) $c->publish_account_id === (string) $c->external_account_id && ($expires === null || $expires->isFuture());
    }
}
