<?php

namespace Tests\Feature;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Social\SocialPost;
use App\Domain\Social\SocialPostTarget;
use App\Domain\Social\SocialPublisher;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What YouTube refuses always ends in one plain word the screens can act on, the permission's end is honoured, and the upload addresses come from the configuration.
 * Google is never reachable from here: every request is faked, and a request that was not faked fails the test.
 */
class SocialYouTubePublishingTest extends TestCase
{
    private const CHANNEL = 'UCacme000000000000000000';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Storage::fake('digitalocean');
        config([
            'social_publishing.disk' => 'digitalocean', 'social_publishing.max_attempts' => 5, 'social_publishing.video_max_attempts' => 6,
            'social_publishing.youtube_api_base' => 'https://www.googleapis.com', 'social_publishing.youtube_upload_base' => 'https://www.googleapis.com',
            'signals_connectors.google.client_id' => '123456789012-abc.apps.googleusercontent.com', 'signals_connectors.google.client_secret' => 'GOCSPX-abcdefghijklmnop',
        ]);
        foreach (['2026_11_04_120000_create_g2g_data_connector_tables', '2026_11_04_140000_extend_g2g_data_connectors_for_social_sync',
            '2027_02_06_090000_create_g2g_social_publishing_tables', '2027_02_06_090200_add_youtube_to_social_publishing',
            '2027_02_07_090000_extend_social_publishing_for_video_and_calendar'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        Storage::disk('digitalocean')->put('public/g2g_social/1/clip.mp4', str_repeat('v', 3000));
    }

    private function channel(string $accessEnds = '+30 days'): DataConnector
    {
        return DataConnector::create([
            'sub_institute_id' => 1, 'type' => 'youtube', 'name' => 'youtube', 'product_key' => 'p', 'external_account_id' => self::CHANNEL, 'account_name' => 'Acme TV',
            'connection_status' => 'connected', 'credentials' => ['access_token' => 'read-token', 'refresh_token' => 'read-refresh'],
            'publish_status' => 'granted', 'publish_account_id' => self::CHANNEL,
            'publish_credentials' => ['access_token' => 'yt-token', 'refresh_token' => 'yt-refresh', 'access_expires_at' => now()->modify($accessEnds)->toIso8601String()],
        ]);
    }

    private function scheduledVideo(DataConnector $channel): SocialPost
    {
        $post = SocialPost::create([
            'sub_institute_id' => 1, 'message' => 'Come and see.', 'title' => 'Open day', 'made_for_kids' => false, 'status' => 'scheduled', 'created_by' => 5, 'approved_by' => 5,
            'approved_at' => now()->subHour(), 'scheduled_for' => now()->subMinute(),
            'media_kind' => 'video', 'media_path' => 'public/g2g_social/1/clip.mp4', 'media_url' => 'https://cdn.test/clip.mp4', 'media_mime' => 'video/mp4',
            'media_hash' => str_repeat('a', 64), 'media_size' => 3000, 'media_duration_ms' => 20000,
        ]);
        SocialPostTarget::create([
            'sub_institute_id' => 1, 'post_id' => $post->id, 'connector_id' => $channel->id, 'platform' => 'youtube', 'external_account_id' => self::CHANNEL,
            'account_name' => 'Acme TV', 'status' => 'pending',
        ]);
        $post->forceFill(['approved_hash' => $post->contentHash()])->save();

        return $post;
    }

    private function target(SocialPost $post): SocialPostTarget
    {
        return SocialPostTarget::where('post_id', $post->id)->firstOrFail();
    }

    private function tick(): array
    {
        return app(SocialPublisher::class)->publishDue();
    }

    private static function why(string $reason): array
    {
        return ['error' => ['code' => 400, 'message' => 'YouTube said no.', 'errors' => [['reason' => $reason]]]];
    }

    public static function refusals(): array
    {
        return [
            'the permission ended (401)' => [401, self::why('authError'), 'token_expired', 'expired'],
            'not allowed to upload (403)' => [403, self::why('forbidden'), 'permission', 'granted'],
            'a title or description YouTube will not take' => [400, self::why('invalidTitle'), 'content_rejected', 'granted'],
            'a file YouTube will not take' => [400, self::why('mediaBodyRequired'), 'media_rejected', 'granted'],
            'any other refusal' => [400, self::why('badRequest'), 'other', 'granted'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_ends_in_one_plain_word_and_not_a_byte_is_uploaded(int $status, array $body, string $code, string $connectorAfter): void
    {
        $sent = [];
        Http::fake(function (HttpRequest $r) use (&$sent, $status, $body) {
            $sent[] = $r->method() . ' ' . $r->url();

            return Http::response($body, $status);
        });
        $channel = $this->channel();
        $post = $this->scheduledVideo($channel);

        $this->tick();

        $target = $this->target($post);
        $this->assertSame(['failed', $code], [$target->status, $target->error_code]);
        $this->assertNull($target->publish_started_at);
        $this->assertNull($target->upload_url);
        $this->assertSame($connectorAfter, $channel->fresh()->publish_status, 'only the end of the permission switches publishing off');
        $this->assertCount(1, $sent, 'only the opening of the upload session was tried');
        $this->assertStringContainsString('uploadType=resumable', $sent[0]);
        $this->assertSame('failed', $post->fresh()->status);
    }

    public function test_the_upload_limit_waits_an_hour_between_tries_and_gives_up_as_rate_limited_never_as_unknown(): void
    {
        $sent = 0;
        Http::fake(function () use (&$sent) {
            $sent++;

            return Http::response(self::why('quotaExceeded'), 403);
        });
        $post = $this->scheduledVideo($this->channel());

        $this->tick();
        $target = $this->target($post);
        $this->assertSame('pending', $target->status);
        $this->assertEqualsWithDelta(60, now()->diffInMinutes($target->next_attempt_at, false), 1);

        $this->tick();   // the same minute: not looked at again before the hour is over
        $this->assertSame(1, $sent);

        for ($hours = 0; $hours < 8; $hours++) {
            $this->travel(61)->minutes();
            $this->tick();
        }

        $target = $this->target($post);
        $this->assertSame(['failed', 'rate_limited'], [$target->status, $target->error_code]);
        $this->assertSame(6, $sent, 'one try per video attempt, then it is given up');
    }

    public function test_google_ending_the_grant_is_the_end_of_the_permission_and_nothing_is_uploaded(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
        $channel = $this->channel('-1 minute');   // the hour's access token has run out, so it is renewed first
        $post = $this->scheduledVideo($channel);

        $this->tick();

        $target = $this->target($post);
        $this->assertSame(['failed', 'token_expired'], [$target->status, $target->error_code]);
        $this->assertSame('expired', $channel->fresh()->publish_status);
        Http::assertSentCount(1);
    }

    public function test_a_permission_that_ended_by_date_is_refused_before_any_call(): void
    {
        Http::fake();
        $channel = $this->channel();
        $channel->forceFill(['publish_expires_at' => now()->subDay()])->save();
        $post = $this->scheduledVideo($channel);

        $this->tick();

        $this->assertSame(['failed', 'token_expired'], [$this->target($post)->status, $this->target($post)->error_code]);
        $this->assertSame('expired', $channel->fresh()->publish_status);
        Http::assertNothingSent();
    }

    public function test_the_upload_addresses_come_from_the_configuration_and_google_itself_is_never_called(): void
    {
        config(['social_publishing.youtube_upload_base' => 'http://stand-in.test:9912/yt/']);
        $session = 'http://stand-in.test:9912/yt/upload/session/1';
        $calls = [];
        Http::fake(function (HttpRequest $r) use (&$calls, $session) {
            $calls[] = $r->method() . ' ' . $r->url();
            if (str_contains($r->url(), 'uploadType=resumable')) {
                return Http::response('', 200, ['Location' => $session]);
            }

            return Http::response(['id' => 'vid12345'], 201);
        });
        $post = $this->scheduledVideo($this->channel());

        $this->tick();

        $target = $this->target($post);
        $this->assertSame('published', $target->status);
        $this->assertSame('https://www.youtube.com/watch?v=vid12345', $target->permalink);
        $this->assertNull($target->upload_url, 'a finished upload forgets its session');
        $this->assertSame(['POST http://stand-in.test:9912/yt/upload/youtube/v3/videos?uploadType=resumable&part=snippet%2Cstatus', 'PUT ' . $session], $calls);
    }

    public function test_an_upload_address_that_is_neither_googles_nor_the_configured_one_never_gets_the_token(): void
    {
        $calls = [];
        Http::fake(function (HttpRequest $r) use (&$calls) {
            $calls[] = $r->method() . ' ' . $r->url();

            return Http::response('', 200, ['Location' => 'https://evil.example.com/steal']);
        });
        $post = $this->scheduledVideo($this->channel());

        $this->tick();

        $this->assertCount(1, $calls, 'the token was not sent to the foreign address');
        $this->assertNotSame('published', $this->target($post)->status);
        $this->assertNull($this->target($post)->upload_url);
    }
}
