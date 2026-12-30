<?php

namespace App\Http\Controllers\Api\Social;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Social\SocialMediaStore;
use App\Domain\Social\SocialPlatforms;
use App\Domain\Social\SocialPost;
use App\Domain\Social\SocialPostRefused;
use App\Domain\Social\SocialPostTarget;
use App\Domain\Social\SocialPostWriter;
use App\Domain\Social\SocialPublishAccess;
use App\Domain\Social\SocialPublisher;
use App\Domain\Social\SocialRemote;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Support\ColumnExists;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** Draft → Pending approval → Approved → Scheduled → Publishing → Published / Failed / Needs checking. */
class SocialPostController extends Controller
{
    use ResolvesApiIdentity;

    private const STATUSES = ['draft', 'pending_approval', 'approved', 'scheduled', 'publishing', 'published', 'failed', 'needs_check', 'removed'];

    /** A post that can still be planned, that is, one nobody has scheduled yet. */
    private const PLANNABLE = ['draft', 'pending_approval', 'approved'];

    private const MAX_CALENDAR_DAYS = 70;

    private const CALENDAR_LIMIT = 500;

    private const MAX_ACCOUNTS = 10;

    private const NO_MEDIA = [
        'media_path' => null, 'media_url' => null, 'media_mime' => null, 'media_hash' => null,
        'media_kind' => null, 'media_size' => null, 'media_width' => null, 'media_height' => null, 'media_duration_ms' => null,
    ];

    public function __construct(private readonly SocialPublisher $publisher, private readonly SocialMediaStore $media, private readonly SocialPostWriter $writer, private readonly SocialRemote $remote)
    {
    }

    public function accounts(Request $request): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $accounts = DataConnector::where('sub_institute_id', $tenant)->whereIn('type', SocialPublishAccess::TYPES)->orderBy('name')->get()
            ->map(fn (DataConnector $c) => [
                'id' => (int) $c->id, 'platform' => $c->type, 'name' => $c->name, 'account_name' => $c->account_name,
                'ready' => $this->ready($c), 'publish_status' => $c->publish_status, 'publish_error' => $c->publish_error,
                'publish_expires_at' => $this->instant($c->publish_expires_at)?->toIso8601String(),
                'needs_reconnect' => $this->needsReconnect($c),
                'capabilities' => SocialPlatforms::capabilities((string) $c->type),
            ])->values();

        return response()->json([
            'status' => 1, 'data' => $accounts, 'user_id' => $userId,
            // Only decides which buttons are shown; the routes refuse everyone else.
            'can_decide' => \App\Support\RoleKey::satisfies(\App\Support\RoleKey::forUserId($userId), ['admin']),
            'require_second_approver' => (bool) config('social_publishing.require_second_approver'),
            'limits' => [
                'max_image_mb' => (int) ceil((int) config('social_publishing.max_image_kb') / 1024),
                'max_video_mb' => (int) ceil((int) config('social_publishing.max_video_kb') / 1024),
                'max_accounts' => self::MAX_ACCOUNTS, 'max_chars' => SocialPlatforms::MAX_CHARS,
            ],
            'timezone' => (string) config('social_publishing.display_timezone'),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        [$tenant] = $this->identity($request);
        $status = (string) $request->query('status', '');
        $base = $this->filtered(SocialPost::query()->where('sub_institute_id', $tenant), $request, true);
        $counts = $this->counts(clone $base);
        $query = (clone $base)->with('targets')->when(in_array($status, self::STATUSES, true), fn (Builder $q) => $q->where('status', $status));
        $query = match ((string) $request->query('sort', 'newest')) {
            'oldest' => $query->orderBy('id'),
            'schedule' => $query->orderByRaw('(COALESCE(scheduled_for, planned_for) IS NULL) ASC')->orderByRaw('COALESCE(scheduled_for, planned_for) ASC')->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };
        $page = $query->paginate(min(100, max(1, (int) $request->query('per_page', 20))));
        $names = $this->names($page->getCollection()->flatMap(fn ($p) => [$p->created_by, $p->approved_by])->all());
        $withApproval = DB::table('g2g_social_post_events')->where('sub_institute_id', $tenant)->where('action', 'approved')
            ->whereIn('post_id', $page->getCollection()->pluck('id'))->pluck('post_id')->map(fn ($id) => (int) $id)->all();

        return response()->json(['status' => 1, 'data' => [
            'items' => $page->getCollection()->map(fn (SocialPost $p) => $this->present($p, $names, false, $withApproval))->values(),
            'total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'counts' => $counts,
        ]]);
    }

    /** The posts of a stretch of time, for the calendar: each sits at its scheduled time, else the time its author planned. */
    public function calendar(Request $request): JsonResponse
    {
        [$tenant] = $this->identity($request);
        $from = $this->instant($request->query('from'));
        $to = $this->instant($request->query('to'));
        if (! $from || ! $to || $to->lte($from)) {
            throw new SocialPostRefused(422, 'bad_range', 'Give the start and the end of the period to show.');
        }
        if ($from->diffInDays($to) > self::MAX_CALENDAR_DAYS) {
            throw new SocialPostRefused(422, 'range_too_long', 'Show at most ' . self::MAX_CALENDAR_DAYS . ' days at a time.');
        }
        $statuses = array_values(array_intersect($this->csv($request->query('statuses')), self::STATUSES));
        $base = $this->filtered(SocialPost::query()->where('sub_institute_id', $tenant), $request, false);

        $found = (clone $base)->with('targets')
            ->when($statuses !== [], fn (Builder $q) => $q->whereIn('status', $statuses))
            ->where(fn (Builder $w) => $w
                ->where(fn (Builder $s) => $s->whereNotNull('scheduled_for')->where('scheduled_for', '>=', $from->toDateTimeString())->where('scheduled_for', '<', $to->toDateTimeString()))
                ->orWhere(fn (Builder $p) => $p->whereNull('scheduled_for')->where('planned_for', '>=', $from->toDateTimeString())->where('planned_for', '<', $to->toDateTimeString())))
            ->orderByRaw('COALESCE(scheduled_for, planned_for) ASC')->orderBy('id')->limit(self::CALENDAR_LIMIT + 1)->get();
        $truncated = $found->count() > self::CALENDAR_LIMIT;
        $found = $found->take(self::CALENDAR_LIMIT)->values();
        $names = $this->names($found->flatMap(fn ($p) => [$p->created_by, $p->approved_by])->all());
        $unplanned = (clone $base)->whereIn('status', self::PLANNABLE)->whereNull('scheduled_for')->whereNull('planned_for')->count();

        return response()->json(['status' => 1, 'data' => [
            'items' => $found->map(function (SocialPost $post) use ($names) {
                $published = $post->status === 'published' ? $post->targets->pluck('published_at')->filter()->max() : null;
                [$at, $kind] = match (true) {
                    $published !== null => [$published, 'published'],
                    $post->scheduled_for !== null => [$post->scheduled_for, 'scheduled'],
                    default => [$post->planned_for, 'planned'],
                };

                return $this->present($post, $names) + ['at' => $at?->toIso8601String(), 'at_kind' => $kind];
            })->values(),
            'unplanned_count' => $unplanned, 'from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'truncated' => $truncated,
        ]]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        [$tenant] = $this->identity($request);

        return $this->respond($this->find($tenant, $id), true);
    }

    public function store(Request $request): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $data = $this->validated($request);
        $connectors = $this->connectors($tenant, $data['connector_ids']);
        $media = $this->newMedia($request, $tenant);

        // The write itself (the post, its accounts, its first history row) is SocialPostWriter's, shared with the social agent.
        $post = $this->writer->createDraft($tenant, $userId, $data + ['media' => $media], $connectors);

        return $this->respond($post, true, 201);
    }

    /** Any change to the words, the link, the file or the accounts of an approved or scheduled post sends it back to draft (its old time stays as the planned time). */
    public function update(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $data = $this->validated($request);
        $connectors = $this->connectors($tenant, $data['connector_ids']);
        $this->editable($this->find($tenant, $id));
        $media = $this->newMedia($request, $tenant);
        if ($media === [] && ($request->boolean('remove_media') || $request->boolean('remove_image'))) {
            $media = self::NO_MEDIA;
        }
        // false = the wanted date was not sent, so it is left alone; null = it was sent empty, so it is cleared.
        $planned = $request->has('planned_for') ? $this->instant($data['planned_for'] ?? null) : false;

        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($data, $connectors, $media, $userId, $planned) {
            $this->editable($post);
            $current = $post->targets()->get()->map(fn (SocialPostTarget $t) => $t->platform . ':' . $t->external_account_id)->sort()->values()->all();
            $chosen = collect($connectors)->map(fn (DataConnector $c) => $c->type . ':' . $c->external_account_id)->sort()->values()->all();
            $post->fill($media + $this->videoFields($data) + ['message' => $data['message'], 'link_url' => $data['link_url'] ?? null]);
            if (! $post->isDirty(['message', 'link_url', 'media_hash', 'title', 'made_for_kids']) && $current === $chosen) {
                // Nothing the approval covers changed: a no-op save must not withdraw an approval or reset a result. The wanted date alone never touches an approval.
                if ($planned !== false && ! $this->sameInstant($post->planned_for, $planned)) {
                    $post->forceFill(['planned_for' => $planned])->save();
                    $post->record('planned', $userId, $planned?->toIso8601String() ?? 'cleared');
                }

                return;
            }
            $post->save();
            $this->setTargets($post, $connectors);
            $wasApproved = $post->approved_by !== null;
            $keep = $planned !== false ? $planned : ($post->scheduled_for ?? $post->planned_for);
            $post->forceFill(['status' => 'draft', 'planned_for' => $keep] + $this->noApproval())->save();
            $post->record('edited', $userId, $wasApproved ? 'Edited after approval: it needs approval again.' : null);
        });

        return $this->respond($post, true);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        [$tenant] = $this->identity($request);
        $this->locked($tenant, $id, function (SocialPost $post) {
            $this->editable($post);
            // The record of who approved and what went wrong is kept for good.
            if (DB::table('g2g_social_post_events')->where('post_id', $post->id)->where('action', 'approved')->exists()) {
                throw new SocialPostRefused(409, 'has_history', 'This post was approved at some point, so it is kept for the record.');
            }
            DB::table('g2g_social_post_events')->where('post_id', $post->id)->delete();
            $post->targets()->delete();
            $post->delete();
        });

        return response()->json(['status' => 1, 'message' => 'Post deleted.']);
    }

    /** Moves the date its author wants a post out on; it does not touch approval and never schedules anything. */
    public function plan(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $v = Validator::make($request->only('planned_for'), ['planned_for' => 'nullable|date']);
        if ($v->fails()) {
            throw new SocialPostRefused(422, 'bad_time', 'Choose a valid date and time.');
        }
        $planned = $this->instant($request->input('planned_for'));
        $post = $this->writer->plan($this->find($tenant, $id), $planned, $userId);

        return $this->respond($post, true);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $post = $this->writer->submit($this->find($tenant, $id), $userId);

        return $this->respond($post, true);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($request, $userId) {
            $this->expect($post, ['pending_approval'], 'Only a post waiting for approval can be approved.');
            $this->assertNotOwnPost($post, $userId);
            // The approver confirms the content they were shown; a change made meanwhile refuses the approval.
            if (! hash_equals($post->contentHash(), (string) $request->input('content_hash'))) {
                throw new SocialPostRefused(409, 'content_changed', 'This post changed since you opened it. Read it again before approving.');
            }
            $post->forceFill(['status' => 'approved', 'approved_by' => $userId, 'approved_at' => now(), 'approved_hash' => $post->contentHash()])->save();
            $post->record('approved', $userId);
        });

        return $this->respond($post, true);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $note = trim((string) $request->input('note'));
        if (mb_strlen($note) < 3) {
            throw new SocialPostRefused(422, 'note_required', 'Say why the post is rejected.');
        }
        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($userId, $note) {
            $this->expect($post, ['pending_approval'], 'Only a post waiting for approval can be rejected.');
            $post->forceFill(['status' => 'draft', 'decision_note' => mb_substr($note, 0, 500)])->save();
            $post->record('rejected', $userId, $note);
        });

        return $this->respond($post, true);
    }

    public function schedule(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $at = $this->futureTime($request->input('scheduled_for'));
        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($userId, $at) {
            $this->expect($post, ['approved', 'scheduled'], 'Only an approved post can be scheduled.');
            $this->assertStillApproved($post);
            $this->assertAccountsReady($post);
            $post->forceFill(['status' => 'scheduled', 'scheduled_for' => $at])->save();
            $post->record('scheduled', $userId, $at->toIso8601String());
        });

        return $this->respond($post, true);
    }

    public function unschedule(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($userId) {
            $this->expect($post, ['scheduled'], 'Only a scheduled post can be unscheduled.');
            $post->forceFill(['status' => 'approved', 'planned_for' => $post->scheduled_for ?? $post->planned_for, 'scheduled_for' => null])->save();
            $post->record('unscheduled', $userId);
        });

        return $this->respond($post, true);
    }

    public function publishNow(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($userId) {
            $this->expect($post, ['approved', 'scheduled'], 'Only an approved post can be published.');
            $this->assertStillApproved($post);
            $this->assertAccountsReady($post);
            $post->forceFill(['status' => 'scheduled', 'scheduled_for' => now()])->save();
            $post->record('publish_now', $userId);
        });

        return $this->publishAndRespond($post, $userId);
    }

    /**
     * An administrator's one step: submit + approve + schedule (or publish now) for a post that is a draft, waiting, approved or scheduled. It takes exactly the steps the separate
     * calls take, checks the same things and writes the same history; it only saves the person the clicks.
     */
    public function release(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $when = $request->input('when');
        $at = $when === 'now' ? null : $this->futureTime($when);   // a bad time is refused before the post is looked up, as before
        // The steps themselves (submit, approve, schedule or publish now, one locked transaction, the same checks and history) are SocialPostWriter::release.
        $post = $this->writer->release(
            $this->find($tenant, $id), $userId, $at ?? 'now', trim((string) $request->input('content_hash')), $request->boolean('strict_hash')
        );

        return $this->respond($post, true);
    }

    /** The one-step call of the first YouTube release, kept so nothing that uses it breaks: it is `release` with the approver's hash always required and `scheduled_for` empty meaning now. */
    public function approveSchedule(Request $request, int $id): JsonResponse
    {
        $request->merge(['when' => $request->filled('scheduled_for') ? $request->input('scheduled_for') : 'now', 'strict_hash' => true]);

        return $this->release($request, $id);
    }

    /** A new draft with the same words, link, file and accounts (the accounts that are still connected). */
    public function duplicate(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $original = $this->find($tenant, $id);
        $connectors = DataConnector::where('sub_institute_id', $tenant)->whereIn('type', SocialPublishAccess::TYPES)
            ->whereIn('id', $original->targets()->pluck('connector_id'))->whereNotNull('external_account_id')->orderBy('id')->get()
            ->unique(fn (DataConnector $c) => $c->type . ':' . $c->external_account_id)->values()->all();

        $post = DB::transaction(function () use ($original, $tenant, $userId, $connectors) {
            $copy = SocialPost::create([
                'sub_institute_id' => $tenant, 'message' => $original->message, 'link_url' => $original->link_url, 'status' => 'draft', 'created_by' => $userId,
                'media_path' => $original->media_path, 'media_url' => $original->media_url, 'media_mime' => $original->media_mime, 'media_hash' => $original->media_hash,
                'media_kind' => $original->media_kind, 'media_size' => $original->media_size, 'media_width' => $original->media_width,
                'media_height' => $original->media_height, 'media_duration_ms' => $original->media_duration_ms,
            ]);
            $this->setTargets($copy, $connectors);
            $copy->record('created', $userId);
            $copy->record('duplicated', $userId, "Copied from post #{$original->id}.");

            return $copy;
        });

        return $this->respond($post, true, 201);
    }

    /** Only a FAILED target: the platform certainly did not post it. */
    public function retry(Request $request, int $id, int $targetId): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($targetId, $userId) {
            $target = $this->target($post, $targetId, 'failed', 'Only a failed account can be retried.');
            $this->assertStillApproved($post);
            $this->assertAccountsReady($post, $target);
            $this->requeue($post, $target);
            $post->record('retry', $userId, null, $target->id);
        });

        return $this->publishAndRespond($post, $userId);
    }

    /** A person looked at the account and says what they saw, for a target whose outcome is unknown. */
    public function resolve(Request $request, int $id, int $targetId): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $result = (string) $request->input('result');
        $link = trim((string) $request->input('permalink'));
        if (! in_array($result, ['published', 'not_published'], true)) {
            throw new SocialPostRefused(422, 'bad_result', 'Say whether the post is on the account.');
        }
        if ($result === 'published' && ! preg_match('#^https://([a-z0-9-]+\.)*(facebook\.com|instagram\.com|fb\.watch|linkedin\.com|lnkd\.in|youtube\.com|youtu\.be)/#i', $link)) {
            throw new SocialPostRefused(422, 'link_required', 'Paste the link of the post from Facebook, Instagram, LinkedIn or YouTube.');
        }
        if ($result === 'not_published' && ! $request->boolean('confirm')) {
            throw new SocialPostRefused(409, 'confirmation_required', 'If the post is in fact on the account, this will post it a second time. Confirm that you have checked.');
        }
        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($targetId, $userId, $result, $link) {
            $target = $this->target($post, $targetId, 'needs_check', 'This account is not waiting to be checked.');
            if ($result === 'published') {
                $target->forceFill(['status' => 'published', 'permalink' => mb_substr($link, 0, 1000), 'published_at' => $target->publish_started_at ?? now(), 'error' => null, 'error_code' => null])->save();
                $post->record('confirmed_published', $userId, $link, $target->id);
            } else {
                // Left as failed: posting it again takes the separate Retry action.
                $target->forceFill(['status' => 'failed', 'publish_started_at' => null, 'container_id' => null, 'error' => 'Checked: it was not posted.', 'error_code' => 'other'] + $this->noUpload($target))->save();
                $post->record('confirmed_not_published', $userId, null, $target->id);
            }
        });
        $this->publisher->refreshStatus($post->id);

        return $this->respond($post->fresh(), true);
    }

    /** Deletes the post from ONE account of it, on the network itself (an administrator; the person has confirmed it cannot be undone). */
    public function removeTarget(Request $request, int $id, int $targetId): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $post = $this->remote->remove($tenant, $id, $targetId, $userId, $request->boolean('confirm'));

        return response()->json(['status' => 1, 'data' => $this->shape($post, true), 'message' => 'Deleted from the account.']);
    }

    /** Changes the words of a post that is already on its networks. One text for the post; the answer says what each account did. */
    public function editPublished(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $done = $this->remote->edit($tenant, $id, (string) $request->input('message', ''), $userId);

        return response()->json(['status' => 1, 'data' => $this->shape($done['post'], true), 'results' => $done['results'], 'message' => $done['message']]);
    }

    // ── helpers ──

    /** @return array{0: int, 1: int} organisation, user: always from the token */
    private function identity(Request $request): array
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            abort($identity);
        }
        if (! Schema::hasTable('g2g_social_posts')) {
            throw new SocialPostRefused(503, 'not_migrated', 'Social publishing database tables are not migrated yet.');
        }

        return [(int) $identity['sub_institute_id'], (int) $identity['user_id']];
    }

    private function find(int $tenant, int $id): SocialPost
    {
        return SocialPost::where('sub_institute_id', $tenant)->find($id) ?? throw new SocialPostRefused(404, 'not_found', 'Post not found.');
    }

    // The rules below live once, in SocialPostWriter (shared with the social agent); these are only the controller's short names for them.

    /** Runs a change while holding the post row, so it cannot race the publisher or a second click. */
    private function locked(int $tenant, int $id, callable $change): SocialPost
    {
        return $this->writer->locked($tenant, $id, $change);
    }

    private function expect(SocialPost $post, array $statuses, string $message): void
    {
        $this->writer->expect($post, $statuses, $message);
    }

    private function editable(SocialPost $post): void
    {
        $this->writer->editable($post);
    }

    private function assertStillApproved(SocialPost $post): void
    {
        $this->writer->assertStillApproved($post);
    }

    /** When a second approver is required, nobody approves what they wrote or edited themselves. */
    private function assertNotOwnPost(SocialPost $post, int $userId): void
    {
        $this->writer->assertNotOwnPost($post, $userId);
    }

    /** Every chosen account (or just the one) must be able to publish right now. */
    private function assertAccountsReady(SocialPost $post, ?SocialPostTarget $only = null): void
    {
        $this->writer->assertAccountsReady($post, $only);
    }

    private function noApproval(): array
    {
        return $this->writer->noApproval();
    }

    private function target(SocialPost $post, int $targetId, string $status, string $message): SocialPostTarget
    {
        $target = $post->targets()->whereKey($targetId)->first() ?? throw new SocialPostRefused(404, 'not_found', 'Account not found on this post.');
        if ($target->status !== $status) {
            throw new SocialPostRefused(409, 'wrong_status', $message);
        }

        return $target;
    }

    private function requeue(SocialPost $post, SocialPostTarget $target): void
    {
        $target->forceFill(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => null, 'publish_started_at' => null, 'container_id' => null, 'error' => null, 'error_code' => null] + $this->noUpload($target))->save();
        $post->forceFill(['status' => 'publishing', 'scheduled_for' => $post->scheduled_for ?? now()])->save();
    }

    private function publishAndRespond(SocialPost $post, int $userId): JsonResponse
    {
        // A video goes out by the server's clock (every minute), never inside the request; images and text go out here. SocialPostWriter::sendNow holds that rule.
        return $this->respond($this->writer->sendNow($post, $userId), true);
    }

    private function validated(Request $request): array
    {
        // A browser sends every line break of a form field as two characters (CR LF). The length rule counts what a person sees, one character per line break, so the break is
        // normalised BEFORE it is counted (the screens count it the same way).
        $input = $request->all();
        if (isset($input['message']) && is_string($input['message'])) {
            $input['message'] = str_replace(["\r\n", "\r"], "\n", $input['message']);
        }
        $v = Validator::make($input, [
            'message' => 'required|string|max:' . SocialPlatforms::MAX_CHARS,
            'link_url' => 'nullable|url:http,https|max:2000',
            'connector_ids' => 'nullable|array|max:' . self::MAX_ACCOUNTS,
            'connector_ids.*' => 'integer',
            'image' => 'nullable|file',
            'video' => 'nullable|file',
            'planned_for' => 'nullable|date',
            'title' => 'nullable|string|max:100|not_regex:/[<>]/',
            'made_for_kids' => 'nullable|boolean',
        ]);
        if ($v->fails()) {
            throw new SocialPostRefused(422, 'invalid', $v->errors()->first());
        }
        $data = $v->validated();
        $data['title'] = trim((string) ($data['title'] ?? ''));
        $data['connector_ids'] = $data['connector_ids'] ?? [];
        $data['message'] = trim(str_replace("\r\n", "\n", $data['message']));

        return $data;
    }

    /** The new file of the request (image or video), stored; [] when none came. */
    private function newMedia(Request $request, int $tenant): array
    {
        if ($request->hasFile('image') && $request->hasFile('video')) {
            throw new SocialPostRefused(422, 'one_file', 'Choose either an image or a video, not both.');
        }
        $file = $request->file('image') ?? $request->file('video');

        return $file ? $this->media->store($file, $tenant) : [];
    }

    /** @return list<DataConnector> one per real account */
    private function connectors(int $tenant, array $ids): array
    {
        return $this->writer->connectors($tenant, $ids);
    }

    private function setTargets(SocialPost $post, array $connectors): void
    {
        $this->writer->setTargets($post, $connectors);
    }

    /** The filters the list and the calendar share: platform, account, and (list only) words and a time range. */
    private function filtered(Builder $query, Request $request, bool $textAndRange): Builder
    {
        $platforms = array_values(array_filter($this->csv($request->query('platforms')), fn (string $p) => SocialPlatforms::known($p)));
        $accounts = array_values(array_filter(array_map('intval', $this->csv($request->query('connector_ids')))));
        $query->when($platforms !== [], fn (Builder $q) => $q->whereHas('targets', fn ($t) => $t->whereIn('platform', $platforms)))
            ->when($accounts !== [], fn (Builder $q) => $q->whereHas('targets', fn ($t) => $t->whereIn('connector_id', $accounts)));
        if (! $textAndRange) {
            return $query;
        }
        $text = trim((string) $request->query('q', ''));
        $from = $this->dayEdge($request->query('from'), 'startOfDay');
        $to = $this->dayEdge($request->query('to'), 'endOfDay');

        return $query
            ->when($text !== '', fn (Builder $q) => $q->whereRaw("message LIKE ? ESCAPE '!'", ['%' . strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%']))
            ->when($from !== null, fn (Builder $q) => $q->whereRaw('COALESCE(scheduled_for, planned_for, created_at) >= ?', [$from->toDateTimeString()]))
            ->when($to !== null, fn (Builder $q) => $q->whereRaw('COALESCE(scheduled_for, planned_for, created_at) < ?', [$to->toDateTimeString()]));
    }

    /** @return array<string, int> how many posts each status holds under the current filters (the status filter itself is ignored), plus `all` */
    private function counts(Builder $query): array
    {
        $rows = $query->reorder()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $counts = [];
        foreach (self::STATUSES as $status) {
            $counts[$status] = (int) ($rows[$status] ?? 0);
        }

        return ['all' => array_sum($counts)] + $counts;
    }

    /** @return list<string> */
    private function csv(mixed $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $value)), fn (string $v) => $v !== ''));
    }

    /** A date on its own (2027-01-12) means the start or the end of that day; a full time is taken as it is. */
    private function dayEdge(mixed $value, string $edge): ?Carbon
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) === 1) {
            return Carbon::parse(trim($value), config('app.timezone'))->{$edge}();
        }

        return $this->instant($value);
    }

    /** A time the person gave, as an instant in the application's zone; null when it is empty or not a time. */
    private function instant(mixed $value): ?Carbon
    {
        return $this->writer->instant($value);
    }

    private function futureTime(mixed $value): Carbon
    {
        return $this->writer->futureTime($value);
    }

    private function sameInstant(mixed $a, ?Carbon $b): bool
    {
        return $this->writer->sameInstant($a, $b);
    }

    /** YouTube's two extra fields (see SocialPostWriter::videoFields). */
    private function videoFields(array $data): array
    {
        return $this->writer->videoFields($data);
    }

    /** A YouTube target that is reset forgets the upload session it had: the next send starts a new one (nothing of the old one reached the channel, or a person said so). */
    private function noUpload(SocialPostTarget $target): array
    {
        return $target->platform === 'youtube' && ColumnExists::has('g2g_social_post_targets', 'upload_url') ? ['upload_url' => null] : [];
    }

    private function ready(DataConnector $c): bool
    {
        return $this->writer->ready($c);
    }

    /** Publishing was switched on once and now needs an administrator again: it ended, was refused, the account was disconnected or changed, or it ends within days. */
    private function needsReconnect(DataConnector $c): bool
    {
        if ($c->publish_status === null) {
            return false;   // never switched on: that is a first-time "Enable publishing", not a renewal
        }
        $expires = $this->instant($c->publish_expires_at);

        return in_array($c->publish_status, ['expired', 'refused'], true)
            || $c->connection_status === 'disconnected'
            || (string) $c->publish_account_id !== (string) $c->external_account_id
            || ($expires !== null && $expires->lte(now()->addDays(max(1, (int) config('social_publishing.token_warn_days')))));
    }

    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }

        return DB::table('tbluser')->whereIn('id', $ids)->get()->mapWithKeys(function ($u) {
            $name = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? ''));

            return [(int) $u->id => $name !== '' ? $name : (string) ($u->user_name ?? "User {$u->id}")];
        })->all();
    }

    private function respond(SocialPost $post, bool $withEvents, int $status = 200): JsonResponse
    {
        return response()->json(['status' => 1, 'data' => $this->shape($post, $withEvents)], $status);
    }

    /** The post as the screens read it (what `show` answers), for the social agent's accept call: one shape, one place. */
    public function shapeFor(SocialPost $post): array
    {
        return $this->shape($post, true);
    }

    private function shape(SocialPost $post, bool $withEvents): array
    {
        $post->load('targets');
        $events = $withEvents
            ? DB::table('g2g_social_post_events')->where('sub_institute_id', $post->sub_institute_id)->where('post_id', $post->id)->orderBy('id')->get()
            : collect();
        $names = $this->names($events->pluck('user_id')->merge([$post->created_by, $post->approved_by])->all());

        return $this->present($post, $names, true) + [
            'events' => $events->map(fn ($e) => [
                'action' => $e->action, 'detail' => $e->detail, 'by' => $e->user_id ? ($names[(int) $e->user_id] ?? null) : null,
                'at' => Carbon::parse($e->created_at, config('app.timezone'))->toIso8601String(), 'target_id' => $e->target_id ? (int) $e->target_id : null,
            ])->values(),
        ];
    }

    /**
     * @param  bool  $full  the post as opened: its approval hash and whether it may be deleted are worked out (one query each)
     * @param  list<int>|null  $withApproval  for a list: the ids of the posts that were ever approved, so `deletable` costs no query per post
     */
    private function present(SocialPost $post, array $names, bool $full = false, ?array $withApproval = null): array
    {
        $kind = $post->mediaKind();
        $approvedAtSomePoint = $full
            ? DB::table('g2g_social_post_events')->where('post_id', $post->id)->where('action', 'approved')->exists()
            : ($withApproval === null ? null : in_array((int) $post->id, $withApproval, true));

        return [
            'id' => (int) $post->id, 'message' => $post->message, 'link_url' => $post->link_url, 'title' => $post->title, 'made_for_kids' => (bool) $post->made_for_kids,
            'image_url' => $kind === 'image' ? $post->media_url : null,
            'media' => $kind === null ? null : [
                'kind' => $kind, 'url' => $post->media_url, 'mime' => $post->media_mime, 'size' => $post->media_size,
                'width' => $post->media_width, 'height' => $post->media_height, 'duration_ms' => $post->media_duration_ms,
            ],
            'status' => $post->status, 'content_hash' => $full ? $post->contentHash() : null, 'decision_note' => $post->decision_note,
            'created_by' => (int) $post->created_by, 'created_by_name' => $names[(int) $post->created_by] ?? null,
            'approved_by_name' => $post->approved_by ? ($names[(int) $post->approved_by] ?? null) : null,
            'approved_at' => $post->approved_at?->toIso8601String(),
            'deletable' => $approvedAtSomePoint === null ? null : ! $approvedAtSomePoint,
            'scheduled_for' => $post->scheduled_for?->toIso8601String(), 'planned_for' => $post->planned_for?->toIso8601String(),
            'created_at' => $post->created_at?->toIso8601String(), 'updated_at' => $post->updated_at?->toIso8601String(),
            'locked' => $post->status === 'publishing' || $post->targets->contains(fn (SocialPostTarget $t) => in_array($t->status, ['publishing', 'published', 'needs_check', 'removed'], true) || ($t->status === 'pending' && $t->publish_started_at !== null)),
            'targets' => $post->targets->map(fn (SocialPostTarget $t) => [
                'id' => (int) $t->id, 'connector_id' => (int) $t->connector_id, 'platform' => $t->platform, 'account_name' => $t->account_name,
                'status' => $t->status, 'permalink' => $t->permalink, 'published_at' => $t->published_at?->toIso8601String(), 'error' => $t->error,
                'error_code' => $t->error_code, 'attempts' => (int) $t->attempts, 'next_attempt_at' => $t->next_attempt_at?->toIso8601String(),
                'remote' => $this->remote->capability($t),
            ])->values(),
        ];
    }
}
