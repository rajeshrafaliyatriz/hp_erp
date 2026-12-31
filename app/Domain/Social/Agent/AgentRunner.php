<?php

namespace App\Domain\Social\Agent;

use App\Domain\AgentGateway\AutonomyPolicy;
use App\Domain\Social\Agent\Picture\PictureFailed;
use App\Domain\Social\Agent\Picture\PictureMaker;
use App\Domain\Social\Agent\Picture\PictureResult;
use App\Domain\Social\Agent\Video\VideoMaker;
use App\Domain\Social\SocialMediaStore;
use App\Domain\Social\SocialPlatforms;
use App\Domain\Social\SocialPost;
use App\Domain\Social\SocialPostRefused;
use App\Domain\Social\SocialPostWriter;
use App\Support\ColumnExists;
use App\Support\RoleKey;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs the social agent.
 *
 *  start()  = phase A, inside the request: the guards, the run row, the product facts, the model, the strictly checked draft. It ends with status `picture`, and starts phase B detached.
 *  work()   = phase B, in the background (`php artisan social:agent-work {run}`, or the clock): the picture, then the video when wanted. It ends with status `ready`.
 *  accept() = turns a ready run into a real post (a draft, waiting for approval, or scheduled) through SocialPostWriter, with the same checks a person's post gets.
 *  tick()   = the clock (every minute): resumes a stalled run, ends a run that never finished, and starts the daily agents that are due.
 *
 * Nothing here sends anything to a network except the model and the picture sources, and a post is released without review only by an administrator, only when asked for,
 * only to accounts that are ready, only for a future time or now, and only when no second approver is required. Every failure ends as a plain sentence on the run.
 */
final class AgentRunner
{
    /** A run that was started but has not been picked up by a worker for this many seconds is picked up by the clock. */
    private const UNCLAIMED_SECONDS = 60;

    public function __construct(
        private readonly ProductContext $products,
        private readonly PostWriter $writer,
        private readonly SocialPostWriter $posts,
        private readonly SocialMediaStore $store,
    ) {
    }

    // ═════════════════════════════════════ phase A ═════════════════════════════════════

    /**
     * @param  array<string, mixed>  $input  product_key, brief, connector_ids, picture_mode, video, when, review; for an agent's run also timezone, product_among, agent_accept
     * @param  bool  $detach  start phase B in the background; false when the caller runs it itself (the clock does)
     *
     * @throws SocialPostRefused the agent is off, killed, the day's limit is used, or an account is not the organisation's
     */
    public function start(int $tenant, ?int $userId, array $input, string $source = 'manual', ?int $agentId = null, ?string $runDate = null, bool $detach = true): SocialAgentRun
    {
        $this->guard($tenant);
        $connectorIds = array_values(array_unique(array_filter(array_map('intval', (array) ($input['connector_ids'] ?? [])))));
        if ($connectorIds !== []) {
            $this->posts->connectors($tenant, $connectorIds);   // the organisation's own, connected accounts: 422 bad_account otherwise
        }
        $mode = in_array($input['picture_mode'] ?? 'auto', ['auto', 'photo', 'card'], true) ? (string) ($input['picture_mode'] ?? 'auto') : 'auto';
        $brief = trim(mb_substr(PostWriter::clean((string) ($input['brief'] ?? '')), 0, 1000));
        $tz = $this->zone((string) ($input['timezone'] ?? config('social_publishing.display_timezone', 'Asia/Kolkata')));
        $want = (bool) ($input['video'] ?? false);
        $picker = $this->posts->instant($input['when'] ?? null);
        $asked = ($input['review'] ?? 'review') === 'auto' ? 'auto' : 'review';

        $run = SocialAgentRun::create([
            'sub_institute_id' => $tenant, 'agent_id' => $agentId, 'user_id' => $userId, 'source' => $source === 'daily' ? 'daily' : 'manual',
            'product_ref' => ($input['product_key'] ?? null) ?: null, 'brief' => $brief, 'status' => 'writing', 'run_date' => $runDate,
            'started_at' => now(),
            'steps' => [['key' => 'write', 'state' => 'working', 'note' => null], ['key' => 'picture', 'state' => 'waiting', 'note' => null],
                ['key' => 'video', 'state' => $want ? 'waiting' : 'skipped', 'note' => null], ['key' => 'ready', 'state' => 'waiting', 'note' => null]],
            'options' => array_filter([
                'connector_ids' => $connectorIds, 'picture_mode' => $mode, 'want_video' => $want, 'video_state' => $want ? 'working' : 'off',
                'when_picker' => $picker?->toIso8601String(), 'review_asked' => $asked, 'timezone' => $tz,
                'agent_accept' => isset($input['agent_accept']) ? (array) $input['agent_accept'] : null,
            ], fn ($v) => $v !== null),
        ]);

        try {
            $facts = $this->products->for($tenant, ($input['product_key'] ?? null) ?: null, isset($input['product_among']) ? (array) $input['product_among'] : null);
            $run->product_ref = $facts->key;
            $run->setOption('product_label', $facts->label);
            $out = $this->writer->write($tenant, $userId, $facts, $brief, now(), $tz);
            $draft = $out['draft'];

            // The time: the picker wins; otherwise the person's words; the run says which.
            $when = $picker?->toIso8601String() ?? $draft->scheduleWhen;
            $run->setOption('schedule_when', $when);
            $run->setOption('schedule_from', $picker !== null ? 'picker' : ($draft->scheduleWhen !== null ? 'words' : null));
            [$effective, $note] = $this->effectiveReview(
                $tenant, $userId, $asked === 'auto' || $draft->publishWithoutReview ? 'auto' : 'review', $source === 'daily' && $agentId !== null && $runDate !== null
            );
            $run->setOption('review_asked', $asked === 'auto' || $draft->publishWithoutReview ? 'auto' : 'review');
            $run->setOption('review_effective', $effective);
            $run->setOption('review_note', $note);

            $run->forceFill(['draft' => $draft->toArray(), 'llm_provider' => $out['provider'], 'status' => 'picture']);
            $run->setStep('write', 'done');
            $run->setStep('picture', 'waiting');
            $run->save();
        } catch (AgentFailure $e) {
            return $this->fail($run, $e->errorCode, $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return $this->fail($run, 'unexpected', 'The agent stopped because of a fault. Please try again.');
        }

        if ($detach) {
            if (! $this->spawn((int) $run->id)) {
                Log::info('social.agent_spawn_skipped', ['run' => $run->id]);   // the clock picks it up within a minute or two
            }
            $this->workAfterResponse((int) $run->id);   // and whatever happens to the detached worker, this request finishes the run once its answer is out
        }

        return $run->fresh();
    }

    /**
     * Phase B inside the web request that started the run, AFTER its answer was sent (Laravel's terminating callbacks run once the response is out: with php-fpm the browser already has it).
     * The detached worker and the clock are the other two ways the run gets finished; the claim in work() lets exactly one of the three do it.
     */
    private function workAfterResponse(int $runId): void
    {
        if (app()->runningUnitTests() || app()->runningInConsole() || ! (bool) config('social_agent.after_response', true)) {
            return;
        }
        app()->terminating(function () use ($runId): void {
            try {
                @set_time_limit(240);
                @ignore_user_abort(true);
                $this->work($runId);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    // ═════════════════════════════════════ phase B ═════════════════════════════════════

    /** The picture, then the video when wanted. Two workers never both run one run (a conditional update claims it). Returns null when this call did not claim the run. */
    public function work(int $runId): ?SocialAgentRun
    {
        $lease = max(60, (int) config('social_agent.claim_seconds', 300));
        $claimed = DB::table('g2g_social_agent_runs')->where('id', $runId)->whereIn('status', ['picture', 'video'])
            ->where(fn ($q) => $q->whereNull('claim_token')->orWhere('updated_at', '<', now()->subSeconds($lease)->toDateTimeString()))
            ->update(['claim_token' => Str::random(24), 'updated_at' => now()->toDateTimeString()]);
        if ($claimed !== 1) {
            return null;
        }
        $run = SocialAgentRun::find($runId);
        if (! $run) {
            return null;
        }
        $tenant = (int) $run->sub_institute_id;
        // Switched off (here, or for this organisation) while it waited: it ends, it does not spend a picture credit. A kill-switch table that cannot be read must not end the worker silently
        // (it did on hosts where Schema::hasTable throws): the run goes on and the fault is reported.
        try {
            $off = ! (bool) config('social_agent.enabled', true) || app(AutonomyPolicy::class)->killed($tenant);
        } catch (Throwable $e) {
            report($e);
            $off = ! (bool) config('social_agent.enabled', true);
        }
        if ($off) {
            return $this->fail($run, 'agent_off', 'The agent was switched off before it finished.');
        }
        Log::info('social.agent_work', ['run' => $runId, 'tenant' => $tenant, 'step' => 'picture', 'mode' => $run->option('picture_mode')]);

        try {
            if (! $this->hasMedia($run, 'media_picture')) {
                $this->makePicture($run, $tenant);
            }
            if ((bool) $run->option('want_video') && ! in_array($run->option('video_state'), ['ready', 'failed', 'unavailable'], true)) {
                $this->makeVideo($run, $tenant);
            } elseif (! (bool) $run->option('want_video')) {
                $run->setOption('video_state', 'off');
            }
            $run->status = 'ready';
            $run->setStep('ready', 'done', 'Ready to check');
            $run->forceFill(['finished_at' => now(), 'error_code' => null, 'error' => null])->save();
            Log::info('social.agent_work', ['run' => $runId, 'step' => 'ready', 'picture' => $run->image_provider, 'video' => $run->option('video_state')]);
        } catch (AgentFailure $e) {
            return $this->fail($run, $e->errorCode, $e->getMessage());
        } catch (SocialPostRefused $e) {
            // The media store refusing the picture or the video (it could not be stored, or is not the file it says) is its own sentence, not "a fault".
            return $this->fail($run, $e->reason === 'upload_failed' ? 'store_failed' : 'picture_refused', $this->sentence($e->getMessage(), 'The picture could not be stored. Please try again.'));
        } catch (Throwable $e) {
            report($e);

            return $this->fail($run, 'unexpected', 'The agent stopped because of a fault. Please try again.');
        }

        $this->acceptForAgent($run);

        return $run->fresh();
    }

    /** A new picture (and the video again when wanted) for a run that is ready or whose picture failed. */
    public function redoPicture(SocialAgentRun $run, string $mode): SocialAgentRun
    {
        if ($run->post_id || ! in_array($run->status, ['ready', 'failed'], true) || ! $run->draft) {
            throw new SocialPostRefused(409, 'run_locked', 'This post cannot get a new picture any more.');
        }
        if (! in_array($mode, ['auto', 'photo', 'card'], true)) {
            throw new SocialPostRefused(422, 'bad_mode', 'Choose Photo, Card or Auto.');
        }
        $this->guardRun((int) $run->sub_institute_id);
        $this->forgetMedia($run, 'media_picture');
        $this->forgetMedia($run, 'media_video');
        $want = (bool) $run->option('want_video');
        $run->setOption('picture_mode', $mode);
        $run->setOption('video_state', $want ? 'working' : 'off');
        $run->setOption('video_note', null);
        $run->setStep('picture', 'waiting');
        $run->setStep('video', $want ? 'waiting' : 'skipped');
        $run->setStep('ready', 'waiting');
        $run->forceFill(['status' => 'picture', 'claim_token' => null, 'error_code' => null, 'error' => null, 'finished_at' => null, 'image_provider' => null, 'image_note' => null])->save();
        $this->spawn((int) $run->id);

        return $run->fresh();
    }

    private function makePicture(SocialAgentRun $run, int $tenant): void
    {
        $run->status = 'picture';
        $run->setStep('picture', 'working');
        $run->save();
        $draft = AgentDraft::fromArray((array) $run->draft);
        $mode = in_array($run->option('picture_mode'), ['auto', 'photo', 'card'], true) ? (string) $run->option('picture_mode') : 'auto';
        try {
            $result = $this->pictureMaker()->make($draft, $mode, $tenant);
        } catch (PictureFailed $e) {
            throw new AgentFailure('picture_failed', $this->sentence($e->getMessage(), 'No picture could be made. Try the designed card instead.'), $e);
        }
        try {
            $media = $this->storeFile($result->path, 'agent.jpg', 'image/jpeg', $tenant);
        } finally {
            @unlink($result->path);
        }
        $run->setOption('media_picture', $media);
        $run->forceFill(['image_provider' => mb_substr((string) $result->provider, 0, 20), 'image_note' => $result->note !== null ? mb_substr($result->note, 0, 300) : null]);
        $run->setStep('picture', 'done', $result->note);
        $run->save();
    }

    /** A video that cannot be made never fails the run: the picture is enough, and the note says why there is no video. */
    private function makeVideo(SocialAgentRun $run, int $tenant): void
    {
        $maker = $this->videoMaker();
        $status = $maker ? $maker->status() : ['available' => false, 'reason' => 'Video is not set up on this server.'];
        if ($maker === null || ! $status['available']) {
            $note = (string) ($status['reason'] ?: 'Video is not set up on this server.');
            $run->setOption('video_state', 'unavailable');
            $run->setOption('video_note', $note);
            $run->setStep('video', 'skipped', $note);
            $run->save();

            return;
        }
        $run->status = 'video';
        $run->setStep('video', 'working');
        $run->save();
        $local = null;
        $path = null;
        try {
            $local = $this->materialise((array) $run->option('media_picture'));
            $picture = new PictureResult($local, 'image/jpeg', (string) ($run->image_provider ?: 'card'), $run->image_note);
            $result = $maker->make($picture, AgentDraft::fromArray((array) $run->draft), $tenant);
            $path = $result->path;
            $media = $this->storeFile($path, 'agent.mp4', 'video/mp4', $tenant);
            $run->setOption('media_video', $media);
            $run->setOption('video_state', 'ready');
            $run->setOption('video_note', null);
            $run->setStep('video', 'done');
        } catch (Throwable $e) {
            if (! $e instanceof \App\Domain\Social\Agent\Video\VideoFailed && ! $e instanceof SocialPostRefused) {
                report($e);
            }
            $note = $e instanceof \App\Domain\Social\Agent\Video\VideoFailed || $e instanceof SocialPostRefused
                ? $this->sentence($e->getMessage(), 'The video could not be made.')
                : 'The video could not be made.';
            $run->setOption('video_state', 'failed');
            $run->setOption('video_note', $note);
            $run->setStep('video', 'failed', $note);
        } finally {
            foreach ([$local, $path] as $temp) {
                if (is_string($temp) && $temp !== '') {
                    @unlink($temp);
                }
            }
        }
        $run->save();
    }

    // ═════════════════════════════════════ accept ═════════════════════════════════════

    /**
     * @param  array<string, mixed>  $input  action (draft|submit|release), when (null|'now'|ISO), caption, hashtags, headline, connector_ids, attach (picture|video)
     * @return array{post: SocialPost, downgraded: array{to: string, reason: string}|null, notes: list<string>}  `notes` = what the server changed in the words the person typed
     *
     * @throws SocialPostRefused
     */
    public function accept(SocialAgentRun $run, ?int $userId, array $input): array
    {
        $tenant = (int) $run->sub_institute_id;
        if ($run->status === 'done') {
            throw new SocialPostRefused(409, 'already_accepted', 'This post was already created.');
        }
        if ($run->status !== 'ready' || ! $run->draft) {
            throw new SocialPostRefused(409, 'run_not_ready', 'The post is not ready yet.');
        }
        $action = (string) ($input['action'] ?? 'draft');
        if (! in_array($action, ['draft', 'submit', 'release'], true)) {
            throw new SocialPostRefused(422, 'bad_action', 'Choose to save a draft, send for approval, or schedule.');
        }

        // The words as the person left them. They are not cleaned like a model's words: their links, e-mails, emoji and #tags stay. Only tags, hidden characters and the length are dealt with,
        // and anything the person could notice is said back in `notes`. Their hashtag list is kept exactly (made safe, never filtered, never topped up; empty means none).
        $notes = [];
        $draft = AgentDraft::fromArray((array) $run->draft);
        if (array_key_exists('headline', $input) && trim((string) $input['headline']) !== '') {
            $head = PersonText::clean((string) $input['headline'], 100);
            $draft->headline = $head['text'] !== '' ? $head['text'] : $draft->headline;
            $notes = array_merge($notes, $head['notes']);
        }
        if (array_key_exists('hashtags', $input) && is_array($input['hashtags'])) {
            $draft->hashtags = HashtagList::sanitize($input['hashtags']);
            if (HashtagList::changed($input['hashtags'], $draft->hashtags)) {
                $notes[] = 'Some hashtags were changed or left out: a hashtag has letters and digits only, 2 to 30 characters, and there are at most ' . HashtagList::MAX . '.';
            }
        }
        if (array_key_exists('caption', $input)) {
            $room = SocialPlatforms::MAX_CHARS - ($draft->hashtags === [] ? 0 : mb_strlen(implode(' ', $draft->hashtags)) + 2);
            $caption = PersonText::clean((string) $input['caption'], max(10, $room));
            $draft->caption = $caption['text'];
            $notes = array_merge($notes, $caption['notes']);
        }
        if (mb_strlen(trim($draft->caption)) < 3) {
            throw new SocialPostRefused(422, 'caption_empty', 'The post needs some words.');
        }
        $message = $draft->message();

        $ids = isset($input['connector_ids']) && is_array($input['connector_ids']) ? $input['connector_ids'] : (array) $run->option('connector_ids', []);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $connectors = $ids === [] ? [] : $this->posts->connectors($tenant, $ids);

        $attach = ($input['attach'] ?? 'picture') === 'video' ? 'video' : 'picture';
        $media = (array) $run->option($attach === 'video' ? 'media_video' : 'media_picture', []);
        if ($attach === 'video' && $media === []) {
            throw new SocialPostRefused(422, 'no_video', 'There is no video for this post.');
        }

        $now = ($input['when'] ?? null) === 'now';
        $time = $now ? null : $this->posts->instant(($input['when'] ?? null) ?: $run->option('schedule_when'));
        [$effective, $downgraded, $time] = $this->decide($tenant, $action, $userId, $connectors, $now, $time);

        $title = [];
        if ($attach === 'video' && ColumnExists::has('g2g_social_posts', 'title')) {
            $title = ['title' => mb_substr($draft->headline, 0, 100)];
        }
        if ($effective !== 'draft') {
            $this->assertPlatforms($connectors, $message, $media, $title);   // refused here, before anything is created
        }

        // ONE post per run, even when the same run is accepted twice at once: the run row is locked while the post is looked for or made, and a second call finds it (or finds the run done).
        $post = DB::transaction(function () use ($run, $tenant, $userId, $message, $ids, $time, $media, $title, $connectors) {
            $locked = SocialAgentRun::query()->whereKey($run->id)->lockForUpdate()->first();
            if (! $locked || $locked->status === 'done') {
                throw new SocialPostRefused(409, 'already_accepted', 'This post was already created.');
            }
            if ($locked->status !== 'ready') {
                throw new SocialPostRefused(409, 'run_not_ready', 'The post is not ready yet.');
            }
            $existing = $locked->post_id ? SocialPost::query()->where('sub_institute_id', $tenant)->find($locked->post_id) : null;
            if ($existing) {
                return $existing;   // a retry after a refusal reuses this draft, never makes a second one
            }
            $made = $this->posts->createDraft($tenant, $userId, [
                'message' => $message, 'connector_ids' => $ids, 'planned_for' => $time, 'media' => $media, 'agent_run_id' => $locked->id,
            ] + $title, $connectors);
            $locked->forceFill(['post_id' => $made->id])->save();

            return $made;
        });
        $run->post_id = $post->id;
        if ($post->status === 'draft' && $effective === 'submit') {
            $post = $this->posts->submit($post, $userId);
        } elseif ($effective === 'release' && in_array($post->status, ['draft', 'pending_approval', 'approved'], true)) {
            $post = $this->posts->release($post, (int) $userId, $now ? 'now' : $time, '', false, (string) ($input['approved_note'] ?? 'Approved while scheduling.'));
        }

        if ($downgraded !== null) {
            // The run says what really happened: not "publish on its own", and why.
            $run->setOption('review_effective', 'review');
            $run->setOption('review_note', $downgraded['reason']);
        }
        $run->status = 'done';
        $run->setStep('ready', 'done');
        $run->forceFill(['post_id' => $post->id, 'finished_at' => $run->finished_at ?? now()])->save();

        return ['post' => $post, 'downgraded' => $downgraded, 'notes' => array_values(array_unique($notes))];
    }

    /**
     * What the post will really become. A release needs an administrator, accounts that are ready, a future time (or now) and no second approver; otherwise it waits for approval
     * (or, with no account at all, stays a draft), and the answer says why in one plain sentence.
     *
     * @param  list<\App\Domain\Signals\Ingestion\DataConnector>  $connectors
     * @return array{0: string, 1: array{to: string, reason: string}|null, 2: ?Carbon} the action, the downgrade, and the planned time (a time in the past is dropped)
     */
    private function decide(int $tenant, string $action, ?int $userId, array $connectors, bool $now, ?Carbon $time): array
    {
        if ($time !== null && $time->lte(now())) {
            $time = null;
        }
        if ($action === 'draft') {
            return ['draft', null, $time];
        }
        if ($connectors === []) {
            if ($action === 'submit') {
                throw new SocialPostRefused(422, 'no_account', 'Choose at least one account.');
            }

            return ['draft', ['to' => 'draft', 'reason' => 'No account was chosen, so the post was saved as a draft.'], $time];
        }
        if ($action === 'submit') {
            return ['submit', null, $time];
        }
        $reason = match (true) {
            ! $this->isAdmin($userId, $tenant) => 'Only an administrator can publish without review, so the post was sent for approval.',
            (bool) config('social_publishing.require_second_approver') => 'A second approver is required, so the post was sent for approval.',
            collect($connectors)->contains(fn ($c) => ! $this->posts->ready($c)) => 'Publishing is not switched on for every chosen account, so the post was sent for approval.',
            ! $now && $time === null => 'No future time was chosen, so the post was sent for approval.',
            default => null,
        };

        return $reason === null ? ['release', null, $time] : ['submit', ['to' => 'submit', 'reason' => $reason], $time];
    }

    /** @param  list<\App\Domain\Signals\Ingestion\DataConnector>  $connectors  @param  array<string, mixed>  $media  @param  array<string, mixed>  $extra */
    private function assertPlatforms(array $connectors, string $message, array $media, array $extra): void
    {
        $probe = new SocialPost($media + $extra + ['message' => $message]);
        $violations = SocialPlatforms::violations($probe, array_map(fn ($c) => (string) $c->type, $connectors));
        if ($violations !== []) {
            throw new SocialPostRefused(422, $violations[0]['code'], $violations[0]['message'], ['violations' => $violations]);
        }
    }

    /** A daily agent's run is accepted by the agent's own approval as soon as it is ready; a failure here leaves the run ready for a person, with the reason. */
    private function acceptForAgent(SocialAgentRun $run): void
    {
        $plan = (array) $run->option('agent_accept', []);
        if ($plan === [] || $run->status !== 'ready') {
            return;
        }
        try {
            $who = ($plan['user_id'] ?? null) ? (int) $plan['user_id'] : null;
            $agent = $run->agent_id ? SocialAgent::find($run->agent_id) : null;
            $result = $this->accept($run, $who, [
                'action' => ($plan['approval'] ?? 'review') === 'auto' ? 'release' : 'submit',
                // The video goes out only when it was made; a video that is unavailable or failed never costs the day's post (the picture goes instead).
                'when' => $plan['when'] ?? null, 'attach' => ($plan['attach'] ?? null) === 'video' && $run->option('video_state') === 'ready' ? 'video' : 'picture',
                'approved_note' => 'Approved by the daily agent ' . ($agent?->name ?? ('#' . $run->agent_id)) . ' for ' . (AgentResources::names([$who])[$who ?? 0] ?? 'its owner') . '.',
            ]);
            if ($result['downgraded'] !== null) {
                $run->setOption('review_effective', 'review');
                $run->setOption('review_note', $result['downgraded']['reason']);
                $run->save();
            }
        } catch (SocialPostRefused $e) {
            $run->setOption('review_note', 'The post is ready, but it was not sent for approval: ' . $this->sentence($e->getMessage(), 'it needs a person to look at it.'));
            $run->save();
        } catch (Throwable $e) {
            report($e);
            $run->setOption('review_note', 'The post is ready, but it could not be sent for approval. Open it and send it yourself.');
            $run->save();
        }
    }

    // ═════════════════════════════════════ the clock ═════════════════════════════════════

    /** @return array{stale: int, resumed: int, daily: int} */
    public function tick(): array
    {
        if (! (bool) config('social_agent.enabled', true)) {
            return ['stale' => $this->failStale(), 'resumed' => 0, 'daily' => 0];   // switched off: nothing new starts
        }

        return ['stale' => $this->failStale(), 'resumed' => $this->resumeStalled(), 'daily' => $this->runDaily()];
    }

    /** A run still working long after it should have finished belongs to a worker that died: it ends, with a plain sentence. */
    private function failStale(): int
    {
        $cut = now()->subMinutes(max(1, (int) config('social_agent.stale_minutes', 15)))->toDateTimeString();
        $n = 0;
        foreach (SocialAgentRun::whereIn('status', ['writing', 'picture', 'video'])->where('updated_at', '<', $cut)->limit(50)->get() as $run) {
            $this->fail($run, 'interrupted', 'The agent was interrupted before it finished. Please start it again.');
            $n++;
        }

        return $n;
    }

    /** A run in the picture or video step that no worker holds is started again (detached; in the clock's own process when a worker cannot be started). */
    private function resumeStalled(): int
    {
        $lease = max(60, (int) config('social_agent.claim_seconds', 300));
        $inline = (bool) config('social_agent.tick_inline', true);
        $unclaimed = now()->subSeconds(self::UNCLAIMED_SECONDS)->toDateTimeString();
        $dead = now()->subSeconds($lease)->toDateTimeString();
        $n = 0;
        $runs = SocialAgentRun::whereIn('status', ['picture', 'video'])
            ->where(fn ($q) => $q->where(fn ($u) => $u->whereNull('claim_token')->where('updated_at', '<', $unclaimed))->orWhere(fn ($d) => $d->whereNotNull('claim_token')->where('updated_at', '<', $dead)))
            ->orderBy('id')->limit($inline ? 2 : 5)->get();
        foreach ($runs as $run) {
            // The dead worker's claim is let go (a new worker claims only an unclaimed run or one whose lease ran out), and the run is not asked about again for a minute.
            DB::table('g2g_social_agent_runs')->where('id', $run->id)->update(['claim_token' => null, 'updated_at' => now()->toDateTimeString()]);
            // The clock's own process is the one that is known to run (it just found this run), so it does the work itself: a detached child that never starts leaves no trace (found on live: the
            // clock "resumed" four runs a minute and nothing happened). A failure is then written on the run and into the ledger output instead of vanishing.
            if ($inline || ! $this->spawn((int) $run->id)) {
                $this->work((int) $run->id);
            }
            $n++;
        }

        return $n;
    }

    /** Every active daily agent whose time is near, once per local day (the unique key on agent + day protects against a second tick doing the same). */
    private function runDaily(): int
    {
        if (! (bool) config('social_agent.enabled', true) || ! (bool) config('social_agent.daily_enabled', true)) {
            return 0;
        }
        $lead = max(0, (int) config('social_agent.lead_minutes', 30));
        $grace = max(0, (int) config('social_agent.grace_minutes', 120));
        $n = 0;
        foreach (SocialAgent::where('status', 'active')->orderBy('id')->get() as $agent) {
            try {
                $tenant = (int) $agent->sub_institute_id;
                if (app(AutonomyPolicy::class)->killed($tenant) || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', (string) $agent->run_time, $m) !== 1 || preg_match('/^[01]{7}$/', (string) $agent->weekdays) !== 1) {
                    continue;
                }
                $local = now()->setTimezone(new DateTimeZone((string) ($agent->timezone ?: 'UTC')));
                if ($agent->weekdays[((int) $local->format('N')) - 1] !== '1') {
                    continue;
                }
                $postAt = $local->copy()->setTime((int) $m[1], (int) $m[2])->startOfMinute();
                if ($local->lt($postAt->copy()->subMinutes($lead)) || $local->gt($postAt->copy()->addMinutes($grace))) {
                    continue;
                }
                $today = $local->toDateString();
                if (($agent->last_run_on && substr((string) $agent->last_run_on, 0, 10) === $today) || SocialAgentRun::where('agent_id', $agent->id)->where('run_date', $today)->exists()) {
                    continue;
                }
                if ($agent->approval === 'auto' && ! $this->isAdmin($agent->created_by ? (int) $agent->created_by : null, $tenant)) {
                    $this->pause($agent, $today);   // it would only be downgraded to "waiting for approval" every day, silently: say so once and stop
                    continue;
                }
                $this->runAgent($agent, $today, $postAt, false);
                $n++;
            } catch (SocialPostRefused $e) {
                Log::info('social.agent_daily_skipped', ['agent' => $agent->id, 'reason' => $e->reason]);
            } catch (QueryException $e) {
                if (self::isDuplicate($e)) {
                    Log::info('social.agent_daily_already', ['agent' => $agent->id]);   // another tick made today's run first (the unique key): nothing to do
                } else {
                    report($e);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    /**
     * Starts one run of a daily agent: a clock run (`$runDate` = the local day, once per day) or "Run now" (no day). Its own approval decides what happens when the post is ready.
     */
    public function runAgent(SocialAgent $agent, ?string $runDate, ?Carbon $postAt, bool $detach, ?int $actor = null): SocialAgentRun
    {
        // The clock acts for the person who set the agent up; "Run now" acts for the person who pressed it (a person who is not an administrator never publishes under another's rights).
        $creator = $agent->created_by ? (int) $agent->created_by : null;
        $who = $actor ?? $creator;
        $at = $postAt !== null && $postAt->isFuture() ? $postAt->toIso8601String() : null;
        $run = $this->start((int) $agent->sub_institute_id, $who, [
            'product_among' => $agent->productKeys(), 'brief' => (string) $agent->brief, 'connector_ids' => $agent->connectorIds(),
            'picture_mode' => (string) $agent->picture_mode, 'video' => (bool) $agent->video, 'timezone' => (string) $agent->timezone,
            'when' => $at, 'review' => (string) $agent->approval,
            'agent_accept' => ['approval' => $agent->approval === 'auto' ? 'auto' : 'review', 'when' => $at, 'user_id' => $who, 'attach' => $agent->video ? 'video' : 'picture'],
        ], 'daily', (int) $agent->id, $runDate, $detach);
        if ($runDate !== null) {
            $agent->forceFill(['last_run_on' => $runDate])->save();
        }
        if (! $detach && $run->status === 'picture') {
            $run = $this->work((int) $run->id) ?? $run->fresh();
        }

        return $run;
    }

    /** An agent that would publish on its own, whose owner is no longer an active administrator: it is paused, and a failed run says why (the daily drawer shows its last run). */
    private function pause(SocialAgent $agent, string $today): void
    {
        $agent->forceFill(['status' => 'paused'])->save();
        try {
            SocialAgentRun::create([
                'sub_institute_id' => $agent->sub_institute_id, 'agent_id' => $agent->id, 'user_id' => $agent->created_by, 'source' => 'daily', 'status' => 'failed', 'run_date' => $today,
                'brief' => (string) $agent->brief, 'error_code' => 'agent_paused',
                'error' => 'This agent was paused: the person who set it up is no longer an active administrator, so it may not publish on its own. Set it up again, or ask an administrator to.',
                'steps' => [['key' => 'write', 'state' => 'failed', 'note' => null], ['key' => 'picture', 'state' => 'waiting', 'note' => null], ['key' => 'video', 'state' => 'skipped', 'note' => null], ['key' => 'ready', 'state' => 'waiting', 'note' => null]],
                'started_at' => now(), 'finished_at' => now(),
            ]);
        } catch (QueryException) {
            // today's row already exists (the unique key): the agent is paused all the same
        }
    }

    /** The unique key on (agent, day) refused the row (MySQL and MariaDB 1062; SQLite's constraint error in the tests). */
    private static function isDuplicate(QueryException $e): bool
    {
        $code = $e->errorInfo[1] ?? null;

        return $code === 1062 || ($code === 19 && stripos($e->getMessage(), 'unique') !== false);
    }

    // ═════════════════════════════════════ guards and helpers ═════════════════════════════════════

    /** Switched off, killed, or the day's limit used: a refusal with a plain sentence (nothing is created). */
    private function guard(int $tenant): void
    {
        $this->guardRun($tenant);
        if ($this->runsLeftToday($tenant) <= 0) {
            throw new SocialPostRefused(429, 'agent_daily_limit', 'The agent has written as many posts as it may today. Try again tomorrow.');
        }
    }

    private function guardRun(int $tenant): void
    {
        if (! (bool) config('social_agent.enabled', true)) {
            throw new SocialPostRefused(503, 'agent_off', 'The agent is switched off on this server.');
        }
        if (app(AutonomyPolicy::class)->killed($tenant)) {
            throw new SocialPostRefused(403, 'agent_killed', 'The agent is switched off for your organisation.');
        }
    }

    public function runsLeftToday(int $tenant): int
    {
        $tz = $this->zone((string) config('social_publishing.display_timezone', 'Asia/Kolkata'));
        $since = now($tz)->startOfDay()->setTimezone((string) config('app.timezone'))->toDateTimeString();
        $used = SocialAgentRun::where('sub_institute_id', $tenant)->where('created_at', '>=', $since)->count();

        return max(0, (int) config('social_agent.max_runs_per_tenant_day', 12) - $used);
    }

    /**
     * Whether this person may publish without review: an administrator who is still switched on (tbluser.status is 1 or 0, never a word) and, when the organisation is given,
     * belongs to it. A disabled person, or one of another organisation, is not an administrator for the agent.
     */
    public function isAdmin(?int $userId, ?int $tenant = null): bool
    {
        if ($userId === null || $userId <= 0) {
            return false;
        }
        $user = DB::table('tbluser')->where('id', $userId)->first(['status', 'sub_institute_id', 'user_profile_id']);
        if (! $user || (int) $user->status !== 1 || ($tenant !== null && (int) $user->sub_institute_id !== $tenant)) {
            return false;
        }

        return RoleKey::satisfies(RoleKey::forProfileId($user->user_profile_id ? (int) $user->user_profile_id : null), ['admin']);
    }

    /** @return array{0: 'review'|'auto', 1: ?string} what a run asked to publish without review will really do, and why not */
    private function effectiveReview(int $tenant, ?int $userId, string $asked, bool $agentRun): array
    {
        if ($asked !== 'auto') {
            return ['review', null];
        }
        if (! $this->isAdmin($userId, $tenant)) {
            return ['review', $agentRun ? 'The person who set up this agent is no longer an administrator, so the post waits for approval.' : 'Only an administrator can publish without review, so this post will wait for approval.'];
        }
        if ((bool) config('social_publishing.require_second_approver')) {
            return ['review', 'A second approver is required, so this post will wait for approval.'];
        }

        return ['auto', null];
    }

    private function fail(SocialAgentRun $run, string $code, string $message): SocialAgentRun
    {
        foreach ($run->stepList() as $step) {
            if ($step['state'] === 'working') {
                $run->setStep($step['key'], 'failed', $message);
            }
        }
        if ($code === 'interrupted' && $run->status === 'writing') {
            $run->setStep('write', 'failed', $message);
        }
        $run->forceFill(['status' => 'failed', 'error_code' => mb_substr($code, 0, 40), 'error' => mb_substr($message, 0, 500), 'finished_at' => now()])->save();

        return $run->fresh();
    }

    private function hasMedia(SocialAgentRun $run, string $key): bool
    {
        return ((array) $run->option($key, [])) !== [];
    }

    /** Takes a stored picture or video out of the media store when the run makes a new one (nothing else points at it before the post exists). */
    private function forgetMedia(SocialAgentRun $run, string $key): void
    {
        $media = (array) $run->option($key, []);
        if (isset($media['media_path']) && ! $run->post_id) {
            try {
                Storage::disk((string) config('social_publishing.disk'))->delete((string) $media['media_path']);
            } catch (Throwable) {
                // an orphan file is harmless
            }
        }
        $run->setOption($key, null);
    }

    /** The JPEG or MP4 the makers wrote to a temp file, stored the way an uploaded file is (type and size checked from its own bytes). @return array<string, mixed> */
    private function storeFile(string $path, string $name, string $mime, int $tenant): array
    {
        return $this->store->store(new UploadedFile($path, $name, $mime, null, true), $tenant);
    }

    /** A stored picture copied back to a temp file (the video maker reads a file). */
    private function materialise(array $media): string
    {
        $bytes = Storage::disk((string) config('social_publishing.disk'))->get((string) ($media['media_path'] ?? ''));
        if (! is_string($bytes) || $bytes === '') {
            throw new AgentFailure('picture_failed', 'The picture could not be read back to make the video.');
        }
        $path = tempnam(sys_get_temp_dir(), 'sagent');
        file_put_contents($path, $bytes);

        return $path;
    }

    private function pictureMaker(): PictureMaker
    {
        if (app()->bound(PictureMaker::class)) {
            return app(PictureMaker::class);
        }
        if (class_exists(\App\Domain\Social\Agent\Picture\PictureChain::class)) {
            return app(\App\Domain\Social\Agent\Picture\PictureChain::class);
        }

        throw new AgentFailure('picture_failed', 'Pictures are not set up on this server.');
    }

    public function videoMaker(): ?VideoMaker
    {
        if (app()->bound(VideoMaker::class)) {
            return app(VideoMaker::class);
        }
        if (class_exists(\App\Domain\Social\Agent\Video\FfmpegVideoMaker::class)) {
            return app(\App\Domain\Social\Agent\Video\FfmpegVideoMaker::class);
        }

        return null;
    }

    /** One plain sentence from a maker's own message, or the fallback when it is empty or looks like a technical dump. */
    private function sentence(string $message, string $fallback): string
    {
        $message = trim(preg_replace('/\s+/', ' ', strip_tags($message)) ?? '');

        return $message === '' || mb_strlen($message) > 300 || preg_match('/(?:Stack trace|#\d+ |\.php:\d+|Exception)/', $message) === 1 ? $fallback : $message;
    }

    private function zone(string $zone): string
    {
        try {
            new DateTimeZone($zone);

            return $zone;
        } catch (Throwable) {
            return 'Asia/Kolkata';
        }
    }

    /**
     * Starts `php artisan social:agent-work {id}` detached. False when it was not started (tests, a switched-off spawn, a host that cannot start a process): the clock then
     * picks the run up within a minute or two.
     */
    private function spawn(int $runId): bool
    {
        if (app()->runningUnitTests() || ! (bool) config('social_agent.spawn', true)) {
            return false;
        }
        try {
            $php = (new PhpExecutableFinder())->find(false) ?: 'php';
            $artisan = base_path('artisan');
            $command = DIRECTORY_SEPARATOR === '\\'
                ? 'start /B "" ' . escapeshellarg($php) . ' ' . escapeshellarg($artisan) . ' social:agent-work ' . $runId
                : 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($artisan) . ' social:agent-work ' . $runId . ' > /dev/null 2>&1 &';
            $process = Process::fromShellCommandline($command, base_path());
            $process->setTimeout(null);
            $process->disableOutput();
            $process->start();

            return true;
        } catch (Throwable $e) {
            Log::warning('social.agent_spawn_failed', ['run' => $runId, 'exception' => get_class($e)]);

            return false;
        }
    }
}
