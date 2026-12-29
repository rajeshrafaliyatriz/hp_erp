<?php

namespace App\Http\Controllers\Api\Social;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Social\MetaPublisher;
use App\Domain\Social\SocialPost;
use App\Domain\Social\SocialPostRefused;
use App\Domain\Social\SocialPostTarget;
use App\Domain\Social\SocialPublishAccess;
use App\Domain\Social\SocialPublisher;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Support\ColumnExists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Draft → Pending approval → Approved → Scheduled → Publishing → Published / Failed / Needs checking. */
class SocialPostController extends Controller
{
    use ResolvesApiIdentity;

    private const STATUSES = ['draft', 'pending_approval', 'approved', 'scheduled', 'publishing', 'published', 'failed', 'needs_check'];

    public function __construct(private readonly SocialPublisher $publisher, private readonly MetaPublisher $meta)
    {
    }

    public function accounts(Request $request): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $accounts = DataConnector::where('sub_institute_id', $tenant)->whereIn('type', SocialPublishAccess::TYPES)->orderBy('name')->get()
            ->map(fn (DataConnector $c) => [
                'id' => (int) $c->id, 'platform' => $c->type, 'name' => $c->name, 'account_name' => $c->account_name,
                'ready' => $this->ready($c), 'publish_status' => $c->publish_status, 'publish_error' => $c->publish_error,
            ])->values();

        return response()->json([
            'status' => 1, 'data' => $accounts, 'user_id' => $userId,
            // Only decides which buttons are shown; the routes refuse everyone else.
            'can_decide' => \App\Support\RoleKey::satisfies(\App\Support\RoleKey::forUserId($userId), ['admin']),
            'require_second_approver' => (bool) config('social_publishing.require_second_approver'),
            'max_video_mb' => (int) config('social_publishing.max_video_mb'),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        [$tenant] = $this->identity($request);
        $status = (string) $request->query('status', '');
        $v = Validator::make($request->query(), ['from' => 'nullable|date', 'to' => 'nullable|date']);
        if ($v->fails()) {
            throw new SocialPostRefused(422, 'invalid', $v->errors()->first());
        }
        // A date without a time covers the whole day.
        $bound = function (string $key, string $edge) use ($request): ?Carbon {
            $value = trim((string) $request->query($key, ''));
            if ($value === '') {
                return null;
            }
            $at = Carbon::parse($value)->setTimezone(config('app.timezone'));

            return strlen($value) === 10 ? Carbon::parse($value, config('app.timezone'))->{$edge}() : $at;
        };
        $from = $bound('from', 'startOfDay');
        $to = $bound('to', 'endOfDay');
        $page = SocialPost::with('targets')->where('sub_institute_id', $tenant)
            ->when(in_array($status, self::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($from, fn ($q) => $q->whereRaw('COALESCE(scheduled_for, created_at) >= ?', [$from->toDateTimeString()]))
            ->when($to, fn ($q) => $q->whereRaw('COALESCE(scheduled_for, created_at) <= ?', [$to->toDateTimeString()]))
            ->orderByDesc('id')->paginate(min(100, max(1, (int) $request->query('per_page', 20))));
        $names = $this->names($page->getCollection()->flatMap(fn ($p) => [$p->created_by, $p->approved_by])->all());

        return response()->json(['status' => 1, 'data' => [
            'items' => $page->getCollection()->map(fn (SocialPost $p) => $this->present($p, $names))->values(),
            'total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(),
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
        $media = $this->storeMedia($request, $tenant);

        $post = DB::transaction(function () use ($tenant, $userId, $data, $connectors, $media) {
            $post = SocialPost::create($media + $this->videoFields($data) + [
                'sub_institute_id' => $tenant, 'message' => $data['message'], 'link_url' => $data['link_url'] ?? null, 'status' => 'draft', 'created_by' => $userId,
            ]);
            $this->setTargets($post, $connectors);
            $post->record('created', $userId);

            return $post;
        });

        return $this->respond($post, true, 201);
    }

    /** Any change to an approved or scheduled post sends it back to draft. */
    public function update(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $data = $this->validated($request);
        $connectors = $this->connectors($tenant, $data['connector_ids']);
        $this->editable($this->find($tenant, $id));
        $media = $this->storeMedia($request, $tenant);
        if ($media === [] && $request->boolean('remove_image')) {
            $media = ['media_path' => null, 'media_url' => null, 'media_mime' => null, 'media_hash' => null];
        }

        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($data, $connectors, $media, $userId) {
            $this->editable($post);
            $current = $post->targets()->get()->map(fn (SocialPostTarget $t) => $t->platform . ':' . $t->external_account_id)->sort()->values()->all();
            $chosen = collect($connectors)->map(fn (DataConnector $c) => $c->type . ':' . $c->external_account_id)->sort()->values()->all();
            $post->fill($media + $this->videoFields($data) + ['message' => $data['message'], 'link_url' => $data['link_url'] ?? null]);
            if (! $post->isDirty(['message', 'link_url', 'media_hash', 'title', 'made_for_kids']) && $current === $chosen) {
                return;   // nothing changed: a no-op save must not withdraw an approval or reset a result
            }
            $post->save();
            $this->setTargets($post, $connectors);
            $wasApproved = $post->approved_by !== null;
            $post->forceFill(['status' => 'draft'] + $this->noApproval())->save();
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

    public function submit(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($userId) {
            $this->expect($post, ['draft'], 'Only a draft can be submitted for approval.');
            $this->assertSubmittable($post);
            $this->markSubmitted($post, $userId);
        });

        return $this->respond($post, true);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($request, $userId) {
            $this->expect($post, ['pending_approval'], 'Only a post waiting for approval can be approved.');
            $this->markApproved($post, $userId, (string) $request->input('content_hash'));
        });

        return $this->respond($post, true);
    }

    /** Submit (if still a draft), approve and schedule (or publish now) in one step, with every check and event of the separate steps. */
    public function approveSchedule(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $at = null;
        if ($request->filled('scheduled_for')) {
            $v = Validator::make($request->all(), ['scheduled_for' => 'date']);
            $at = $v->fails() ? null : Carbon::parse((string) $request->input('scheduled_for'))->setTimezone(config('app.timezone'));
            if ($at === null || $at->lte(now())) {
                throw new SocialPostRefused(422, 'bad_time', 'Choose a time in the future.');
            }
        }
        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($request, $userId, $at) {
            $this->expect($post, ['draft', 'pending_approval'], 'Only a draft or a post waiting for approval can be approved.');
            if ($post->status === 'draft') {
                $this->assertSubmittable($post);
                $this->markSubmitted($post, $userId);
            }
            $this->markApproved($post, $userId, (string) $request->input('content_hash'));
            $post->forceFill(['status' => 'scheduled', 'scheduled_for' => $at ?? now()])->save();
            $at ? $post->record('scheduled', $userId, $at->toIso8601String()) : $post->record('publish_now', $userId);
        });

        return $at ? $this->respond($post, true) : $this->publishAndRespond($post, $userId);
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
        $v = Validator::make($request->all(), ['scheduled_for' => 'required|date']);
        $at = $v->fails() ? null : Carbon::parse((string) $request->input('scheduled_for'))->setTimezone(config('app.timezone'));
        if ($at === null || $at->lte(now())) {
            throw new SocialPostRefused(422, 'bad_time', 'Choose a time in the future.');
        }
        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($userId, $at) {
            $this->expect($post, ['approved', 'scheduled'], 'Only an approved post can be scheduled.');
            $this->assertStillApproved($post);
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
            $post->forceFill(['status' => 'approved', 'scheduled_for' => null])->save();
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
            $post->forceFill(['status' => 'scheduled', 'scheduled_for' => now()])->save();
            $post->record('publish_now', $userId);
        });

        return $this->publishAndRespond($post, $userId);
    }

    /** Only a FAILED target: Meta certainly did not post it. */
    public function retry(Request $request, int $id, int $targetId): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($targetId, $userId) {
            $target = $this->target($post, $targetId, 'failed', 'Only a failed account can be retried.');
            $this->assertStillApproved($post);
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
        if ($result === 'published' && ! preg_match('#^https://([a-z0-9-]+\.)*(facebook\.com|instagram\.com|fb\.watch|linkedin\.com|youtube\.com|youtu\.be)/#i', $link)) {
            throw new SocialPostRefused(422, 'link_required', 'Paste the link of the post from Facebook, Instagram, LinkedIn or YouTube.');
        }
        if ($result === 'not_published' && ! $request->boolean('confirm')) {
            throw new SocialPostRefused(409, 'confirmation_required', 'If the post is in fact on the account, this will post it a second time. Confirm that you have checked.');
        }
        $post = $this->locked($tenant, $id, function (SocialPost $post) use ($targetId, $userId, $result, $link) {
            $target = $this->target($post, $targetId, 'needs_check', 'This account is not waiting to be checked.');
            if ($result === 'published') {
                $target->forceFill(['status' => 'published', 'permalink' => mb_substr($link, 0, 1000), 'published_at' => $target->publish_started_at ?? now(), 'error' => null])->save();
                $post->record('confirmed_published', $userId, $link, $target->id);
            } else {
                // Left as failed: posting it again takes the separate Retry action.
                $target->forceFill(['status' => 'failed', 'publish_started_at' => null, 'container_id' => null, 'error' => 'Checked: it was not posted.'] + $this->noUpload($target))->save();
                $post->record('confirmed_not_published', $userId, null, $target->id);
            }
        });
        $this->publisher->refreshStatus($post->id);

        return $this->respond($post->fresh(), true);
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

    /** Runs a change while holding the post row, so it cannot race the publisher or a second click. */
    private function locked(int $tenant, int $id, callable $change): SocialPost
    {
        return DB::transaction(function () use ($tenant, $id, $change) {
            $post = SocialPost::where('sub_institute_id', $tenant)->lockForUpdate()->find($id)
                ?? throw new SocialPostRefused(404, 'not_found', 'Post not found.');
            $change($post);

            return $post;
        });
    }

    private function expect(SocialPost $post, array $statuses, string $message): void
    {
        if (! in_array($post->status, $statuses, true)) {
            throw new SocialPostRefused(409, 'wrong_status', $message);
        }
    }

    private function editable(SocialPost $post): void
    {
        // A waiting target that has started is a half-sent upload: changing the post would upload the video a second time.
        if ($post->status === 'publishing' || $post->targets()->where(fn ($q) => $q->whereIn('status', ['publishing', 'published', 'needs_check'])
            ->orWhereNotNull('publish_started_at'))->exists()) {
            throw new SocialPostRefused(409, 'locked', 'A post that is being published, or has reached an account, cannot be changed or deleted.');
        }
    }

    private function assertStillApproved(SocialPost $post): void
    {
        if (! $post->approved_hash || ! hash_equals($post->approved_hash, $post->contentHash())) {
            throw new SocialPostRefused(409, 'content_changed', 'The content differs from what was approved. Submit it for approval again.');
        }
    }

    private function assertSubmittable(SocialPost $post): void
    {
        $platforms = $post->targets()->pluck('platform')->all();
        if ($platforms === []) {
            throw new SocialPostRefused(422, 'no_account', 'Choose at least one account.');
        }
        if ($post->isVideo() && array_diff($platforms, ['youtube']) !== []) {
            throw new SocialPostRefused(422, 'video_youtube_only', 'A video can be posted to YouTube only.');
        }
        if (in_array('youtube', $platforms, true)) {
            if (! $post->isVideo()) {
                throw new SocialPostRefused(422, 'youtube_needs_video', 'YouTube needs a video.');
            }
            if ((string) $post->title === '') {
                throw new SocialPostRefused(422, 'title_required', 'YouTube needs a title.');
            }
            if (preg_match('/[<>]/', $this->publisher->platform('youtube')->caption($post, 'youtube'))) {
                throw new SocialPostRefused(422, 'bad_characters', 'YouTube does not accept < or > in the description.');
            }
        }
        if (in_array('instagram_business', $platforms, true) && $post->media_mime !== 'image/jpeg') {
            throw new SocialPostRefused(422, 'instagram_needs_jpeg', 'Instagram needs a JPEG image.');
        }
        if (in_array('instagram_business', $platforms, true) && mb_strlen($this->meta->caption($post, 'instagram_business')) > 2200) {
            throw new SocialPostRefused(422, 'caption_too_long', 'With the link added, the text is over Instagram\'s 2,200 characters. Shorten it.');
        }
        if (in_array('linkedin', $platforms, true) && mb_strlen($this->publisher->platform('linkedin')->caption($post, 'linkedin')) > 3000) {
            throw new SocialPostRefused(422, 'caption_too_long', 'With the link added, the text is over LinkedIn\'s 3,000 characters. Shorten it.');
        }
    }

    private function markSubmitted(SocialPost $post, int $userId): void
    {
        $post->forceFill(['status' => 'pending_approval', 'submitted_by' => $userId, 'submitted_at' => now(), 'decision_note' => null])->save();
        $post->record('submitted', $userId);
    }

    private function markApproved(SocialPost $post, int $userId, string $seenHash): void
    {
        $authored = DB::table('g2g_social_post_events')->where('post_id', $post->id)->whereIn('action', ['created', 'edited', 'submitted'])
            ->where('user_id', $userId)->exists();
        if (config('social_publishing.require_second_approver') && ($authored || $userId === (int) $post->created_by)) {
            throw new SocialPostRefused(403, 'second_approver_required', 'A different administrator must approve a post you wrote.');
        }
        // The approver confirms the content they were shown; a change made meanwhile refuses the approval.
        if (! hash_equals($post->contentHash(), $seenHash)) {
            throw new SocialPostRefused(409, 'content_changed', 'This post changed since you opened it. Read it again before approving.');
        }
        $post->forceFill(['status' => 'approved', 'approved_by' => $userId, 'approved_at' => now(), 'approved_hash' => $post->contentHash()])->save();
        $post->record('approved', $userId);
    }

    private function noUpload(SocialPostTarget $target): array
    {
        return $target->platform === 'youtube' ? ['upload_url' => null] : [];
    }

    /** Title and audience, only once the columns exist. */
    private function videoFields(array $data): array
    {
        if (! ColumnExists::has('g2g_social_posts', 'title')) {
            return [];
        }

        return ['title' => ($data['title'] ?? '') !== '' ? $data['title'] : null, 'made_for_kids' => (bool) ($data['made_for_kids'] ?? false)];
    }

    private function noApproval(): array
    {
        return ['submitted_by' => null, 'submitted_at' => null, 'approved_by' => null, 'approved_at' => null, 'approved_hash' => null, 'scheduled_for' => null];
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
        $target->forceFill(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => null, 'publish_started_at' => null, 'container_id' => null, 'error' => null] + $this->noUpload($target))->save();
        $post->forceFill(['status' => 'publishing', 'scheduled_for' => $post->scheduled_for ?? now()])->save();
    }

    private function publishAndRespond(SocialPost $post, int $userId): JsonResponse
    {
        ignore_user_abort(true);   // closing the browser must not cut a publish in half
        // A video upload outlasts a web request: the scheduled publisher sends it within a minute.
        if (! $post->isVideo()) {
            $this->publisher->publish($post, $userId);
        }

        return $this->respond($post->fresh(), true);
    }

    private function validated(Request $request): array
    {
        $v = Validator::make($request->all(), [
            'message' => 'required|string|max:2200',   // Instagram's caption limit
            'link_url' => 'nullable|url:http,https|max:2000',
            'connector_ids' => 'nullable|array|max:10',
            'connector_ids.*' => 'integer',
            'image' => 'nullable|file|mimes:jpg,jpeg,png|max:' . (int) config('social_publishing.max_image_kb'),
            'video' => 'nullable|file|mimes:mp4|max:' . (int) config('social_publishing.max_video_mb') * 1024,
            'title' => 'nullable|string|max:100|not_regex:/[<>]/',
            'made_for_kids' => 'nullable|boolean',
        ]);
        if ($v->fails()) {
            throw new SocialPostRefused(422, 'invalid', $v->errors()->first());
        }
        $data = $v->validated();
        if ($request->hasFile('image') && $request->hasFile('video')) {
            throw new SocialPostRefused(422, 'invalid', 'A post has either an image or a video, not both.');
        }
        $data['title'] = trim((string) ($data['title'] ?? ''));
        $data['connector_ids'] = $data['connector_ids'] ?? [];
        $data['message'] = trim(str_replace("\r\n", "\n", $data['message']));

        return $data;
    }

    /** @return list<DataConnector> one per real account */
    private function connectors(int $tenant, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $found = DataConnector::where('sub_institute_id', $tenant)->whereIn('type', SocialPublishAccess::TYPES)->whereIn('id', $ids)->orderBy('id')->get();
        if ($found->count() !== count($ids) || $found->contains(fn (DataConnector $c) => ! $c->external_account_id)) {
            throw new SocialPostRefused(422, 'bad_account', 'Choose connected Facebook Page, Instagram, LinkedIn or YouTube accounts.');
        }

        return $found->unique(fn (DataConnector $c) => $c->type . ':' . $c->external_account_id)->values()->all();
    }

    private function setTargets(SocialPost $post, array $connectors): void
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

    /** @return array<string, ?string> the media columns for an uploaded image or video, or [] when none was sent */
    private function storeMedia(Request $request, int $tenant): array
    {
        if ($request->hasFile('video')) {
            return $this->storeVideo($request, $tenant);
        }

        return $request->hasFile('image') ? $this->storeImage($request, $tenant) : [];
    }

    private function storeVideo(Request $request, int $tenant): array
    {
        if (! ColumnExists::has('g2g_social_posts', 'title')) {
            throw new SocialPostRefused(503, 'not_migrated', 'The video columns are not migrated yet.');
        }
        $file = $request->file('video');
        $disk = Storage::disk(config('social_publishing.disk'));
        $folder = trim((string) config('social_publishing.path'), '/') . "/{$tenant}";
        // Streamed: the file is never held in memory.
        try {
            $path = $disk->putFileAs($folder, $file, Str::random(40) . '.mp4', 'public');
        } catch (\Throwable $e) {
            report($e);
            $path = false;
        }
        if ($path === false) {
            throw new SocialPostRefused(502, 'upload_failed', 'The video could not be stored. Please try again.');
        }

        return ['media_path' => $path, 'media_url' => $disk->url($path), 'media_mime' => 'video/mp4', 'media_hash' => hash_file('sha256', $file->getRealPath())];
    }

    private function storeImage(Request $request, int $tenant): array
    {
        $file = $request->file('image');
        $mime = (string) $file->getMimeType();
        $disk = Storage::disk(config('social_publishing.disk'));
        $path = trim((string) config('social_publishing.path'), '/') . "/{$tenant}/" . Str::random(40) . ($mime === 'image/png' ? '.png' : '.jpg');
        $contents = (string) file_get_contents($file->getRealPath());
        // A new name each time: replacing an image never changes what an earlier approval or post points at.
        try {
            $stored = $disk->put($path, $contents, 'public');
        } catch (\Throwable $e) {
            report($e);
            $stored = false;
        }
        if ($stored === false) {
            throw new SocialPostRefused(502, 'upload_failed', 'The image could not be stored. Please try again.');
        }

        return ['media_path' => $path, 'media_url' => $disk->url($path), 'media_mime' => $mime, 'media_hash' => hash('sha256', $contents)];
    }

    private function ready(DataConnector $c): bool
    {
        $expires = ((array) $c->publish_credentials)['expires_at'] ?? null;

        return $c->publish_status === 'granted' && $c->connection_status !== 'disconnected' && $c->external_account_id
            && (string) $c->publish_account_id === (string) $c->external_account_id
            && (! $expires || strtotime((string) $expires) > time());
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
        $post->load('targets');
        $events = $withEvents
            ? DB::table('g2g_social_post_events')->where('sub_institute_id', $post->sub_institute_id)->where('post_id', $post->id)->orderBy('id')->get()
            : collect();
        $names = $this->names($events->pluck('user_id')->merge([$post->created_by, $post->approved_by])->all());

        return response()->json(['status' => 1, 'data' => $this->present($post, $names) + [
            'events' => $events->map(fn ($e) => [
                'action' => $e->action, 'detail' => $e->detail, 'by' => $e->user_id ? ($names[(int) $e->user_id] ?? null) : null,
                'at' => Carbon::parse($e->created_at, config('app.timezone'))->toIso8601String(),
            ])->values(),
        ]], $status);
    }

    private function present(SocialPost $post, array $names): array
    {
        return [
            'id' => (int) $post->id, 'message' => $post->message, 'link_url' => $post->link_url, 'image_url' => $post->isVideo() ? null : $post->media_url,
            'title' => $post->title, 'made_for_kids' => (bool) $post->made_for_kids,
            'media_type' => $post->media_url ? ($post->isVideo() ? 'video' : 'image') : null, 'video_url' => $post->isVideo() ? $post->media_url : null,
            'status' => $post->status, 'content_hash' => $post->contentHash(), 'decision_note' => $post->decision_note,
            'created_by' => (int) $post->created_by, 'created_by_name' => $names[(int) $post->created_by] ?? null,
            'approved_by_name' => $post->approved_by ? ($names[(int) $post->approved_by] ?? null) : null,
            'approved_at' => $post->approved_at?->toIso8601String(),
            'deletable' => ! DB::table('g2g_social_post_events')->where('post_id', $post->id)->where('action', 'approved')->exists(), 'scheduled_for' => $post->scheduled_for?->toIso8601String(),
            'created_at' => $post->created_at?->toIso8601String(),
            'targets' => $post->targets->map(fn (SocialPostTarget $t) => [
                'id' => (int) $t->id, 'connector_id' => (int) $t->connector_id, 'platform' => $t->platform, 'account_name' => $t->account_name,
                'status' => $t->status, 'permalink' => $t->permalink, 'published_at' => $t->published_at?->toIso8601String(), 'error' => $t->error,
            ])->values(),
        ];
    }
}
