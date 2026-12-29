<?php

namespace Tests\Feature;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Social\MetaPublisher;
use App\Domain\Social\SocialPost;
use App\Domain\Social\SocialPostTarget;
use App\Domain\Social\SocialPublisher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Video (a Facebook Page video, an Instagram Reel) and the safeguards every platform shares: the call that makes a post visible is written as "publish started" first and
 * never repeated on an unclear answer, the intermediate id is reused, the permission's end date is honoured, and every failure leaves a plain word.
 * Meta is always faked here: nothing in this file can reach a real account.
 */
class SocialVideoPublishingTest extends TestCase
{
    private const PAGE = '1111111111';
    private const IG = '2222222222';
    private const CLIP = 'https://cdn.example.com/public/g2g_social/1/clip.mp4';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Storage::fake('digitalocean');
        config([
            'social_publishing.disk' => 'digitalocean', 'social_publishing.max_attempts' => 5, 'social_publishing.video_max_attempts' => 6,
            'social_publishing.container_polls' => 2, 'social_publishing.stale_minutes' => 15,
            'social_publishing.meta_graph_base' => 'https://graph.facebook.com', 'signals_connectors.meta.graph_version' => 'v26.0',
        ]);
        foreach (['2026_11_04_120000_create_g2g_data_connector_tables', '2026_11_04_140000_extend_g2g_data_connectors_for_social_sync',
            '2027_02_06_090000_create_g2g_social_publishing_tables', '2027_02_07_090000_extend_social_publishing_for_video_and_calendar'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
    }

    // ── helpers ──

    private function connector(string $type = 'facebook_page', array $extra = []): DataConnector
    {
        $account = $type === 'instagram_business' ? self::IG : self::PAGE;

        return DataConnector::create($extra + [
            'sub_institute_id' => 1, 'type' => $type, 'name' => $type, 'product_key' => 'p', 'external_account_id' => $account, 'account_name' => 'Acme',
            'connection_status' => 'connected', 'credentials' => ['access_token' => 'read-token'],
            'publish_status' => 'granted', 'publish_account_id' => $account, 'publish_credentials' => ['access_token' => 'publish-token'],
        ]);
    }

    /** An approved post whose time has come, with one pending target per connector. */
    private function scheduledPost(array $connectors, array $post = []): SocialPost
    {
        $created = SocialPost::create($post + [
            'sub_institute_id' => 1, 'message' => 'Admissions are open.', 'status' => 'scheduled', 'created_by' => 5, 'approved_by' => 5,
            'approved_at' => now()->subHour(), 'scheduled_for' => now()->subMinute(),
        ]);
        foreach ($connectors as $c) {
            SocialPostTarget::create([
                'sub_institute_id' => 1, 'post_id' => $created->id, 'connector_id' => $c->id, 'platform' => $c->type, 'external_account_id' => $c->external_account_id,
                'account_name' => $c->account_name, 'status' => 'pending',
            ]);
        }
        $created->forceFill(['approved_hash' => $created->contentHash()])->save();

        return $created;
    }

    private function video(array $extra = []): array
    {
        return $extra + ['media_kind' => 'video', 'media_path' => 'public/g2g_social/1/clip.mp4', 'media_url' => self::CLIP, 'media_mime' => 'video/mp4',
            'media_hash' => str_repeat('a', 64), 'media_size' => 1000, 'media_duration_ms' => 20000];
    }

    /** One scheduler minute. */
    private function tick(): array
    {
        return app(SocialPublisher::class)->publishDue();
    }

    private function target(SocialPost $post): SocialPostTarget
    {
        return SocialPostTarget::where('post_id', $post->id)->orderBy('id')->firstOrFail();
    }

    /** A stand-in for the Graph API: $answer(method, path, query, form) returns [status, json] (or throws to fake a dropped connection). */
    private function graph(callable $answer): void
    {
        Http::fake(function (HttpRequest $r) use ($answer) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
            $result = $answer($r->method(), $path, $query, $r->method() === 'POST' ? $r->data() : []);

            return Http::response($result[1], $result[0]);
        });
    }

    private function calls(string $method, string $endsWith): int
    {
        return Http::recorded(fn (HttpRequest $r) => $r->method() === $method && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), $endsWith))->count();
    }

    // ── Facebook Page video ──

    public function test_a_facebook_video_is_accepted_once_then_only_watched_until_it_is_live(): void
    {
        $video = 'processing';
        $this->graph(function ($m, $path, $q) use (&$video) {
            return match (true) {
                $m === 'POST' && str_ends_with($path, '/' . self::PAGE . '/videos') => [200, ['id' => 'vid-1']],
                $m === 'GET' && str_ends_with($path, '/vid-1') && ($q['fields'] ?? '') === 'status' => [200, ['status' => ['video_status' => $video]]],
                $m === 'GET' && str_ends_with($path, '/vid-1') => [200, ['permalink_url' => '/' . self::PAGE . '/videos/vid-1/']],
                default => [404, []],
            };
        });
        $post = $this->scheduledPost([$this->connector()], $this->video());

        $this->tick();
        $target = $this->target($post);
        $this->assertSame('pending', $target->status);             // accepted, not live yet: waiting is not failing
        $this->assertSame('vid-1', $target->container_id);          // the id is kept and only watched from now on
        $this->assertNotNull($target->publish_started_at);          // so the upload call can never be made again
        $this->assertTrue($target->next_attempt_at->isFuture());
        // The post stays "publishing" while Facebook has the video: the screens treat that as locked, so nobody can edit it (which would replace the target and upload the video a second time).
        $this->assertSame('publishing', $post->fresh()->status);

        $video = 'ready';
        $this->travel(3)->minutes();
        $this->tick();
        $target->refresh();
        $this->assertSame('published', $target->status);
        $this->assertSame('vid-1', $target->external_post_id);
        $this->assertSame('https://www.facebook.com/' . self::PAGE . '/videos/vid-1/', $target->permalink);   // Facebook answered a path; it is completed, never guessed
        $this->assertNull($target->error_code);
        $this->assertSame('published', $post->fresh()->status);
        $this->assertSame(1, $this->calls('POST', '/videos'));
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/videos')
            && $r->data()['file_url'] === self::CLIP && $r->data()['description'] === 'Admissions are open.' && $r->data()['published'] === 'true'
            && $r->hasHeader('Authorization', 'Bearer publish-token'));
    }

    public function test_a_facebook_video_that_fails_processing_is_failed_as_media_rejected(): void
    {
        $this->graph(fn ($m, $path, $q) => match (true) {
            $m === 'POST' => [200, ['id' => 'vid-2']],
            $m === 'GET' => [200, ['status' => ['video_status' => 'error', 'processing_phase' => ['status' => 'error', 'error' => ['message' => 'Resolution too low. Video must have a minimum resolution of 540p.']]]]],
            default => [404, []],
        });
        $post = $this->scheduledPost([$this->connector()], $this->video());

        $this->tick();
        $target = $this->target($post);
        $this->assertSame('failed', $target->status);
        $this->assertSame('media_rejected', $target->error_code);
        $this->assertStringContainsString('Resolution too low', $target->error);
        $this->assertNull($target->container_id);                   // a retry sends a fresh upload
        $this->assertNull($target->publish_started_at);
        $this->assertSame('failed', $post->fresh()->status);
        $this->assertSame(1, $this->calls('POST', '/videos'));
    }

    public function test_an_unclear_answer_to_the_video_upload_is_never_repeated_and_waits_for_a_person(): void
    {
        $uploads = 0;   // a dropped connection is not recorded by Http::recorded, so the attempts are counted here
        $this->graph(function ($m, $path) use (&$uploads) {
            if ($m === 'POST') {
                $uploads++;

                throw new ConnectionException('timed out');
            }

            return [200, ['data' => []]];                            // nothing on the Page
        });
        $post = $this->scheduledPost([$this->connector()], $this->video());

        $this->tick();
        $target = $this->target($post);
        $this->assertSame('needs_check', $target->status);
        $this->assertSame('interrupted', $target->error_code);
        $this->assertSame('needs_check', $post->fresh()->status);

        $this->travel(2)->hours();
        $this->tick();
        $this->assertSame(1, $uploads, 'an unclear answer must never be sent again');
    }

    public function test_an_unclear_answer_is_resolved_by_finding_the_video_on_the_page(): void
    {
        $uploads = 0;
        $this->graph(function ($m, $path, $q) use (&$uploads) {
            if ($m === 'POST') {
                $uploads++;

                throw new ConnectionException('timed out');
            }
            if (str_ends_with($path, '/' . self::PAGE . '/videos')) {
                return [200, ['data' => [['id' => 'vid-9', 'description' => 'Admissions are open.', 'created_time' => now()->toIso8601String(),
                    'permalink_url' => 'https://www.facebook.com/acme/videos/9/', 'status' => ['video_status' => 'ready']]]]];
            }

            return [404, []];
        });
        $post = $this->scheduledPost([$this->connector()], $this->video());

        $this->tick();
        $target = $this->target($post);
        $this->assertSame('published', $target->status);
        $this->assertSame('vid-9', $target->external_post_id);
        $this->assertSame('https://www.facebook.com/acme/videos/9/', $target->permalink);
        $this->assertSame(1, $uploads);
    }

    public function test_a_video_found_still_processing_after_an_unclear_answer_is_only_watched(): void
    {
        $status = 'processing';
        $uploads = 0;
        $this->graph(function ($m, $path, $q) use (&$status, &$uploads) {
            if ($m === 'POST') {
                $uploads++;

                throw new ConnectionException('timed out');
            }
            if (str_ends_with($path, '/' . self::PAGE . '/videos')) {
                return [200, ['data' => [['id' => 'vid-9', 'description' => 'Admissions are open.', 'created_time' => now()->toIso8601String(), 'status' => ['video_status' => 'processing']]]]];
            }

            return str_ends_with($path, '/vid-9') ? [200, ['status' => ['video_status' => $status], 'permalink_url' => 'https://www.facebook.com/acme/videos/9/']] : [404, []];
        });
        $post = $this->scheduledPost([$this->connector()], $this->video());

        $this->tick();
        $target = $this->target($post);
        $this->assertSame('pending', $target->status);
        $this->assertSame('vid-9', $target->container_id);

        $status = 'ready';
        $this->travel(3)->minutes();
        $this->tick();
        $this->assertSame('published', $target->refresh()->status);
        $this->assertSame(1, $uploads);
    }

    public function test_a_video_that_never_finishes_is_given_to_a_person_not_failed_and_the_wait_is_one_line_of_history(): void
    {
        config(['social_publishing.video_max_attempts' => 3]);
        $this->graph(fn ($m, $path, $q) => match (true) {
            $m === 'POST' => [200, ['id' => 'vid-3']],
            $m === 'GET' => [200, ['status' => ['video_status' => 'processing']]],
            default => [404, []],
        });
        $post = $this->scheduledPost([$this->connector()], $this->video());

        for ($run = 0; $run < 3; $run++) {
            $this->tick();
            $this->travel(3)->minutes();
        }
        $target = $this->target($post);
        $this->assertSame('needs_check', $target->status);          // Facebook accepted it and may still show it: never "failed"
        $this->assertSame('interrupted', $target->error_code);
        $this->assertSame(1, $this->calls('POST', '/videos'));
        $this->assertSame(1, DB::table('g2g_social_post_events')->where('post_id', $post->id)->where('action', 'retry_later')->count());
    }

    public function test_a_worker_that_died_while_watching_an_accepted_video_looks_again_and_sends_nothing(): void
    {
        $this->graph(fn ($m, $path, $q) => match (true) {
            $m === 'GET' && str_ends_with($path, '/vid-7') && ($q['fields'] ?? '') === 'status' => [200, ['status' => ['video_status' => 'ready']]],
            $m === 'GET' && str_ends_with($path, '/vid-7') => [200, ['permalink_url' => 'https://www.facebook.com/acme/videos/7/']],
            default => [404, []],
        });
        $post = $this->scheduledPost([$this->connector()], $this->video(['status' => 'publishing']));
        SocialPostTarget::where('post_id', $post->id)->update(['status' => 'publishing', 'claim_token' => 'old', 'claimed_at' => now()->subHour(),
            'publish_started_at' => now()->subHour(), 'container_id' => 'vid-7']);

        $result = $this->tick();
        $this->assertSame(1, $result['recovered']);
        $this->assertSame('published', $this->target($post)->status);
        $this->assertSame(0, $this->calls('POST', '/videos'), 'recovery must not upload the video again');
    }

    // ── Instagram Reel ──

    public function test_an_instagram_reel_waits_for_its_container_across_runs_and_the_container_is_made_once(): void
    {
        $container = 'IN_PROGRESS';
        $this->graph(function ($m, $path) use (&$container) {
            return match (true) {
                $m === 'POST' && str_ends_with($path, '/' . self::IG . '/media') => [200, ['id' => 'cont-1']],
                $m === 'GET' && str_ends_with($path, '/cont-1') => [200, ['status_code' => $container]],
                $m === 'POST' && str_ends_with($path, '/media_publish') => [200, ['id' => 'media-1']],
                $m === 'GET' && str_ends_with($path, '/media-1') => [200, ['permalink' => 'https://www.instagram.com/reel/abc/']],
                default => [404, []],
            };
        });
        $post = $this->scheduledPost([$this->connector('instagram_business')], $this->video());

        $this->tick();
        $this->travel(3)->minutes();
        $this->tick();                                                // still processing for two runs in a row
        $target = $this->target($post);
        $this->assertSame('pending', $target->status);
        $this->assertSame('cont-1', $target->container_id);
        $this->assertNull($target->publish_started_at);              // nothing visible has been called yet

        $container = 'FINISHED';
        $this->travel(3)->minutes();
        $this->tick();
        $target->refresh();
        $this->assertSame('published', $target->status);
        $this->assertSame('https://www.instagram.com/reel/abc/', $target->permalink);
        $this->assertSame(1, $this->calls('POST', '/' . self::IG . '/media'), 'the container is reused, never made again');
        $this->assertSame(1, $this->calls('POST', '/media_publish'));
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/' . self::IG . '/media')
            && ($r->data()['media_type'] ?? null) === 'REELS' && ($r->data()['video_url'] ?? null) === self::CLIP && ($r->data()['caption'] ?? null) === 'Admissions are open.'
            && ($r->data()['share_to_feed'] ?? null) === 'true');
    }

    public function test_an_instagram_reel_whose_container_fails_is_failed_with_a_plain_reason(): void
    {
        $this->graph(fn ($m, $path, $q) => match (true) {
            $m === 'POST' && str_ends_with($path, '/media') => [200, ['id' => 'cont-2']],
            $m === 'GET' => [200, ['status_code' => 'ERROR', 'status' => 'Error: Media upload has failed with error code 2207026']],
            default => [404, []],
        });
        $post = $this->scheduledPost([$this->connector('instagram_business')], $this->video());

        $this->tick();
        $target = $this->target($post);
        $this->assertSame('failed', $target->status);
        $this->assertSame('media_rejected', $target->error_code);
        $this->assertStringContainsString('MP4 or MOV', $target->error);
        $this->assertNull($target->container_id);
        $this->assertSame(0, $this->calls('POST', '/media_publish'));
    }

    public function test_an_instagram_video_that_never_finishes_fails_as_media_rejected_after_the_video_attempts(): void
    {
        config(['social_publishing.video_max_attempts' => 3]);
        $this->graph(fn ($m, $path, $q) => match (true) {
            $m === 'POST' => [200, ['id' => 'cont-3']],
            $m === 'GET' => [200, ['status_code' => 'IN_PROGRESS']],
            default => [404, []],
        });
        $post = $this->scheduledPost([$this->connector('instagram_business')], $this->video());

        for ($run = 0; $run < 3; $run++) {
            $this->tick();
            $this->travel(3)->minutes();
        }
        $target = $this->target($post);
        $this->assertSame('failed', $target->status);               // nothing was ever visible, so this one IS a failure
        $this->assertSame('media_rejected', $target->error_code);
        $this->assertSame(1, $this->calls('POST', '/media'));
    }

    // ── the guard on the visible call ──

    public function test_a_worker_that_lost_the_race_to_start_does_not_make_the_visible_call(): void
    {
        $this->graph(function ($m, $path, $q) {
            if ($m === 'POST' && str_ends_with($path, '/media')) {
                return [200, ['id' => 'cont-4']];
            }
            if ($m === 'GET' && str_ends_with($path, '/cont-4')) {
                // While this worker checks the container, another worker writes "publish started" for the same target.
                SocialPostTarget::query()->update(['publish_started_at' => now()]);

                return [200, ['status_code' => 'FINISHED']];
            }

            return [404, []];
        });
        $post = $this->scheduledPost([$this->connector('instagram_business')], $this->video());

        $this->tick();
        $this->assertSame(0, $this->calls('POST', '/media_publish'), 'only the worker that wrote "publish started" may make the visible call');
        $this->assertNotSame('published', $this->target($post)->status);
    }

    // ── plain words for every failure ──

    public static function refusals(): array
    {
        return [
            'expired token (190)' => ['facebook_page', false, 190, 'token_expired'],
            'missing permission (200)' => ['facebook_page', false, 200, 'permission'],
            'blocked as abusive (368)' => ['facebook_page', false, 368, 'content_rejected'],
            'bad words, no file (100)' => ['facebook_page', false, 100, 'content_rejected'],
            'video cannot be fetched (389)' => ['facebook_page', true, 389, 'media_rejected'],
            'bad parameter with a file (100)' => ['facebook_page', true, 100, 'media_rejected'],
            'Instagram unsupported video (352)' => ['instagram_business', true, 352, 'media_rejected'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_leaves_a_plain_word(string $type, bool $withVideo, int $metaCode, string $expected): void
    {
        $connector = $this->connector($type);
        $this->graph(fn ($m, $path, $q) => $m === 'POST' ? [400, ['error' => ['code' => $metaCode, 'message' => 'Refused for a reason']]] : [200, ['data' => []]]);
        $post = $this->scheduledPost([$connector], $withVideo ? $this->video() : []);

        $this->tick();
        $target = $this->target($post);
        $this->assertSame('failed', $target->status);
        $this->assertSame($expected, $target->error_code);
        $this->assertSame($expected === 'token_expired' ? 'expired' : 'granted', $connector->fresh()->publish_status);
    }

    public function test_a_rate_limit_backs_off_then_gives_up_as_rate_limited(): void
    {
        config(['social_publishing.max_attempts' => 3]);
        $this->graph(fn ($m, $path, $q) => [400, ['error' => ['code' => 4, 'message' => 'Application request limit reached']]]);
        $post = $this->scheduledPost([$this->connector()]);

        $this->tick();
        $target = $this->target($post);
        $this->assertSame('pending', $target->status);
        $this->assertNull($target->publish_started_at);              // nothing was posted, so another attempt is allowed
        $this->assertEqualsWithDelta(30, now()->diffInMinutes($target->next_attempt_at, false), 1);

        $this->travel(31)->minutes();
        $this->tick();
        $this->travel(31)->minutes();
        $this->tick();
        $target->refresh();
        $this->assertSame('failed', $target->status);
        $this->assertSame('rate_limited', $target->error_code);
        $this->assertStringContainsString('Gave up after 3 attempts', $target->error);
        $this->assertSame(3, $this->calls('POST', '/feed'));
    }

    // ── the end of the permission ──

    public function test_a_permission_that_ended_by_date_is_refused_before_any_call_and_shows_as_expired(): void
    {
        Http::fake();
        $connector = $this->connector('facebook_page', ['publish_expires_at' => now()->subMinute()->toDateTimeString()]);
        $post = $this->scheduledPost([$connector]);

        $this->tick();
        $target = $this->target($post);
        $this->assertSame('failed', $target->status);
        $this->assertSame('token_expired', $target->error_code);
        $this->assertSame('expired', $connector->fresh()->publish_status);   // the screens now say "Renew publishing"
        Http::assertNothingSent();
    }

    public function test_a_permission_already_marked_expired_is_refused_as_token_expired_not_as_never_enabled(): void
    {
        Http::fake();
        $connector = $this->connector('facebook_page', ['publish_status' => 'expired']);
        $post = $this->scheduledPost([$connector]);

        $this->tick();
        $this->assertSame('token_expired', $this->target($post)->error_code);
        Http::assertNothingSent();
    }

    public function test_a_permission_that_ends_later_still_publishes(): void
    {
        $this->graph(fn ($m, $path, $q) => $m === 'POST' ? [200, ['id' => self::PAGE . '_1']] : [200, ['permalink_url' => 'https://www.facebook.com/acme/posts/1']]);
        $connector = $this->connector('facebook_page', ['publish_expires_at' => now()->addDays(10)->toDateTimeString()]);
        $post = $this->scheduledPost([$connector]);

        $this->tick();
        $this->assertSame('published', $this->target($post)->status);
        $this->assertSame('granted', $connector->fresh()->publish_status);
    }

    public function test_never_enabled_publishing_is_labelled_not_enabled(): void
    {
        Http::fake();
        $connector = $this->connector('facebook_page', ['publish_status' => null, 'publish_account_id' => null, 'publish_credentials' => null]);
        $post = $this->scheduledPost([$connector]);

        $this->tick();
        $this->assertSame('not_enabled', $this->target($post)->error_code);
        Http::assertNothingSent();
    }

    // ── a host that has not run the round-2 migration yet ──

    public function test_a_host_without_the_error_code_column_still_publishes_and_fails_without_a_crash(): void
    {
        Schema::table('g2g_social_post_targets', fn ($table) => $table->dropColumn('error_code'));
        $this->graph(fn ($m, $path, $q) => [400, ['error' => ['code' => 100, 'message' => 'Bad link']]]);
        $post = $this->scheduledPost([$this->connector()]);

        $this->tick();
        $this->assertSame('failed', $this->target($post)->status);
    }

    // ── where the platform's API lives ──

    public function test_the_meta_address_comes_from_the_configuration(): void
    {
        config(['social_publishing.meta_graph_base' => 'http://stand-in.test:9911/meta/']);
        Http::fake([
            'stand-in.test:9911/*' => fn (HttpRequest $r) => $r->method() === 'POST' ? Http::response(['id' => self::PAGE . '_5']) : Http::response(['permalink_url' => 'https://www.facebook.com/acme/posts/5']),
        ]);
        $post = $this->scheduledPost([$this->connector()]);

        $this->tick();
        $this->assertSame('published', $this->target($post)->status);
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'http://stand-in.test:9911/meta/v26.0/' . self::PAGE . '/feed'));
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'graph.facebook.com'));
    }

    public function test_a_video_upload_goes_to_the_configured_address_too(): void
    {
        config(['social_publishing.meta_graph_base' => 'http://stand-in.test:9911/meta']);
        Http::fake(['stand-in.test:9911/*' => Http::response(['id' => 'vid-5', 'status' => ['video_status' => 'ready']])]);
        $post = $this->scheduledPost([$this->connector()], $this->video());

        $this->tick();
        $this->assertSame('published', $this->target($post)->status);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === 'http://stand-in.test:9911/meta/v26.0/' . self::PAGE . '/videos');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'graph.facebook.com'));
    }

    public function test_instagram_explains_a_container_error_in_plain_words(): void
    {
        $meta = app(MetaPublisher::class);
        $this->assertStringContainsString('MP4 or MOV', $meta->containerProblem('Error: Media upload has failed with error code 2207026', true));
        $this->assertStringContainsString('3 seconds to 15 minutes', $meta->containerProblem(null, true));
        $this->assertStringContainsString('over 8 MB', $meta->containerProblem('2207004', false));
        $this->assertStringContainsString('JPEG', $meta->containerProblem(null, false));
    }
}
