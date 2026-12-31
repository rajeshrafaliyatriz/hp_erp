<?php

namespace Tests\Feature;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Social\SocialPost;
use App\Domain\Social\SocialPostTarget;
use App\Domain\Social\SocialPublisher;
use App\Models\auth\tbluserModel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Meta and LinkedIn are always faked: nothing here can reach a real account. */
class SocialPublishingTest extends TestCase
{
    private const PAGE = '1111111111';
    private const IG = '2222222222';
    private const ORG = '3333333333';
    private const SHARE = 'urn:li:share:7000000000000000001';
    private const CHANNEL = 'UCacme000000000000000000';
    private const SESSION = 'https://www.googleapis.com/upload/youtube/v3/videos?upload_id=s1';

    private int $admin;
    private int $writer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        Storage::fake('digitalocean');
        config([
            'signals_connectors.meta.app_id' => '123456789012345', 'signals_connectors.meta.app_secret' => str_repeat('a1', 16),
            'signals_connectors.meta.login_config_id' => null, 'social_publishing.login_config_id' => null,
            'social_publishing.require_second_approver' => false,
            'signals_connectors.linkedin.client_id' => 'abcdefgh12345678', 'signals_connectors.linkedin.client_secret' => 'secret-secret-secret',
            'signals_connectors.google.client_id' => '123456789012-abc.apps.googleusercontent.com', 'signals_connectors.google.client_secret' => 'GOCSPX-abcdefghijklmnop',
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
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name');
            $t->integer('parent_id')->default(0);
            $t->integer('level')->default(1);
            $t->string('access_link')->nullable();
            $t->string('icon')->nullable();
            $t->string('page_type')->nullable();
            $t->integer('status')->default(1);
            $t->integer('sort_order')->default(0);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('menu_id');
            $t->integer('profile_id');
            foreach (['can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile'] as $c) {
                $t->boolean($c)->default(false);
            }
            $t->timestamp('created_at')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator'],
            ['id' => 2, 'name' => 'Employee', 'role_key' => 'employee'],
        ]);
        DB::table('tblmenumaster_g2g')->insert(['menu_name' => 'Sales & Marketing', 'access_link' => '/module/crm']);
        foreach (['2026_11_04_120000_create_g2g_data_connector_tables', '2026_11_04_140000_extend_g2g_data_connectors_for_social_sync',
            '2027_02_06_090000_create_g2g_social_publishing_tables', '2027_02_06_090100_add_social_posts_menu_entry',
            '2027_02_06_090200_add_youtube_to_social_publishing',
            '2027_02_07_090000_extend_social_publishing_for_video_and_calendar'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        // An employee who may write posts but not decide on them.
        DB::table('tblgroupwise_rights_g2g')->insert([
            'menu_id' => DB::table('tblmenumaster_g2g')->where('menu_name', 'Social Posts')->value('id'), 'profile_id' => 2,
            'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1,
        ]);
        Cache::flush();
        $this->admin = $this->user(1);
        $this->writer = $this->user(2);
    }

    private function user(int $profile, int $tenant = 1): int
    {
        return DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
    }

    private function as(int $user): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . tbluserModel::find($user)->createToken('t')->plainTextToken]);
    }

    private function connector(string $type = 'facebook_page', bool $publishing = true): DataConnector
    {
        $account = ['facebook_page' => self::PAGE, 'instagram_business' => self::IG, 'linkedin' => self::ORG][$type];

        return DataConnector::create([
            'sub_institute_id' => 1, 'type' => $type, 'name' => $type, 'product_key' => 'p', 'external_account_id' => $account, 'account_name' => 'Acme',
            'connection_status' => 'connected', 'credentials' => ['access_token' => 'read-token'],
        ] + ($publishing ? ['publish_status' => 'granted', 'publish_account_id' => $account, 'publish_credentials' => ['access_token' => 'publish-token']] : []));
    }

    private function draft(DataConnector $connector, array $extra = []): array
    {
        return $this->as($this->writer)->post('/api/social/posts', $extra + ['message' => 'Admissions are open.', 'connector_ids' => [$connector->id]], ['Accept' => 'application/json'])
            ->assertStatus(201)->json('data');
    }

    private function approved(DataConnector $connector, array $extra = []): array
    {
        $post = $this->draft($connector, $extra);
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/submit")->assertOk();

        return $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/approve", ['content_hash' => $post['content_hash']])->assertOk()->json('data');
    }

    private function publishNow(int $id)
    {
        return $this->as($this->admin)->postJson("/api/social/posts/{$id}/publish")->assertOk();
    }

    private function writes(): int
    {
        return Http::recorded(fn (HttpRequest $r) => $r->method() === 'POST')->count();
    }

    public function test_nothing_is_published_without_approval(): void
    {
        Http::fake();
        $post = $this->draft($this->connector());
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/publish")->assertStatus(409);
        // Even a row forced into "scheduled" without an approval is refused by the publisher.
        SocialPost::find($post['id'])->forceFill(['status' => 'scheduled', 'scheduled_for' => now()->subMinute()])->save();
        app(SocialPublisher::class)->publishDue();
        $this->assertSame('draft', SocialPost::find($post['id'])->status);
        Http::assertNothingSent();
    }

    public function test_only_an_administrator_can_approve_and_a_second_person_can_be_required(): void
    {
        $post = $this->draft($this->connector());
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/submit")->assertOk();
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/approve", ['content_hash' => $post['content_hash']])->assertStatus(403);
        config(['social_publishing.require_second_approver' => true]);
        SocialPost::find($post['id'])->forceFill(['created_by' => $this->admin])->save();
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/approve", ['content_hash' => $post['content_hash']])->assertStatus(403);
    }

    public function test_editing_after_approval_withdraws_it_but_saving_unchanged_does_not(): void
    {
        $connector = $this->connector();
        $post = $this->approved($connector);
        $body = ['message' => 'Admissions are open.', 'connector_ids' => [$connector->id]];
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}", $body)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}", ['message' => 'Changed.'] + $body)->assertOk()->assertJsonPath('data.status', 'draft');
        $this->assertNull(SocialPost::find($post['id'])->approved_by);
    }

    public function test_a_facebook_post_is_published_once_with_the_publish_token_and_logged(): void
    {
        Http::fake([
            '*/' . self::PAGE . '/feed' => Http::response(['id' => self::PAGE . '_9']),
            '*' => Http::response(['permalink_url' => 'https://www.facebook.com/acme/posts/9']),
        ]);
        $post = $this->approved($this->connector());
        $data = $this->publishNow($post['id'])->json('data');
        $this->assertSame('published', $data['status']);
        $this->assertSame('https://www.facebook.com/acme/posts/9', $data['targets'][0]['permalink']);
        $this->assertContains('approved', array_column($data['events'], 'action'));
        $this->assertContains('published', array_column($data['events'], 'action'));
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->hasHeader('Authorization', 'Bearer publish-token'));
        app(SocialPublisher::class)->publishDue();
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/publish")->assertStatus(409);
        $this->assertSame(1, $this->writes());
    }

    public function test_a_timeout_that_did_post_is_recognised_and_not_sent_again(): void
    {
        $sent = 0;
        Http::fake(function (HttpRequest $r) use (&$sent) {
            if ($r->method() === 'POST') {
                $sent++;
                throw new ConnectionException('timed out');
            }

            return Http::response(['data' => [['id' => self::PAGE . '_7', 'message' => 'Admissions are open.', 'created_time' => now()->toIso8601String(),
                'from' => ['id' => self::PAGE], 'permalink_url' => 'https://www.facebook.com/acme/posts/7']]]);
        });
        $post = $this->approved($this->connector());
        $this->publishNow($post['id'])->assertJsonPath('data.status', 'published')->assertJsonPath('data.targets.0.permalink', 'https://www.facebook.com/acme/posts/7');
        app(SocialPublisher::class)->publishDue();
        $this->assertSame(1, $sent);
    }

    public function test_an_unknown_outcome_waits_for_a_person_and_is_never_retried_by_itself(): void
    {
        Http::fake(fn (HttpRequest $r) => $r->method() === 'POST' ? Http::response([], 500) : Http::response(['data' => []]));
        $post = $this->approved($this->connector());
        $data = $this->publishNow($post['id'])->assertJsonPath('data.status', 'needs_check')->json('data');
        $this->travel(2)->hours();
        app(SocialPublisher::class)->publishDue();
        $url = "/api/social/posts/{$post['id']}/targets/{$data['targets'][0]['id']}";
        $this->as($this->admin)->postJson("{$url}/retry")->assertStatus(409);
        $this->as($this->admin)->postJson("{$url}/resolve", ['result' => 'not_published'])->assertStatus(409);
        $this->as($this->admin)->postJson("{$url}/resolve", ['result' => 'not_published', 'confirm' => true])->assertOk()->assertJsonPath('data.status', 'failed');
        $this->assertSame(1, $this->writes());
    }

    public function test_a_refusal_fails_and_can_be_retried(): void
    {
        $refuse = true;
        Http::fake(function (HttpRequest $r) use (&$refuse) {
            return $refuse ? Http::response(['error' => ['code' => 100, 'message' => 'Bad link']], 400) : Http::response(['id' => self::PAGE . '_1']);
        });
        $post = $this->approved($this->connector());
        $data = $this->publishNow($post['id'])->assertJsonPath('data.status', 'failed')->json('data');
        $this->assertStringContainsString('Bad link', $data['targets'][0]['error']);
        $refuse = false;
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/targets/{$data['targets'][0]['id']}/retry")->assertOk()->assertJsonPath('data.status', 'published');
    }

    public function test_instagram_publishes_a_jpeg_in_two_steps(): void
    {
        Http::fake([
            '*/' . self::IG . '/media' => Http::response(['id' => 'container-1']),
            '*/container-1*' => Http::response(['status_code' => 'FINISHED']),
            '*/' . self::IG . '/media_publish' => Http::response(['id' => 'media-1']),
            '*' => Http::response(['permalink' => 'https://www.instagram.com/p/abc/']),
        ]);
        $post = $this->approved($this->connector('instagram_business'), ['image' => UploadedFile::fake()->image('a.jpg')]);
        $this->publishNow($post['id'])->assertJsonPath('data.status', 'published');
        $this->assertSame(2, $this->writes());
    }

    public function test_instagram_without_a_jpeg_cannot_be_submitted(): void
    {
        $post = $this->draft($this->connector('instagram_business'));
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/submit")->assertStatus(422);
    }

    public function test_a_scheduled_post_waits_for_its_time(): void
    {
        Http::fake(['*' => Http::response(['id' => self::PAGE . '_1'])]);
        $post = $this->approved($this->connector());
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/schedule", ['scheduled_for' => now()->addHour()->toIso8601String()])->assertOk();
        app(SocialPublisher::class)->publishDue();
        Http::assertNothingSent();
        $this->travel(61)->minutes();
        app(SocialPublisher::class)->publishDue();
        $this->assertSame('published', SocialPost::find($post['id'])->status);
    }

    public function test_a_worker_that_died_after_starting_is_not_repeated(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);
        $post = $this->approved($this->connector());
        SocialPost::find($post['id'])->forceFill(['status' => 'publishing', 'scheduled_for' => now()->subHour()])->save();
        SocialPostTarget::where('post_id', $post['id'])->update(['status' => 'publishing', 'claim_token' => 'old', 'claimed_at' => now()->subHour(), 'publish_started_at' => now()->subHour()]);
        app(SocialPublisher::class)->publishDue();
        $this->assertSame('needs_check', SocialPost::find($post['id'])->status);
        $this->assertSame(0, $this->writes());
    }

    public function test_publishing_is_refused_when_the_permission_is_missing(): void
    {
        Http::fake();
        // Refused at once, with the reason, when someone tries to publish or schedule for an account that cannot publish ...
        $post = $this->approved($this->connector('facebook_page', false));
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/publish")->assertStatus(422)->assertJsonPath('code', 'account_not_ready');
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/schedule", ['scheduled_for' => now()->addDay()->toIso8601String()])
            ->assertStatus(422)->assertJsonPath('code', 'account_not_ready');
        // ... and the publisher itself still refuses if the permission goes away after the post was scheduled.
        $ready = $this->connector('instagram_business');
        $later = $this->approved($ready, ['image' => UploadedFile::fake()->image('a.jpg')]);
        $this->as($this->admin)->postJson("/api/social/posts/{$later['id']}/schedule", ['scheduled_for' => now()->addDay()->toIso8601String()])->assertOk();
        $ready->forceFill(['publish_status' => null])->save();
        $this->travel(2)->days();
        app(SocialPublisher::class)->publishDue();
        $this->assertSame('failed', SocialPost::find($later['id'])->status);
        Http::assertNothingSent();
    }

    public function test_a_refused_publish_permission_leaves_reading_untouched(): void
    {
        $connector = $this->connector('facebook_page', false);
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'user-token']),
            '*/me/permissions*' => Http::response(['data' => [['permission' => 'pages_manage_posts', 'status' => 'declined']]]),
        ]);
        foreach (['&code=abc', '&error=access_denied'] as $answer) {
            $url = $this->as($this->admin)->postJson("/api/signals/ingestion/connectors/{$connector->id}/publish-oauth")->assertOk()->json('data.authorization_url');
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $this->assertStringContainsString('pages_manage_posts', $query['scope']);
            $this->get("/api/signals/ingestion/connectors/oauth/meta/callback?state={$query['state']}{$answer}")->assertRedirectContains('connector_oauth=publish_error');
            $fresh = $connector->fresh();
            $this->assertSame('connected', $fresh->connection_status);
            $this->assertSame('read-token', $fresh->credentials['access_token']);
            $this->assertSame('refused', $fresh->publish_status);
        }
    }

    public function test_a_granted_permission_is_stored_apart_from_the_read_token(): void
    {
        $connector = $this->connector('facebook_page', false);
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'user-token']),
            '*/me/permissions*' => Http::response(['data' => [['permission' => 'pages_manage_posts', 'status' => 'granted']]]),
            '*/me/accounts*' => Http::response(['data' => [['id' => self::PAGE, 'access_token' => 'page-publish-token']]]),
        ]);
        $url = $this->as($this->admin)->postJson("/api/signals/ingestion/connectors/{$connector->id}/publish-oauth")->json('data.authorization_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->get("/api/signals/ingestion/connectors/oauth/meta/callback?state={$query['state']}&code=abc")->assertRedirectContains('publish_success');
        $fresh = $connector->fresh();
        $this->assertSame('page-publish-token', $fresh->publish_credentials['access_token']);
        $this->assertSame('read-token', $fresh->credentials['access_token']);
        $this->assertArrayNotHasKey('publish_credentials', $fresh->toArray());
    }

    public function test_an_unfamiliar_meta_error_is_never_treated_as_not_posted(): void
    {
        Http::fake(fn (HttpRequest $r) => $r->method() === 'POST' ? Http::response(['error' => ['code' => -2, 'message' => 'Timeout']], 400) : Http::response(['data' => []]));
        $post = $this->approved($this->connector());
        $this->publishNow($post['id'])->assertJsonPath('data.status', 'needs_check');
    }

    public function test_a_failing_log_line_does_not_undo_a_published_post(): void
    {
        Http::fake(['*' => Http::response(['id' => self::PAGE . '_3'])]);
        $post = $this->approved($this->connector());
        DB::statement("CREATE TRIGGER no_publish_log BEFORE INSERT ON g2g_social_post_events WHEN NEW.action = 'published' BEGIN SELECT RAISE(ABORT, 'log down'); END");
        $this->publishNow($post['id'])->assertJsonPath('data.status', 'published')->assertJsonPath('data.targets.0.status', 'published');
    }

    public function test_a_post_that_was_approved_keeps_its_history(): void
    {
        $post = $this->approved($this->connector());
        $this->as($this->writer)->deleteJson("/api/social/posts/{$post['id']}")->assertStatus(409);
        $this->assertGreaterThan(0, DB::table('g2g_social_post_events')->where('post_id', $post['id'])->count());
        $fresh = $this->draft($this->connector());
        $this->as($this->writer)->deleteJson("/api/social/posts/{$fresh['id']}")->assertOk();
    }

    public function test_whoever_rewrote_the_text_cannot_be_the_second_approver(): void
    {
        config(['social_publishing.require_second_approver' => true]);
        $connector = $this->connector();
        $post = $this->draft($connector);
        $post = $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}", ['message' => 'My words.', 'connector_ids' => [$connector->id]])->json('data');
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/submit")->assertOk();
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/approve", ['content_hash' => $post['content_hash']])->assertStatus(403);
    }

    public function test_an_instagram_caption_that_the_link_makes_too_long_is_refused(): void
    {
        $post = $this->draft($this->connector('instagram_business'), [
            'message' => str_repeat('a', 2200), 'link_url' => 'https://example.com/x', 'image' => UploadedFile::fake()->image('a.jpg'),
        ]);
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/submit")->assertStatus(422)->assertJsonPath('code', 'caption_too_long');
    }

    public function test_a_token_that_cannot_be_decrypted_does_not_leave_a_post_stuck(): void
    {
        $connector = $this->connector();
        $post = $this->approved($connector);
        DB::table('g2g_data_connectors')->where('id', $connector->id)->update(['publish_credentials' => 'not-encrypted']);
        SocialPost::find($post['id'])->forceFill(['status' => 'publishing', 'scheduled_for' => now()->subHour()])->save();
        SocialPostTarget::where('post_id', $post['id'])->update(['status' => 'publishing', 'claim_token' => 'old', 'claimed_at' => now()->subHour(), 'publish_started_at' => now()->subHour()]);
        app(SocialPublisher::class)->publishDue();
        $this->assertSame('needs_check', SocialPost::find($post['id'])->status);
    }

    public function test_another_organisation_cannot_see_or_touch_a_post(): void
    {
        $post = $this->draft($this->connector());
        $other = $this->user(1, 2);
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 1)->update(['sub_institute_id' => null]);
        $this->as($other)->getJson("/api/social/posts/{$post['id']}")->assertStatus(404);
        $this->as($other)->deleteJson("/api/social/posts/{$post['id']}")->assertStatus(404);
    }

    public function test_a_linkedin_post_with_an_image_is_uploaded_then_published_once(): void
    {
        Http::fake([
            'api.linkedin.com/rest/images?action=initializeUpload' => Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/x', 'image' => 'urn:li:image:abc']]),
            'www.linkedin.com/dms-uploads/*' => Http::response('', 201),
            'api.linkedin.com/rest/images/*' => Http::response(['status' => 'AVAILABLE']),
            'api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => self::SHARE]),
        ]);
        $post = $this->approved($this->connector('linkedin'), ['message' => 'Join us (today) #Admissions', 'image' => UploadedFile::fake()->image('a.png')]);
        $this->publishNow($post['id'])->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.targets.0.permalink', 'https://www.linkedin.com/feed/update/' . self::SHARE . '/');
        app(SocialPublisher::class)->publishDue();
        $this->assertSame(1, $this->writes() - Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'initializeUpload'))->count());
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.linkedin.com/rest/posts' && $r['author'] === 'urn:li:organization:' . self::ORG
            && $r['commentary'] === 'Join us \(today\) #Admissions' && $r['content']['media']['id'] === 'urn:li:image:abc' && $r->hasHeader('Authorization', 'Bearer publish-token'));
    }

    public function test_an_unclear_linkedin_answer_is_looked_up_and_never_sent_twice(): void
    {
        $sent = 0;
        Http::fake(function (HttpRequest $r) use (&$sent) {
            if ($r->method() === 'POST') {
                $sent++;

                return Http::response([], 503);
            }

            return Http::response(['elements' => [['id' => self::SHARE, 'commentary' => 'Fees \(2027\) are out.', 'createdAt' => now()->getTimestamp() * 1000]]]);
        });
        $post = $this->approved($this->connector('linkedin'), ['message' => 'Fees (2027) are out.']);
        $this->publishNow($post['id'])->assertJsonPath('data.status', 'published');
        app(SocialPublisher::class)->publishDue();
        $this->assertSame(1, $sent);
    }

    public function test_a_linkedin_refusal_fails_and_an_expired_permission_sends_nothing(): void
    {
        Http::fake(['*' => Http::response(['message' => 'ACCESS_DENIED'], 403)]);
        $connector = $this->connector('linkedin');
        $this->publishNow($this->approved($connector)['id'])->assertJsonPath('data.status', 'failed');
        $this->assertSame(1, $this->writes());
        $connector->forceFill(['publish_credentials' => ['access_token' => 'old', 'expires_at' => now()->subDay()->toIso8601String()]])->save();
        $this->publishNow($this->approved($connector)['id'])->assertJsonPath('data.status', 'failed');
        $this->assertSame(1, $this->writes());
    }

    private function linkedInSignIn(DataConnector $connector, string $answer): \Illuminate\Testing\TestResponse
    {
        $url = $this->as($this->admin)->postJson("/api/signals/ingestion/connectors/{$connector->id}/publish-oauth")->assertOk()->json('data.authorization_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('r_organization_social w_organization_social', $query['scope']);

        return $this->get("/api/signals/ingestion/connectors/oauth/linkedin/callback?state={$query['state']}{$answer}");
    }

    public function test_a_refused_linkedin_publish_permission_leaves_reading_untouched(): void
    {
        Http::fake();
        $connector = $this->connector('linkedin', false);
        $this->linkedInSignIn($connector, '&error=unauthorized_scope_error')->assertRedirectContains('publish_error');
        $fresh = $connector->fresh();
        $this->assertSame(['connected', 'read-token', 'refused'], [$fresh->connection_status, $fresh->credentials['access_token'], $fresh->publish_status]);
        Http::assertNothingSent();
    }

    public function test_a_granted_linkedin_permission_keeps_reading_alive_without_taking_over_other_pages(): void
    {
        $connector = $this->connector('linkedin', false);
        $other = DataConnector::create(['sub_institute_id' => 1, 'type' => 'linkedin', 'name' => 'other', 'product_key' => 'q', 'external_account_id' => '4444444444',
            'connection_status' => 'connected', 'credentials' => ['access_token' => 'other-token']]);
        Http::fake([
            '*/oauth/v2/accessToken' => Http::response(['access_token' => 'new-token', 'expires_in' => 5184000, 'scope' => 'r_organization_social,w_organization_social']),
            // The new token reads this Page only; the other connector's own token still works.
            '*/rest/posts*' => fn (HttpRequest $r) => Http::response([], str_contains($r->url(), self::ORG) || $r->hasHeader('Authorization', 'Bearer other-token') ? 200 : 403),
        ]);
        $this->linkedInSignIn($connector, '&code=abc')->assertRedirectContains('publish_success');
        $fresh = $connector->fresh();
        $this->assertSame('new-token', $fresh->publish_credentials['access_token']);
        $this->assertSame('new-token', $fresh->credentials['access_token']);
        $this->assertSame('other-token', $other->fresh()->credentials['access_token']);
    }

    public function test_reading_takes_the_new_linkedin_token_even_when_the_check_cannot_be_answered(): void
    {
        $connector = $this->connector('linkedin', false);
        $connector->forceFill(['connection_status' => 'token_expired'])->save();
        Http::fake([
            '*/oauth/v2/accessToken' => Http::response(['access_token' => 'new-token', 'scope' => 'r_organization_social,w_organization_social']),
            '*/rest/posts*' => Http::response([], 429),
        ]);
        $this->linkedInSignIn($connector, '&code=abc')->assertRedirectContains('publish_success');
        $fresh = $connector->fresh();
        $this->assertSame(['new-token', 'connected'], [$fresh->credentials['access_token'], $fresh->connection_status]);
    }

    public function test_a_later_read_connect_asks_for_the_same_permissions_and_a_shared_token_is_not_revoked(): void
    {
        Http::fake();
        $publisher = $this->connector('linkedin');
        $second = DataConnector::create(['sub_institute_id' => 1, 'type' => 'linkedin', 'name' => 'second', 'product_key' => 'q', 'external_account_id' => '4444444444',
            'connection_status' => 'connected', 'credentials' => ['access_token' => 'read-token']]);
        $url = $this->as($this->admin)->postJson("/api/signals/ingestion/connectors/{$second->id}/oauth")->assertOk()->json('data.authorization_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('r_organization_social w_organization_social', $query['scope']);

        $tokens = app(\App\Domain\Signals\Connectors\SocialConnectorTokenManager::class);
        $this->assertSame('shared', app(\App\Domain\Social\SocialPublishAccess::class)->revokeLinkedIn($second, $tokens));
        // Only the publisher's own publish token, which nobody else holds, is sent for revocation.
        app(\App\Domain\Social\SocialPublishAccess::class)->revokeLinkedIn($publisher, $tokens);
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $r) => $r['token'] === 'publish-token');
    }

    private function channel(string $expires = '+1 hour'): DataConnector
    {
        return DataConnector::create([
            'sub_institute_id' => 1, 'type' => 'youtube', 'name' => 'youtube', 'product_key' => 'p', 'external_account_id' => self::CHANNEL, 'account_name' => 'Acme TV',
            'connection_status' => 'connected', 'credentials' => ['access_token' => 'read-token', 'refresh_token' => 'read-refresh'],
            'publish_status' => 'granted', 'publish_account_id' => self::CHANNEL,
            'publish_credentials' => ['access_token' => 'yt-token', 'refresh_token' => 'yt-refresh', 'access_expires_at' => now()->modify($expires)->toIso8601String()],
        ]);
    }

    /** A small but structurally real MP4. Uploads are checked for their real file type now (SocialMediaStore), so a made-up byte string is refused before it is stored. */
    private function mp4(): string
    {
        return (new class {
            use \Tests\Feature\Concerns\BuildsSocialWorld {
                movie as public;
            }
        })->movie();
    }

    private function video(array $extra = []): array
    {
        return $extra + ['title' => 'Open day', 'video' => UploadedFile::fake()->createWithContent('a.mp4', $this->mp4())->mimeType('video/mp4')];
    }

    private function approveSchedule(array $post, ?string $at = null)
    {
        return $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/approve-schedule", ['content_hash' => $post['content_hash'], 'scheduled_for' => $at]);
    }

    /** `$uploads` / `$statuses` are answered in order. */
    private function fakeYouTube(array $uploads, array $statuses = []): \ArrayObject
    {
        $log = new \ArrayObject();
        Http::fake(function (HttpRequest $r) use (&$uploads, &$statuses, $log) {
            if (str_contains($r->url(), 'uploadType=resumable')) {
                $log[] = ['start', $r->data()];

                return Http::response('', 200, ['Location' => self::SESSION]);
            }
            if (str_starts_with($r->header('Content-Range')[0] ?? '', 'bytes */')) {
                $log[] = ['status', null];

                return array_shift($statuses);
            }
            if ($r->url() === self::SESSION) {
                $log[] = ['upload', [strlen($r->body()), $r->header('Content-Range')[0] ?? null, $r->header('Authorization')[0]]];

                return array_shift($uploads);
            }

            return Http::response(['access_token' => 'renewed', 'expires_in' => 3600]);
        });

        return $log;
    }

    private function count_(\ArrayObject $log, string $kind): int
    {
        return count(array_filter($log->getArrayCopy(), fn ($row) => $row[0] === $kind));
    }

    public function test_a_youtube_video_is_approved_in_one_step_and_uploaded_once_in_the_background(): void
    {
        $log = $this->fakeYouTube([Http::response(['id' => 'vid12345'], 201)]);
        $post = $this->draft($this->channel('-1 minute'), $this->video(['made_for_kids' => '1']));
        // Re-pointed at the merged design: the file is described by `media` (kind, url, ...), not by media_type / video_url.
        $this->assertSame(['video', null, 'Open day', true], [$post['media']['kind'], $post['image_url'], $post['title'], $post['made_for_kids']]);
        $this->assertNotNull($post['media']['url']);
        $this->approveSchedule($post)->assertOk()->assertJsonPath('data.status', 'scheduled');
        Http::assertNothingSent();
        app(SocialPublisher::class)->publishDue();
        app(SocialPublisher::class)->publishDue();
        $data = $this->as($this->admin)->getJson("/api/social/posts/{$post['id']}")->json('data');
        $this->assertSame('published', $data['status']);
        $this->assertSame('https://www.youtube.com/watch?v=vid12345', $data['targets'][0]['permalink']);
        foreach (['submitted', 'approved', 'publish_now', 'published'] as $action) {
            $this->assertContains($action, array_column($data['events'], 'action'));
        }
        $this->assertSame([1, 1], [$this->count_($log, 'start'), $this->count_($log, 'upload')]);
        $this->assertTrue($log[0][1]['status']['selfDeclaredMadeForKids']);
        $this->assertSame([strlen($this->mp4()), null, 'Bearer renewed'], $log[1][1]);
        $this->assertSame('read-token', DataConnector::first()->credentials['access_token']);
        $this->assertStringNotContainsString('upload_id', (string) json_encode($data));
    }

    public function test_an_interrupted_upload_is_continued_in_the_same_session_and_cannot_be_edited(): void
    {
        $log = $this->fakeYouTube(
            [Http::response([], 503), Http::response(['id' => 'vid12345'], 201)],
            [Http::response('', 308, ['Range' => 'bytes=0-499']), Http::response('', 308, ['Range' => 'bytes=0-499'])],
        );
        $connector = $this->channel();
        $post = $this->draft($connector, $this->video());
        $this->approveSchedule($post)->assertOk();
        app(SocialPublisher::class)->publishDue();
        $this->assertSame('publishing', SocialPost::find($post['id'])->status);
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}", ['message' => 'Changed.', 'title' => 'x', 'connector_ids' => [$connector->id]])->assertStatus(409);
        $this->travel(3)->minutes();
        app(SocialPublisher::class)->publishDue();
        $this->assertSame('published', SocialPost::find($post['id'])->status);
        $this->assertSame(1, $this->count_($log, 'start'));
        $uploads = array_values(array_filter($log->getArrayCopy(), fn ($row) => $row[0] === 'upload'));
        $size = strlen($this->mp4());
        $this->assertSame([$size - 500, 'bytes 500-' . ($size - 1) . "/{$size}"], array_slice($uploads[1][1], 0, 2));
    }

    public function test_an_upload_that_youtube_cannot_account_for_waits_for_a_person(): void
    {
        $log = $this->fakeYouTube([Http::response([], 500)], [Http::response([], 404)]);
        $post = $this->draft($this->channel(), $this->video());
        $this->approveSchedule($post)->assertOk();
        app(SocialPublisher::class)->publishDue();
        $this->travel(2)->hours();
        app(SocialPublisher::class)->publishDue();
        $this->assertSame('needs_check', SocialPost::find($post['id'])->status);
        $this->assertSame([1, 1], [$this->count_($log, 'start'), $this->count_($log, 'upload')]);
    }

    public function test_a_dead_video_worker_is_looked_up_only_after_the_upload_time_limit(): void
    {
        $log = $this->fakeYouTube([], [Http::response(['id' => 'vid12345'], 200)]);
        $post = $this->draft($this->channel(), $this->video());
        $this->approveSchedule($post, now()->addDay()->toIso8601String())->assertOk();
        SocialPost::find($post['id'])->forceFill(['status' => 'publishing', 'scheduled_for' => now()])->save();
        SocialPostTarget::where('post_id', $post['id'])->update(['status' => 'publishing', 'claim_token' => 'old', 'claimed_at' => now(), 'publish_started_at' => now(), 'upload_url' => self::SESSION]);
        $this->travel(30)->minutes();
        app(SocialPublisher::class)->publishDue();
        Http::assertNothingSent();
        $this->travel(2)->hours();
        app(SocialPublisher::class)->publishDue();
        $this->travel(5)->minutes();
        app(SocialPublisher::class)->publishDue();
        $this->assertSame('published', SocialPost::find($post['id'])->status);
        $this->assertSame([0, 0], [$this->count_($log, 'start'), $this->count_($log, 'upload')]);
    }

    public function test_video_and_youtube_rules_are_checked_at_submit(): void
    {
        $submit = fn (array $post) => $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/submit")->assertStatus(422)->json('code');
        // Re-pointed at the merged design: a video is no longer a YouTube-only thing (Facebook, Instagram and LinkedIn take video too, see SocialVideoPublishingTest),
        // so the old `video_youtube_only` refusal is gone; a video for a Facebook page is simply accepted at submit.
        $facebookVideo = $this->draft($this->connector(), $this->video());
        $this->as($this->writer)->postJson("/api/social/posts/{$facebookVideo['id']}/submit")->assertOk();
        $channel = $this->channel();
        $this->assertSame('youtube_needs_video', $submit($this->draft($channel)));
        $this->assertSame('youtube_title_required', $submit($this->draft($channel, $this->video(['title' => '']))));
        $this->as($this->writer)->post('/api/social/posts', $this->video(['title' => 'a<b', 'message' => 'm']), ['Accept' => 'application/json'])->assertStatus(422);
        $this->as($this->writer)->post('/api/social/posts', $this->video(['message' => 'm', 'image' => UploadedFile::fake()->image('a.jpg')]), ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_approve_schedule_keeps_the_approval_rules(): void
    {
        $post = $this->draft($this->connector());
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/approve-schedule", ['content_hash' => $post['content_hash']])->assertStatus(403);
        $this->approveSchedule(['content_hash' => 'stale'] + $post)->assertStatus(409);
        $this->assertSame('draft', SocialPost::find($post['id'])->status);
        $this->assertSame(0, DB::table('g2g_social_post_events')->where('action', 'submitted')->count());
        $at = now()->addDays(3)->startOfSecond();
        $this->approveSchedule($post, $at->toIso8601String())->assertOk()->assertJsonPath('data.status', 'scheduled');
        $day = $at->toDateString();
        $this->assertSame(1, $this->as($this->admin)->getJson("/api/social/posts?from={$day}&to={$day}")->json('data.total'));
        $this->assertSame(0, $this->as($this->admin)->getJson('/api/social/posts?to=' . now()->toDateString())->json('data.total'));
    }

    public function test_the_hash_of_a_post_without_video_fields_is_unchanged(): void
    {
        $post = $this->draft($this->connector());
        $this->assertSame(hash('sha256', (string) json_encode(['Admissions are open.', '', '', ['facebook_page:' . self::PAGE]])), $post['content_hash']);
    }

    public function test_the_youtube_permission_is_a_separate_grant_for_the_same_channel_only(): void
    {
        $connector = $this->channel();
        $connector->forceFill(['publish_status' => null, 'publish_account_id' => null, 'publish_credentials' => null])->save();
        $channel = 'UCsomebodyelse';
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'new', 'refresh_token' => 'new-refresh', 'expires_in' => 3600,
                'scope' => 'https://www.googleapis.com/auth/youtube.upload https://www.googleapis.com/auth/youtube.readonly']),
            '*/youtube/v3/channels*' => function () use (&$channel) {
                return Http::response(['items' => [['id' => $channel]]]);
            },
        ]);
        foreach ([['publish_error', null], ['publish_success', 'granted']] as [$result, $status]) {
            $url = $this->as($this->admin)->postJson("/api/signals/ingestion/connectors/{$connector->id}/publish-oauth")->assertOk()->json('data.authorization_url');
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $this->assertStringContainsString('youtube.upload', $query['scope']);
            $this->assertSame('offline', $query['access_type']);
            $this->get("/api/signals/ingestion/connectors/oauth/youtube/callback?state={$query['state']}&code=abc")->assertRedirectContains($result);
            $fresh = $connector->fresh();
            $this->assertSame(['read-token', 'read-refresh'], [$fresh->credentials['access_token'], $fresh->credentials['refresh_token']]);
            $this->assertSame($status ?? 'refused', $fresh->publish_status);
            $channel = self::CHANNEL;
        }
        $this->assertSame('new-refresh', $connector->fresh()->publish_credentials['refresh_token']);
    }
}
