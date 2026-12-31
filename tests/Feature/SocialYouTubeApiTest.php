<?php

namespace Tests\Feature;

use App\Domain\Social\SocialPost;
use App\Domain\Social\SocialPostTarget;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsSocialWorld;
use Tests\TestCase;

/** The API side of YouTube as the fourth platform: its extra fields, its rules, and the approval that covers them. Nothing here reaches Google. */
class SocialYouTubeApiTest extends TestCase
{
    use BuildsSocialWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSocialWorld();
    }

    private function youtube(array $extra = []): \App\Domain\Signals\Ingestion\DataConnector
    {
        return $this->connector('youtube', true, 1, $extra);
    }

    public function test_a_youtube_channel_says_what_it_needs_beyond_the_words(): void
    {
        $yt = $this->youtube();
        $accounts = collect($this->as($this->writer)->getJson('/api/social/accounts')->assertOk()->json('data'))->keyBy('id');
        $c = $accounts[$yt->id]['capabilities'];
        $this->assertSame('youtube', $accounts[$yt->id]['platform']);
        $this->assertTrue($accounts[$yt->id]['ready']);
        $this->assertFalse($c['text']);
        $this->assertFalse($c['image']);
        $this->assertTrue($c['video']);
        $this->assertSame(['video/mp4'], $c['video_types']);
        $this->assertSame(['required' => true, 'max_chars' => 100], $c['title']);
        $this->assertTrue($c['made_for_kids']);
        // The other platforms ask for neither.
        $fb = collect($this->as($this->writer)->getJson('/api/social/accounts')->json('data'))->firstWhere('platform', 'facebook_page');
        $this->assertNull($fb['capabilities']['title'] ?? null);
    }

    public function test_the_title_and_the_audience_answer_are_saved_shown_and_covered_by_the_approval(): void
    {
        $yt = $this->youtube();
        $body = ['message' => 'Open day tour', 'connector_ids' => [$yt->id], 'title' => 'Open day 2027', 'made_for_kids' => '0', 'video' => $this->clip('tour.mp4', [60])];
        $created = $this->as($this->writer)->post('/api/social/posts', $body, ['Accept' => 'application/json'])->assertStatus(201)->json('data');
        $this->assertSame('Open day 2027', $created['title']);
        $this->assertFalse($created['made_for_kids']);
        $this->assertSame('video', $created['media']['kind']);

        $this->as($this->writer)->postJson("/api/social/posts/{$created['id']}/submit")->assertOk();
        $approved = $this->as($this->admin)->postJson("/api/social/posts/{$created['id']}/approve", ['content_hash' => $created['content_hash']])->assertOk()->json('data');
        $this->assertSame('approved', $approved['status']);

        $same = ['message' => 'Open day tour', 'connector_ids' => [$yt->id], 'title' => 'Open day 2027', 'made_for_kids' => '0'];
        $this->as($this->writer)->post("/api/social/posts/{$created['id']}", $same, ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'approved');
        // Changing only the title, or only the audience answer, is a change of what was approved.
        $retitled = $this->as($this->writer)->post("/api/social/posts/{$created['id']}", ['title' => 'Open day 2027: the tour'] + $same, ['Accept' => 'application/json'])->assertOk()->json('data');
        $this->assertSame('draft', $retitled['status']);
        $this->assertNotSame($approved['content_hash'], $retitled['content_hash']);
        $this->as($this->writer)->postJson("/api/social/posts/{$created['id']}/submit")->assertOk();
        $this->as($this->admin)->postJson("/api/social/posts/{$created['id']}/approve", ['content_hash' => $retitled['content_hash']])->assertOk();
        $kids = $this->as($this->writer)->post("/api/social/posts/{$created['id']}", ['made_for_kids' => '1', 'title' => 'Open day 2027: the tour'] + $same, ['Accept' => 'application/json'])->assertOk()->json('data');
        $this->assertSame('draft', $kids['status']);
        $this->assertTrue($kids['made_for_kids']);
    }

    public function test_youtube_needs_a_video_a_title_and_clean_characters_and_says_so_before_anything_is_sent(): void
    {
        $yt = $this->youtube();
        $fb = $this->connector('facebook_page');
        $submit = fn (int $id) => $this->as($this->writer)->postJson("/api/social/posts/{$id}/submit");
        $mine = fn (array $extra) => $this->as($this->writer)->post('/api/social/posts', array_merge(['message' => 'Tour', 'connector_ids' => [$yt->id]], $extra), ['Accept' => 'application/json']);

        $textOnly = $mine(['title' => 'A title'])->assertStatus(201)->json('data');
        $submit($textOnly['id'])->assertStatus(422)->assertJsonPath('code', 'youtube_needs_video');

        $image = $mine(['title' => 'A title', 'image' => UploadedFile::fake()->image('a.jpg')])->assertStatus(201)->json('data');
        $submit($image['id'])->assertStatus(422)->assertJsonPath('code', 'youtube_needs_video');

        $noTitle = $mine(['video' => $this->clip('a.mp4', [30])])->assertStatus(201)->json('data');
        $submit($noTitle['id'])->assertStatus(422)->assertJsonPath('code', 'youtube_title_required');

        $mov = $mine(['title' => 'A title', 'video' => $this->clip('a.mov', [30, 1280, 720, ['brand' => 'qt  ']])])->assertStatus(201)->json('data');
        $submit($mov['id'])->assertStatus(422)->assertJsonPath('code', 'youtube_video_type');

        $angle = $mine(['title' => 'A title', 'message' => 'Tour <script>', 'video' => $this->clip('a.mp4', [30])])->assertStatus(201)->json('data');
        $submit($angle['id'])->assertStatus(422)->assertJsonPath('code', 'youtube_bad_characters');

        // The title is limited and cleaned when it is saved.
        $mine(['title' => str_repeat('t', 101), 'video' => $this->clip('a.mp4', [30])])->assertStatus(422)->assertJsonPath('code', 'invalid');
        $mine(['title' => 'Bad <title>', 'video' => $this->clip('a.mp4', [30])])->assertStatus(422)->assertJsonPath('code', 'invalid');

        // A video may go to Facebook as well as YouTube (it is no longer "YouTube only").
        $both = $this->as($this->writer)->post('/api/social/posts', ['message' => 'Tour', 'connector_ids' => [$yt->id, $fb->id], 'title' => 'A title', 'video' => $this->clip('a.mp4', [30])], ['Accept' => 'application/json'])
            ->assertStatus(201)->json('data');
        $submit($both['id'])->assertOk()->assertJsonPath('data.status', 'pending_approval');
        // ... and a Facebook-only video needs no title.
        $facebookVideo = $this->as($this->writer)->post('/api/social/posts', ['message' => 'Tour', 'connector_ids' => [$fb->id], 'video' => $this->clip('a.mp4', [30])], ['Accept' => 'application/json'])->assertStatus(201)->json('data');
        $submit($facebookVideo['id'])->assertOk();
    }

    public function test_releasing_a_waiting_post_needs_the_hash_of_what_the_approver_read(): void
    {
        Http::fake();
        $fb = $this->connector('facebook_page');
        $post = $this->draft($fb);
        $this->as($this->writer)->postJson("/api/social/posts/{$post['id']}/submit")->assertOk();
        $future = now()->addDay()->toIso8601String();
        $release = fn (array $body) => $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/release", ['when' => $future] + $body);

        $release([])->assertStatus(422)->assertJsonPath('code', 'hash_required');
        $release(['content_hash' => str_repeat('0', 64)])->assertStatus(409)->assertJsonPath('code', 'content_changed');
        $this->assertSame('pending_approval', SocialPost::find($post['id'])->status, 'a refused release changes nothing');
        $release(['content_hash' => $post['content_hash']])->assertOk()->assertJsonPath('data.status', 'scheduled');

        // A draft written and released by the same person needs no hash.
        $own = $this->as($this->admin)->post('/api/social/posts', ['message' => 'Mine', 'connector_ids' => [$fb->id]], ['Accept' => 'application/json'])->assertStatus(201)->json('data');
        $this->as($this->admin)->postJson("/api/social/posts/{$own['id']}/release", ['when' => $future])->assertOk()->assertJsonPath('data.status', 'scheduled');
    }

    public function test_the_one_step_call_of_the_first_youtube_release_still_works_and_still_wants_the_hash(): void
    {
        Http::fake();
        $fb = $this->connector('facebook_page');
        $post = $this->draft($fb);
        $future = now()->addDay()->toIso8601String();

        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/approve-schedule", ['scheduled_for' => $future])->assertStatus(422)->assertJsonPath('code', 'hash_required');
        $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/approve-schedule", ['scheduled_for' => $future, 'content_hash' => 'nope'])->assertStatus(409);
        $data = $this->as($this->admin)->postJson("/api/social/posts/{$post['id']}/approve-schedule", ['scheduled_for' => $future, 'content_hash' => $post['content_hash']])->assertOk()->json('data');
        $this->assertSame('scheduled', $data['status']);
        $this->assertSame(['created', 'submitted', 'approved', 'scheduled'], array_column($data['events'], 'action'));
    }

    public function test_a_retried_or_cleared_youtube_target_forgets_its_upload_session(): void
    {
        $yt = $this->youtube();
        $failed = $this->makePost($yt, ['status' => 'failed', 'scheduled_for' => now()->subHour(), 'approved_by' => $this->admin, 'media_kind' => 'video', 'media_path' => 'p/a.mp4', 'media_url' => 'https://cdn.example/a.mp4', 'media_mime' => 'video/mp4', 'title' => 'T'],
            ['status' => 'failed', 'error' => 'Gone', 'upload_url' => 'https://www.googleapis.com/upload/youtube/v3/videos?upload_id=abc']);
        $failed->forceFill(['approved_hash' => $failed->contentHash()])->save();
        $target = SocialPostTarget::where('post_id', $failed->id)->first();

        $this->as($this->admin)->postJson("/api/social/posts/{$failed->id}/targets/{$target->id}/retry")->assertOk();
        $this->assertNull($target->fresh()->upload_url, 'a retry starts a new upload session, never reuses an old one');
        $this->assertSame('pending', $target->fresh()->status);

        $unknown = $this->makePost($yt, ['status' => 'needs_check', 'scheduled_for' => now()->subHour(), 'approved_by' => $this->admin, 'media_kind' => 'video', 'media_path' => 'p/b.mp4', 'media_url' => 'https://cdn.example/b.mp4', 'media_mime' => 'video/mp4', 'title' => 'T'],
            ['status' => 'needs_check', 'upload_url' => 'https://www.googleapis.com/upload/youtube/v3/videos?upload_id=def', 'publish_started_at' => now()->subHour()]);
        $unknownTarget = SocialPostTarget::where('post_id', $unknown->id)->first();
        $this->as($this->admin)->postJson("/api/social/posts/{$unknown->id}/targets/{$unknownTarget->id}/resolve", ['result' => 'not_published', 'confirm' => true])->assertOk();
        $this->assertNull($unknownTarget->fresh()->upload_url);
        $this->assertSame('failed', $unknownTarget->fresh()->status);
        $this->as($this->admin)->postJson('/api/social/posts/' . $unknown->id . '/targets/' . $unknownTarget->id . '/resolve', ['result' => 'published', 'permalink' => 'https://www.youtube.com/watch?v=abc'])->assertStatus(409);
    }

    public function test_the_list_reads_a_date_without_a_time_as_the_whole_day(): void
    {
        $fb = $this->connector('facebook_page');
        $morning = $this->makePost($fb, ['status' => 'scheduled', 'scheduled_for' => '2027-01-12 00:05:00']);
        $night = $this->makePost($fb, ['status' => 'scheduled', 'scheduled_for' => '2027-01-12 23:50:00']);
        $next = $this->makePost($fb, ['status' => 'scheduled', 'scheduled_for' => '2027-01-13 00:05:00']);
        $ids = fn (string $q) => array_column($this->as($this->writer)->getJson('/api/social/posts' . $q)->json('data.items'), 'id');

        $this->assertEqualsCanonicalizing([$morning->id, $night->id], $ids('?from=2027-01-12&to=2027-01-12'));
        $this->assertEqualsCanonicalizing([$morning->id, $night->id, $next->id], $ids('?from=2027-01-12&to=2027-01-13'));
        $this->assertSame([$next->id], $ids('?from=2027-01-13'));
        $this->assertNotNull(DB::table('g2g_social_posts')->count());
    }
}
