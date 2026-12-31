<?php

namespace Tests\Feature;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Social\SocialPost;
use App\Domain\Social\SocialPostTarget;
use App\Domain\Social\SocialPublishAccess;
use App\Domain\Social\SocialPublisher;
use App\Http\Controllers\Api\Signals\DataConnectorController;
use App\Models\auth\tbluserModel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LinkedIn company pages: text, link, picture, video, the safety of the visible call, the end of the permission, and the "Enable publishing" sign-in.
 * LinkedIn is always faked here (a stand-in answers every call): nothing in this file can reach a real account.
 */
class SocialLinkedInPublishingTest extends TestCase
{
    private const ORG = '987654';
    private const CALLBACK = 'https://api.example.test/api/signals/ingestion/connectors/oauth/linkedin/callback';

    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Storage::fake('digitalocean');
        config([
            'social_publishing.disk' => 'digitalocean', 'social_publishing.max_attempts' => 5, 'social_publishing.video_max_attempts' => 6,
            'social_publishing.container_polls' => 2, 'social_publishing.stale_minutes' => 15,
            'social_publishing.linkedin_api_base' => 'https://api.linkedin.com',
            'signals_connectors.linkedin.version' => '202610', 'signals_connectors.linkedin.client_id' => 'abcd1234efgh', 'signals_connectors.linkedin.client_secret' => 'secret-secret-1',
            'signals_connectors.linkedin.redirect_uri' => self::CALLBACK,
            'signals_connectors.linkedin.publish_scopes' => ['r_organization_social', 'w_organization_social'],
        ]);

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
        });
        DB::table('tbluserprofilemaster')->insert(['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator']);
        foreach (['2026_11_04_120000_create_g2g_data_connector_tables', '2026_11_04_140000_extend_g2g_data_connectors_for_social_sync',
            '2027_02_06_090000_create_g2g_social_publishing_tables', '2027_02_07_090000_extend_social_publishing_for_video_and_calendar'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        Cache::flush();
        $this->admin = DB::table('tbluser')->insertGetId(['user_name' => 'admin', 'sub_institute_id' => 1, 'user_profile_id' => 1]);
    }

    // ── helpers ──

    private function linkedin(array $extra = []): DataConnector
    {
        return DataConnector::create($extra + [
            'sub_institute_id' => 1, 'type' => 'linkedin', 'name' => 'LinkedIn', 'product_key' => 'p', 'external_account_id' => self::ORG, 'account_name' => 'Acme Schools',
            'connection_status' => 'connected', 'credentials' => ['access_token' => 'read-token', 'expires_at' => now()->addDays(30)->toIso8601String()],
            'schedule_enabled' => true, 'next_sync_at' => now()->addHour()->toDateTimeString(),
            'publish_status' => 'granted', 'publish_account_id' => self::ORG,
            'publish_credentials' => ['access_token' => 'li-token', 'expires_at' => now()->addDays(30)->toIso8601String()],
            'publish_expires_at' => now()->addDays(30)->toDateTimeString(),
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

    private function picture(array $extra = []): array
    {
        Storage::disk('digitalocean')->put('public/g2g_social/1/pic.jpg', 'JPEGDATA');

        return $extra + ['media_kind' => 'image', 'media_path' => 'public/g2g_social/1/pic.jpg', 'media_url' => 'https://cdn.example.com/pic.jpg', 'media_mime' => 'image/jpeg',
            'media_hash' => str_repeat('b', 64), 'media_size' => 8];
    }

    /** A 25 byte "video" so the parts can be checked byte for byte. */
    private function clip(array $extra = []): array
    {
        Storage::disk('digitalocean')->put('public/g2g_social/1/clip.mp4', 'ABCDEFGHIJKLMNOPQRSTUVWXY');

        return $extra + ['media_kind' => 'video', 'media_path' => 'public/g2g_social/1/clip.mp4', 'media_url' => 'https://cdn.example.com/clip.mp4', 'media_mime' => 'video/mp4',
            'media_hash' => str_repeat('c', 64), 'media_size' => 25, 'media_duration_ms' => 20000];
    }

    private function tick(): array
    {
        return app(SocialPublisher::class)->publishDue();
    }

    private function target(SocialPost $post): SocialPostTarget
    {
        return SocialPostTarget::where('post_id', $post->id)->orderBy('id')->firstOrFail();
    }

    /**
     * A stand-in for LinkedIn. The state object says how it answers; everything it was asked is in ->seen as [key, Request], and anything it did not expect in ->unexpected.
     * Keys look like "POST api.linkedin.com/rest/posts" (an action is appended: "?action=initializeUpload").
     */
    private function standIn(array $with = []): object
    {
        $s = (object) ($with + [
            'asset' => 'AVAILABLE', 'assetHttp' => 200, 'putHttp' => null, 'reason' => null, 'create' => 201, 'createBody' => [], 'postId' => 'urn:li:share:7001', 'found' => [],
            'etags' => ['"etag-a"', 'etag-b', '"etag-c"'], 'parts' => null, 'refresh' => [200, ['access_token' => 'li-token-2', 'expires_in' => 5184000, 'refresh_token' => 'refresh-1', 'refresh_token_expires_in' => 31000000]],
            'seen' => [], 'unexpected' => [], 'n' => [],
        ]);
        $s->parts ??= [
            ['firstByte' => 0, 'lastByte' => 9, 'uploadUrl' => 'https://www.linkedin.com/dms-uploads/VID1/uploadedVideo?part=0'],
            ['firstByte' => 10, 'lastByte' => 19, 'uploadUrl' => 'https://www.linkedin.com/dms-uploads/VID1/uploadedVideo?part=1'],
            ['firstByte' => 20, 'lastByte' => 24, 'uploadUrl' => 'https://www.linkedin.com/dms-uploads/VID1/uploadedVideo?part=2'],
        ];
        Http::fake(function (HttpRequest $r) use ($s) {
            $url = $r->url();
            $host = (string) parse_url($url, PHP_URL_HOST);
            $path = (string) parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            $key = $r->method() . ' ' . $host . $path . (isset($q['action']) ? '?action=' . $q['action'] : '');
            $s->seen[] = [$key, $r];
            $s->n[$key] = ($s->n[$key] ?? 0) + 1;
            $on = fn (string $wanted) => $key === $wanted;
            $starts = fn (string $prefix) => str_starts_with($key, $prefix);

            return match (true) {
                $on('POST api.linkedin.com/rest/images?action=initializeUpload') => Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/IMG1/uploaded-image/0?x=1', 'image' => 'urn:li:image:IMG1', 'uploadUrlExpiresAt' => 1]]),
                $on('PUT www.linkedin.com/dms-uploads/IMG1/uploaded-image/0') => Http::response('', $s->putHttp ?? 201),
                $starts('GET api.linkedin.com/rest/images/') => $s->assetHttp !== 200
                    ? Http::response(['message' => $s->assetHttp === 404 ? 'Could not find entity' : 'ACCESS_DENIED', 'status' => $s->assetHttp], $s->assetHttp)
                    : Http::response(['status' => $s->asset, 'id' => 'urn:li:image:IMG1']),
                $on('POST api.linkedin.com/rest/videos?action=initializeUpload') => Http::response(['value' => ['video' => 'urn:li:video:VID1', 'uploadToken' => 'tok', 'uploadUrlsExpireAt' => 1, 'uploadInstructions' => $s->parts]]),
                $on('PUT www.linkedin.com/dms-uploads/VID1/uploadedVideo') => ($s->putHttp ?? 200) >= 400
                    ? Http::response(['message' => 'The upload address has expired'], $s->putHttp)
                    : Http::response('', 200, ['ETag' => $s->etags[(int) ($q['part'] ?? 0)] ?? '']),
                $on('POST api.linkedin.com/rest/videos?action=finalizeUpload') => Http::response([]),
                $starts('GET api.linkedin.com/rest/videos/') => Http::response(['status' => $s->asset, 'id' => 'urn:li:video:VID1'] + ($s->reason ? ['processingFailureReason' => $s->reason] : [])),
                $on('POST api.linkedin.com/rest/posts') => $s->create instanceof \Throwable
                    ? throw $s->create
                    : Http::response($s->createBody, $s->create, $s->create === 201 ? ['x-restli-id' => $s->postId] : []),
                $on('GET api.linkedin.com/rest/posts') => Http::response(['elements' => $s->found]),
                $on('POST www.linkedin.com/oauth/v2/accessToken') => Http::response($s->refresh[1], $s->refresh[0]),
                default => tap(Http::response(['message' => 'unexpected'], 418), fn () => $s->unexpected[] = $key),
            };
        });

        return $s;
    }

    /** @return list<HttpRequest> */
    private function requests(object $s, string $key): array
    {
        return array_values(array_map(fn ($pair) => $pair[1], array_filter($s->seen, fn ($pair) => $pair[0] === $key)));
    }

    private function times(object $s, string $key): int
    {
        return $s->n[$key] ?? 0;
    }

    // ── text, link, picture, video ──

    public function test_a_text_post_is_sent_with_the_documented_body_headers_and_escaped_words(): void
    {
        $s = $this->standIn();
        $post = $this->scheduledPost([$this->linkedin()], ['message' => "Admissions (2027) are open: apply @ acme.edu #now\nSecond line"]);

        $this->tick();

        $sent = $this->requests($s, 'POST api.linkedin.com/rest/posts');
        $this->assertCount(1, $sent);
        $body = $sent[0]->data();
        $this->assertSame('urn:li:organization:' . self::ORG, $body['author']);
        // A # that starts a word is a real hashtag and stays bare; every other reserved character is escaped.
        $this->assertSame("Admissions \\(2027\\) are open: apply \\@ acme.edu #now\nSecond line", $body['commentary']);
        $this->assertSame('PUBLIC', $body['visibility']);
        $this->assertSame(['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []], $body['distribution']);
        $this->assertSame('PUBLISHED', $body['lifecycleState']);
        $this->assertFalse($body['isReshareDisabledByAuthor']);
        $this->assertArrayNotHasKey('content', $body);
        $this->assertTrue($sent[0]->hasHeader('Authorization', 'Bearer li-token'));
        $this->assertTrue($sent[0]->hasHeader('Linkedin-Version', '202610'));
        $this->assertTrue($sent[0]->hasHeader('X-Restli-Protocol-Version', '2.0.0'));
        $target = $this->target($post);
        $this->assertSame('published', $target->status);
        $this->assertSame('urn:li:share:7001', $target->external_post_id);
        $this->assertSame('https://www.linkedin.com/feed/update/urn:li:share:7001/', $target->permalink);
        $this->assertNull($target->error_code);
        $this->assertSame('published', $post->fresh()->status);
        $this->assertSame([], $s->unexpected);
    }

    public function test_a_link_with_no_file_becomes_a_link_card_and_stays_out_of_the_words(): void
    {
        $s = $this->standIn();
        $this->scheduledPost([$this->linkedin()], ['link_url' => 'https://www.acme.edu/admissions?year=2027']);

        $this->tick();

        $body = $this->requests($s, 'POST api.linkedin.com/rest/posts')[0]->data();
        $this->assertSame('Admissions are open.', $body['commentary']);
        $this->assertSame(['article' => ['source' => 'https://www.acme.edu/admissions?year=2027', 'title' => 'acme.edu']], $body['content']);
        $this->assertSame([], $s->unexpected);
    }

    public function test_a_picture_is_registered_sent_with_the_token_checked_and_then_posted(): void
    {
        $s = $this->standIn();
        $post = $this->scheduledPost([$this->linkedin()], $this->picture(['link_url' => 'https://acme.edu/a_b']));

        $this->tick();

        $this->assertSame(['POST api.linkedin.com/rest/images?action=initializeUpload', 'PUT www.linkedin.com/dms-uploads/IMG1/uploaded-image/0',
            'GET api.linkedin.com/rest/images/urn%3Ali%3Aimage%3AIMG1', 'POST api.linkedin.com/rest/posts'], array_column($s->seen, 0));
        $this->assertSame(['initializeUploadRequest' => ['owner' => 'urn:li:organization:' . self::ORG]], $this->requests($s, 'POST api.linkedin.com/rest/images?action=initializeUpload')[0]->data());
        $put = $this->requests($s, 'PUT www.linkedin.com/dms-uploads/IMG1/uploaded-image/0')[0];
        $this->assertSame('JPEGDATA', $put->body());
        $this->assertTrue($put->hasHeader('Authorization', 'Bearer li-token'), 'LinkedIn wants the token on a picture upload');
        $body = $this->requests($s, 'POST api.linkedin.com/rest/posts')[0]->data();
        $this->assertSame(['media' => ['id' => 'urn:li:image:IMG1']], $body['content']);
        $this->assertSame("Admissions are open.\n\nhttps://acme.edu/a\\_b", $body['commentary']);   // with a file the link goes in the words, escaped like the rest
        $target = $this->target($post);
        $this->assertSame('published', $target->status);
        $this->assertSame('urn:li:image:IMG1', $target->container_id);
        $this->assertSame([], $s->unexpected);
    }

    public function test_a_video_is_sent_in_the_parts_linkedin_asks_for_finalised_with_their_etags_and_posted_when_available(): void
    {
        $s = $this->standIn(['asset' => 'PROCESSING']);
        $post = $this->scheduledPost([$this->linkedin()], $this->clip());

        $this->tick();                                               // sent and finalised, LinkedIn is still processing
        $target = $this->target($post);
        $this->assertSame('pending', $target->status);
        $this->assertSame('urn:li:video:VID1', $target->container_id);
        $this->assertNull($target->publish_started_at);              // nothing visible yet
        $this->assertSame(0, $this->times($s, 'POST api.linkedin.com/rest/posts'));
        $this->assertSame(['initializeUploadRequest' => ['owner' => 'urn:li:organization:' . self::ORG, 'fileSizeBytes' => 25, 'uploadCaptions' => false, 'uploadThumbnail' => false]],
            $this->requests($s, 'POST api.linkedin.com/rest/videos?action=initializeUpload')[0]->data());
        $puts = $this->requests($s, 'PUT www.linkedin.com/dms-uploads/VID1/uploadedVideo');
        $this->assertSame(['ABCDEFGHIJ', 'KLMNOPQRST', 'UVWXY'], array_map(fn (HttpRequest $r) => $r->body(), $puts));
        foreach ($puts as $put) {
            $this->assertFalse($put->hasHeader('Authorization'), 'LinkedIn refuses the token on a video upload');
            $this->assertSame('application/octet-stream', $put->header('Content-Type')[0]);
        }
        $this->assertSame(['finalizeUploadRequest' => ['video' => 'urn:li:video:VID1', 'uploadToken' => 'tok', 'uploadedPartIds' => ['etag-a', 'etag-b', 'etag-c']]],
            $this->requests($s, 'POST api.linkedin.com/rest/videos?action=finalizeUpload')[0]->data());

        $s->asset = 'AVAILABLE';
        $this->travel(3)->minutes();
        $this->tick();

        $this->assertSame('published', $target->refresh()->status);
        $this->assertSame(['media' => ['id' => 'urn:li:video:VID1']], $this->requests($s, 'POST api.linkedin.com/rest/posts')[0]->data()['content']);
        $this->assertSame(1, $this->times($s, 'POST api.linkedin.com/rest/videos?action=initializeUpload'));
        $this->assertSame(3, $this->times($s, 'PUT www.linkedin.com/dms-uploads/VID1/uploadedVideo'));
        $this->assertSame(1, $this->times($s, 'POST api.linkedin.com/rest/videos?action=finalizeUpload'));
        $this->assertSame(1, $this->times($s, 'POST api.linkedin.com/rest/posts'));
        $this->assertSame([], $s->unexpected);
    }

    public function test_nothing_is_uploaded_twice_when_a_run_stops_between_the_steps(): void
    {
        $s = $this->standIn(['asset' => 'PROCESSING']);
        $post = $this->scheduledPost([$this->linkedin()], $this->picture());

        $this->tick();                                               // uploaded, but LinkedIn has not finished with the picture
        $this->assertSame('urn:li:image:IMG1', $this->target($post)->container_id);
        $s->asset = 'AVAILABLE';
        $this->travel(3)->minutes();
        $this->tick();

        $this->assertSame('published', $this->target($post)->status);
        $this->assertSame(1, $this->times($s, 'POST api.linkedin.com/rest/images?action=initializeUpload'), 'the picture is registered once');
        $this->assertSame(1, $this->times($s, 'PUT www.linkedin.com/dms-uploads/IMG1/uploaded-image/0'), 'and sent once');
        $this->assertSame(1, $this->times($s, 'POST api.linkedin.com/rest/posts'));
    }

    public function test_a_video_linkedin_cannot_process_is_failed_as_media_rejected_with_its_reason(): void
    {
        $s = $this->standIn(['asset' => 'PROCESSING_FAILED', 'reason' => 'Unsupported codec']);
        $post = $this->scheduledPost([$this->linkedin()], $this->clip());

        $this->tick();

        $target = $this->target($post);
        $this->assertSame('failed', $target->status);
        $this->assertSame('media_rejected', $target->error_code);
        $this->assertStringContainsString('Unsupported codec', $target->error);
        $this->assertNull($target->container_id);                    // a retry sends the file again
        $this->assertSame(0, $this->times($s, 'POST api.linkedin.com/rest/posts'));
    }

    public function test_an_upload_the_platform_forgot_is_sent_again_on_the_next_run(): void
    {
        $s = $this->standIn(['assetHttp' => 404]);
        $post = $this->scheduledPost([$this->linkedin()], $this->picture());
        SocialPostTarget::where('post_id', $post->id)->update(['container_id' => 'urn:li:image:GONE']);

        $this->tick();

        $target = $this->target($post);
        $this->assertSame('pending', $target->status);
        $this->assertNull($target->container_id);                    // the next run registers and sends the picture again
        $this->assertNull($target->publish_started_at);
        $this->assertSame(0, $this->times($s, 'POST api.linkedin.com/rest/posts'));
    }

    public function test_a_file_that_cannot_be_read_from_storage_is_tried_again_not_failed(): void
    {
        $s = $this->standIn();
        // The file was never put on the disk: storage may be down for a moment, and nothing was posted, so the target waits and tries again.
        $post = $this->scheduledPost([$this->linkedin()], ['media_kind' => 'image', 'media_path' => 'public/g2g_social/1/missing.jpg', 'media_url' => 'https://cdn.example.com/missing.jpg',
            'media_mime' => 'image/jpeg', 'media_hash' => str_repeat('d', 64), 'media_size' => 8]);

        $this->tick();

        $target = $this->target($post);
        $this->assertSame('pending', $target->status);
        $this->assertStringContainsString('could not be read from storage', $target->error);
        $this->assertSame([], $s->seen);
    }

    public function test_a_status_read_that_linkedin_refuses_is_a_permission_problem_not_a_wait(): void
    {
        $s = $this->standIn(['assetHttp' => 403]);
        $post = $this->scheduledPost([$this->linkedin()], $this->picture());

        $this->tick();

        $target = $this->target($post);
        $this->assertSame('failed', $target->status);
        $this->assertSame('permission', $target->error_code);
        $this->assertSame(0, $this->times($s, 'POST api.linkedin.com/rest/posts'));
    }

    public function test_an_expired_upload_address_is_not_the_persons_permission_and_the_upload_starts_again(): void
    {
        $s = $this->standIn(['putHttp' => 401]);                     // the address LinkedIn gave for a video part has run out
        $connector = $this->linkedin();
        $post = $this->scheduledPost([$connector], $this->clip());

        $this->tick();

        $target = $this->target($post);
        $this->assertSame('pending', $target->status);              // tried again on the next run, from the start
        $this->assertNull($target->error_code);
        $this->assertNull($target->container_id);
        $this->assertSame('granted', $connector->fresh()->publish_status, 'the permission itself is fine');
        $this->assertSame(1, $this->times($s, 'PUT www.linkedin.com/dms-uploads/VID1/uploadedVideo'));
        $this->assertSame(0, $this->times($s, 'POST api.linkedin.com/rest/posts'));
    }

    public function test_a_picture_upload_refused_for_the_token_is_a_renewal_problem(): void
    {
        $s = $this->standIn(['putHttp' => 401]);                     // the picture upload carries the token, so a 401 here IS the permission
        $connector = $this->linkedin();
        $post = $this->scheduledPost([$connector], $this->picture());

        $this->tick();

        $target = $this->target($post);
        $this->assertSame('failed', $target->status);
        $this->assertSame('token_expired', $target->error_code);
        $this->assertSame('expired', $connector->fresh()->publish_status);
        $this->assertSame(0, $this->times($s, 'POST api.linkedin.com/rest/posts'));
    }

    // ── the visible call is never repeated ──

    private static function littleOf(string $words): string
    {
        return \App\Domain\Social\LinkedInPublisher::escape($words);
    }

    public function test_an_unclear_answer_to_the_post_call_finds_the_post_and_never_posts_twice(): void
    {
        $s = $this->standIn(['create' => new ConnectionException('timed out')]);
        $post = $this->scheduledPost([$this->linkedin()], ['message' => 'Admissions (2027) are open']);
        $s->found = [['id' => 'urn:li:share:7002', 'author' => 'urn:li:organization:' . self::ORG, 'lifecycleState' => 'PUBLISHED',
            'commentary' => self::littleOf('Admissions (2027) are open'), 'createdAt' => now()->getTimestamp() * 1000]];

        $this->tick();

        $target = $this->target($post);
        $this->assertSame('published', $target->status);
        $this->assertSame('urn:li:share:7002', $target->external_post_id);
        $this->assertSame(1, $this->times($s, 'POST api.linkedin.com/rest/posts'));
        $finder = $this->requests($s, 'GET api.linkedin.com/rest/posts')[0];
        $this->assertTrue($finder->hasHeader('X-RestLi-Method', 'FINDER'));
        parse_str((string) parse_url($finder->url(), PHP_URL_QUERY), $query);
        $this->assertSame(['author' => 'urn:li:organization:' . self::ORG, 'q' => 'author'], array_intersect_key($query, ['author' => 1, 'q' => 1]));
    }

    public function test_a_post_that_is_not_found_after_an_unclear_answer_waits_for_a_person_and_is_never_sent_again(): void
    {
        $s = $this->standIn(['create' => 502, 'createBody' => ['message' => 'Bad gateway']]);
        $post = $this->scheduledPost([$this->linkedin()]);

        $this->tick();
        $target = $this->target($post);
        $this->assertSame('needs_check', $target->status);
        $this->assertSame('interrupted', $target->error_code);

        $this->travel(2)->hours();
        $this->tick();
        $this->assertSame(1, $this->times($s, 'POST api.linkedin.com/rest/posts'), 'an unclear answer must never be sent again');
    }

    public function test_a_write_conflict_is_an_unclear_answer_too(): void
    {
        $s = $this->standIn(['create' => 409, 'createBody' => ['message' => 'A write conflict occurred. Retry the request.']]);
        $post = $this->scheduledPost([$this->linkedin()]);

        $this->tick();
        $this->travel(2)->hours();
        $this->tick();

        $this->assertSame('needs_check', $this->target($post)->status);
        $this->assertSame(1, $this->times($s, 'POST api.linkedin.com/rest/posts'), 'even a documented "retry" is not repeated: a person checks the page first');
    }

    public function test_a_worker_that_died_after_starting_is_looked_up_never_repeated(): void
    {
        $s = $this->standIn();
        $post = $this->scheduledPost([$this->linkedin()], ['status' => 'publishing']);
        SocialPostTarget::where('post_id', $post->id)->update(['status' => 'publishing', 'claim_token' => 'old', 'claimed_at' => now()->subHour(), 'publish_started_at' => now()->subHour()]);

        $this->tick();

        $this->assertSame('needs_check', $this->target($post)->status);
        $this->assertSame(0, $this->times($s, 'POST api.linkedin.com/rest/posts'));
    }

    // ── plain words for every failure ──

    public static function refusals(): array
    {
        return [
            'token no longer accepted' => [401, ['message' => 'Invalid access token', 'status' => 401], 'token_expired'],
            'no permission to post as the page' => [403, ['message' => 'ACCESS_DENIED', 'status' => 403], 'permission'],
            'duplicate words' => [422, ['message' => 'Content is a duplicate of urn:li:share:123', 'status' => 422], 'content_rejected'],
            'bad picture reference' => [400, ['message' => 'Invalid image urn:li:image:X for media id', 'status' => 400], 'media_rejected'],
            'version no longer supported' => [426, ['message' => 'Version header is deprecated', 'status' => 426], 'other'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_leaves_a_plain_word_and_is_not_repeated(int $status, array $body, string $expected): void
    {
        $s = $this->standIn(['create' => $status, 'createBody' => $body]);
        $connector = $this->linkedin();
        $post = $this->scheduledPost([$connector]);

        $this->tick();

        $target = $this->target($post);
        $this->assertSame('failed', $target->status);
        $this->assertSame($expected, $target->error_code);
        $this->assertSame($expected === 'token_expired' ? 'expired' : 'granted', $connector->fresh()->publish_status);
        $this->assertSame(1, $this->times($s, 'POST api.linkedin.com/rest/posts'));
    }

    public function test_the_daily_limit_backs_off_an_hour_at_a_time_then_gives_up_as_rate_limited(): void
    {
        config(['social_publishing.max_attempts' => 3]);
        $s = $this->standIn(['create' => 429, 'createBody' => ['message' => 'Resource level throttle limit for calls to this resource is reached.']]);
        $post = $this->scheduledPost([$this->linkedin()]);

        $this->tick();
        $target = $this->target($post);
        $this->assertSame('pending', $target->status);
        $this->assertNull($target->publish_started_at);
        $this->assertEqualsWithDelta(60, now()->diffInMinutes($target->next_attempt_at, false), 1);

        $this->travel(61)->minutes();
        $this->tick();
        $this->travel(61)->minutes();
        $this->tick();

        $target->refresh();
        $this->assertSame('failed', $target->status);
        $this->assertSame('rate_limited', $target->error_code);
        $this->assertSame(3, $this->times($s, 'POST api.linkedin.com/rest/posts'));
    }

    // ── the end of the permission ──

    public function test_a_permission_that_ended_by_date_is_refused_before_any_call(): void
    {
        $s = $this->standIn();
        $connector = $this->linkedin(['publish_expires_at' => now()->subMinute()->toDateTimeString()]);
        $post = $this->scheduledPost([$connector]);

        $this->tick();

        $target = $this->target($post);
        $this->assertSame('failed', $target->status);
        $this->assertSame('token_expired', $target->error_code);
        $this->assertSame('expired', $connector->fresh()->publish_status);
        $this->assertSame([], $s->seen);
    }

    public function test_a_refresh_token_renews_the_permission_shortly_before_it_ends(): void
    {
        $s = $this->standIn();
        $connector = $this->linkedin([
            'publish_credentials' => ['access_token' => 'li-token', 'refresh_token' => 'refresh-1', 'expires_at' => now()->addDay()->toIso8601String(), 'refresh_expires_at' => now()->addDays(300)->toIso8601String()],
            'publish_expires_at' => now()->addDay()->toDateTimeString(),
        ]);
        $post = $this->scheduledPost([$connector]);

        $this->tick();

        $refresh = $this->requests($s, 'POST www.linkedin.com/oauth/v2/accessToken');
        $this->assertCount(1, $refresh);
        $this->assertSame('refresh_token', $refresh[0]->data()['grant_type']);
        $this->assertSame('refresh-1', $refresh[0]->data()['refresh_token']);
        $this->assertSame('abcd1234efgh', $refresh[0]->data()['client_id']);
        $this->assertTrue($this->requests($s, 'POST api.linkedin.com/rest/posts')[0]->hasHeader('Authorization', 'Bearer li-token-2'));
        $fresh = $connector->fresh();
        $this->assertSame('li-token-2', $fresh->publish_credentials['access_token']);
        $this->assertSame('refresh-1', $fresh->publish_credentials['refresh_token']);
        $this->assertEqualsWithDelta(60, now()->diffInDays(\Illuminate\Support\Carbon::parse($fresh->publish_expires_at), false), 1);
        $this->assertSame('published', $this->target($post)->status);
    }

    public function test_a_refresh_that_fails_changes_nothing_while_the_permission_still_stands(): void
    {
        $s = $this->standIn(['refresh' => [400, ['error' => 'invalid_request', 'error_description' => 'The provided authorization grant or refresh token is invalid, expired or revoked']]]);
        $connector = $this->linkedin([
            'publish_credentials' => ['access_token' => 'li-token', 'refresh_token' => 'refresh-1', 'expires_at' => now()->addDay()->toIso8601String()],
            'publish_expires_at' => now()->addDay()->toDateTimeString(),
        ]);
        $post = $this->scheduledPost([$connector]);

        $this->tick();

        $this->assertTrue($this->requests($s, 'POST api.linkedin.com/rest/posts')[0]->hasHeader('Authorization', 'Bearer li-token'));
        $this->assertSame('li-token', $connector->fresh()->publish_credentials['access_token']);
        $this->assertSame('published', $this->target($post)->status);
    }

    public function test_without_a_refresh_token_nothing_is_refreshed_and_the_date_alone_decides(): void
    {
        $s = $this->standIn();
        $connector = $this->linkedin(['publish_expires_at' => now()->addDay()->toDateTimeString()]);
        $this->scheduledPost([$connector]);

        $this->tick();

        $this->assertSame(0, $this->times($s, 'POST www.linkedin.com/oauth/v2/accessToken'));
    }

    // ── where LinkedIn's API lives ──

    public function test_the_linkedin_address_comes_from_the_configuration(): void
    {
        config(['social_publishing.linkedin_api_base' => 'http://stand-in.test:9911/li/']);
        Http::fake(['stand-in.test:9911/*' => Http::response([], 201, ['x-restli-id' => 'urn:li:share:7005'])]);
        $post = $this->scheduledPost([$this->linkedin()]);

        $this->tick();

        $this->assertSame('published', $this->target($post)->status);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === 'http://stand-in.test:9911/li/rest/posts');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.linkedin.com'));
    }

    // ── the "Enable publishing" sign-in ──

    private function asAdmin(): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . tbluserModel::find($this->admin)->createToken('t')->plainTextToken]);
    }

    private function startEnabling(DataConnector $connector): array
    {
        $url = $this->asAdmin()->postJson("/api/signals/ingestion/connectors/{$connector->id}/publish-oauth")->assertOk()->json('data.authorization_url');
        $this->assertStringStartsWith('https://www.linkedin.com/oauth/v2/authorization?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    /** LinkedIn sends the browser back to the callback address. */
    private function finishSignIn(array $query, string $tail = '&code=abc')
    {
        return $this->get('/api/signals/ingestion/connectors/oauth/linkedin/callback?state=' . $query['state'] . $tail);
    }

    /** Everything on the connector that is NOT the publish permission. */
    private function readSide(DataConnector $connector): array
    {
        return array_filter($connector->fresh()->getAttributes(), fn (string $column) => $column !== 'updated_at' && ! str_starts_with($column, 'publish_'), ARRAY_FILTER_USE_KEY);
    }

    public function test_the_enable_link_asks_for_both_permissions_with_the_read_flows_return_address_and_a_ten_minute_state(): void
    {
        $connector = $this->linkedin(['publish_status' => null, 'publish_account_id' => null, 'publish_credentials' => null, 'publish_expires_at' => null]);

        $query = $this->startEnabling($connector);

        $this->assertSame('code', $query['response_type']);
        $this->assertSame('abcd1234efgh', $query['client_id']);
        $this->assertSame(self::CALLBACK, $query['redirect_uri']);
        $this->assertSame('r_organization_social w_organization_social', $query['scope']);
        $this->assertStringContainsString('scope=r_organization_social%20w_organization_social', (string) parse_url($this->asAdmin()->postJson("/api/signals/ingestion/connectors/{$connector->id}/publish-oauth")->json('data.authorization_url'), PHP_URL_QUERY));
        $remembered = Cache::get('signals:connector-oauth:' . hash('sha256', $query['state']));
        $this->assertSame(['tenant_id' => 1, 'connector_id' => $connector->id, 'user_id' => $this->admin, 'provider' => 'linkedin', 'purpose' => 'publish', 'return_origin' => null], $remembered);
        $this->assertContains('linkedin', SocialPublishAccess::TYPES);
    }

    public function test_the_reading_sign_in_asks_for_the_publishing_permissions_too_once_publishing_is_on(): void
    {
        // LinkedIn ends the older token when a different set of permissions is granted, so the two sign-ins are kept on the same set once publishing is enabled.
        $off = $this->linkedin(['publish_status' => null, 'publish_account_id' => null, 'publish_credentials' => null, 'publish_expires_at' => null]);
        $reading = fn (DataConnector $c) => (function () use ($c) {
            $url = $this->asAdmin()->postJson("/api/signals/ingestion/connectors/{$c->id}/oauth")->assertOk()->json('data.authorization_url');
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            return $query['scope'];
        })();

        $this->assertSame('r_organization_social', $reading($off), 'without publishing the reading sign-in asks for what it always did');
        $on = $this->linkedin();
        $this->assertSame('r_organization_social w_organization_social', $reading($on), 'with publishing on it asks for both, once each');
    }

    public function test_the_enable_link_needs_the_numeric_organisation_id(): void
    {
        $connector = $this->linkedin(['external_account_id' => 'acme-schools', 'publish_status' => null, 'publish_account_id' => null]);

        $this->asAdmin()->postJson("/api/signals/ingestion/connectors/{$connector->id}/publish-oauth")->assertStatus(422)->assertJsonPath('code', 'not_connected');
    }

    /** The read side without its token: LinkedIn ends the older token when a sign-in gives a different set of permissions, so reading takes the new one (and nothing else of it changes). */
    private function readSideWithoutToken(DataConnector $connector): array
    {
        return array_diff_key($this->readSide($connector), ['credentials' => 1]);
    }

    public function test_a_sign_in_without_the_permission_to_post_is_refused_and_reading_keeps_working_on_the_new_token(): void
    {
        $connector = $this->linkedin(['publish_status' => null, 'publish_account_id' => null, 'publish_credentials' => null, 'publish_expires_at' => null]);
        $before = $this->readSideWithoutToken($connector);
        Http::fake([
            'www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'new-token', 'expires_in' => 5184000, 'scope' => 'r_organization_social']),
            '*/rest/posts*' => Http::response(['elements' => []]),
        ]);

        $query = $this->startEnabling($connector);
        $this->finishSignIn($query)->assertRedirectContains('connector_oauth=publish_error');

        $fresh = $connector->fresh();
        $this->assertSame('refused', $fresh->publish_status);
        $this->assertStringContainsString('w_organization_social', (string) $fresh->publish_error);
        $this->assertNull($fresh->publish_credentials);
        $this->assertNull($fresh->publish_expires_at);
        $this->assertSame('new-token', $fresh->credentials['access_token'], 'the older token is ended by LinkedIn, so reading must not be left holding it');
        $this->assertSame($before, $this->readSideWithoutToken($connector));
    }

    public function test_a_sign_in_that_gives_the_permission_writes_the_publish_columns_and_hands_reading_the_new_token(): void
    {
        $connector = $this->linkedin(['publish_status' => null, 'publish_account_id' => null, 'publish_credentials' => null, 'publish_expires_at' => null]);
        $before = $this->readSideWithoutToken($connector);
        // LinkedIn documents the scope as space separated; real answers are often comma separated: both must be read.
        Http::fake([
            'www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'new-token', 'expires_in' => 5184000, 'scope' => 'r_organization_social,w_organization_social']),
            '*/rest/posts*' => Http::response(['elements' => []]),
        ]);

        $query = $this->startEnabling($connector);
        $this->finishSignIn($query)->assertRedirectContains('connector_oauth=publish_success');

        $fresh = $connector->fresh();
        $this->assertSame('granted', $fresh->publish_status);
        $this->assertSame(self::ORG, $fresh->publish_account_id);
        $this->assertSame($this->admin, (int) $fresh->publish_connected_by);
        $this->assertSame('new-token', $fresh->publish_credentials['access_token']);
        $this->assertEqualsWithDelta(60, now()->diffInDays(\Illuminate\Support\Carbon::parse($fresh->publish_expires_at), false), 1);
        $this->assertNull($fresh->publish_error);
        $this->assertSame('new-token', $fresh->credentials['access_token'], 'reading takes over the new token, which is the only one LinkedIn still honours');
        $this->assertSame($before, $this->readSideWithoutToken($connector), 'nothing but the publish_* columns and the read token may change');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://www.linkedin.com/oauth/v2/accessToken' && $r->data()['grant_type'] === 'authorization_code'
            && $r->data()['code'] === 'abc' && $r->data()['redirect_uri'] === self::CALLBACK && $r->data()['client_secret'] === 'secret-secret-1');
    }

    public function test_a_cancelled_sign_in_keeps_an_earlier_permission_and_the_read_side(): void
    {
        $connector = $this->linkedin();
        $before = $this->readSide($connector);

        $query = $this->startEnabling($connector);
        $this->finishSignIn($query, '&error=user_cancelled_authorize')->assertRedirectContains('connector_oauth=publish_error');

        $this->assertSame('granted', $connector->fresh()->publish_status);
        $this->assertSame('li-token', $connector->fresh()->publish_credentials['access_token']);
        $this->assertSame($before, $this->readSide($connector));
    }

    public function test_a_failed_exchange_says_so_and_changes_nothing_else(): void
    {
        $connector = $this->linkedin(['publish_status' => null, 'publish_account_id' => null, 'publish_credentials' => null, 'publish_expires_at' => null]);
        $before = $this->readSide($connector);
        Http::fake(['www.linkedin.com/oauth/v2/accessToken' => Http::response(['error' => 'invalid_request'], 400)]);

        $query = $this->startEnabling($connector);
        $this->finishSignIn($query)->assertRedirectContains('connector_oauth=publish_error');

        $this->assertSame('refused', $connector->fresh()->publish_status);
        $this->assertSame($before, $this->readSide($connector));
    }

    public function test_the_connectors_screen_gets_the_publishing_block_for_linkedin_with_the_end_date(): void
    {
        $connector = $this->linkedin();

        $method = new \ReflectionMethod(DataConnectorController::class, 'presentConnector');
        $shown = $method->invoke(app(DataConnectorController::class), $connector->fresh(), collect());

        $this->assertSame('granted', $shown['publishing']['status']);
        $this->assertTrue($shown['publishing']['enabled']);
        $this->assertSame(\Illuminate\Support\Carbon::parse($connector->fresh()->publish_expires_at, config('app.timezone'))->toIso8601String(), $shown['publishing']['expires_at']);
        $this->assertArrayNotHasKey('publish_credentials', $shown);
        $this->assertStringNotContainsString('li-token', json_encode($shown));
    }
}
