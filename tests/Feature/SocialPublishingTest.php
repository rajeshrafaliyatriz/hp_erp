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

/** Meta is always faked: nothing here can reach a real account. */
class SocialPublishingTest extends TestCase
{
    private const PAGE = '1111111111';
    private const IG = '2222222222';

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
            '2027_02_06_090000_create_g2g_social_publishing_tables', '2027_02_06_090100_add_social_posts_menu_entry'] as $migration) {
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
        $account = $type === 'facebook_page' ? self::PAGE : self::IG;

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
        $post = $this->approved($this->connector('facebook_page', false));
        $this->publishNow($post['id'])->assertJsonPath('data.status', 'failed');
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
}
