<?php

namespace Tests\Feature;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Social\SocialPost;
use App\Domain\Social\SocialPostTarget;
use App\Models\auth\tbluserModel;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Delete, and change the words of, a post that is already on a network (docs/agentic-crm/briefs/SOCIAL-REMOTE-CONTRACT.md).
 * LinkedIn and Meta are always faked here: nothing in this file can reach a real account.
 */
class SocialRemoteTest extends TestCase
{
    private const ORG = '3333333333';
    private const PAGE = '1111111111';
    private const IG = '2222222222';
    private const SHARE = 'urn:li:share:7000000000000000001';
    private const FB_POST = '1111111111_9000000001';
    private const IG_MEDIA = '17900000000000001';

    private int $admin;
    private int $writer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        config([
            'signals_connectors.linkedin.version' => '202610', 'social_publishing.linkedin_api_base' => 'https://api.linkedin.com',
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
            '2027_02_06_090000_create_g2g_social_publishing_tables', '2027_02_06_090100_add_social_posts_menu_entry',
            '2027_02_06_090200_add_youtube_to_social_publishing',
            '2027_02_07_090000_extend_social_publishing_for_video_and_calendar'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        // An employee who holds every right of the screen but is not an administrator: the profile gate must still stop them.
        DB::table('tblgroupwise_rights_g2g')->insert([
            'menu_id' => DB::table('tblmenumaster_g2g')->where('menu_name', 'Social Posts')->value('id'), 'profile_id' => 2,
            'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1,
        ]);
        Cache::flush();
        $this->admin = $this->user(1);
        $this->writer = $this->user(2);
    }

    // ── helpers ──

    private function user(int $profile): int
    {
        return DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => 1, 'user_profile_id' => $profile]);
    }

    private function as(int $user): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer ' . tbluserModel::find($user)->createToken('t')->plainTextToken, 'Accept' => 'application/json']);
    }

    private function connector(string $type): DataConnector
    {
        $account = ['facebook_page' => self::PAGE, 'instagram_business' => self::IG, 'linkedin' => self::ORG][$type];

        return DataConnector::create([
            'sub_institute_id' => 1, 'type' => $type, 'name' => $type, 'product_key' => 'p', 'external_account_id' => $account, 'account_name' => 'Acme',
            'connection_status' => 'connected', 'credentials' => ['access_token' => 'read-token'],
            'publish_status' => 'granted', 'publish_account_id' => $account, 'publish_credentials' => ['access_token' => $type . '-token'],
        ]);
    }

    /**
     * A post that is on its networks: one published target per platform, each with the id the network gave.
     *
     * @param  array<string, ?string>  $ids  platform type => external post id (null = confirmed by hand, no id kept)
     */
    private function published(array $ids, array $post = []): SocialPost
    {
        $created = SocialPost::create($post + [
            'sub_institute_id' => 1, 'message' => 'Admissions are open.', 'status' => 'published', 'created_by' => 5, 'approved_by' => 5,
            'approved_at' => now()->subDay(), 'scheduled_for' => now()->subHour(),
        ]);
        foreach ($ids as $type => $id) {
            $c = $this->connector($type);
            SocialPostTarget::create([
                'sub_institute_id' => 1, 'post_id' => $created->id, 'connector_id' => $c->id, 'platform' => $type, 'external_account_id' => $c->external_account_id,
                'account_name' => 'Acme', 'status' => 'published', 'external_post_id' => $id, 'permalink' => 'https://example.test/' . $type,
                'published_at' => now()->subHour(), 'publish_started_at' => now()->subHour(),
            ]);
        }
        $created->forceFill(['approved_hash' => $created->contentHash()])->save();
        DB::table('g2g_social_post_events')->insert(['sub_institute_id' => 1, 'post_id' => $created->id, 'action' => 'approved', 'user_id' => 5, 'created_at' => now()->subDay()]);

        return $created;
    }

    private function target(SocialPost $post, string $type): SocialPostTarget
    {
        return SocialPostTarget::where('post_id', $post->id)->where('platform', $type)->firstOrFail();
    }

    private function remove(SocialPost $post, string $type, array $body = ['confirm' => true], ?int $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->as($as ?? $this->admin)->postJson("/api/social/posts/{$post->id}/targets/{$this->target($post, $type)->id}/remove", $body);
    }

    private function edit(SocialPost $post, string $message, ?int $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->as($as ?? $this->admin)->postJson("/api/social/posts/{$post->id}/edit-published", ['message' => $message]);
    }

    private function sent(string $method, string $needle): array
    {
        $found = [];
        Http::assertSent(function (HttpRequest $r) use ($method, $needle, &$found) {
            if ($r->method() === $method && str_contains(urldecode($r->url()), $needle)) {
                $found[] = $r;
            }

            return true;
        });

        return $found;
    }

    private function nothingSent(): void
    {
        Http::assertNothingSent();
    }

    // ── delete ──

    public function test_a_linkedin_post_is_deleted_on_linkedin_and_kept_in_the_history_as_removed(): void
    {
        Http::fake(['api.linkedin.com/*' => Http::response('', 204)]);
        $post = $this->published(['linkedin' => self::SHARE]);

        $answer = $this->remove($post, 'linkedin')->assertOk();

        $request = $this->sent('DELETE', 'api.linkedin.com/rest/posts/' . self::SHARE)[0];
        $this->assertSame('DELETE', $request->header('X-RestLi-Method')[0]);
        $this->assertSame('202610', $request->header('Linkedin-Version')[0]);
        $this->assertSame('Bearer linkedin-token', $request->header('Authorization')[0]);
        $this->assertStringContainsString('urn%3Ali%3Ashare%3A7000000000000000001', $request->url());   // the number travels URL-encoded
        $answer->assertJsonPath('data.status', 'removed')->assertJsonPath('data.targets.0.status', 'removed')->assertJsonPath('data.targets.0.remote.can_remove', false);
        $this->assertSame('removed', $this->target($post, 'linkedin')->status);
        $this->assertSame('removed', $post->fresh()->status);
        $event = DB::table('g2g_social_post_events')->where('post_id', $post->id)->where('action', 'removed')->first();
        $this->assertNotNull($event);
        $this->assertSame('Deleted from LinkedIn (Acme).', $event->detail);
        $this->assertNotNull($this->target($post, 'linkedin')->external_post_id, 'the record of what was deleted is kept');
    }

    public function test_nothing_is_deleted_without_the_confirmation(): void
    {
        Http::fake();
        $post = $this->published(['linkedin' => self::SHARE]);

        $this->remove($post, 'linkedin', [])->assertStatus(409)->assertJsonPath('code', 'confirmation_required');

        $this->nothingSent();
        $this->assertSame('published', $this->target($post, 'linkedin')->status);
    }

    public function test_only_an_administrator_may_delete_even_with_every_right_of_the_screen(): void
    {
        Http::fake();
        $post = $this->published(['linkedin' => self::SHARE]);

        $this->remove($post, 'linkedin', ['confirm' => true], $this->writer)->assertStatus(403);

        $this->nothingSent();
        $this->assertSame('published', $this->target($post, 'linkedin')->status);
    }

    public function test_a_facebook_post_is_deleted_by_its_page_post_id(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
        $post = $this->published(['facebook_page' => self::FB_POST]);

        $this->remove($post, 'facebook_page')->assertOk()->assertJsonPath('data.status', 'removed');

        $request = $this->sent('DELETE', '/' . self::FB_POST)[0];
        $this->assertSame('Bearer facebook_page-token', $request->header('Authorization')[0]);
    }

    public function test_a_post_that_is_already_gone_counts_as_deleted(): void
    {
        Http::fake([
            'api.linkedin.com/*' => Http::response(['status' => 404, 'message' => 'Not found'], 404),
            'graph.facebook.com/*' => Http::response(['error' => ['code' => 100, 'error_subcode' => 33, 'message' => 'Unsupported delete request. Object does not exist']], 400),
        ]);
        $post = $this->published(['linkedin' => self::SHARE, 'facebook_page' => self::FB_POST]);

        $this->remove($post, 'linkedin')->assertOk();
        $this->remove($post, 'facebook_page')->assertOk()->assertJsonPath('data.status', 'removed');
    }

    public function test_a_post_on_two_accounts_stays_published_until_the_last_one_is_deleted(): void
    {
        Http::fake(['*' => Http::response('', 204)]);
        $post = $this->published(['linkedin' => self::SHARE, 'facebook_page' => self::FB_POST]);

        $this->remove($post, 'linkedin')->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertSame('published', $post->fresh()->status);

        $this->remove($post, 'facebook_page')->assertOk()->assertJsonPath('data.status', 'removed');
    }

    public function test_instagram_and_a_post_confirmed_by_hand_cannot_be_deleted_here_and_say_why(): void
    {
        Http::fake();
        $post = $this->published(['instagram_business' => self::IG_MEDIA, 'linkedin' => null]);

        $this->remove($post, 'instagram_business')->assertStatus(422)->assertJsonPath('code', 'not_supported')
            ->assertJsonPath('message', 'Instagram does not let other apps change or delete a post. Open it in Instagram.');
        $this->remove($post, 'linkedin')->assertStatus(422)->assertJsonPath('code', 'no_post_id');

        $this->nothingSent();
        $shape = $this->as($this->admin)->getJson("/api/social/posts/{$post->id}")->assertOk();
        $this->assertStringStartsWith('Instagram does not let', (string) $shape->json('data.targets.0.remote.why_not'));
        $this->assertSame(false, $shape->json('data.targets.0.remote.can_remove'));
    }

    public function test_when_the_network_refuses_the_post_stays_published_and_the_reason_is_shown_and_recorded(): void
    {
        Http::fake(['api.linkedin.com/*' => Http::response(['status' => 403, 'message' => 'Not enough permissions to access: partnerApiPostsExternal.DELETE.NO_VERSION'], 403)]);
        $post = $this->published(['linkedin' => self::SHARE]);

        $this->remove($post, 'linkedin')->assertStatus(422)->assertJsonPath('code', 'refused');

        $this->assertSame('published', $this->target($post, 'linkedin')->status);
        $this->assertSame('published', $post->fresh()->status);
        $this->assertTrue(DB::table('g2g_social_post_events')->where('post_id', $post->id)->where('action', 'remove_failed')->exists());
    }

    public function test_an_unclear_answer_says_to_look_and_try_again_and_changes_nothing(): void
    {
        Http::fake(['api.linkedin.com/*' => Http::response('', 503)]);
        $post = $this->published(['linkedin' => self::SHARE]);

        $this->remove($post, 'linkedin')->assertStatus(502)->assertJsonPath('code', 'unclear');

        $this->assertSame('published', $this->target($post, 'linkedin')->status);
    }

    public function test_a_dead_permission_is_reported_and_recorded_on_the_connector(): void
    {
        Http::fake(['api.linkedin.com/*' => Http::response(['status' => 401, 'message' => 'Invalid access token'], 401)]);
        $post = $this->published(['linkedin' => self::SHARE]);

        $this->remove($post, 'linkedin')->assertStatus(409)->assertJsonPath('code', 'token_expired');

        $this->assertSame('expired', DataConnector::where('type', 'linkedin')->value('publish_status'));
        $this->assertSame('published', $this->target($post, 'linkedin')->status);
    }

    public function test_a_post_that_is_not_on_the_account_cannot_be_deleted_from_it(): void
    {
        Http::fake();
        $post = $this->published(['linkedin' => self::SHARE]);
        $this->target($post, 'linkedin')->forceFill(['status' => 'failed'])->save();

        $this->remove($post, 'linkedin')->assertStatus(409)->assertJsonPath('code', 'wrong_status');

        $this->nothingSent();
    }

    // ── edit ──

    public function test_the_words_are_changed_on_linkedin_and_facebook_and_instagram_is_reported_as_skipped(): void
    {
        Http::fake(['api.linkedin.com/*' => Http::response('', 204), 'graph.facebook.com/*' => Http::response(['success' => true])]);
        $post = $this->published(['linkedin' => self::SHARE, 'facebook_page' => self::FB_POST, 'instagram_business' => self::IG_MEDIA]);
        $oldHash = $post->approved_hash;

        $answer = $this->edit($post, "Admissions close on 5 Jan #school\nApply today.")->assertOk();

        $linkedin = $this->sent('POST', 'api.linkedin.com/rest/posts/' . self::SHARE)[0];
        $this->assertSame('PARTIAL_UPDATE', $linkedin->header('X-RestLi-Method')[0]);
        $this->assertSame(['patch' => ['$set' => ['commentary' => "Admissions close on 5 Jan #school\nApply today."]]], $linkedin->data());
        $facebook = $this->sent('POST', '/' . self::FB_POST)[0];
        $this->assertSame("Admissions close on 5 Jan #school\nApply today.", $facebook->data()['message']);

        $outcomes = collect($answer->json('results'))->pluck('outcome', 'platform')->all();
        $this->assertSame(['linkedin' => 'updated', 'facebook_page' => 'updated', 'instagram_business' => 'skipped'], $outcomes);
        $answer->assertJsonPath('message', 'Changed on LinkedIn and Facebook. Not changed: Instagram.')
            ->assertJsonPath('data.message', "Admissions close on 5 Jan #school\nApply today.");
        $fresh = $post->fresh();
        $this->assertSame("Admissions close on 5 Jan #school\nApply today.", $fresh->message);
        $this->assertNotSame($oldHash, $fresh->approved_hash);
        $this->assertSame($fresh->contentHash(), $fresh->approved_hash, 'a later retry of another account sends what is on the network now');
        $this->assertSame('Was: Admissions are open.', DB::table('g2g_social_post_events')->where('post_id', $post->id)->where('action', 'edited_remote')->value('detail'));
        $this->assertSame(2, DB::table('g2g_social_post_events')->where('post_id', $post->id)->where('action', 'remote_text_changed')->count());
    }

    public function test_linkedin_reserved_characters_are_escaped_in_an_edit_as_they_are_when_posting(): void
    {
        Http::fake(['api.linkedin.com/*' => Http::response('', 204)]);
        $post = $this->published(['linkedin' => self::SHARE]);

        $this->edit($post, 'Fees (2027) are @ 5_000')->assertOk();

        $this->assertSame('Fees \\(2027\\) are \\@ 5\\_000', $this->sent('POST', 'api.linkedin.com/rest/posts/')[0]->data()['patch']['$set']['commentary']);
    }

    public function test_a_video_post_on_facebook_changes_its_description(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
        $post = $this->published(['facebook_page' => '555000111'], ['media_kind' => 'video', 'media_mime' => 'video/mp4', 'media_url' => 'https://cdn.example.com/c.mp4', 'media_hash' => str_repeat('c', 64)]);

        $this->edit($post, 'New words')->assertOk();

        $this->assertSame('New words', $this->sent('POST', '/555000111')[0]->data()['description']);
    }

    public function test_when_one_account_refuses_the_others_are_still_changed_and_each_result_says_what_happened(): void
    {
        Http::fake([
            'api.linkedin.com/*' => Http::response('', 204),
            'graph.facebook.com/*' => Http::response(['error' => ['code' => 200, 'message' => '(#200) Permissions error']], 403),
        ]);
        $post = $this->published(['linkedin' => self::SHARE, 'facebook_page' => self::FB_POST]);

        $answer = $this->edit($post, 'New words')->assertOk();

        $rows = collect($answer->json('results'))->keyBy('platform');
        $this->assertSame('updated', $rows['linkedin']['outcome']);
        $this->assertSame('failed', $rows['facebook_page']['outcome']);
        $this->assertStringContainsString('Permissions error', (string) $rows['facebook_page']['message']);
        $answer->assertJsonPath('message', 'Changed on LinkedIn. Not changed: Facebook.');
        $this->assertSame('New words', $post->fresh()->message);
        $this->assertTrue(DB::table('g2g_social_post_events')->where('post_id', $post->id)->where('action', 'edit_remote_failed')->exists());
    }

    public function test_when_no_account_takes_the_change_the_saved_words_stay_as_they_were(): void
    {
        Http::fake(['api.linkedin.com/*' => Http::response('', 503)]);
        $post = $this->published(['linkedin' => self::SHARE]);

        $answer = $this->edit($post, 'New words')->assertOk();

        $this->assertSame('failed', $answer->json('results.0.outcome'));
        $answer->assertJsonPath('message', 'Nothing was changed.');
        $this->assertSame('Admissions are open.', $post->fresh()->message);
        $this->assertFalse(DB::table('g2g_social_post_events')->where('post_id', $post->id)->where('action', 'edited_remote')->exists());
    }

    public function test_a_post_only_on_instagram_cannot_be_edited_and_says_why(): void
    {
        Http::fake();
        $post = $this->published(['instagram_business' => self::IG_MEDIA]);

        $this->edit($post, 'New words')->assertStatus(422)->assertJsonPath('code', 'not_supported');

        $this->nothingSent();
    }

    public function test_a_post_that_is_still_being_sent_cannot_be_edited(): void
    {
        Http::fake();
        $post = $this->published(['linkedin' => self::SHARE]);
        $post->forceFill(['status' => 'publishing'])->save();

        $this->edit($post, 'New words')->assertStatus(409)->assertJsonPath('code', 'wrong_status');

        $this->nothingSent();
    }

    public function test_empty_or_oversized_words_are_refused_before_anything_is_sent(): void
    {
        Http::fake();
        $post = $this->published(['linkedin' => self::SHARE]);

        $this->edit($post, "  \n ")->assertStatus(422)->assertJsonPath('code', 'invalid');
        $this->edit($post, str_repeat('a', 3001))->assertStatus(422)->assertJsonPath('code', 'invalid');

        $this->nothingSent();
    }

    public function test_only_an_administrator_may_edit_a_published_post(): void
    {
        Http::fake();
        $post = $this->published(['linkedin' => self::SHARE]);

        $this->edit($post, 'New words', $this->writer)->assertStatus(403);

        $this->nothingSent();
    }

    // ── what the list says ──

    public function test_the_list_counts_removed_posts_and_filters_by_them(): void
    {
        Http::fake(['*' => Http::response('', 204)]);
        $gone = $this->published(['linkedin' => self::SHARE]);
        $this->published(['facebook_page' => self::FB_POST]);
        $this->remove($gone, 'linkedin')->assertOk();

        $list = $this->as($this->admin)->getJson('/api/social/posts')->assertOk();
        $this->assertSame(1, $list->json('data.counts.removed'));
        $this->assertSame(1, $list->json('data.counts.published'));
        $this->assertSame([$gone->id], collect($this->as($this->admin)->getJson('/api/social/posts?status=removed')->json('data.items'))->pluck('id')->all());
    }

    public function test_a_removed_post_is_locked_and_cannot_be_deleted_from_our_records(): void
    {
        Http::fake(['*' => Http::response('', 204)]);
        $post = $this->published(['linkedin' => self::SHARE]);
        $this->remove($post, 'linkedin')->assertOk()->assertJsonPath('data.locked', true);

        $this->as($this->admin)->deleteJson("/api/social/posts/{$post->id}")->assertStatus(409);

        $this->assertNotNull(SocialPost::find($post->id));
    }
}
