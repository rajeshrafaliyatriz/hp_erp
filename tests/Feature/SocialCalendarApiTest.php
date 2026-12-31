<?php

namespace Tests\Feature;

use App\Domain\Social\SocialPost;
use App\Domain\Social\SocialPostTarget;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsSocialWorld;
use Tests\TestCase;

/** The list, calendar, plan, release and duplicate calls of social publishing. Meta is always faked. */
class SocialCalendarApiTest extends TestCase
{
    use BuildsSocialWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSocialWorld();
    }

    private function ids(array $items): array
    {
        return array_map(fn ($item) => $item['id'], $items);
    }

    // ── accounts ──

    public function test_accounts_carry_what_each_platform_accepts_the_limits_and_when_one_needs_attention(): void
    {
        config(['social_publishing.max_video_kb' => 204800, 'social_publishing.max_image_kb' => 8192]);
        $ready = $this->connector('facebook_page');
        $ending = $this->connector('instagram_business', true, 1, ['publish_expires_at' => now()->addDays(3)]);
        $expired = $this->connector('facebook_page', true, 1, ['external_account_id' => '999', 'publish_account_id' => '999', 'publish_status' => 'expired']);
        $never = $this->connector('instagram_business', false, 1, ['external_account_id' => '888']);
        $lapsed = $this->connector('facebook_page', true, 1, ['external_account_id' => '777', 'publish_account_id' => '777', 'publish_expires_at' => now()->subDay()]);

        $body = $this->as($this->writer)->getJson('/api/social/accounts')->assertOk()->json();
        $by = collect($body['data'])->keyBy('id');

        $this->assertTrue($by[$ready->id]['ready']);
        $this->assertFalse($by[$ready->id]['needs_reconnect']);
        $this->assertSame(['text' => true, 'image' => true, 'video' => true, 'link' => true, 'max_chars' => 3000], array_intersect_key($by[$ready->id]['capabilities'], array_flip(['text', 'image', 'video', 'link', 'max_chars'])));
        $this->assertFalse($by[$ending->id]['capabilities']['text']);
        $this->assertSame(['image/jpeg'], $by[$ending->id]['capabilities']['image_types']);
        $this->assertSame(3, $by[$ending->id]['capabilities']['min_video_seconds']);
        $this->assertTrue($by[$ending->id]['ready']);
        $this->assertTrue($by[$ending->id]['needs_reconnect'], 'a permission that ends within a week is flagged while it still works');
        $this->assertNotNull($by[$ending->id]['publish_expires_at']);
        $this->assertFalse($by[$expired->id]['ready']);
        $this->assertTrue($by[$expired->id]['needs_reconnect']);
        $this->assertFalse($by[$never->id]['ready']);
        $this->assertFalse($by[$never->id]['needs_reconnect'], 'never switched on is a first-time enable, not a renewal');
        $this->assertFalse($by[$lapsed->id]['ready'], 'a permission whose end date has passed cannot publish');
        $this->assertTrue($by[$lapsed->id]['needs_reconnect']);
        $this->assertSame(['max_image_mb' => 8, 'max_video_mb' => 200, 'max_accounts' => 10, 'max_chars' => 3000], $body['limits']);
        $this->assertFalse($body['can_decide']);
        $this->assertNotEmpty($body['timezone']);
        $this->assertNotEmpty($body['server_time']);
        $this->as($this->admin)->getJson('/api/social/accounts')->assertOk()->assertJsonPath('can_decide', true);
    }

    public function test_accounts_of_another_organisation_are_never_listed(): void
    {
        $this->connector('facebook_page', true, 2);
        $this->as($this->writer)->getJson('/api/social/accounts')->assertOk()->assertJsonCount(0, 'data');
    }

    // ── list ──

    public function test_the_list_filters_by_status_platform_account_words_and_time_and_counts_every_status(): void
    {
        $fb = $this->connector('facebook_page');
        $ig = $this->connector('instagram_business');
        $a = $this->makePost($fb, ['message' => 'Open day on Saturday', 'status' => 'scheduled', 'scheduled_for' => '2027-01-12 10:30:00']);
        $b = $this->makePost($ig, ['message' => 'Results are out: 100%_pass', 'status' => 'published', 'scheduled_for' => '2027-01-05 09:00:00']);
        $c = $this->makePost($fb, ['message' => 'Draft idea', 'status' => 'draft', 'planned_for' => '2027-02-01 09:00:00']);
        $d = $this->makePost($fb, ['message' => 'Failed one', 'status' => 'failed', 'scheduled_for' => '2027-01-03 09:00:00'], ['status' => 'failed', 'error' => 'Nope', 'error_code' => 'token_expired']);
        $foreign = $this->makePost($this->connector('facebook_page', true, 2), ['message' => 'Other organisation', 'sub_institute_id' => 2]);
        $get = fn (string $query) => $this->as($this->writer)->getJson('/api/social/posts' . $query)->assertOk()->json('data');

        $all = $get('');
        $this->assertSame(4, $all['total']);
        $this->assertNotContains($foreign->id, $this->ids($all['items']));
        $this->assertSame(['all' => 4, 'draft' => 1, 'pending_approval' => 0, 'approved' => 0, 'scheduled' => 1, 'publishing' => 0, 'published' => 1, 'failed' => 1, 'needs_check' => 0, 'removed' => 0], $all['counts']);
        $this->assertSame([$d->id, $c->id, $b->id, $a->id], $this->ids($all['items']), 'newest first by default');
        $this->assertSame([$a->id, $b->id, $c->id, $d->id], $this->ids($get('?sort=oldest')['items']));

        $this->assertSame([$a->id], $this->ids($get('?status=scheduled')['items']));
        $this->assertSame(4, $get('?status=scheduled')['counts']['all'], 'the counts ignore the status filter, so the tabs keep their numbers');
        $this->assertSame([$b->id], $this->ids($get('?platforms=instagram_business')['items']));
        $this->assertSame([$d->id, $c->id, $a->id], $this->ids($get('?connector_ids=' . $fb->id)['items']));
        $this->assertSame(3, $get('?platforms=facebook_page')['counts']['all']);
        $this->assertSame([$b->id], $this->ids($get('?q=' . urlencode('100%_pass'))['items']), 'a % or _ in the search words is taken literally');
        $this->assertSame([], $this->ids($get('?q=' . urlencode('100_'))['items']));
        $this->assertSame([$d->id, $b->id, $a->id], $this->ids($get('?from=' . urlencode('2027-01-01T00:00:00Z') . '&to=' . urlencode('2027-02-01T00:00:00Z'))['items']));
        $this->assertSame([$d->id, $b->id, $a->id, $c->id], $this->ids($get('?sort=schedule')['items']));
        $this->assertSame(['token_expired'], [$all['items'][0]['targets'][0]['error_code']]);
    }

    public function test_the_list_is_paged_and_a_row_says_whether_it_can_be_deleted(): void
    {
        $fb = $this->connector('facebook_page');
        foreach (range(1, 5) as $i) {
            $this->makePost($fb, ['message' => "Post {$i}"]);
        }
        $page = $this->as($this->writer)->getJson('/api/social/posts?per_page=2&page=2')->assertOk()->json('data');
        $this->assertSame(5, $page['total']);
        $this->assertSame(3, $page['last_page']);
        $this->assertCount(2, $page['items']);
        $this->assertTrue($page['items'][0]['deletable']);
        $this->assertNull($page['items'][0]['content_hash'], 'a list row carries no approval hash: open the post to approve it');
        $first = $page['items'][0]['id'];
        DB::table('g2g_social_post_events')->insert(['sub_institute_id' => 1, 'post_id' => $first, 'action' => 'approved', 'created_at' => now()]);
        $again = collect($this->as($this->writer)->getJson('/api/social/posts?per_page=2&page=2')->json('data.items'))->keyBy('id');
        $this->assertFalse($again[$first]['deletable']);
    }

    // ── calendar ──

    public function test_the_calendar_places_each_post_at_its_scheduled_planned_or_published_time(): void
    {
        $fb = $this->connector('facebook_page');
        $ig = $this->connector('instagram_business');
        $scheduled = $this->makePost($fb, ['status' => 'scheduled', 'scheduled_for' => '2027-01-12 10:30:00']);
        $planned = $this->makePost($fb, ['status' => 'draft', 'planned_for' => '2027-01-13 09:00:00']);
        $published = $this->makePost($fb, ['status' => 'published', 'scheduled_for' => '2027-01-14 08:00:00'], ['status' => 'published', 'published_at' => '2027-01-14 08:00:09']);
        $failed = $this->makePost($ig, ['status' => 'failed', 'scheduled_for' => '2027-01-15 08:00:00']);
        $undated = $this->makePost($ig, ['status' => 'draft']);
        $undatedApproved = $this->makePost($fb, ['status' => 'approved']);
        $outside = $this->makePost($fb, ['status' => 'scheduled', 'scheduled_for' => '2027-03-01 10:00:00']);
        $foreign = $this->makePost($this->connector('facebook_page', true, 2), ['status' => 'scheduled', 'scheduled_for' => '2027-01-12 10:00:00', 'sub_institute_id' => 2]);
        $range = 'from=' . urlencode('2027-01-01T00:00:00Z') . '&to=' . urlencode('2027-02-01T00:00:00Z');

        $data = $this->as($this->writer)->getJson("/api/social/calendar?{$range}")->assertOk()->json('data');

        $this->assertSame([$scheduled->id, $planned->id, $published->id, $failed->id], $this->ids($data['items']), 'in time order, only inside the range, only this organisation');
        $this->assertSame(['scheduled', 'planned', 'published', 'scheduled'], array_column($data['items'], 'at_kind'));
        $this->assertSame('2027-01-12T10:30:00+00:00', $data['items'][0]['at']);
        $this->assertSame('2027-01-13T09:00:00+00:00', $data['items'][1]['at']);
        $this->assertSame('2027-01-14T08:00:09+00:00', $data['items'][2]['at'], 'a published post sits where it went live');
        $this->assertSame(2, $data['unplanned_count'], 'drafts and approved posts that have no date are counted, not placed');
        $this->assertFalse($data['truncated']);
        $this->assertNotContains($outside->id, $this->ids($data['items']));
        $this->assertNotContains($foreign->id, $this->ids($data['items']));
        $this->assertNotContains($undated->id, $this->ids($data['items']));
        $this->assertNotContains($undatedApproved->id, $this->ids($data['items']));
        $this->assertSame('facebook_page', $data['items'][0]['targets'][0]['platform']);
        $this->assertNull($data['items'][0]['content_hash']);
        $this->assertArrayNotHasKey('events', $data['items'][0]);

        $this->assertSame([$scheduled->id, $planned->id, $published->id], $this->ids($this->as($this->writer)->getJson("/api/social/calendar?{$range}&platforms=facebook_page")->json('data.items')));
        $this->assertSame(1, $this->as($this->writer)->getJson("/api/social/calendar?{$range}&platforms=facebook_page")->json('data.unplanned_count'));
        $this->assertSame([$failed->id], $this->ids($this->as($this->writer)->getJson("/api/social/calendar?{$range}&connector_ids={$ig->id}")->json('data.items')));
        $this->assertSame([$published->id, $failed->id], $this->ids($this->as($this->writer)->getJson("/api/social/calendar?{$range}&statuses=published,failed")->json('data.items')));
    }

    public function test_the_calendar_reads_times_with_an_offset_and_refuses_a_bad_range(): void
    {
        $fb = $this->connector('facebook_page');
        $post = $this->makePost($fb, ['status' => 'scheduled', 'scheduled_for' => '2027-01-12 20:00:00']);
        // 2027-01-12 20:00 UTC is 2027-01-13 01:30 in India: the day the viewer's range starts on decides what is shown.
        $india = $this->as($this->writer)->getJson('/api/social/calendar?from=' . urlencode('2027-01-13T00:00:00+05:30') . '&to=' . urlencode('2027-01-14T00:00:00+05:30'))->assertOk()->json('data');
        $this->assertSame([$post->id], $this->ids($india['items']));
        $utc = $this->as($this->writer)->getJson('/api/social/calendar?from=' . urlencode('2027-01-13T00:00:00Z') . '&to=' . urlencode('2027-01-14T00:00:00Z'))->json('data');
        $this->assertSame([], $this->ids($utc['items']));

        $this->as($this->writer)->getJson('/api/social/calendar')->assertStatus(422)->assertJsonPath('code', 'bad_range');
        $this->as($this->writer)->getJson('/api/social/calendar?from=2027-02-01T00:00:00Z&to=2027-01-01T00:00:00Z')->assertStatus(422)->assertJsonPath('code', 'bad_range');
        $this->as($this->writer)->getJson('/api/social/calendar?from=2027-01-01T00:00:00Z&to=2027-06-01T00:00:00Z')->assertStatus(422)->assertJsonPath('code', 'range_too_long');
    }

    public function test_the_calendar_says_when_the_range_holds_more_than_one_answer_carries(): void
    {
        $fb = $this->connector('facebook_page');
        $rows = [];
        foreach (range(1, 501) as $i) {
            $rows[] = ['sub_institute_id' => 1, 'message' => "Post {$i}", 'status' => 'scheduled', 'scheduled_for' => '2027-01-12 10:00:00', 'created_by' => $this->writer, 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('g2g_social_posts')->insert($rows);
        $data = $this->as($this->writer)->getJson('/api/social/calendar?from=' . urlencode('2027-01-01T00:00:00Z') . '&to=' . urlencode('2027-02-01T00:00:00Z'))->assertOk()->json('data');
        $this->assertCount(500, $data['items']);
        $this->assertTrue($data['truncated']);
        $this->assertNotNull($fb->id);
    }

    // ── plan ──

    public function test_a_writer_plans_a_post_without_touching_its_approval_and_a_scheduled_post_is_not_planned(): void
    {
        $fb = $this->connector('facebook_page');
        $post = $this->approvedPost($fb);
        $when = now()->addDays(3)->startOfHour();

        $planned = $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/plan", ['planned_for' => $when->toIso8601String()])->assertOk()->json('data');
        $this->assertSame('approved', $planned['status'], 'a wanted date never withdraws an approval');
        $this->assertSame($when->toIso8601String(), \Illuminate\Support\Carbon::parse($planned['planned_for'])->setTimezone(config('app.timezone'))->toIso8601String());
        $this->assertNotNull(SocialPost::find($post['id'])->approved_by);
        $this->assertContains('planned', array_column($planned['events'], 'action'));

        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/plan", ['planned_for' => null])->assertOk()->assertJsonPath('data.planned_for', null);
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/plan", ['planned_for' => 'not a time'])->assertStatus(422)->assertJsonPath('code', 'bad_time');

        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/schedule", ['scheduled_for' => $when->toIso8601String()])->assertOk();
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/plan", ['planned_for' => $when->copy()->addDay()->toIso8601String()])
            ->assertStatus(409)->assertJsonPath('code', 'wrong_status');
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/schedule", ['scheduled_for' => $when->toIso8601String()])->assertStatus(403);
        $this->as($this->otherTenantAdmin)->postJson("/api/social/posts/{$post['id']}/plan", ['planned_for' => null])->assertStatus(404);
    }

    public function test_the_wanted_date_can_be_saved_with_the_post_and_changing_only_it_does_not_withdraw_an_approval(): void
    {
        $fb = $this->connector('facebook_page');
        $when = now()->addDays(2)->startOfHour();
        $post = $this->draft($fb, ['planned_for' => $when->toIso8601String()]);
        $this->assertNotNull($post['planned_for']);
        $approved = $this->approvedPost($fb);
        $body = ['message' => 'Admissions are open.', 'connector_ids' => [$fb->id], 'planned_for' => $when->toIso8601String()];
        $this->as($this->writer)->postJson("/api/social/posts/{$approved['id']}", $body)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertNotNull(SocialPost::find($approved['id'])->planned_for);
        $this->as($this->writer)->postJson("/api/social/posts/{$approved['id']}", ['planned_for' => ''] + $body)->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.planned_for', null);
    }

    public function test_editing_a_scheduled_post_sends_it_to_draft_but_keeps_its_place_on_the_calendar(): void
    {
        $fb = $this->connector('facebook_page');
        $post = $this->approvedPost($fb);
        $when = now()->addDays(2)->startOfHour();
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/schedule", ['scheduled_for' => $when->toIso8601String()])->assertOk();

        $edited = $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}", ['message' => 'A new sentence.', 'connector_ids' => [$fb->id]])->assertOk()->json('data');

        $this->assertSame('draft', $edited['status']);
        $this->assertNull($edited['scheduled_for']);
        $this->assertSame($when->timestamp, \Illuminate\Support\Carbon::parse($edited['planned_for'])->timestamp, 'the old time becomes the wanted time');
        $unscheduled = $this->approvedPost($fb);
        $this->as($this->admin)->postJson("/api/social/posts/{$unscheduled['id']}/schedule", ['scheduled_for' => $when->toIso8601String()])->assertOk();
        $this->as($this->admin)->postJson("/api/social/posts/{$unscheduled['id']}/unschedule")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame($when->timestamp, SocialPost::find($unscheduled['id'])->planned_for->timestamp, 'cancelling a schedule keeps the day on the calendar as a wanted day');
    }

    // ── release ──

    public function test_an_administrator_schedules_a_draft_in_one_step_with_the_same_history_as_the_separate_steps(): void
    {
        $fb = $this->connector('facebook_page');
        $post = $this->draft($fb);
        $when = now()->addDay()->startOfHour();

        $data = $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/release", ['when' => $when->toIso8601String()])->assertOk()->json('data');

        $this->assertSame('scheduled', $data['status']);
        $this->assertSame($when->timestamp, \Illuminate\Support\Carbon::parse($data['scheduled_for'])->timestamp);
        $actions = array_column($data['events'], 'action');
        $this->assertSame(['created', 'submitted', 'approved', 'scheduled'], $actions);
        $this->assertSame('Approved while scheduling.', $data['events'][2]['detail']);
        $row = SocialPost::find($post['id']);
        $this->assertSame($this->admin, (int) $row->approved_by);
        $this->assertSame($row->contentHash(), $row->approved_hash, 'the approval covers exactly the content that was released');
        // Moving it to another time is the same call again.
        $later = $when->copy()->addHours(5);
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/release", ['when' => $later->toIso8601String()])->assertOk()->assertJsonPath('data.status', 'scheduled');
        $this->assertSame($later->timestamp, SocialPost::find($post['id'])->scheduled_for->timestamp);
    }

    public function test_release_now_publishes_once_and_a_waiting_post_is_approved_on_the_way(): void
    {
        Http::fake([
            '*/' . self::PAGE . '/feed' => Http::response(['id' => self::PAGE . '_9']),
            '*' => Http::response(['permalink_url' => 'https://www.facebook.com/acme/posts/9']),
        ]);
        $fb = $this->connector('facebook_page');
        $post = $this->draft($fb);
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/submit")->assertOk();

        $data = $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/release", ['when' => 'now', 'content_hash' => $post['content_hash']])->assertOk()->json('data');

        $this->assertSame('published', $data['status']);
        $this->assertSame(['created', 'submitted', 'approved', 'publish_now', 'publish_started', 'published'], array_column($data['events'], 'action'));
        $this->assertSame(1, Http::recorded(fn (HttpRequest $r) => $r->method() === 'POST')->count());
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/release", ['when' => 'now'])->assertStatus(409)->assertJsonPath('code', 'wrong_status');
    }

    public function test_release_is_for_administrators_and_refuses_the_past_a_missing_account_and_an_account_that_cannot_publish(): void
    {
        $fb = $this->connector('facebook_page');
        $post = $this->draft($fb);
        $future = now()->addDay()->toIso8601String();
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/release", ['when' => $future])->assertStatus(403);
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/release", ['when' => now()->subHour()->toIso8601String()])->assertStatus(422)->assertJsonPath('code', 'bad_time');
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/release", [])->assertStatus(422)->assertJsonPath('code', 'bad_time');
        $this->as($this->otherTenantAdmin)->postJson("/api/social/posts/{$post['id']}/release", ['when' => $future])->assertStatus(404);

        $none = SocialPost::create(['sub_institute_id' => 1, 'message' => 'No account', 'status' => 'draft', 'created_by' => $this->writer]);
        $this->as($this->admin)->postJson("/api/social/posts/{$none->id}/release", ['when' => $future])->assertStatus(422)->assertJsonPath('code', 'no_account');

        $off = $this->connector('instagram_business', false);
        $offPost = $this->draft($off, ['image' => UploadedFile::fake()->image('a.jpg')]);
        $this->as($this->admin)->postJson("/api/social/posts/{$offPost['id']}/release", ['when' => $future])->assertStatus(422)->assertJsonPath('code', 'account_not_ready')
            ->assertJsonPath('accounts.0', $off->id);
        $this->assertSame('draft', SocialPost::find($offPost['id'])->status, 'a refused release leaves the post exactly as it was');
        Http::assertNothingSent();
    }

    public function test_release_runs_every_platform_rule_and_lists_all_the_problems(): void
    {
        $ig = $this->connector('instagram_business');
        $post = $this->draft($ig, ['message' => str_repeat('a', 2300)]);
        $body = $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/release", ['when' => now()->addDay()->toIso8601String()])->assertStatus(422)->json();
        $this->assertSame('instagram_needs_media', $body['code']);
        $this->assertContains('caption_too_long', array_column($body['violations'], 'code'));
        $this->assertContains('instagram_needs_media', array_column($body['violations'], 'code'));
        $this->assertSame('draft', SocialPost::find($post['id'])->status);
    }

    public function test_release_keeps_the_second_approver_rule(): void
    {
        config(['social_publishing.require_second_approver' => true]);
        $fb = $this->connector('facebook_page');
        $own = $this->as($this->admin)->post('/api/social/posts', ['message' => 'Mine', 'connector_ids' => [$fb->id]], ['Accept' => 'application/json'])->assertStatus(201)->json('data');
        $future = now()->addDay()->toIso8601String();
        $this->as($this->admin)->postJson("/api/social/posts/{$own['id']}/release", ['when' => $future])->assertStatus(403)->assertJsonPath('code', 'second_approver_required');
        $this->assertSame('draft', SocialPost::find($own['id'])->status);
        // A post somebody else wrote is released by an administrator as usual.
        $theirs = $this->draft($fb);
        $this->as($this->admin)->postJson("/api/social/posts/{$theirs['id']}/release", ['when' => $future])->assertOk();
        // A second administrator can release the first one's post.
        $second = $this->socialUser(1);
        $this->as($second)->postJson("/api/social/posts/{$own['id']}/release", ['when' => $future])->assertOk()->assertJsonPath('data.status', 'scheduled');
    }

    public function test_a_post_that_changed_after_approval_cannot_be_released_unseen(): void
    {
        $fb = $this->connector('facebook_page');
        $post = $this->approvedPost($fb);
        SocialPost::find($post['id'])->forceFill(['message' => 'Sneaky change'])->save();
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/release", ['when' => now()->addDay()->toIso8601String()])
            ->assertStatus(409)->assertJsonPath('code', 'content_changed');
    }

    public function test_a_video_is_never_sent_inside_the_request_the_clock_sends_it_within_the_minute(): void
    {
        $clockRuns = false;
        Http::fake(function (HttpRequest $r) use (&$clockRuns) {
            if (! $clockRuns) {
                return Http::response([], 500);   // nothing may be asked of Facebook before the clock runs
            }
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

            return match (true) {
                $r->method() === 'POST' && str_ends_with($path, '/' . self::PAGE . '/videos') => Http::response(['id' => 'vid-1']),
                str_ends_with($path, '/vid-1') && ($query['fields'] ?? '') === 'status' => Http::response(['status' => ['video_status' => 'ready']]),
                str_ends_with($path, '/vid-1') => Http::response(['permalink_url' => '/' . self::PAGE . '/videos/vid-1/']),
                default => Http::response([], 404),
            };
        });
        $fb = $this->connector('facebook_page');
        $post = $this->as($this->writer)->post('/api/social/posts', ['message' => 'Watch this', 'connector_ids' => [$fb->id], 'video' => $this->clip('a.mp4', [30])], ['Accept' => 'application/json'])
            ->assertStatus(201)->json('data');

        $now = $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/release", ['when' => 'now'])->assertOk()->json('data');

        $this->assertSame('scheduled', $now['status'], 'a video goes out through the server clock, so the answer says scheduled, not published');
        $this->assertContains('publish_now', array_column($now['events'], 'action'));
        $this->assertCount(0, Http::recorded(), 'nothing was asked of Facebook inside the request');

        $clockRuns = true;
        $this->artisan('social:publish-due')->assertSuccessful();

        $this->assertSame('published', SocialPost::find($post['id'])->status);
        $this->assertSame(1, Http::recorded(fn (HttpRequest $r) => $r->method() === 'POST')->count());

        // A retry of a failed video is queued the same way.
        $sent = Http::recorded()->count();
        $retryable = $this->makePost($fb, ['status' => 'failed', 'scheduled_for' => now()->subHour(), 'approved_by' => $this->admin, 'media_kind' => 'video', 'media_path' => 'p/a.mp4', 'media_url' => 'https://cdn.example/a.mp4', 'media_mime' => 'video/mp4'], ['status' => 'failed', 'error' => 'Gone']);
        $retryable->forceFill(['approved_hash' => $retryable->contentHash()])->save();
        $target = SocialPostTarget::where('post_id', $retryable->id)->first();
        $this->as($this->admin)->postJson("/api/social/posts/{$retryable->id}/targets/{$target->id}/retry")->assertOk()->assertJsonPath('data.status', 'publishing');
        $this->assertSame($sent, Http::recorded()->count(), 'the retry sent nothing inside the request');
        $this->assertSame('pending', $target->fresh()->status, 'it waits for the clock');
    }

    // ── duplicate ──

    public function test_a_post_is_duplicated_as_a_new_draft_with_the_same_content_and_the_accounts_still_connected(): void
    {
        $fb = $this->connector('facebook_page');
        $ig = $this->connector('instagram_business');
        $original = $this->draft($fb, ['message' => 'Original words', 'link_url' => 'https://example.com/x', 'connector_ids' => [$fb->id, $ig->id], 'image' => UploadedFile::fake()->image('a.jpg')]);

        $copy = $this->as($this->writer)->postJson("/api/social/posts/{$original['id']}/duplicate")->assertStatus(201)->json('data');

        $this->assertNotSame($original['id'], $copy['id']);
        $this->assertSame('draft', $copy['status']);
        $this->assertSame('Original words', $copy['message']);
        $this->assertSame('https://example.com/x', $copy['link_url']);
        $this->assertSame($original['media']['url'], $copy['media']['url']);
        $this->assertSame('image', $copy['media']['kind']);
        $this->assertEqualsCanonicalizing([$fb->id, $ig->id], array_column($copy['targets'], 'connector_id'));
        $this->assertSame(['created', 'duplicated'], array_column($copy['events'], 'action'));
        $this->assertStringContainsString('#' . $original['id'], $copy['events'][1]['detail']);
        $this->assertNull($copy['approved_by_name']);

        $ig->delete();
        $this->connector('facebook_page', true, 1, ['external_account_id' => '555', 'publish_account_id' => '555']);   // a connected account the original never used
        $less = $this->as($this->writer)->postJson("/api/social/posts/{$original['id']}/duplicate")->assertStatus(201)->json('data');
        $this->assertSame([$fb->id], array_column($less['targets'], 'connector_id'), 'an account that was removed is not copied, and one the post never used is not added');
        $this->as($this->otherTenantAdmin)->postJson("/api/social/posts/{$original['id']}/duplicate")->assertStatus(404);
    }

    // ── what a post looks like when opened ──

    public function test_an_opened_post_shows_its_file_its_lock_and_its_targets_detail(): void
    {
        $fb = $this->connector('facebook_page');
        $post = $this->makePost($fb, ['status' => 'failed', 'media_path' => 'p/a.mp4', 'media_url' => 'https://cdn.example/a.mp4', 'media_mime' => 'video/mp4', 'media_kind' => 'video',
            'media_size' => 1234, 'media_width' => 1080, 'media_height' => 1920, 'media_duration_ms' => 12500], ['status' => 'failed', 'error' => 'Gave up', 'error_code' => 'rate_limited', 'attempts' => 5]);
        $data = $this->as($this->writer)->getJson("/api/social/posts/{$post->id}")->assertOk()->json('data');
        $this->assertSame(['kind' => 'video', 'url' => 'https://cdn.example/a.mp4', 'mime' => 'video/mp4', 'size' => 1234, 'width' => 1080, 'height' => 1920, 'duration_ms' => 12500], $data['media']);
        $this->assertNull($data['image_url'], 'image_url is only for an image');
        $this->assertFalse($data['locked'], 'a failed account has not reached the platform, so the post can still be changed');
        $this->assertNotNull($data['content_hash']);
        $this->assertSame('rate_limited', $data['targets'][0]['error_code']);
        $this->assertSame(5, $data['targets'][0]['attempts']);

        SocialPostTarget::where('post_id', $post->id)->update(['status' => 'published']);
        $this->assertTrue($this->as($this->writer)->getJson("/api/social/posts/{$post->id}")->json('data.locked'));
        $old = $this->makePost($fb, ['media_path' => 'p/old.jpg', 'media_url' => 'https://cdn.example/old.jpg', 'media_mime' => 'image/jpeg']);
        $oldData = $this->as($this->writer)->getJson("/api/social/posts/{$old->id}")->json('data');
        $this->assertSame('image', $oldData['media']['kind'], 'a post made before video existed has a file but no kind: it is an image');
        $this->assertSame('https://cdn.example/old.jpg', $oldData['image_url']);
    }
}
